#!/usr/bin/env bash
# =============================================================================
# rollback.sh — Restaura en el servidor un backup creado por deploy.yml
# =============================================================================
#
# deploy.yml guarda, antes de cada rsync, una copia de los directorios
# desplegables en:
#     ~/backups/<entorno>/AAAAMMDD_HHMMSS/<basename de cada dir>
#     ~/backups/<entorno>/AAAAMMDD_HHMMSS/backup_info.txt   (fecha, wp_root…)
# Este script devuelve esa copia a su sitio.
#
# Sirve igual de las dos maneras:
#   • Por SSH, a mano (en el servidor):
#       ~/scripts/rollback.sh production list
#       ~/scripts/rollback.sh production last
#       ~/scripts/rollback.sh staging 20261219_043000
#   • Desde GitHub Actions (rollback.yml), sin preguntar:
#       ssh vps "bash -s -- production last -y" < .github/scripts/rollback.sh
#
# Uso:
#   rollback.sh <staging|production> [list|last|AAAAMMDD_HHMMSS] [-y]
#     list   → muestra los backups (por defecto)
#     last   → restaura el más reciente
#     -y     → no pide confirmación (obligatorio en CI)
#
# Variables opcionales:
#   WP_ROOT      → raíz de WordPress. Si no se pasa, se lee de backup_info.txt.
#                  Si se pasa y no coincide con la del backup → se cancela.
#   DEPLOY_DIRS  → directorios a restaurar (separados por espacios).
#                  Por defecto, los mismos que DEPLOY_DIRS de deploy.yml.
#
# Seguridad:
#   • Antes de restaurar guarda lo que hay AHORA en
#     ~/backups/<entorno>/pre-rollback_AAAAMMDD_HHMMSS (se conservan 3).
#     Así un rollback también se puede deshacer:
#       rollback.sh production pre-rollback_20261219_050000
#   • Cada directorio se copia primero a una carpeta temporal y luego se
#     intercambia con mv: el sitio pasa casi nada de tiempo sin archivos.
# =============================================================================

set -euo pipefail

# ── Colores (solo si la salida es una terminal o GitHub Actions) ────────────
if [ -t 1 ] || [ -n "${GITHUB_ACTIONS:-}" ]; then
  GREEN='\033[0;32m'; RED='\033[0;31m'; YELLOW='\033[1;33m'
  CYAN='\033[0;36m';  GRAY='\033[0;90m'; NC='\033[0m'
else
  GREEN=''; RED=''; YELLOW=''; CYAN=''; GRAY=''; NC=''
fi

ok()   { echo -e "  ${GREEN}✅ $*${NC}"; }
warn() { echo -e "  ${YELLOW}⚠️  $*${NC}"; }
err()  { echo -e "${RED}❌ $*${NC}" >&2; }

usage() {
  echo "Uso: rollback.sh <staging|production> [list|last|AAAAMMDD_HHMMSS|pre-rollback_AAAAMMDD_HHMMSS] [-y]"
}

# ── Argumentos ──────────────────────────────────────────────────────────────
ASSUME_YES=0
ARGS=()
for a in "$@"; do
  case "$a" in
    -y|--yes)  ASSUME_YES=1 ;;
    -h|--help) usage; exit 0 ;;
    *)         ARGS+=("$a") ;;
  esac
done

ENV_NAME="${ARGS[0]:-}"
ACTION="${ARGS[1]:-list}"

case "$ENV_NAME" in
  staging|production) ;;
  *) usage; exit 1 ;;
esac

BACKUP_BASE="$HOME/backups/$ENV_NAME"

# Mismos directorios que DEPLOY_DIRS en deploy.yml
DEFAULT_DIRS="wp-content/themes/flatsome-child
wp-content/plugins/solu-admin-utils
wp-content/plugins/solu-product-log-history
wp-content/plugins/solu-currencies-exchange-rate
wp-content/plugins/solu-generate-html
soluciones-tools"
read -ra DIRS <<< "$(echo "${DEPLOY_DIRS:-$DEFAULT_DIRS}" | tr '\n' ' ')"

# ── Detectar PHP (para WP-CLI) ──────────────────────────────────────────────
search_php_bin() {
  local p
  for p in /usr/local/lsws/lsphp83/bin/php /usr/local/lsws/lsphp82/bin/php \
           /usr/local/lsws/lsphp81/bin/php /opt/alt/php83/usr/bin/php \
           /opt/alt/php82/usr/bin/php /opt/alt/php81/usr/bin/php /usr/bin/php; do
    [ -x "$p" ] && { echo "$p"; return 0; }
  done
  command -v php 2>/dev/null
}

info_value() {  # info_value <dir_backup> <clave>
  [ -f "$1/backup_info.txt" ] && grep "^$2=" "$1/backup_info.txt" 2>/dev/null | head -1 | cut -d= -f2- || true
}

# ── list ────────────────────────────────────────────────────────────────────
list_backups() {
  echo ""
  echo -e "${CYAN}💾 Backups de ${ENV_NAME} (${BACKUP_BASE})${NC}"
  echo ""
  if ! ls -d "$BACKUP_BASE"/[0-9]* >/dev/null 2>&1; then
    warn "No hay backups en $BACKUP_BASE"
    return 0
  fi
  local n=0 b
  while read -r b; do
    n=$((n + 1))
    local tag="      "
    [ $n -eq 1 ] && tag="${GREEN}[last]${NC}"
    echo -e "  $tag $(basename "$b")  |  $(du -sh "$b" 2>/dev/null | cut -f1)  |  $(info_value "$b" fecha)"
  done < <(ls -dt "$BACKUP_BASE"/[0-9]*)

  if ls -d "$BACKUP_BASE"/pre-rollback_* >/dev/null 2>&1; then
    echo ""
    echo -e "  ${GRAY}Estado previo a rollbacks anteriores (para deshacerlos):${NC}"
    ls -dt "$BACKUP_BASE"/pre-rollback_* | while read -r b; do
      echo -e "  ${GRAY}       $(basename "$b")${NC}"
    done
  fi
  echo ""
  echo -e "  Restaurar: ${YELLOW}rollback.sh $ENV_NAME last${NC}  o  ${YELLOW}rollback.sh $ENV_NAME <nombre>${NC}"
  echo ""
}

# ── restore ─────────────────────────────────────────────────────────────────
restore_backup() {
  local TARGET="$1"

  if [ "$TARGET" = "last" ]; then
    TARGET=$(ls -dt "$BACKUP_BASE"/[0-9]* 2>/dev/null | head -1 | xargs -r basename || true)
    [ -n "$TARGET" ] || { err "No hay backups en $BACKUP_BASE"; exit 1; }
    echo -e "${CYAN}ℹ️  Backup más reciente: $TARGET${NC}"
  fi

  # Solo nombres válidos (evita rutas tipo ../../)
  [[ "$TARGET" =~ ^(pre-rollback_)?[0-9]{8}_[0-9]{6}$ ]] || { err "Nombre de backup no válido: $TARGET"; usage; exit 1; }

  local BACKUP_DIR="$BACKUP_BASE/$TARGET"
  [ -d "$BACKUP_DIR" ] || { err "No existe: $BACKUP_DIR"; list_backups; exit 1; }

  # WP_ROOT: variable > backup_info.txt. Si difieren, no se arriesga.
  local INFO_ROOT
  INFO_ROOT=$(info_value "$BACKUP_DIR" wp_root)
  if [ -n "${WP_ROOT:-}" ] && [ -n "$INFO_ROOT" ] && [ "$WP_ROOT" != "$INFO_ROOT" ]; then
    err "WP_ROOT ($WP_ROOT) no coincide con el del backup ($INFO_ROOT). ¿Entorno equivocado?"
    exit 1
  fi
  WP_ROOT="${WP_ROOT:-$INFO_ROOT}"
  [ -n "$WP_ROOT" ] || { err "No sé dónde está WordPress: pasa WP_ROOT=/ruta/public_html"; exit 1; }
  [ -f "$WP_ROOT/wp-config.php" ] || { err "$WP_ROOT no parece WordPress (falta wp-config.php)"; exit 1; }

  echo ""
  echo -e "${CYAN}🔄 Rollback de ${ENV_NAME}${NC}"
  echo -e "   Backup : ${YELLOW}$TARGET${NC}  ($(info_value "$BACKUP_DIR" fecha))"
  echo -e "   Destino: $WP_ROOT"
  echo ""

  if [ "$ASSUME_YES" -ne 1 ]; then
    if [ ! -t 0 ]; then
      err "Sin terminal para confirmar. Usa -y para continuar sin preguntar."
      exit 1
    fi
    echo -ne "${YELLOW}⚠️  Se sobrescribirán los archivos actuales de ${ENV_NAME}. ¿Continuar? (s/N): ${NC}"
    read -r CONFIRM
    [[ "$CONFIRM" =~ ^[sS]$ ]] || { echo "Cancelado."; exit 0; }
  fi

  # [1/4] Foto del estado actual, para poder deshacer el rollback
  echo "=== [1/4] Guardando estado actual"
  local SNAP="$BACKUP_BASE/pre-rollback_$(date +%Y%m%d_%H%M%S)"
  mkdir -p "$SNAP"
  local DIR
  for DIR in "${DIRS[@]}"; do
    [ -d "$WP_ROOT/$DIR" ] && cp -a "$WP_ROOT/$DIR" "$SNAP/$(basename "$DIR")"
  done
  {
    echo "fecha=$(date '+%Y-%m-%d %H:%M:%S')"
    echo "usuario=$(whoami)"
    echo "motivo=rollback a $TARGET"
    echo "wp_root=$WP_ROOT"
  } > "$SNAP/backup_info.txt"
  ok "$(basename "$SNAP")"
  ls -dt "$BACKUP_BASE"/pre-rollback_* 2>/dev/null | tail -n +4 | xargs -r rm -rf

  # [2/4] Restaurar: copia a temporal y luego intercambio con mv
  echo "=== [2/4] Restaurando directorios"
  local ERRORS=0
  for DIR in "${DIRS[@]}"; do
    local NAME SRC DEST TMP OLD
    NAME=$(basename "$DIR")
    SRC="$BACKUP_DIR/$NAME"
    DEST="$WP_ROOT/$DIR"
    TMP="$DEST.rollback-new"
    OLD="$DEST.rollback-old"
    if [ ! -d "$SRC" ]; then
      warn "$NAME no está en el backup (se deja como está)"
      continue
    fi
    rm -rf "$TMP" "$OLD"
    mkdir -p "$(dirname "$DEST")"
    if cp -a "$SRC" "$TMP"; then
      [ -e "$DEST" ] && mv "$DEST" "$OLD"
      mv "$TMP" "$DEST" && rm -rf "$OLD"
      ok "$NAME"
    else
      rm -rf "$TMP"
      err "$NAME: falló la copia (se mantiene la versión actual)"
      ERRORS=$((ERRORS + 1))
    fi
  done

  # [3/4] Permisos estándar de WordPress
  echo "=== [3/4] Permisos (755/644)"
  for DIR in "${DIRS[@]}"; do
    [ -d "$WP_ROOT/$DIR" ] || continue
    find "$WP_ROOT/$DIR" -type d -exec chmod 755 {} +
    find "$WP_ROOT/$DIR" -type f -exec chmod 644 {} +
  done
  ok "permisos"

  # [4/4] Caché
  echo "=== [4/4] Caché"
  local PHP_BIN WP_CLI_PHAR="$HOME/wp-cli.phar"
  PHP_BIN=$(search_php_bin || true)
  if [ -n "$PHP_BIN" ] && [ -f "$WP_CLI_PHAR" ]; then
    "$PHP_BIN" "$WP_CLI_PHAR" --allow-root --path="$WP_ROOT" cache flush >/dev/null 2>&1 \
      && ok "wp cache flush" || warn "wp cache flush falló"
    if "$PHP_BIN" "$WP_CLI_PHAR" --allow-root --path="$WP_ROOT" plugin is-active litespeed-cache >/dev/null 2>&1; then
      "$PHP_BIN" "$WP_CLI_PHAR" --allow-root --path="$WP_ROOT" litespeed-purge all >/dev/null 2>&1 \
        && ok "litespeed-purge all" || warn "litespeed-purge falló"
    fi
  else
    warn "sin PHP o sin ~/wp-cli.phar (se omite wp cache flush)"
  fi
  rm -rf "$WP_ROOT/wp-content/litespeed/css/" "$WP_ROOT/wp-content/litespeed/js/" 2>/dev/null || true
  [ -d "$WP_ROOT/wp-content/cache" ] && rm -rf "$WP_ROOT/wp-content/cache/"* 2>/dev/null || true
  ok "litespeed/css, litespeed/js, wp-content/cache"

  echo ""
  if [ "$ERRORS" -gt 0 ]; then
    err "Rollback terminado con $ERRORS error(es). Revisa el log."
    exit 1
  fi
  echo -e "${GREEN}✅ Rollback de ${ENV_NAME} completado → $TARGET${NC}"
  echo -e "${GRAY}   Para deshacerlo: rollback.sh $ENV_NAME $(basename "$SNAP")${NC}"
}

case "$ACTION" in
  list) list_backups ;;
  *)    restore_backup "$ACTION" ;;
esac
