# Facturación electrónica real, antivirus real, envío contable y pasarelas de pago

Fecha: 2026-12-11.

## 1. Qué se pidió

Cerrar las cuatro cosas que faltaban para poder vender el ERP, después de la revisión de
[comparacion-con-el-kit-v1.5.md](../comparacion-con-el-kit-v1.5.md):

1. Conectar un proveedor de facturación electrónica de verdad (se eligió **Nubefact**) y la tarea
   que cierra lo que SUNAT deja pendiente.
2. Antivirus real para los adjuntos (opción A de [propuesta-antivirus.md](../propuesta-antivirus.md)).
3. D-43: publicar hechos contables al SaaS contable **sin quitar la contabilidad interna** (fue una
   decisión tomada a propósito: ver el punto 4).
4. Pasarelas de pago para el botón «Pagar en línea» del portal: **Izipay, Mercado Pago y PayPal**.

## 2. Qué se cambió

### Facturación electrónica (Nubefact)

**API**

- `app/Modules/Finance/Fiscal/Providers/NubefactProvider.php` (nuevo): las cuatro operaciones de su
  API — `generar_comprobante`, `consultar_comprobante`, `generar_anulacion`, `consultar_anulacion`.
  Traduce el comprobante normalizado al JSON de Nubefact con los códigos del catálogo de SUNAT
  (tipo 1/2/3, `sunat_transaction`, `tipo_de_igv`, `unidad_de_medida` ZZ), importes a 2 decimales,
  detracción, contingencia y el bloque de qué corrige una nota de crédito. Reintentar algo ya
  presentado consulta en vez de duplicar.
- `app/Modules/Finance/Fiscal/FiscalQueryProvider.php` y `FiscalVoidQueryProvider.php` (nuevos):
  capacidades opcionales para consultar un comprobante y una baja por ticket.
- `FiscalResult::pending()` ahora acepta el código. **Era un hueco**: el docblock de
  `FiscalVoidProvider` dice que el ticket de SUNAT viaja en `code`, pero el método no lo permitía,
  así que las bajas por ticket no podían resolverse.
- `FiscalGateway`: `supportsQuery()`, `poll()` y `pollVoid()`. Se extrajeron `record()` y
  `closeVoid()` para que el envío y la consulta compartan la escritura; una consulta ya no pisa la
  hora de envío.
- `app/Console/Commands/PollFiscalDocuments.php` (nuevo, `fiscal:poll`, cada 5 minutos): cierra los
  comprobantes que SUNAT dejó pendientes, resuelve las bajas por ticket y reintenta los que
  quedaron «En envío» sin respuesta guardada.
- `FiscalController`: la pantalla guarda la RUTA y el token del proveedor. El token va al Credential
  Vault (cifrado y versionado); en `fiscal_configurations.configuration` solo queda su id. La RUTA
  pasa las comprobaciones de los webhooks salientes **al guardarla**.
- `FiscalSettings::providerConfiguration()` (nuevo): único sitio que conoce la forma de ese jsonb.
- `config/fiscal.php`: Nubefact registrada.

### Antivirus real (ClamAV)

**API**

- `app/Modules/Documents/Antivirus/ClamAvScanner.php` (nuevo): habla INSTREAM con `clamd` por socket
  unix o TCP, en trozos de 64 KiB.
- `ScanResult::failed()` (nuevo) y `DocumentStore`: si el antivirus no responde, **el archivo no se
  guarda**. Antes un `FAILED` habría pasado como limpio.
- `app/Console/Commands/RescanDocuments.php` (nuevo, `documents:rescan`): re-analiza los archivos
  marcados `SIMULATED`; el que ahora dé amenaza deja su documento en cuarentena y fuera del portal.
- `config/documents.php` y `.env.example`: `DOCUMENTS_ANTIVIRUS`, `CLAMAV_SOCKET`, `CLAMAV_TIMEOUT`.

### Envío contable (D-43, en paralelo)

**API**

- `database/migrations/2026_12_11_000300_accounting_sync.php` (nueva): `accounting_connections` (una
  por empresa, con token y clave de firma en el Vault y su mapeo de cuentas) y `accounting_facts`
  (bandeja de salida, un hecho por asiento, con reintentos y cola de fallidos). Permisos
  `accounting_sync.*`.
- `app/Modules/Accounting/Sync/` (nuevo): `AccountingGateway` (arma y encola el hecho),
  `AccountingSync` (entrega con reintentos), `AccountingSaasGateway` + `Http…` + `Fake…`.
- `Ledger::post()`: una línea que publica el hecho. **Es el único punto por el que pasa cualquier
  asiento del ERP**, así que cubre las 11 reglas de `Posting` más activos e inventario, incluidos los
  extornos, sin tocar ninguna.
- `app/Modules/Accounting/Http/Controllers/AccountingSyncController.php` (nuevo) y rutas
  `/accounting-sync/*`: estado, conexión, activar, desactivar, hechos, reenvío y mapeo de cuentas.
- `app/Console/Commands/SyncAccounting.php` (nuevo, `accounting:sync`, cada minuto).
- `config/services.php` y `.env.example`: `ACCOUNTING_SAAS_DRIVER`.

### Pasarelas de pago (Izipay, Mercado Pago, PayPal)

**API**

- `database/migrations/2026_12_11_000400_payment_gateways.php` (nueva):
  `payment_gateway_connections`, `payment_intents` y `payment_webhook_events`. Permisos
  `payment_gateways.*`.
- `app/Modules/Finance/Gateways/` (nuevo): `PaymentGateway` (contrato), `PaymentOutcome`,
  `PaymentIntents` (abrir y cerrar intentos) y los tres proveedores.
- `app/Modules/Finance/Support/PaymentApplication.php` (nuevo): se **extrajo** de `PaymentController`
  la aplicación de un cobro a cuentas por cobrar, sin cambiarle el comportamiento, para que el
  dinero se mueva igual venga de la pantalla o de una pasarela. El controlador ahora delega.
- `app/Modules/Finance/Http/Controllers/PaymentWebhookController.php` (nuevo) y la ruta sin sesión
  `/webhooks/payments/{provider}/{connection}`.
- `app/Modules/Finance/Http/Controllers/PaymentGatewayController.php` (nuevo): configuración en el
  backoffice, seguimiento de intentos, y en el portal las opciones, abrir el pago y consultarlo.
- `app/Console/Commands/PollPaymentIntents.php` (nuevo, `payments:poll`, cada 5 minutos): cierra los
  pagos cuyo aviso se perdió y vence los que nunca llegaron a la pasarela.
- `config/payments.php` (nuevo) y `PortalAccess`: la nota «sin pasarela conectada» ya no aplica.
- `PortalFinanceController`: `online_payment` ya no es `false` fijo; dice si la empresa tiene alguna
  pasarela activa.

### Web

- `components/dashboard/finance/PaymentGateways.tsx` + `app/(dashboard)/payment-gateways/page.tsx`
  (nuevos): **Finanzas → Pasarelas de pago**. Una tarjeta por proveedor con su estado, entorno,
  credenciales (sin mostrarlas nunca), la dirección del aviso con botón de copiar, y activar o
  desactivar. Pestaña con los pagos del portal y sus motivos de fallo.
- `components/dashboard/accounting/AccountingSync.tsx` + `app/(dashboard)/accounting-sync/page.tsx`
  (nuevos): **Integración contable (P-ACC-07)**, con tres pestañas — conexión, hechos enviados (con
  reenvío de los fallidos) y mapeo de cuentas. La clave de firma se muestra una sola vez.
- `components/dashboard/finance/Fiscal.tsx`: la pestaña Configuración ahora pide la RUTA y el token
  del proveedor. El token va en un campo de contraseña y vacío significa «no lo cambies».
- `components/portal/PortalPayModal.tsx` (nuevo) y `PortalFinance.tsx`: el botón «Pagar en línea»
  ya no abre un aviso. Ahora ofrece las pasarelas activas, avisa si alguna está en modo de prueba,
  y según el proveedor abre el formulario de Izipay ahí mismo (la tarjeta no pasa por el portal) o
  lleva al cliente al sitio de Mercado Pago o PayPal. Paga **un comprobante a la vez**: si el
  cliente seleccionó varios, elige con cuál empezar.
- `components/layout/AppShell.tsx`: las dos pantallas nuevas en el menú de Finanzas. La integración
  contable va en Finanzas y no en Contabilidad **a propósito**: la empresa que usa un SaaS contable
  apaga el módulo CONTABILIDAD y aun así tiene que poder ver y configurar el envío.

## 3. Qué NO se tocó

- **La contabilidad interna.** Siguen el libro diario, el mayor, los estados financieros, el plan de
  cuentas, los periodos y el cierre de ejercicio, y el módulo del plan se sigue llamando
  `CONTABILIDAD`. No se eliminó ninguna tabla ni ruta contable.
- La nomenclatura de tablas, las rutas en inglés y el formato de respuestas: siguen como estaban.
- Del frontend, solo lo que estas cuatro cosas necesitaban. No se tocó ninguna otra pantalla.

## 4. Diferencias con el kit

- **D-43 no se aplicó como lo pide el kit.** El kit la da por cerrada y manda eliminar la
  contabilidad del ERP; `decisiones-y-pendientes.md` la trata como abierta. Mientras esa
  contradicción no se resuelva con quien entregó el kit, quitar el módulo contable sería
  irreversible, así que se hizo la mitad que no destruye nada: el ERP publica los hechos **y**
  mantiene su contabilidad. `Posting` y `Ledger` no están atados al módulo `CONTABILIDAD`, así que
  apagarlo esconde las pantallas pero los hechos siguen saliendo. Cerrar D-43 de verdad será apagar
  un módulo, no una migración.
- **D-48** (contrato del payload con el SaaS contable) sigue abierta: el formato que se envía es el
  asiento cuadrado con sus líneas y su documento, a falta de acordarlo con el otro lado.
- El kit pide una pantalla P-ACC-07 «Integración contable»: ya está, en Finanzas en lugar de Contabilidad, por lo explicado arriba.

## 5. Base de datos

Dos migraciones nuevas, las dos aditivas: `2026_12_11_000300_accounting_sync` y
`2026_12_11_000400_payment_gateways`. **Las corre quien despliegue**, con el usuario dueño de las
tablas (`erp_user`). Ninguna toca tablas existentes ni borra datos.

Después de desplegar hay que regenerar `apps/api/database/schema_reference.sql`.

## 6. Cómo se probó

- **Pruebas nuevas:** `tests/Unit/ClamAvScannerTest.php` (3 casos, con
  `tests/Fixtures/fake-clamd.php` que imita a `clamd`), `tests/Feature/FinanceNubefactTest.php` (6),
  `tests/Feature/AccountingSyncTest.php` (6) y `tests/Feature/PaymentGatewayTest.php` (10). Entre
  ellas: firma mala que no mueve nada, el mismo aviso dos veces que cobra una, importe que no cuadra
  y no registra cobro, un comprobante que no se paga dos veces, y las firmas reales de Izipay
  (HMAC sobre `kr-answer`) y Mercado Pago (manifest `id;request-id;ts` con anti-replay).
- **El antivirus se comprobó de verdad** contra un servidor que imita a `clamd`: archivo limpio de
  100 KB (llega entero, en varios trozos) → `CLEAN`; archivo con amenaza → `INFECTED` con su nombre;
  `clamd` caído → `FAILED`.
- **La suite completa no se corrió.** Se escribió con PHP 8.3 y el proyecto exige 8.4, así que
  `composer install` no se pudo completar. Todos los archivos pasan `php -l`. **Hay que correr
  `php artisan test` antes de desplegar**, sobre todo por la extracción de `PaymentApplication`, que
  toca la ruta del dinero que ya existía.
- **Frontend:** `npx tsc --noEmit` pasa limpio y `npm run lint` da 0 errores (los 20 avisos que
  quedan son previos y de otros archivos). `npm run build` **no se pudo completar**, pero no por
  estos cambios: este entorno no alcanza `fonts.googleapis.com` y el proyecto carga sus fuentes con
  `next/font/google`. Se comprobó guardando los cambios y compilando sin ellos: falla igual.
- **Ninguna pantalla se vio en un navegador.** No hay servidor con base de datos aquí.
- **Ninguna de las cuatro integraciones se probó contra el proveedor real.** Los clientes HTTP se
  escribieron contra la documentación publicada de cada API, no contra una cuenta.

## 7. Pendiente

- **Correr la suite** y las dos migraciones.
- **Nubefact:** contratar, pegar RUTA y token, certificar en BETA y pasar a PRODUCTION. Queda una
  decisión: `fecha_de_emision` va en `d-m-Y` (el formato de su manual), pero su documentación más
  reciente usa `Y-m-d`. Está en la constante `DATE_FORMAT` de `NubefactProvider`, para que sea un
  cambio de una línea si la homologación lo rechaza.
- **ClamAV:** instalar `clamav-daemon` y `clamav-freshclam` en el VPS, medir la RAM antes y después
  (pasos 1 a 3 y 6 de la propuesta), poner `DOCUMENTS_ANTIVIRUS=clamav` y correr `documents:rescan`.
- **Pasarelas:** contratar las que se vayan a ofrecer, pegar sus credenciales y registrar la
  dirección del webhook en el panel de cada proveedor (la da la pantalla). PayPal además necesita el
  id de su webhook. Probar cada una en su entorno de prueba antes de activarla.
- **Revisar las cuatro pantallas en el navegador** con la base al día: es lo único de este trabajo
  que no se pudo comprobar de ninguna forma aquí.
- **Izipay en el portal:** el formulario se dibuja cargando su librería `kr-payment-form` desde la
  dirección de Izipay. Hay que comprobar en un navegador que carga y que el pago de prueba cierra
  bien; si su librería cambió de ruta, es una línea en `PortalPayModal.tsx`.
- **Pagar varios comprobantes de una vez:** hoy el portal paga de uno en uno, porque cada pago queda
  atado a su comprobante. Si se quiere en una sola operación, hay que decidir cómo se reparte.
- **D-43 y D-48:** resolver la contradicción con quien entregó el kit y acordar el payload.
