# Tutorial: SonarCloud en local con `sonar-local.sh` — adcomputers.com.pe

> Última actualización: 2026-12-18 · Autor: César

## Índice

1. [Introducción](#1-introducción)
2. [Cómo funciona SonarCloud en los workflows](#2-cómo-funciona-sonarcloud-en-los-workflows)
3. [El archivo sonar-project.properties](#3-el-archivo-sonar-projectproperties)
4. [Requisitos](#4-requisitos)
5. [Montar SonarQube local en Docker](#5-montar-sonarqube-local-en-docker)
6. [El script sonar-local.sh](#6-el-script-sonar-localsh)
7. [Gate local vs New Code de SonarCloud](#7-gate-local-vs-new-code-de-sonarcloud)
8. [Consultar SonarCloud desde la terminal (API)](#8-consultar-sonarcloud-desde-la-terminal-api)
9. [Flujo completo de uso](#9-flujo-completo-de-uso)
10. [Problemas que tuvimos y su solución](#10-problemas-que-tuvimos-y-su-solución)
11. [Chuleta de comandos](#11-chuleta-de-comandos)

---

## 1. Introducción

`sonar-local.sh` reproduce en tu máquina el análisis de SonarCloud de los workflows, antes de hacer
push o abrir un PR. Analiza **los mismos plugins y carpetas** que el CI porque lee el mismo
`sonar-project.properties`.

| Modo | Qué hace | Toca SonarCloud |
| --- | --- | --- |
| `props` | Muestra lo que leyó del `.properties` (key, sources, tests, coverage) | No |
| `cov` | = job `phpunit`: tests + coverage de cada plugin (PCOV) y valida los `clover.xml` | No |
| `scan` | `cov` + scanner contra un **SonarQube local en Docker** + espera el Quality Gate | No |
| `check` | = paso "🔐 Verificar token y proyecto" + quality gate de `master` | Solo lectura |
| `gate N` | Quality gate del PR N (el check "SonarCloud Code Analysis") | Solo lectura |

> ⚠️ **Regla de oro: nunca lances el scanner contra SonarCloud desde tu PC.**
> En el plan gratis solo existe la rama `master`: un análisis local pisaría el real con el código
> de tu disco. El script aborta si la URL local apunta a sonarcloud.

**Entorno:** WSL en `cesarserver` (`192.168.1.65`), repo en
`/mnt/e/projects_webs_resources/adcomputers.com.pe`, plugins medidos `solu-admin-utils` y
`solu-currencies-exchange-rate`.

---

## 2. Cómo funciona SonarCloud en los workflows

| Workflow | Qué hace con Sonar |
| --- | --- |
| `ci.yml` | `phpunit` (matrix de 2 plugins) → `sonarcloud`. Solo en PR y en `master`, y si `vars.SONAR_ENABLED == 'true'` |
| `deploy-dry-run.yml` | Igual, si marcas `run_sonar`, **solo en `master`**, y espera el Quality Gate (`qualitygate.wait=true`, 300 s) |
| `deploy.yml` | **No escanea**: el gate exige que el check "SonarCloud Code Analysis" del PR esté en verde |
| `sonar-local.sh scan` | Igual que el dry-run, contra el SonarQube de tu PC |

| Paso del CI | Qué hace | En local |
| --- | --- | --- |
| `phpunit` (x2) | PHP 8.3 + PCOV, `phpunit -c phpunit.xml --coverage-clover=coverage/clover.xml` | `cov` |
| `needs: phpunit` | Si un plugin falla, no se escanea | `cov` para antes del scan |
| Checkout `fetch-depth: 0` | Historial completo para saber qué código es nuevo (blame) | Tu repo local |
| 📥 Recuperar coverage | Pone cada `clover.xml` en `<plugin>/coverage/` | `cov` los genera ahí |
| 🔐 Verificar token y proyecto | Token válido, projectKey contiene el nombre del repo, acceso al proyecto | `check` (+ la protección de key en `scan`) |
| 📊 SonarCloud Scan | Analiza y SonarCloud calcula el gate | `scan` contra SonarQube local |

En el PR aparecen **dos checks**: `CI / 📊 SonarCloud` (el análisis se subió) y
**`SonarCloud Code Analysis`** (el Quality Gate, el que mira `deploy.yml` y `gate N`).

Requisitos en SonarCloud: secret `SONAR_CLOUD_TOKEN`, **Automatic Analysis desactivado**
(*Administration → Analysis Method*) y la app **SonarQubeCloud** de GitHub con acceso al repo.

---

## 3. El archivo sonar-project.properties

Está en la raíz y lo leen igual el CI y el script. Formato: listas separadas por comas; un valor
largo sigue en la línea de abajo terminando con `\`. **Nunca** pongas un `#` en medio de una lista.

| Clave | Valor | Para qué sirve |
| --- | --- | --- |
| `sonar.projectKey` | `cesar23_adcomputers.com.pe` | Identifica el proyecto. Debe contener el nombre del repo (si no, el dry-run y el script abortan) |
| `sonar.organization` | `cesarsystemas` | Organización en SonarCloud (en local se ignora) |
| `sonar.sources` | `www/html/public_html` | Raíz de búsqueda |
| `sonar.inclusions` | PHP y JS de `solu-admin-utils` y `solu-currencies-exchange-rate` | Lo único que se analiza |
| `sonar.tests` | `<plugin>/tests` de los 2 plugins | Se cuentan como tests, no como código |
| `sonar.test.inclusions` | `**/*Test.php` | Qué archivos son tests |
| `sonar.exclusions` | vendor, node_modules, wp-admin, wp-includes, `*.min.js`, cache, uploads, `**/tests/**`… | No se analizan |
| `sonar.php.coverage.reportPaths` | `<plugin>/coverage/clover.xml` de los 2 plugins | Coverage. El script prueba los plugins que aparecen aquí |
| `sonar.coverage.exclusions` | JS, `templates/`, `includes/admin/`, archivos principales `solu-*.php`, `uninstall` | Se analizan por bugs, pero no cuentan para el % |
| `sonar.issue.ignore.multicriteria` | `e1` … `e12` | Reglas ignoradas por convenciones de WordPress |

**Exclusiones de coverage (corregidas el 2026-12-18):** la línea antigua
`**/wp-content/plugins/solu-admin-utils/admin/**` no casaba con nada, porque la carpeta real es
`includes/admin/`. Ahora:

```properties
  **/wp-content/plugins/*/templates/**,\
  **/wp-content/plugins/*/includes/admin/**,\
  **/wp-content/plugins/*/solu-*.php
```

Las pantallas de admin y los archivos principales solo registran menús y hooks: no se prueban con
PHPUnit, pero siguen analizándose por bugs y seguridad.

**Puntos que nos costaron un error:**

- `**/tests/**` debe estar también en `sonar.exclusions`, o el scanner falla con *"File can't be indexed twice"*.
- En `.properties` no existe `+=`: una segunda declaración de la misma clave pisa la primera.
- Los saltos CRLF no molestan: el CI y el script quitan el `\r`.
- **e12 (`secrets:S8215`)**: hash bcrypt en `includes/config/global_vars.php`, aceptado a conciencia.
  Si añades una regla nueva (`e13`), súmala también a la línea `sonar.issue.ignore.multicriteria=`.
- La *rule key* de un issue se ve en SonarCloud → *Issues* → clic en el título (por ejemplo `php:S1848`).

---

## 4. Requisitos

```bash
php -v                                        # PHP 8.3.x
php -m | grep -iE 'pcov|mbstring|xml|dom'     # las cuatro
php -m | grep -i xdebug                       # no debe salir
composer --version
docker --version
```

```bash
sudo apt install -y php8.3-cli php8.3-pcov php8.3-mbstring php8.3-xml unzip composer
sudo apt remove -y php8.3-xdebug
```

- **PCOV** mide la cobertura igual que el CI. Xdebug rompía los tests que esperan `DateMalformedStringException`.
- El vendor de cada plugin va en `~/.vendors/<plugin>` (fuera de `/mnt/e`); el script lo gestiona solo.

**Dos tokens distintos:**

| Token | Dónde se crea | Para |
| --- | --- | --- |
| SonarCloud (propio para local, no el del CI) | sonarcloud.io → My Account → Security | `check`, `gate` y los curl de la sección 8 |
| SonarQube local | `http://192.168.1.65:9000` → My Account → Security | `scan` |

---

## 5. Montar SonarQube local en Docker

Una sola vez. Después basta con `docker start sonarqube`.

```bash
sudo sysctl -w vm.max_map_count=524288
echo 'vm.max_map_count=524288' | sudo tee /etc/sysctl.d/99-sonarqube.conf   # permanente

docker run -d --name sonarqube -p 9000:9000 sonarqube:community
curl -s http://localhost:9000/api/system/status    # espera "status":"UP" (1-2 min)
```

**Primer acceso:** desde Windows `http://192.168.1.65:9000`, `admin` / `admin`, y cambia la contraseña.

**Crear el proyecto:** *Create project → Local project*.

| Campo | Valor | Nota |
| --- | --- | --- |
| Project display name | `adcomputers.com.pe` | Solo el nombre visible |
| Project key | `cesar23_adcomputers.com.pe` | **Tiene que coincidir con `sonar.projectKey`** |
| Main branch name | `master` | Community analiza una sola rama; es solo una etiqueta |

**Pantallas 5 (New code) y 6 (método de análisis):** en SonarQube **Community** a menudo **no
aparecen**; según la versión el asistente las salta. No pasa nada: el proyecto queda con el valor
global *Previous version* (se ve en *Project Settings → New Code*) y el método de análisis lo
pone el script. Ninguna de las dos hace falta.

> 💡 Si no creas el proyecto a mano, el primer `scan` lo crea solo con la key del `.properties`.

**Token local:** *(avatar)* **My Account → Security → Generate Tokens** → *Global* o *Project
Analysis Token*. Cópialo en ese momento (solo se muestra una vez). No sirve para SonarCloud.

> ℹ️ El aviso *"Embedded database should be used for evaluation purposes only"* es normal.
> Apagar: `docker stop sonarqube` · Borrar todo: `docker rm -f sonarqube`.

---

## 6. El script sonar-local.sh

Va en la raíz y se ejecuta desde ahí (`set -euo pipefail`: se detiene en el primer error).
El código completo está en el repo (`sonar-local.sh`); aquí lo importante.

### Parte común

1. **`prop()`** lee el `.properties` como el scanner: une las líneas que terminan en `\`, ignora
   comentarios y CRLF, y separa las listas por comas. (La versión anterior solo leía la primera
   línea: con `reportPaths=\` devolvía `\` y el chequeo de coverage siempre fallaba.)
2. Los plugins a probar salen de `sonar.php.coverage.reportPaths`
   (`…/plugins/<plugin>/coverage/clover.xml` → `…/plugins/<plugin>`).
3. **Protección del projectKey:** debe contener el nombre del repo (`adcomputers.com.pe`).
4. `ask_token()` pide los tokens con `read -rsp` (no se ven ni quedan en el historial).
5. `api()` usa la cabecera `Authorization: Bearer <token>` (Gitleaks no la confunde con una credencial).

### `cov` (= job `phpunit`)

1. Exige PHP (avisa si no es 8.3) y **PCOV**.
2. Por cada plugin: borra el `clover.xml` viejo, `composer install` con
   `COMPOSER_VENDOR_DIR=~/.vendors/<plugin>`, y
   `php -d pcov.enabled=1 -d pcov.directory=. <vendor>/bin/phpunit -c phpunit.xml --coverage-clover=coverage/clover.xml --testdox`.
3. Prueba todos (como `fail-fast: false`), pero si uno falla **no sigue** (como `needs: phpunit`).
4. Valida que cada `clover.xml` existe y tiene rutas bajo la carpeta actual del repo (si no, 0 %).

### `scan`

1. Aborta si `SONAR_LOCAL` apunta a sonarcloud. Protege el projectKey.
2. Comprueba que el SonarQube local responde `UP`.
3. Ejecuta `cov`.
4. Lanza `sonarsource/sonar-scanner-cli` en Docker:
   - `-v "$PWD:$PWD" -w "$PWD"`: misma ruta que en tu disco (el `clover.xml` guarda rutas absolutas).
   - `--network host`: llega a `localhost:9000`.
   - `--user "$(id -u):$(id -g)"` y `-v ~/.sonar:/opt/sonar-scanner/.sonar`: caché a tu nombre
     (sin esto: `AccessDeniedException … .sonar/cache`).
   - `-Dsonar.scm.disabled=true`: evita el aviso *dubious ownership* de git dentro del contenedor.
   - `-Dsonar.qualitygate.wait=true -Dsonar.qualitygate.timeout=300`: sale con error si el gate falla.

Variables opcionales: `SONAR_LOCAL` (otra URL local) y `VENDORS_BASE` (por defecto `~/.vendors`).

---

## 7. Gate local vs New Code de SonarCloud

Que el local diga **Passed** no garantiza que SonarCloud pase:

| | SonarQube local | SonarCloud |
| --- | --- | --- |
| Código analizado | Tu disco (con cambios sin commitear) | El commit de `master` (o del PR) |
| Código nuevo | Primer análisis → **no hay código nuevo**, el gate pasa casi siempre | **New Code** = lo cambiado desde la versión anterior |
| Perfil de reglas | Sonar way | Puede traer más reglas (perfil de la organización) |
| Condiciones típicas | — | Coverage en código nuevo ≥ 80 %, Reliability A, Security A, hotspots revisados |

El local sirve para ver **issues** y la cobertura por archivo. Lo que decide es el check del PR y el
dry-run en `master`.

**¿Qué commit analizó SonarCloud?** En el log del scan busca:

```
SCM revision ID '8c4b7f6…'
```

Tiene que ser el mismo que `git log --oneline -1 origin/master`. Si es uno viejo, el run se lanzó
antes del merge (o el cambio no llegó a `master`): compruébalo con
`git log --oneline origin/master..origin/dev` y vuelve a lanzar el dry-run.

---

## 8. Consultar SonarCloud desde la terminal (API)

Solo lectura, con tu token de SonarCloud:

```bash
read -rsp "Token SonarCloud: " T; echo
K=cesar23_adcomputers.com.pe
H="Authorization: Bearer $T"

# 1. Condiciones del gate de master que fallan ("status":"ERROR")
curl -s -H "$H" "https://sonarcloud.io/api/qualitygates/project_status?projectKey=$K&branch=master" \
  | tr '{' '\n' | grep ERROR

# 2. Issues abiertos en el código nuevo (regla, archivo, línea, mensaje)
curl -s -H "$H" "https://sonarcloud.io/api/issues/search?componentKeys=$K&branch=master&inNewCodePeriod=true&issueStatuses=OPEN,CONFIRMED&ps=50" \
  | grep -oE '"(rule|component|line|message)":"?[^,]*'

# 3. Coverage del código nuevo por archivo (qué archivos bajan el %)
curl -s -H "$H" "https://sonarcloud.io/api/measures/component_tree?component=$K&branch=master&metricKeys=new_coverage,new_uncovered_lines&qualifiers=FIL&ps=100" \
  | tr '{' '\n' | grep -B1 -A3 '"path"' | grep -oE '"(path|metric|value)":"[^"]*"' | paste - - - - -

# 4. Gate de un PR
curl -s -H "$H" "https://sonarcloud.io/api/qualitygates/project_status?projectKey=$K&pullRequest=20"

unset T H
```

Cómo leerlo: `new_reliability_rating` con valor `3` = C (se pide 1 = A) → mira el comando 2 y
filtra los bugs. `new_coverage` < 80 → el comando 3 dice qué archivos tienen
`new_uncovered_lines`: o añades tests o, si son vistas/pantallas, los añades a
`sonar.coverage.exclusions`. Los avisos de espacios al final de línea o tabs son de
mantenibilidad y no bloquean el gate.

En la web: link del log → pestaña **New Code** (arriba salen las condiciones en rojo).

---

## 9. Flujo completo de uso

1. `docker start sonarqube` y `cd /mnt/e/projects_webs_resources/adcomputers.com.pe`.
2. `bash sonar-local.sh props` → revisa que lee los 2 plugins.
3. `bash sonar-local.sh scan` → tests, coverage, scan, `QUALITY GATE STATUS: PASSED`.
4. Revisa *Issues* y cobertura en `http://192.168.1.65:9000/dashboard?id=cesar23_adcomputers.com.pe`.
5. Corrige y repite. Si añades código, añade tests (el gate de SonarCloud mide el código nuevo).
6. `gitleaks dir . --redact -v` → commit → `git push origin dev`.
7. PR `dev → staging`, merge. PR `staging → master`: espera **SonarCloud Code Analysis** y merge.
8. Dry-run en `master` con `run_sonar` → confirma el `SCM revision ID` y el gate en verde.
9. Si falla: comandos de la sección 8 (o `bash sonar-local.sh check` / `gate N`).

---

## 10. Problemas que tuvimos y su solución

| Síntoma | Causa | Solución |
| --- | --- | --- |
| Dry-run: *"projectKey no es de adcomputers.com.pe"* | El `.properties` seguía apuntando a `navdyelstore.it` | Poner `cesar23_adcomputers.com.pe` (se llevó a `master` con rama de archivo suelto + `[skip ci]`) |
| 225k líneas analizadas | **Automatic Analysis** activado: escaneó WordPress entero | Desactivarlo en *Administration → Analysis Method* |
| El script decía "No existe …clover.xml" con la ruta `\` | `prop()` solo leía la primera línea de un valor multilínea | Nuevo `prop()` que une las líneas con `\` |
| Solo se medía `solu-admin-utils` | El script tenía un único plugin fijo | Los plugins salen de `reportPaths` |
| Tests de fechas fallan con coverage | Xdebug | Usar PCOV y desinstalar Xdebug |
| `composer install`: *File name too long* | `/mnt/e` (disco de Windows) | Vendor en `~/.vendors/<plugin>` con `COMPOSER_VENDOR_DIR` |
| `AccessDeniedException … .sonar/cache` | El scanner corre con otro usuario | `--user "$(id -u):$(id -g)"` (si `~/.sonar` quedó de root: `sudo chown -R $USER ~/.sonar`) |
| Cobertura 0 % | Rutas absolutas del `clover.xml` distintas de las del scanner | Montar el repo con la misma ruta (`-v "$PWD:$PWD"`) |
| Local Passed, SonarCloud Failed | El local no tiene código nuevo; SonarCloud evalúa New Code | Sección 7 y 8 |
| El dry-run seguía fallando tras arreglarlo | `SCM revision ID` era el `master` viejo (`815b11d`): faltaba el PR `staging → master` | Mergear #20 y relanzar (analizó `8c4b7f6`) |
| Reliability C (`php:S1848`) | `new Solu_Currencies_Exchange_Admin();` suelto en el archivo principal de currencies | `solu_currencies_exchange_init()` devuelve la instancia (`return new …`) |
| New coverage 56,8 % | Admin y archivos principales contaban; la exclusión `solu-admin-utils/admin/**` no casaba | Excluir `*/includes/admin/**` y `*/solu-*.php` + 2 tests del botón "Crear tablas" (estimado ~93 %) |
| HTTP 403 en el scanner | Token de SonarCloud caducado | Regenerarlo y actualizar `SONAR_CLOUD_TOKEN` |
| HTTP 400 *component parameter missing* | Espacio delante de `sonar.projectKey` | Quitarlo (el CI ya lo tolera) |
| *Could not find the pullrequest* | La app SonarQubeCloud sin acceso al repo | Darle acceso en GitHub |
| Gitleaks `curl-auth-user` | Autenticación básica de curl con `$TOKEN` | Cabecera `Authorization: Bearer` + huellas en `.gitleaksignore` |
| YAML de un workflow roto | Error de sintaxis o expresión | `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -color` |

---

## 11. Chuleta de comandos

```bash
cd /mnt/e/projects_webs_resources/adcomputers.com.pe

# SonarQube local
docker start sonarqube
curl -s http://localhost:9000/api/system/status

# Script
bash sonar-local.sh props
bash sonar-local.sh cov
bash sonar-local.sh scan
bash sonar-local.sh check
bash sonar-local.sh gate 20

# ¿Qué commit analizó SonarCloud? (compara con el log: SCM revision ID)
git fetch origin && git log --oneline -1 origin/master
git log --oneline origin/master..origin/dev      # vacío = todo está en master

# Workflows
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -color

# Gitleaks
gitleaks dir . --redact -v
gitleaks detect --source . --redact -v --log-opts="origin/dev..HEAD"
```

**Dónde ver los resultados:**

- SonarQube local: `http://192.168.1.65:9000/dashboard?id=cesar23_adcomputers.com.pe`
- SonarCloud (`master`): `https://sonarcloud.io/project/overview?id=cesar23_adcomputers.com.pe`
