# Tutorial: Git Revert — Regresar a `deploy-v3` en producción

---

## Situación actual

```
master (producción)
│
├── eb9d3f3  ← HEAD actual  →  Merge branch 'dev'  (deploy-5)  ← tiene el error
├── 7d550ed                 →  Merge branch 'dev'  (deploy-v4)
├── 60d97a7                 →  Merge branch 'dev'  (deploy-v3) ← AQUÍ queremos llegar
│
dev
├── 0ba227f  deploy-5
├── 1bc0cb3  deploy-v4
└── 160c044  deploy-v3      ← estado correcto
```

Para regresar al estado de `deploy-v3` hay que **revertir los 2 últimos merges** de master
(`deploy-5` y `deploy-v4`) en ese orden — del más reciente al más antiguo.

> ⚠️ **`git revert` no borra historial.**
> Crea commits nuevos que deshacen los cambios. Es el método seguro para producción.

---

## PASO 1 — Asegúrate de estar en master y actualizado

```bash
git checkout master
git pull origin master

# Verificar que el HEAD es el correcto
git log --oneline -5
# debe mostrar:
# eb9d3f3 (HEAD -> master, origin/master) Merge branch 'dev'   ← deploy-5
# 7d550ed Merge branch 'dev'                                    ← deploy-v4
# 60d97a7 Merge branch 'dev'                                    ← deploy-v3
```

---

## PASO 2 — Revertir el merge de `deploy-5` (el más reciente)

Los merges necesitan el flag `-m 1` para indicar que conservamos la línea de `master`
(parent 1) y descartamos lo que vino de `dev` (parent 2).

```bash
git revert -m 1 eb9d3f38eb0ae01483f51e94c30c0efa22e6faaf
```

Git abrirá el editor para el mensaje del commit. Puedes dejarlo como está o escribir:

```
Revert "Merge branch 'dev'" (deploy-5) — rollback por error en producción
```

Guarda y cierra el editor (`Ctrl+X` en nano, `:wq` en vim).

```bash
# Verificar que el revert se creó
git log --oneline -3
# debe mostrar:
# xxxxxxx (HEAD -> master) Revert "Merge branch 'dev'"   ← nuevo commit
# eb9d3f3 Merge branch 'dev'   (deploy-5)
# 7d550ed Merge branch 'dev'   (deploy-v4)
```

---

## PASO 3 — Revertir el merge de `deploy-v4`

```bash
git revert -m 1 7d550ed1ab2bd9f2943768c2af289679088474a3
```

Mismo proceso: guarda el mensaje del commit.

```bash
# Verificar el estado final
git log --oneline -5
# debe mostrar:
# xxxxxxx (HEAD -> master) Revert "Merge branch 'dev'"   ← revert deploy-v4
# xxxxxxx Revert "Merge branch 'dev'"                    ← revert deploy-5
# eb9d3f3 Merge branch 'dev'   (deploy-5)
# 7d550ed Merge branch 'dev'   (deploy-v4)
# 60d97a7 Merge branch 'dev'   (deploy-v3)  ← estado al que volvemos
```

---

## PASO 4 — Push a master → dispara el deploy automáticamente

```bash
git push origin master
```

Esto dispara el GitHub Action automáticamente.
En 2-3 minutos producción estará en el estado de `deploy-v3`.

---

## PASO 5 — Verificar en GitHub Actions

1. Ir a tu repo → pestaña **Actions**
2. Ver que el workflow **🚀 Deploy WordPress a VPS** se disparó
3. Confirmar que todos los pasos pasaron ✅

---

## PASO 6 — Verificar en el sitio

```bash
# Conectarte al servidor y confirmar los archivos
ssh -i ~/.ssh/navdyelstore_deploy navdy7374@162.0.238.212 \
  "stat -c '%Y %n' /home/navdyelstore.it/public_html/wp-content/themes/flatsome-child/functions.php"

# La fecha de modificación debe coincidir con deploy-v3
```

---

## ¿Qué pasa con la rama `dev`?

**Nada.** `dev` no se toca. El revert solo afecta a `master`.

```
master  →  revertido a deploy-v3  ✅
dev     →  sigue en deploy-5      (intacto)
```

Cuando corrijas el error en `dev`, haces un nuevo merge a `master` normalmente
y el deploy vuelve a dispararse con el código corregido.

---

## Flujo completo resumido

```bash
# 1. Posicionarse en master
git checkout master
git pull origin master

# 2. Revertir deploy-5 (el más reciente primero)
git revert -m 1 eb9d3f38eb0ae01483f51e94c30c0efa22e6faaf

# 3. Revertir deploy-v4
git revert -m 1 7d550ed1ab2bd9f2943768c2af289679088474a3

# 4. Push → dispara el deploy automáticamente
git push origin master
```

---

## Referencia rápida de commits

| Commit | Descripción | Acción |
|---|---|---|
| `eb9d3f3` | Merge deploy-5 — tiene el error | ← revertir primero |
| `7d550ed` | Merge deploy-v4 | ← revertir segundo |
| `60d97a7` | Merge deploy-v3 — estado correcto | ← destino final |
| `160c044` | deploy-v3 (en dev) | referencia |