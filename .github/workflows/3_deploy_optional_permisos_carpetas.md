## Ajustar permisos para usuario a carpeta para el usuario al hacer el deploy

```shell
# ── Variables ──────────────────────────────────────────────
DOMAIN_USER="navdy1155"
DOMAIN="/home/navdyelstore.it"
PUBLIC_HTML="$DOMAIN/public_html"
# 0. (OPCIONAL) cambio de usuario para permisos
# sudo su cesar

# 1. Cambiar grupo de todos los archivos/dirs recursivamente
sudo chgrp -R $DOMAIN_USER $PUBLIC_HTML
sudo chown -R $DOMAIN_USER:$DOMAIN_USER $PUBLIC_HTML

# 2. Permisos recursivos: dirs=770, archivos=660
sudo find $PUBLIC_HTML -type d -exec chmod 770 {} \;
sudo find $PUBLIC_HTML -type f -exec chmod 660 {} \;

# 3. Verificar una muestra
stat -c '%U:%G %a %n' $PUBLIC_HTML
find $PUBLIC_HTML -maxdepth 2 -exec stat -c '%U:%G %a %n' {} \; | head -20

# ── 4. Probar acceso (abrir nueva sesión SSH antes) ────────
ls $PUBLIC_HTML
touch $PUBLIC_HTML/test_deploy && echo "✅ OK escritura" && rm $PUBLIC_HTML/test_deploy
```

