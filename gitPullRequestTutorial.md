# 🔀 Pull Requests — Flujo de aprobación de cambios

> **Guía de referencia** para el flujo de trabajo con Pull Requests (PR) en GitHub.  
> Proyecto: navdyelstore.it — complemento de `GIT_WORKFLOW.md`.

---

## ¿Qué es un Pull Request y para qué sirve?

Un Pull Request es una solicitud formal para fusionar cambios de una rama a otra.  
Aunque trabajes solo, usar PRs te da ventajas reales:

- 📋 **Registro visual** de cada cambio que entró a `master` y por qué
- 👁️ **Revisión antes de mergear** — puedes revisar el diff completo en GitHub
- 🔁 **Historial limpio** — cada merge queda documentado con título y descripción
- 🤝 **Preparado para colaborar** — si en el futuro entra alguien más, el flujo ya está

---

## 📐 Flujo con Pull Requests

```
feature/x ──► dev ──────────────────────────────► master
                │                                     ↑
                │   1. push a dev                     │
                │   2. abrir PR: dev → master ────────┘
                │   3. revisar diff en GitHub
                │   4. aprobar y mergear PR
                │   5. eliminar rama feature (opcional)
```

---

## 🔄 Flujo completo paso a paso

### Escenario A — Mergear `dev` en `master` via PR

Este es el flujo principal. Lo usas cada vez que `dev` está estable y quieres llevar cambios a producción.

#### Paso 1 — Trabajar en `dev` y subir cambios

```bash
git checkout dev
git pull origin dev

# ... haces tus modificaciones o correcciones ...

git add .
git commit -m "feat: descripción del cambio"
git push origin dev
```

#### Paso 2 — Abrir el Pull Request en GitHub

Ve a tu repo: `github.com/cesar23/navdyelstore.it`

**Opción A — Banner automático** (aparece los primeros minutos tras un push reciente):
> GitHub muestra un banner amarillo **"dev had recent pushes — Compare & pull request"**  
> → Haz clic directamente ahí si aparece.

**Opción B — Manual** (la más fiable, úsala siempre que no aparezca el banner):
1. Clic en la pestaña **"Pull requests"** del menú superior
2. Clic en **"New pull request"**
3. Configura las ramas:

```
base:    master   ← rama DESTINO (donde van los cambios)
compare: dev      ← rama ORIGEN (de donde vienen los cambios)
```

> 💡 **El banner es solo un atajo.** No siempre aparece — especialmente si `dev` tiene
> commits mezclados (ahead + behind master al mismo tiempo). Usa siempre la Opción B en ese caso.

4. Rellena el formulario:

```
Título:       feat: descripción general de los cambios
              (ej: "feat: mejoras en plugin solu-currencies y CSS checkout")

Descripción:  ## ¿Qué incluye este PR?
              - Corrección de índices en solu-currencies-exchange-rate
              - Ajuste responsive en finalizar-compra.css
              - Actualización de docker-compose.yml

              ## ¿Cómo probarlo?
              - Levantar entorno local con docker compose up -d
              - Ir a /finalizar-compra y verificar vista móvil

              ## Notas
              - Sin cambios en base de datos
```

5. Haz clic en **"Create pull request"**

#### Paso 3 — Revisar el diff en GitHub

Antes de mergear revisa en la pestaña **"Files changed"**:

- Solo están los ficheros que cambiaste (sin sorpresas)
- No aparecen ficheros sensibles (`wp-config.php`, `.env`, logs)
- Los cambios tienen sentido con el título del PR

Si algo no está bien → vuelves a `dev` en local, corriges y haces push — el PR se actualiza solo:

```bash
git checkout dev
# ... corriges ...
git add .
git commit -m "fix: corregir X antes del merge"
git push origin dev
# El PR en GitHub se actualiza automáticamente ✅
```

#### Paso 4 — Mergear el PR en GitHub

En la página del PR, al final verás el botón verde:

1. Haz clic en **"Merge pull request"**
2. Haz clic en **"Confirm merge"**

> ⚠️ **No hagas clic en "Delete branch"** cuando GitHub lo sugiera.  
> `dev` es tu rama permanente de desarrollo — nunca se borra.

#### Paso 5 — Sincronizar master y dev en local

```bash
# 1. Traer el merge commit a master local
git checkout master
git pull origin master

# 2. Volver a dev y sincronizarla con master
#    (necesario porque el merge commit de GitHub queda un paso adelante)
git checkout dev
git merge master -m "chore: sync dev con master"
git push origin dev
```

> 💡 **¿Por qué `git merge master` abre Vim?**  
> Git pide confirmar el mensaje del merge commit. Para salir escribe `:wq` + Enter.  
> Para evitarlo usa siempre el flag `-m` como en el comando de arriba.

#### Cómo debe quedar el log después del ciclo completo

```bash
git log --oneline --graph --all
```

```
*   a63d52e (HEAD -> dev, origin/dev, origin/master, master) Merge pull request #2
|\
| * 5f12a72 feat: tu cambio
|/
* d0a9e6c commit anterior
```

Cuando `HEAD -> dev`, `origin/dev`, `origin/master` y `master` apuntan al mismo commit → ramas alineadas y listas para el siguiente ciclo. ✅

---

## ⚠️ Problema: "X commits ahead and X commits behind master"

Si GitHub muestra este mensaje en la rama `dev`:

> *"This branch is 1 commit ahead of and 1 commit behind master"*

Significa que `dev` tiene cambios nuevos **y** le falta el merge commit que GitHub generó al cerrar el PR. El banner de "Compare & pull request" **no aparecerá** en este estado.

**Solución — sincronizar dev con master primero:**

```bash
git checkout dev
git merge master      # trae el merge commit de master a dev
git push origin dev   # sube la sincronización a GitHub
```

Después del push, `dev` quedará solo "ahead" de master (sin el "behind") y podrás abrir el PR normalmente desde **Pull requests → New pull request**.

**Para evitar este problema en el futuro**, siempre sincroniza `dev` justo después de cada merge:

```bash
# ✅ Orden correcto después de cerrar un PR
git checkout master
git pull origin master   # 1. actualizar master local
git checkout dev
git merge master         # 2. sincronizar dev con el merge commit
git push origin dev      # 3. subir a GitHub
# Ahora sí: empezar a trabajar en dev
```

---

## ⚠️ Branch protection en repos privados (cuenta free)

GitHub muestra este aviso al configurar reglas de protección de ramas:

> *"Your rules won't be enforced on this private repository until you move to a GitHub Team or Enterprise organization account."*

Esto significa que las **classic branch protection rules NO se aplican** en repos privados con cuenta gratuita. Los **Branch Rulesets** tampoco funcionan en este caso.

**Alternativas reales para cuenta free + repo privado:**

| Opción | Descripción |
|--------|-------------|
| **Disciplina manual** | Nunca hacer push directo a `master` — solo via merge desde `dev` |
| **Hacer el repo público** | Las reglas sí se aplican en repos públicos con cuenta free |
| **GitHub Team** | Cuenta de organización de pago — activa todas las protecciones |

Para este proyecto se usa **disciplina manual**: `master` solo se toca a través de Pull Requests, nunca con commits directos.

---



| Tipo | Qué hace | Cuándo usarlo |
|------|----------|---------------|
| **Merge commit** | Crea un commit de merge, mantiene todo el historial | ✅ Recomendado para `dev → master` |
| **Squash and merge** | Aplasta todos los commits en uno solo | Útil si `dev` tiene commits "sucios" o de prueba |
| **Rebase and merge** | Reescribe el historial linealmente, sin commit de merge | Para mantener historial muy limpio (avanzado) |

> **Recomendación para este proyecto:** usa **Merge commit** — es el más seguro y deja trazabilidad completa.

---

## 🌿 Escenario B — PR de `feature/` a `dev`

Para funcionalidades grandes que desarrollas en una rama aparte.

```bash
# 1. Crear y trabajar en la feature
git checkout dev
git checkout -b feature/nuevo-plugin-solu
# ... trabajas, haces commits ...
git push origin feature/nuevo-plugin-solu

# 2. Abrir PR en GitHub
#    base:    dev
#    compare: feature/nuevo-plugin-solu

# 3. Revisar, aprobar y mergear en GitHub

# 4. Actualizar dev local y limpiar
git checkout dev
git pull origin dev
git branch -d feature/nuevo-plugin-solu
git push origin --delete feature/nuevo-plugin-solu
```

---

## 🆘 Escenario C — Hotfix urgente via PR

Para bugs críticos en producción que no pueden esperar.

```bash
# 1. Crear hotfix desde master (no desde dev)
git checkout master
git pull origin master
git checkout -b hotfix/fix-critico-wp-config

# 2. Arreglar el bug
git add .
git commit -m "hotfix: descripción del fix crítico"
git push origin hotfix/fix-critico-wp-config

# 3. Abrir PR en GitHub
#    base:    master
#    compare: hotfix/fix-critico-wp-config
#    → Revisar, aprobar y mergear

# 4. Llevar el fix también a dev (importante, no olvidar)
git checkout dev
git merge master
git push origin dev

# 5. Limpiar la rama hotfix
git branch -d hotfix/fix-critico-wp-config
git push origin --delete hotfix/fix-critico-wp-config
```

---

## 📝 Plantilla de descripción de PR

Copia esto como punto de partida cada vez que abras un PR:

```markdown
## ¿Qué incluye este PR?
- 

## Tipo de cambio
- [ ] feat — nueva funcionalidad
- [ ] fix — corrección de bug
- [ ] chore — mantenimiento / configuración
- [ ] style — cambios de estilos CSS/UI
- [ ] refactor — refactorización de código
- [ ] hotfix — fix urgente en producción
- [ ] docs — documentación

## ¿Cómo probarlo?
1. 
2. 

## Checklist antes de mergear
- [ ] Probado en entorno local con Docker
- [ ] No hay ficheros sensibles incluidos (.env, wp-config.php)
- [ ] El .gitignore está correcto
- [ ] Los commits siguen la convención (feat:, fix:, etc.)

## Notas / Contexto adicional

```

---

## 🔍 Revisar un PR antes de mergear — qué mirar

### En la pestaña "Files changed"

```
✅ Revisar que no aparezcan:
   - wp-config.php
   - .env.development o cualquier .env real
   - Contraseñas o tokens hardcodeados
   - Ficheros de cache o logs

✅ Verificar que los cambios tienen sentido:
   - Solo se modificó lo que se indica en el título
   - No hay cambios accidentales en otros ficheros
   - Los ficheros nuevos están en el lugar correcto
```

### Líneas rojas y verdes

```diff
- línea eliminada (rojo)
+ línea añadida (verde)
  línea sin cambios (gris)
```

---

## ⚙️ Configurar plantilla de PR automática en GitHub

Puedes hacer que GitHub cargue la plantilla de descripción automáticamente en cada PR.

```bash
# 1. Crear el directorio y fichero en tu repo local
mkdir -p .github
```

Crear el fichero `.github/pull_request_template.md` con este contenido:

```markdown
## ¿Qué incluye este PR?
- 

## Tipo de cambio
- [ ] feat — nueva funcionalidad
- [ ] fix — corrección de bug
- [ ] chore — mantenimiento / configuración
- [ ] style — cambios de estilos CSS/UI
- [ ] refactor — refactorización de código
- [ ] hotfix — fix urgente en producción
- [ ] docs — documentación

## ¿Cómo probarlo?
1. 
2. 

## Checklist antes de mergear
- [ ] Probado en entorno local con Docker
- [ ] No hay ficheros sensibles incluidos (.env, wp-config.php)
- [ ] El .gitignore está correcto
- [ ] Los commits siguen la convención (feat:, fix:, etc.)

## Notas / Contexto adicional

```

```bash
# 2. Commitear y subir
git add .github/pull_request_template.md
git commit -m "chore: añadir plantilla de Pull Request"
git push origin dev
```

A partir de ahora, cada PR que abras en GitHub cargará esta plantilla automáticamente.

---

## 📊 Resumen visual de los 3 flujos

```
FLUJO NORMAL (desarrollo → producción)
──────────────────────────────────────
dev  ──push──► GitHub  ──PR──► master
                           (revisar + mergear)


FLUJO FEATURE (funcionalidad grande)
──────────────────────────────────────
feature/x ──push──► GitHub  ──PR──► dev  ──PR──► master


FLUJO HOTFIX (emergencia en producción)
──────────────────────────────────────
master ──► hotfix/x ──push──► GitHub  ──PR──► master
                                               │
                                               └──► dev (sync)
```

---

## 📌 Historial de PRs del proyecto

| PR | Título | Ramas | Fecha | Notas |
|----|--------|-------|-------|-------|
| #1 | se agrego gitflow | `dev → master` | 2026-04-04 | Setup inicial + documentación gitflow |
| #2 | se agrego tutorial | `dev → master` | 2026-04-04 | Tutoriales GIT_WORKFLOW y GIT_PULL_REQUESTS |

---

## 🔗 Referencias relacionadas

- [`GIT_WORKFLOW.md`](./GIT_WORKFLOW.md) — flujo de trabajo general y comandos diarios
- [GitHub Docs — About pull requests](https://docs.github.com/en/pull-requests)

---

*Última actualización: 2026-04-04 — generado para navdyelstore.it*
::: modificado 2026-04-07