#!/usr/bin/env bash
# =============================================================================
# util_wordpress_final.sh · Administración de WordPress
#
# Uso:  ./util_wordpress_final.sh [--path DIR] [--env ARCHIVO | --no-env]
#
# Nada es obligatorio para arrancar: si falta el .env, el sitio, la base de
# datos o PHP, se puede omitir y solo se atenúan las opciones que lo necesitan.
# =============================================================================

set -euo pipefail
export LC_ALL="C.UTF-8"

SCRIPT_VERSION="4.0.1"
WP_VERSION="${WP_VERSION:-6.8.1}" # versión para la opción 2 (p.ej. WP_VERSION=6.9 ./script.sh)

PATH_SCRIPT=$(readlink -f "${BASH_SOURCE[0]}")
SCRIPT_NAME=$(basename "$PATH_SCRIPT")
CURRENT_DIR=$(dirname "$PATH_SCRIPT")
ROOT_PATH=$(dirname "$CURRENT_DIR")
BACKUP_ROOT="${ROOT_PATH}/my_resource"
PATH_TEMP="${ROOT_PATH}/tmp"
LOG_FILE="${CURRENT_DIR}/logs/${SCRIPT_NAME%.sh}_$(date +%Y%m%d_%H%M%S).log"
CURRENT_USER=$(id -un)
CURRENT_PC_NAME=$(hostname 2>/dev/null || uname -n)

# Estado (lo rellena setup)
SO_SYSTEM="" PATH_ENV="" PATH_DOMAIN="" PHP_BIN="" PHP_VERSION_TXT=""
DB_HOST="" DB_PORT="" DB_SOCKET="" DB_USER="" DB_PASSWORD="" DB_NAME="" DB_SOURCE="omitida"
TABLE_PREFIX="wp_" PATH_MYSQL="" PATH_MYSQL_DUMP="" PATH_CONFIG_MYSQL=""
DB_STATE="off" # off | fail | ok
SSL_OPTION=() DUMP_EXTRA=() WP_CLI_FLAGS=()
ARG_ENV="" ARG_PATH="" ARG_NO_ENV=0

# =============================================================================
# SECTION: Interfaz
# =============================================================================

if [[ -t 1 && -z "${NO_COLOR:-}" ]]; then
  R=$'\e[0m' B=$'\e[1m'
  CYAN=$'\e[38;5;51m' PINK=$'\e[38;5;201m' LIME=$'\e[38;5;118m'
  GOLD=$'\e[38;5;220m' RED=$'\e[38;5;203m'
  # TXT texto principal · DIM secundario · LBL etiquetas · OFF no disponible · LINE separadores
  TXT=$'\e[1;38;5;231m' DIM=$'\e[38;5;252m' LBL=$'\e[38;5;117m' OFF=$'\e[38;5;246m' LINE=$'\e[38;5;244m'
else
  R="" B="" CYAN="" PINK="" LIME="" GOLD="" RED="" DIM="" TXT="" LBL="" OFF="" LINE=""
fi

msg() {
  case "${2:-OTHER}" in
    INFO) printf '  %s›%s %s%s%s\n' "$CYAN" "$R" "$TXT" "$1" "$R" ;;
    SUCCESS) printf '  %s✔%s %s%s%s\n' "$LIME" "$R" "$TXT" "$1" "$R" ;;
    WARNING) printf '  %s▲%s %s%s%s\n' "$GOLD" "$R" "$TXT" "$1" "$R" ;;
    ERROR) printf '  %s✖ %s%s\n' "$RED" "$1" "$R" >&2 ;;
    *) printf '    %s\n' "$1" ;;
  esac
}

log_to_file() {
  # PET5 = UTC-5 (hora de Perú); funciona aunque no esté instalado tzdata
  { mkdir -p "$(dirname "$LOG_FILE")" &&
    echo "[$(TZ=PET5 date '+%Y-%m-%d %H:%M:%S')] [$1] $2" >>"$LOG_FILE"; } 2>/dev/null || true
}

clear_screen() { [[ -t 1 ]] && clear 2>/dev/null || true; }
rule() { printf '  %s%s%s\n' "$LINE" "──────────────────────────────────────────────────────────────" "$R"; }
title() { printf '\n  %s%s▌ %s%s\n' "$B" "$PINK" "$1" "$R"; rule; }
item() { printf '  %s%3s%s  %s%s%s\n' "$CYAN" "$1" "$R" "$TXT" "$2" "$R"; }
field() { printf '  %s%s%s %s%s%s\n' "$LBL" "$(pad "$1" "${3:-12}")" "$R" "$TXT" "$2" "$R"; }

# ask VARIABLE "texto" [valor por defecto]. Devuelve 1 si se cierra la entrada.
ask() {
  local __in=""
  printf '  %s❯%s %s%s%s ' "$PINK" "$R" "$TXT" "$2" "$R"
  IFS= read -r __in || { echo; return 1; }
  printf -v "$1" '%s' "${__in:-${3:-}}"
}

confirm() {
  local ans=""
  ask ans "$1 (s/N):" || return 1
  [[ "$ans" == [sS] ]]
}

# Para acciones que borran datos: hay que escribir el nombre exacto
confirm_name() {
  local ans=""
  msg "$1" WARNING
  ask ans "Escribe ${B}$2${R} para continuar:" || return 1
  [[ "$ans" == "$2" ]] && return 0
  msg "Cancelado, no se cambió nada" INFO
  return 1
}

# Rellena con espacios contando caracteres (printf cuenta bytes y descuadra las tildes)
pad() {
  local n=$(($2 - ${#1}))
  ((n < 0)) && n=0
  printf '%s%*s' "$1" "$n" ""
}

# =============================================================================
# SECTION: Detección y lectura de configuración
# =============================================================================

detect_system() {
  if [[ -f /data/data/com.termux/files/usr/bin/pkg ]]; then
    echo termux
  elif [[ -n "${MSYSTEM:-}" ]]; then
    echo gitbash
  elif grep -qi microsoft /proc/version 2>/dev/null; then
    echo wsl
  elif [[ -f /etc/os-release ]]; then
    (. /etc/os-release && echo "${ID:-linux}")
  else
    echo unknown
  fi
}

# Lee KEY=valor de un .env (respeta '=' dentro del valor y quita comillas envolventes)
find_env() {
  local line value=""
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    if [[ "$line" =~ ^[[:space:]]*(export[[:space:]]+)?"$1"[[:space:]]*=[[:space:]]*(.*)$ ]]; then
      value="${BASH_REMATCH[2]}"
      break
    fi
  done <"$2"
  value="${value%"${value##*[![:space:]]}"}"
  if [[ "$value" =~ ^\"(.*)\"$ || "$value" =~ ^\'(.*)\'$ ]]; then value="${BASH_REMATCH[1]}"; fi
  printf '%s' "$value"
}

# Lee define('X', 'valor') con o sin espacios, comillas simples o dobles,
# y también getenv_docker('VAR', 'defecto') de la imagen oficial de Docker.
get_wp_var() {
  local line rest var q="['\"]"
  line=$(grep -E "^[[:space:]]*define\([[:space:]]*${q}$2${q}" "$1" | head -n 1) || true
  [[ -z "$line" ]] && return 0
  rest="${line#*,}"
  rest="${rest#"${rest%%[![:space:]]*}"}"
  if [[ "$rest" =~ ^getenv(_docker)?\([[:space:]]*${q}([A-Za-z0-9_]+)${q}([[:space:]]*,[[:space:]]*${q}(.*)${q})?[[:space:]]*\) ]]; then
    var="${BASH_REMATCH[2]}"
    rest="${BASH_REMATCH[4]:-}"
    printf '%s' "${!var:-$rest}"
  elif [[ "$rest" =~ ^\'(([^\'\\]|\\.)*)\' || "$rest" =~ ^\"(([^\"\\]|\\.)*)\" ]]; then
    rest="${BASH_REMATCH[1]}"
    rest="${rest//\\\'/\'}"
    rest="${rest//\\\"/\"}"
    printf '%s' "${rest//\\\\/\\}"
  fi
}

# Lista (una por línea) las carpetas con wp-config.php en los sitios habituales
find_wp_sites() {
  local base
  local -a bases=()
  for base in "$PWD" "$(dirname "$PWD")" "$ROOT_PATH" "${HOME:-}" /var/www /home; do
    [[ -n "$base" && "$base" != "/" && -d "$base" ]] && bases+=("$base")
  done
  { find "${bases[@]}" -maxdepth 4 \
    \( -name wp-content -o -name wp-admin -o -name wp-includes -o -name node_modules \
    -o -name .git -o -name '*backup*' -o -name my_resource -o -name tmp \) -prune \
    -o -type f -name wp-config.php -print 2>/dev/null || true; } |
    while IFS= read -r base; do dirname "$(readlink -f "$base")"; done | awk '!seen[$0]++'
}

search_php_bin() {
  local v path
  for v in 83 82 81 84 85 80 74; do
    for path in "/opt/alt/php${v}/usr/bin/php" "/usr/local/lsws/lsphp${v}/bin/php"; do
      [[ -x "$path" ]] && { echo "$path"; return 0; }
    done
  done
  command -v php 2>/dev/null
}

# =============================================================================
# SECTION: Arranque (cada paso se puede omitir)
# =============================================================================

setup_env() {
  local f opt=""
  PATH_ENV=""
  [[ $ARG_NO_ENV -eq 1 ]] && return 0

  for f in "$ARG_ENV" "${CURRENT_DIR}/.env.development" "${CURRENT_DIR}/.env"; do
    if [[ -n "$f" && -f "$f" && -r "$f" ]]; then
      PATH_ENV=$(readlink -f "$f")
      msg "Configuración: ${PATH_ENV}" SUCCESS
      return 0
    fi
  done

  # Con --path ya sabemos qué sitio usar: no hace falta preguntar
  [[ -n "$ARG_PATH" && -z "$ARG_ENV" ]] && return 0

  msg "No se encontró ${ARG_ENV:-.env.development en ${CURRENT_DIR}}" WARNING
  while true; do
    item 1 "Omitir y usar wp-config.php ${R}${DIM}[Enter]${R}"
    item 2 "Indicar la ruta de otro .env"
    item 0 "Salir"
    ask opt "" 1 || exit 0
    case "$opt" in
      1) msg ".env omitido" INFO; return 0 ;;
      2)
        ask f "Ruta del .env:" || exit 0
        f="${f/#\~/${HOME:-}}"
        if [[ -f "$f" && -r "$f" ]]; then
          PATH_ENV=$(readlink -f "$f")
          return 0
        fi
        msg "No existe o no se puede leer: ${f}" ERROR
        ;;
      0) exit 0 ;;
      *) msg "Opción no válida" ERROR ;;
    esac
  done
}

setup_site() {
  local configured="" opt="" i dir
  local -a sites=()
  PATH_DOMAIN=""

  if [[ -n "$ARG_PATH" ]]; then
    configured=$(realpath -m "$ARG_PATH")
  elif [[ -n "$PATH_ENV" ]]; then
    dir=$(find_env APACHE_PUBLIC_ROOT "$PATH_ENV")
    if [[ "$dir" == /* && -d "$dir" ]]; then
      configured=$(realpath -m "$dir")
    elif [[ -n "$dir" ]]; then
      configured=$(realpath -m "${ROOT_PATH}/${dir}")
    fi
  fi

  if [[ -n "$configured" && -f "${configured}/wp-config.php" ]]; then
    PATH_DOMAIN="$configured"
    return 0
  fi
  [[ -n "$configured" ]] && msg "Sin wp-config.php en ${configured}" WARNING

  msg "Buscando sitios WordPress..." INFO
  mapfile -t sites < <(find_wp_sites)
  # Carpeta configurada pero aún vacía: sirve para una instalación nueva
  [[ -n "$configured" && -d "$configured" ]] && sites+=("$configured")

  if [[ ${#sites[@]} -eq 1 ]]; then
    PATH_DOMAIN="${sites[0]}"
    msg "Sitio: ${PATH_DOMAIN}" SUCCESS
    return 0
  fi

  if [[ ${#sites[@]} -eq 0 ]]; then
    msg "No se encontró ningún WordPress" WARNING
    [[ $EUID -ne 0 ]] && msg "Si el sitio pertenece a otro usuario, prueba con sudo" INFO
  fi

  while true; do
    for i in "${!sites[@]}"; do item "$((i + 1))" "${sites[$i]}"; done
    item r "Escribir la ruta"
    item 0 "Omitir (continuar sin sitio)"
    ask opt "Sitio:" || exit 0
    case "$opt" in
      0) return 0 ;;
      r | R)
        ask dir "Ruta de la carpeta:" || exit 0
        dir="${dir/#\~/${HOME:-}}"
        if [[ -n "$dir" && -d "$dir" ]]; then
          PATH_DOMAIN=$(realpath -m "$dir")
          return 0
        fi
        msg "La carpeta no existe: ${dir}" ERROR
        ;;
      *)
        if [[ "$opt" =~ ^[0-9]{1,4}$ ]] && ((10#$opt >= 1 && 10#$opt <= ${#sites[@]})); then
          PATH_DOMAIN="${sites[$((10#$opt - 1))]}"
          return 0
        fi
        msg "Opción no válida" ERROR
        ;;
    esac
  done
}

load_db_env() {
  DB_HOST=$(find_env MYSQL_HOST "$PATH_ENV")
  DB_PORT=$(find_env MYSQL_PORT "$PATH_ENV")
  DB_USER=$(find_env MYSQL_USER_ROOT "$PATH_ENV")
  DB_PASSWORD=$(find_env MYSQL_ROOT_PASSWORD_WINDOWS "$PATH_ENV")
  DB_NAME=$(find_env MYSQL_DATABASE "$PATH_ENV")
  DB_SOURCE=".env"
}

load_db_wp() {
  local cfg="${PATH_DOMAIN}/wp-config.php"
  DB_HOST=$(get_wp_var "$cfg" DB_HOST)
  DB_USER=$(get_wp_var "$cfg" DB_USER)
  DB_PASSWORD=$(get_wp_var "$cfg" DB_PASSWORD)
  DB_NAME=$(get_wp_var "$cfg" DB_NAME)
  DB_SOURCE="wp-config.php"
}

load_db_manual() {
  ask DB_HOST "Host [localhost]:" localhost || return 0
  ask DB_PORT "Puerto [3306]:" 3306 || return 0
  ask DB_USER "Usuario:" || return 0
  printf '  %s❯%s Contraseña: ' "$PINK" "$R"
  IFS= read -rs DB_PASSWORD || true
  echo
  ask DB_NAME "Base de datos:" || return 0
  DB_SOURCE="manual"
}

setup_db_vars() {
  local opt="" cfg="" has_env=0 has_wp=0
  DB_HOST="" DB_PORT="" DB_SOCKET="" DB_USER="" DB_PASSWORD="" DB_NAME="" DB_SOURCE="omitida" TABLE_PREFIX="wp_"

  [[ -n "$PATH_DOMAIN" ]] && cfg="${PATH_DOMAIN}/wp-config.php"
  if [[ -n "$cfg" && -f "$cfg" ]]; then
    if [[ -r "$cfg" ]]; then
      has_wp=1
      opt=$(sed -nE "s/^[[:space:]]*\\\$table_prefix[[:space:]]*=[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$cfg" | head -n 1)
      TABLE_PREFIX="${opt:-wp_}"
    else
      msg "Sin permiso para leer ${cfg} (prueba con sudo)" WARNING
    fi
  fi
  [[ -n "$PATH_ENV" && -n "$(find_env MYSQL_DATABASE "$PATH_ENV")" ]] && has_env=1

  if ((has_env && has_wp)); then
    msg "¿De dónde tomo la base de datos?" INFO
    item 1 ".env ${R}${DIM}${PATH_ENV}${R}"
    item 2 "wp-config.php ${R}${DIM}[Enter]${R}"
    item 0 "Omitir"
    ask opt "" 2 || exit 0
    case "$opt" in
      1) load_db_env ;;
      0) return 0 ;;
      *) load_db_wp ;;
    esac
  elif ((has_wp)); then
    load_db_wp
  elif ((has_env)); then
    load_db_env
  fi

  if [[ -z "$DB_NAME" || -z "$DB_USER" ]]; then
    msg "No hay datos de base de datos" WARNING
    item 1 "Omitir ${R}${DIM}[Enter]${R}"
    item 2 "Escribirlos a mano"
    ask opt "" 1 || exit 0
    [[ "$opt" == 2 ]] && load_db_manual
  fi

  # WordPress admite host:puerto y host:/ruta/al/socket en DB_HOST
  if [[ "$DB_HOST" =~ ^([^:]*):(/.+)$ ]]; then
    DB_HOST="${BASH_REMATCH[1]:-localhost}" DB_SOCKET="${BASH_REMATCH[2]}"
  elif [[ "$DB_HOST" =~ ^([^:]+):([0-9]+)$ ]]; then
    DB_HOST="${BASH_REMATCH[1]}" DB_PORT="${BASH_REMATCH[2]}"
  fi
  DB_HOST="${DB_HOST:-localhost}" DB_PORT="${DB_PORT:-3306}"

  if [[ -n "$DB_NAME" && ! "$DB_NAME" =~ ^[A-Za-z0-9_.$-]+$ ]]; then
    msg "Nombre de base de datos no admitido: ${DB_NAME}" ERROR
    DB_NAME=""
  fi
  return 0
}

setup_php() {
  PHP_VERSION_TXT=""
  PHP_BIN=$(search_php_bin) || PHP_BIN=""
  if [[ -z "$PHP_BIN" ]]; then
    msg "PHP no encontrado: las opciones de WP-CLI quedan desactivadas" WARNING
    return 0
  fi
  PHP_VERSION_TXT=$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null) || true
  WP_CLI_FLAGS=("--path=${PATH_DOMAIN}")
  # WP-CLI exige --allow-root cuando se ejecuta como root
  [[ $EUID -eq 0 ]] && WP_CLI_FLAGS+=(--allow-root)
  return 0
}

cnf_escape() {
  local s="${1//\\/\\\\}"
  printf '%s' "${s//\"/\\\"}"
}

setup_mysql() {
  local bin help_txt laragon="C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin"
  DB_STATE="off" PATH_MYSQL="" PATH_MYSQL_DUMP="" SSL_OPTION=() DUMP_EXTRA=()
  [[ -z "$DB_NAME" || -z "$DB_USER" ]] && return 0

  for bin in mysql mariadb "${laragon}/mysql.exe"; do
    command -v "$bin" >/dev/null 2>&1 && { PATH_MYSQL="$bin"; break; }
  done
  for bin in mysqldump mariadb-dump "${laragon}/mysqldump.exe"; do
    command -v "$bin" >/dev/null 2>&1 && { PATH_MYSQL_DUMP="$bin"; break; }
  done
  if [[ -z "$PATH_MYSQL" || -z "$PATH_MYSQL_DUMP" ]]; then
    msg "Falta el cliente MySQL/MariaDB. Instálalo con: sudo apt install mariadb-client" WARNING
    return 0
  fi

  help_txt=$("$PATH_MYSQL" --no-defaults --help --verbose 2>/dev/null) || true
  if [[ "$help_txt" == *--ssl-mode* ]]; then
    SSL_OPTION=(--ssl-mode=DISABLED)
  else
    SSL_OPTION=(--ssl=0) # cliente MariaDB
  fi
  help_txt=$("$PATH_MYSQL_DUMP" --no-defaults --help --verbose 2>/dev/null) || true
  # mysqldump 8 contra un servidor MariaDB falla sin esto
  [[ "$help_txt" == *--column-statistics* ]] && DUMP_EXTRA+=(--column-statistics=0)

  # En /tmp y con permisos 600; se borra al salir
  [[ -n "$PATH_CONFIG_MYSQL" ]] && rm -f "$PATH_CONFIG_MYSQL"
  PATH_CONFIG_MYSQL=$(mktemp "${TMPDIR:-/tmp}/wpops.XXXXXX")
  chmod 600 "$PATH_CONFIG_MYSQL"
  {
    echo "[client]"
    echo "user=\"$(cnf_escape "$DB_USER")\""
    echo "password=\"$(cnf_escape "$DB_PASSWORD")\""
    if [[ -n "$DB_SOCKET" ]]; then
      echo "socket=\"${DB_SOCKET}\""
    else
      echo "host=\"${DB_HOST}\""
      echo "port=${DB_PORT}"
      echo "protocol=TCP"
    fi
  } >"$PATH_CONFIG_MYSQL"

  if db --connect-timeout=4 "$DB_NAME" -e "SELECT 1" >/dev/null 2>&1; then DB_STATE="ok"; else DB_STATE="fail"; fi
}

setup() {
  clear_screen
  title "WP//OPS  inicio"
  SO_SYSTEM=$(detect_system)
  setup_env
  setup_site
  setup_db_vars
  setup_php
  setup_mysql
  log_to_file INFO "Sitio: ${PATH_DOMAIN:-omitido} | BD: ${DB_NAME:-omitida} (${DB_STATE})"
}

# =============================================================================
# SECTION: Base de datos
# =============================================================================

db() { "$PATH_MYSQL" --defaults-file="$PATH_CONFIG_MYSQL" "${SSL_OPTION[@]}" "$@"; }

db_dump() { "$PATH_MYSQL_DUMP" --defaults-file="$PATH_CONFIG_MYSQL" "${SSL_OPTION[@]}" "${DUMP_EXTRA[@]+"${DUMP_EXTRA[@]}"}" --no-tablespaces "$@"; }

fn_check_conexion_db() {
  local out
  if out=$(db --connect-timeout=5 -N "$DB_NAME" -e "SELECT VERSION()" 2>&1); then
    msg "Conexión correcta (servidor ${out})" SUCCESS
    return 0
  fi
  msg "No se pudo conectar a la base de datos" ERROR
  msg "$out"
  field Host "${DB_HOST}:${DB_PORT}"
  field Usuario "$DB_USER"
  field Base "$DB_NAME"
  if [[ -z "$DB_SOCKET" ]] && command -v getent >/dev/null && ! getent hosts "$DB_HOST" >/dev/null; then
    msg "El host '${DB_HOST}' no se resuelve. Con Docker, usa el nombre del servicio (p.ej. mariadb)" WARNING
  fi
  return 1
}

# Exporta a un temporal y solo reemplaza el backup anterior si terminó bien
dump_to() {
  local dest="$1" part="$1.part"
  mkdir -p "$(dirname "$dest")"
  if ! (umask 077 && db_dump --databases "$DB_NAME" --routines --triggers --add-drop-database \
    --single-transaction --skip-lock-tables --default-character-set=utf8mb4 \
    --skip-set-charset --result-file="$part"); then
    rm -f "$part"
    msg "Falló la exportación. El backup anterior, si existía, sigue intacto" ERROR
    return 1
  fi
  sed -i -e 's/utf8mb4_unicode_520_ci/utf8mb4_unicode_ci/g' -e 's/utf8mb4_0900_ai_ci/utf8mb4_general_ci/g' "$part"
  mv -f "$part" "$dest"
  msg "SQL: ${dest} ($(du -h "$dest" | cut -f1))" SUCCESS
}

recreate_db() {
  db -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`; CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4;"
}

fn_backup_wordpress_db() {
  fn_check_conexion_db
  dump_to "${BACKUP_ROOT}/backup_db/backup_${DB_NAME}.sql"
}

fn_restore_wordpress_db() {
  local sql="${BACKUP_ROOT}/backup_db/backup_${DB_NAME}.sql" safety
  if [[ ! -r "$sql" ]]; then
    msg "No hay backup en ${sql}. Créalo con la opción 6" ERROR
    return 1
  fi
  field Backup "$sql"
  field Fecha "$(date -r "$sql" '+%Y-%m-%d %H:%M')"
  confirm_name "Se reemplazará todo el contenido de la base '${DB_NAME}'" "$DB_NAME" || return 0

  if db "$DB_NAME" -e "SELECT 1" >/dev/null 2>&1; then
    msg "Guardando antes el estado actual..." INFO
    safety="${BACKUP_ROOT}/backup_db/antes_de_restaurar_${DB_NAME}_$(date +%Y%m%d_%H%M%S).sql"
    dump_to "$safety"
  fi
  sed -i 's/utf8mb4_0900_ai_ci/utf8mb4_general_ci/g' "$sql"
  recreate_db
  msg "Importando..." INFO
  if ! db --default-character-set=utf8mb4 --comments "$DB_NAME" <"$sql"; then
    msg "Falló la importación${safety:+. El estado previo está en ${safety}}" ERROR
    return 1
  fi
  msg "Base de datos restaurada" SUCCESS
}

fn_create_wordpress_db() {
  confirm_name "Si la base '${DB_NAME}' existe, se BORRARÁ con todos sus datos" "$DB_NAME" || return 0
  recreate_db
  msg "Base de datos creada: ${DB_NAME}" SUCCESS
}

fn_check_mysql_permissions() {
  fn_check_conexion_db
  msg "Permisos del usuario actual" INFO
  db -N -e "SHOW GRANTS;" | sed -E "s/ IDENTIFIED BY PASSWORD '[^']*'//" # sin mostrar el hash
  msg "Usuarios del servidor" INFO
  db -e "SELECT User, Host FROM mysql.user;" 2>/dev/null ||
    msg "Este usuario no tiene permiso para listarlos" WARNING
}

fn_fix_action_scheduler() {
  local t="${TABLE_PREFIX}actionscheduler" found opt="" reset_sql
  local -a tables=("${t}_actions" "${t}_claims" "${t}_groups" "${t}_logs")
  local all="${t}_actions, ${t}_claims, ${t}_groups, ${t}_logs"

  fn_check_conexion_db
  found=$(db -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name IN ('${t}_actions','${t}_claims','${t}_groups','${t}_logs');")
  if [[ "$found" -ne 4 ]]; then
    msg "No están las tablas de Action Scheduler (${found}/4 con prefijo ${TABLE_PREFIX})" WARNING
    return 0
  fi

  item 1 "Ligera     resetear auto-increment"
  item 2 "Completa   limpiar tareas de más de 30 días y resetear"
  item 3 "Profunda   vaciar TODAS las tareas"
  item 0 "Cancelar"
  ask opt "" 0 || return 0
  [[ "$opt" == [123] ]] || { msg "Cancelado" INFO; return 0; }
  if [[ "$opt" == 3 ]]; then
    confirm "¿Eliminar TODAS las tareas programadas?" || { msg "Cancelado" INFO; return 0; }
  fi

  mkdir -p "${BACKUP_ROOT}/backup_db"
  local backup_file
  backup_file="${BACKUP_ROOT}/backup_db/action_scheduler_$(date +%Y%m%d_%H%M%S).sql"
  (umask 077 && db_dump --result-file="$backup_file" "$DB_NAME" "${tables[@]}")
  msg "Backup previo: ${backup_file}" SUCCESS

  reset_sql="SET @m = (SELECT IFNULL(MAX(action_id), 0) FROM ${t}_actions);
SET @s = CONCAT('ALTER TABLE ${t}_actions AUTO_INCREMENT = ', @m + 1);
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;"
  case "$opt" in
    1) db "$DB_NAME" -e "${reset_sql} OPTIMIZE TABLE ${t}_actions;" >/dev/null ;;
    2) db "$DB_NAME" -e "
DELETE FROM ${t}_actions WHERE status IN ('complete','failed','canceled') AND scheduled_date_gmt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY);
DELETE FROM ${t}_logs WHERE action_id NOT IN (SELECT action_id FROM ${t}_actions);
${reset_sql} OPTIMIZE TABLE ${all};" >/dev/null ;;
    3) db "$DB_NAME" -e "TRUNCATE ${t}_actions; TRUNCATE ${t}_claims; TRUNCATE ${t}_groups; TRUNCATE ${t}_logs;" ;;
  esac
  msg "Reparación completada" SUCCESS
  db "$DB_NAME" -e "SELECT status AS Estado, COUNT(*) AS Cantidad FROM ${t}_actions GROUP BY status;"
}

# =============================================================================
# SECTION: Sitio y archivos
# =============================================================================

wp_cli() { "$PHP_BIN" "${PATH_DOMAIN}/wp-cli.phar" "${WP_CLI_FLAGS[@]}" "$@"; }

download_wp_cli() {
  local dest="${PATH_DOMAIN}/wp-cli.phar"
  msg "Descargando WP-CLI..." INFO
  if curl -fsSL -o "${dest}.part" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar; then
    mv -f "${dest}.part" "$dest"
  else
    rm -f "${dest}.part"
    msg "No se pudo descargar WP-CLI" ERROR
    return 1
  fi
}

# Deja el directorio actual en el sitio y WP-CLI disponible
use_wp_cli() {
  cd "$PATH_DOMAIN"
  [[ -f wp-cli.phar ]] || download_wp_cli
}

fn_download_wp_cli() {
  cd "$PATH_DOMAIN"
  download_wp_cli
  wp_cli --version
  field WordPress "$(wp_cli core version 2>/dev/null || echo 'no instalado')"
}

sed_escape() { printf '%s' "$1" | sed -e 's/[\\&|]/\\&/g'; }
php_escape() {
  local s="${1//\\/\\\\}"
  printf '%s' "${s//\'/\\\'}"
}

generate_config_wp() {
  local cfg="${PATH_DOMAIN}/wp-config.php" host="$DB_HOST" key
  if [[ -n "$DB_SOCKET" ]]; then
    host="${DB_HOST}:${DB_SOCKET}"
  elif [[ "$DB_PORT" != 3306 ]]; then
    host="${DB_HOST}:${DB_PORT}"
  fi
  cp "${PATH_DOMAIN}/wp-config-sample.php" "$cfg"
  chmod 640 "$cfg"
  sed -i -e "s|'localhost'|'$(sed_escape "$(php_escape "$host")")'|" \
    -e "s|database_name_here|$(sed_escape "$DB_NAME")|" \
    -e "s|username_here|$(sed_escape "$(php_escape "$DB_USER")")|" \
    -e "s|password_here|$(sed_escape "$(php_escape "$DB_PASSWORD")")|" "$cfg"
  # Claves de seguridad únicas
  while grep -q 'put your unique phrase here' "$cfg"; do
    key=$(head -c 48 /dev/urandom | base64 -w0)
    sed -i "0,/put your unique phrase here/s||${key}|" "$cfg"
  done
  msg "wp-config.php creado con claves únicas" SUCCESS
}

fn_download_wordpress() {
  local work url="https://es.wordpress.org/wordpress-${WP_VERSION}-es_ES.tar.gz"

  case "$PATH_DOMAIN" in
    / | /home | /var | /var/www | /root | /etc | /usr | "${HOME:-/}" | "$ROOT_PATH" | "$CURRENT_DIR")
      msg "Por seguridad no se instala en ${PATH_DOMAIN}: se borraría su contenido" ERROR
      return 1
      ;;
  esac
  if [[ "${CURRENT_DIR}/" == "${PATH_DOMAIN}/"* ]]; then
    msg "Este script está dentro de ${PATH_DOMAIN} y se borraría. Muévelo antes" ERROR
    return 1
  fi
  if ! db --connect-timeout=5 -e "SELECT 1" >/dev/null; then
    msg "Sin conexión al servidor de base de datos; no se tocó nada" ERROR
    return 1
  fi

  field WordPress "$WP_VERSION"
  field Carpeta "$PATH_DOMAIN"
  field Base "$DB_NAME"
  confirm_name "Se BORRARÁN los archivos de esa carpeta y la base de datos '${DB_NAME}'" "$(basename "$PATH_DOMAIN")" || return 0

  # Primero se descarga y extrae; solo si todo va bien se borra lo anterior
  mkdir -p "$PATH_TEMP"
  work=$(mktemp -d "${PATH_TEMP}/wp.XXXXXX")
  # shellcheck disable=SC2064
  trap "rm -rf '${work}'" EXIT
  msg "Descargando WordPress ${WP_VERSION}..." INFO
  curl -fSL --progress-bar -o "${work}/wp.tar.gz" "$url"
  tar -xzf "${work}/wp.tar.gz" -C "$work"
  [[ -f "${work}/wordpress/wp-config-sample.php" ]]

  rm -rf "${PATH_DOMAIN:?}"/*
  cp -R "${work}/wordpress/." "${PATH_DOMAIN}/"
  generate_config_wp
  recreate_db
  msg "WordPress instalado. Abre el sitio en el navegador para terminar" SUCCESS
}

# copy_site DESTINO
copy_site() {
  if [[ "$1/" == "${PATH_DOMAIN}/"* ]]; then
    msg "El backup quedaría dentro del propio sitio (${PATH_DOMAIN}). Mueve el script fuera de esa carpeta" ERROR
    return 1
  fi
  mkdir -p "$1"
  msg "Copiando archivos..." INFO
  cp -a "${PATH_DOMAIN}/." "$1/"
  msg "Archivos: $1 ($(du -sh "$1" | cut -f1))" SUCCESS
}

fn_backup_wordpress() {
  copy_site "${BACKUP_ROOT}/backup_files/$(TZ=PET5 date +%Y-%m-%d_%H-%M)_$(basename "$PATH_DOMAIN")"
}

fn_backup_completo_wordpress() {
  local dest
  dest="${BACKUP_ROOT}/completo/$(TZ=PET5 date +%Y-%m-%d_%H-%M)_$(basename "$PATH_DOMAIN")"
  fn_check_conexion_db
  copy_site "$dest"
  dump_to "${dest}/backup_${DB_NAME}.sql"
}

# =============================================================================
# SECTION: WP-CLI
# =============================================================================

fn_update_wordpress_version() {
  use_wp_cli
  field Actual "$(wp_cli core version)"
  confirm "¿Actualizar WordPress a la última versión? Conviene hacer antes un backup (5)" || return 0
  wp_cli core update
  wp_cli core update-db
  msg "WordPress actualizado" SUCCESS
}

# "4,12", "woocommerce" o "3, wordfence" -> un nombre de plugin por línea, sin duplicados.
# Uso: resolve_plugin_selection "<entrada>" "${lista_mostrada[@]}"
resolve_plugin_selection() {
  local token bad=0 out=""
  local -a listed=("${@:2}") tokens=()
  IFS=',' read -ra tokens <<<"$1"
  for token in "${tokens[@]+"${tokens[@]}"}"; do
    token="${token//[[:space:]]/}"
    [[ -z "$token" ]] && continue
    if [[ "$token" =~ ^[0-9]+$ ]]; then
      if ((${#token} < 5 && 10#$token >= 1 && 10#$token <= ${#listed[@]})); then
        token="${listed[$((10#$token - 1))]}"
      else
        msg "Número inválido: ${token} (1-${#listed[@]})" ERROR
        bad=1
        continue
      fi
    fi
    out+="${token}"$'\n'
  done
  ((bad)) && return 1
  if [[ -z "$out" ]]; then
    msg "No se eligió ningún plugin" ERROR
    return 1
  fi
  printf '%s' "$out" | awk '!seen[$0]++'
}

# each_plugin "plugin1\nplugin2" comando...   (el nombre se añade tras el subcomando)
each_plugin() {
  local names="$1" action="$2" name ok=0 total=0
  shift 2
  while IFS= read -r name <&3; do
    total=$((total + 1))
    if wp_cli plugin "$action" "$name" "$@"; then
      ok=$((ok + 1))
    else
      msg "Falló: ${name}" ERROR
    fi
  done 3<<<"$names"
  msg "${ok} de ${total} completados" "$([[ $ok -eq $total ]] && echo SUCCESS || echo WARNING)"
  [[ $ok -eq $total ]]
}

fn_install_plugin() {
  local i input="" names
  local -a list=(
    advanced-database-cleaner-pro contact-form-7 wp-reset woocommerce-customizer
    elementor wpforms-lite elementskit-lite litespeed-cache bdthemes-prime-slider-lite
    pro-elements header-footer-elementor woocommerce perfect-woocommerce-brands
    woocommerce-direct-checkout wordfence wps-hide-login limit-login-attempts-reloaded
    loco-translate
  )
  use_wp_cli
  for i in "${!list[@]}"; do item "$((i + 1))" "${list[$i]}"; done
  ask input "Números o nombres separados por comas (ej: 1,3,akismet):" || return 0
  [[ -z "$input" || "$input" == 0 ]] && { msg "Cancelado" INFO; return 0; }
  names=$(resolve_plugin_selection "$input" "${list[@]}")
  each_plugin "$names" install --activate
}

fn_deactivate_plugin() {
  local i input="" names raw
  local -a list=()
  use_wp_cli
  raw=$(wp_cli plugin list --status=active --field=name)
  if [[ -z "$raw" ]]; then
    msg "No hay plugins activos" WARNING
    return 0
  fi
  mapfile -t list <<<"$raw"
  for i in "${!list[@]}"; do item "$((i + 1))" "${list[$i]}"; done
  item 0 "TODOS"
  ask input "Números o nombres separados por comas (Enter cancela):" || return 0
  [[ -z "$input" ]] && { msg "Cancelado" INFO; return 0; }
  if [[ "$input" == 0 ]]; then
    confirm "¿Desactivar TODOS los plugins?" || { msg "Cancelado" INFO; return 0; }
    wp_cli plugin deactivate --all
    return 0
  fi
  names=$(resolve_plugin_selection "$input" "${list[@]}")
  each_plugin "$names" deactivate
}

fn_list_plugins() {
  local opt=""
  use_wp_cli
  item 1 "Todos ${R}${DIM}[Enter]${R}"
  item 2 "Activos"
  item 3 "Inactivos"
  item 4 "Con actualización disponible"
  item 5 "Activos, con detalle"
  ask opt "" 1 || return 0
  echo
  case "$opt" in
    2) wp_cli plugin list --status=active ;;
    3) wp_cli plugin list --status=inactive ;;
    4) wp_cli plugin list --update=available ;;
    5) wp_cli plugin list --status=active --fields=name,title,version,update_version,auto_update ;;
    *) wp_cli plugin list ;;
  esac
}

fn_check_site_status() {
  use_wp_cli
  if wp_cli core is-installed; then
    msg "WordPress $(wp_cli core version) está instalado" SUCCESS
    field URL "$(wp_cli option get siteurl)"
  else
    msg "WordPress NO está instalado" WARNING
  fi
}

fn_update_all() {
  local rc=0
  use_wp_cli
  msg "Plugins" INFO
  wp_cli plugin update --all || rc=1
  msg "Temas" INFO
  wp_cli theme update --all || rc=1
  return $rc
}

# purge_if_active PLUGIN comando...
purge_if_active() {
  local plugin="$1"
  shift
  wp_cli plugin is-active "$plugin" 2>/dev/null || return 0
  msg "Limpiando ${plugin}..." INFO
  wp_cli "$@" || msg "No se pudo limpiar ${plugin}" WARNING
}

fn_flush_cache() {
  use_wp_cli
  wp_cli cache flush
  purge_if_active litespeed-cache litespeed-purge all
  purge_if_active w3-total-cache w3-total-cache flush all
  purge_if_active wp-rocket rocket clean --confirm
  purge_if_active wp-super-cache super-cache flush
  purge_if_active cache-enabler cache-enabler clear
  msg "Proceso de caché terminado" SUCCESS
}

fn_mantenimiento_wp_cli() {
  local rc=0
  cd "$PATH_DOMAIN"
  curl -fsSL -o wp-maintenance.sh https://raw.githubusercontent.com/cesar23/utils_dev/refs/heads/master/scripts/wordpress/mantenimiento-wp-cli.sh
  chmod 700 wp-maintenance.sh
  ./wp-maintenance.sh || rc=$?
  rm -f wp-maintenance.sh
  return $rc
}

# =============================================================================
# SECTION: Sistema
# =============================================================================

fn_info_php() {
  local key
  field Binario "$PHP_BIN" 20
  field Versión "$PHP_VERSION_TXT" 20
  field php.ini "$("$PHP_BIN" -r 'echo php_ini_loaded_file() ?: "ninguno";' 2>/dev/null)" 20
  for key in memory_limit post_max_size upload_max_filesize max_input_vars max_execution_time max_input_time; do
    field "$key" "$("$PHP_BIN" -r 'echo ini_get($argv[1]);' "$key" 2>/dev/null)" 20
  done
  echo
  msg "Son los valores de la consola; los del servidor web pueden ser distintos" INFO
}

view_vars_config() {
  field Sistema "$SO_SYSTEM"
  field Usuario "${CURRENT_USER}@${CURRENT_PC_NAME}"
  field .env "${PATH_ENV:-omitido}"
  field Sitio "${PATH_DOMAIN:-omitido}"
  field Backups "$BACKUP_ROOT"
  field PHP "${PHP_BIN:-no encontrado} ${PHP_VERSION_TXT}"
  field BD "${DB_NAME:-omitida} ${R}${DIM}(origen: ${DB_SOURCE})${R}"
  [[ -z "$DB_NAME" ]] && return 0
  field "BD host" "${DB_HOST}:${DB_SOCKET:-$DB_PORT}"
  field "BD usuario" "$DB_USER"
  field "BD clave" "$([[ -n "$DB_PASSWORD" ]] && echo '••••••••' || echo '(vacía)')"
  field Prefijo "$TABLE_PREFIX"
  field Cliente "${PATH_MYSQL:-no instalado}"
}

test_script() {
  local rc=0 probe="${BACKUP_ROOT}/backup_db/.prueba_$$"
  view_vars_config
  echo
  if [[ -z "$PATH_DOMAIN" ]]; then
    msg "Sitio omitido" WARNING
  elif [[ -r "${PATH_DOMAIN}/wp-config.php" ]]; then
    msg "wp-config.php se puede leer" SUCCESS
  else
    msg "wp-config.php no existe o no se puede leer" ERROR
    rc=1
  fi
  if { mkdir -p "${BACKUP_ROOT}/backup_db" && : >"$probe"; } 2>/dev/null; then
    rm -f "$probe"
    msg "Se puede escribir en la carpeta de backups" SUCCESS
  else
    msg "No se puede escribir en ${BACKUP_ROOT}" ERROR
    rc=1
  fi
  if [[ "$DB_STATE" == off ]]; then
    msg "Base de datos omitida o sin cliente" WARNING
  else
    fn_check_conexion_db || rc=1
  fi
  if [[ -n "$PHP_BIN" ]]; then msg "PHP ${PHP_VERSION_TXT}" SUCCESS; else msg "PHP no encontrado" WARNING; fi
  return $rc
}

favorites() {
  local wp="${PHP_BIN} wp-cli.phar ${WP_CLI_FLAGS[*]}"
  show() {
    printf '\n  %s%s%s\n' "$PINK" "$1" "$R"
    shift
    printf '  %s\n' "$@"
  }
  printf '  %sPrimero:%s cd %q\n' "$DIM" "$R" "$PATH_DOMAIN"
  show "WooCommerce 9.9.5" "${wp} plugin install woocommerce --version=9.9.5 --force" "${wp} wc update"
  show "Versión actual de WordPress" "${wp} core version --extra"
  show "Cambiar a WordPress ${WP_VERSION}" "${wp} core update --version=${WP_VERSION} --force" "${wp} core update-db"
  show "Reinstalar archivos de WordPress ${WP_VERSION}" "${wp} core download --version=${WP_VERSION} --force --skip-content" "${wp} core update-db"
  show "Plugins activos" "${wp} plugin list --status=active"
  show "Desactivar todos los plugins" "${wp} plugin deactivate --all"
  show "Desactivar todos menos uno" "${wp} plugin deactivate --all --exclude=woocommerce"
}

# =============================================================================
# SECTION: Menú
# =============================================================================

# clave|texto|requisitos (s = sitio, d = base de datos, p = PHP)|función
MENU_LEFT=(
  "#SITIO"
  "1|Diagnóstico||test_script"
  "2|Instalar WordPress ${WP_VERSION}|sd|fn_download_wordpress"
  "4|Backup de archivos|s|fn_backup_wordpress"
  "5|Backup completo + BD|sd|fn_backup_completo_wordpress"
  "8|Mantenimiento|sp|fn_mantenimiento_wp_cli"
  "12|Verificar instalación|sp|fn_check_site_status"
  "22|Actualizar WordPress|sp|fn_update_wordpress_version"
  "#SISTEMA"
  "16|Ver configuración||view_vars_config"
  "17|Ver PHP|p|fn_info_php"
  "20|Comandos favoritos|sp|favorites"
  "c|Cambiar de sitio||"
)
MENU_RIGHT=(
  "#BASE DE DATOS"
  "6|Backup|d|fn_backup_wordpress_db"
  "7|Restaurar backup|d|fn_restore_wordpress_db"
  "14|Crear o recrear|d|fn_create_wordpress_db"
  "15|Reparar Action Scheduler|d|fn_fix_action_scheduler"
  "18|Permisos de usuario|d|fn_check_mysql_permissions"
  "#PLUGINS Y WP-CLI"
  "9|Instalar plugin|sp|fn_install_plugin"
  "10|Desactivar plugin|sp|fn_deactivate_plugin"
  "11|Listar plugins|sp|fn_list_plugins"
  "13|Actualizar plugins y temas|sp|fn_update_all"
  "19|Vaciar caché|sp|fn_flush_cache"
  "3|Descargar WP-CLI|sp|fn_download_wp_cli"
)

# Imprime lo que falta para una opción; vacío si está disponible
missing_for() {
  local out=""
  [[ "$1" == *s* && -z "$PATH_DOMAIN" ]] && out+=" sitio,"
  [[ "$1" == *d* && "$DB_STATE" == off ]] && out+=" base de datos,"
  [[ "$1" == *p* && -z "$PHP_BIN" ]] && out+=" PHP,"
  printf '%s' "${out%,}"
}

menu_cell() {
  local key label needs _fn
  if [[ "$1" == "#"* ]]; then
    printf '%s%s%s%s' "$B" "$PINK" "$(pad "${1#\#}" 33)" "$R"
    return 0
  fi
  IFS='|' read -r key label needs _fn <<<"$1"
  if [[ -n "$(missing_for "$needs")" ]]; then
    printf '%s%2s  %s%s' "$OFF" "$key" "$(pad "$label" 29)" "$R"
  else
    printf '%s%2s%s  %s%s%s' "$CYAN" "$key" "$R" "$TXT" "$(pad "$label" 29)" "$R"
  fi
}

badge() { # nombre estado(ok|fail|off)
  case "$2" in
    ok) printf '%s●%s %s%s%s   ' "$LIME" "$R" "$TXT" "$1" "$R" ;;
    fail) printf '%s✖%s %s%s%s   ' "$RED" "$R" "$TXT" "$1" "$R" ;;
    *) printf '%s○ %s%s   ' "$OFF" "$1" "$R" ;;
  esac
}

draw_menu() {
  local i cols wp_state="off"
  cols=$(tput cols 2>/dev/null || echo 80)
  if [[ -n "$PATH_DOMAIN" ]]; then
    if [[ -f "${PATH_DOMAIN}/wp-config.php" ]]; then wp_state="ok"; else wp_state="fail"; fi
  fi
  clear_screen
  printf '\n  %s%sWP%s//%sOPS%s  %sv%s · %s@%s · %s%s\n' "$B" "$CYAN" "$PINK" "$CYAN" "$R" \
    "$DIM" "$SCRIPT_VERSION" "$CURRENT_USER" "$CURRENT_PC_NAME" "$SO_SYSTEM" "$R"
  rule
  printf '  '
  badge WP "$wp_state"
  badge "BD${DB_NAME:+ $DB_NAME}" "$DB_STATE"
  badge "PHP${PHP_VERSION_TXT:+ $PHP_VERSION_TXT}" "$([[ -n "$PHP_BIN" ]] && echo ok || echo off)"
  printf '\n  %s%s%s\n\n' "$DIM" "${PATH_DOMAIN:-sin sitio}" "$R"

  if ((cols >= 72)); then
    for i in "${!MENU_LEFT[@]}"; do
      printf '  %s  %s\n' "$(menu_cell "${MENU_LEFT[$i]}")" "$(menu_cell "${MENU_RIGHT[$i]}")"
    done
  else
    for i in "${MENU_LEFT[@]}" "${MENU_RIGHT[@]}"; do printf '  %s\n' "$(menu_cell "$i")"; done
  fi
  rule
}

# Ejecuta la acción en un subshell: si falla (o se pulsa Ctrl+C) se vuelve al menú.
# No llamar desde un if/&&/||: eso desactivaría el "set -e" de la acción.
run_action() {
  local rc _enter
  clear_screen
  title "$1"
  log_to_file INFO "Inicio: $1"
  trap ':' INT
  set +e
  (
    set -e
    "$2"
  )
  rc=$?
  set -e
  trap - INT
  echo
  if [[ $rc -eq 0 ]]; then
    log_to_file SUCCESS "Fin: $1"
  else
    msg "La acción no se completó (código ${rc})" ERROR
    log_to_file ERROR "Falló (código ${rc}): $1"
  fi
  printf '  %s[Enter] volver al menú%s' "$DIM" "$R"
  read -r _enter || exit 0
}

refresh_db_state() {
  [[ "$DB_STATE" == off ]] && return 0
  if db --connect-timeout=4 "$DB_NAME" -e "SELECT 1" >/dev/null 2>&1; then DB_STATE="ok"; else DB_STATE="fail"; fi
}

show_menu() {
  local opt entry key label needs fn missing found
  while true; do
    draw_menu
    ask opt "Opción ${R}${DIM}(0 salir)${R}" || exit 0
    case "$opt" in
      "") continue ;;
      0 | 21 | x | X | q | Q) exit 0 ;; # 21 era "Salir" en la versión anterior
      c | C)
        # Volver a preguntar todo, sin los argumentos iniciales
        ARG_PATH="" ARG_ENV="" ARG_NO_ENV=0
        setup
        continue
        ;;
    esac
    found=0
    for entry in "${MENU_LEFT[@]}" "${MENU_RIGHT[@]}"; do
      IFS='|' read -r key label needs fn <<<"$entry"
      [[ "$key" == "$opt" && -n "$fn" ]] || continue
      found=1
      missing=$(missing_for "$needs")
      if [[ -n "$missing" ]]; then
        msg "No disponible, falta:${missing}. Usa 'c' para configurarlo" WARNING
        sleep 2
      else
        run_action "$label" "$fn"
        refresh_db_state
      fi
      break
    done
    [[ $found -eq 1 ]] || { msg "Opción no válida" ERROR; sleep 1; }
  done
}

# =============================================================================
# SECTION: Main
# =============================================================================

usage() {
  cat <<EOF
Uso: ${SCRIPT_NAME} [opciones]
  --path DIR      Carpeta de WordPress
  --env ARCHIVO   Archivo .env a usar (por defecto .env.development o .env)
  --no-env        No usar .env ni preguntar por él
  -h, --help      Esta ayuda
EOF
}

cleanup_on_exit() {
  local rc=$?
  [[ -n "$PATH_CONFIG_MYSQL" ]] && rm -f "$PATH_CONFIG_MYSQL"
  if [[ $rc -ne 0 ]]; then
    log_to_file ERROR "Salida con código ${rc}"
    msg "Terminó con error (código ${rc}). Log: ${LOG_FILE}" ERROR
  fi
  printf '%s' "$R"
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --path | --env)
      [[ -n "${2:-}" ]] || { usage >&2; exit 2; }
      if [[ "$1" == --path ]]; then ARG_PATH="$2"; else ARG_ENV="$2"; fi
      shift
      ;;
    --no-env) ARG_NO_ENV=1 ;;
    -h | --help) usage; exit 0 ;;
    *) usage >&2; exit 2 ;;
  esac
  shift
done

trap cleanup_on_exit EXIT
setup
show_menu
