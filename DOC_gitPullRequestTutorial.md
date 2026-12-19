# 🔀 Pull Requests — adcomputers.com.pe

> Cómo se aprueban los cambios con Pull Requests (PR) en GitHub.
> Repo: https://github.com/cesar23/adcomputers.com.pe · Complemento de [DOC_gitWorkFlow.md](DOC_gitWorkFlow.md).

---

## ¿Para qué un PR si trabajo solo?

- 📋 Registro de cada cambio que entra a `staging` y `master`, y por qué.
- 👁️ Revisar el diff completo antes de mergear.
- 🛡️ El CI corre sobre el código **ya mezclado** (GitHub prueba un commit temporal de merge),
  y el Quality Gate de SonarCloud se calcula sobre el PR.
- 🚦 El gate de `deploy.yml` mira los checks del PR antes de desplegar.

---

## 📐 Flujo con Pull Requests

```
feature/x ──► dev ──PR──► staging ──PR──► master
                 (push)   (deploy staging)  (producción + dry-run)
```

| PR | base ← compare | Qué tiene que estar en verde | Al mergear |
|---|---|---|---|
| Normal | `staging` ← `dev` | CI: Gitleaks, ESLint, PHPUnit (x2) | `deploy.yml` despliega a staging |
| Release | `master` ← `staging` | CI + **SonarCloud Code Analysis** | Deploy a producción (cuando esté activado) y luego dry-run |
| Hotfix | `master` ← `hotfix/x` | CI + SonarCloud | Llevar el fix a `staging` y `dev` |
| Archivo suelto | `master` ← `sonar-config` (por ejemplo) | CI | Merge con `[skip ci]` si no debe desplegar |

> ⚠️ Nunca abras un PR `dev` → `master`: siempre pasa por `staging`.

---

## 🔄 Paso a paso: `dev` → `staging` → `master`

### 1. Trabajar en `dev` y subir

```bash
git checkout dev
git pull origin dev
# ... cambios ...
bash sonar-local.sh cov          # tests + coverage local
git add <rutas>
git commit -m "feat: descripción del cambio"
git push origin dev
```

### 2. Abrir el PR `dev` → `staging`

**Pull requests → New pull request**

```
base:    staging   ← DESTINO
compare: dev       ← ORIGEN
```

> 💡 El banner amarillo *"dev had recent pushes — Compare & pull request"* es un atajo. Si no aparece
> (por ejemplo cuando `dev` está *ahead* y *behind* a la vez), usa **New pull request**.

Título tipo `release: staging 2026-12-18` y la plantilla de abajo.

### 3. Revisar *Files changed*

- Solo los archivos que esperabas (en un PR de archivo suelto: **1** archivo).
- Nada sensible: `wp-config*.php`, `.env*`, `*.sql`, backups, logs, `vendor/`, `coverage/`.
- Si algo falla: corriges en `dev`, haces push y el PR se actualiza solo.

### 4. Esperar los checks y mergear

- CI en verde → **Merge pull request → Confirm merge** (tipo *Merge commit*).
- ⚠️ No pulses **Delete branch**: `dev` y `staging` son permanentes.

### 5. PR `staging` → `master`

Igual que el 2, con `base: master` ← `compare: staging`. Espera además el check
**SonarCloud Code Analysis** y mergea **sin** `[skip ci]`. Si el deploy pide aprobación:
**Review deployments → Approve**.

### 6. Comprobar y sincronizar

```bash
git fetch origin
git log --oneline -1 origin/master              # el merge commit nuevo
git log --oneline origin/master..origin/dev     # vacío = todo llegó

git checkout dev
git pull origin dev
git merge origin/master -m "chore: sync dev con master"
git push origin dev
```

Después lanza el dry-run en `master` y comprueba en el log que `SCM revision ID` sea ese commit
(ver [DOC_SonarCloud_en_local.md](DOC_SonarCloud_en_local.md)).

---

## ⚠️ "X commits ahead and X commits behind"

`dev` tiene cambios nuevos **y** le faltan los merge commits que GitHub creó al cerrar PRs.

```bash
git checkout dev
git merge origin/master -m "chore: sync dev con master"
git push origin dev
```

Hazlo siempre justo después de cada merge a `master`.

> 💡 Si `git merge` abre Vim, sal con `:wq` + Enter. Para evitarlo usa `-m` o `--no-edit`.

---

## ⏭️ `[skip ci]` en el mensaje del merge

GitHub no lanza ningún workflow de `push` si el mensaje del commit contiene `[skip ci]`.
Al pulsar **Merge pull request**, edita el mensaje: `Merge PR #21 sonar-config [skip ci]`.

- ✅ Para PRs de archivo suelto (un workflow, `sonar-project.properties`) que no deben desplegar.
- ❌ Nunca en el PR `staging` → `master` normal: ahí sí quieres CI, Sonar y deploy.

---

## 🆘 Hotfix urgente

```bash
git checkout master && git pull origin master
git checkout -b hotfix/descripcion-breve
git add <rutas> && git commit -m "hotfix: descripción"
git push -u origin hotfix/descripcion-breve
# PR: base master ← compare hotfix/descripcion-breve → CI + Sonar → Merge

# Llevar el fix a staging y dev (o PR hotfix → staging)
git checkout staging && git pull origin staging && git merge hotfix/descripcion-breve --no-edit && git push origin staging
git checkout dev && git pull origin dev && git merge hotfix/descripcion-breve --no-edit && git push origin dev

git branch -d hotfix/descripcion-breve
git push origin --delete hotfix/descripcion-breve
```

---

## 🔀 Tipos de merge

| Tipo | Qué hace | Uso aquí |
|---|---|---|
| **Merge commit** | Commit de merge, conserva todo el historial | ✅ Recomendado (`dev → staging → master`) |
| **Squash and merge** | Aplasta todo en un commit | Ramas `feature/*` con commits de prueba |
| **Rebase and merge** | Historial lineal, sin merge commit | No usar en `staging`/`master` |

---

## ⚠️ Protección de ramas en repo privado (cuenta free)

> *"Your rules won't be enforced on this private repository until you move to a GitHub Team..."*

Las reglas no se aplican. Se usa **disciplina manual**: `master` y `staging` solo por PR.

---

## 📝 Plantilla de descripción de PR

Se puede guardar en `.github/pull_request_template.md` para que GitHub la cargue sola.

```markdown
## ¿Qué incluye este PR?
- 

## Tipo de cambio
- [ ] feat · [ ] fix · [ ] chore · [ ] style · [ ] refactor · [ ] test · [ ] ci · [ ] docs · [ ] hotfix

## ¿Cómo probarlo?
1. 

## Checklist antes de mergear
- [ ] `bash sonar-local.sh cov` en verde (tests de los 2 plugins)
- [ ] `npm run lint` sin errores nuevos
- [ ] Si toqué workflows: `actionlint` sin errores
- [ ] Sin archivos sensibles (.env, wp-config.php, *.sql)
- [ ] Código nuevo con tests (el gate pide ≥ 80 % de coverage en código nuevo)

## Notas
```

---

## 📌 PRs recientes del proyecto

| PR | Ramas | Contenido |
|---|---|---|
| #19 | `dev → staging` | fix: correcciones Sonar (currencies admin, script local) |
| #20 | `staging → master` | Release de #19 (`master` = `8c4b7f6`) |

El historial completo está en GitHub → **Pull requests → Closed**.

---

*Actualizado: 2026-12-18 — adcomputers.com.pe, flujo dev → staging → master.*
