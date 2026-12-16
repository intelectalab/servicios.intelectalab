# Servidor nuevo en intelectaerp.com y una página de ingreso por acceso

Fecha: 2026-12-16.

## 1. Qué se pidió

Hay un servidor nuevo (`ssh intelectaerp`, 77.216.254.124) y había que desplegar el sistema en el dominio `intelectaerp.com`, revisando antes que el dominio existiera. Lo decidido:

- **Un solo dominio, sin subdominios:** la landing en `intelectaerp.com` y cada acceso en su propia página.
- **Copiar los datos de producción** (servicios.intelectalab.com).
- **Correo:** el mailing nuevo (clientes.srv-routing.com). Sus datos SMTP los pone la usuaria en el servidor.

## 2. El dominio

- `intelectaerp.com` está registrado desde el 12/12/2026 y vence el 12/12/2027. Sus DNS están en AlojamientoPlus (`ns1/ns2.alojamientoplus.com`).
- `intelectaerp.com` y `www.intelectaerp.com` apuntan a 77.216.254.124. `app.intelectaerp.com` no existe y no hace falta.
- El MX apunta al mismo servidor, que **no tiene servidor de correo**. Los buzones `@intelectaerp.com` (soporte@, ventas@, privacidad@) todavía no reciben correo.

## 3. El servidor

Ubuntu 24.04, 4 núcleos, 8 GB de RAM y 96 GB de disco. Venía vacío. Se instalaron las mismas versiones que producción:

- PHP 8.4 (FPM), PostgreSQL 17 y Redis (solo local);
- Node 20 con pm2, nginx, certbot y Composer;
- cortafuegos (ufw) abierto solo para 22, 80 y 443.

Cómo quedó montado:

- **Código:** `/var/www/intelectaerp.com`.
- **Web:** proceso de pm2 `intelectaerp-web` en el puerto 3100; arranca solo con el servidor.
- **nginx:** `/etc/nginx/sites-available/intelectaerp.com`. `/api` va a PHP-FPM y lo demás a Next.js, igual que en cubo. `www` y `http` redirigen a `https://intelectaerp.com`.
- **HTTPS:** Let's Encrypt para `intelectaerp.com` y `www`, renovación automática por el temporizador de certbot. Vence el 16/03/2027 si no se renueva.
- **Programador de Laravel:** `/etc/cron.d/intelectaerp`.
- **Base:**
  - roles `erp_user` (dueño), `erp_app`, `erp_platform` y `erp_console`, como en producción;
  - contraseñas nuevas, solo en `/root/erp_db_passwords.txt` del servidor (permiso 600).
- **Datos:** copia de producción del 16/12 (pg_dump → pg_restore):
  - 9 empresas, 26 usuarios y 114 migraciones, las mismas cifras que el origen;
  - los 26 archivos subidos (`storage/app`).
- **`.env`:**
  - el de producción, con la misma `APP_KEY` (descifra el Credential Vault) y las mismas claves VAPID;
  - cambian `APP_URL`, `FRONTEND_URL`, la base, Redis sin contraseña (solo local) y `LOG_LEVEL=warning`.
- **Correo:** mientras no se pongan los datos del mailing nuevo, sale por el SMTP de producción (mail.intelectalab.com). Así los códigos de verificación siguen llegando.

## 4. Páginas de ingreso (web)

| Página | Para quién | Título |
| --- | --- | --- |
| `/ingresar` | Equipos de las empresas | «Ingresar a mi empresa», con «Ver planes» y enlace al portal de clientes |
| `/clientes` | Clientes de las empresas (portal) | «Portal de clientes», con «Activar mi acceso» y enlace al ingreso de empresas |
| `/consola` | Superadmin | «Consola de la plataforma», sin enlaces en el pie y fuera de los buscadores (`noindex`) |
| `/login` y `/e/{empresa}` | Igual que antes | Siguen funcionando, para no romper enlaces ni correos ya enviados |

- En cualquiera de las páginas entra cualquier cuenta, y cada una va a lo suyo (panel, portal o consola).
- Sin sesión, cada área manda a su propia página: `/superadmin/...` → `/consola`, `/portal/...` → `/clientes`, el resto → `/ingresar`.
- Al cerrar sesión pasa lo mismo, salvo quien entró por el enlace de su empresa, que vuelve a `/e/{empresa}`.
- En la landing, «Iniciar sesión» abre un menú con «Ingresar a mi empresa» y «Portal de clientes». En el menú del celular son dos enlaces. Tienen traducción al inglés.
- Los textos que decían `app.intelectaerp.com/...` ahora dicen `intelectaerp.com/...`.

Archivos:

- `components/auth/LoginForm.tsx` (prop `access`);
- `app/(auth)/{ingresar,clientes,consola}/page.tsx`;
- `proxy.ts`, `lib/login-company.ts`, `components/portal/PortalShell.tsx` y `app/superadmin/layout.tsx`;
- la landing: `LandingPage.tsx`, `landing.css`, `landing-init.ts` y `landing-en.ts`.

## 5. Cómo se probó

- `npx tsc --noEmit` sin errores y `eslint` sin avisos nuevos.
- En el servidor:
  - `/`, `/login`, `/blog` y las cuatro páginas legales responden 200;
  - `/api/v1/public/legal-signup` responde `{"terminos":1,"privacidad":1}` y `/api/v1/me` responde 401;
  - `www` y `http` redirigen a `https://intelectaerp.com`;
  - la API no registró errores y el programador tiene sus tareas.
- Las páginas legales salieron en 404 los primeros minutos, porque la web se compiló antes de tener el certificado. Se refrescaron solas a los 60 s.

## 6. Revisión completa y lo que se corrigió

Revisado el 16/12:

- **Web pública:** landing, blog, Nosotros, Contacto, las cuatro páginas legales, `/login`, `/e/{empresa}`, recuperar contraseña y activar el portal responden 200, sin errores en la consola del navegador.
- **Precios y blog:** la landing carga los 3 planes y los artículos.
- **API:**
  - las rutas públicas responden;
  - sin sesión responde 401;
  - un ingreso con un correo inexistente devuelve «Las credenciales no son correctas.».
- **Base:** las tres cuentas (`erp_app`, `erp_console`, `erp_user`) conectan, no hay migraciones pendientes, y los 20 documentos tienen su archivo.
- **Servidor:** Redis y la caché responden. Las tareas programadas corren cada minuto. El certificado se renueva (prueba de renovación correcta). nginx, PHP-FPM, PostgreSQL, Redis y pm2 arrancan solos con el servidor.

Se corrigió:

- **Límites de PHP:** venían en 2 MB por archivo (nginx acepta 50 MB). Se pusieron los mismos que producción en `/etc/php/8.4/fpm/conf.d/99-intelectaerp.ini`: 128 MB por archivo y por envío, 512 MB de memoria y 300 s.
- **API, 500 sin el encabezado JSON (también pasaba en producción):** una petición a `/api` sin `Accept: application/json` buscaba una ruta `login` que la API no tiene y respondía 500. Ahora todo `/api` responde en JSON y sin sesión da 401 (`bootstrap/app.php`; prueba en `ProtectionsTest`). Suite de la API: 550 de 550.
- **Vistas previas al compartir enlaces:** Next avisaba que las imágenes de Open Graph apuntaban a `localhost`. `metadataBase` toma ahora la dirección pública (`SITE_URL` o, con un solo dominio, la de `NEXT_PUBLIC_API_URL`) en `app/layout.tsx`.

En local, con el navegador, se probó:

- `/ingresar`, `/clientes` y `/consola`: títulos, textos, enlaces y el error de credenciales;
- las redirecciones de cada área a su página de ingreso;
- `/consola` fuera de los buscadores;
- el menú «Iniciar sesión» de la landing: abre, se cierra con clic fuera y con Escape, y está en inglés;
- los enlaces del menú del celular.

Nada de esto está todavía en el servidor: hay que commitearlo y subirlo.

## 7. ClamAV activado en intelectaerp.com

- **Instalación:** `clamav-daemon` y `clamav-freshclam`.
  - Las firmas se bajaron al instalar y se actualizan solas (24 veces al día).
  - `clamd` arranca con el servidor y ocupa unos 1.000 MB de RAM; quedan 6,1 GB disponibles.
  - Su socket es `/var/run/clamav/clamd.ctl`; el límite de 25 MB alcanza para los 20 MB que acepta el sistema.
- **En el `.env`:** `DOCUMENTS_ANTIVIRUS=clamav`, `CLAMAV_SOCKET=/var/run/clamav/clamd.ctl` y `CLAMAV_TIMEOUT=30`. Copia del anterior en `/root/env_antes_clamav`.
- **Prueba con EICAR**, el archivo de prueba estándar e inofensivo, usando el mismo `AntivirusScanner` que usa el sistema al subir archivos:
  - EICAR → `INFECTED CLAMAV Eicar-Test-Signature`;
  - un archivo limpio → `CLEAN CLAMAV`.
- **Archivos que ya estaban:** había 20; 11 analizados con el simulado y 9 en `PENDING` sin analizar. Se revisaron todos con `documents:rescan --engine=all`: 20 limpios, ninguno en cuarentena.
- **`documents:rescan` no funciona con la cuenta de la aplicación:**
  - desde la migración de Documentos, `erp_app` solo puede agregar filas en `file_objects` (`REVOKE UPDATE, DELETE`), y el comando necesita cambiar el resultado del antivirus;
  - pasa igual en producción, donde nunca se había corrido;
  - por decisión de la usuaria se corrió **una vez con la cuenta dueña de la base** (`erp_user`), sin cambiar la protección. Hay que saltarse la configuración en caché para que tome esa cuenta:
    `sudo -u www-data env HOME=/tmp APP_CONFIG_CACHE=/tmp/sin-cache-config.php DB_USERNAME=erp_user DB_PASSWORD=… php8.4 artisan documents:rescan --engine=all`
- **Certificado HTTPS:** los avisos de Let's Encrypt (renovación fallida, vencimiento) llegan ahora al correo que dio la usuaria.
- **servicios.intelectalab.com** sigue con el antivirus simulado.

## 8. Correo por el mailing (Elastic Email)

- **Conexión:** `/root/conectar_mailing.sh` en el servidor.
  - Pide servidor, puerto, usuario y contraseña SMTP sin mostrarla.
  - Guarda una copia del `.env` en `/root/env_antes_mailing_*` y manda un correo de prueba.
  - Si el mailing rechaza la prueba, deja el `.env` como estaba.
- **Datos:** `smtp.elasticemail.com`, puerto 2525, remitente «IntelectaERP» `<soporte@intelectaerp.com>`.
- **La contraseña SMTP no es la del panel.** Se crea en Definições → SMTP → «Crear credenciales SMTP». El primer intento, con la contraseña del panel, dio `535 Authentication failed`.
- **DNS del dominio** (ya estaba): SPF con `include:srv-routing.com`, DKIM en `api._domainkey`, DMARC `p=none` y `tracking.intelectaerp.com` → `clientes.srv-routing.com`.
- **Primeros envíos:**
  - la primera prueba rebotó en el mailing; después de que la usuaria lo resolvió en el panel, llegó a Gmail, pero en spam;
  - causas: dominio sin historial y que el mailing lo trató como marketing, con enlace de baja y seguimiento.
- **Encabezado `IsTransactional: True`:**
  - con `MAIL_TRANSACTIONAL_HEADER=true`, el sistema se lo agrega a cada correo (`config/mail.php`, y en `AppServiceProvider` un listener de `MessageSending`);
  - es lo que la ayuda de Elastic Email pide para el correo transaccional enviado por SMTP;
  - el sistema no envía boletines: todo lo que manda es transaccional;
  - el seguimiento de aperturas y clics se apaga aparte, en el panel;
  - en servicios.intelectalab.com queda en `false` (su servidor de correo no lo usa);
  - prueba: `TransactionalMailHeaderTest`.
- **Para salir de spam:** marcar «No es spam», revisar en Gmail («Mostrar original») que SPF, DKIM y DMARC den PASS, y opcionalmente registrar el dominio en Google Postmaster Tools.

- **Remitente:** desde el 16/12 los correos salen como `notificaciones@intelectaerp.com` (el remitente predeterminado del dominio en el mailing). El usuario SMTP sigue siendo `soporte@intelectaerp.com`. Copia del `.env` anterior en `/root/env_antes_remitente`.

## 9. Respaldo diario

- **Programación:** `/etc/cron.d/intelectaerp-respaldo` corre `infrastructure/deploy/backup.sh diario` todos los días a las 09:30 hora del servidor (Europe/Berlin).
  - Equivale a las 03:30 en Lima; en el verano europeo, a las 04:30.
  - Se usa la hora del servidor porque el cron de Debian no admite `CRON_TZ`.
- **Contenido:** base de datos, `.env`, sitio de nginx y archivos subidos, en `/root/backups/erp`.
  - Se conservan los 30 últimos (`BACKUP_KEEP=30`), contando también los que hace el despliegue.
  - Cada respaldo pesa unos 4,5 MB; el disco tiene 92 GB libres.
- **Registro:** `/var/log/intelectaerp-respaldo.log`, rotado una vez al mes (se guardan 6).
- **Consola:** la lista de respaldos se ve en Plataforma → Respaldo y mantenimiento.
- **Prueba (16/12):** se corrió una vez el mismo comando y su base se restauró en una base temporal, que después se borró. Coincidieron:
  - 9 empresas, 26 usuarios, 20 archivos y 114 migraciones, igual que la base en uso;
  - los archivos subidos (26) y los 3 de configuración también estaban.
- **Copia fuera del servidor: no hay, por decisión de la usuaria («por ahora no»).** Si el servidor se pierde, se pierden también los respaldos. Opciones si se retoma:
  - cubo, con un usuario limitado (es un cambio en el servidor compartido);
  - Google Drive con rclone;
  - Backblaze B2 o S3.

## 10. Pendiente

- **Llave de despliegue en GitHub: hecho (16/12).** La usuaria agregó `/root/.ssh/github_erp.pub` como *Deploy key* de solo lectura. El servidor baja de GitHub (`main` sigue a `origin/main`, en `cda3663`). La primera copia del código se había pasado desde la PC con `git push`, sin avisar antes. Se despliega igual que en cubo:
  `APP_DIR=/var/www/intelectaerp.com PM2_NAME=intelectaerp-web DEPLOY_URL=https://intelectaerp.com bash infrastructure/deploy/deploy.sh --si`
- **El cambio de servidor:** servicios.intelectalab.com sigue recibiendo datos, así que la copia del 16/12 se va quedando atrás. Falta decidir cuándo:
  - congelar el servidor viejo;
  - volver a copiar los datos;
  - redirigir servicios.intelectalab.com a intelectaerp.com.
- **Buzones `@intelectaerp.com`:** el MX apunta a un servidor sin correo. El mailing tiene «Emails entrantes» (Definições), que reenvía lo que llega a una bandeja o una URL; para usarlo, el MX debe apuntar al servidor de entrada del mailing.
