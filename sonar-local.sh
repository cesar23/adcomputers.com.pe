#!/usr/bin/env bash
# =============================================================
# sonar-local.sh - Reproduce en local el job "📊 SonarCloud" del ci.yml
#
# Uso (siempre desde la RAÍZ del repo, donde está sonar-project.properties):
#   bash sonar-local.sh check   -> A) diagnóstico contra SonarCloud (solo lectura)
#   bash sonar-local.sh gate N  -> estado del quality gate del PR N (solo lectura)
#   bash sonar-local.sh scan    -> C) PHPUnit + scanner contra SonarQube LOCAL (Docker)
#
# !! NUNCA se lanza el scanner contra SonarCloud: en el plan gratis se
#    subiría como "master" y pisaría el análisis real con tu código local.
# !! Los tokens se piden con read -s: no se ven, no quedan en el historial
#    y no se guardan en ningún archivo.
# =============================================================
set -euo pipefail

SONAR_CLOUD=https://sonarcloud.io
SONAR_LOCAL=http://localhost:9000
PROPS=sonar-project.properties
PLUGIN_DIR=www/html/public_html/wp-content/plugins/solu-admin-utils

# --- Comprobación inicial: ¿estamos en la raíz del repo? ---------------
[ -f "$PROPS" ] || { echo "❌ No encuentro $PROPS. Ejecuta el script desde la raíz del repo."; exit 1; }

# Lee una clave del .properties igual que el CI:
#   tolera espacios delante, quita espacios/tabs y el \r de Windows (CRLF)
prop() { grep -E "^[[:space:]]*$1[[:space:]]*=" "$PROPS" | head -1 | cut -d= -f2- | tr -d ' \r\t'; }

KEY=$(prop 'sonar\.projectKey')
ORG=$(prop 'sonar\.organization')
COV=$(prop 'sonar\.php\.coverage\.reportPaths')
[ -n "$KEY" ] || { echo "❌ sonar.projectKey vacío o comentado en $PROPS"; exit 1; }
echo "projectKey   = $KEY"
echo "organization = $ORG"
echo "coverage     = $COV"
echo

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

case "${1:-}" in

# -------------------------------------------------------------
# A) Mismo diagnóstico que el paso "🔐 Verificar token y proyecto"
# -------------------------------------------------------------
check)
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
# Estado del quality gate de un PR (= check "SonarCloud Code Analysis")
# -------------------------------------------------------------
gate)
  PR="${2:-}"; [ -n "$PR" ] || { echo "Uso: bash sonar-local.sh gate <número de PR>"; exit 1; }
  ask_token "Token de SonarCloud"
  api "$SONAR_CLOUD/api/qualitygates/project_status?projectKey=$KEY&pullRequest=$PR"; echo
  echo '→ Busca "status":"OK" (pasa) o "status":"ERROR" (mira qué condición falló)'
  ;;

# -------------------------------------------------------------
# C) Equivalente a: job phpunit + "📥 Recuperar coverage" + "📊 SonarCloud Scan"
#    pero contra un SonarQube LOCAL en Docker
# -------------------------------------------------------------
scan)
  # 1. ¿Está el servidor local arrancado?
  STATUS=$(curl -s "$SONAR_LOCAL/api/system/status" || true)
  echo "$STATUS" | grep -q '"status":"UP"' || {
    echo "❌ SonarQube local no responde en $SONAR_LOCAL"
    echo "   Primera vez:  sudo sysctl -w vm.max_map_count=524288"
    echo "                 docker run -d --name sonarqube -p 9000:9000 sonarqube:community"
    echo "   Siguientes:   docker start sonarqube   (espera 1-2 min y repite)"
    exit 1; }
  echo "✅ SonarQube local UP"

  # 2. Cobertura: lo mismo que el job phpunit del CI
  echo; echo "▶ PHPUnit + coverage..."
  ( cd "$PLUGIN_DIR"
    [ -d vendor ] || composer install --no-interaction --prefer-dist --no-progress
    XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage/clover.xml --testdox )

  # 3. ¿Está el clover.xml donde lo busca sonar.php.coverage.reportPaths?
  [ -f "$COV" ] || { echo "❌ No existe $COV (revisa la ruta en $PROPS)"; exit 1; }
  echo "✅ Coverage en $COV"

  # 4. Scanner. Lee sonar-project.properties igual que en el CI.
  #    -v "$PWD:$PWD" -w "$PWD" → el repo se monta con la MISMA ruta que en
  #    tu disco, porque clover.xml guarda rutas absolutas (/mnt/e/...).
  #    Con otra ruta Sonar no casaría los archivos → 0 % de cobertura.
  #    --network host → el contenedor llega a localhost:9000
  #    sonar.scm.disabled → evita el aviso "dubious ownership" de git
  #      dentro del contenedor (solo desactiva el blame, no el análisis)
  ask_token "Token de SonarQube LOCAL (http://localhost:9000 → My Account → Security)"
  docker run --rm --network host \
    -e SONAR_HOST_URL="$SONAR_LOCAL" \
    -e SONAR_TOKEN="$TOKEN" \
    -v "$PWD:$PWD" -w "$PWD" \
    sonarsource/sonar-scanner-cli \
    -Dsonar.projectBaseDir="$PWD" \
    -Dsonar.scm.disabled=true

  echo; echo "✅ Listo → $SONAR_LOCAL/dashboard?id=$KEY"
  ;;

*)
  sed -n '2,13p' "$0"; exit 1 ;;
esac