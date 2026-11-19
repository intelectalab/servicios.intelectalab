# Gestión de servicios

Fecha: 2026-11-19.

## 1. Qué se pidió

Primer punto del cronograma de la revisión, con fecha 25/11: la Gestión de servicios del kit (D-30 a D-33, RN-OPS-11 a 14, pantallas P-OPS-08 a 12 y P-POR-10) sobre la ficha de Proyectos. Comprende:

- fases e hitos con aprobación del cliente en el portal;
- especialistas externos con orden de compra;
- bitácora técnica;
- solicitudes de cambio;
- informes al cliente;
- rentabilidad.

Aprobaste la propuesta con estas decisiones:

- Pestañas nuevas en la ficha, no páginas sueltas.
- El especialista es un **Proveedor**, no un rol nuevo.
- Facturación opcional por hito.
- Sin permisos nuevos.

El prototipo no trae nada de esto: su ficha de proyecto tiene 5 indicadores y 5 pestañas, y su portal no muestra proyectos. Todo sale del kit.

## 2. Qué se cambió

### 2.1. Base (migración `2026_11_19_000200_service_management`)

**Tablas nuevas.** Todas llevan RLS por empresa; la aplicación no las puede borrar.

| Tabla | Para qué |
|---|---|
| `project_phases` | Fases del proyecto, con fechas. Su estado se deduce de sus hitos. |
| `project_milestones` | Hitos: fase, vencimiento, horas estimadas, si exigen la aprobación del cliente, monto a facturar, decisión del cliente y evento facturable. |
| `project_members` | Equipo interno: persona, papel y horas asignadas. Es la única tabla nueva en la que se puede quitar una fila (retirar a alguien del equipo). |
| `project_external_assignments` | Especialistas externos: proveedor, alcance, tarifa por hora o fija, horas estimadas y reales, y orden de compra. |
| `project_technical_logs` | Bitácora técnica. **Solo alta y lectura:** la aplicación no puede cambiar ni borrar un registro. |
| `project_change_requests` | Solicitudes de cambio (`SC-AAAA-NNNN`): impacto en horas y monto, decisión, aplicación y adenda. |
| `project_reports` | Informes al cliente (`INF-AAAA-NNNN`): periodo, resumen, foto de los datos del periodo y PDF enviado. |

**Otros cambios:**

- `purchase_orders.project_id`: el proyecto que paga la orden de compra. Se llena al activar al especialista.
- `projects.alert_hours_at` y `projects.alert_budget_at`: cuándo avisó el proyecto al llegar al 80 % de sus horas o de su presupuesto.

**Lo que garantiza la base:**

- Un hito que exige la aprobación del cliente solo queda Completado con la decisión de una persona del portal (RN-OPS-11).
- Un hito observado lleva motivo, y uno cancelado también.
- Un hito completado o cancelado no vuelve atrás ni cambia su monto.
- Un especialista activo o completado tiene su orden de compra (RN-OPS-12).
- Una orden de compra paga a un solo especialista.
- Activa la asignación, el proveedor, la tarifa y la orden ya no cambian.
- Una solicitud de cambio aprobada la decidió alguien distinto de quien la creó (RN-OPS-13).
- Una solicitud enviada no cambia su impacto.
- Una solicitud rechazada lleva motivo; rechazada o aplicada, no cambia de estado.
- Un informe enviado no se modifica.

### 2.2. Reglas (`Operations/Support/ServiceManagement`)

- **Hitos:** Pendiente → En curso → Completado. Con aprobación del cliente, la ruta es En curso → Por aprobar (cliente) → Completado u Observado; observado, se corrige y se vuelve a enviar.
  - Cancelar es de quien supervisa (`projects.approve`) y pide motivo.
  - Los hitos avanzan con el proyecto en ejecución, como las tareas.
  - Al enviarlo al cliente, este recibe un correo con el enlace a su portal.
- **Facturación por hito:** si el hito tiene monto, al completarse deja **un** evento en Por facturar con IGV (origen «Hito de contrato»), aunque se complete dos veces.
- **Especialistas:**
  - Se proponen con un proveedor activo, en la moneda del contrato.
  - Se activan (`projects.approve`) solo con una orden de compra aprobada del mismo proveedor y moneda que no pague a otro especialista ni a otro proyecto. La orden queda ligada al proyecto.
  - Su costo en la rentabilidad es el **subtotal de su orden de compra**.
- **Bitácora:** la escribe quien gestiona el proyecto o trabaja sus tareas (`projects.manage` o `tasks.manage`), así el técnico registra lo que hizo. Cada registro lleva categoría, minutos e impacto en costo y días, y puede ligarse a un hito o a un especialista del proyecto.
- **Solicitudes de cambio:**
  - Ruta: Borrador → En evaluación → Aprobada → Aplicada, o Rechazada con motivo.
  - Al enviarla, avisa a quienes pueden aprobar.
  - Aprobar, rechazar y aplicar es `projects.approve`, y la aprueba otra persona.
  - Aplicarla suma sus horas al presupuesto de horas y su monto al ingreso del proyecto, una sola vez.
  - Puede llevar una adenda: un archivo con versiones que pasa por `DocumentStore` y el antivirus.
- **Informes:**
  - El borrador guarda una foto del periodo, sin costos: avance, hitos, horas del periodo y acumuladas, entregables, cambios aplicados y trabajo técnico por categoría.
  - Al enviarlo, la pantalla arma el PDF con la marca de la empresa. El PDF queda como documento del proyecto visible en el portal y el cliente recibe un correo.
- **Rentabilidad (RN-OPS-14):** facturado − (horas aprobadas × costo por hora + costos aprobados + especialistas). Lo facturado son los eventos de los hitos, emitidos o por facturar. Se calcula al pedirla, no se guarda.
- **Aviso de consumo:** al aprobar horas o costos, al activar o cancelar un especialista y al aplicar un cambio, el proyecto revisa su consumo. Al llegar al 80 % de las horas o del costo presupuestado avisa una vez a su responsable y a quienes supervisan. Si un cambio amplía el presupuesto y el consumo baja del 80 %, el aviso vuelve a quedar listo.
- **Equipo:** quien está en el equipo ve el proyecto aunque su alcance sea solo lo propio (RN-SEC-04).

### 2.3. Lógica que cambió

- **El margen del proyecto ahora resta los especialistas externos**, en la ficha, en el listado y al ordenar por margen. Antes eran solo horas y costos.

### 2.4. API

Todas las rutas internas cuelgan de `/projects/{project}`, así que el control de ediciones simultáneas del proyecto las cubre. Cada respuesta devuelve la ficha completa, que ahora incluye `service` con fases, hitos, equipo, especialistas, bitácora, cambios, informes y rentabilidad.

| Ruta | Permiso |
|---|---|
| `GET service-options`, `GET external/{a}/purchase-orders`, `GET documents/{d}/url` | `projects.view` |
| `POST logs` | `projects.view` + `projects.manage` o `tasks.manage` |
| `POST/PUT phases`, `POST/PUT milestones`, `milestones/{m}/start · submit · complete` | `projects.manage` |
| `PUT members`, `DELETE members/{m}` | `projects.manage` |
| `POST/PUT external`, `external/{a}/complete · cancel` | `projects.manage` |
| `POST/PUT changes`, `changes/{c}/submit · document` | `projects.manage` |
| `POST/PUT reports`, `reports/{r}/send` | `projects.manage` |
| `milestones/{m}/cancel`, `external/{a}/activate`, `changes/{c}/approve · reject · apply` | `projects.approve` |
| `GET /portal/projects`, `GET /portal/projects/{p}`, `POST /portal/projects/{p}/documents/{d}/url` | sección del portal «Mis proyectos» |
| `POST /portal/milestones/{m}/decision` | sección del portal «Aprobar hitos» |

**Portal:** dos secciones nuevas, que dependen del módulo Proyectos:

- «Mis proyectos»: Portal Admin y Solo lectura.
- «Aprobar hitos»: solo Portal Admin.

En Roles y permisos, la fila «Proyectos» del rol Cliente (Portal) ya dice lo que ve.

**Avisos y correos nuevos** (salen en Administración → Notificaciones):

| Tipo | Aviso |
|---|---|
| Interno | Solicitud de cambio por evaluar |
| Interno | El cliente decidió un hito |
| Interno | Proyecto cerca de su presupuesto |
| Correo al cliente | Hito por aprobar |
| Correo al cliente | Informe de avance del proyecto |

### 2.5. Pantallas

**Ficha del proyecto.** Conserva los 5 indicadores y las 5 pestañas del prototipo, y suma otras cinco:

- Plan, después de Tareas.
- Equipo y especialistas, Bitácora, Cambios e Informes, antes de Resumen y estados.

Con 10 pestañas, a 1366 px bajan a una segunda línea en vez de esconderse a la derecha. Es la opción `wrap` de `Tabs`; las demás pantallas no cambian.

| Pestaña | Qué trae |
|---|---|
| Plan | Tarjetas de fases (estado, fechas, hitos completados y barra) y tabla de hitos (fase, vencimiento en rojo si pasó, si aprueba el cliente y quién decidió, monto y si ya se facturó, estado y acciones). Aviso cuando hay hitos esperando al cliente. |
| Equipo y especialistas | Equipo interno (papel, horas asignadas, horas aprobadas en rojo si pasan lo asignado, costo por hora) y especialistas (tarifa, estimado, real según la orden de compra, enlace a la orden, estado). Activar abre la elección de la orden de compra aprobada. |
| Bitácora | Filtro por categoría, totales de horas e impactos del filtro, y registros con causa raíz y solución. |
| Cambios | Solicitudes con su impacto, quién registró, decidió y aplicó, y la adenda descargable. |
| Informes | Borrador editable, vista previa del PDF, envío al cliente y PDF enviado. Dice a quién se envió. |
| Resumen y estados | Tarjeta nueva **Rentabilidad**, movible como las otras: facturado (emitido y por facturar), costos por tipo, rentabilidad, margen esperado y barras de horas y presupuesto consumidos con la marca del 80 %. «Presupuesto vs real» suma la fila Especialistas externos. |

Toda tabla nueva tiene «Exportar a Excel» y CSV al pie (permiso `projects.export`, queda en auditoría). Cada movimiento sale en el historial del proyecto con su texto.

**Portal → Mis proyectos.**

- La lista son tarjetas con avance, hitos, horas usadas frente a contratadas y cuántos hitos esperan aprobación.
- La ficha muestra:
  - fases e hitos, con Aprobar u Observar; observar exige el motivo y el botón no se habilita sin él;
  - entregables aprobados, con descarga;
  - informes enviados, con su PDF.
- Al aprobar un hito con monto, el cliente ve cuánto se facturará.
- Sin costos internos ni bitácora.

**De paso (pendiente 5):** el historial de la cotización ya dice «Nivel de autorización aprobado» y los otros tres textos de autorización, en vez del código. Faltaban en la lista de textos de la web (`lib/commercial.ts`).

## 3. Qué NO se tocó

- Tareas, horas, costos, entregables y estados del proyecto siguen igual.
- El listado de Proyectos solo cambia el margen (ahora resta especialistas).
- La pantalla de Órdenes de compra no muestra todavía el proyecto ligado (ver Lo que queda).

## 4. Diferencias con el kit y con el prototipo

| Kit | Aquí | Por qué |
|---|---|---|
| Páginas aparte (`/plan`, `/especialistas`, `/bitacora`…) | Pestañas de la ficha | Lo aprobaste: todo el expediente en un lugar y la forma del prototipo intacta |
| Especialista = identidad con rol SPECIALIST | Un Proveedor de Clientes y actores | La orden de compra ya exige proveedor; así no se duplica la identidad |
| Todo con `projects.edit` | `projects.manage` para gestionar, `projects.approve` para decidir, bitácora también con `tasks.manage` | Con la matriz del kit, Gerencia no podía aprobar cambios ni activar especialistas |
| Las transiciones del cliente también en la máquina interna | Solo desde el portal, y la base lo exige | RN-OPS-11 / D-31 |
| No define cómo se factura un hito | Monto opcional por hito y un evento al completarse | Estaba en tus pendientes de Finanzas |
| Fases con estado manual | Estado deducido de sus hitos | Así no se contradicen |
| Lista general de solicitudes de cambio | Solo dentro de cada proyecto | Se puede agregar al menú si hace falta |

## 5. Pruebas

- `ServiceManagementTest`: 4 pruebas y 153 aserciones. Cubren:
  - hitos que solo decide el portal y que la base no deja completar desde el sistema;
  - que Solo lectura ve pero no decide;
  - observar con motivo y volver a enviar;
  - un solo evento por hito (300 + IGV y 1000 + IGV);
  - lo facturado en la rentabilidad, sin costos en el portal;
  - la segregación de las solicitudes de cambio, en la API y en la base, y que aplicarla sube horas e ingreso;
  - especialista sin orden, con orden en borrador o de otro proveedor (rechazado), activación con la buena y el margen con el especialista;
  - la bitácora que la base no deja cambiar ni borrar;
  - que el técnico ve el proyecto solo estando en el equipo;
  - el aviso del 80 %;
  - el informe que solo se envía en PDF, queda en el portal y no cambia;
  - que todo movimiento tiene su texto en el historial.
- `MessagingTest` actualizado: ahora hay 31 plantillas de correo (5 nuevas).
- Batería completa en verde. Web: tipos y lint sin errores.
- `schema_reference.sql` se regeneró, con los comentarios de las tablas y el bloque de planes del repositorio. Se restaura limpio en una base vacía, como en el CI.
- **En el navegador**, con revisión (Administrador), operaciones (otra persona para aprobar) y portal.revision (Portal Admin), sobre `PRY-2026-0003` de Tenant AB:
  - Se crearon desde los formularios:
    - 2 fases y 3 hitos, uno sin aprobación (S/ 300) y dos con aprobación (S/ 500 y S/ 1 200);
    - 2 personas en el equipo;
    - 1 especialista (20 h × S/ 60), activado con la `OC-2026-0001`;
    - 2 registros de bitácora;
    - 1 solicitud de cambio (12 h, S/ 1 800);
    - 1 informe.
  - El primer hito se completó y quedó por facturar (S/ 354).
  - El segundo se envió al cliente; el cliente lo observó con motivo; se reenvió y el cliente lo aprobó. Quedó por facturar (S/ 590) y la fase 1 pasó a Terminada.
  - La solicitud de cambio: quien la registró no pudo aprobarla; Operaciones la aprobó y la aplicó. El margen pasó de −S/ 847,50 a S/ 952,50, cuadrado a mano: (450 + 1 800) − 1 297,50.
  - Rentabilidad: facturado S/ 300 − costo S/ 1 297,50 = −S/ 997,50 (−333 %), con el aviso de presupuesto. Se cuadró a mano.
  - El PDF del informe se revisó (marca de la empresa, hitos, resumen, entregables y trabajo técnico). En el portal se ve y su enlace temporal responde.
  - Llegaron los avisos internos a quien correspondía.
  - A 1366 px y a 375 px (ficha y portal), sin desborde.

## 6. Lo que queda

- **En el servidor:** la migración corre al desplegar.
- **En local:** con el correo caído, cada acción que manda correo tarda lo que tarda en fallar el SMTP, porque `php artisan serve` espera eso antes de cerrar la respuesta. Con dos destinatarios (envío del informe), el proxy de Next cortó una respuesta. El informe quedó enviado y la ficha ahora se vuelve a pedir si la respuesta llega cortada. En el VPS (php-fpm) el envío sale después de responder.
- Mostrar el proyecto en la ficha y en el listado de Órdenes de compra.
- Portal del especialista externo (D-29 del kit): hoy registra la bitácora el equipo del proyecto.
- La adenda queda en la solicitud de cambio; no modifica el contrato.
- Aviso push al celular por «hito por aprobar»: va con el portal instalable (04/12).
