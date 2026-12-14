#!/usr/bin/env bash
# =============================================================================
# backup_db_container.sh — Backup / Restore de MariaDB/MySQL dentro de Docker
# -----------------------------------------------------------------------------
# Lee el .env del proyecto (por defecto .env.development), entra al contenedor
# con `docker exec` y ejecuta mariadb-dump / mariadb (o mysqldump / mysql).
# La contraseña NUNCA va en la línea de comandos: se pasa por la variable de
# entorno MYSQL_PWD (docker exec -e MYSQL_PWD), invisible en `ps`.
#
# Uso rápido:
#   ./backup_db_container.sh                      # menú interactivo
#   ./backup_db_container.sh backup               # backup .sql en ./backups
#   ./backup_db_container.sh backup -z            # backup comprimido .sql.gz
#   ./backup_db_container.sh restore              # elegir un backup de la lista
#   ./backup_db_container.sh restore archivo.sql  # restaurar .sql o .sql.gz
#   ./backup_db_container.sh list                 # listar backups
#   ./backup_db_container.sh delete               # borrar backups (elegir de la lista)
#   ./backup_db_container.sh prune                # borrar los de más de BACKUP_RETENTION_DAYS días
#   ./backup_db_container.sh -h                   # ayuda completa
#
# Sin colores: NO_COLOR=1 ./backup_db_container.sh backup
# =============================================================================

set -euo pipefail

SCRIPT_VERSION="2.2.0"
APP_NAME="DBVAULT"

# =============================================================================
# SECTION: Configuración inicial
# =============================================================================

PATH_SCRIPT=$(readlink -f "${BASH_SOURCE:-$0}" 2>/dev/null || realpath "${BASH_SOURCE:-$0}" 2>/dev/null || echo "$0")
SCRIPT_NAME=$(basename "$PATH_SCRIPT")
SCRIPT_DIR=$(dirname "$PATH_SCRIPT")

# =============================================================================
# SECTION: Paleta (minimal: acento cian, estados verde/ámbar/rojo, resto gris)
# =============================================================================

if [[ -n "${NO_COLOR:-}" ]]; then
  C0='' DIM='' BOLD='' ACC='' OK='' WARN='' ERR='' TXT=''
else
  C0='\033[0m'        # reset
  DIM='\033[2;37m'    # texto secundario
  BOLD='\033[1;97m'   # texto principal
  ACC='\033[1;36m'    # acento (cian)
  OK='\033[1;32m'     # éxito
  WARN='\033[1;33m'   # aviso
  ERR='\033[1;31m'    # error
  TXT='\033[0;97m'    # valores
fi

# =============================================================================
# SECTION: Variables globales (se rellenan desde args y .env)
# =============================================================================

declare -A ENV=()          # valores leídos del .env
ACTION=""                  # backup | restore | list | menu
ENV_FILE=""                # -e / --env
OPT_CONTAINER=""           # -c / --container
OPT_DATABASE=""            # -d / --database
OPT_USER_MODE="root"       # -u / --user  (root | app)
OPT_OUTPUT_DIR=""          # -o / --output
OPT_GZIP=0                 # -z / --gzip
OPT_YES=0                  # -y / --yes
OPT_FIX_COLLATION=1        # --no-fix-collation
OPT_SAFETY_BACKUP=1        # --no-safety-backup
OPT_PAUSE=0                # en modo menú se pausa al terminar
RESTORE_FILE=""
DELETE_FILES=()

CONTAINER=""
DB_NAME=""
DB_USER=""
DB_PASS=""
DB_VERSION=""
CLIENT_BIN=""
DUMP_BIN=""
PROJECT_DIR=""
BACKUP_DIR=""
TZ_LOCAL="America/Lima"

NESTED=0                   # 1 = backup ejecutado dentro de un restore (salida compacta)
LAST_BACKUP=""

TMP_FILES=()
PARTIAL_FILE=""

# =============================================================================
# SECTION: UI
# =============================================================================
# Estilo HUD: una línea de cabecera, etapas numeradas [1/3], barra fina con
# velocidad y tiempo, y una tarjeta de resultado. Sin banners.

RULE_W=64

rule() { printf "${DIM}%s${C0}\n" "$(printf '─%.0s' $(seq 1 "$RULE_W"))"; }

# header "backup"
header() {
  local mode="$1" right left pad
  right="${mode} · $(now_local '%H:%M')"
  left="◆ ${APP_NAME}  v${SCRIPT_VERSION}"
  pad=$(( RULE_W - ${#left} - ${#right} ))
  (( pad < 2 )) && pad=2
  echo ""
  printf " ${ACC}◆${C0} ${BOLD}%s${C0}  ${DIM}v%s${C0}%*s${DIM}%s${C0}\n" \
    "$APP_NAME" "$SCRIPT_VERSION" "$pad" "" "$right"
  rule
}

# msg "texto" [INFO|SUCCESS|WARNING|ERROR|DIM]
msg() {
  local message="$1" level="${2:-INFO}"
  case "$level" in
    SUCCESS) echo -e " ${OK}✔${C0} ${message}" ;;
    WARNING) echo -e " ${WARN}▲${C0} ${message}" ;;
    ERROR)   echo -e " ${ERR}✖${C0} ${message}" >&2 ;;
    DIM)     echo -e "   ${DIM}${message}${C0}" ;;
    *)       echo -e " ${ACC}›${C0} ${message}" ;;
  esac
}

die() { msg "$1" "ERROR"; exit "${2:-1}"; }

# kv "clave" "valor"  → fila alineada
kv() { printf "   ${DIM}%-11s${C0} ${TXT}%s${C0}\n" "$1" "$2"; }

# step 1 3 "Texto"
step() {
  (( NESTED )) && return 0
  printf "\n ${ACC}[%s/%s]${C0} ${BOLD}%s${C0}\n" "$1" "$2" "$3"
}

# sub "texto"  → detalle de una etapa
sub() { echo -e "       ${DIM}${1}${C0}"; }
sub_ok() { echo -e "       ${OK}✔${C0} ${1}"; }

fmt_time() { printf "%02d:%02d" $(( $1 / 60 )) $(( $1 % 60 )); }

now_local() { TZ="$TZ_LOCAL" date "+${1:-%Y-%m-%d_%H-%M-%S}"; }

get_file_size_bytes() {
  local f="$1"
  [[ -f "$f" ]] || { echo 0; return; }
  stat -c%s "$f" 2>/dev/null || wc -c < "$f" 2>/dev/null || echo 0
}

human_size() {
  local size="${1:-0}"
  [[ "$size" =~ ^[0-9]+$ ]] || size=0
  awk -v s="$size" 'BEGIN{
    if (s>=1073741824) printf "%.1f GB", s/1073741824;
    else if (s>=1048576) printf "%.1f MB", s/1048576;
    else if (s>=1024) printf "%.1f KB", s/1024;
    else printf "%d B", s }'
}

SPIN=(⠋ ⠙ ⠹ ⠸ ⠼ ⠴ ⠦ ⠧ ⠇ ⠏)

# draw_bar pct cur total elapsed tick done
#   ⠹ ━━━━━━━━━━━━━━━━──────────  54%   21.3 MB / 55.6 MB   12.4 MB/s   00:03
draw_bar() {
  local pct=$1 cur=$2 total=$3 elapsed=$4 tick=$5 done=${6:-0}
  local width=26 filled empty bar_on="" bar_off="" i icon speed total_txt
  (( pct < 0 )) && pct=0
  (( pct > 100 )) && pct=100
  filled=$(( pct * width / 100 )); empty=$(( width - filled ))
  for ((i = 0; i < filled; i++)); do bar_on+="━"; done
  for ((i = 0; i < empty; i++)); do bar_off+="─"; done
  if (( done )); then icon="${OK}✔${C0}"; else icon="${ACC}${SPIN[tick % 10]}${C0}"; fi
  speed="—"
  (( elapsed > 0 )) && speed="$(human_size $(( cur / elapsed )))/s"
  if (( total > 0 )); then total_txt="$(human_size "$total")"; else total_txt="?"; fi
  printf "\r\033[K       %b ${ACC}%s${DIM}%s${C0} ${BOLD}%3d%%${C0}  ${TXT}%9s${C0}${DIM} / %-9s  %10s  %s${C0}" \
    "$icon" "$bar_on" "$bar_off" "$pct" "$(human_size "$cur")" "$total_txt" "$speed" "$(fmt_time "$elapsed")"
}

# watch_progress PID MODE TARGET TOTAL
#   MODE=file → progreso = tamaño del fichero TARGET
#   MODE=fd   → progreso = posición del stdin del proceso (Linux /proc)
watch_progress() {
  local pid=$1 mode=$2 target=$3 total=$4 start=$SECONDS tick=0 cur=0 pct=0
  while kill -0 "$pid" 2>/dev/null; do
    if [[ "$mode" == "file" ]]; then
      cur=$(get_file_size_bytes "$target")
    else
      cur=$(awk '/^pos:/{print $2}' "/proc/$pid/fdinfo/0" 2>/dev/null || echo "$cur")
      [[ "$cur" =~ ^[0-9]+$ ]] || cur=0
    fi
    if (( total > 0 )); then
      pct=$(( cur * 100 / total )); (( pct > 99 )) && pct=99
    fi
    draw_bar "$pct" "$cur" "$total" $(( SECONDS - start )) "$tick"
    tick=$(( tick + 1 ))
    sleep 0.2
  done
  WATCH_ELAPSED=$(( SECONDS - start ))
  WATCH_LAST=$cur
}

# finish_bar BYTES ELAPSED → barra al 100 % con check
finish_bar() { draw_bar 100 "$1" "$1" "$2" 0 1; echo ""; }

# tarjeta de resultado
result_card() {
  local status="$1" title="$2"; shift 2
  echo ""
  rule
  if [[ "$status" == "ok" ]]; then
    printf " ${OK}✔ %s${C0}\n" "$title"
  else
    printf " ${ERR}✖ %s${C0}\n" "$title"
  fi
  local line
  for line in "$@"; do echo -e "   ${line}"; done
  rule
}

pause_continue() {
  (( OPT_PAUSE )) || return 0
  echo ""
  read -r -p "$(echo -e " ${DIM}Enter para volver al menú…${C0}")" _ || true
}

usage() {
  echo -e " ${ACC}◆${C0} ${BOLD}${APP_NAME}${C0} ${DIM}v${SCRIPT_VERSION} · backup/restore de MariaDB en Docker usando el .env${C0}"
  cat <<EOF

 USO
   ${SCRIPT_NAME} [comando] [opciones]

 COMANDOS
   backup              Crea un backup en ./backups (timestamp America/Lima)
   restore [ARCHIVO]   Restaura un .sql o .sql.gz (sin archivo: elegir de la lista)
   list                Lista los backups existentes
   delete [ARCHIVO...] Borra backups (sin archivo: elegir de la lista)
   prune               Borra backups con más de BACKUP_RETENTION_DAYS días (.env, def. 7)
   (sin comando)       Menú interactivo

 OPCIONES
   -e, --env FILE        Fichero .env (por defecto: .env.development)
   -c, --container NAME  Contenedor (por defecto: \${COMPOSE_PROJECT_NAME}-\${MARIADB_CONTAINER_NAME})
   -d, --database NAME   Base de datos (por defecto: MARIADB_DATABASE)
   -u, --user root|app   root (MARIADB_ROOT_PASSWORD, por defecto) o app (MARIADB_USER)
   -o, --output DIR      Carpeta de backups (por defecto: ./backups)
   -z, --gzip            Comprimir el backup (.sql.gz)
   -y, --yes             No pedir confirmación al restaurar
       --no-fix-collation  No reemplazar utf8mb4_unicode_520_ci en el backup
       --no-safety-backup  No hacer backup de seguridad antes de restaurar
   -h, --help            Esta ayuda

 EJEMPLOS
   ./${SCRIPT_NAME} backup -z
   ./${SCRIPT_NAME} backup -e .env.production
   ./${SCRIPT_NAME} restore backups/adcomputer_web_2026-12-12_22-10-05.sql.gz
   ./${SCRIPT_NAME} prune -y                # limpieza automática (cron)
   NO_COLOR=1 ./${SCRIPT_NAME} backup      # sin colores (cron, logs)
EOF
}

# =============================================================================
# SECTION: Errores y limpieza
# =============================================================================

cleanup() {
  local f
  for f in "${TMP_FILES[@]:-}"; do
    [[ -n "$f" && -e "$f" ]] && rm -f "$f" 2>/dev/null || true
  done
  if [[ -n "$PARTIAL_FILE" && -f "$PARTIAL_FILE" ]]; then
    msg "Eliminado backup incompleto: $(basename "$PARTIAL_FILE")" "WARNING"
    rm -f "$PARTIAL_FILE" 2>/dev/null || true
  fi
}

handle_error() {
  local exit_code=$1 line_number=$2
  echo ""
  msg "Error inesperado (código ${exit_code}, línea ${line_number})" "ERROR"
  msg "${BASH_COMMAND:-N/A}" "DIM"
  exit "$exit_code"
}

trap 'handle_error $? $LINENO' ERR
trap 'cleanup' EXIT
trap 'echo ""; msg "Cancelado" "WARNING"; exit 130' INT TERM

# =============================================================================
# SECTION: Lectura segura del .env (sin `source`)
# =============================================================================
# - Ignora comentarios y líneas vacías, quita \r (ficheros de Windows)
# - Separa solo en el PRIMER '=' (los valores pueden contener '=')
# - Respeta comillas simples/dobles; en valores sin comillas quita " # comentario"
# - No ejecuta nada: $(...) o `...` se guardan como texto literal
load_env() {
  local file="$1" line key val
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ "$line" =~ ^[[:space:]]*(export[[:space:]]+)?([A-Za-z_][A-Za-z0-9_]*)[[:space:]]*=(.*)$ ]] || continue
    key="${BASH_REMATCH[2]}"
    val="${BASH_REMATCH[3]}"
    val="${val#"${val%%[![:space:]]*}"}"   # trim izquierda
    if [[ "$val" =~ ^\"(.*)\"[[:space:]]*(#.*)?$ ]]; then
      val="${BASH_REMATCH[1]}"
    elif [[ "$val" =~ ^\'(.*)\'[[:space:]]*(#.*)?$ ]]; then
      val="${BASH_REMATCH[1]}"
    else
      [[ "$val" =~ ^(.*[^[:space:]])?[[:space:]]+#.*$ ]] && val="${BASH_REMATCH[1]}"
      [[ "$val" == \#* ]] && val=""
      val="${val%"${val##*[![:space:]]}"}" # trim derecha
    fi
    ENV["$key"]="$val"
  done < "$file"
}

# env_get VAR1 [VAR2 ...] -> primer valor no vacío
env_get() {
  local k
  for k in "$@"; do
    if [[ -n "${ENV[$k]:-}" ]]; then printf '%s' "${ENV[$k]}"; return 0; fi
  done
  return 0
}

find_env_file() {
  local name="${1:-.env.development}" c
  if [[ "$name" == */* ]] || [[ -f "$name" ]]; then
    [[ -f "$name" ]] && { readlink -f "$name"; return 0; }
    return 1
  fi
  for c in "$PWD/$name" "$SCRIPT_DIR/$name" "$SCRIPT_DIR/../$name"; do
    [[ -f "$c" ]] && { readlink -f "$c"; return 0; }
  done
  return 1
}

# =============================================================================
# SECTION: Docker / MariaDB helpers
# =============================================================================

# Ejecuta un comando dentro del contenedor con MYSQL_PWD (no visible en ps).
# docker exec -e MYSQL_PWD (sin "=valor") copia la variable del entorno local.
dexec() {
  MYSQL_PWD="$DB_PASS" docker exec -e MYSQL_PWD "$CONTAINER" "$@"
}
dexec_i() {
  MYSQL_PWD="$DB_PASS" docker exec -i -e MYSQL_PWD "$CONTAINER" "$@"
}

sql_query() {
  dexec "$CLIENT_BIN" --user="$DB_USER" -N -B -e "$1" 2>/dev/null
}

count_tables() {
  sql_query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}';" || echo "?"
}

container_running() {
  [[ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null || true)" == "true" ]]
}

resolve_container() {
  local project svc cand
  project=$(env_get COMPOSE_PROJECT_NAME)
  svc=$(env_get MARIADB_CONTAINER_NAME MYSQL_HOST)
  svc="${svc:-mariadb}"

  local candidates=()
  if [[ -n "$OPT_CONTAINER" ]]; then
    candidates+=("$OPT_CONTAINER")          # -c explícito: solo ese
  else
    [[ -n "$project" ]] && candidates+=("${project}-${svc}")
    candidates+=("$svc")
  fi

  for cand in "${candidates[@]}"; do
    if container_running "$cand"; then CONTAINER="$cand"; return 0; fi
  done

  msg "No hay contenedor en ejecución (probé: ${candidates[*]})" "ERROR"
  msg "Contenedores MariaDB/MySQL activos:" "DIM"
  docker ps --format '     {{.Names}}  {{.Image}}  {{.Status}}' 2>/dev/null | grep -Ei 'maria|mysql' >&2 \
    || echo "     (ninguno)" >&2
  die "Levanta el stack o indica el contenedor con -c NOMBRE"
}

detect_binaries() {
  local found
  found=$(docker exec "$CONTAINER" sh -c 'command -v mariadb || command -v mysql' 2>/dev/null || true)
  CLIENT_BIN="${found##*/}"
  found=$(docker exec "$CONTAINER" sh -c 'command -v mariadb-dump || command -v mysqldump' 2>/dev/null || true)
  DUMP_BIN="${found##*/}"
  [[ -n "$CLIENT_BIN" ]] || die "No hay cliente mariadb/mysql dentro de '$CONTAINER'"
  [[ -n "$DUMP_BIN" ]] || die "No hay mariadb-dump/mysqldump dentro de '$CONTAINER'"
}

# =============================================================================
# SECTION: Preparación común
# =============================================================================

prepare() {
  local env_path
  env_path=$(find_env_file "${ENV_FILE:-.env.development}") \
    || die "No se encontró el fichero de entorno '${ENV_FILE:-.env.development}' (usa -e RUTA)"
  ENV_FILE="$env_path"
  PROJECT_DIR=$(dirname "$ENV_FILE")
  load_env "$ENV_FILE"

  TZ_LOCAL=$(env_get TZ); TZ_LOCAL="${TZ_LOCAL:-America/Lima}"
  DB_NAME="${OPT_DATABASE:-$(env_get MARIADB_DATABASE MYSQL_DATABASE)}"
  [[ -n "$DB_NAME" ]] || die "MARIADB_DATABASE no está definido en $(basename "$ENV_FILE")"
  [[ "$DB_NAME" =~ ^[A-Za-z0-9_$-]+$ ]] || die "Nombre de base de datos no válido: '$DB_NAME'"

  case "$OPT_USER_MODE" in
    root)
      DB_USER="root"
      DB_PASS=$(env_get MARIADB_ROOT_PASSWORD MYSQL_ROOT_PASSWORD) ;;
    app)
      DB_USER=$(env_get MARIADB_USER MYSQL_USER)
      DB_PASS=$(env_get MARIADB_PASSWORD MYSQL_PASSWORD)
      [[ -n "$DB_USER" ]] || die "MARIADB_USER no está definido en el .env" ;;
    *) die "Valor de --user no válido: '$OPT_USER_MODE' (usa root o app)" ;;
  esac

  BACKUP_DIR="${OPT_OUTPUT_DIR:-$PROJECT_DIR/backups}"
  mkdir -p "$BACKUP_DIR" || die "No se pudo crear $BACKUP_DIR"
  [[ -w "$BACKUP_DIR" ]] || die "Sin permisos de escritura en $BACKUP_DIR"
  BACKUP_DIR=$(readlink -f "$BACKUP_DIR")

  # list / delete / prune solo tocan ficheros: no necesitan Docker
  if [[ "$ACTION" == "list" || "$ACTION" == "delete" || "$ACTION" == "prune" ]]; then
    kv "entorno" "$(basename "$ENV_FILE")"
    kv "destino" "${BACKUP_DIR/#$PWD\//./}"
    return 0
  fi

  command -v docker >/dev/null 2>&1 || die "docker no está instalado o no está en el PATH"
  docker info >/dev/null 2>&1 || die "No se puede hablar con Docker (¿está corriendo? ¿tu usuario está en el grupo docker?)"

  [[ -n "$DB_PASS" ]] || msg "La contraseña de '$DB_USER' está vacía en el .env" "WARNING"

  resolve_container
  detect_binaries

  DB_VERSION=$(sql_query "SELECT VERSION();" || true)
  [[ -n "$DB_VERSION" ]] || {
    dexec "$CLIENT_BIN" --user="$DB_USER" -e "SELECT 1;" >/dev/null || true
    die "No se pudo conectar como '$DB_USER' dentro de '$CONTAINER' (revisa la contraseña del .env)"
  }
  DB_VERSION="${DB_VERSION%%-*}"   # 11.3.2-MariaDB-1:... → 11.3.2

  kv "entorno"   "$(basename "$ENV_FILE")"
  kv "contenedor" "$CONTAINER  ·  MariaDB ${DB_VERSION}"
  kv "base"      "$DB_NAME  ·  usuario ${DB_USER}"
  kv "destino"   "${BACKUP_DIR/#$PWD\//./}"
}

rel_path() { local p="$1"; echo "${p/#$PWD\//./}"; }

# sed_file ARCHIVO [args de sed...]
# Igual que `sed -i`, pero sin chmod/chown del fichero: en WSL sobre /mnt/c, /mnt/e
# (drvfs) `sed -i` avisa "preserving permissions ... Operation not permitted".
# Escribe a un temporal y lo vuelca con cat sobre el original (mismo inodo).
sed_file() {
  local file="$1"; shift
  local tmp
  tmp=$(mktemp "${BACKUP_DIR}/.sed.XXXXXX"); TMP_FILES+=("$tmp")
  sed "$@" "$file" > "$tmp"
  cat "$tmp" > "$file"
  rm -f "$tmp"
}

# gzip_file ARCHIVO → ARCHIVO.gz (sin copiar permisos, apto para drvfs)
gzip_file() {
  gzip -c "$1" > "$1.gz"
  rm -f "$1"
}

# =============================================================================
# SECTION: BACKUP
# =============================================================================

# do_backup [etiqueta]  -> deja la ruta final en LAST_BACKUP
do_backup() {
  local tag="${1:-}"
  local stamp out err_log
  stamp=$(now_local)
  out="${BACKUP_DIR}/${DB_NAME}_${stamp}${tag:+_$tag}.sql"
  err_log=$(mktemp "${BACKUP_DIR}/.dump_err.XXXXXX"); TMP_FILES+=("$err_log")
  local t0=$SECONDS

  # --- 1. Analizar ---
  step 1 3 "Analizando base de datos"
  local est tables
  est=$(sql_query "SELECT COALESCE(SUM(data_length + index_length),0) FROM information_schema.tables WHERE table_schema='${DB_NAME}';" || echo 0)
  [[ "$est" =~ ^[0-9]+$ ]] || est=0
  tables=$(count_tables)
  if (( ! NESTED )); then
    sub "${tables} tablas  ·  ~$( ((est > 0)) && human_size "$est" || echo '?')  ·  $(basename "$out")$( ((OPT_GZIP)) && echo '.gz')"
  fi

  # --- 2. Exportar ---
  step 2 3 "Exportando"
  local dump_opts=(
    --user="$DB_USER"
    --single-transaction --quick
    --routines --triggers
    --hex-blob
    --no-tablespaces
    --default-character-set=utf8mb4
    --add-drop-table
  )
  [[ "$DB_USER" == "root" ]] && dump_opts+=(--events)

  PARTIAL_FILE="$out"
  dexec "$DUMP_BIN" "${dump_opts[@]}" "$DB_NAME" > "$out" 2> "$err_log" &
  local pid=$!
  watch_progress "$pid" file "$out" "$est"
  local rc=0
  wait "$pid" || rc=$?
  local cur
  cur=$(get_file_size_bytes "$out")

  if (( rc != 0 )); then
    echo ""
    msg "El dump falló (código $rc)" "ERROR"
    sed 's/^/     /' "$err_log" >&2 || true
    return "$rc"
  fi
  finish_bar "$cur" "$WATCH_ELAPSED"
  if [[ -s "$err_log" ]]; then
    sed 's/^/       ▲ /' "$err_log" | head -10
  fi
  if ! tail -c 200 "$out" | grep -q "Dump completed"; then
    msg "El archivo no termina con 'Dump completed': podría estar incompleto" "WARNING"
  fi

  # --- 3. Finalizar ---
  step 3 3 "Finalizando"
  if (( OPT_FIX_COLLATION )) && grep -q 'utf8mb4_unicode_520_ci' "$out"; then
    sed_file "$out" 's/utf8mb4_unicode_520_ci/utf8mb4_unicode_ci/g'
    (( NESTED )) || sub_ok "collation 520 → utf8mb4_unicode_ci"
  fi
  if (( OPT_GZIP )); then
    PARTIAL_FILE="${out}.gz"
    gzip_file "$out"
    out="${out}.gz"
    (( NESTED )) || sub_ok "comprimido con gzip"
  fi
  PARTIAL_FILE=""
  LAST_BACKUP="$out"

  local final_size elapsed=$(( SECONDS - t0 ))
  final_size=$(human_size "$(get_file_size_bytes "$out")")

  if (( NESTED )); then
    sub_ok "guardado: $(basename "$out")  ·  ${final_size}"
    return 0
  fi

  result_card ok "BACKUP COMPLETO" \
    "${TXT}$(rel_path "$out")${C0}" \
    "${DIM}${final_size}  ·  ${tables} tablas  ·  $(fmt_time "$elapsed")  ·  $(now_local '%Y-%m-%d %H:%M') (${TZ_LOCAL})${C0}"
}

# =============================================================================
# SECTION: LIST
# =============================================================================

list_backup_files() {
  # más recientes primero
  find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' \) \
    ! -name '.*' -printf '%T@\t%p\n' 2>/dev/null | sort -rn | cut -f2-
}

# print_backup_row N archivo
print_backup_row() {
  local n="$1" f="$2" name tagc=""
  name=$(basename "$f")
  [[ "$name" == *pre-restore* ]] && tagc="${DIM}"
  printf "   ${ACC}%3s${C0}  ${tagc:-$TXT}%-52s${C0} ${DIM}%9s  %s${C0}\n" \
    "$n" "$name" "$(human_size "$(get_file_size_bytes "$f")")" \
    "$(TZ="$TZ_LOCAL" date -r "$f" '+%d/%m %H:%M')"
}

do_list() {
  local files=() f i=1
  mapfile -t files < <(list_backup_files)
  echo ""
  if (( ${#files[@]} == 0 )); then
    msg "No hay backups en $(rel_path "$BACKUP_DIR")" "WARNING"
    return 0
  fi
  printf " ${BOLD}Backups${C0} ${DIM}(%d)${C0}\n" "${#files[@]}"
  for f in "${files[@]}"; do print_backup_row "$i" "$f"; ((i++)); done
}

# =============================================================================
# SECTION: DELETE / PRUNE
# =============================================================================

# remove_backups archivo...  → confirma y borra
remove_backups() {
  local files=("$@") f total=0
  (( ${#files[@]} > 0 )) || { msg "Nada que borrar." "DIM"; return 0; }
  echo ""
  printf " ${BOLD}Se borrarán${C0} ${DIM}(%d)${C0}\n" "${#files[@]}"
  for f in "${files[@]}"; do
    total=$(( total + $(get_file_size_bytes "$f") ))
    printf "   ${ERR}✖${C0}  ${TXT}%-52s${C0} ${DIM}%9s${C0}\n" "$(basename "$f")" "$(human_size "$(get_file_size_bytes "$f")")"
  done
  echo ""
  if (( ! OPT_YES )); then
    local ans
    read -r -p "$(echo -e " ${ACC}›${C0} ¿borrar ${#files[@]} archivo(s), $(human_size "$total")? ${DIM}[s/N]${C0} ")" ans || true
    [[ "$ans" =~ ^[sSyY]$ ]] || { msg "Cancelado, no se borró nada." "DIM"; return 0; }
  fi
  local ok=0
  for f in "${files[@]}"; do
    rm -f -- "$f" && ok=$(( ok + 1 ))
  done
  result_card ok "BACKUPS BORRADOS" "${DIM}${ok} archivo(s)  ·  $(human_size "$total") liberados${C0}"
}

# do_delete [archivo...]
#   sin argumentos → lista numerada; acepta "1 3 5", "2-4", "pre" (pre-restore),
#   "old" (más de BACKUP_RETENTION_DAYS días) o "todo"
do_delete() {
  local selected=() f
  if (( $# > 0 )); then
    for f in "$@"; do
      [[ -f "$f" ]] || { [[ -f "$BACKUP_DIR/$f" ]] && f="$BACKUP_DIR/$f"; }
      [[ -f "$f" ]] || die "No existe: $f"
      [[ "$f" == *.sql || "$f" == *.sql.gz ]] || die "Solo se borran .sql / .sql.gz: $f"
      selected+=("$(readlink -f "$f")")
    done
    remove_backups "${selected[@]}"
    return
  fi

  local files=() i=1 choice days
  mapfile -t files < <(list_backup_files)
  if (( ${#files[@]} == 0 )); then
    echo ""; msg "No hay backups en $(rel_path "$BACKUP_DIR")" "WARNING"; return 0
  fi
  days=$(retention_days)
  echo ""
  printf " ${BOLD}Borrar backups${C0} ${DIM}(%d)${C0}\n" "${#files[@]}"
  for f in "${files[@]}"; do print_backup_row "$i" "$f"; ((i++)); done
  echo ""
  echo -e "   ${DIM}números: 1 3 5 · rango: 2-4 · pre = copias pre-restore · old = más de ${days} días · todo${C0}"
  read -r -p "$(echo -e " ${ACC}›${C0} ¿cuáles? ${DIM}[Enter = cancelar]${C0} ")" choice || true
  [[ -n "${choice// /}" ]] || { msg "Cancelado." "DIM"; return 0; }

  local -A pick=()
  local tok a b k
  for tok in ${choice//,/ }; do
    case "$tok" in
      todo|all|"*") for k in "${!files[@]}"; do pick[$k]=1; done ;;
      pre)          for k in "${!files[@]}"; do [[ "${files[$k]}" == *pre-restore* ]] && pick[$k]=1; done ;;
      old)          while IFS= read -r f; do
                      for k in "${!files[@]}"; do [[ "${files[$k]}" == "$f" ]] && pick[$k]=1; done
                    done < <(old_backup_files "$days") ;;
      *-*)          a=${tok%-*}; b=${tok#*-}
                    [[ "$a" =~ ^[0-9]+$ && "$b" =~ ^[0-9]+$ ]] || die "Rango no válido: $tok"
                    for ((k = a; k <= b; k++)); do
                      (( k >= 1 && k <= ${#files[@]} )) || die "Fuera de rango: $k"
                      pick[$((k - 1))]=1
                    done ;;
      *)            [[ "$tok" =~ ^[0-9]+$ ]] && (( tok >= 1 && tok <= ${#files[@]} )) || die "Opción no válida: $tok"
                    pick[$((tok - 1))]=1 ;;
    esac
  done
  for k in "${!files[@]}"; do [[ -n "${pick[$k]:-}" ]] && selected+=("${files[$k]}"); done
  remove_backups "${selected[@]}"
}

retention_days() {
  local d
  d=$(env_get BACKUP_RETENTION_DAYS)
  [[ "$d" =~ ^[0-9]+$ ]] && (( d >= 1 )) || d=7
  echo "$d"
}

# backups con más de N días (por fecha de modificación)
old_backup_files() {
  find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' \) \
    ! -name '.*' -mtime +"$(( $1 - 1 ))" 2>/dev/null | sort
}

do_prune() {
  local days files=()
  days=$(retention_days)
  mapfile -t files < <(old_backup_files "$days")
  echo ""
  msg "Retención: ${BOLD}${days}${C0} días ${DIM}(BACKUP_RETENTION_DAYS)${C0}"
  if (( ${#files[@]} == 0 )); then
    msg "No hay backups con más de ${days} días." "SUCCESS"
    return 0
  fi
  remove_backups "${files[@]}"
}

# =============================================================================
# SECTION: RESTORE
# =============================================================================

choose_backup_file() {
  local files=() f i=1 choice
  mapfile -t files < <(list_backup_files)
  (( ${#files[@]} > 0 )) || die "No hay backups en $BACKUP_DIR. Indica un archivo: restore RUTA.sql"
  {
    echo ""
    printf " ${BOLD}Elige el backup${C0}\n"
    for f in "${files[@]}"; do print_backup_row "$i" "$f"; ((i++)); done
    echo ""
  } >&2
  read -r -p "$(echo -e " ${ACC}›${C0} número ${DIM}[1, q=salir]${C0} ")" choice || true
  [[ "$choice" == "q" ]] && return 0
  choice="${choice:-1}"
  [[ "$choice" =~ ^[0-9]+$ ]] && (( choice >= 1 && choice <= ${#files[@]} )) || die "Opción no válida"
  printf '%s' "${files[$((choice - 1))]}"
}

do_restore() {
  local src="${1:-}"
  if [[ -z "$src" ]]; then
    src=$(choose_backup_file) || true
    [[ -n "$src" ]] || return 0
  fi
  [[ -f "$src" ]] || { [[ -f "$BACKUP_DIR/$src" ]] && src="$BACKUP_DIR/$src"; }
  [[ -f "$src" && -r "$src" ]] || die "No se encontró o no se puede leer: $src"
  src=$(readlink -f "$src")
  local t0=$SECONDS
  local total_steps=4
  (( OPT_SAFETY_BACKUP )) || total_steps=3
  local n=0

  echo ""
  kv "archivo" "$(rel_path "$src")  ·  $(human_size "$(get_file_size_bytes "$src")")"
  echo ""
  msg "Se ${WARN}reemplazará${C0} la base ${BOLD}${DB_NAME}${C0} con este backup." "WARNING"
  if (( ! OPT_YES )); then
    local ans
    read -r -p "$(echo -e " ${ACC}›${C0} escribe ${BOLD}${DB_NAME}${C0} para confirmar: ")" ans || true
    [[ "$ans" == "$DB_NAME" ]] || { msg "Cancelado, no se tocó nada." "DIM"; return 0; }
  fi

  # --- Backup de seguridad ---
  if (( OPT_SAFETY_BACKUP )); then
    step $((++n)) "$total_steps" "Backup de seguridad"
    local tables
    tables=$(count_tables)
    if [[ "$tables" =~ ^[0-9]+$ ]] && (( tables > 0 )); then
      local keep_gzip=$OPT_GZIP
      OPT_GZIP=1; NESTED=1
      do_backup "pre-restore" || { NESTED=0; OPT_GZIP=$keep_gzip; die "No se pudo hacer el backup de seguridad; restore cancelado"; }
      NESTED=0; OPT_GZIP=$keep_gzip
    else
      sub "base vacía o inexistente: no hace falta"
    fi
  fi

  # --- Preparar SQL ---
  step $((++n)) "$total_steps" "Preparando SQL"
  local tmp err_log
  tmp=$(mktemp "${BACKUP_DIR}/.restore.XXXXXX"); TMP_FILES+=("$tmp")
  err_log=$(mktemp "${BACKUP_DIR}/.restore_err.XXXXXX"); TMP_FILES+=("$err_log")
  if [[ "$src" == *.gz ]]; then
    gzip -dc "$src" > "$tmp"
    sub_ok "descomprimido"
  else
    cp "$src" "$tmp"
  fi
  # - NO_AUTO_CREATE_USER no existe en MySQL 8 / MariaDB moderno (solo en sentencias SET sql_mode,
  #   nunca en los datos)
  # - Quitar CREATE/DROP DATABASE y USE para que importe en la BD del .env
  #   aunque el dump venga de otra base (ej. backups hechos con --databases)
  # - Quitar la línea "sandbox mode" de dumps de MariaDB nuevos
  sed_file "$tmp" -E \
    -e '/^(\/\*![0-9]+ ?)?SET .*sql_mode/I{s/,NO_AUTO_CREATE_USER//g; s/NO_AUTO_CREATE_USER,?//g}' \
    -e '/^\/\*![0-9]+ ?(CREATE|DROP) DATABASE /d' \
    -e '/^(CREATE|DROP) DATABASE /d' \
    -e '/^USE `[^`]*`;$/d' \
    -e '1{/enable the sandbox mode/d}'
  local total
  total=$(get_file_size_bytes "$tmp")
  sub_ok "limpio (sql_mode, CREATE/USE DATABASE)  ·  $(human_size "$total")"

  # --- Recrear base ---
  step $((++n)) "$total_steps" "Recreando ${DB_NAME}"
  dexec "$CLIENT_BIN" --user="$DB_USER" -e \
    "DROP DATABASE IF EXISTS \`${DB_NAME}\`; CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
    || die "No se pudo recrear la base de datos (¿permisos del usuario '$DB_USER'?)"
  sub_ok "utf8mb4 / utf8mb4_unicode_ci"

  # --- Importar ---
  step $((++n)) "$total_steps" "Importando"
  local init_cmd="SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION', SESSION foreign_key_checks=0, SESSION unique_checks=0"
  dexec_i "$CLIENT_BIN" --user="$DB_USER" --default-character-set=utf8mb4 \
    --max-allowed-packet=1G --init-command="$init_cmd" "$DB_NAME" \
    < "$tmp" 2> "$err_log" &
  local pid=$!
  watch_progress "$pid" fd "" "$total"
  local rc=0
  wait "$pid" || rc=$?
  if (( rc != 0 )); then
    echo ""
    sed 's/^/       /' "$err_log" | head -8 >&2 || true
    local lines=("${DIM}la base quedó a medio importar${C0}")
    (( OPT_SAFETY_BACKUP )) && [[ -n "$LAST_BACKUP" ]] && \
      lines+=("Volver atrás: ${TXT}./${SCRIPT_NAME} restore $(basename "$LAST_BACKUP")${C0}")
    result_card fail "RESTORE FALLIDO (código $rc)" "${lines[@]}"
    return "$rc"
  fi
  finish_bar "$total" "$WATCH_ELAPSED"
  if [[ -s "$err_log" ]]; then
    sed 's/^/       ▲ /' "$err_log" | head -10
  fi

  local tables_after lines=()
  tables_after=$(count_tables)
  lines+=("${TXT}${DB_NAME}${C0} ${DIM}←${C0} ${TXT}$(basename "$src")${C0}")
  lines+=("${DIM}${tables_after} tablas  ·  $(human_size "$total")  ·  $(fmt_time $(( SECONDS - t0 )))${C0}")
  (( OPT_SAFETY_BACKUP )) && [[ -n "$LAST_BACKUP" ]] && \
    lines+=("${DIM}copia previa: $(basename "$LAST_BACKUP")${C0}")
  result_card ok "RESTORE COMPLETO" "${lines[@]}"
}

# =============================================================================
# SECTION: Menú interactivo
# =============================================================================

menu() {
  OPT_PAUSE=1
  local opt
  while true; do
    echo ""
    printf "   ${ACC}1${C0}  Backup             ${DIM}.sql${C0}\n"
    printf "   ${ACC}2${C0}  Backup comprimido  ${DIM}.sql.gz${C0}\n"
    printf "   ${ACC}3${C0}  Restaurar\n"
    printf "   ${ACC}4${C0}  Listar backups\n"
    printf "   ${ACC}5${C0}  Borrar backups\n"
    printf "   ${DIM}0  Salir${C0}\n"
    echo ""
    read -r -p "$(echo -e " ${ACC}›${C0} ")" opt || exit 0
    case "$opt" in
      1) OPT_GZIP=0; header "backup";  do_backup || true; pause_continue ;;
      2) OPT_GZIP=1; header "backup";  do_backup || true; pause_continue ;;
      3) header "restore"; do_restore "" || true; pause_continue ;;
      4) do_list; pause_continue ;;
      5) do_delete || true; pause_continue ;;
      0|q|"") echo ""; exit 0 ;;
      *) msg "Opción no válida" "WARNING" ;;
    esac
  done
}

# =============================================================================
# SECTION: Main
# =============================================================================

parse_args() {
  while (( $# )); do
    case "$1" in
      backup|restore|list|menu|delete|prune)
        [[ -z "$ACTION" ]] || die "Solo un comando a la vez"
        ACTION="$1" ;;
      -e|--env)        ENV_FILE="${2:?Falta valor para $1}"; shift ;;
      -c|--container)  OPT_CONTAINER="${2:?Falta valor para $1}"; shift ;;
      -d|--database)   OPT_DATABASE="${2:?Falta valor para $1}"; shift ;;
      -u|--user)       OPT_USER_MODE="${2:?Falta valor para $1}"; shift ;;
      -o|--output)     OPT_OUTPUT_DIR="${2:?Falta valor para $1}"; shift ;;
      -z|--gzip)       OPT_GZIP=1 ;;
      -y|--yes)        OPT_YES=1 ;;
      --no-fix-collation) OPT_FIX_COLLATION=0 ;;
      --no-safety-backup) OPT_SAFETY_BACKUP=0 ;;
      -h|--help)       usage; exit 0 ;;
      -*)              usage >&2; die "Opción desconocida: $1" ;;
      *)
        if [[ "$ACTION" == "restore" && -z "$RESTORE_FILE" ]]; then
          RESTORE_FILE="$1"
        elif [[ "$ACTION" == "delete" ]]; then
          DELETE_FILES+=("$1")
        else
          usage >&2; die "Argumento inesperado: $1"
        fi ;;
    esac
    shift
  done
  ACTION="${ACTION:-menu}"
}

main() {
  parse_args "$@"
  header "$ACTION"
  prepare
  case "$ACTION" in
    backup)  do_backup ;;
    restore) do_restore "$RESTORE_FILE" ;;
    list)    do_list ;;
    delete)  do_delete ${DELETE_FILES[@]+"${DELETE_FILES[@]}"} ;;
    prune)   do_prune ;;
    menu)    menu ;;
  esac
  echo ""
}

main "$@"
