# 🧪 Pruebas locales antes de subir — adcomputers.com.pe

> Reproduce en tu máquina **lo mismo que hace el CI** (`ci.yml`, `deploy.yml`, `security.yml`)
> para ver los errores **antes del push**, y no en el PR.
>
> - Terminal: **WSL / Linux** en `cesarserver` (`192.168.1.65`).
> - Todos los comandos se ejecutan desde la **raíz del repo**, salvo que se indique otra cosa:
>   `cd /mnt/e/projects_webs_resources/adcomputers.com.pe`

| Paso | Qué revisa | Equivale en el CI a |
|---|---|---|
| [0](#0-preparar-el-entorno-una-sola-vez) | Preparar el entorno (una sola vez) | — |
| [1](#1--secretos--gitleaks) | 🔑 Secretos filtrados | `ci.yml` → job `Gitleaks` |
| [2](#2--javascript--eslint) | 🧹 JavaScript | `ci.yml` → job `ESLint` |
| [3](#3--sintaxis-php--php--l) | 🐘 Sintaxis PHP | `deploy.yml` → job `check` |
| [4](#4--tests-php--phpunit--coverage) | 🧪 Tests PHP + coverage | `ci.yml` → job `PHPUnit` (x2) |
| [5](#5--sonarcloud--sonarqube-local) | 📊 Calidad y Quality Gate | `ci.yml` / `deploy-dry-run.yml` → job `SonarCloud` |
| [6](#6--workflows--actionlint) | 🧩 YAML de los workflows | — (evita romper el CI) |
| [7](#7-️-dependencias--owasp-dependency-check-opcional) | 🛡️ Dependencias vulnerables (opcional, lento) | `security.yml` |
| [⚡](#-todo-seguido) | Todo seguido antes del push | — |

**Orden recomendado:** del más rápido al más lento. Si uno falla, arréglalo antes de seguir.

---

## 0. Preparar el entorno (una sola vez)

### Comprobar qué tienes

```bash
php -v | head -1                               # PHP 8.3.x (igual que el CI)
php -m | grep -iE 'pcov|mbstring|xml|dom'      # deben salir las cuatro
php -m | grep -i xdebug                        # NO debe salir (ver nota)
composer --version                             # Composer 2.x
node -v                                        # v22.x (igual que el CI)
gitleaks version                               # 8.24.3 (igual que el CI)
docker --version                               # SonarQube local, actionlint y OWASP
```

### Instalar lo que falte

```bash
sudo apt update
sudo apt install -y php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-intl php8.3-pcov unzip git composer
sudo apt remove -y php8.3-xdebug       # Xdebug rompe los tests que esperan DateMalformedStringException
nvm install 22 && nvm use 22           # Node igual que el CI
```

- **PCOV** mide la cobertura, igual que el CI (`setup-php` con `coverage: pcov`). Es más rápido que Xdebug.
- `mbstring` y `xml` las necesita PHPUnit.

### Dependencias del proyecto

```bash
# JS (ESLint): .npmrc tiene bin-links=false porque /mnt/e no admite symlinks
npm ci --no-audit --no-fund

# PHP: el vendor de cada plugin vive FUERA de /mnt/e, en ~/.vendors/<plugin>
for p in solu-admin-utils solu-currencies-exchange-rate; do
  (cd www/html/public_html/wp-content/plugins/$p && \
   COMPOSER_VENDOR_DIR=~/.vendors/$p composer install --no-interaction --prefer-dist --no-progress)
done
```

> ⚠️ **Por qué `~/.vendors`:** en `/mnt/e` (disco de Windows) PHPUnit no se puede descomprimir
> (*File name too long*). Los `tests/bootstrap/bootstrap.php` buscan el autoload primero en
> `COMPOSER_VENDOR_DIR` y después en `vendor/` (que es lo que usa el CI). No cambies
> `config.vendor-dir` en `composer.json`.

---

## 1. 🔑 Secretos — Gitleaks

Gitleaks **no revisa archivos, revisa commits**. Exclusiones en `.gitleaks.toml` y `.gitleaksignore`.

| Evento | Qué revisa el CI |
|---|---|
| Push a `dev` | Los commits de ese push |
| PR | Todos los commits del PR |
| Lanzamiento manual | Todo el historial |

```bash
gitleaks dir . --redact -v                                                   # archivos actuales (antes del commit)
gitleaks detect --source . --redact -v --log-opts="origin/dev..HEAD"         # lo que vas a subir
gitleaks detect --source . --redact -v \
  --log-opts="--all -- www/html/public_html/wp-content/plugins/solu-admin-utils"   # historial de una carpeta

# Sin instalarlo (Docker)
docker run --rm -v "$(pwd):/repo" -w /repo zricethezav/gitleaks:v8.24.3 \
  detect --source . --redact -v --log-opts="origin/dev..HEAD"
```

**Si encuentra algo:** secreto real → rótalo y sácalo del código. Falso positivo →

| `git log origin/dev..HEAD --oneline` | Qué hacer |
|---|---|
| Sale el commit (no está subido) y es el último | Corrige, `git add` y `git commit --amend --no-edit` |
| No sale (ya está en GitHub) | Commit nuevo con la corrección + su `Fingerprint` en `.gitleaksignore` |

> ⚠️ Gitleaks revisa también los `.md`, comentarios y el propio `.gitleaksignore`. En la
> documentación no escribas literalmente la autenticación básica de curl (opción de usuario con un
> valor entre comillas acabado en dos puntos). Usa la cabecera `Authorization: Bearer`.

---

## 2. 🧹 JavaScript — ESLint

```bash
npm run lint          # mismas rutas que el CI (plugins solu-*, flatsome-child, soluciones-tools)
npm run lint:fix      # revisa con git diff lo que cambió antes del commit
```

Reglas: `js.configs.recommended` + `no-var`. Si añades una carpeta propia con JS, agrégala a
`MIS_RUTAS` de `eslint.config.mjs`.

---

## 3. 🐘 Sintaxis PHP — `php -l`

`deploy.yml` pasa `php -l` a los `.php` de `DEPLOY_DIRS` (sin `vendor/` ni `tests/`). Si uno falla, no se despliega.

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
  php -l "$f" > /dev/null 2>&1 || { php -l "$f"; ERR=1; }
done < <(find "${DEPLOY_DIRS[@]}" -name '*.php' -not -path '*/vendor/*' -not -path '*/tests/*' -print0)
[ "$ERR" = 0 ] && echo "✅ Sintaxis PHP OK" || echo "❌ Hay errores de sintaxis"
```

---

## 4. 🧪 Tests PHP — PHPUnit + coverage

### Qué hace el CI (`ci.yml`, job `phpunit`)

Una copia del job **por plugin** (matrix: `solu-admin-utils` y `solu-currencies-exchange-rate`):
PHP 8.3 + PCOV → `composer install` → `vendor/bin/phpunit -c phpunit.xml --coverage-clover=coverage/clover.xml --testdox`
→ sube el `clover.xml` como artefacto para SonarCloud. Si un plugin falla, SonarCloud no corre (`needs: phpunit`).

### En local (forma corta)

```bash
bash sonar-local.sh cov     # hace lo mismo para TODOS los plugins de sonar.php.coverage.reportPaths
```

Resultado esperado hoy: `OK (33 tests…)` en solu-admin-utils y `OK (67 tests…)` en currencies,
más `✅ Coverage en …/clover.xml` para cada uno.

### En local (a mano, un plugin)


#### 2. hay que modificar el fichero `/tests/bootstrap/bootstrap.php`
buscar esta linea:
```injectablephp
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
```
reemplazarla por:
```injectablephp
// Orden: COMPOSER_VENDOR_DIR (local, fuera de /mnt/e) → vendor/ (CI)
// =========== > Start vendorAutoload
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
// =========== > End vendorAutoload
```

y Correr los test

```bash
cd www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate
export COMPOSER_VENDOR_DIR=~/.vendors/solu-currencies-exchange-rate
composer install
composer test                 # rápido, sin coverage
composer test-coverage        # coverage/clover.xml + coverage/html + resumen en texto
$COMPOSER_VENDOR_DIR/bin/phpunit -c phpunit.xml --coverage-clover=coverage/clover.xml --testdox   # = CI
cd -
```

- `OK (N tests, M assertions)` → ✅ · `FAILURES!` → qué test falló · `No tests executed!` → revisa `phpunit.xml` y que acaben en `Test.php`.
- Informe visual: `coverage/html/index.html` (desde Windows: `E:\projects_webs_resources\adcomputers.com.pe\...\coverage\html\index.html`).
- `coverage/` está en `.gitignore`: no se sube ni se despliega.

> 💡 El Quality Gate de SonarCloud exige **≥ 80 % de coverage en el código nuevo**. Si añades
> código a un plugin, añade también sus tests (o, si es una vista/pantalla de admin, revisa
> `sonar.coverage.exclusions`).

---

## 5. 📊 SonarCloud / SonarQube local

Todo el detalle está en 👉 **[DOC_SonarCloud_en_local.md](DOC_SonarCloud_en_local.md)**.

> ⚠️ **Nunca lances el scanner contra SonarCloud desde tu PC.** El escaneo completo va contra un
> **SonarQube local**; SonarCloud solo se consulta en modo lectura (`check`, `gate`, curl de la API).

```bash
docker start sonarqube            # SonarQube local (1-2 min)
bash sonar-local.sh props         # qué leyó del sonar-project.properties
bash sonar-local.sh cov           # tests + coverage (sin servidor)
bash sonar-local.sh scan          # cov + scanner local + espera el Quality Gate
                                  # → http://192.168.1.65:9000/dashboard?id=cesar23_adcomputers.com.pe
bash sonar-local.sh check         # SonarCloud: token, acceso y gate de master
bash sonar-local.sh gate 20       # SonarCloud: gate del PR 20
```

---

## 6. 🧩 Workflows — actionlint

Valida los `.github/workflows/*.yml` antes de subirlos: sintaxis YAML, claves mal escritas,
expresiones `${{ }}` inválidas y los scripts de `run:` (con shellcheck).

```bash
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -color
```

Sin salida = todo bien. Para `.properties` no hay linter: usa `bash sonar-local.sh props`.

---

## 7. 🛡️ Dependencias — OWASP Dependency-Check (opcional)

`security.yml` falla si alguna dependencia tiene una CVE con **CVSS ≥ 7**. Falsos positivos aceptados
en `dependency-check-suppressions.xml`.

```bash
npm audit --omit=dev       # rápido: dependencias JS de producción
```

Completo (lento, necesita tu `NVD_API_KEY`; la base se guarda en `~/.dependency-check`):

```bash
read -rsp "NVD API key: " NVD_API_KEY; echo
mkdir -p ~/.dependency-check /tmp/odc-report
docker run --rm -u "$(id -u):$(id -g)" \
  -v "$(pwd):/src" \
  -v "$HOME/.dependency-check:/usr/share/dependency-check/data" \
  -v /tmp/odc-report:/report \
  owasp/dependency-check:latest \
  --scan /src --project adcomputers --format HTML --out /report \
  --enableExperimental --disableOssIndex \
  --nvdApiKey "$NVD_API_KEY" --failOnCVSS 7 \
  --nodeAuditSkipDevDependencies --nodePackageSkipDevDependencies \
  --suppression /src/dependency-check-suppressions.xml
echo "exit: $?"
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
  cd /mnt/e/projects_webs_resources/adcomputers.com.pe

  echo "🔑 1/5 Gitleaks (lo que vas a subir)"
  gitleaks detect --source . --redact --log-opts="origin/dev..HEAD"

  echo "🧹 2/5 ESLint"
  npm run lint || true

  echo "🐘 3/5 php -l"
  find www/html/public_html/wp-content/themes/flatsome-child \
       www/html/public_html/wp-content/plugins/solu-admin-utils \
       www/html/public_html/wp-content/plugins/solu-product-log-history \
       www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate \
       www/html/public_html/wp-content/plugins/solu-generate-html \
       www/html/public_html/soluciones-tools \
       -name '*.php' -not -path '*/vendor/*' -not -path '*/tests/*' -print0 \
    | xargs -0 -n1 php -l > /dev/null

  echo "🧩 4/5 actionlint"
  docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest

  echo "🧪 5/5 PHPUnit + coverage (los 2 plugins)"
  bash sonar-local.sh cov > /tmp/cov.log || { tail -40 /tmp/cov.log; exit 1; }

  echo "✅ Todo OK — puedes hacer push"
)
```

---

*Actualizado: 2026-12-18 — adcomputers.com.pe: PCOV, ~/.vendors, 2 plugins, actionlint.*
