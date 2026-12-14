#!/usr/bin/env bash
# =============================================================================
# Script: rollback.sh
# Descripción: Restaura un backup previo al deploy en producción
# Ubicación: /home/navdyelstore.it/scripts/rollback.sh
# Uso:
#   ./rollback.sh              → muestra los backups disponibles
#   ./rollback.sh list         → lista backups con tamaño y fecha
#   ./rollback.sh 20260421_143000   → restaura ese backup
#   ./rollback.sh last         → restaura el backup más reciente
# =============================================================================

set -euo pipefail

WP_ROOT="/home/navdyelstore.it/public_html"
BACKUP_BASE="$HOME/backups"
DIRS=(
  "wp-content/themes/flatsome-child"
  "wp-content/plugins/solu-admin-utils"
  "wp-content/plugins/solu-product-logs"
  "wp-content/plugins/solu-currencies-exchange-rate"
  "wp-content/plugins/solu-generate-html"
  "soluciones-tools"
)

# ── Colores ──────────────────────────────────────────────────────────────────
GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
GRAY='\033[0;90m'
NC='\033[0m'

# ── Función: detectar binario de PHP ─────────────────────────────────────────
search_php_bin() {
  local possible_paths=(
    "/usr/local/lsws/lsphp83/bin/php"
    "/usr/local/lsws/lsphp82/bin/php"
    "/usr/local/lsws/lsphp81/bin/php"
    "/opt/alt/php83/usr/bin/php"
    "/opt/alt/php82/usr/bin/php"
    "/opt/alt/php81/usr/bin/php"
    "/usr/bin/php"
    "php"
  )
  for path in "${possible_paths[@]}"; do
    [[ -x "$path" ]] 2>/dev/null && echo "$path" && return 0
  done
  local default_php
  default_php=$(command -v php 2>/dev/null || true)
  [[ -n "$default_php" ]] && echo "$default_php" && return 0
  return 1
}

# ── Función: listar backups ──────────────────────────────────────────────────
list_backups() {
  echo ""
  echo -e "${CYAN}╔══════════════════════════════════════════════════════════╗${NC}"
  echo -e "${CYAN}║        💾 Backups disponibles                            ║${NC}"
  echo -e "${CYAN}╚══════════════════════════════════════════════════════════╝${NC}"
  echo ""

  local COUNT=0
  local LATEST=""

  if [ ! -d "$BACKUP_BASE" ] || [ -z "$(ls -A $BACKUP_BASE 2>/dev/null)" ]; then
    echo -e "  ${YELLOW}⚠️  No hay backups disponibles en $BACKUP_BASE${NC}"
    echo ""
    return 0
  fi

  for BACKUP in $(ls -dt "$BACKUP_BASE"/[0-9]* 2>/dev/null); do
    COUNT=$((COUNT + 1))
    NAME=$(basename "$BACKUP")
    SIZE=$(du -sh "$BACKUP" 2>/dev/null | cut -f1)
    FECHA=""
    [ -f "$BACKUP/backup_info.txt" ] && FECHA=$(grep '^fecha=' "$BACKUP/backup_info.txt" 2>/dev/null | cut -d= -f2 || true)
    if [ $COUNT -eq 1 ]; then
      LATEST="$NAME"
      echo -e "  ${GREEN}[más reciente]${NC} $NAME  |  $SIZE  |  $FECHA"
    else
      echo -e "  ${GRAY}[$COUNT]${NC}             $NAME  |  $SIZE  |  $FECHA"
    fi
  done

  echo ""
  echo -e "  ${GRAY}Total: $COUNT backup(s). Se conservan los últimos 5.${NC}"
  echo ""
  echo -e "  ${CYAN}Para restaurar:${NC}"
  echo -e "  ${YELLOW}./rollback.sh $LATEST${NC}   (más reciente)"
  echo -e "  ${YELLOW}./rollback.sh last${NC}       (alias para el más reciente)"
  echo ""
}

# ── Función: restaurar backup ────────────────────────────────────────────────
restore_backup() {
  local TARGET="$1"

  # Resolver alias 'last'
  if [ "$TARGET" = "last" ]; then
    TARGET=$(ls -dt "$BACKUP_BASE"/[0-9]* 2>/dev/null | head -1 | xargs basename)
    if [ -z "$TARGET" ]; then
      echo -e "${RED}❌ No hay backups disponibles.${NC}"
      exit 1
    fi
    echo -e "${CYAN}ℹ️  Usando el backup más reciente: $TARGET${NC}"
  fi

  local BACKUP_DIR="$BACKUP_BASE/$TARGET"

  # Validar que existe
  if [ ! -d "$BACKUP_DIR" ]; then
    echo -e "${RED}❌ Backup no encontrado: $BACKUP_DIR${NC}"
    echo ""
    list_backups
    exit 1
  fi

  echo ""
  echo -e "${CYAN}╔══════════════════════════════════════════════════════════╗${NC}"
  echo -e "${CYAN}║        🔄 Rollback en curso                              ║${NC}"
  echo -e "${CYAN}╚══════════════════════════════════════════════════════════╝${NC}"
  echo ""
  echo -e "  📁 Restaurando desde: ${YELLOW}$TARGET${NC}"
  echo -e "  🎯 Destino          : $WP_ROOT"
  echo ""

  # Mostrar info del backup
  if [ -f "$BACKUP_DIR/backup_info.txt" ]; then
    echo -e "  ${GRAY}Backup creado: $(grep '^fecha=' $BACKUP_DIR/backup_info.txt | cut -d= -f2)${NC}"
    echo ""
  fi

  # Confirmación
  echo -e "${YELLOW}⚠️  Esto sobreescribirá los archivos actuales en producción.${NC}"
  echo -n "   ¿Confirmar rollback? (s/N): "
  read -r CONFIRM
  if [[ ! "$CONFIRM" =~ ^[sS]$ ]]; then
    echo -e "${GRAY}Rollback cancelado.${NC}"
    exit 0
  fi

  echo ""
  echo "=== [1/3] Restaurando directorios ==="
  local ERRORS=0

  for DIR in "${DIRS[@]}"; do
    local DIRNAME=$(basename "$DIR")
    local SRC="$BACKUP_DIR/$DIRNAME"
    local DEST="$WP_ROOT/$DIR"
    local DEST_PARENT=$(dirname "$DEST")

    if [ -d "$SRC" ]; then
      # Eliminar el directorio actual y restaurar desde backup
      rm -rf "$DEST"
      mkdir -p "$DEST_PARENT"
      cp -r "$SRC" "$DEST"
      echo -e "  ${GREEN}✅ $DIRNAME${NC}"
    else
      echo -e "  ${YELLOW}⚠️  $DIRNAME — no existe en el backup (saltado)${NC}"
    fi
  done

  # Ajustar permisos
  echo ""
  echo "=== [2/3] Ajustando permisos ==="
  for DIR in "${DIRS[@]}"; do
    FULL="$WP_ROOT/$DIR"
    if [ -d "$FULL" ]; then
      find "$FULL" -type d -exec chmod 755 {} +
      find "$FULL" -type f -exec chmod 644 {} +
      echo -e "  ${GREEN}✅ $(basename $DIR)${NC}"
    fi
  done

  # Limpiar caché
  echo ""
  echo "=== [3/3] Limpiando caché ==="
  WP_CLI_PHAR="$HOME/wp-cli.phar"
  if [ -f "$WP_CLI_PHAR" ]; then
    PHP_BIN=$(search_php_bin) || true
    if [ -z "${PHP_BIN:-}" ]; then
      echo -e "  ${YELLOW}⚠️  No se encontró un binario de PHP (litespeed-purge omitido)${NC}"
    else
      echo -e "  ${GRAY}PHP detectado: $PHP_BIN${NC}"
    fi
    [ -n "${PHP_BIN:-}" ] && "$PHP_BIN" "$WP_CLI_PHAR" --allow-root --path="$WP_ROOT" litespeed-purge all 2>/dev/null \
      && echo -e "  ${GREEN}✅ litespeed-purge all — OK${NC}" \
      || echo -e "  ${YELLOW}⚠️  litespeed-purge falló (no crítico)${NC}"
  fi
  rm -rf "$WP_ROOT/wp-content/litespeed/css/" 2>/dev/null && echo -e "  ${GREEN}✅ litespeed/css${NC}" || true
  rm -rf "$WP_ROOT/wp-content/litespeed/js/"  2>/dev/null && echo -e "  ${GREEN}✅ litespeed/js${NC}"  || true
  rm -rf "$WP_ROOT/wp-content/cache/"         2>/dev/null && echo -e "  ${GREEN}✅ cache dir${NC}"     || true

  echo ""
  echo -e "${GREEN}╔══════════════════════════════════════════════════════════╗${NC}"
  echo -e "${GREEN}║  ✅ Rollback completado — restaurado desde: $TARGET ${NC}"
  echo -e "${GREEN}╚══════════════════════════════════════════════════════════╝${NC}"
  echo ""
}

# ── Main ─────────────────────────────────────────────────────────────────────
case "${1:-list}" in
  list|"")
    list_backups
    ;;
  last|[0-9]*)
    restore_backup "$1"
    ;;
  *)
    echo -e "${RED}Uso: ./rollback.sh [list|last|YYYYMMDD_HHMMSS]${NC}"
    exit 1
    ;;
esac