// eslint.config.mjs — local: npm run lint | CI: npm run lint
import js from "@eslint/js";
import globals from "globals";

// ------------------------------------------------------------
// RUTAS DE TU CÓDIGO PROPIO
// Para agregar más: añade una línea "ruta/carpeta/**/*.js".
// No agregues temas/plugins de terceros.
// ------------------------------------------------------------
const MIS_RUTAS = [
    "www/html/public_html/wp-content/plugins/solu-admin-utils/**/*.js",
    "www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/**/*.js",
    "www/html/public_html/wp-content/plugins/solu-generate-html/**/*.js",
    "www/html/public_html/wp-content/plugins/solu-product-log-history/**/*.js",
    "www/html/public_html/wp-content/themes/flatsome-child/**/*.js",
    "www/html/public_html/soluciones-tools/**/*.js",
    // "www/html/public_html/otra-ruta/**/*.js",
];

export default [
    // Nunca revisar (librerías, minificados, dependencias).
    // Para ignorar otra carpeta: "**/nombre/**"
    {
        ignores: [
            "**/node_modules/**",
            "**/vendor/**",
            "**/coverage/**",
            "**/*.min.js",
            "**/bootstrap*/**",
            "**/prismjs/**",
            "**/codemirror*/**",
            "**/assets/libs/**",
            // bundles generados por concatenación/minificado (no se editan a mano)
            "**/soluciones-tools/js/front_end_all.js",
        ],
    },
    {
        files: MIS_RUTAS,
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: "script",
            globals: {
                ...globals.browser,   // window, document, fetch...
                ...globals.jquery,    // jQuery, $
                wp: "readonly",
                ajaxurl: "readonly",
                // otra global: nombre: "readonly",
            },
        },
        rules: {
            ...js.configs.recommended.rules,
            "no-var": "error",
        },
    },
];
