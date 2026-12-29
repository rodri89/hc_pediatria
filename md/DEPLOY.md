# Deploy automático a producción

Cada push a `main` dispara el workflow `.github/workflows/deploy.yml` (pestaña **Actions** del repo):

1. **Validar**: `php -l` con PHP 7.4 de todos los `.php` del repo. Si hay un error de sintaxis, no se despliega nada.
2. **Subir** por SSH con `rsync` (sin `--delete`), a los dos lugares del servidor:
   - el código → `HCDPediatria/` (`DEPLOY_PATH`);
   - el contenido de `public/` → `public_html/` (`PUBLIC_PATH`), que es la raíz web.

   En el servidor se conservan `.env`, `vendor/`, `storage/`, las imágenes subidas y los otros sitios de
   `public_html`. Nunca se suben `.env`, dumps (`*.sql`), `tests/`, `md/` ni archivos internos.
3. **Avisa** si cambió `composer.lock` (composer no se corre solo; ver abajo).
4. **Limpiar cachés**: `config:clear`, `route:clear`, `view:clear`.
5. **Verificar**: la home tiene que responder 200 con contenido (una página en blanco falla).

## Estructura del servidor (Hostinger)

```
/home/u{usuario}/domains/hclinicadigital.com/public_html/pediatria/
├── HCDPediatria/    ← Laravel (app, config, routes, resources, vendor, storage, .env)
└── public/          ← raíz web: index.php, css, js, images, etc.
```

También se puede volver a desplegar a mano: Actions → "Deploy a producción" → **Run workflow**.

## Lo que NO hace (sigue siendo manual)

- **SQL / migraciones**: correrlas en prod antes de pushear el código que las necesita.
- **`.env` de producción**: editarlo a mano en el servidor. Sin espacios en los valores (un valor con espacios deja
  el sitio en blanco).
- **composer**: si cambia `composer.lock`, el deploy avisa y hay que correr en el servidor
  `cd ~/domains/hclinicadigital.com/HCDPediatria && composer install --no-interaction` (revisar antes qué cambia).
- **Borrar archivos**: si se borra un archivo del repo, en el servidor queda; borrarlo a mano si molesta.

## Configuración (una sola vez)

### 1. Clave SSH para GitHub

En tu Mac:

```bash
ssh-keygen -t ed25519 -C "github-deploy-hcpediatria" -f ~/.ssh/hcpediatria_deploy -N ""
cat ~/.ssh/hcpediatria_deploy.pub   # la pública: va a Hostinger
cat ~/.ssh/hcpediatria_deploy       # la privada: va al secreto SSH_PRIVATE_KEY de GitHub
```

### 2. Hostinger

hPanel → Avanzado → **Acceso SSH**:
- Activar SSH y anotar **IP**, **puerto** (suele ser `65002`) y **usuario** (algo como `u895805914`).
- En "Claves SSH" agregar el contenido de `hcpediatria_deploy.pub`.

Probar desde la Mac:

```bash
ssh -i ~/.ssh/hcpediatria_deploy -p 65002 {usuario}@{IP}
php -v                                   # tiene que ser 7.4; si no, buscar el binario 7.4:
ls /opt/alt/php74/usr/bin/php 2>/dev/null
command -v composer
```

Una vez conectado, ejecutar:

```bash
# Supongamos: /home/u895805914
ls -la domains/hclinicadigital.com/public_html/pediatria/
test -f domains/hclinicadigital.com/public_html/pediatria/HCDPediatria/artisan && echo "Laravel OK"
test -f domains/hclinicadigital.com/public_html/pediatria/public/index.php && echo "public OK"
```

### 3. Secretos en GitHub

Repo → Settings → **Environments** → crear `production` → *Environment secrets*:

| Secreto | Valor |
|---|---|
| `SSH_PRIVATE_KEY` | contenido completo de `~/.ssh/hcpediatria_deploy` |
| `SSH_HOST` | IP del servidor (ej: `195.179.239.54`) |
| `SSH_PORT` | `65002` (o el que te dé Hostinger) |
| `SSH_USER` | usuario (ej: `u895805914`) |
| `DEPLOY_PATH` | `/home/{usuario}/domains/hclinicadigital.com/public_html/pediatria/HCDPediatria` |
| `PUBLIC_PATH` | `/home/{usuario}/domains/hclinicadigital.com/public_html/pediatria/public` |
| `PHP_BIN` | opcional: `/opt/alt/php74/usr/bin/php` (hoy `php` ya es 7.4.33; fijarlo evita sorpresas si Hostinger cambia el default) |
| `SITE_URL` | opcional: por defecto `https://pediatria.hclinicadigital.com` |

Opcional: en el environment `production` se puede activar *Required reviewers* para que cada deploy espere una
aprobación antes de subir.

## Si un deploy rompe producción

1. En GitHub: `git revert <commit>` y push a `main` → se despliega la versión anterior.
2. Si el sitio quedó en blanco: revisar `storage/logs/laravel.log` y el `.env` del servidor.
