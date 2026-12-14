## Simulación manual completa desde tu Ubuntu local

---

### PASO 0 — Define las variables (una sola vez)

```bash
# ── SSH ──────────────────────────────────────────────────
VPS_HOST="162.0.238.212"
VPS_USER="navdy7374"
SSH_KEY="$HOME/.ssh/navdyelstore_deploy"
SSH_OPTS="-i $SSH_KEY -o StrictHostKeyChecking=no"

# ── Rutas ────────────────────────────────────────────────
REPO_URL="https://github.com/cesar23/navdyelstore.it"
REPO_BRANCH="dev"
REPO_DIR="$HOME/deploy-test/navdyelstore.it"   # donde se clona localmente

LOCAL_BASE="$REPO_DIR/www/html/public_html"
REMOTE_BASE="/home/navdyelstore.it/public_html"

# ── Directorios a desplegar ──────────────────────────────
DIRS=(
  "wp-content/themes/flatsome-child"
  "wp-content/plugins/solu-admin-utils"
  "wp-content/plugins/solu-product-logs"
  "wp-content/plugins/solu-currencies-exchange-rate"
  "wp-content/plugins/solu-generate-html"
  "soluciones-tools"
)
```

---

### PASO 1 — Clonar el repositorio rama `dev`

```bash
# Crear directorio de trabajo limpio
mkdir -p "$HOME/deploy-test"
cd "$HOME/deploy-test"

# Clonar solo la rama dev (--depth 1 = sin historial, más rápido)
git clone \
  --branch "$REPO_BRANCH" \
  --depth 1 \
  "$REPO_URL" \
  navdyelstore.it

# Verificar que quedó bien
echo "── Rama clonada ──────────────────────────────"
cd navdyelstore.it
git branch
git log --oneline -3
```

Si el repo es privado y pide credenciales, usa el token de GitHub:
```bash
git clone \
  --branch "$REPO_BRANCH" \
  --depth 1 \
  https://TU_TOKEN@github.com/cesar23/navdyelstore.it \
  navdyelstore.it
```

---

### PASO 2 — Verificar clave SSH

```bash
ls -la $SSH_KEY
# debe mostrar: -rw------- (600)

# Si los permisos están mal:
chmod 600 $SSH_KEY
```

---

### PASO 3 — Verificar conexión SSH al servidor

```bash
ssh $SSH_OPTS $VPS_USER@$VPS_HOST "whoami && pwd && echo '✅ Conexión OK'"

# Respuesta esperada:
# navdy7374
# /home/navdyelstore.it
# ✅ Conexión OK
```

Si esto falla, no continúes.

---

### PASO 4 — Verificar que los directorios locales existen en el repo

```bash
echo "── Verificando directorios locales ──────────────"
for DIR in "${DIRS[@]}"; do
  if [ -d "$LOCAL_BASE/$DIR" ]; then
    COUNT=$(find "$LOCAL_BASE/$DIR" -type f | wc -l)
    echo "  ✅ $DIR ($COUNT archivos)"
  else
    echo "  ❌ NO EXISTE: $LOCAL_BASE/$DIR"
  fi
done
```

---

### PASO 5 — Verificar permisos en el servidor

```bash
ssh $SSH_OPTS $VPS_USER@$VPS_HOST bash << 'ENDSSH'

WP_ROOT="/home/navdyelstore.it/public_html"
DIRS=(
  "wp-content/themes/flatsome-child"
  "wp-content/plugins/solu-admin-utils"
  "wp-content/plugins/solu-product-logs"
  "wp-content/plugins/solu-currencies-exchange-rate"
  "wp-content/plugins/solu-generate-html"
  "soluciones-tools"
)

echo "👤 Usuario : $(whoami)"
echo "🏠 Home    : $HOME"
echo ""

echo "── public_html ──────────────────────────────────"
stat -c "  owner=%U:%G perms=%a" "$WP_ROOT"
[ -w "$WP_ROOT" ] && echo "  ✅ escritura OK" || echo "  ❌ sin escritura"
echo ""

echo "── Directorios destino ──────────────────────────"
for DIR in "${DIRS[@]}"; do
  FULL="$WP_ROOT/$DIR"
  if [ -d "$FULL" ]; then
    echo "  ✅ $(stat -c '%U:%G %a' $FULL) — $DIR"
  else
    echo "  ⚠️  NO EXISTE (se creará) — $DIR"
  fi
done

echo ""
DISK_USE=$(df "$WP_ROOT" | awk 'NR==2{print $5}' | tr -d '%')
DISK_INFO=$(df -h "$WP_ROOT" | awk 'NR==2{print "usado="$3" libre="$4" uso="$5}')
echo "── Disco: $DISK_INFO ────────────────────────────"
[ "$DISK_USE" -ge 90 ] && echo "  ❌ CRÍTICO" || echo "  ✅ OK"

ENDSSH
```

---

### PASO 6 — Dry-run de rsync (simulación sin tocar nada)

```bash
echo "════════════════════════════════════════════════"
echo "  DRY-RUN — sin modificar nada en el servidor"
echo "════════════════════════════════════════════════"

for DIR in "${DIRS[@]}"; do
  echo ""
  echo "── DRY-RUN: $DIR ────────────────────────────"

  rsync -avz --delete \
    --dry-run \
    --no-times \
    --omit-dir-times \
    --exclude='.phpunit.cache/' \
    --exclude='.phpunit.result.cache' \
    --exclude='tests/' \
    --exclude='coverage/' \
    --exclude='phpunit.xml' \
    --exclude='composer.lock' \
    --exclude='README.md' \
    -e "ssh $SSH_OPTS" \
    "$LOCAL_BASE/$DIR/" \
    "$VPS_USER@$VPS_HOST:$REMOTE_BASE/$DIR/"

  echo "  EXIT CODE: $?"
done
```

Revisa cada bloque. Líneas con `>f` = archivo nuevo, `>f.st` = archivo modificado, `*deleting` = se borraría. Si algo se ve raro, para aquí.

---

### PASO 7 — rsync real uno por uno

```bash
# Empieza por el primero, cambia el índice [0] → [1] → [2]...
DIR="${DIRS[0]}"

echo "── Sincronizando: $DIR ──────────────────────────"
rsync -avz --delete \
  --no-times \
  --omit-dir-times \
  --exclude='.phpunit.cache/' \
  --exclude='.phpunit.result.cache' \
  --exclude='tests/' \
  --exclude='coverage/' \
  --exclude='phpunit.xml' \
  --exclude='composer.lock' \
  --exclude='README.md' \
  -e "ssh $SSH_OPTS" \
  "$LOCAL_BASE/$DIR/" \
  "$VPS_USER@$VPS_HOST:$REMOTE_BASE/$DIR/"

echo "EXIT CODE: $?"
```

Cuando todos se vean bien, el bucle completo:

```bash
for DIR in "${DIRS[@]}"; do
  echo ""
  echo "── Sincronizando: $DIR ──────────────────────"
  rsync -avz --delete \
    --no-times \
    --omit-dir-times \
    --exclude='.phpunit.cache/' \
    --exclude='.phpunit.result.cache' \
    --exclude='tests/' \
    --exclude='coverage/' \
    --exclude='phpunit.xml' \
    --exclude='composer.lock' \
    --exclude='README.md' \
    -e "ssh $SSH_OPTS" \
    "$LOCAL_BASE/$DIR/" \
    "$VPS_USER@$VPS_HOST:$REMOTE_BASE/$DIR/" \
  || echo "  ❌ EXIT CODE: $?"
done
```

---

### PASO 8 — Permisos y caché post-deploy

```bash
ssh $SSH_OPTS $VPS_USER@$VPS_HOST bash << 'ENDSSH'

WP_ROOT="/home/navdyelstore.it/public_html"
DIRS=(
  "wp-content/themes/flatsome-child"
  "wp-content/plugins/solu-admin-utils"
  "wp-content/plugins/solu-product-logs"
  "wp-content/plugins/solu-currencies-exchange-rate"
  "wp-content/plugins/solu-generate-html"
  "soluciones-tools"
)

# ── 1. Permisos ──────────────────────────────────────────
echo "=== [1/4] Ajustando permisos ==="
for DIR in "${DIRS[@]}"; do
  FULL="$WP_ROOT/$DIR"
  if [ -d "$FULL" ]; then
    find "$FULL" -type d -exec chmod 755 {} \;
    find "$FULL" -type f -exec chmod 644 {} \;
    echo "  ✅ $DIR — $(stat -c '%U:%G %a' $FULL)"
  fi
done

# ── 2. Limpiar archivos en disco ─────────────────────────
echo ""
echo "=== [2/4] Limpiando archivos de caché en disco ==="
rm -rf "$WP_ROOT/wp-content/litespeed/css/" 2>/dev/null && echo "  ✅ litespeed/css" || true
rm -rf "$WP_ROOT/wp-content/litespeed/js/"  2>/dev/null && echo "  ✅ litespeed/js"  || true
rm -rf "$WP_ROOT/wp-content/cache/"         2>/dev/null && echo "  ✅ cache dir"      || true

# ── 3. WP-CLI purge ──────────────────────────────────────
echo ""
echo "=== [3/4] Purge via WP-CLI ==="
if command -v wp &>/dev/null; then
  wp litespeed-purge all --path="$WP_ROOT" --allow-root \
    && echo "  ✅ OK" \
    || echo "  ⚠️  falló (no crítico)"
else
  echo "  ⚠️  wp-cli no encontrado"
fi

# ── 4. curl PURGE ────────────────────────────────────────
echo ""
echo "=== [4/4] Purge via curl ==="
HTTP_CODE=$(curl -s -o /dev/null -w "%{http_code}" \
  -X PURGE \
  --connect-timeout 10 \
  https://navdyelstore.it/)
echo "  HTTP response: $HTTP_CODE"
[ "$HTTP_CODE" = "200" ] \
  && echo "  ✅ Purge OK" \
  || echo "  ⚠️  HTTP $HTTP_CODE (puede ser normal sin caché activa)"

ENDSSH
```

---

### PASO 9 — Limpiar el clone local (opcional)

```bash
rm -rf "$HOME/deploy-test/navdyelstore.it"
echo "✅ Clone local eliminado"
```

---

### Resumen del orden

```
PASO 0 → definir variables
PASO 1 → git clone rama dev
PASO 2 → clave SSH tiene permisos 600
PASO 3 → conexión SSH funciona como navdy7374
PASO 4 → directorios locales existen en el repo
PASO 5 → permisos en el servidor OK
PASO 6 → dry-run: ver qué haría rsync sin tocar nada  ← el más importante
PASO 7 → rsync real, uno por uno primero, luego bucle
PASO 8 → permisos post-deploy y limpieza de caché
PASO 9 → limpiar clone local
```