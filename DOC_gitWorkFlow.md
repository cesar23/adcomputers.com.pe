# 🌿 Git Workflow — adcomputers.com.pe

> **Guía de referencia** para el flujo de trabajo Git con tres ramas: `dev`, `staging` y `master`.
> Proyecto: WordPress + WooCommerce (tema Flatsome) dockerizado con OpenLiteSpeed + MariaDB + phpMyAdmin.
> Repo: https://github.com/cesar23/adcomputers.com.pe
>
> Documentos relacionados (en la raíz del repo):
> [DOC_git_deploy_fast.md](DOC_git_deploy_fast.md) (chuleta) ·
> [DOC_gitPullRequestTutorial.md](DOC_gitPullRequestTutorial.md) (PRs) ·
> [DOC_comands_devops_deploy.md](DOC_comands_devops_deploy.md) (pruebas locales) ·
> [DOC_SonarCloud_en_local.md](DOC_SonarCloud_en_local.md) (Sonar)

---

## 📐 Estructura de ramas

```
master   ───────────────────────────●──────────────●──────►  PRODUCCIÓN 🔒
                                    ↑ PR           ↑ PR (hotfix)
                                    │              │
staging  ──────────────●────────────┴──────────────┼──●───►  PRE-PRODUCCIÓN 🧪
                       ↑ PR                        │  ↑ merge hotfix
                       │                           │  │
dev      ──●─────●─────┴───────────────────────────┼──┴─●─►  DESARROLLO LOCAL 🔧
           ↑     ↑                                 │    ↑ merge hotfix
           │     │                          hotfix/x ───┘ (sale de master)
     feature/x  feature/y   (ramas temporales, salen de dev)
```

Flujo de promoción: **`feature/*` → `dev` → `staging` → `master`**

| Rama | Propósito | Push directo | Cómo se actualiza | Deploy |
|------|-----------|:---:|---|:---:|
| `master` | Producción (código estable) | ❌ Nunca | Solo PR desde `staging` o `hotfix/*` | ✅ Producción |
| `staging` | Pre-producción / pruebas finales | ❌ No | Solo PR desde `dev` o merge de `hotfix/*` | 🧪 Servidor staging |
| `dev` | Desarrollo local diario | ✅ Sí | Commits propios + merge de `feature/*` | 💻 Docker local |
| `feature/*` | Funcionalidades puntuales | ✅ Sí | Commits propios | ❌ |
| `hotfix/*` | Arreglo urgente de producción | ✅ Sí | Sale de `master` | ❌ |

> ✅ **Regla de oro:** nunca push directo ni `--force` a `master` (ni a `staging`).
> Todo llega a `master` pasando antes por `staging`, salvo los hotfix.

---

## 🚀 Setup inicial (solo una vez)

### 1. Verificar que no hay ficheros sensibles trackeados

El historial ya se limpió tras el análisis con **gitleaks**. Comprueba que siga así:

```bash
# Nada de esto debe aparecer en el índice
git ls-files | grep -E 'wp-config(\..*)?\.php$|(^|/)\.env' | grep -v '\.env\.example$'

# Si aparece algo → sacarlo del tracking SIN borrarlo del disco
git rm --cached www/html/public_html/wp-config.php
git rm --cached www/html/public_html/wp-config.dev.php www/html/public_html/wp-config.prod.php
git rm --cached .env.development

git add .gitignore
git commit -m "chore: quitar ficheros sensibles del tracking"

# Escaneo local opcional con gitleaks (usa .gitleaks.toml / .gitleaksignore del repo)
gitleaks detect --source . --verbose
```

### 2. Conectar con GitHub (si el clon es nuevo)

```bash
git remote add origin https://github.com/cesar23/adcomputers.com.pe.git
git remote -v
git fetch origin
```

> ⚙️ En GitHub → **Settings → General → Default branch** → confirmar que es `master`.

### 3. Crear `staging` y `dev` a partir de `master`

```bash
git checkout master
git pull origin master

git checkout -b staging
git push -u origin staging

git checkout -b dev
git push -u origin dev
```

### 4. Proteger las ramas en GitHub

En **Settings → Branches → Add branch ruleset** (o *Branch protection rules*):

| Rama | Reglas recomendadas |
|------|--------------------|
| `master` | Require a pull request · Require status checks (gitleaks, lint, tests) · Block force pushes · Restrict deletions |
| `staging` | Require a pull request · Require status checks · Block force pushes |
| `dev` | Sin protección (push directo permitido) |

> ⚠️ En un **repo privado con cuenta gratuita**, GitHub muestra las reglas pero **no las aplica**
> (hace falta GitHub Team). Aquí se usa **disciplina manual**: nunca push directo a `master` ni a
> `staging`, solo PR. El gate de `deploy.yml` hace de segunda barrera.

---

## 🔄 Flujo de trabajo diario

### Desarrollo normal (en `dev`, entorno Docker local)

```bash
# 0. Levantar el entorno local
docker compose --env-file .env.development up -d

# 1. Estar en dev y actualizada
git checkout dev
git pull origin dev

# 2. Trabajar... editar ficheros...

# 3. Revisar antes de commitear
git status
git diff
npm run lint                     # lint JS (ESLint)
bash sonar-local.sh cov          # tests + coverage de los plugins (PCOV, vendor en ~/.vendors)
# Si tocaste un workflow:
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -color

# 4. Añadir y commitear (mejor por ruta que "git add .")
git add www/html/public_html/wp-content/plugins/solu-admin-utils/
git commit -m "feat: descripción del cambio"

# 5. Subir a GitHub
git push origin dev
```

---

## 🚚 Promoción entre entornos

### Paso 1 — `dev` → `staging` (pre-producción)

Desde GitHub (recomendado):

1. **Pull requests → New pull request**
2. `base: staging` ← `compare: dev`
3. Título tipo `release: staging AAAA-MM-DD` y lista de cambios.
4. Esperar a que pase el CI (gitleaks + lint + tests) → **Merge**.
5. El merge lanza `deploy.yml` (push a `staging`) y despliega en pre-producción. Probar: tienda, checkout, tipo de cambio, plugins `solu-*`, admin.

Equivalente por terminal (solo si no usas PR):

```bash
git checkout staging
git pull origin staging
git merge dev --no-edit
git push origin staging
```

### Paso 2 — `staging` → `master` (producción)

Solo cuando staging está probado y estable:

1. **New pull request** → `base: master` ← `compare: staging`
2. Esperar CI en verde **y** el check **SonarCloud Code Analysis** (Quality Gate) → **Merge** (sin `[skip ci]`).
3. Deploy a producción (si `deploy.yml` pide aprobación: **Review deployments → Approve**).
   Hoy `deploy.yml` solo corre en push a `staging`; producción se activa añadiendo `master` a `branches`.
4. Lanzar el **dry-run** en `master` (ver sección *Comprobaciones después de un merge*).
5. (Opcional) Etiquetar la versión:

```bash
git checkout master
git pull origin master
git tag -a v2026.12.14 -m "Release 2026-12-14"
git push origin v2026.12.14
```

> ⚠️ Nunca abras un PR `dev` → `master` directamente: siempre pasa por `staging`.

### Paso 3 — Mantener `dev` al día

Tras cada promoción, `dev` ya contiene todo, pero si `staging` recibió algún fix propio:

```bash
git checkout dev
git pull origin dev
git merge origin/staging --no-edit
git push origin dev
```

---

## 🌿 Ramas `feature/` (cambios grandes o experimentales)

```bash
# 1. Crear feature desde dev (nunca desde staging ni master)
git checkout dev
git pull origin dev
git checkout -b feature/nombre-descriptivo

# Ejemplos:
# feature/solu-currencies-cache
# feature/flatsome-child-checkout
# feature/api-rest-sync-mejoras

# 2. Trabajar y commitear
git add <rutas>
git commit -m "feat: descripción"
git push -u origin feature/nombre-descriptivo

# 3. Lista → mergear a dev (o PR feature → dev en GitHub)
git checkout dev
git pull origin dev
git merge feature/nombre-descriptivo --no-edit
git push origin dev

# 4. Borrar la rama feature
git branch -d feature/nombre-descriptivo
git push origin --delete feature/nombre-descriptivo
```

---

## 🛡️ CI en los Pull Requests

Workflows en `.github/workflows/`:

| Workflow | Cuándo corre | Qué hace |
|---|---|---|
| `ci.yml` | push a `dev`/`staging`/`master` y PR | 🔑 Gitleaks · 🧹 ESLint · 🧪 PHPUnit (matrix: `solu-admin-utils` y `solu-currencies-exchange-rate`, PHP 8.3 + PCOV) · 📊 SonarCloud (solo PR y `master`, si `SONAR_ENABLED=true`) |
| `deploy.yml` | push a `staging` (y manual) | Gate (checks del PR en verde + "SonarCloud Code Analysis") → `php -l` → rsync de `DEPLOY_DIRS` → permisos/caché → smoke test |
| `deploy-dry-run.yml` | manual, **solo en `master`** | Ensayo de producción sin escribir: gate simulado, `php -l`, `rsync --dry-run` y, si marcas `run_sonar`, PHPUnit + SonarCloud esperando el Quality Gate |
| `security.yml` | push a `dev`, PR | OWASP Dependency-Check (falla con CVSS ≥ 7) |

En el PR aparecen **dos checks de Sonar**: `CI / 📊 SonarCloud` (el análisis se subió) y
**`SonarCloud Code Analysis`** (el Quality Gate, el que importa).

Si un check falla, se arregla en `dev` (o en la rama del PR) y se vuelve a subir; el PR se actualiza solo.

---

## ⏭️ `[skip ci]` y llevar un solo archivo a `master`

- Si el mensaje de un commit (o del merge commit) contiene `[skip ci]`, GitHub **no lanza** los
  workflows de `push`. Úsalo solo para cambios que no deben desplegar (un workflow, un `.properties`).
  **Nunca** en el merge `staging → master` normal.
- Para llevar **un solo archivo** a `master` sin arrastrar todo `dev`: rama desde `origin/master`,
  `git checkout origin/dev -- <archivo>`, commit con `[skip ci]`, PR a `master` (1 archivo en
  *Files changed*) y después sincronizar `dev`. Comandos en [DOC_git_deploy_fast.md](DOC_git_deploy_fast.md).

---

## 🔍 Comprobaciones después de un merge

```bash
git fetch origin
git log --oneline -1 origin/master              # ¿llegó el merge?
git log --oneline origin/master..origin/dev     # vacío = no falta nada por pasar
git show origin/master:<ruta/archivo> | sed -n '100,115p'   # ¿el cambio está de verdad en master?
```

- En el log del dry-run / SonarCloud, la línea **`SCM revision ID '<hash>'`** dice qué commit se
  analizó. Si no coincide con `origin/master`, el run se lanzó antes del merge: relánzalo.
- Quality Gate de master desde la terminal: `bash sonar-local.sh check` (ver
  [DOC_SonarCloud_en_local.md](DOC_SonarCloud_en_local.md)).

---

## 📝 Convención de commits

| Prefijo | Cuándo usarlo | Ejemplo |
|---------|--------------|---------|
| `feat:` | Nueva funcionalidad | `feat: añadir historial en solu-product-log-history` |
| `fix:` | Corrección de bug | `fix: corregir cálculo en solu-currencies-exchange-rate` |
| `chore:` | Mantenimiento / config | `chore: actualizar docker-compose.yml` |
| `style:` | CSS / estilos visuales | `style: ajustar checkout en flatsome-child` |
| `refactor:` | Refactorizar código | `refactor: limpiar back-end-gestor.js` |
| `test:` | Tests | `test: cubrir StringUtils::generateSlug` |
| `docs:` | Documentación | `docs: actualizar DOC_gitWorkFlow.md` |
| `ci:` | Pipelines / GitHub Actions | `ci: añadir gitleaks al workflow` |
| `release:` | PR de promoción | `release: staging 2026-12-14` |
| `hotfix:` | Fix urgente en producción | `hotfix: corregir error fatal en checkout` |

---

## 🆘 Comandos de emergencia

### Deshacer el último commit (sin perder cambios)

```bash
git reset --soft HEAD~1
```

> Solo si **no** lo has subido todavía. Si ya está en GitHub, usa `git revert`.

### Revertir un commit ya subido (seguro, sin reescribir historial)

```bash
git revert <hash>
git push origin <rama>
```

### Descartar todos los cambios locales no commiteados

```bash
git restore .
# ⚠️ IRREVERSIBLE — úsalo con cuidado
```

### Ver historial visual de ramas

```bash
git log --oneline --graph --all
```

### Comparar qué falta por promover

```bash
git fetch origin
git log --oneline origin/staging..origin/dev     # en dev pero no en staging
git log --oneline origin/master..origin/staging  # en staging pero no en producción
```

### Hotfix urgente en producción

```bash
# 1. Crear el hotfix desde master
git checkout master
git pull origin master
git checkout -b hotfix/descripcion-breve

# 2. Arreglar el bug y commitear
git add <rutas>
git commit -m "hotfix: descripción del fix crítico"
git push -u origin hotfix/descripcion-breve

# 3. PR en GitHub: base: master ← compare: hotfix/descripcion-breve
#    CI en verde → Merge → deploy a producción

# 4. Llevar el fix a staging y a dev para no perderlo
git checkout staging
git pull origin staging
git merge hotfix/descripcion-breve --no-edit
git push origin staging        # (o PR hotfix → staging si staging está protegida)

git checkout dev
git pull origin dev
git merge hotfix/descripcion-breve --no-edit
git push origin dev

# 5. Borrar la rama hotfix
git branch -d hotfix/descripcion-breve
git push origin --delete hotfix/descripcion-breve
```

---

## 📁 Qué está (y no está) en el repositorio

### ✅ Trackeado en Git

- `.docker/` — configuración Docker (litespeed, mariadb, php, code-server…)
- `docker-compose.yml`, `docker_manager.sh`
- `scripts_util_wp/` — scripts de instalación, backup, cron, SSL
- `.env.example` — plantilla de variables de entorno
- `.gitleaks.toml`, `.gitleaksignore` — configuración del escaneo de secretos
- `eslint.config.mjs`, `package.json`, `package-lock.json`, `.npmrc`, `.editorconfig`
- `sonar-project.properties` — configuración SonarCloud
- **Código propio** (lo único que se edita):
  - `www/html/public_html/wp-content/plugins/solu-admin-utils/`
  - `www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/`
  - `www/html/public_html/wp-content/plugins/solu-generate-html/`
  - `www/html/public_html/wp-content/plugins/solu-product-log-history/`
  - `www/html/public_html/wp-content/themes/flatsome-child/`
  - `www/html/public_html/soluciones-tools/`
  - `www/html/public_html/api_rest_sync/`
- `wp-content/themes/flatsome/` — tema padre (versionado, pero **no se modifica**)

### ❌ Excluido de Git (no se sube)

- `wp-config.php`, `wp-config.dev.php`, `wp-config.prod.php` — credenciales; se generan/configuran en cada entorno
- `.env`, `.env.development`, `.env.*` (excepto `.env.example`) — secretos y variables reales
- `*.sql`, backups (`backups/`), `*.zip`, `*.log`
- `wp-admin/`, `wp-includes/` — núcleo de WordPress
- `wp-content/uploads/` — media
- `wp-content/cache/`, `wp-content/litespeed/` — caché generada
- Plugins de terceros (WooCommerce, Wordfence, Rank Math, LiteSpeed Cache…)
- `data/` — volúmenes de Docker
- `vendor/`, `node_modules/`, `coverage/`, `.phpunit.cache/`

> 🔐 Los secretos van **solo** en `.env` (local) y en los *Secrets* de GitHub Actions / servidor.
> Si alguna vez se commitea un secreto: **rotarlo** primero, luego limpiarlo del historial.

---

## ⚙️ Referencia rápida

```bash
git status                       # estado actual
git branch                       # rama actual
git branch -a                    # todas las ramas
git log --oneline -10            # historial corto
git switch <rama>                # cambiar de rama
git pull origin <rama>           # actualizar rama
git diff                         # cambios sin stage
git diff --staged                # cambios en stage
git fetch origin --prune         # limpiar ramas remotas borradas
```

| Quiero… | Hago… |
|---|---|
| Trabajar | `dev` (o `feature/*` desde `dev`) |
| Probar en pre-producción | PR `dev` → `staging` |
| Publicar en producción | PR `staging` → `master` |
| Arreglar producción ya | `hotfix/*` desde `master` → PR a `master` → merge a `staging` y `dev` |

---

*Última actualización: 2026-12-18 — CI/deploy actuales, `[skip ci]`, dry-run y comprobaciones (adcomputers.com.pe)*
