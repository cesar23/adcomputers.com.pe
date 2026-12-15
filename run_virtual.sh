#!/usr/bin/env bash

# =============================================================================
# 🏆 SECTION: Configuración Inicial
# =============================================================================

DATE_HOUR=$(date "+%Y-%m-%d_%H:%M:%S")
DATE_HOUR_PE=$(date -u -d "-5 hours" "+%Y-%m-%d_%H:%M:%S" 2>/dev/null || TZ="America/Lima" date "+%Y-%m-%d_%H:%M:%S" 2>/dev/null || echo "$DATE_HOUR")
CURRENT_USER=$(id -un)
CURRENT_PC_NAME=$(hostname)
MY_INFO="${CURRENT_USER}@${CURRENT_PC_NAME}"
PATH_SCRIPT=$(readlink -f "${BASH_SOURCE:-$0}")
SCRIPT_NAME=$(basename "$PATH_SCRIPT")
CURRENT_DIR=$(dirname "$PATH_SCRIPT")

# El docker-compose.yml vive en la misma carpeta que el script
COMPOSE_FILE="${CURRENT_DIR}/docker-compose.yml"

# Entornos disponibles
ENV_OPTIONS=(".env.development" ".env.example")
SELECTED_ENV=""
COMPOSE_OVERRIDE=""   # se calcula en get_compose_override()

# =============================================================================
# 🎨 SECTION: Colores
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

msg() {
  local message="$1"
  local level="${2:-OTHER}"

  case "$level" in
    INFO)
      echo -e "${BBlue}${message}${Color_Off}"
      ;;
    WARNING)
      echo -e "${BYellow}${message}${Color_Off}"
      ;;
    DEBUG)
      echo -e "${BPurple}${message}${Color_Off}"
      ;;
    ERROR)
      echo -e "${BRed}${message}${Color_Off}"
      ;;
    SUCCESS)
      echo -e "${BGreen}${message}${Color_Off}"
      ;;
    *)
      echo -e "${BGray}${message}${Color_Off}"
      ;;
  esac
}
run_cmd() {
  echo -e "  ${BGray}›${Color_Off} ${BYellow}$*${Color_Off}"
  "$@"
}


# =============================================================================
# Conversión de ruta: Git Bash (/e/...) -> WSL (/mnt/e/...)
# =============================================================================
to_wsl_path() {
  local p="$1"
  case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
      if [[ $p =~ ^/([a-zA-Z])(/.*)?$ ]]; then
        p="/mnt/${BASH_REMATCH[1],,}${BASH_REMATCH[2]}"
      fi
      ;;
  esac
  printf '%s' "$p"
}

# =============================================================================
# 🔥 SECTION: Main Code
# =============================================================================

command -v ssh >/dev/null || { msg "ssh no está instalado" ERROR; exit 1; }
# configuracion que esta en: ~/.ssh/config
SERVER_VIRTUAL="virtual_ubuntu"
# dodne esta ubicado el proyecto en le server  virtual
#PATH_PROJECT_UBUNTU="${CURRENT_DIR/#\/e\//\/mnt\/e\/}"

PATH_PROJECT_UBUNTU=$(to_wsl_path "$CURRENT_DIR")
printf -v REMOTE_DIR '%q' "$PATH_PROJECT_UBUNTU"   # escapa espacios y caracteres raros
msg "Config SSH: ~/.ssh/config" INFO
msg "Ingresando al servidor: ${SERVER_VIRTUAL}" INFO
msg "Ruta remota: ${PATH_PROJECT_UBUNTU}" INFO

run_cmd ssh -t "$SERVER_VIRTUAL" "cd ${REMOTE_DIR} && exec \"\$SHELL\" -l"
