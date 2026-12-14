#!/bin/bash

set -e  # Detener script al primer error

# =============================================================================
# 🏆 SECTION: Configuración Inicial
# =============================================================================

DATE_HOUR=$(date -u -d "-5 hours" "+%Y-%m-%d_%H:%M:%S" 2>/dev/null || TZ="America/Lima" date "+%Y-%m-%d_%H:%M:%S" 2>/dev/null || date "+%Y-%m-%d_%H:%M:%S")
CURRENT_USER=$(id -un)
CURRENT_USER_HOME="${HOME:-$USERPROFILE}"
CURRENT_PC_NAME=$(hostname)
MY_INFO="${CURRENT_USER}@${CURRENT_PC_NAME}"
PATH_SCRIPT=$(readlink -f "${BASH_SOURCE:-$0}")
SCRIPT_NAME=$(basename "$PATH_SCRIPT")
CURRENT_DIR=$(dirname "$PATH_SCRIPT")
NAME_DIR=$(basename "$CURRENT_DIR")
TEMP_PATH_SCRIPT=$(echo "$PATH_SCRIPT" | sed 's/.sh/.tmp/g')
TEMP_PATH_SCRIPT_SYSTEM=$(echo "${TMP}/${SCRIPT_NAME}" | sed 's/.sh/.tmp/g')
ROOT_PATH=$(realpath -m "${CURRENT_DIR}/..")


# =============================================================================
# 🎨 SECTION: Colores para su uso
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
# ⚙️ SECTION: Core Function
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

run_cmd() {
  echo -e "  ${BGray}›${Color_Off} ${BYellow}$*${Color_Off}"
  "$@"
}


# =============================================================================
# 🔥 SECTION: Main Code
# =============================================================================

URL="https://raw.githubusercontent.com/cesar23/utils_dev/refs/heads/master/binarios/win/openssl.exe"
DESTINO="${CURRENT_DIR}/openssl.exe"

msg "=============================================" "OTHER"
msg "  Descarga de openssl.exe" "OTHER"
msg "  Usuario : ${MY_INFO}" "OTHER"
msg "  Fecha   : ${DATE_HOUR}" "OTHER"
msg "  Destino : ${DESTINO}" "OTHER"
msg "=============================================" "OTHER"

msg "Iniciando descarga..." "INFO"

if command -v curl &> /dev/null; then
    msg "Usando curl..." "DEBUG"
    run_cmd curl -L --progress-bar -o "$DESTINO" "$URL"
elif command -v wget &> /dev/null; then
    msg "Usando wget..." "DEBUG"
    run_cmd wget --show-progress -O "$DESTINO" "$URL"
else
    msg "Error: No se encontró curl ni wget. Instala uno de ellos e intenta de nuevo." "ERROR"
    exit 1
fi

if [ $? -eq 0 ]; then
    msg "✔ Descarga completada: ${DESTINO}" "SUCCESS"
else
    msg "✘ Error al descargar el archivo." "ERROR"
    exit 1
fi
sleep 9