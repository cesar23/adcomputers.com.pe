# 🌿 Git Workflow — navdyelstore.it

> **Guía de referencia** para el flujo de trabajo Git con ramas `master` y `dev`.  
> Proyecto: WordPress dockerizado con OpenLiteSpeed + MariaDB.

---

## 📐 Estructura de ramas

```
master  ──────────────────────────────────────►  PRODUCCIÓN 🔒
          ↑              ↑              ↑
         PR            PR             PR
          │              │              │
dev  ─────┼──────────────┼──────────────┼──────►  DESARROLLO 🔧
          │              │
     feature/x      feature/y          (ramas temporales, opcionales)
```

| Rama | Propósito | Push directo | Deploy |
|------|-----------|:---:|:---:|
| `master` | Código estable / producción | ❌ Solo via merge | ✅ Producción |
| `dev` | Desarrollo activo | ✅ Sí | 🧪 Local/staging |
| `feature/*` | Funcionalidades puntuales | ✅ Sí | ❌ |

---

## 🚀 Setup inicial (solo una vez)

### 1. Verificar ficheros sensibles NO trackeados

```bash
# Comprobar si hay ficheros sensibles en el índice de git
git ls-files www/html/public_html/wp-config.php
git ls-files .env.development

# Si devuelven algo → sacarlos del tracking SIN borrarlos del disco
git rm --cached www/html/public_html/wp-config.php
git rm --cached .env.development

# Confirmar la limpieza
git add .gitignore
git commit -m "chore: fix gitignore - remove sensitive files from tracking"
```

### 2. Asegurarse de estar en `master`

```bash
# Ver rama actual
git branch

# Si se llama 'main', renombrar a 'master'
git branch -m main master
```

### 3. Conectar con GitHub

```bash
# Agregar el remote (sustituir con tu URL real)
git remote add origin https://github.com/cesar23/navdyelstore.it.git

# Verificar
git remote -v
```

### 4. Subir `master` como rama principal

```bash
git push -u origin master
```

> ⚙️ En GitHub → **Settings → General → Default branch** → confirmar que es `master`.

### 5. Crear y subir `dev`

```bash
git checkout -b dev
git push -u origin dev
```

---

## 🔄 Flujo de trabajo diario

### Desarrollo normal (en `dev`)

```bash
# 1. Asegurarte de estar en dev y actualizada
git checkout dev
git pull origin dev

# 2. Trabajar... editar ficheros...

# 3. Ver qué cambió
git status
git diff

# 4. Añadir y commitear
git add .
git commit -m "feat: descripción del cambio"

# 5. Subir a GitHub
git push origin dev
```

### Pasar cambios a producción (`dev` → `master`)

```bash
# 1. Asegurarte de que dev está actualizada y estable
git checkout dev
git pull origin dev

# 2. Cambiar a master y actualizarla
git checkout master
git pull origin master

# 3. Mergear dev en master
# git merge dev
git merge dev --no-edit

# 4. Subir master a GitHub
git push origin master
```

> ✅ **Regla de oro:** nunca hagas commits directamente en `master`.  
> `master` solo se actualiza via merge desde `dev`.

---

## 🌿 Ramas `feature/` (para cambios grandes o experimentales)

Úsalas cuando vayas a desarrollar algo que pueda romper cosas o tarde varios días.

```bash
# 1. Crear feature desde dev (nunca desde master)
git checkout dev
git checkout -b feature/nombre-descriptivo

# Ejemplos de nombres:
# feature/nuevo-plugin-solu
# feature/actualizar-flatsome-child
# feature/api-rest-sync-mejoras

# 2. Trabajar y commitear normalmente
git add .
git commit -m "feat: descripción"
git push origin feature/nombre-descriptivo

# 3. Cuando está lista → mergear de vuelta a dev
git checkout dev
git merge feature/nombre-descriptivo

# 4. Borrar la rama feature (ya no se necesita)
git branch -d feature/nombre-descriptivo           # local
git push origin --delete feature/nombre-descriptivo  # remota
```

---

## 📝 Convención de commits

Usa prefijos para mantener el historial limpio y legible:

| Prefijo | Cuándo usarlo | Ejemplo |
|---------|--------------|---------|
| `feat:` | Nueva funcionalidad | `feat: añadir plugin solu-product-logs` |
| `fix:` | Corrección de bug | `fix: corregir query en solu-currencies` |
| `chore:` | Mantenimiento / config | `chore: actualizar docker-compose.yml` |
| `style:` | CSS / estilos visuales | `style: ajustar front-end.css checkout` |
| `refactor:` | Refactorizar código | `refactor: limpiar funciones en gestor.js` |
| `docs:` | Documentación | `docs: actualizar GIT_WORKFLOW.md` |
| `hotfix:` | Fix urgente en producción | `hotfix: corregir error crítico en wp-config` |

### Ejemplo de historial limpio

```
feat: integrar tipo de cambio en solu-currencies-exchange-rate
fix: corregir índices en tabla wp_options
chore: actualizar php.ini para producción
style: responsive finalizar-compra.css mobile
docs: añadir instrucciones de instalación
```

---

## 🆘 Comandos de emergencia

### Deshacer el último commit (sin perder cambios)

```bash
git reset --soft HEAD~1
# Los cambios quedan en staging, listos para re-commitear
```

### Descartar todos los cambios locales no commiteados

```bash
git checkout -- .
# ⚠️ IRREVERSIBLE — úsalo con cuidado
```

### Ver historial visual de ramas

```bash
git log --oneline --graph --all
```

### Traer cambios de `master` a `dev` (sincronizar)

```bash
git checkout dev
git merge master
git push origin dev
```

### Hotfix urgente en producción

```bash
# Si hay un bug crítico en master que no puede esperar a dev
git checkout master
git checkout -b hotfix/descripcion-breve

# Arreglar el bug...
git commit -m "hotfix: descripción del fix crítico"

# Mergear en master
git checkout master
git merge hotfix/descripcion-breve
git push origin master

# Mergear también en dev para no perder el fix
git checkout dev
git merge hotfix/descripcion-breve
git push origin dev

# Borrar la rama hotfix
git branch -d hotfix/descripcion-breve
git push origin --delete hotfix/descripcion-breve
```

---

## 📁 Qué está (y no está) en el repositorio

### ✅ Trackeado en Git

- `.docker/` — toda la configuración Docker (litespeed, mariadb, php, nginx...)
- `docker-compose.yml`, `docker_manager.sh`, `start_all.sh`, `stop_all.sh`
- `www/html/public_html/soluciones-tools/` — assets CSS/JS propios
- `www/html/public_html/wp-config.dev.php` y `wp-config.prod.php`
- `wp-content/plugins/solu-*` — los 4 plugins propios
- `wp-content/themes/flatsome-child/` y `flatsome/`
- `scripts_util_wp/` — scripts de instalación, restore, cron, SSL
- `.env.example` — plantilla de variables de entorno

### ❌ Excluido de Git (no se sube)

- `wp-config.php` — configuración real con credenciales
- `.env.development` / `.env.*` — variables de entorno reales
- `wp-admin/`, `wp-includes/` — core de WordPress (se instala aparte)
- `wp-content/uploads/` — media subida por usuarios
- `wp-content/cache/`, `wp-content/litespeed/` — caché generada
- `wp-content/plugins/*` — plugins de terceros (excepto los `solu-*`)
- `data/` — volúmenes generados por Docker
- `*.log` — ficheros de log

---

## ⚙️ Referencia rápida

```bash
# Ver estado actual
git status

# Ver en qué rama estoy
git branch

# Ver todas las ramas (locales y remotas)
git branch -a

# Ver historial
git log --oneline -10

# Cambiar de rama
git checkout <nombre-rama>

# Actualizar rama desde GitHub
git pull origin <nombre-rama>

# Ver diferencias antes de commitear
git diff
git diff --staged   # lo que ya está en staging
```

---

*Última actualización: 2026-04-04 — generado para navdyelstore.it*

actualizado v 004