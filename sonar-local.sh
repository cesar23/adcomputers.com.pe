#!/usr/bin/env bash
# =============================================================
# sonar-local.sh - Reproduce en local el análisis de SonarCloud del CI
#   ci.yml / deploy-dry-run.yml:
#     🧪 phpunit (matrix: un job por plugin, PCOV, coverage/clover.xml)
#        └──► 📊 sonarcloud (needs: phpunit → recupera los clover.xml,
#                            verifica token/proyecto y lanza el scanner)
#   deploy.yml NO escanea: solo exige que el check "SonarCloud Code
#   Analysis" del PR esté en verde (si vars.SONAR_ENABLED == 'true').
#
# Uso (siempre desde la RAÍZ del repo, donde está sonar-project.properties):
#   bash sonar-local.sh props   -> muestra lo que se leyó del .properties
#   bash sonar-local.sh cov     -> = job phpunit: tests + coverage de cada plugin
#   bash sonar-local.sh check   -> = paso "🔐 Verificar token y proyecto" (solo lectura)
#   bash sonar-local.sh gate N  -> estado del quality gate del PR N (solo lectura)
#   bash sonar-local.sh scan    -> cov + scanner contra SonarQube LOCAL (Docker)
#                                  + espera el Quality Gate (como deploy-dry-run)
#
# !! NUNCA se lanza el scanner contra SonarCloud: en el plan gratis se
#    subiría como "master" y pisaría el análisis real con tu código local.
# !! Los tokens se piden con read -s: no se ven, no quedan en el historial
#    y no se guardan en ningún archivo.
# =============================================================
set -euo pipefail

SONAR_CLOUD=https://sonarcloud.io
SONAR_LOCAL=${SONAR_LOCAL:-http://localhost:9000}
PROPS=sonar-project.properties
# Vendor de cada plugin FUERA de /mnt/e (ver CLAUDE.md): ~/.vendors/<plugin>
VENDORS_BASE=${VENDORS_BASE:-$HOME/.vendors}

# --- Comprobación inicial: ¿estamos en la raíz del repo? ---------------
[ -f "$PROPS" ] || { echo "❌ No encuentro $PROPS. Ejecuta el script desde la raíz del repo."; exit 1; }

# Lee una clave del .properties como lo hace el scanner:
#   • une las líneas que terminan en "\" (valores en varias líneas)
#   • ignora comentarios (# o !), quita \r (CRLF), espacios y tabs
#   • compara la clave como texto exacto (sin regex)
# El prop() anterior (grep | cut) solo leía la PRIMERA línea: en
# "sonar.php.coverage.reportPaths=\" devolvía "\" y no las rutas.
prop() {
  awk -v k="$1" '
    { sub(/\r$/, "") }
    !cont && /^[[:space:]]*[#!]/ { next }
    { s = (cont ? buf : "") $0 }
    s ~ /\\$/ { buf = substr(s, 1, length(s) - 1); cont = 1; next }
    {
      cont = 0; buf = ""
      n = index(s, "="); if (n == 0) next
      key = substr(s, 1, n - 1); gsub(/[ \t]/, "", key)
      if (key == k) { val = substr(s, n + 1); gsub(/[ \t]/, "", val); print val; exit }
    }' "$PROPS"
}

# "a,b,c" -> una ruta por línea, sin vacíos
split_list() { tr ',' '\n' <<< "$1" | sed '/^$/d'; }

KEY=$(prop sonar.projectKey)
ORG=$(prop sonar.organization)
# rutas del coverage que  genera el reporte
COV=$(prop sonar.php.coverage.reportPaths)
TESTS=$(prop sonar.tests)
[ -n "$KEY" ] || { echo "❌ sonar.projectKey vacío o comentado en $PROPS"; exit 1; }
[ -n "$COV" ] || { echo "❌ sonar.php.coverage.reportPaths vacío en $PROPS"; exit 1; }

mapfile -t COV_LIST   < <(split_list "$COV")
mapfile -t TESTS_LIST < <(split_list "$TESTS")

# Plugins a probar = carpeta de cada clover.xml de reportPaths
#   .../plugins/<plugin>/coverage/clover.xml -> .../plugins/<plugin>
# Así el script prueba EXACTAMENTE lo que Sonar va a leer (en el CI
# es la matrix del job phpunit; las dos listas deben coincidir).
PLUGIN_DIRS=()
for c in "${COV_LIST[@]}"; do PLUGIN_DIRS+=("$(dirname "$(dirname "$c")")"); done

# Nombre del repo (en el CI: github.event.repository.name)
REPO_NAME=$(basename "$(git remote get-url origin 2>/dev/null || pwd)" .git)

show_props() {
  echo "projectKey   = $KEY"
  echo "organization = $ORG"
  echo "repo         = $REPO_NAME"
  echo "sources      = $(prop sonar.sources)"
  echo "tests:";    printf '  • %s\n' "${TESTS_LIST[@]}"
  echo "coverage:"; printf '  • %s\n' "${COV_LIST[@]}"
  echo
}

# 🛡️ Misma protección que deploy-dry-run.yml: la clave debe contener el
#    nombre del repo, o se pisaría el panel de OTRO proyecto.
check_key_repo() {
  case "$KEY" in
    *"$REPO_NAME"*) echo "✅ El projectKey es de este repo ($REPO_NAME)" ;;
    *) echo "❌ sonar.projectKey ($KEY) no es de '$REPO_NAME'."
       echo "   Pon en $PROPS la clave del proyecto de este repo."; exit 1 ;;
  esac
}

ask_token() {  # $1 = texto de la pregunta
  read -rsp "$1: " TOKEN; echo
  [ -n "$TOKEN" ] || { echo "❌ Token vacío"; exit 1; }
}

# Llamada autenticada a la API de SonarCloud.
#   Se usa la cabecera "Authorization: Bearer <token>" en vez de
#   la autenticación básica de curl (opción -u). Funciona igual en SonarCloud y además
#   Gitleaks no la confunde con una credencial escrita en el código
#   (esa forma dispara la regla curl-auth-user).
api() { curl -s -H "Authorization: Bearer $TOKEN" "$@"; }

# -------------------------------------------------------------
# = job "🧪 PHPUnit" (matrix) + "📥 Recuperar coverage"
# -------------------------------------------------------------
run_coverage() {
  # El CI usa PHP 8.3 + PCOV (Xdebug rompe los tests que esperan
  # DateMalformedStringException). Sin PCOV no hay clover.xml.
  command -v php >/dev/null      || { echo "❌ php no está instalado"; exit 1; }
  command -v composer >/dev/null || { echo "❌ composer no está instalado"; exit 1; }
  PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
  [ "$PHPV" = "8.3" ] || echo "⚠️  PHP $PHPV en local; el CI usa 8.3"
  php -m | grep -qi '^pcov$' || {
    echo "❌ Falta la extensión PCOV (el CI usa coverage: pcov)"
    echo "   sudo apt install php$PHPV-pcov"; exit 1; }
  echo "✅ PHP $PHPV + PCOV"

  local FAILED=()
  for dir in "${PLUGIN_DIRS[@]}"; do
    local plugin; plugin=$(basename "$dir")
    echo; echo "▶ 🧪 PHPUnit ($plugin)"
    [ -f "$dir/phpunit.xml" ] || { echo "❌ $dir/phpunit.xml no existe"; FAILED+=("$plugin"); continue; }

    # Igual que el CI pero con el vendor en ~/.vendors/<plugin>.
    # tests/bootstrap/bootstrap.php lee COMPOSER_VENDOR_DIR para el autoload.
    # Subshell ( ... ) → el cd y el export no salen de aquí.
    if ( cd "$dir"
         export COMPOSER_VENDOR_DIR="$VENDORS_BASE/$plugin"
         export XDEBUG_MODE=off          # por si Xdebug también está cargado
         rm -f coverage/clover.xml       # nunca reusar un clover viejo
         composer install --no-interaction --prefer-dist --no-progress
         php -d pcov.enabled=1 -d pcov.directory=. \
           "$COMPOSER_VENDOR_DIR/bin/phpunit" -c phpunit.xml \
           --coverage-clover=coverage/clover.xml \
           --testdox ); then
      echo "✅ $plugin OK"
    else
      echo "❌ $plugin: tests fallidos"; FAILED+=("$plugin")
    fi
  done

  # fail-fast: false → se prueban todos, pero sonarcloud tiene
  # needs: phpunit: si UNO falla, en el CI el scan no se ejecuta.
  if [ ${#FAILED[@]} -gt 0 ]; then
    echo; echo "❌ Fallaron: ${FAILED[*]} → en el CI el job SonarCloud no correría"; exit 1
  fi

  # ¿Está cada clover.xml donde lo busca sonar.php.coverage.reportPaths?
  # clover.xml guarda rutas ABSOLUTAS: deben empezar por la ruta actual
  # del repo o Sonar no casa los archivos (→ 0 % de cobertura).
  echo
  for c in "${COV_LIST[@]}"; do
    [ -s "$c" ] || { echo "❌ No existe $c (revisa la ruta en $PROPS)"; exit 1; }
    local n; n=$(grep -c "<file name=\"$PWD/" "$c" || true)
    [ "$n" -gt 0 ] || { echo "❌ $c no tiene rutas bajo $PWD → Sonar daría 0 %"; exit 1; }
    echo "✅ Coverage en $c ($n archivos)"
  done
}

case "${1:-}" in

props)
  show_props
  for t in "${TESTS_LIST[@]}"; do [ -d "$t" ] || echo "⚠️  sonar.tests: no existe $t"; done
  ;;

cov)
  show_props
  run_coverage
  ;;

# -------------------------------------------------------------
# A) Mismo diagnóstico que el paso "🔐 Verificar token y proyecto"
# -------------------------------------------------------------
check)
  show_props
  check_key_repo
  ask_token "Token de SonarCloud (uno propio para local, no el del CI)"

  # 1-2. ¿Token válido?  La API responde {"valid":true}
  api "$SONAR_CLOUD/api/authentication/validate" | grep -q '"valid":true' \
    || { echo "❌ Token caducado o revocado"; exit 1; }
  echo "✅ Token válido"

  # 3. ¿Acceso al proyecto?  Solo nos interesa el código HTTP (200 = OK)
  HTTP=$(api -o /dev/null -w "%{http_code}" \
    "$SONAR_CLOUD/api/components/show?component=$KEY")
  [ "$HTTP" = "200" ] || { echo "❌ HTTP $HTTP — sin acceso al proyecto $KEY"; exit 1; }
  echo "✅ Acceso al proyecto OK"

  # Extra: estado del quality gate de master (lo que ves en el Overview)
  echo; echo "Quality gate de master:"
  api "$SONAR_CLOUD/api/qualitygates/project_status?projectKey=$KEY&branch=master"; echo
  ;;

# -------------------------------------------------------------
# Estado del quality gate de un PR (= check "SonarCloud Code Analysis",
# el que exige el gate de deploy.yml)
# -------------------------------------------------------------
gate)
  PR="${2:-}"; [ -n "$PR" ] || { echo "Uso: bash sonar-local.sh gate <número de PR>"; exit 1; }
  ask_token "Token de SonarCloud"
  api "$SONAR_CLOUD/api/qualitygates/project_status?projectKey=$KEY&pullRequest=$PR"; echo
  echo '→ Busca "status":"OK" (pasa) o "status":"ERROR" (mira qué condición falló)'
  ;;

# -------------------------------------------------------------
# C) Equivalente a: job phpunit (x2) + "📥 Recuperar coverage"
#    + "📊 SonarCloud Scan + Quality Gate" de deploy-dry-run.yml,
#    pero contra un SonarQube LOCAL en Docker
# -------------------------------------------------------------
scan)
  # 🛡️ Doble seguro: jamás contra SonarCloud
  case "$SONAR_LOCAL" in *sonarcloud*) echo "❌ SONAR_LOCAL apunta a SonarCloud. Abortado."; exit 1 ;; esac
  show_props
  check_key_repo

  # 1. ¿Está el servidor local arrancado?
  STATUS=$(curl -s "$SONAR_LOCAL/api/system/status" || true)
  echo "$STATUS" | grep -q '"status":"UP"' || {
    echo "❌ SonarQube local no responde en $SONAR_LOCAL"
    echo "   Primera vez:  sudo sysctl -w vm.max_map_count=524288"
    echo "                 docker run -d --name sonarqube -p 9000:9000 sonarqube:community"
    echo "   Siguientes:   docker start sonarqube   (espera 1-2 min y repite)"
    exit 1; }
  echo "✅ SonarQube local UP"

  # 2. Cobertura de TODOS los plugins (como la matrix del CI)
  run_coverage

  # 3. Scanner. Lee sonar-project.properties igual que en el CI.
  #    -v "$PWD:$PWD" -w "$PWD" → el repo se monta con la MISMA ruta que en
  #    tu disco, porque clover.xml guarda rutas absolutas (/mnt/e/...).
  #    Con otra ruta Sonar no casaría los archivos → 0 % de cobertura.
  #    --network host → el contenedor llega a localhost:9000
  #    --user (tu uid) → .scannerwork/ y la caché quedan a tu nombre, no de root
  #      (sin esto falla con "AccessDeniedException ... .sonar/cache")
  #    -v ~/.sonar → caché: no descarga los analizadores en cada ejecución
  #    sonar.scm.disabled → evita el aviso "dubious ownership" de git
  #      dentro del contenedor (solo desactiva el blame, no el análisis)
  #    sonar.qualitygate.wait/timeout → como deploy-dry-run.yml: espera
  #      el veredicto y sale con error si el Quality Gate falla
  ask_token "Token de SonarQube LOCAL ($SONAR_LOCAL → My Account → Security)"
  mkdir -p "$HOME/.sonar"
  docker run --rm --network host \
    --user "$(id -u):$(id -g)" \
    -e SONAR_HOST_URL="$SONAR_LOCAL" \
    -e SONAR_TOKEN="$TOKEN" \
    -v "$HOME/.sonar:/opt/sonar-scanner/.sonar" \
    -v "$PWD:$PWD" -w "$PWD" \
    sonarsource/sonar-scanner-cli \
    -Dsonar.projectBaseDir="$PWD" \
    -Dsonar.scm.disabled=true \
    -Dsonar.qualitygate.wait=true \
    -Dsonar.qualitygate.timeout=300

  echo; echo "✅ Listo → $SONAR_LOCAL/dashboard?id=$KEY"
  ;;

*)
  sed -n '2,23p' "$0"; exit 1 ;;
esac
