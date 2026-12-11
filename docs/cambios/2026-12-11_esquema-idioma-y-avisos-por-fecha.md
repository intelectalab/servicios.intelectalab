# Un solo dump de esquema, mensajes en castellano y avisos por fecha

Fecha: 2026-12-11.

## 1. Qué se pidió

Tres pendientes concretos de [decisiones-y-pendientes.md](../decisiones-y-pendientes.md), los que no
dependían de contratar un proveedor ni de tomar una decisión de negocio.

## 2. Qué se cambió

### Un solo `schema_reference.sql`

Había dos archivos con el mismo nombre y distinto contenido: el de `apps/api/database/` al día con
217 tablas (es el que carga el CI) y el de la raíz atrasado a cerca del 2026-11-02, con 120. El
paso 2 de instalación del README mandaba restaurar **el de la raíz**, así que quien instalaba de
cero arrancaba sin doce módulos.

- Se eliminó `database/schema_reference.sql` (era lo único que quedaba en esa carpeta).
- El README ahora apunta a `apps/api/database/schema_reference.sql`, y su árbol de carpetas ya no
  menciona un `database/` en la raíz que no existe.
- En `decisiones-y-pendientes.md`, la línea que decía que el dump estaba «al día» ahora aclara de
  cuál de los dos hablaba.

### Mensajes de validación en castellano

No existía la carpeta `lang/` y `APP_LOCALE` era `en`, así que cualquier campo sin mensaje propio le
respondía al usuario en inglés en medio de una pantalla en castellano.

- `lang/es/validation.php` (nuevo): las reglas traducidas, las ocho que cambian según el tipo del
  campo en sus cuatro formas (número, texto, archivo, lista), y los nombres de los 40 campos que
  más aparecen, para que el mensaje diga «Falta el RUC» en lugar de «Falta tax_identifier».
- `config/app.php` y `.env.example`: `APP_LOCALE=es` por omisión. **El respaldo se queda en inglés a
  propósito**: si a una clave le falta traducción es mejor que salga el texto de Laravel que la
  clave cruda en pantalla.
- Los mensajes propios que cada controlador pasa a `validate()` siguen mandando; esto es el
  respaldo de los que no lo tienen.

### Avisos por fecha

La lista pedía «SLA por vencer, vencimientos de contratos y garantías, renovaciones, cobranza,
recordatorios de actividades, arqueo con diferencia». Al revisarlo, cuatro de esos seis ya estaban
y la lista estaba atrasada:

| Aviso | Estado real |
| --- | --- |
| SLA por vencer | Ya estaba: `sla:watch`, cada minuto |
| Cobranza | Ya estaba: `collections:run`, diario |
| Arqueo con diferencia | Ya estaba, y no es un aviso por fecha: avisa al registrar el arqueo |
| Cotizaciones vencidas | Ya estaba: `quotations:expire` |
| **Contratos por vencer y renovaciones** | **Nuevo** |
| **Recordatorios de actividades** | **Nuevo** |
| Vencimiento de garantías | **No se hizo**: necesita una decisión (ver el punto 4) |

- `app/Console/Commands/RunDateReminders.php` (nuevo, `reminders:run`, diario a las 07:00 de Lima):
  - **Contratos por vencer**: contrato en estado `ACTIVE` cuyo `end_date` cae dentro de los
    próximos 30 días (`--days` lo cambia). Avisa a quien tiene `contracts.manage`. Es también el
    aviso de renovación: se renueva antes de que termine.
  - **Actividades del CRM**: actividad con fecha, sin completar, que vence hoy o ya venció. Avisa
    solo a quien la tiene a su cargo, con título distinto según si vence hoy o ya pasó.
- `app/Services/MessageCenter.php`: los eventos `contract.expiring` y `activity.due` en el catálogo,
  para que la pantalla de Notificaciones los muestre con nombre.
- `routes/console.php`: la tarea programada.

**No repite avisos.** Antes de mandar uno comprueba en `notifications` si ya salió ese mismo evento
para ese mismo registro. Importa porque corre todos los días y un contrato sigue por vencer durante
semanas: sin esto, el usuario recibiría el mismo aviso 30 veces.

## 3. Qué NO se tocó

- Ninguna tabla: no hay migraciones. El control de avisos repetidos usa `notifications`, que ya
  guarda el evento y el enlace, en lugar de agregar columnas.
- Ninguna pantalla. El aviso aparece en Notificaciones, que ya existe.
- El contenido del dump de `apps/api/database/`: solo se eliminó la copia atrasada de la raíz.

## 4. Lo que quedó fuera a propósito

**El vencimiento de garantías.** `warranty_policies` guarda la duración en días, pero el sistema no
guarda en ningún lado desde cuándo corre la garantía de un servicio ya entregado: no hay una columna
con esa fecha. Para avisar habría que definir primero cuál es (¿el cierre de la orden de trabajo?,
¿la emisión del comprobante?, ¿la conformidad del cliente?) y guardarla. Eso es una decisión de
negocio y una migración, no algo que una tarea programada pueda suponer. Queda anotado en los
pendientes.

## 5. Base de datos

Sin migraciones. Nada que correr al desplegar.

## 6. Cómo se probó

- `tests/Feature/ValidationLanguageTest.php` (nuevo, 6 casos): el idioma por omisión, que las 36
  reglas que el código usa de verdad están traducidas, que las 8 por tipo lo están en sus cuatro
  formas, que el mensaje sale armado con el nombre del campo («El importe tiene que ser un número»,
  «Falta el RUC»), y que ningún mensaje quedó con un marcador que Laravel no sabe reemplazar.
- `tests/Feature/DateRemindersTest.php` (nuevo, 6 casos): el aviso de contrato con su cliente y sus
  días restantes; que **no se repite** al correr otra vez; que no avisa fuera de la ventana ni de
  contratos en borrador o terminados; que la actividad avisa solo a su responsable; que no avisa las
  completadas, las futuras ni las sin responsable; y que una empresa no recibe los avisos de otra.
- Todos los archivos pasan `php -l`, y el archivo de idioma se cargó y se comprobó que arma bien los
  mensajes.
- **La suite no se corrió**: este entorno tiene PHP 8.3 y el proyecto exige 8.4. Hay que correr
  `php artisan test` antes de desplegar.

## 7. Pendiente

- Correr la suite.
- Si se usa `config:cache` en el VPS, volver a generarla después de desplegar: `APP_LOCALE` cambió
  de valor por omisión.
- Decidir desde cuándo corre una garantía, para poder avisar de su vencimiento.
