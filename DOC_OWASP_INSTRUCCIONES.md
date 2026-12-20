# OWASP Dependency-Check + OWASP ZAP en el CI/CD de adcomputers.com.pe

## Dónde va cada cosa

```
rama de trabajo → dev ──PR──► staging ──PR──► master
                   │            │               │
CI (ci.yml)        ✔            ✔ gate          ✔ gate      Gitleaks, ESLint, PHPUnit, Sonar
OWASP DC           ✔ aviso      ✔ gate          ✔ gate      security.yml  (ANTES del deploy)
                                │               │
                       🚀 deploy.yml      🚀 deploy.yml
                                │               │
                       🕷️ ZAP staging     🕷️ ZAP producción  dast.yml (DESPUÉS del deploy)
```

- **security.yml (Dependency-Check)** corre en los PR hacia dev, staging y master, en push a dev,
  los lunes 02:00 UTC contra master y a mano. El gate de `deploy.yml` ahora exige
  `CI|OWASP Dependency-Check`, así que un CVE con CVSS ≥ 7 frena el deploy.
- **dast.yml (ZAP baseline, pasivo)** corre al terminar bien cada deploy: staging escanea
  `https://staging.adcomputers.com.pe/` y master `https://adcomputers.com.pe/`. Además los
  miércoles 03:00 UTC contra producción y a mano (eliges el entorno). No bloquea el deploy:
  abre/actualiza un Issue por entorno.

## Archivos (cópialos en la raíz del repo, en la rama `dev`)

| Archivo | Qué cambia |
|---|---|
| `.github/workflows/security.yml` | Activado (antes apuntaba a la rama `otro`). Solo analiza las carpetas que se despliegan. `--composerSkipDev` (PHPUnit no va al hosting). Quitadas las comillas de `--suppression` (la acción las pasaba literales). Proyecto `adcomputers.com.pe`. |
| `.github/workflows/dast.yml` | Activado tras `🚀 Deploy WordPress` en staging y master. Dominio adcomputers. Secret `CF_SCAN_TOKEN` (el del smoke test). User-agent propio por la regla 2. Verificación previa de Cloudflare. Acción `v0.15.0`. Lee `.zap/rules.tsv`. |
| `.github/workflows/deploy.yml` | Tu versión actual con un solo cambio: `REQUIRED_WORKFLOWS: "CI\|OWASP Dependency-Check"`. |
| `dependency-check-suppressions.xml` | Nuevo, vacío. Tiene que existir o Dependency-Check falla. |
| `.zap/rules.tsv` | Nuevo, solo comentarios. Aquí aceptas alertas de ZAP. |

## Antes del primer merge

1. **Secrets de repositorio** (Settings → Secrets and variables → Actions → *Repository secrets*):
  - `OWASP_DEPENDECY_CHECK_API`: clave de https://nvd.nist.gov/developers/request-an-api-key
  - `CLOUDFLARE_SCAN_TOKEN`: el mismo valor que ya usa el smoke test y la regla 5 de Cloudflare.
    Si hoy solo está dentro de los Environments staging/production, crea una copia de
    repositorio: ZAP no usa `environment:` (production pediría aprobación cada vez).
2. **Primer escaneo de dependencias a mano**: sube los archivos a `dev`, luego
   Actions → OWASP Dependency-Check → Run workflow (rama dev). Si sale rojo, revisa el
   reporte antes de abrir el PR a staging, porque ahora el gate lo exige.
3. **ZAP**: `workflow_run` solo se activa cuando `dast.yml` está en la rama por defecto del
   repo. Hasta que llegue a master, lánzalo a mano: Actions → DAST (OWASP ZAP) → Run workflow
   → staging.

## Si quieres que OWASP no frene el deploy (solo avisar)

Vuelve a poner `REQUIRED_WORKFLOWS: "CI"` en deploy.yml.

## zap.yaml (escaneo local, fuera del CI)

`zap.yaml` no va en GitHub Actions: es el plan para escanear tu Docker local. Reemplaza el de la
raíz del repo (apuntaba a `navdyelstore.local`). `zap-full.yaml` es la versión activa (ataques),
solo para local. Cómo ejecutarlos está en la cabecera de cada archivo. Añade `zap-reports/` a `.gitignore`.
