#!/usr/bin/env bash

# =============================================================================
# Script: wp-clean-tables.sh
# Descripción: Limpieza y mantenimiento profesional de WordPress vía WP-CLI
# Ubicación por defecto: /home/navdyelstore.it/scripts
# Versión: 2.0.0
# =============================================================================

set -euo pipefail

# Configurar locale UTF-8 de forma segura
export LC_ALL="C.UTF-8" 2>/dev/null || export LC_ALL="C"

# =============================================================================
# SECTION: Configuración Inicial
# =============================================================================

VERSION_SCRIPT="2.0.0"
DATE_HOUR=$(date -u -d "-5 hours" "+%Y-%m-%d_%H:%M:%S" 2>/dev/null \
  || TZ="America/Lima" date "+%Y-%m-%d_%H:%M:%S" 2>/dev/null \
  || date "+%Y-%m-%d_%H:%M:%S")
CURRENT_USER=$(id -un)
CURRENT_USER_HOME="${HOME:-$USERPROFILE}"
CURRENT_PC_NAME=$(hostname)
MY_INFO="${CURRENT_USER}@${CURRENT_PC_NAME}"
PATH_SCRIPT=$(readlink -f "${BASH_SOURCE:-$0}" 2>/dev/null \
  || realpath "${BASH_SOURCE:-$0}" 2>/dev/null \
  || echo "$0")
SCRIPT_NAME=$(basename "$PATH_SCRIPT")
CURRENT_DIR=$(dirname "$PATH_SCRIPT")
NAME_DIR=$(basename "$CURRENT_DIR")
TEMP_PATH_SCRIPT=$(echo "$PATH_SCRIPT" | sed 's/.sh/.tmp/g')
TEMP_PATH_SCRIPT_SYSTEM=$(echo "${TMP:-/tmp}/${SCRIPT_NAME}" | sed 's/.sh/.tmp/g')
ROOT_PATH=$(realpath -m "${CURRENT_DIR}/..")

# Variables de control
DEBUG_MODE=false
DATE_SIMPLE="$(date +%Y%m%d_%H%M%S)"
LOG_FILE="${CURRENT_DIR}/logs/${SCRIPT_NAME%.sh}_${DATE_SIMPLE}.log"

# Contadores globales de resumen
SITES_OK=0
SITES_FAIL=0
SITES_SKIPPED=0

# =============================================================================
# SECTION: Configuración de Sitios WordPress
# =============================================================================
# ✏️  Edita este array con las rutas absolutas de cada instalación WordPress.
#     Agrega o quita rutas según tus dominios.
# =============================================================================

WP_SITES=(
  "/var/www/html/public_html"
  "/var/www/html/soluciones.com"
)

# =============================================================================
# SECTION: Colores
# =============================================================================

Color_Off='\033[0m'
Black='\033[0;30m'
Red='\033[0;31m'
Green='\033[0;32m'
Yellow='\033[0;33m'
Blue='\033[0;34m'
Purple='\033[0;35m'
Cyan='\033[0;36m'
White='\033[0;37m'
Gray='\033[0;90m'

BBlack='\033[1;30m'
BRed='\033[1;31m'
BGreen='\033[1;32m'
BYellow='\033[1;33m'
BBlue='\033[1;34m'
BPurple='\033[1;35m'
BCyan='\033[1;36m'
BWhite='\033[1;37m'
BGray='\033[1;90m'

# =============================================================================
# SECTION: Funciones Core de Mensajería
# =============================================================================

msg() {
  local message="$1"
  local level="${2:-OTHER}"

  case "$level" in
    INFO)    echo -e "${BBlue}${message}${Color_Off}" ;;
    WARNING) echo -e "${BYellow}${message}${Color_Off}" ;;
    DEBUG)   echo -e "${BPurple}${message}${Color_Off}" ;;
    ERROR)   echo -e "${BRed}${message}${Color_Off}" ;;
    SUCCESS) echo -e "${BGreen}${message}${Color_Off}" ;;
    *)       echo -e "${BGray}${message}${Color_Off}" ;;
  esac
}

# ==============================================================================
# 📝 Función: log_to_file
# ------------------------------------------------------------------------------
# ✅ Descripción:
#   Registra mensajes en el archivo de log con timestamp
#
# 🔧 Parámetros:
#   $1 - Nivel del log (INFO | WARNING | ERROR | SUCCESS | DEBUG)
#   $2 - Mensaje a registrar
# ==============================================================================
log_to_file() {
  local level="${1:-INFO}"
  local message="$2"
  local timestamp
  timestamp=$(date -u -d "-5 hours" "+%Y-%m-%d %H:%M:%S" 2>/dev/null \
    || TZ="America/Lima" date "+%Y-%m-%d %H:%M:%S" 2>/dev/null \
    || date "+%Y-%m-%d %H:%M:%S")

  mkdir -p "$(dirname "$LOG_FILE")" 2>/dev/null || true
  echo "[${timestamp}] [${level}] ${message}" >> "$LOG_FILE" 2>/dev/null || true
}

log_and_msg() {
  local level="$1"
  local message="$2"
  msg "$message" "$level"
  log_to_file "$level" "$message"
}

# =============================================================================
# SECTION: Funciones de Validación
# =============================================================================

validate_directory() {
  local dir="$1"
  local dir_name="${2:-directorio}"

  if [[ ! -d "$dir" ]]; then
    msg "Error: El ${dir_name} no existe: $dir" "ERROR"
    return 1
  fi

  if [[ ! -r "$dir" ]]; then
    msg "Error: Sin permisos de lectura en ${dir_name}: $dir" "ERROR"
    return 1
  fi

  return 0
}

validate_file() {
  local file="$1"
  local file_desc="${2:-archivo}"

  if [[ ! -f "$file" ]]; then
    msg "Error: El ${file_desc} no existe: $file" "ERROR"
    return 1
  fi

  if [[ ! -r "$file" ]]; then
    msg "Error: Sin permisos de lectura en ${file_desc}: $file" "ERROR"
    return 1
  fi

  return 0
}

check_paths() {
  local error=0

  for ruta in "$@"; do
    local ruta_unix
    ruta_unix=$(echo "$ruta" | sed 's/\\/\//g' | sed 's/^\([A-Za-z]\):/\/mnt\/\L\1/')

    if [[ -d "$ruta_unix" ]] || [[ -d "$ruta" ]]; then
      continue
    elif [[ -f "$ruta_unix" ]] || [[ -f "$ruta" ]]; then
      continue
    else
      local nombre
      nombre=$(basename "$ruta")
      if [[ "$nombre" == *.* ]]; then
        msg "Error: El archivo '$ruta' no existe" "ERROR"
      else
        msg "Error: El directorio '$ruta' no existe" "ERROR"
      fi
      error=1
    fi
  done

  return $error
}

validate_command() {
  local cmd="$1"
  local cmd_name="${2:-$cmd}"

  if ! command -v "$cmd" >/dev/null 2>&1; then
    msg "Error: El comando '$cmd_name' no está disponible" "ERROR"
    return 1
  fi

  return 0
}

# =============================================================================
# SECTION: Manejador Global de Errores
# =============================================================================

handle_error() {
  local exit_code=$1
  local line_number=$2

  msg "=================================================" "ERROR"
  msg "ERROR CRÍTICO NO MANEJADO" "ERROR"
  msg "=================================================" "ERROR"
  msg "Código de salida: ${exit_code}" "ERROR"
  msg "Línea del error: ${line_number}" "ERROR"
  msg "Comando: ${BASH_COMMAND:-N/A}" "ERROR"
  msg "Script: ${PATH_SCRIPT}" "ERROR"
  msg "Función: ${FUNCNAME[1]:-main}" "ERROR"
  msg "Usuario: ${USER:-$(id -un 2>/dev/null || echo 'N/A')}" "ERROR"
  msg "Directorio: ${CURRENT_DIR:-N/A}" "ERROR"

  [[ -n "${PATH_DOMAIN:-}" ]] && msg "Directorio WordPress: ${PATH_DOMAIN}" "ERROR"
  [[ -n "${DB_NAME:-}"     ]] && msg "Base de datos: ${DB_NAME}" "ERROR"

  msg "=================================================" "ERROR"

  cleanup_temp_files
  log_to_file "ERROR" "Error crítico en línea ${line_number} con código ${exit_code}: ${BASH_COMMAND:-N/A}"

  exit "${exit_code}"
}

cleanup_temp_files() {
  local temp_files=(
    "${TEMP_PATH_SCRIPT:-}"
    "${TEMP_PATH_SCRIPT_SYSTEM:-}"
    "${PATH_CONFIG_MYSQL:-}"
  )

  for temp_file in "${temp_files[@]}"; do
    if [[ -n "$temp_file" ]] && [[ -f "$temp_file" ]]; then
      rm -f "$temp_file" 2>/dev/null || true
    fi
  done
}

cleanup_on_exit() {
  local exit_code=$?
  cleanup_temp_files
  [[ $exit_code -ne 0 ]] && msg "Script finalizado con errores (código: ${exit_code})" "WARNING"
}

trap 'handle_error $? $LINENO' ERR
trap 'cleanup_on_exit' EXIT

# =============================================================================
# SECTION: Helpers de Ejecución
# =============================================================================

# ==============================================================================
# 📝 Función: run_cmd
# ------------------------------------------------------------------------------
# ✅ Descripción:
#   Muestra el comando completo que se va a ejecutar y luego lo ejecuta.
#
# 🧾 Parámetros:
#   $@ -> Comando completo con todos sus argumentos
#
# 💡 Retorna:
#   El mismo exit code que devuelva el comando ejecutado.
#
# ✅ Uso:
#   run_cmd wp post list --post_status=trash
#   run_cmd wp transient delete --expired
# ==============================================================================
run_cmd() {
  echo -e "  ${BGray}›${Color_Off} ${BYellow}$*${Color_Off}"
  "$@"
}

# ==============================================================================
# 📝 Función: wp
# ------------------------------------------------------------------------------
# ✅ Descripción:
#   Wrapper de WP-CLI. Siempre usa el PHP y el phar detectados.
#   Sustituye el uso de alias (que no funciona bien en scripts bash).
#
# ✅ Uso:
#   wp plugin list
#   wp transient delete --expired --allow-root
# ==============================================================================
wp() {
  "$PHP_BIN" "${WP_CLI_PHAR}" --allow-root "$@"
}

# =============================================================================
# SECTION: Búsqueda de PHP y WP-CLI
# =============================================================================

search_php_bin() {
  local possible_paths=(
    "/opt/alt/php83/usr/bin/php"
    "/opt/alt/php82/usr/bin/php"
    "/opt/alt/php81/usr/bin/php"
    "/usr/local/lsws/lsphp83/bin/php"
    "/usr/local/lsws/lsphp82/bin/php"
    "/usr/local/lsws/lsphp81/bin/php"
    "/usr/bin/php"
    "php"
  )

  for path in "${possible_paths[@]}"; do
    if [[ -x "$path" ]] 2>/dev/null; then
      echo "$path"
      return 0
    fi
  done

  local default_php
  default_php=$(command -v php 2>/dev/null || true)
  if [[ -n "$default_php" ]]; then
    echo "$default_php"
    return 0
  fi

  return 1
}

check_install_wp_cli() {
  # El phar vive junto al script para no depender del PATH del sistema
  WP_CLI_PHAR="${CURRENT_DIR}/wp-cli.phar"

  if [[ ! -f "$WP_CLI_PHAR" ]]; then
    log_and_msg "INFO" "Descargando WP-CLI en ${CURRENT_DIR}..."
    if curl -sSL \
         "https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar" \
         -o "$WP_CLI_PHAR"; then
      chmod +x "$WP_CLI_PHAR"
      log_and_msg "SUCCESS" "WP-CLI descargado exitosamente → ${WP_CLI_PHAR}"
    else
      log_and_msg "ERROR" "No se pudo descargar WP-CLI"
      return 1
    fi
  fi
  return 0
}

# =============================================================================
# SECTION: Tareas de Limpieza WordPress
# =============================================================================

# ------------------------------------------------------------------------------
# Limpia revisiones de posts (post_type = revision)
# ------------------------------------------------------------------------------
wp_clean_revisions() {
  log_and_msg "INFO" "  → Eliminando revisiones de posts..."
  run_cmd wp post delete \
    $(wp post list --post_type=revision --format=ids --quiet 2>/dev/null || true) \
    --force --quiet 2>/dev/null || true
}

# ------------------------------------------------------------------------------
# Vacía la papelera (posts con post_status = trash)
# ------------------------------------------------------------------------------
wp_clean_trash() {
  log_and_msg "INFO" "  → Vaciando papelera (posts en trash)..."
  run_cmd wp post delete \
    $(wp post list --post_status=trash --format=ids --quiet 2>/dev/null || true) \
    --force --quiet 2>/dev/null || true
}

# ------------------------------------------------------------------------------
# Elimina transients expirados de la base de datos
# ------------------------------------------------------------------------------
wp_clean_transients() {
  log_and_msg "INFO" "  → Eliminando transients expirados..."
  run_cmd wp transient delete --expired --quiet
}

# ------------------------------------------------------------------------------
# Optimiza todas las tablas de la base de datos WordPress
# ------------------------------------------------------------------------------
wp_optimize_db() {
  log_and_msg "INFO" "  → Optimizando tablas de la base de datos..."
  run_cmd wp db optimize --quiet
}

# ------------------------------------------------------------------------------
# Elimina comentarios en spam y en papelera
# ------------------------------------------------------------------------------
wp_clean_comments() {
  log_and_msg "INFO" "  → Eliminando comentarios spam y en papelera..."
  run_cmd wp comment delete \
    $(wp comment list --status=spam   --format=ids --quiet 2>/dev/null || true) \
    --force --quiet 2>/dev/null || true
  run_cmd wp comment delete \
    $(wp comment list --status=trash  --format=ids --quiet 2>/dev/null || true) \
    --force --quiet 2>/dev/null || true
}

# ------------------------------------------------------------------------------
# Regenera el archivo de caché de autoload (object cache flush)
# ------------------------------------------------------------------------------
wp_flush_cache() {
  log_and_msg "INFO" "  → Limpiando object cache..."
  run_cmd wp cache flush --quiet
}

# ------------------------------------------------------------------------------
# Elimina opciones huérfanas de plugins desinstalados (autoload = 'yes')
# Útil para limpiar basura acumulada en wp_options
# ------------------------------------------------------------------------------
wp_clean_orphan_options() {
  log_and_msg "INFO" "  → Verificando opciones autoload (resumen)..."
  wp option list --autoload=yes --format=count --quiet || true
}

# =============================================================================
# SECTION: Procesamiento por Sitio
# =============================================================================

# ==============================================================================
# 📝 Función: process_site
# ------------------------------------------------------------------------------
# ✅ Descripción:
#   Ejecuta todas las tareas de limpieza dentro de un directorio WordPress.
#
# 🔧 Parámetros:
#   $1 - Ruta absoluta al directorio raíz del sitio WordPress
# ==============================================================================
process_site() {
  local site_path="$1"

  # ── Validar directorio ──────────────────────────────────────────────────────
  if ! validate_directory "$site_path" "sitio WordPress"; then
    log_and_msg "WARNING" "Saltando sitio (no existe): ${site_path}"
    (( SITES_SKIPPED++ )) || true
    return 0
  fi

  # ── Validar que sea una instalación WordPress ───────────────────────────────
  if [[ ! -f "${site_path}/wp-config.php" ]]; then
    log_and_msg "WARNING" "Saltando: no parece un WordPress (sin wp-config.php): ${site_path}"
    (( SITES_SKIPPED++ )) || true
    return 0
  fi

  # ── Encabezado del sitio ────────────────────────────────────────────────────
  msg "" ""
  msg "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━" "INFO"
  log_and_msg "INFO" "🌐 Procesando sitio: ${site_path}"
  msg "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━" "INFO"

  # ── Cambiar al directorio del sitio ────────────────────────────────────────
  pushd "$site_path" > /dev/null

  # ── Ejecutar tareas de limpieza (cada una es tolerante a errores) ──────────
  local task_errors=0

  wp_clean_revisions  || { log_and_msg "WARNING" "  ⚠ Fallo en: revisiones";       (( task_errors++ )) || true; }
  wp_clean_trash      || { log_and_msg "WARNING" "  ⚠ Fallo en: papelera";         (( task_errors++ )) || true; }
  wp_clean_comments   || { log_and_msg "WARNING" "  ⚠ Fallo en: comentarios";      (( task_errors++ )) || true; }
  wp_clean_transients || { log_and_msg "WARNING" "  ⚠ Fallo en: transients";       (( task_errors++ )) || true; }
  wp_flush_cache      || { log_and_msg "WARNING" "  ⚠ Fallo en: cache flush";      (( task_errors++ )) || true; }
  wp_optimize_db      || { log_and_msg "WARNING" "  ⚠ Fallo en: optimizar DB";     (( task_errors++ )) || true; }
  wp_clean_orphan_options || { log_and_msg "WARNING" "  ⚠ Fallo en: opciones";     (( task_errors++ )) || true; }

  popd > /dev/null

  # ── Resultado del sitio ─────────────────────────────────────────────────────
  if [[ $task_errors -eq 0 ]]; then
    log_and_msg "SUCCESS" "✅ Sitio completado sin errores: ${site_path}"
    (( SITES_OK++ )) || true
  else
    log_and_msg "WARNING" "⚠  Sitio completado con ${task_errors} advertencia(s): ${site_path}"
    (( SITES_FAIL++ )) || true
  fi
}

# =============================================================================
# SECTION: Resumen Final
# =============================================================================

print_summary() {
  local total=$(( SITES_OK + SITES_FAIL + SITES_SKIPPED ))

  msg "" ""
  msg "╔═══════════════════════════════════════════════════╗" "INFO"
  msg "║           RESUMEN DE EJECUCIÓN                    ║" "INFO"
  msg "╠═══════════════════════════════════════════════════╣" "INFO"
  msg "║  Sitios procesados : ${total}"                      "INFO"
  msg "║  ✅ Exitosos       : ${SITES_OK}"                   "SUCCESS"
  msg "║  ⚠  Con advertencias: ${SITES_FAIL}"                "WARNING"
  msg "║  ⏭  Saltados       : ${SITES_SKIPPED}"             "OTHER"
  msg "║  📄 Log            : ${LOG_FILE}"                   "INFO"
  msg "╚═══════════════════════════════════════════════════╝" "INFO"

  log_to_file "INFO" "Resumen → Total: ${total} | OK: ${SITES_OK} | Warn: ${SITES_FAIL} | Skip: ${SITES_SKIPPED}"
}

# =============================================================================
# SECTION: Main - Ejecución Principal
# =============================================================================

main() {
  log_and_msg "INFO" "════════════════════════════════════════════════════"
  log_and_msg "INFO" " WP Clean Script v${VERSION_SCRIPT} — ${DATE_HOUR}"
  log_and_msg "INFO" " Usuario  : ${MY_INFO}"
  log_and_msg "INFO" " Log      : ${LOG_FILE}"
  log_and_msg "INFO" "════════════════════════════════════════════════════"

  # ── Detectar PHP ────────────────────────────────────────────────────────────
  PHP_BIN=$(search_php_bin) || {
    log_and_msg "ERROR" "No se encontró un binario PHP disponible. Abortando."
    exit 1
  }
  log_and_msg "INFO" "PHP detectado: ${PHP_BIN}"

  # ── Descargar / verificar WP-CLI ────────────────────────────────────────────
  check_install_wp_cli || {
    log_and_msg "ERROR" "WP-CLI no disponible. Abortando."
    exit 1
  }
  log_and_msg "INFO" "WP-CLI listo: ${WP_CLI_PHAR}"

  # ── Verificar que hay sitios configurados ───────────────────────────────────
  if [[ ${#WP_SITES[@]} -eq 0 ]]; then
    log_and_msg "ERROR" "El array WP_SITES está vacío. Agrega rutas en la sección de configuración."
    exit 1
  fi

  # ── Iterar sobre cada sitio ─────────────────────────────────────────────────
  for site in "${WP_SITES[@]}"; do
    process_site "$site"
  done

  # ── Resumen ─────────────────────────────────────────────────────────────────
  print_summary
}

# Ejecutar el script
main