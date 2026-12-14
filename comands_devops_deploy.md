# 🧪 Pruebas locales antes de subir

> Reproduce en tu máquina **lo mismo que hace el CI** (`ci.yml`, `deploy.yml`, `security.yml`)
> para enterarte de los errores **antes del push**, y no en el PR.
>
> - Terminal: **Linux** en `cesarserver` (`192.168.1.65`).
> - Todos los comandos se ejecutan desde la **raíz del repo**, salvo que se indique otra cosa:
    >   `cd /mnt/e/projects_webs_resources/navdyelstore.it`

| Paso | Qué revisa | Equivale en el CI a |
|---|---|---|
| [0](#0-preparar-el-entorno-una-sola-vez) | Preparar el entorno (una sola vez) | — |
| [1](#1--secretos--gitleaks) | 🔑 Secretos filtrados | `ci.yml` → job `Gitleaks` |
| [2](#2--javascript--eslint) | 🧹 JavaScript | `ci.yml` → job `ESLint` |
| [3](#3--sintaxis-php--php--l) | 🐘 Sintaxis PHP | `deploy.yml` → job `check` |
| [4](#4--tests-php--phpunit--coverage) | 🧪 Tests PHP + coverage | `ci.yml` → job `PHPUnit` |
| [5](#5--sonarcloud--sonarqube-local) | 📊 Calidad y quality gate | `ci.yml` → job `SonarCloud` |
| [6](#6-️-dependencias--owasp-dependency-check-opcional) | 🛡️ Dependencias vulnerables (opcional, lento) | `security.yml` |
| [⚡](#-todo-seguido) | Todo seguido antes del push | — |

**Orden recomendado:** del más rápido al más lento. Si uno falla, arréglalo antes de seguir.

---

## 0. Preparar el entorno (una sola vez)

### Comprobar qué tienes

```bash
cd /mnt/e/projects_webs_resources/navdyelstore.it   # o: cd "$(git rev-parse --show-toplevel)"

php -v | head -1                               # PHP 8.3.x (igual que el CI)
php -m | grep -iE 'xdebug|mbstring|xml|dom'    # deben salir las cuatro
composer --version                             # Composer 2.x
node -v                                        # v22.x (igual que el CI)
gitleaks version                               # 8.24.3 (igual que el CI)
docker --version                               # para SonarQube local y OWASP
```

### Instalar lo que falte

**PHP 8.3 + Xdebug** (Ubuntu 24.04 lo trae en sus repositorios oficiales):

```bash
sudo apt update
sudo apt install -y php8.3-cli php8.3-xdebug php8.3-mbstring php8.3-xml unzip
```

- `mbstring` y `xml` las necesita PHPUnit. En el CI las trae `setup-php`.
- Xdebug es lo que mide la cobertura.
- En Ubuntu **22.04**, antes: `sudo add-apt-repository ppa:ondrej/php && sudo apt update` (mira tu versión con `lsb_release -a`).

**Composer** (instalador oficial):

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

**Node 22** (con nvm, para tener la misma versión que el CI):

```bash
nvm install 22 && nvm use 22
```

### Instalar dependencias del proyecto

```bash
# JS (ESLint) — versiones exactas de package-lock.json, igual que el CI
npm ci --no-audit --no-fund

# PHP del plugin (PHPUnit)
(cd www/html/public_html/wp-content/plugins/solu-admin-utils && \
  composer install --no-interaction --prefer-dist --no-progress)
```

> ⚠️ El repo está en el disco `E:` de Windows y lo comparte con Laragon.
> `composer install` en Linux usa y actualiza **el mismo `vendor/`**. Normalmente no pasa nada
> (PHPUnit es PHP puro). Si ves errores raros en un lado, borra `vendor/` y vuelve a hacer
> `composer install` en el sistema donde vayas a trabajar.

> 💡 No hace falta `xdebug.mode=coverage` en el `php.ini`: los comandos usan
> `XDEBUG_MODE=coverage` solo cuando lo necesitan, así PHP no va más lento el resto del tiempo.

---

## 1. 🔑 Secretos — Gitleaks

### Qué hace el CI

Gitleaks **no revisa archivos, revisa commits**: las líneas que se añaden en cada commit.

| Evento | Qué revisa el CI |
|---|---|
| Push a `dev` | Los commits de ese push |
| PR a `master` | Todos los commits del PR |
| Lanzamiento manual | Todo el historial |

Lo que no cambió en esos commits no se vuelve a revisar, y lo que no está en git se ignora.

### En local

```bash
# A) Archivos tal como están AHORA en tu disco (sin mirar git) → antes del commit
gitleaks dir . --redact -v
gitleaks dir www/html/public_html/wp-content/themes/flatsome-child --redact -v   # solo una carpeta

# B) Lo que vas a subir (lo mismo que revisará el CI en el push) → antes del push
gitleaks detect --source . --redact -v --log-opts="origin/dev..HEAD"

# C) Todo el historial de una carpeta o archivo
gitleaks detect --source . --redact -v \
  --log-opts="--all -- www/html/public_html/wp-content/themes/flatsome-child"
gitleaks detect --source . --redact -v \
  --log-opts="--all -- www/html/public_html/wp-content/plugins/solu-admin-utils"
```

**Sin instalar Gitleaks (Docker).** En Linux usa `$(pwd)`; `pwd -W` solo existe en Git Bash de Windows:

```bash
docker run --rm -v "$(pwd):/repo" -w /repo zricethezav/gitleaks:v8.24.3 \
  detect --source . --redact -v \
  --log-opts="--all -- www/html/public_html/wp-content/themes/flatsome-child"
```

### Cómo leer el resultado

- `no leaks found` → ✅
- `leaks found: N` → revisa cada hallazgo:
  - **Secreto real** → rótalo (cámbialo en el servicio) y sácalo del código.
  - **Falso positivo** → depende de si el commit ya está en GitHub:

```bash
git log origin/dev..HEAD --oneline
```

| Resultado | Qué hacer |
|---|---|
| Sale el commit (no está subido) y es el último | Corrige el archivo, `git add` y `git commit --amend --no-edit` |
| No sale nada (ya está en GitHub) | No reescribas el historial: corrige en un commit nuevo y añade su `Fingerprint` a `.gitleaksignore` |

> ⚠️ `gitleaks detect` seguirá avisando aunque ya hayas corregido el archivo, porque revisa
> el **commit antiguo**. Para comprobar el archivo actual usa `gitleaks dir`.
>
> ⚠️ Gitleaks revisa **todos** los archivos del commit, también `.gitleaksignore`, los `.md` y
> los comentarios. En documentación no escribas literalmente curl con la opción de usuario y un
> valor entre comillas acabado en dos puntos: descríbelo con palabras.

---

## 2. 🧹 JavaScript — ESLint

### Qué hace el CI (`ci.yml`)

```bash
npx eslint --no-error-on-unmatched-pattern \
  --ignore-pattern "**/vendor/**" \
  --ignore-pattern "**/bootstrap-*/**" \
  --ignore-pattern "**/*.min.js" \
  "www/html/public_html/wp-content/plugins/solu-admin-utils/**/*.js" \
  "www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/**/*.js" \
  "www/html/public_html/wp-content/plugins/solu-generate-html/**/*.js" \
  "www/html/public_html/wp-content/plugins/solu-product-log-history/**/*.js" \
  "www/html/public_html/wp-content/themes/flatsome-child/**/*.js" \
  "www/html/public_html/soluciones-tools/**/*.js"
```

En el CI el job tiene `continue-on-error: true`: avisa, pero no bloquea el PR.

### En local

Lo mismo, con las rutas en variables para no repetirlas:

```bash
ESLINT_TARGETS=(
  "www/html/public_html/wp-content/plugins/solu-admin-utils/**/*.js"
  "www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/**/*.js"
  "www/html/public_html/wp-content/plugins/solu-generate-html/**/*.js"
  "www/html/public_html/wp-content/plugins/solu-product-log-history/**/*.js"
  "www/html/public_html/wp-content/themes/flatsome-child/**/*.js"
  "www/html/public_html/soluciones-tools/**/*.js"
)
ESLINT_IGNORE=(--ignore-pattern "**/vendor/**" --ignore-pattern "**/bootstrap-*/**" --ignore-pattern "**/*.min.js")

# Solo revisar (igual que el CI)
npx eslint --no-error-on-unmatched-pattern "${ESLINT_IGNORE[@]}" "${ESLINT_TARGETS[@]}"

# Solo errores, sin warnings
npx eslint --quiet --no-error-on-unmatched-pattern "${ESLINT_IGNORE[@]}" "${ESLINT_TARGETS[@]}"

# Revisar Y corregir automáticamente lo que se pueda
npx eslint --fix --no-error-on-unmatched-pattern "${ESLINT_IGNORE[@]}" "${ESLINT_TARGETS[@]}"
```

> ⚠️ Revisa con `git diff` lo que cambió `--fix` antes de hacer commit.

---

## 3. 🐘 Sintaxis PHP — `php -l`

### Qué hace el CI (`deploy.yml`, job `check`)

Antes de desplegar, pasa `php -l` a todos los `.php` de las carpetas que se suben al servidor
(sin `vendor/` ni `tests/`). Si un archivo tiene un error de sintaxis, **no se despliega**.

### En local

```bash
DEPLOY_DIRS=(
  www/html/public_html/wp-content/themes/flatsome-child
  www/html/public_html/wp-content/plugins/solu-admin-utils
  www/html/public_html/wp-content/plugins/solu-product-log-history
  www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate
  www/html/public_html/wp-content/plugins/solu-generate-html
  www/html/public_html/soluciones-tools
)

ERR=0
while IFS= read -r -d '' f; do
  php -l "$f" > /dev/null 2>&1 || { php -l "$f"; ERR=1; }   # solo muestra los que fallan
done < <(find "${DEPLOY_DIRS[@]}" -name '*.php' -not -path '*/vendor/*' -not -path '*/tests/*' -print0)
[ "$ERR" = 0 ] && echo "✅ Sintaxis PHP OK" || echo "❌ Hay errores de sintaxis"
```

---

## 4. 🧪 Tests PHP — PHPUnit + coverage

### 4.1 realizar la instalacion de dependecnias 
aqui estan loc comandos para  probanarlo localmente
- Uso PCOV en vez de Xdebug porque es mucho más rápido para medir coverage. Si luego quieres depurar paso a paso, instala php-xdebug.
```shell
sudo apt update && sudo apt upgrade -y
sudo add-apt-repository -y universe
sudo apt install -y php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-intl php8.3-sqlite3 php8.3-mysql php-pcov unzip git
php -v                 # debe decir PHP 8.3.x
php -m | grep -i pcov  # debe aparecer "pcov"

# instalaar composer
sudo apt install -y composer
composer --version
```

### 4.2 Realizar los test localmente
#### 1. ubicar y elminiar cosas  anteiores
```shell
# 1. entrar al plugin
cd www/html/public_html/wp-content/plugins/solu-admin-utils
# 2. Eliminar ficheros anteriores si hay
rm -rf vendor .phpunit.cache
```
#### 2. hay que modificar el fichero `/tests/bootstrap/bootstrap.php` 
buscar esta linea:
```injectablephp
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
```
reemplazarla por:
```injectablephp
// Orden: COMPOSER_VENDOR_DIR (local, fuera de /mnt/e) → vendor/ (CI)
$candidatos = array_filter([
    getenv('COMPOSER_VENDOR_DIR') ?: null,
    dirname(__DIR__, 2) . '/vendor',
]);
$autoload = null;
foreach ($candidatos as $dir) {
  if (file_exists($dir . '/autoload.php')) {
    $autoload = $dir . '/autoload.php';
    break;
  }
}
if ($autoload === null) {
  fwrite(STDERR, "No se encontró autoload.php. Ejecuta primero: composer install\n");
  exit(1);
}
require_once $autoload;
```


### 3. Ejecutar pruebas

```shell
# Quitar xdebug - por que traera problemas
sudo apt remove php8.3-xdebug 
#variable dodne se almacenara el vendor
export COMPOSER_VENDOR_DIR=~/.vendors/solu-admin-utils
export COMPOSER_VENDOR_DIR=~/.vendors/solu-currencies-exchange-rate
# Opcional limpiar vendor
# rm -rf $COMPOSER_VENDOR_DIR
composer install
# realizar los test

# ======================================================
# Modo A: Ejecutar los test De forma nomal
# ======================================================
#   composer test
#   composer test-coverage

# ======================================================
# Modo B: Ejecutar los test Evitar errores de XDEBUG
# ======================================================
# para test
XDEBUG_MODE=coverage composer test
# para coverage
XDEBUG_MODE=coverage composer test-coverage
# Usado en CI.yml Coverage y guardado el  resultado para SonarQube 
XDEBUG_MODE=coverage $COMPOSER_VENDOR_DIR/bin/phpunit --coverage-clover=coverage/clover.xml --testdox
```
Ese comando corre las pruebas y guarda el coverage para Sonar. Por partes:

- `XDEBUG_MODE=coverage` le pide a Xdebug que mida el coverage. Como ya lo desinstalaste, no hace nada y puedes quitarlo, porque PCOV se encarga solo.
- `$COMPOSER_VENDOR_DIR/bin/phpunit` ejecuta PHPUnit desde tu carpeta `~/.vendors/<plugin>`.
- `--coverage-clover=coverage/clover.xml` guarda el coverage en formato Clover XML, que es el que leen SonarQube y la mayoría de herramientas de CI.
- `--testdox` muestra el resultado como una lista legible, con cada prueba como una frase (por ejemplo "✔ Format date"), en vez de puntitos.

Usa `phpunit.xml` automáticamente, porque está en la carpeta actual.


-- --
### Qué hace el CI (`ci.yml`, job `phpunit`)

1. `setup-php` → PHP 8.3 + Xdebug + Composer.
2. `composer install` en el plugin.
3. Ejecuta los tests con coverage.
4. Sube `coverage/clover.xml` como artefacto para el job de SonarCloud.

### En local

```bash
cd www/html/public_html/wp-content/plugins/solu-admin-utils

# El comando exacto del CI
XDEBUG_MODE=coverage vendor/bin/phpunit \
  --coverage-clover=coverage/clover.xml \
  --testdox
echo $?    # 0 = OK, 1 = fallo

cd -       # volver a la raíz
```

Cómo leer el resultado:

- `OK (14 tests, 36 assertions)` → ✅. Es lo que en el CI deja el job en verde.
- `FAILURES!` → muestra qué test falló, qué esperaba y qué obtuvo.
- `No tests executed!` → PHPUnit no encontró tests: revisa `phpunit.xml` y que los archivos acaben en `Test.php`.

### Ver la cobertura

En local no hay nada que "subir": el `clover.xml` ya está en tu disco, en la ruta que lee Sonar.

```bash
cd www/html/public_html/wp-content/plugins/solu-admin-utils

ls -lh coverage/clover.xml                                               # el archivo que usa Sonar

XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-text --colors=never   # resumen por clase
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-html=coverage/html    # informe visual
# Ábrelo desde Windows: E:\projects_webs_resources\navdyelstore.it\www\html\public_html\wp-content\plugins\solu-admin-utils\coverage\html\index.html

git check-ignore -v coverage/clover.xml    # coverage/ NO debe subirse a git
cd -
```

> 💡 El quality gate de SonarCloud exige **≥ 80 % de cobertura en el código nuevo**.
> Si añades código a `solu-admin-utils`, añade también sus tests.

### Alternativa sin instalar PHP (Docker)

Hace en un contenedor lo mismo que `setup-php`. **Es lento** (compila Xdebug cada vez):

```bash
cd /mnt/e/projects_webs_resources/adcomputers.com.pe
docker run --rm -v "$(pwd):/app" \
  -w /app/www/html/public_html/wp-content/plugins/solu-admin-utils \
  -e COMPOSER_VENDOR_DIR=/tmp/vendor \
  php:8.3-cli bash -c '
    apt-get update -qq && apt-get install -y -qq git unzip > /dev/null
    pecl install pcov > /dev/null && docker-php-ext-enable pcov
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
    composer install --no-interaction --prefer-dist --no-progress
    /tmp/vendor/bin/phpunit --coverage-clover=coverage/clover.xml --testdox'
```

---

## 5. 📊 SonarCloud / SonarQube local

Todo el detalle (montar SonarQube en Docker, crear el proyecto y el token, el script explicado
y los problemas que tuvimos) está en:

👉 **[SonarCloud_en_local.md](SonarCloud_en_local.md)**

> ⚠️ **Nunca lances el scanner contra SonarCloud desde tu PC**: en el plan gratis se subiría
> como `master` y pisaría el análisis real. El escaneo completo se hace contra un
> **SonarQube local**, y SonarCloud solo se consulta en modo lectura.
>
> Se usan **dos tokens distintos**: uno de SonarCloud (propio para local, no el del CI) para
> `check` y `gate`, y uno del SonarQube local para `scan`.

Resumen rápido:

```bash
docker start sonarqube            # arrancar SonarQube local (1-2 min)

bash sonar-local.sh scan          # PHPUnit + scanner contra SonarQube local
                                  # → http://192.168.1.65:9000/dashboard?id=cesar23_navdyelstore.it
bash sonar-local.sh check         # SonarCloud: token, acceso al proyecto y gate de master
bash sonar-local.sh gate 23       # SonarCloud: quality gate del PR 23
```

---

## 6. 🛡️ Dependencias — OWASP Dependency-Check (opcional)

### Qué hace el CI (`security.yml`)

Busca CVE conocidas en las dependencias de producción. **Falla si alguna tiene CVSS ≥ 7**
(alta o crítica). Los falsos positivos aceptados están en `dependency-check-suppressions.xml`.

### En local — rápido: `npm audit`

Cubre las dependencias JS de producción, que es lo que más suele fallar:

```bash
npm audit --omit=dev
```

### En local — completo: Docker

Lento: la primera vez descarga la base de datos NVD (varios minutos, necesita tu
`NVD_API_KEY`). La base se guarda en `~/.dependency-check` para las siguientes veces, y el
informe va a `/tmp` para no meterlo en el repo.

```bash
read -rsp "NVD API key: " NVD_API_KEY; echo
mkdir -p ~/.dependency-check /tmp/odc-report

docker run --rm \
  -u "$(id -u):$(id -g)" \
  -v "$(pwd):/src" \
  -v "$HOME/.dependency-check:/usr/share/dependency-check/data" \
  -v /tmp/odc-report:/report \
  owasp/dependency-check:latest \
  --scan /src --project navdyelstore --format HTML --out /report \
  --enableExperimental --disableOssIndex \
  --nvdApiKey "$NVD_API_KEY" \
  --failOnCVSS 7 \
  --nodeAuditSkipDevDependencies --nodePackageSkipDevDependencies \
  --suppression /src/dependency-check-suppressions.xml
echo "exit: $?"          # distinto de 0 = hay alguna CVE con CVSS ≥ 7

unset NVD_API_KEY
# Informe: /tmp/odc-report/dependency-check-report.html
```

---

## ⚡ Todo seguido

Antes del push, desde la raíz del repo. Se detiene en el primer fallo (`set -e`).
ESLint va con `|| true` porque en el CI tampoco bloquea.

```bash
(
  set -e
  cd /mnt/e/projects_webs_resources/navdyelstore.it

  echo "🔑 1/4 Gitleaks (lo que vas a subir)"
  gitleaks detect --source . --redact --log-opts="origin/dev..HEAD"

  echo "🧹 2/4 ESLint"
  npx eslint --quiet --no-error-on-unmatched-pattern \
    --ignore-pattern "**/vendor/**" --ignore-pattern "**/bootstrap-*/**" --ignore-pattern "**/*.min.js" \
    "www/html/public_html/wp-content/plugins/solu-admin-utils/**/*.js" \
    "www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/**/*.js" \
    "www/html/public_html/wp-content/plugins/solu-generate-html/**/*.js" \
    "www/html/public_html/wp-content/plugins/solu-product-log-history/**/*.js" \
    "www/html/public_html/wp-content/themes/flatsome-child/**/*.js" \
    "www/html/public_html/soluciones-tools/**/*.js" || true

  echo "🐘 3/4 php -l"
  find www/html/public_html/wp-content/themes/flatsome-child \
       www/html/public_html/wp-content/plugins/solu-admin-utils \
       www/html/public_html/wp-content/plugins/solu-product-log-history \
       www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate \
       www/html/public_html/wp-content/plugins/solu-generate-html \
       www/html/public_html/soluciones-tools \
       -name '*.php' -not -path '*/vendor/*' -not -path '*/tests/*' -print0 \
    | xargs -0 -n1 php -l > /dev/null

  echo "🧪 4/4 PHPUnit + coverage"
  cd www/html/public_html/wp-content/plugins/solu-admin-utils
  XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage/clover.xml

  echo "✅ Todo OK — puedes hacer push"
)
```

