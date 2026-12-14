// eslint.config.mjs
import js from "@eslint/js";

export default [
    {
        files: [
            "www/html/public_html/wp-content/plugins/solu-admin-utils/**/*.js",
            "www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate/**/*.js",
            "www/html/public_html/wp-content/plugins/solu-generate-html/**/*.js",
            "www/html/public_html/wp-content/plugins/solu-product-logs/**/*.js",
            "www/html/public_html/wp-content/themes/flatsome/**/*.js",
            "www/html/public_html/wp-content/themes/flatsome-child/**/*.js",
            "www/html/public_html/soluciones-tools/**/*.js",
        ],
        ignores: [
            // librerías vendored / minificadas
            "**/*.min.js",
            "**/bootstrap*/**",
            "**/wp-content/plugins/**",
            "**/prismjs/**",
            "**/codemirror*/**",
            "**/assets/libs/**",
            "**/vendor/**",
            // i18n del theme flatsome (selectWoo, kirki)
            "**/selectWoo/**",
            "**/kirki/**",
            // assets compilados del theme flatsome
            "**/assets/js/builder/vendors/**",
            "**/inc/admin/**",
        ],
        languageOptions: {
            ecmaVersion: 2020,
            sourceType: "script",
            globals: {
                console:   "readonly",
                window:    "readonly",
                document:  "readonly",
                navigator: "readonly",
                jQuery:    "readonly",
                $:         "readonly",
                wp:        "readonly",
            },
        },
        rules: {
            "no-var": "error",
        },
    },
];