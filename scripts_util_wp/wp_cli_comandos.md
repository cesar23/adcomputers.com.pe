Aquí tienes el tutorial completo:

---

## Tutorial completo WP-CLI desde consola (como root)

### 1. Descargar WP-CLI
```bash
curl -O https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
```

### 2. Crear el alias para la sesión
por cada  dominio
```bash

alias wp="php /var/www/html/public_html/wp-cli.phar --allow-root"

# ===========================
# pcbyte.com.pe
alias wp="php /home/cursefqz/pcbyte.com.pe/wp-cli.phar --allow-root"
```

---

## Comandos esenciales

### WordPress Core
```bash
# Ver versión instalada
wp core version

# Descargar wordpress
wp core download --force

# Verificar si hay actualización disponible
wp core check-update

# Actualizar WordPress
wp core update

# Actualizar la base de datos después de actualizar
wp core update-db
```

### Plugins
```bash
# Listar todos los plugins
wp plugin list

# Instalar un plugin
wp plugin install contact-form-7

# Instalar y activar directamente
wp plugin install contact-form-7 --activate

# Activar un plugin ya instalado
wp plugin activate contact-form-7

# Desactivar un plugin
wp plugin deactivate contact-form-7

# Eliminar un plugin
wp plugin delete contact-form-7

# Actualizar un plugin específico
wp plugin update contact-form-7

# Actualizar TODOS los plugins
wp plugin update --all

# ::::::::desccargar  Plugin externamente
DOWNLOAD_URL="https://proelementss.com/wp-content/uploads/2026/02/elementor-pro-3.33.0.zip"
wp plugin install "$DOWNLOAD_URL" --activate --force --allow-root
```

### Temas
```bash
# Listar temas
wp theme list

# Instalar un tema
wp theme install astra

# Instalar y activar
wp theme install astra --activate

# Activar un tema
wp theme activate astra

# Eliminar un tema
wp theme delete astra

# Actualizar todos los temas
wp theme update --all
```

### Usuarios
```bash
# Listar usuarios
wp user list

# Crear un usuario
wp user create juan juan@ejemplo.com --role=administrator

# Cambiar contraseña
wp user update juan --user_pass=NuevaPassword123

# Eliminar usuario
wp user delete juan
```

### Base de datos
```bash
# Exportar (backup)
wp db export backup.sql

# Importar
wp db import backup.sql

# Optimizar tablas
wp db optimize

# Reparar tablas
wp db repair

# Buscar y reemplazar (útil al migrar dominio)
wp search-replace 'http://antiguo.com' 'https://nuevo.com'
```

### Caché
```bash
# Limpiar caché
wp cache flush

# Ver estado de caché
wp cache type
```

### Opciones del sitio
```bash
# Ver URL del sitio
wp option get siteurl

# Cambiar URL del sitio
wp option update siteurl 'https://nuevo.com'

# Ver nombre del sitio
wp option get blogname

# Cambiar nombre del sitio
wp option update blogname 'Mi Sitio Web'
```

### Mantenimiento
```bash
# Activar modo mantenimiento
wp maintenance-mode activate

# Desactivar modo mantenimiento
wp maintenance-mode deactivate

# Ver estado
wp maintenance-mode status
```

### Cron
```bash
# Listar tareas programadas
wp cron event list

# Ejecutar cron manualmente
wp cron event run --due-now
```

---

## Hacer el alias permanente (opcional)

Para que el alias persista aunque cierres la terminal:

```bash
echo 'alias wp="php /var/www/html/public_html/wp-cli.phar --allow-root"' >> ~/.bashrc
source ~/.bashrc
```

---

> **Tip:** Siempre haz un `wp db export backup.sql` antes de cualquier actualización importante.

¿Quieres profundizar en algún comando en particular?