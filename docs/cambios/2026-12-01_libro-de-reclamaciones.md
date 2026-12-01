# Libro de Reclamaciones real

Fecha: 2026-12-01.

## 1. Qué se pidió

En la revisión de la landing se encontró que el Libro de Reclamaciones solo aparentaba funcionar: mostraba un código «LR-2026-####» al azar y no registraba la hoja. Es una obligación legal (Ley 29571 y su reglamento), así que la usuaria pidió resolverlo primero.

## 2. Qué se cambió

### 2.1. Base (migración `2026_12_01_000300`)

- **Tabla `complaint_sheets`** (de la plataforma; la usa el usuario de la consola, `erp_app` no tiene acceso). Cada hoja guarda:
  - su número correlativo y su código (`LR-AAAA-000001`);
  - los datos del proveedor tal como estaban al registrarla (razón social, RUC y dirección);
  - los del consumidor (nombre, documento, correo, teléfono, domicilio y apoderado);
  - el bien contratado (servicio, monto y descripción);
  - el tipo (Reclamo o Queja), el detalle y el pedido;
  - la fecha límite de respuesta;
  - la respuesta y su fecha, y las fechas de envío de la copia y de la respuesta;
  - la huella de la dirección IP (con la clave de la app, no la dirección tal cual) y el navegador.
- **Lo que garantiza la base:**
  - la hoja registrada no se modifica: solo se agrega la respuesta, una vez;
  - la respuesta enviada no cambia;
  - ninguna hoja se borra (el reglamento pide conservarlas al menos 2 años);
  - el estado «Respondida» exige respuesta y fecha.
- **Número sin saltos:** se asigna con el libro bloqueado mientras se registra, así dos hojas a la vez no comparten número.

### 2.2. Plazo y correos

- **Plazo:** 15 días hábiles desde el registro, sin sábados, domingos ni feriados nacionales. Usa la misma lista de feriados del reloj de SLA (`SlaCalendar::DEFAULT_HOLIDAYS`, hoy con 2026 y 2027).
- **Datos del proveedor y plazo:** en `config/complaints.php`, cambiables por `.env` (`COMPLAINTS_PROVIDER_NAME`, `_RUC`, `_ADDRESS`, `_RESPONSE_DAYS` y `_NOTIFY_EMAIL`).
- **Al registrar:** sale la copia de la hoja al consumidor y un aviso a los superadmins. Al responder, sale la respuesta.
- **Si el correo falla** (como hoy en producción), la hoja igual se registra, el consumidor descarga su constancia en PDF, y la consola permite reenviarle la copia o la respuesta cuando el correo vuelva.

### 2.3. API

| Ruta | Para qué |
|---|---|
| `GET /v1/public/complaints/info` | Proveedor y plazo, para la cabecera del formulario |
| `POST /v1/public/complaints` | Registrar la hoja: con declaración obligatoria y campo trampa contra robots; como máximo 5 cada 10 minutos por dirección |
| `POST /v1/public/complaints/lookup` | Consultar con el código y el número de documento. Si no coinciden, responde igual que si la hoja no existiera |
| `GET /v1/superadmin/complaints`, `GET …/{id}` | Bandeja y ficha (con «vencida» calculado en Lima) |
| `POST …/{id}/respond`, `POST …/{id}/resend` | Responder una vez (queda en la auditoría de la plataforma) y reenviar el correo |

### 2.4. Landing

El formulario del Libro de Reclamaciones (botón flotante y pie de página) queda así:
- **Proveedor:** muestra los datos de la configuración; el número se asigna al registrar.
- **Al registrar:** guarda la hoja en el sistema y muestra el código real, si salió la copia por correo y hasta cuándo se responde.
- **«Descargar constancia (PDF)»:** la hoja completa, que es la copia del consumidor.
- **«Consultar una hoja»:** con el código y el documento, muestra el estado, la respuesta y la constancia.

### 2.5. Consola → Libro de Reclamaciones

- **Indicadores:** pendientes, que vencen en 3 días o menos, vencidas y respondidas.
- **Pestañas** Pendientes, Respondidas y Todas, con búsqueda y exportación.
- **Ficha de la hoja:**
  - la hoja completa;
  - un aviso si la copia no llegó por correo;
  - la respuesta, que no se puede cambiar después;
  - «Responder y enviar», «Reenviar copia/respuesta» y la constancia en PDF.

## 3. Cómo se probó

- **`ComplaintsBookTest`** (3 pruebas, 38 comprobaciones):
  - el plazo: del lunes 30/11/2026 al 23/12, sin el 8, el 9 ni el 25 de diciembre;
  - la declaración obligatoria y el campo trampa;
  - el número correlativo;
  - la copia al consumidor y el aviso al superadmin;
  - la consulta, que no revela si el código existe;
  - la respuesta única (409 al repetir) y su correo;
  - la base rechaza modificar la hoja, cambiar la respuesta o borrarla; `erp_app` no la lee;
  - con el correo caído, la hoja igual se registra.
- **Navegador**, con el correo local pasado a `log` solo durante la prueba (el `.env` volvió a quedar idéntico):
  - registro con el código LR-2026-000001 y plazo al 24/12/2026;
  - copia y aviso en el log;
  - constancia en PDF descargada y revisada;
  - consulta con el documento correcto, y rechazo con otro.
- **En la base local quedó esa hoja de prueba** (LR-2026-000001): por diseño no se puede borrar. En producción la numeración empieza de cero en su propia base.
- **La bandeja de la consola** no se probó en el navegador, por falta de sesión de superadmin. La cubren las pruebas de la API.

## 4. Despliegue (2026-12-01)

- **Lo que se subió:** GitHub y el servidor quedan en `5678ea5`, junto con el blog. `deploy.sh` respaldó antes de actualizar (`/root/backups/erp/20261201_091327_antes_deploy_deea912`), corrió la migración `2026_12_01_000300` y recompiló la web.
- **Lo que se comprobó después:**
  - `GET /v1/public/complaints/info` responde con el proveedor y el plazo de 15 días;
  - la bandeja de la API responde 401 sin sesión, y la pantalla de la consola pide sesión;
  - la landing tiene el formulario nuevo, con la consulta;
  - sin errores en el log de la API después del despliegue;
  - de los procesos pm2, solo se reinició el del ERP.
- **No se registró ninguna hoja de prueba en producción:** la primera quedaría para siempre con el número 1. Se prueba con una hoja real o se acepta que la primera sea de prueba.

## 5. Pendiente

- **El correo de la plataforma.** Mientras siga caído, ni la copia ni la respuesta llegan por correo: hay que reenviarlas desde la consola cuando vuelva. El consumidor tiene la constancia en PDF.
- **Revisar con legal los datos del proveedor**: la dirección hoy dice «Lima, Perú», y el reglamento pide la dirección del establecimiento. Se cambia en el `.env` del servidor (`COMPLAINTS_PROVIDER_ADDRESS`).
- **Agregar los feriados de 2028** a la lista antes de fin de 2027.
