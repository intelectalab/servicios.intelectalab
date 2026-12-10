# Página de ingreso de la empresa: bienvenida visible y «Salir» vuelve a su enlace

Fecha: 2026-12-10.

## 1. Qué se pidió

Dos errores de la página de ingreso propia de cada empresa (Administración → Configuración → «Página de ingreso», enlace `/e/<nombre-corto>`):

1. **La bienvenida no se veía:** el «Texto de bienvenida» guardado (en la captura, «Hola») no aparecía en `/e/<nombre-corto>`.
2. **«Salir» llevaba al login general:** quien entró por el enlace de su empresa volvía a `/login` y no a `/e/<nombre-corto>`.

## 2. Qué se cambió

### 2.1. La página `/e/<nombre-corto>` vuelve a mostrar la marca y la bienvenida

- **La causa:** la API guardaba bien el texto y la consulta pública (`GET /v1/public/login-brand/{nombre}`) lo devolvía. El fallo estaba en la web.
  - Desde el 04/11 la web llama a la API por `/api`, una dirección relativa, para que viaje la cookie de la sesión.
  - El servidor de Next no puede consultar una dirección relativa. Por eso la consulta de la marca devolvía «no hay marca» en silencio.
  - Así, `/e/<nombre-corto>` salía como el login general: sin el nombre de la empresa, sin su color y sin la bienvenida. Pasaba con todas las empresas, en local y en producción.
- **El arreglo (`apps/web/src/lib/login-brand-server.ts`):** con `/api`, el servidor arma la dirección completa así:
  - con `API_PROXY_TARGET`, si existe;
  - si no, en producción con `APP_URL` (o `SITE_URL`), donde nginx atiende `/api`;
  - y en desarrollo con la API local (`http://127.0.0.1:8000`).
  - **Nunca usa el encabezado Host de la visita.** Lo elige quien hace la visita y permitiría hacer que el servidor consulte otro sitio.
- **Un cambio recién guardado se ve enseguida (`apps/web/src/lib/login-brand.ts`):**
  - El servidor de Next guarda la marca de cada enlace hasta un minuto. Así no supera el límite de consultas de la API, porque todas salen de la misma dirección.
  - Ahora, además, el navegador vuelve a pedir la marca al abrir la página (sin caché) y la reemplaza si cambió.
  - Si esa consulta falla (sin red o por el límite), se queda con la que trajo el servidor.
- **Caché de la API (`BrandingController::updateLoginPage`):** la marca guardada en caché (Redis, 10 minutos) se borra después de confirmar el cambio en la base, y no antes. Antes, una visita justo en ese instante podía volver a guardar la bienvenida anterior.
- **Bienvenida en el teléfono (`AuthShell.tsx`):** bajo 1024 px se ocultaba. Ahora se ve bajo el nombre de la empresa, en letra más chica y en hasta 3 líneas. El texto general de IntelectaERP sigue oculto en el teléfono, como antes.
- **El service worker (`public/sw.js`) no influía:** no guarda `/e/…` ni las respuestas de `/api/`.

### 2.2. «Salir» vuelve a la página de ingreso de la empresa

- **Al iniciar sesión por `/e/<nombre-corto>`**, el navegador recuerda que se entró por el enlace de la empresa. Entrar por `/login` borra ese recuerdo. La cuenta de la plataforma nunca lo guarda.
- **Al pulsar «Salir»** (sistema y portal de clientes), `POST /v1/logout` devuelve ahora `login_slug`:
  - Es el enlace **vigente** de la empresa de la sesión, sacado de su configuración. Si se cambió el nombre corto, va al nuevo.
  - Es `null` si la empresa no tiene enlace propio, si no está activa o si la cuenta es de la plataforma.
  - La web va a `/e/<login_slug>`, o a `/login` si es `null`. Lo que mande o guarde el navegador no cambia el destino, así que no sirve para saltar a la página de otra empresa.
- **Si la API no responde al salir, o la sesión venció** (respuesta 401 en cualquier pantalla), se usa el enlace guardado al entrar. Solo se acepta si tiene el formato de un nombre corto.
- **Quien entró por `/login`** sigue volviendo a `/login`.
- **Archivos:**
  - `apps/web/src/lib/login-company.ts` (nuevo): enlaces y destino al salir. No usa React, porque también lo usa `lib/api.ts`.
  - `LoginForm.tsx`, `AppShell.tsx`, `PortalShell.tsx` y `lib/api.ts`.
  - `AuthController::logout` en la API.

## 3. Cómo se probó

- **Pruebas de la API (`TenantLoginPageTest`, 7 pruebas, todas pasan):**
  - Nueva: con la marca ya guardada en caché, guardar «Hola» con el mismo enlace la muestra enseguida en la consulta pública. Lo mismo al cambiarla otra vez, y al vaciarla se quita.
  - Nueva: al salir, la API devuelve el enlace de la empresa de la sesión, aunque el navegador mande otro. Devuelve `null` sin enlace propio y con la empresa suspendida.
  - Nueva: la cuenta de la plataforma no recibe enlace al salir.
  - También pasan `LoginSecurityTest`, `BrandingTest` y `MfaLoginTest` (25 pruebas).
- **En el navegador (app.localhost:3000, Tenant AB, enlace `tenant-a-prueba`):**
  - Antes del arreglo, `/e/tenant-a-prueba` mostraba el login general. Después, el nombre de la empresa y la bienvenida, ya en el HTML que manda el servidor.
  - Se cambió la bienvenida y se recargó al instante: aparece el texto nuevo.
  - Se entró por `/e/tenant-a-prueba` y se pulsó «Salir»: vuelve a `/e/tenant-a-prueba`, con el texto nuevo.
  - Se entró por `/login` y se pulsó «Salir»: vuelve a `/login`.
  - Con otro enlace escrito a mano en el navegador antes de salir, igual vuelve a la empresa de la sesión.
  - Con la sesión vencida (se borró la sesión en la base), la siguiente pantalla lleva a `/e/tenant-a-prueba`.
  - A 375 px la bienvenida se ve bajo el nombre de la empresa.
- **Cuenta y datos de la prueba:** se usó una cuenta temporal, `salir-prueba@erp-saas.test`, con el rol Ventas y una contraseña generada. Al terminar quedó desactivada, sin rol ni sesiones. La bienvenida de Tenant AB quedó vacía, como estaba.

## 4. Al desplegar

- En el VPS, la web necesita `APP_URL` (o `SITE_URL`) con la dirección https pública, para que el servidor consulte la marca por nginx. Otra opción es `API_PROXY_TARGET`.
- Si no hay ninguna, la página igual muestra la marca, porque la consulta el navegador. Pero llega un instante después, con el login general de por medio.
- Comprobar después del despliegue: `/e/<nombre-corto>` de una empresa con bienvenida la muestra.
