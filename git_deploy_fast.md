
## Resumen rapido para subir los cambios

copiar y pegar en la terminal
```shell
# Pedir entrada y almacenarla en una variable
read -rp "Ingresa name commit: " name_commit

# -----------------------------------
# Paso 1 - subir a DEV 
git checkout dev 
git pull origin dev
git add .
git commit -am"${name_commit}"
git push origin dev

# -----------------------------------
# Paso 1 - subir a PROD 
git checkout master
git pull origin master
# git merge dev
git merge dev --no-edit
git push origin master

# -----------------------------------
# Paso 2 - reggresar a DEV 
git checkout dev 
```