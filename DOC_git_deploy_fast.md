# ⚡ Deploy rápido — adcomputers.com.pe

> Chuleta para copiar y pegar. Flujo: **`dev` → PR → `staging` → PR → `master`**.
> Detalle completo en [DOC_gitWorkFlow.md](DOC_gitWorkFlow.md) y [DOC_gitPullRequestTutorial.md](DOC_gitPullRequestTutorial.md).

> ⚠️ Ya **no** se hace `git merge dev` en `master` desde la terminal (era lo que hacía la versión
> anterior de este archivo). `master` solo recibe cambios por **PR desde `staging`**.

---

## 1. Subir a `dev` (terminal)

```bash
cd /mnt/e/projects_webs_resources/adcomputers.com.pe
read -rp "Mensaje del commit: " name_commit

git checkout dev
git pull origin dev

# Antes del commit (opcional pero recomendado)
bash sonar-local.sh cov          # tests + coverage de los 2 plugins (PCOV)
npm run lint                     # ESLint

git status                       # revisa qué vas a subir
git add -A                       # o mejor: git add <rutas>
git commit -m "${name_commit}"
git push origin dev
```

## 2. `dev` → `staging` (GitHub)

1. **Pull requests → New pull request** → `base: staging` ← `compare: dev` → **Create**.
2. Espera al CI en verde (Gitleaks, ESLint, PHPUnit x2).
3. **Merge pull request → Confirm**. Esto lanza `deploy.yml` → deploy a **staging**.
4. Prueba el sitio de staging.

## 3. `staging` → `master` (GitHub)

1. **New pull request** → `base: master` ← `compare: staging` → **Create**.
2. Espera al CI y al check **SonarCloud Code Analysis** (Quality Gate).
3. **Merge** **sin** `[skip ci]` (aquí sí quieres que corra todo).
4. Si el deploy pide aprobación: **Review deployments → Approve**.

## 4. Comprobar y ensayar producción

```bash
git fetch origin
git log --oneline -1 origin/master            # el merge nuevo
git log --oneline origin/master..origin/dev   # vacío = todo llegó a master
```

Después: **Actions → 🧪 Deploy DRY-RUN (producción) → Run workflow** en la rama **`master`**
(el dry-run solo funciona en `master`), marcando *¿Ejecutar también PHPUnit + SonarCloud?*.
En el log del scan, la línea `SCM revision ID '<hash>'` debe ser el commit de `master` que
acabas de ver. Si sale un hash viejo, el run se lanzó antes del merge: vuelve a lanzarlo.

## 5. Volver a `dev` y sincronizar

```bash
git checkout dev
git pull origin dev
git merge origin/master --no-edit   # trae los merge commits de GitHub
git push origin dev
```

---

## 🎯 Llevar UN solo archivo a `master` (sin pasar todo `dev`)

Útil para un workflow o un `.properties` cuando `dev` tiene más cosas que aún no quieres publicar.

```bash
git fetch origin
git checkout -b sonar-config origin/master                 # rama que sale de master
git checkout origin/dev -- sonar-project.properties        # trae SOLO ese archivo
git status                                                 # debe salir 1 archivo
git commit -m "chore(sonar): ajustar properties [skip ci]"
git push -u origin sonar-config
```

1. PR **`base: master` ← `compare: sonar-config`**. En *Files changed* debe salir **1** archivo.
2. Al hacer merge, añade `[skip ci]` al mensaje del merge commit si no quieres que se disparen
   los workflows de `push` (GitHub no lanza ninguno si el mensaje lo contiene).
3. Lleva el mismo cambio a `dev` para no perderlo:

```bash
git checkout dev && git pull origin dev
git checkout origin/master -- sonar-project.properties
git commit -m "chore(sonar): sincronizar con master"
git push origin dev
```

---

*Actualizado: 2026-12-18 — flujo dev → staging → master con PR.*
