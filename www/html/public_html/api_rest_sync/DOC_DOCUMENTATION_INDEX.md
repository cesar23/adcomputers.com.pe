# Índice de Documentación - API REST Sync

**Última actualización:** 2026-12-16

## Documentos

| Documento | Para qué sirve |
|---|---|
| [DOC_QUICK_START.md](DOC_QUICK_START.md) | Instalar y hacer la primera petición |
| [DOC_README.md](DOC_README.md) | Referencia general: configuración, seguridad, base de datos |
| [DOC_API_COLLECTION.md](DOC_API_COLLECTION.md) | Todas las rutas, con peticiones y respuestas |
| [DOC_TEST.md](DOC_TEST.md) | Preparar y ejecutar las pruebas |
| [DOC_DEPLOY.md](DOC_DEPLOY.md) | Pasar los cambios a producción |
| [Logs/README.md](Logs/README.md) | Qué guarda cada log y cómo buscar |
| [DOC_ANALISIS_TECNICO_COMPLETO.md](DOC_ANALISIS_TECNICO_COMPLETO.md) | Estado técnico y tareas pendientes |

## Qué leer según lo que necesites

| Necesito... | Documento |
|---|---|
| Empezar desde cero | [DOC_QUICK_START.md](DOC_QUICK_START.md) |
| Saber qué variable poner en el `.env` | [README: variables de entorno](DOC_README.md#variables-de-entorno) |
| Integrar un cliente con la API | [DOC_API_COLLECTION.md](DOC_API_COLLECTION.md) |
| Entender un código de error | [README: códigos HTTP](DOC_README.md#códigos-de-estado-http) |
| Desbloquear una IP | [README: protección del login](DOC_README.md#protección-del-login-y-listas-de-ips) |
| Bloquear una IP o un rango | [README: protección del login](DOC_README.md#protección-del-login-y-listas-de-ips) |
| Configurar Cloudflare | [README: Cloudflare y TRUSTED_PROXIES](DOC_README.md#cloudflare-y-trusted_proxies) |
| Cambiar el nombre de una tabla | [README: base de datos](DOC_README.md#base-de-datos) |
| Añadir una consulta o validar un dato | [README: validación de datos](DOC_README.md#validación-de-datos) |
| Ejecutar las pruebas | [DOC_TEST.md](DOC_TEST.md) |
| Subir cambios al servidor | [DOC_DEPLOY.md](DOC_DEPLOY.md) |
| Investigar un error | [README: solución de problemas](DOC_README.md#solución-de-problemas) y [Logs/README.md](Logs/README.md) |
| Saber qué falta por mejorar | [Análisis: pendientes](DOC_ANALISIS_TECNICO_COMPLETO.md#pendientes) |

## Ejemplos de código

- **Bash, JavaScript, Python y PHP:** [DOC_QUICK_START.md](DOC_QUICK_START.md#ejemplos-en-otros-lenguajes)
- **Scripts de Postman:** [DOC_API_COLLECTION.md](DOC_API_COLLECTION.md#scripts-de-postman)

## Al cambiar el código

| Si cambias... | Actualiza |
|---|---|
| Una ruta o su respuesta | `DOC_API_COLLECTION.md` y la tabla de `DOC_README.md` |
| Una variable del `.env` | `DOC_README.md` y `.env.example` |
| Una tabla | `DOC_README.md` y `auth.sql` |
| Las pruebas | El número de pruebas en `DOC_TEST.md` y `DOC_README.md` |
| La versión | `Config/App.php` y la sección de cambios de `DOC_README.md` |

## Contacto

César Auris - perucaos@gmail.com
