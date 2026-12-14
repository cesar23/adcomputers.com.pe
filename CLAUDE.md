# CLAUDE.md — adcomputers.com.pe

Sitio WordPress + WooCommerce de ADComputers (tema Flatsome), dockerizado con
OpenLiteSpeed + MariaDB + phpMyAdmin. Repo: github.com/cesar23/adcomputers.com.pe.
Se trabaja desde WSL (Ubuntu) en `/mnt/e/projects_webs_resources/adcomputers.com.pe`.

Responde siempre en español.

## Qué código es nuestro (el único que se edita)

Raíz web: `www/html/public_html/`

| Ruta | Qué es |
|---|---|
| `wp-content/plugins/solu-admin-utils/` | Utilidades de admin (StringUtils, DateUtils, LogUtils, AdminNotices) |
| `wp-content/plugins/solu-currencies-exchange-rate/` | Tipo de cambio / precios en moneda |
| `wp-content/plugins/solu-generate-html/` | Generador de HTML |
| `wp-content/plugins/solu-product-log-history/` | Historial de cambios de productos |
| `wp-content/themes/flatsome-child/` | Tema hijo de Flatsome |
| `soluciones-tools/` | Herramientas propias |

**Todo lo demás es de terceros y NO se modifica**: núcleo de WordPress
(`wp-admin/`, `wp-includes/`, `wp-*.php`), el tema padre `themes/flatsome/`,
WooCommerce y el resto de plugins (`akismet`, `wordfence`, `litespeed-cache`,
`seo-by-rank-math`, etc.). Si un cambio parece requerir tocar código de terceros,
hazlo con hooks/filtros desde un plugin `solu-*` o desde `flatsome-child`, o pregunta.

Tampoco se editan: `vendor/`, `node_modules/`, `coverage/`, `.phpunit.cache/`,
`*.min.js`, `backups/`, `data/`, `Resources/`.

## Comandos

### Lint JS (desde la raíz del repo)
```bash
npm ci              # .npmrc tiene bin-links=false porque /mnt/e no admite symlinks
npm run lint        # ESLint 9, flat config en eslint.config.mjs
npm run lint:fix
```
Las rutas que se revisan están en `MIS_RUTAS` de `eslint.config.mjs`. Si añades
una carpeta propia con JS, agrégala ahí. Reglas: `js.configs.recommended` + `no-var`.

### Tests PHP (por plugin)
PHPUnit 11 + Brain Monkey + Mockery. No cargan WordPress: las funciones de WP
se simulan con Brain Monkey (`tests/bootstrap.php`, `tests/Unit/TestCase.php`).
```bash
cd www/html/public_html/wp-content/plugins/<plugin>
export COMPOSER_VENDOR_DIR=~/.vendors/<plugin>   # vendor fuera de /mnt/e (local)
composer install
composer test            # rápido, sin coverage
composer test-coverage   # coverage/clover.xml + coverage/html (usa PCOV)
```
- En local el vendor vive en `~/.vendors/<plugin>`; en CI se usa `vendor/` normal.
  No cambies `config.vendor-dir` en `composer.json`.
- Coverage con **PCOV**. No uses ni reinstales Xdebug: rompía los tests que esperan
  `DateMalformedStringException`.
- `coverage/clover.xml` es lo que lee SonarCloud (`sonar-project.properties`).

### Docker (entorno local)
```bash
docker compose --env-file .env.development up -d
docker compose logs -f
```

## Estilo
- `.editorconfig`: PHP/JS/CSS con tabs; YAML/JSON/MD con 2 espacios; LF; UTF-8.
- PHP 8.3. Prefijo `solu_` en funciones globales y `function_exists()` como guarda.
- Seguridad WordPress: sanitiza entrada (`sanitize_*`), escapa salida (`esc_html`,
  `esc_attr`, `esc_url`), nonces y `current_user_can()` en acciones de admin.
- JS: sin `var`; globals permitidos: browser, jQuery/$, `wp`, `ajaxurl`.

## Git y CI
- Ramas: `dev` (desarrollo, push directo) → PR → `master` (producción, deploy).
  Nunca push directo ni force push a `master`.
- CI en GitHub Actions: `npm ci && npm run lint` + PHPUnit de los plugins.
- No subas al hosting `vendor/`, `tests/`, `composer.*`, `coverage/`.
- Nunca commitees `.env*` (salvo `.env.example`), `wp-config.php`, `*.sql` ni backups.

## Hallazgos pendientes conocidos
- `StringUtils::generateSlug()` usa `strtolower` → pierde tildes/ñ; usar `mb_strtolower`.
- `solu-admin-utils` y `solu-currencies-exchange-rate` definen las mismas funciones
  (`solu_format_currency`, …) con `function_exists`; gana la de admin-utils.
- `solu_log()` escribe `solu_log.log` en ABSPATH (público).
