# Setup completo: deploy directo como `adcom4239`

> **Qué se configura aquí:** el acceso SSH que usa GitHub Actions (`deploy.yml`)
> para desplegar en el VPS.
>
> - El usuario `adcom4239` **no se crea**: es el propietario del dominio
    >   (dueño de `/home/adcomputers.com.pe/public_html`). Solo se le añade una clave SSH.
> - El servidor guarda la clave **pública** (`authorized_keys`).
    >   GitHub guarda la clave **privada** (secret `VPS_SSH_KEY`).

---

## PASO 1 — Obtener información del usuario del dominio

**En el VPS, conectado como `cesar`** (haz los pasos 1 y 2 en la **misma sesión**:
el paso 2 usa la variable `CURRENT_OWNER`):

```bash
# Variables del dominio
PATH_USER_HOME="/home/adcomputers.com.pe"
WP_ROOT="${PATH_USER_HOME}/public_html"

# Obtener el nombre del usuario propietario
CURRENT_OWNER=$(stat -c '%U' "$WP_ROOT")
echo "USUARIO: ${CURRENT_OWNER}"
```

---

## PASO 2 — Generar la clave SSH como el usuario del dominio

```bash
# Agregar a cesar al grupo del usuario del dominio
sudo usermod -aG $CURRENT_OWNER cesar

# Cambiar al usuario del dominio
sudo su $CURRENT_OWNER

# Ir al home del usuario
cd ~

# Crear directorio .ssh
mkdir -p ~/.ssh

# Generar el par de claves ed25519
# Genera dos archivos:
#   ~/.ssh/adcomputer_deploy      ← clave PRIVADA (va a GitHub Secrets)
#   ~/.ssh/adcomputer_deploy.pub  ← clave PÚBLICA (va a authorized_keys)
#
# Cuando pida "Enter passphrase" → pulsa Enter dos veces (SIN passphrase).
# GitHub Actions no puede escribir una contraseña: con passphrase el deploy falla.
ssh-keygen -t ed25519 \
  -C "github-deploy-adcomputer" \
  -f ~/.ssh/adcomputer_deploy

# Agregar la clave pública a authorized_keys
touch ~/.ssh/authorized_keys
cat ~/.ssh/adcomputer_deploy.pub >> ~/.ssh/authorized_keys

# Volver al usuario cesar
exit
```

---

## PASO 3 — Ajustar permisos del directorio .ssh

> ⚠️ **Estos comandos son muy importantes.**
> Si no se ejecutan, SSH rechazará la conexión por permisos incorrectos.

```bash

# Corregir owner
#   sudo chown -R navdy7374:navdy7374 /home/navdyelstore.it/.ssh
sudo chown -R $CURRENT_OWNER:$CURRENT_OWNER /home/adcomputers.com.pe/.ssh

# Permisos estrictos requeridos por SSH
sudo chmod 700 /home/adcomputers.com.pe/.ssh
sudo chmod 600 /home/adcomputers.com.pe/.ssh/authorized_keys

# Verificar que no haya saltos de línea extra
# El resultado debe ser (1) la primera vez
sudo wc -l /home/adcomputers.com.pe/.ssh/authorized_keys
```

---

## PASO 4 — Descargar la clave privada al equipo local

```bash
# Descargar la clave privada desde el VPS
ssh -i ~/.ssh/vps_ubuntu_001.pem cesar@162.0.238.212 \
  "sudo cat /home/adcomputers.com.pe/.ssh/adcomputer_deploy" \
  > ~/.ssh/adcomputer_deploy

# Descargar la clave pública (opcional, para referencia)
ssh -i ~/.ssh/vps_ubuntu_001.pem cesar@162.0.238.212 \
  "sudo cat /home/adcomputers.com.pe/.ssh/adcomputer_deploy.pub" \
  > ~/.ssh/adcomputer_deploy.pub

# Proteger la copia local (SSH rechaza claves privadas legibles por otros)
chmod 600 ~/.ssh/adcomputer_deploy
```

> 💾 Guarda también una copia de la clave privada en tu gestor de contraseñas.
> **Nunca** la subas al repositorio.

---

## PASO 5 — Verificar conexión antes de tocar GitHub

```bash
# Debe conectar sin pedir contraseña
ssh -i ~/.ssh/adcomputer_deploy adcom4239@162.0.238.212 "whoami && pwd && echo '✅ Conexión OK'"
```

**Respuesta esperada:**
```
adcom4239
/home/adcomputers.com.pe
✅ Conexión OK
```

Si responde eso, está listo. ✅

---

## PASO 6 — Actualizar secrets en GitHub

En tu repo → **Settings → Secrets and variables → Actions:**

| Secret | Valor |
|---|---|
| `VPS_SSH_KEY` | contenido completo de `~/.ssh/adcomputer_deploy` (empieza con `-----BEGIN OPENSSH PRIVATE KEY-----`) |
| `VPS_USER` | `adcom4239` |
| `VPS_HOST` | IP o dominio del VPS (sin cambios) |

Copia la clave privada **completa**: desde la línea BEGIN hasta la línea END,
ambas incluidas, y el salto de línea final.

---

## PASO 7 — Borrar la clave privada del servidor

El servidor **solo necesita la pública** (ya está en `authorized_keys`). Si la privada se
queda en el VPS, cualquiera que entre en el servidor podría llevársela.

Hazlo **solo cuando** tengas la privada en tu PC (paso 4) y en GitHub (paso 6):

```bash
# Borrar la privada del VPS (la .pub puede quedarse como referencia)
ssh -i ~/.ssh/vps_ubuntu_001.pem cesar@162.0.238.212 \
  "sudo rm /home/adcomputers.com.pe/.ssh/adcomputer_deploy"

# Comprobar que el acceso sigue funcionando (usa authorized_keys, no la privada del VPS)
ssh -i ~/.ssh/adcomputer_deploy adcom4239@162.0.238.212 "echo '✅ Acceso OK'"
```

Después, lanza el deploy a mano (Actions → Deploy → Run workflow) para confirmar
que GitHub también conecta.

---

## Cambiar la clave (rotación)

Hazlo si la clave se filtra, si alguien deja de tener acceso o como mantenimiento.
Esta vez el par se genera **en tu PC**, así la privada nunca pasa por el VPS:

```bash
# 1. En tu PC: nuevo par (Enter dos veces → sin passphrase)
ssh-keygen -t ed25519 -C "github-deploy-navdyelstore-$(date +%Y%m)" -f ~/.ssh/navdyelstore_deploy_new

# 2. Añadir la nueva pública al servidor (sin quitar aún la antigua)
cat ~/.ssh/adcomputer_deploy_new.pub | ssh -i ~/.ssh/vps_ubuntu_001.pem cesar@162.0.238.212 \
  "sudo tee -a /home/navdyelstore.it/.ssh/authorized_keys > /dev/null"

# 3. Probar la nueva
ssh -i ~/.ssh/adcomputer_deploy_new adcom4239@162.0.238.212 "echo '✅ Nueva clave OK'"
```

4. Actualiza el secret `VPS_SSH_KEY` en GitHub con el contenido de `~/.ssh/adcomputer_deploy_new`
   y lanza un deploy de prueba.
5. Si funciona, borra la línea de la clave antigua en
   `/home/adcomputers.com.pe/.ssh/authorized_keys` (la que termina en `github-deploy-navdyelstore`)
   y renombra los archivos locales `adcomputer_deploy_new*` → `adcomputer_deploy*`.
