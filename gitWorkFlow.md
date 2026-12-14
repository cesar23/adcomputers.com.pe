# 🌿 Git Workflow — adcomputers.com.pe

> **Guía de referencia** para el flujo de trabajo Git con tres ramas: `dev`, `staging` y `master`.
> Proyecto: WordPress + WooCommerce (tema Flatsome) dockerizado con OpenLiteSpeed + MariaDB + phpMyAdmin.
> Repo: https://github.com/cesar23/adcomputers.com.pe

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
# tests PHP del plugin que tocaste:
# cd www/html/public_html/wp-content/plugins/<plugin> && composer test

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
5. Desplegar `staging` en el servidor de pre-producción y probar: tienda, checkout, tipo de cambio, plugins `solu-*`, admin.

Equivalente por terminal (solo si no usas PR):

```bash
git checkout staging         # te cambias a la rama staging
git pull origin staging      # bajas lo último de GitHub para no trabajar con una copia vieja
git merge dev --no-edit      # traes a staging todos los cambios de dev (--no-edit: sin abrir el editor del mensaje)
git push origin staging      # subes staging a GitHub (aquí se despliega pre-producción)
```

### Paso 2 — `staging` → `master` (producción)

Solo cuando staging está probado y estable:

1. **New pull request** → `base: master` ← `compare: staging`
2. Esperar CI en verde → **Merge**.
3. Deploy a producción.
4. (Opcional) Etiquetar la versión:

```bash
git checkout master                               # te cambias a master
git pull origin master                            # bajas lo último (ya incluye el PR staging → master)
# ================================
# Opcional : si queremo sun tag
git tag -a v2026.12.14 -m "Release 2026-12-14"    # creas una etiqueta con nombre y mensaje en el commit actual
git push origin v2026.12.14                       # subes la etiqueta a GitHub (los tags no suben con un push normal)
# ================================
# Opcion Habitual
git merge staging --no-edit
git push origin master

```

El tag es como una "foto" de lo que hay en producción ese día. Si algo falla, puedes volver a esa versión exacta.

> ⚠️ Si **no** usas PR en GitHub, antes del tag tienes que fusionar `staging` en `master` a mano:
>
> ```bash
> git checkout master
> git pull origin master
> git merge staging --no-edit    # traes a master lo probado en staging
> git push origin master         # subes producción a GitHub
> ```

> ⚠️ Nunca abras un PR `dev` → `master` directamente: siempre pasa por `staging`.

### Paso 3 — Mantener `dev` al día

Tras cada promoción, `dev` ya contiene todo, pero si `staging` recibió algún fix propio:

```bash
git checkout dev                   # vuelves a tu rama de trabajo
git pull origin dev                # bajas lo último de dev
git merge origin/staging --no-edit # traes lo que tenga staging que dev no tenga (por ejemplo un hotfix)
git push origin dev                # subes dev actualizado
```

Así las tres ramas quedan alineadas y el siguiente ciclo empieza sin diferencias.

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

En los PR hacia `staging` y `master` deben ejecutarse (GitHub Actions):

| Check | Qué hace |
|-------|----------|
| **gitleaks** | Busca credenciales/secretos en los commits (config: `.gitleaks.toml`, `.gitleaksignore`) |
| **lint** | `npm ci && npm run lint` (ESLint 9, rutas en `MIS_RUTAS` de `eslint.config.mjs`) |
| **tests** | `composer install && composer test` en cada plugin `solu-*` con tests (PHPUnit 11 + Brain Monkey) |

Si un check falla, se arregla en `dev` (o en la rama del PR) y se vuelve a subir; el PR se actualiza solo.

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
| `docs:` | Documentación | `docs: actualizar gitWorkFlow.md` |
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

## 🏷️ Volver a una versión etiquetada (usar un tag para reparar)

Un tag (por ejemplo `v2026.12.14`) apunta **siempre** al mismo commit, aunque `master` siga avanzando.
Sirve para comparar, recuperar ficheros o volver atrás. De lo más suave a lo más fuerte:

### 1. Ver qué cambió desde el tag (encontrar el error)

```bash
git fetch origin --tags                       # bajas los tags de GitHub
git tag -l                                    # lista de tags disponibles
git log --oneline v2026.12.14..master         # commits nuevos desde el tag
git diff v2026.12.14 master --stat            # ficheros que cambiaron
git diff v2026.12.14 master -- <ruta>         # cambios de un fichero concreto
```

### 2. Recuperar solo un fichero o carpeta como estaba en el tag (lo más habitual)

```bash
git checkout master
git pull origin master
git checkout -b hotfix/restaurar-x            # rama de hotfix desde master
git restore --source=v2026.12.14 -- www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/
git commit -m "hotfix: restaurar solu-currencies a v2026.12.14"
git push -u origin hotfix/restaurar-x
# PR hotfix → master, y después merge a staging y dev (ver "Hotfix urgente en producción")
```

### 3. Deshacer todo lo que entró después del tag (sin borrar historial)

```bash
git checkout master
git pull origin master
git checkout -b hotfix/volver-a-v2026.12.14
git revert --no-commit v2026.12.14..HEAD      # genera cambios que anulan cada commit posterior al tag
git commit -m "hotfix: volver a v2026.12.14"
git push -u origin hotfix/volver-a-v2026.12.14
# PR → master, y después merge a staging y dev
```

Si entre medias hubo merges y `git revert` da error, cancela con `git revert --abort` y usa en su lugar:

```bash
git restore --source=v2026.12.14 --staged --worktree -- .   # deja todo el código igual que en el tag
git commit -m "hotfix: volver a v2026.12.14"
```

### 4. Emergencia: desplegar el tag directamente en el servidor

```bash
git fetch --tags
git checkout v2026.12.14      # el servidor queda en esa versión exacta ("detached HEAD")
```

Es un parche **temporal** mientras arreglas `master` con la opción 2 o 3. Luego vuelve con `git checkout master && git pull origin master`.

> ❌ **No** hagas `git reset --hard v2026.12.14` + `git push --force` en `master`: reescribe la historia de producción.

> 🗄️ **El tag solo guarda código.** La base de datos (productos, pedidos, opciones de WordPress) no vuelve atrás.
> Haz un backup de MariaDB cada vez que crees un tag (`scripts_util_wp/backup_db_container.sh`) y guárdalo con el mismo nombre, por ejemplo `backup_v2026.12.14.sql.gz`.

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

*Última actualización: 2026-12-14 — adaptado para adcomputers.com.pe (dev / staging / master)*
