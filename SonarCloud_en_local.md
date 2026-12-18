# Tutorial: SonarCloud en local con `sonar-local.sh` — navdyelstore.it

> Última actualización: 2026-12-08 · Autor: César

## Índice

1. [Introducción](#1-introducción)
2. [Cómo funciona el job SonarCloud del CI](#2-cómo-funciona-el-job-sonarcloud-del-ci)
3. [El archivo sonar-project.properties](#3-el-archivo-sonar-projectproperties)
4. [Requisitos](#4-requisitos)
5. [Montar SonarQube local en Docker](#5-montar-sonarqube-local-en-docker)
6. [El script sonar-local.sh](#6-el-script-sonar-localsh)
7. [Flujo completo de uso](#7-flujo-completo-de-uso)
8. [Problemas que tuvimos y su solución](#8-problemas-que-tuvimos-y-su-solución)
9. [Chuleta de comandos](#9-chuleta-de-comandos)

---

## 1. Introducción

Con el script `sonar-local.sh` se reproduce en tu máquina el job **📊 SonarCloud** del `ci.yml`, antes de hacer push o abrir un PR. Así ves los issues, la cobertura y el quality gate sin esperar al CI.

El script tiene tres modos:

| Modo | Qué hace | Toca SonarCloud |
| --- | --- | --- |
| `check` | Mismo diagnóstico que el paso "🔐 Verificar token y proyecto" + quality gate de master | Solo lectura |
| `gate N` | Estado del quality gate del PR N (lo que muestra el check "SonarCloud Code Analysis") | Solo lectura |
| `scan` | PHPUnit + coverage + scanner completo contra un **SonarQube local en Docker** | No |

> ⚠️ **Regla de oro: nunca lances el scanner contra SonarCloud desde tu PC.**
> En el plan gratis solo existe la rama `master`. Un análisis local se subiría como `master` y pisaría el análisis real con el código de tu disco, incluidos los cambios sin commitear. Por eso el escaneo completo se hace contra un **SonarQube Community local**, y SonarCloud solo se consulta en modo lectura.

**Entorno de este tutorial:**

- Terminal Linux en `cesarserver` (IP `192.168.1.65`).
- Repo en `/mnt/e/projects_webs_resources/navdyelstore.it`.
- Plugin medido: `solu-admin-utils`.

---

## 2. Cómo funciona el job SonarCloud del CI

El job solo se ejecuta en un PR o en un push a `master`, y siempre después de PHPUnit, porque necesita el `clover.xml` con la cobertura.

| Paso del CI | Qué hace | Equivalente en local |
| --- | --- | --- |
| `needs: phpunit` | Espera a que pasen los tests | `scan` ejecuta PHPUnit primero |
| `if: pull_request \|\| master` | En `dev` se salta: el plan gratis no analiza otras ramas | — |
| Checkout `fetch-depth: 0` | Descarga todo el historial para saber qué código es nuevo y quién lo escribió (blame) | Tu repo local ya lo tiene |
| 📥 Recuperar coverage | Coloca el `clover.xml` del job PHPUnit en `solu-admin-utils/coverage/` | `scan` lo genera en esa misma ruta |
| 🔐 Verificar token y proyecto | Comprueba que el token existe, es válido y tiene acceso al proyecto | `check` |
| 📊 SonarCloud Scan | Analiza, sube el resultado y SonarCloud calcula el quality gate | `scan` contra SonarQube local |

En el PR aparecen **dos checks distintos**:

- **`CI / 📊 SonarCloud`** en verde solo significa que el análisis se subió bien.
- **`SonarCloud Code Analysis`** lo publica la GitHub App de SonarCloud y es el que lleva el **quality gate**. Es el que mira el gate del `deploy.yml`, y el que consulta `bash sonar-local.sh gate N`.

El quality gate "Sonar way" exige, entre otras condiciones, **≥ 80 % de cobertura en el código nuevo**.

---

## 3. El archivo sonar-project.properties

Está en la raíz del repo y lo leen igual el CI y el scanner local. El script toma de aquí el `projectKey`, la organización y la ruta del coverage.

| Clave | Valor | Para qué sirve |
| --- | --- | --- |
| `sonar.projectKey` | `cesar23_navdyelstore.it` | Identifica el proyecto. Debe empezar en la columna 1: un espacio delante la deja vacía (HTTP 400) |
| `sonar.organization` | `cesarsystemas` | Organización en SonarCloud |
| `sonar.sources` | `www/html/public_html` | Raíz del código |
| `sonar.inclusions` | `**/solu-admin-utils/**/*.php` y `*.js` | Solo se analiza tu plugin |
| `sonar.tests` | `.../solu-admin-utils/tests` | Los tests se tratan como tests, no como código |
| `sonar.test.inclusions` | `**/*Test.php` | Qué archivos son tests |
| `sonar.exclusions` | vendor, node_modules, wp-includes, `*.min.js`, `**/tests/**`… | No se analizan |
| `sonar.php.coverage.reportPaths` | `.../solu-admin-utils/coverage/clover.xml` | Dónde está la cobertura (ruta relativa a la raíz) |
| `sonar.issue.ignore.multicriteria` | `e1` … `e12` | Reglas ignoradas por compatibilidad con WordPress |

**Puntos que nos costaron un error:**

- **`**/tests/**` debe estar también en `sonar.exclusions`.** Si no, el mismo archivo es fuente y test a la vez y el scanner falla con *"File can't be indexed twice"*. Sin `sonar.tests`, los tests contaban como código y la cobertura bajaba al 6,7 %.
- **El archivo tiene saltos de línea CRLF.** No pasa nada: el CI y el script los quitan con `tr -d '\r'`, y el scanner los acepta.
- **En `.properties` no existe `+=`.** Una segunda declaración de la misma clave sobrescribe la primera sin avisar.

### La excepción e12 (hash bcrypt)

SonarCloud marcó como **Blocker** el hash de la contraseña interna en `includes/config/global_vars.php` (regla `secrets:S8215`, *Password hashes should not be disclosed*). Como la regla es del analizador de secretos y no del de PHP, `// NOSONAR` no es fiable. Se aceptó a conciencia con una exclusión limitada a ese archivo:

```properties
sonar.issue.ignore.multicriteria=e1,e2,e3,e4,e5,e6,e7,e8,e9,e10,e11,e12

#   e12 -> secrets:S8215  Password hashes should not be disclosed
#           Hash bcrypt por defecto de la clave interna (global_vars.php).
sonar.issue.ignore.multicriteria.e12.ruleKey=secrets:S8215
sonar.issue.ignore.multicriteria.e12.resourceKey=**/config/global_vars.php
```

> 💡 No olvides añadir `e12` a la línea `sonar.issue.ignore.multicriteria=`. Si no, Sonar no aplica la regla aunque esté definida.

La alternativa más segura es sacar el hash del código y definir `SOLU_ADMIN_UTIL_CLAVE_HASH` en el `wp-config.php` de cada entorno. Con una contraseña larga y aleatoria, el hash es difícil de romper aunque esté en el repo.

**Cómo encontrar la rule key de un issue:** SonarCloud → *Analysis → Issues* → clic en el título del issue. Aparece junto al nombre de la regla (por ejemplo `secrets:S8215`). En *Measures* no se ve.

---

## 4. Requisitos

Hacen falta PHP 8.3 con Xdebug, Composer y Docker en `cesarserver`. Compruébalo así:

```bash
php -v                                        # PHP 8.3.x y la línea "with Xdebug v3"
php -m | grep -iE 'xdebug|mbstring|xml|dom'   # deben salir las cuatro
composer --version                            # Composer 2.x
docker --version
```

Si falta algo (Ubuntu 24.04 trae PHP 8.3 en sus repositorios oficiales):

```bash
sudo apt update
sudo apt install -y php8.3-cli php8.3-xdebug php8.3-mbstring php8.3-xml unzip

# Composer (instalador oficial)
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

- `mbstring` y `xml` las necesita PHPUnit. En el CI las trae `setup-php`.
- Xdebug es lo que mide la cobertura. Sin él, `--coverage-clover` no genera nada.
- En Ubuntu 22.04, añade antes el PPA: `sudo add-apt-repository ppa:ondrej/php && sudo apt update`.

También necesitas **dos tokens distintos**:

| Token | Dónde se crea | Para |
| --- | --- | --- |
| SonarCloud (propio para local) | sonarcloud.io → My Account → Security | `check` y `gate` |
| SonarQube local | `http://192.168.1.65:9000` → My Account → Security | `scan` |

No reutilices el token del CI (`SONAR_CLOUD_TOKEN`): GitHub no deja volver a verlo, y así puedes revocar el de local sin romper el pipeline.

---

## 5. Montar SonarQube local en Docker

Esto se hace una sola vez. Después basta con `docker start sonarqube`.

**1. Ajusta el kernel.** SonarQube usa Elasticsearch, que lo necesita en Linux:

```bash
sudo sysctl -w vm.max_map_count=524288
```

Este cambio se pierde al reiniciar. Para hacerlo permanente:

```bash
echo 'vm.max_map_count=524288' | sudo tee /etc/sysctl.d/99-sonarqube.conf
```

**2. Arranca el contenedor:**

```bash
docker run -d --name sonarqube -p 9000:9000 sonarqube:community
```

Tarda 1-2 minutos. Comprueba que está listo:

```bash
curl -s http://localhost:9000/api/system/status    # → "status":"UP"
```

**3. Primer acceso.** Desde Windows abre `http://192.168.1.65:9000`, entra con `admin` / `admin` y cambia la contraseña.

**4. Crea el proyecto:** *Create project → Local project*.

| Campo | Valor | Nota |
| --- | --- | --- |
| Project display name | `cesar23_navdyelstore` o `navdyelstore.it` | Solo es el nombre visible |
| Project key | `cesar23_navdyelstore.it` | **Lo único importante:** tiene que coincidir con `sonar.projectKey` |
| Main branch name | `dev` | La edición Community analiza una sola rama; el nombre es solo una etiqueta |

**5. New code (No Se vee el Sonar Community):**  elige *Use the global setting* (*Previous version*) y pulsa **Create project**.

**6. Método de análisis (No Se vee el Sonar Community):** elige **Locally**. El resto del asistente (*build tool*, comandos) no hace falta: lo hace el script. Lo único que necesitas es el token del paso 7.

**7. Crea el token del SonarQube local.** Es el que pide `bash sonar-local.sh scan` (*"Token de SonarQube LOCAL"*). Puedes generarlo desde el asistente del paso 6 o, en cualquier momento, desde:

`http://192.168.1.65:9000/account/security` → *(avatar)* **My Account → Security → Generate Tokens**

| Campo | Valor recomendado | Nota |
| --- | --- | --- |
| Name | `tokenLocal` (o `cesarserver`) | Solo para identificarlo |
| Type | **Project Analysis Token** → proyecto `cesar23_navdyelstore.it` | Solo puede analizar ese proyecto. También vale *Global Analysis Token* (cualquier proyecto). *User Token* da todos tus permisos: no hace falta |
| Expires in | 30 días, 90 días o *No expiration* | Es un servidor local; si caduca, genera otro |

Pulsa **Generate** y **cópialo en ese momento**: SonarQube solo lo muestra una vez. Guárdalo en tu gestor de contraseñas, nunca en el repo.

- Si lo pierdes, pulsa **Revoke** en la lista y genera uno nuevo.
- La columna *Last use* te confirma que el script lo está usando.
- Este token **no sirve para SonarCloud** (y al revés). Para `check` y `gate` necesitas el token de SonarCloud (sección 4).

> ℹ️ El aviso amarillo *"Embedded database should be used for evaluation purposes only"* es normal: para pruebas locales la base de datos interna es suficiente.

Para apagarlo: `docker stop sonarqube`. Para borrarlo del todo: `docker rm -f sonarqube` (se pierden los análisis guardados).

> ℹ️ Abres SonarQube desde Windows con `192.168.1.65:9000`, pero el script usa `http://localhost:9000` porque **se ejecuta en `cesarserver`**, la misma máquina donde corre el contenedor.

---

## 6. El script sonar-local.sh

El script va en la raíz del repo y se ejecuta siempre desde ahí. Usa `set -euo pipefail`, así que se detiene en el primer error.

### Parte común (todos los modos)

1. Comprueba que existe `sonar-project.properties`. Si no, es que no estás en la raíz.
2. Lee `projectKey`, `organization` y la ruta del coverage con la función `prop()`. Es el mismo `grep` que el CI: tolera espacios delante y quita espacios, tabuladores y el `\r` de Windows.
3. `ask_token()` pide el token con `read -rsp`: no se ve al escribir, no queda en el historial y no se guarda en ningún archivo.
4. `api()` llama a la API de SonarCloud con la cabecera `Authorization: Bearer <token>`. Se usa esta forma y no la autenticación básica de curl porque Gitleaks confunde esa otra con una credencial (regla `curl-auth-user`).

### Modo `check`

Reproduce el paso "🔐 Verificar token y proyecto" del CI, solo leyendo:

1. Llama a `/api/authentication/validate`. Si no responde `"valid":true`, el token está caducado o revocado.
2. Llama a `/api/components/show?component=<key>` y mira solo el código HTTP. `200` significa que el token tiene acceso al proyecto.
3. Muestra el quality gate de `master` con `/api/qualitygates/project_status`.

### Modo `gate N`

Consulta `/api/qualitygates/project_status?pullRequest=N`. Busca `"status":"OK"` (pasa) o `"status":"ERROR"`; en ese caso la respuesta indica qué condición falló (por ejemplo, la cobertura del código nuevo).

### Modo `scan`

1. **Servidor:** comprueba que `http://localhost:9000/api/system/status` responde `UP`. Si no, te dice cómo arrancarlo.
2. **PHPUnit:** entra en `solu-admin-utils`, hace `composer install` si falta `vendor/` y ejecuta los tests con `XDEBUG_MODE=coverage`, igual que el job `phpunit`.
3. **Coverage:** comprueba que el `clover.xml` está en la ruta de `sonar.php.coverage.reportPaths`.
4. **Scanner:** lanza `sonarsource/sonar-scanner-cli` en Docker contra el SonarQube local:
   - `-v "$PWD:$PWD" -w "$PWD"` monta el repo con **la misma ruta** que en tu disco. El `clover.xml` guarda rutas absolutas (`/mnt/e/...`); con otra ruta Sonar no casaría los archivos y la cobertura saldría al 0 %.
   - `--network host` permite que el contenedor llegue a `localhost:9000`.
   - `-Dsonar.scm.disabled=true` evita el aviso *"dubious ownership"* de git dentro del contenedor. Solo desactiva el blame, no el análisis.

### Código completo

```bash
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
```

---

## 7. Flujo completo de uso

Así se encaja la prueba local en el flujo de trabajo de siempre (`dev` → PR → `master`):

**1. Arranca SonarQube** (si no está encendido) y espera 1-2 minutos:

```bash
docker start sonarqube
```

**2. Ve a la raíz del repo:**

```bash
cd /mnt/e/projects_webs_resources/navdyelstore.it
```

**3. Analiza en local:**

```bash
bash sonar-local.sh scan
```

Pega el token del SonarQube local cuando lo pida. Verás los tests de PHPUnit (`OK (14 tests, 36 assertions)`), el `clover.xml` y al final `EXECUTION SUCCESS`.

**4. Revisa el resultado** desde Windows en `http://192.168.1.65:9000/dashboard?id=cesar23_navdyelstore.it`. Mira *Issues*, el Security Rating y la cobertura total (*Overall Code*). En el primer análisis no hay código nuevo con el que comparar.

**5. Corrige y repite** el paso 3 hasta que esté limpio.

**6. Comprueba secretos antes del commit:**

```bash
gitleaks dir . --redact -v
```

**7. Haz commit y push a `dev`.** Antes del push puedes revisar lo que vas a subir, igual que hace el CI:

```bash
gitleaks detect --source . --redact -v --log-opts="origin/dev..HEAD"
git push origin dev
```

**8. Abre el PR a `master`** y, cuando acabe el CI, consulta el gate desde la terminal:

```bash
bash sonar-local.sh gate <número de PR>
```

**9. Si algo falla con el token o el proyecto**, ejecuta el diagnóstico:

```bash
bash sonar-local.sh check
```

> ℹ️ El SonarQube local puede no tener exactamente el mismo perfil "Sonar way" que SonarCloud. El resultado es muy parecido, pero lo que decide el merge es el check del PR.

---

## 8. Problemas que tuvimos y su solución

| Síntoma | Causa | Solución |
| --- | --- | --- |
| HTTP 403 en el scanner | Token de SonarCloud caducado | Regenerarlo y actualizar el secret `SONAR_CLOUD_TOKEN`. Se añadió el paso de verificación al CI |
| HTTP 400 *"component parameter missing"* | Un espacio delante de `sonar.projectKey` dejaba la clave vacía | Quitar el espacio; el `grep` del CI ahora tolera espacios |
| *"Could not find the pullrequest with key"* | La GitHub App de SonarCloud no tenía acceso al repo | Darle acceso a `navdyelstore.it` en la configuración de la app |
| Quality gate en 0 % de cobertura | No había tests para `StringUtils` | Crear `tests/Unit/StringUtilsTest.php` (14 tests) |
| Cobertura al 6,7 % | Los tests se contaban como código fuente | `sonar.tests` + excluir `**/tests/**` de las fuentes |
| El enlace con `branch=dev` no funciona | El plan gratis solo analiza `master` y los PR | Sonar ya no corre en push a `dev`; en local se usa SonarQube |
| Security Rating E (Blocker) en `global_vars.php` | Hash bcrypt en el código (`secrets:S8215`) | Exclusión `e12` en el `.properties` (o mover el hash a `wp-config.php`) |
| Gitleaks: 4 hallazgos `curl-auth-user` en `sonar-local.sh` | La autenticación básica de curl con `$TOKEN` parece una credencial | Cambiar a `Authorization: Bearer` y añadir las 4 huellas del commit ya subido a `.gitleaksignore` |
| Gitleaks: hallazgo en el propio `.gitleaksignore` | Un comentario contenía el mismo patrón de curl | Reescribir el comentario y añadir su huella |
| `gitleaks detect` sigue avisando con el archivo ya corregido | `detect` revisa el historial de git, no el disco | Comprobar el archivo con `gitleaks dir`; arreglar el historial con `--amend` (si no se subió) o con `.gitleaksignore` (si ya está en GitHub) |
| `pwd -W: invalid option` | `pwd -W` solo existe en Git Bash de Windows | En Linux usar `$(pwd)` |

### Lecciones sobre Gitleaks

- **`gitleaks detect`** revisa commits. **`gitleaks dir`** revisa archivos tal como están en el disco.
- El CI revisa los commits de cada push, y en un PR todos los commits del PR.
- **Revisa todos los archivos del commit**, también `.gitleaksignore`, los `.md` y los comentarios.
- En documentación y comentarios **no escribas literalmente curl seguido de la opción de usuario con un valor entre comillas que termine en dos puntos**. Descríbelo con palabras ("autenticación básica de curl").
- Una huella del `.gitleaksignore` (`commit:archivo:regla:línea`) solo vale para ese commit y esa línea: un nuevo caso volverá a detectarse.

**Cómo decidir qué hacer con un hallazgo en un commit:**

```bash
git log origin/dev..HEAD --oneline
```

- **Sale el commit (no está subido) y es el último:** corrige el archivo, `git add` y `git commit --amend --no-edit`.
- **No sale nada (ya está en GitHub):** no reescribas el historial. Corrige el archivo en un commit nuevo y añade las huellas (`Fingerprint:`) al `.gitleaksignore`.

---

## 9. Chuleta de comandos

```bash
# --- Ir al repo ---
cd /mnt/e/projects_webs_resources/navdyelstore.it

# --- SonarQube local ---
sudo sysctl -w vm.max_map_count=524288                               # tras cada reinicio (o hazlo permanente)
docker run -d --name sonarqube -p 9000:9000 sonarqube:community      # solo la primera vez
docker start sonarqube                                               # las siguientes
docker stop sonarqube
curl -s http://localhost:9000/api/system/status                      # "status":"UP"

# --- Script ---
bash sonar-local.sh scan        # PHPUnit + scanner local
bash sonar-local.sh check       # diagnóstico SonarCloud + gate de master
bash sonar-local.sh gate 23     # gate del PR 23

# --- Solo PHPUnit ---
cd www/html/public_html/wp-content/plugins/solu-admin-utils
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage/clover.xml --testdox
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-text --colors=never   # resumen en terminal
cd -

# --- Gitleaks ---
gitleaks dir . --redact -v                                                  # archivos actuales
gitleaks detect --source . --redact -v --log-opts="origin/dev..HEAD"        # lo que vas a subir
gitleaks detect --source . --redact -v --log-opts="--all -- sonar-local.sh" # historial de un archivo
```

**Dónde ver los resultados:**

- SonarQube local: `http://192.168.1.65:9000/dashboard?id=cesar23_navdyelstore.it`
- SonarCloud (rama `master`): `https://sonarcloud.io/project/overview?id=cesar23_navdyelstore.it`
