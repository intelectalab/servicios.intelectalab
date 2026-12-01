# Portal: avisos al celular, consulta sin señal y video de la landing

Fecha: 2026-12-01.

## 1. Qué se pidió

La usuaria pidió completar lo que faltaba del portal instalable (HU-POR-PWA): los avisos al celular y la consulta sin señal. También pidió conectar en la landing el video real que se grabó.

Sus decisiones (2026-12-01):
- Instalar la librería `minishlink/web-push`.
- Enviar los tres avisos del kit.
- Guardar los datos en el celular y borrarlos al salir de la cuenta.

## 2. Qué se cambió

### 2.1. Avisos al celular (Web Push)

- **Cuándo se envían:**

  | Hecho | Aviso | Lo reciben | Abre |
  |---|---|---|---|
  | Se completa una orden de trabajo | «Trabajo terminado · OT-… · título» | Quien abre «Mis servicios» (Portal Admin) | `/portal/services#ot-…`, con la orden resaltada |
  | Se emite una factura o boleta | «Nueva factura · F001-… · monto» | Quien abre «Facturas y pagos» (Portal Admin y Portal Finanzas) | `/portal/invoices` |
  | Un hito pasa a «Esperando al cliente» | «Hito por aprobar · proyecto: hito» | Quien aprueba hitos (Portal Admin) | `/portal/projects/…` |

- **A quién le llegan:** a los usuarios activos del portal de ese cliente que activaron los avisos en su celular y cuyo rol abre la sección del aviso.
- **Cómo se envían:** al confirmarse la operación, y sin romperla nunca. Si no hay claves configuradas, o si el servicio de avisos no responde, el hecho igual se registra; el fallo queda en el log.
- **Suscripciones vencidas:** una suscripción que el navegador ya no reconoce (404 o 410) se borra.
- **En el portal:**
  - un botón «Avisos» en la cabecera (en el celular, solo la campana) activa o desactiva los avisos en ese celular;
  - si el navegador los tiene bloqueados, el botón lo explica;
  - si el navegador no los admite o la plataforma no tiene claves, el botón no aparece;
  - al salir de la cuenta se desactivan en ese celular, para que no le lleguen avisos de otra persona.
- **El aviso en el celular:** `public/sw.js` lo muestra con el ícono de IntelectaERP y, al tocarlo, abre esa página del portal. Solo abre direcciones `/portal`.
- **Base:** tabla `portal_push_subscriptions` (migración `2026_12_01_000100`), con RLS por empresa. La app puede leer, crear, cambiar y borrar. El navegador solo se acepta con una dirección `https://`. Un mismo celular queda con la última cuenta que activó los avisos.
- **API:** `GET/POST/DELETE /v1/portal/push`, para cualquier persona del portal sobre su propio celular. Activar y desactivar queda en la auditoría.
- **Claves VAPID:**
  - en `.env` van `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` y `VAPID_SUBJECT`; el par se genera con `php artisan portal:vapid-keys`;
  - el `.env` local ya tiene las suyas;
  - **en el servidor hay que generar otras antes de desplegar** (y correr `composer install`, por la librería nueva);
  - si se cambian las claves, cada persona tiene que volver a activar los avisos.
- **En Windows (XAMPP):** PHP necesita arrancar con la variable `OPENSSL_CONF` apuntando a `C:\xampp\php\extras\ssl\openssl.cnf`; si no, el cifrado del aviso falla y queda en el log. En el servidor Linux no hace falta.

### 2.2. Consultar sin señal

- Lo último que la persona vio con señal en Inicio, en «Mis servicios» y en los datos de su cuenta (cabecera y menú) queda en el navegador del celular, ligado a su sesión (`lib/portal-offline.ts`).
- Sin señal, se muestra esa copia con el aviso «Estás viendo los datos guardados en este celular (al …)».
- Al salir de la cuenta, las copias se borran.
- No se guardan comprobantes ni documentos.
- **Arreglo de paso:** Inicio y «Mis servicios» ya guardaban una copia, pero con una clave fija (`portal_offline_home` y `portal_offline_services`): sin sesión y sin borrarse al salir, así que en un celular compartido otra persona veía los datos del cliente anterior. Ahora la copia es por sesión, y al salir se borran también esas claves viejas.

### 2.3. «Mis servicios» con las órdenes de trabajo

El portal no tenía listado de OT: solo mostraba en Inicio las que estaban en curso. Ahora «Mis servicios» muestra las órdenes del cliente, primero las abiertas y después las últimas 30 cerradas, con:
- el estado;
- el lugar;
- la fecha programada, de inicio o de término.

Las canceladas no se muestran. Es adonde lleva el aviso «Trabajo terminado».

### 2.4. Video de la landing

- **El video:** `public/demo-intelectaerp.mp4` reemplaza al anterior (el de 24 s, que temblaba). Es una grabación real del sistema:
  - dura 3:59 y pesa 12,6 MB;
  - 1080p, H.264, 25 fps constantes, sin zoom;
  - subtítulos en castellano y tarjetas con la paleta de la marca.
- **La empresa de ejemplo:** «Servicios Técnicos Andinos S.A.C.» (EMP-973A9D), creada solo para el video, con sus usuarios y datos.
- **La historia:**
  1. contrato y orden de trabajo asignada;
  2. la app del técnico con checklist y repuesto de su almacén móvil;
  3. la factura con detracción y la constancia del depósito;
  4. el cobro, la conciliación automática con el extracto del BCP y la ficha de la orden con su costo.
- **El reproductor:** usa los tiempos reales de los capítulos (0:04, 1:07, 1:57 y 2:22), con su traducción al inglés.
- **Lo que no se muestra, porque no existe o no está conectado:**
  - la firma del cliente;
  - el envío a SUNAT, XML y CDR: en local no hay proveedor conectado, así que la factura queda «Sin enviar» y ningún subtítulo dice que se envió;
  - un reporte de rentabilidad por orden.
- **Para regrabar:** los scripts están en el scratchpad de esta sesión (`video/run_final.sh` y `publish.py`); son temporales.

### 2.5. Errores encontrados al grabar el video

- **`TenantProvisioner`** creaba las empresas con la configuración como arreglo vacío (`[]`). Por eso guardar el avance del asistente de bienvenida fallaba en toda empresa nueva (error 22P02 de `jsonb_set`). Ahora crea `{}`, y el guardado también aguanta las empresas que ya quedaron con `[]`.
- **Prioridad de una orden fuera de la lista:** respondía en inglés («The selected priority is invalid.»). Ahora responde en castellano, igual que la latitud y longitud incompletas.
- **Historial de la orden:** mostraba `inventory.consumption` e `inventory.return` sin traducir. Ahora dice «Material registrado» y «Material devuelto».

## 3. Cómo se probó

- **`PortalPushTest`** (2 pruebas):
  - activar y desactivar;
  - validar la dirección;
  - qué rol recibe cada aviso;
  - que otro cliente no lo recibe;
  - que la suscripción vencida se borra;
  - que sin claves no se envía;
  - que completar una OT avisa al cliente y que la orden aparece en «Mis servicios».
- **`OnboardingTest`:** una empresa con la configuración en `[]` guarda su avance.
- **Navegador** (Edge en tamaño de celular, con perfil persistente: en incógnito el navegador no permite Push), con una cuenta de portal de prueba en la empresa de ejemplo:
  - entrar con el código;
  - «Avisos» → «Avisos activados en este celular»: el navegador crea la suscripción y la API la guarda;
  - las copias se guardan por sesión;
  - al salir se borran las copias y la suscripción.
- **Sin señal**, probado sobre una compilación de producción (`next build` y `next start` en el puerto 3100, solo para la prueba): «Mis servicios» abre con la cabecera, el menú y el aviso de copia. En modo desarrollo (`next dev`) la página sin señal se queda en «Cargando», porque ese modo carga módulos bajo demanda; no pasa en producción.
- **Landing:** el video carga (239 s) y el capítulo 3 salta a 1:57 y queda marcado.
- **Lo que no se probó:** la llegada real de un aviso a un celular. Requiere el servicio de avisos del navegador en un celular de verdad, y en local, además, PHP arrancado con `OPENSSL_CONF`.

## 4. Despliegue (2026-12-01)

- **Lo que se subió:**
  - GitHub y el servidor quedan en `deea912`, que incluye `368b8c1`.
  - `deploy.sh` respaldó antes de actualizar (`/root/backups/erp/20261201_063443_antes_deploy_4118e5b`) e instaló la librería con composer.
  - Corrieron las migraciones `2026_11_30_000100`, `000200` y `000300` y `2026_12_01_000100` (lote 17).
  - Recompiló la web.
- **Lo que se comprobó después:**
  - la web responde 200 y la API 401;
  - RLS activo en `payment_batches`, `payment_batch_items` y `portal_push_subscriptions`;
  - el logo, el video y el contacto público responden;
  - de los procesos pm2, solo se reinició el del ERP; los de otros sitios quedaron igual.
- **Claves VAPID del servidor:** se generaron y agregaron al `.env` de producción. Respaldo y vuelta atrás en `/root/backups/vapid_20261201/LEEME.txt`.
- **Contacto de la plataforma:** en producción tiene datos de ejemplo (WhatsApp 51999999998, soporte@erp-saas.com). El chat de la landing manda a ese número hasta que se pongan los reales en Consola → Configuración.

## 5. Pendiente

- **Poner el WhatsApp y el correo reales** de la plataforma en Consola → Configuración (producción).
- **Probar un aviso real en un celular**, ya con el servidor en https.
- **Mensajes de validación en inglés:** la API usa `APP_LOCALE=en` y no tiene traducción al castellano de los mensajes de Laravel. Cada pantalla define los suyos, pero un campo sin mensaje propio responde en inglés. Conviene agregar `lang/es/validation.php` y pasar a `APP_LOCALE=es`.
- **Cuenta de prueba creada en local:** un usuario de portal (Portal Admin) para «Clínica San Gabriel», en la empresa de ejemplo. Sus datos están solo en el scratchpad de esta sesión. Se puede desactivar desde «Usuarios del portal».
