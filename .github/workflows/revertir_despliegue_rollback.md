# Tutorial: Backup automático y Rollback manual en el servidor

> Complemento al `deploy.yml` actual.
> No reemplaza el `git revert` — es un rollback a nivel de archivos en el servidor,
> más rápido (segundos) y sin necesidad de tocar Git ni esperar el pipeline.

---

## Concepto

Antes de cada rsync, se guarda una copia de los directorios que se van a sobreescribir.
Si algo falla en producción, se restaura esa copia directamente desde el servidor.

```
$HOME/backups/
├── 20260421_143000/          ← backup de hoy (antes del deploy actual)
│   ├── flatsome-child/
│   ├── solu-admin-utils/
│   ├── solu-product-logs/
│   ├── solu-currencies-exchange-rate/
│   ├── solu-generate-html/
│   └── soluciones-tools/
├── 20260420_091500/          ← backup de ayer
└── 20260418_110000/          ← backup anterior
```

Se mantienen los **últimos 5 backups** automáticamente. Los más viejos se eliminan solos.

---

## PARTE 1 — Automatizar el backup en `deploy.yml`

Agregar este paso **antes del paso 4 (rsync)** en tu `deploy.yml`:

```yaml
      # ─────────────────────────────────────────────
      # 3.5 Backup pre-deploy
      # Guarda una copia de los directorios que se
      # van a sobreescribir con el rsync siguiente.
      # Permite rollback instantáneo sin tocar Git.
      # Se conservan los últimos 5 backups.
      # ─────────────────────────────────────────────
      - name: 💾 Backup pre-deploy
        run: |
          ssh -i ~/.ssh/navdyelstore_deploy \
              -o StrictHostKeyChecking=no \
              ${{ secrets.VPS_USER }}@${{ secrets.VPS_HOST }} << 'ENDSSH'

            WP_ROOT="/home/navdyelstore.it/public_html"
            BACKUP_BASE="$HOME/backups"
            BACKUP_DIR="$BACKUP_BASE/$(date +%Y%m%d_%H%M%S)"
            DIRS=(
              "wp-content/themes/flatsome-child"
              "wp-content/plugins/solu-admin-utils"
              "wp-content/plugins/solu-product-logs"
              "wp-content/plugins/solu-currencies-exchange-rate"
              "wp-content/plugins/solu-generate-html"
              "soluciones-tools"
            )

            echo ""
            echo "╔══════════════════════════════════════════════════════════╗"
            echo "║        💾 Backup pre-deploy                              ║"
            echo "╚══════════════════════════════════════════════════════════╝"
            echo ""

            # ── Crear directorio del backup ──────────────────────────────────
            mkdir -p "$BACKUP_DIR"
            echo "📁 Backup en: $BACKUP_DIR"
            echo ""

            # ── Copiar cada directorio ───────────────────────────────────────
            echo "=== [1/2] Copiando directorios ==="
            ERRORS=0
            for DIR in "${DIRS[@]}"; do
              FULL="$WP_ROOT/$DIR"
              DEST="$BACKUP_DIR/$(basename $DIR)"
              if [ -d "$FULL" ]; then
                cp -r "$FULL" "$DEST"
                SIZE=$(du -sh "$DEST" | cut -f1)
                echo "  ✅ $(basename $DIR) — $SIZE"
              else
                echo "  ⚠️  $(basename $DIR) — no existe en producción (se saltea)"
              fi
            done

            # ── Guardar metadata del backup ──────────────────────────────────
            cat > "$BACKUP_DIR/backup_info.txt" << EOF
fecha=$(date '+%Y-%m-%d %H:%M:%S')
usuario=$(whoami)
directorios=${#DIRS[@]}
wp_root=$WP_ROOT
EOF
            echo ""

            # ── Limpiar backups antiguos (mantener últimos 5) ────────────────
            echo "=== [2/2] Limpiando backups antiguos ==="
            TOTAL=$(ls -dt "$BACKUP_BASE"/[0-9]* 2>/dev/null | wc -l)
            if [ "$TOTAL" -gt 5 ]; then
              ls -dt "$BACKUP_BASE"/[0-9]* | tail -n +6 | while read OLD; do
                rm -rf "$OLD"
                echo "  🗑️  Eliminado: $(basename $OLD)"
              done
            else
              echo "  ✅ $TOTAL backup(s) — no se necesita limpiar"
            fi

            echo ""
            echo "=== ✅ Backup completado: $(basename $BACKUP_DIR) ==="
          ENDSSH
```

---

## PARTE 2 — Script de rollback manual en el servidor

Crear este script una sola vez en el servidor.
Se ejecuta cuando hay un error en producción y se necesita rollback inmediato.

### Crear el script en el VPS

Conectarte al servidor como `navdy7374`:

```bash
ssh -i ~/.ssh/navdyelstore_deploy navdy7374@162.0.238.212
```

Crear el script:

```bash
mkdir -p ~/scripts
nano ~/scripts/rollback.sh
```

Pegar este contenido:

```bash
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
```

Darle permisos de ejecución:

```bash
chmod +x ~/scripts/rollback.sh
```

---

## PARTE 3 — Cómo usarlo cuando hay un error en producción

### Ver qué backups hay disponibles

```bash
ssh -i ~/.ssh/navdyelstore_deploy navdy7374@162.0.238.212

~/scripts/rollback.sh list
```

Salida esperada:
```
╔══════════════════════════════════════════════════════════╗
║        💾 Backups disponibles                            ║
╚══════════════════════════════════════════════════════════╝

  [más reciente] 20260421_143000  |  12M  |  2026-04-21 14:30:00
  [2]            20260420_091500  |  11M  |  2026-04-20 09:15:00
  [3]            20260418_110000  |  11M  |  2026-04-18 11:00:00

  Total: 3 backup(s). Se conservan los últimos 5.

  Para restaurar:
  ./rollback.sh 20260421_143000   (más reciente)
  ./rollback.sh last              (alias para el más reciente)
```

---

### Restaurar el backup más reciente (el de antes del deploy que falló)

```bash
~/scripts/rollback.sh last
```

---

### Restaurar un backup específico

```bash
~/scripts/rollback.sh 20260420_091500
```

---

### Flujo completo cuando hay un error

```bash
# 1. Conectarte al servidor
ssh -i ~/.ssh/navdyelstore_deploy navdy7374@162.0.238.212

# 2. Ver los backups disponibles
~/scripts/rollback.sh list

# 3. Restaurar (el más reciente es el de antes del deploy que rompió todo)
~/scripts/rollback.sh last

# 4. Verificar que el sitio volvió a funcionar en el navegador

# 5. Cuando corrijas el código en dev, hacer el merge y push a master normalmente
```

---

## PARTE 4 — Cuándo usar cada método de rollback

| Situación | Método recomendado | Tiempo |
|---|---|---|
| Error detectado en minutos tras el deploy | `rollback.sh last` | segundos |
| Quieres volver a un deploy específico de días atrás | `rollback.sh FECHA` | segundos |
| El error está también en commits anteriores | `git revert` en master | 3-5 min |
| Error grave que afecta BD + archivos | Snapshot del VPS | 5-10 min |

---

## PARTE 5 — Verificar que el sistema funciona (primera vez)

Después de hacer el primer deploy con el nuevo paso de backup, verificar:

```bash
ssh -i ~/.ssh/navdyelstore_deploy navdy7374@162.0.238.212

# Ver que el backup se creó
ls -lh ~/backups/

# Ver el contenido del backup más reciente
ls -lh ~/backups/$(ls -t ~/backups/ | head -1)/

# Ver la metadata
cat ~/backups/$(ls -t ~/backups/ | head -1)/backup_info.txt
```

---

## Resumen de archivos creados

```
/home/navdyelstore.it/
├── backups/                    ← creado automáticamente por el deploy
│   ├── 20260421_143000/        ← un directorio por cada deploy
│   └── ...
└── scripts/
    └── rollback.sh             ← script de rollback manual  ← tú lo creas
```

Y en el `deploy.yml` se agrega **un único paso nuevo** antes del rsync:
el paso `💾 Backup pre-deploy`.