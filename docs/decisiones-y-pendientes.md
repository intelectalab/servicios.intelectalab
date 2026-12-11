# Decisiones y pendientes

Estado al 2026-11-02: todas las pantallas del menú del prototipo construidas (salvo "Flujos end-to-end"); ver Pendientes al final. Antes, al 2026-10-14 (con el CRM completo, la pantalla Auditoría, Operaciones completo (con la pantalla de plantillas de checklist) y Finanzas completo: Por facturar, Comprobantes, Cuentas por cobrar, Cobros, Recurrencia, Bancos y caja, Facturación electrónica y Monedas y tipo de cambio, Compras: Órdenes de compra, Comprobantes de proveedor y Cuentas por pagar, y Contabilidad: Libro diario, Mayor y balance, Estados financieros, Centros de costo y presupuestos y Plan de cuentas y periodos, con cierre de ejercicio; y desde el 2026-10-15 Soporte: Tickets y SLA, Garantías y Calendario laboral y SLA).

## Decisiones tomadas

### Kit de desarrollo (2026-10-08)
- El kit (`kit/`, fuera del repositorio) es una **guía**: no se cumple tal cual. Se mantiene lo construido y se toma lo que suma. Comparación en [comparacion-con-el-kit.md](comparacion-con-el-kit.md).
- Lo que choca con decisiones ya tomadas **se queda como está**: colores del logo, rutas en inglés, código al correo, módulo fuera de plan con candado, tarjetas movibles, orden en página, precio de catálogo en soles, registro público de empresas, landing en `/`, planes con suscripciones, una orden por contrato.
- Orden de trabajo: 1) riesgos de hoy, 2) alcance en permisos y protecciones (envíos repetidos, ediciones simultáneas), 3) pantallas que faltan de fundaciones.
- Todo cambio debe buscar la protección del sistema.

### Protecciones (2026-10-08)
- Toda tabla con datos de una empresa lleva su regla de aislamiento en la base, también las que cuelgan de otra (`persons`, `organizations`).
- La auditoría es de solo alta y lectura para la aplicación; el catálogo de permisos, de solo lectura.
- **Tablas de plataforma** (2026-11-01, [cambios/2026-11-01_tablas-de-plataforma-protegidas.md](cambios/2026-11-01_tablas-de-plataforma-protegidas.md)): el catálogo de módulos es de solo lectura para la aplicación. Planes y suscripciones no se borran, y solo se crean o cambian dentro de una sesión de superadmin vigente y verificada (`App\Services\PlatformWrites`; lo exige un trigger de la base). Sin esa sesión solo entra la primera suscripción de una empresa nueva, con un plan activo y público y una vigencia de un año como mucho (el registro público). Todo código nuevo de la consola que escriba en esas tablas va dentro de `PlatformWrites::run`.
- Un permiso solo vale si la empresa tiene su módulo: lo comprueba la API (`CheckPermission`), no solo el menú.
- El alta de identidades es solo por `/parties`. Las altas de `/customers`, `/suppliers` y `/employees` están desactivadas.
- Contraseñas con Argon2id; cambiar o restablecer la contraseña cierra las otras sesiones; sin acceso vigente a una empresa no hay sesión.
- Lo que la base puede garantizar (una cotización, un contrato) se garantiza en la base, además de en el código.
- Ediciones simultáneas: los registros editables llevan `lock_version`; la web envía `If-Match` y la API responde 409 si otra persona lo cambió (`CheckRecordVersion`). Toda tabla nueva que se edite desde una ficha debe llevar `lock_version` y su entrada en ese control.
- Envíos repetidos: las altas y conversiones llevan `Idempotency-Key` (`Idempotency`); lo pone solo el cliente `lib/api.ts`.

### Alcance en los permisos (2026-10-08)
- Un rol define qué puede hacer (permisos) y qué registros alcanza (alcance): **Propios, Equipo, Sede o Toda la empresa**. Se elige por rol y por recurso en Roles y permisos. Detalle en [cambios/2026-10-08_alcance-en-permisos.md](cambios/2026-10-08_alcance-en-permisos.md).
- Aplica a Cotizaciones, Contratos, Órdenes, Solicitudes del portal, Leads, Oportunidades, Actividades, Servicios contratados, Órdenes de trabajo y, desde el 2026-10-13, Proyectos, Horas, Costos, Agenda, Facturación, Cuentas por cobrar, Cobros y Servicios recurrentes. Bancos y caja y Facturación electrónica no llevan alcance. En los demás recursos, quien tiene el permiso ve toda la empresa.
- Fuera de alcance = "no existe" (404), igual que un registro de otra empresa.
- Reparto: Ventas, lo propio (la bandeja de solicitudes, completa); Gerencia y Administrador, toda la empresa. El Administrador no se recorta.
- Rol nuevo o sin alcance definido: solo lo propio. Sin equipo o sin sede asignados, el alcance se queda en lo propio. Un documento sin sede no se abre a todas las sedes.
- Un contrato o una orden también es "propio" de quien hizo la cotización de origen. El documento nace en la sede de quien lo crea y contrato y orden heredan la de la cotización.
- Una solicitud del portal sin tomar la ve quien pueda atenderla; quien la toma, cotiza o rechaza queda como responsable.
- El filtro lo aplican solos los modelos (`ScopedByAccess`), no cada controlador. Todo modelo nuevo que deba respetar el alcance usa ese trait, declara su recurso y se añade a `AccessScope::RESOURCES` y al CHECK de `role_scopes`.
- Sedes y equipos se gestionan en Usuarios (pestañas); no se borran, se desactivan. Un equipo por persona. **Una sede principal y, si hace falta, sedes adicionales** (2026-10-08, [cambios/2026-10-08_sedes-adicionales.md](cambios/2026-10-08_sedes-adicionales.md)): lo que la persona crea nace en la principal; las adicionales solo amplían lo que ve con el alcance "Sede" y requieren tener principal.
- En Contratos y Órdenes, **Crear** es un permiso aparte de Gestionar (`contracts.create`, `orders.create`): Ventas genera el contrato y la orden de su cotización aprobada, pero no los edita ni les cambia el estado. Quien gestionaba conserva crear.
- La vista del cliente entrega cada parte (comprobantes y saldo, tickets, órdenes de trabajo, leads) solo con el permiso de ver de su módulo y si la empresa lo tiene; la pestaña sin permiso no se esconde, muestra el candado. Para decidirlo dentro de una pantalla se usa `CheckPermission::granted`.

### CRM (2026-10-08)
- Se construyó por partes: Leads y Pipeline de oportunidades ([cambios/2026-10-08_crm-leads-y-pipeline.md](cambios/2026-10-08_crm-leads-y-pipeline.md)) y, el 2026-10-09, Actividades, Campañas y Puntuación de leads ([cambios/2026-10-09_crm-actividades-campanas-puntuacion.md](cambios/2026-10-09_crm-actividades-campanas-puntuacion.md)).
- Permisos por recurso con Ver y Gestionar (`leads.*`, `opportunities.*`), como en Comercial; reemplazan a `crm.*`. Calificar un lead y crear su oportunidad pide `opportunities.manage`.
- Leads y Oportunidades respetan el alcance del rol. "Propio" es lo que la persona lleva como responsable. Ventas, lo propio; Gerencia y Administrador, toda la empresa.
- El cliente no nace del lead: se crea o se reutiliza al **convertir la oportunidad ganada**, con el mismo control de duplicados de Clientes y actores. Dar de alta la organización o agregarle el rol Cliente pide además `core.manage`; convertir con un cliente que ya existe, no. Ventas tiene `core.manage` (lo pediste el 2026-10-08), así que también gestiona Clientes y actores.
- En Clientes y actores, **Eliminar** es un permiso aparte de Gestionar (`core.delete`): eliminar datos de contacto y columnas personalizadas. Como en el prototipo, Ventas crea y edita identidades pero no elimina. Quien gestionaba conserva eliminar.
- La ruta que convertía un lead directo en cliente está desconectada (su código sigue en el controlador).
- Lo que la base garantiza: una oportunidad por lead, una conversión por oportunidad, descartar con motivo, ganar con evidencia, perder con motivo. El registro de conversiones es de solo alta y lectura para la aplicación.
- La oportunidad sigue siendo de quien llevaba el lead, la cree quien la cree. Lead y oportunidad nacen en la sede de su responsable.
- Embudo y fuentes: los del prototipo, creados la primera vez que la empresa entra al CRM. Monto de la oportunidad solo en soles.
- Tablero (kanban): pieza compartida `components/ui/kanban.tsx`; cada tarjeta trae "Mover a…" porque en teléfono no se arrastra. La vista elegida (tabla o tablero) se recuerda en el navegador.
- **Actividades** (2026-10-09): se atan a un lead o a una oportunidad (no a los dos) y llevan alcance por rol; "propio" es lo que la persona registró y lo de los leads y oportunidades que lleva. Se editan mientras están pendientes; una realizada se reabre antes. No se eliminan. "Hoy" en sus indicadores y en su tablero es el día de quien mira.
- **Campañas** (2026-10-09): quien las ve, ve todas; sus miembros y resultados se cuentan sobre los leads y oportunidades que el rol alcanza. Cancelar pide motivo. El consentimiento se registra por miembro y la campaña decide si lo exige (por defecto, sí). Excluir no borra. Un lead conserva su primera campaña como campaña de origen.
- **Puntuación de leads** (2026-10-09): criterios fijos (los del prototipo, en `App\Modules\Crm\Support\LeadScoring`); cada empresa cambia solo los puntos (−50 a 50). Se recalcula al crear o editar el lead, al registrarle una actividad, al asociarlo o excluirlo de una campaña y al guardar las reglas. Recalcular no cuenta como una edición del lead. Cambiar las reglas es un permiso propio (`scoring.manage`): en el prototipo lo tenía Ventas con "editar leads"; aquí solo el Administrador.
- Permisos nuevos del módulo CRM: `activities.*` y `campaigns.*` (Ver, Gestionar, Exportar) y `scoring.manage`. Reparto del prototipo: Gerencia ve actividades y ve y exporta campañas; Ventas gestiona sus actividades y ve campañas.

### Operaciones (2026-10-12)
- Se construye por partes, en el orden del kit. Hecho: Servicios contratados y Órdenes de trabajo ([cambios/2026-10-12_operaciones-servicios-contratados-y-ot.md](cambios/2026-10-12_operaciones-servicios-contratados-y-ot.md)) y Proyectos y Horas y costos ([cambios/2026-10-13_operaciones-proyectos-horas-y-costos.md](cambios/2026-10-13_operaciones-proyectos-horas-y-costos.md)). Hechas también Agenda y la App del técnico.
- Permisos por recurso: `contracted_services.*` (Ver, Gestionar, Exportar) y `work_orders.*` (Ver, Crear, Gestionar, Aprobar, Exportar). Los dos cuelgan del módulo Órdenes de trabajo del plan. El `operations.*` anterior queda para tareas, horas, recursos y plantillas, que aún no tienen pantalla.
- **Asignar el técnico y revisar el checklist** es `work_orders.approve`, aparte de ejecutar (`work_orders.manage`): el técnico ejecuta, no se reasigna ni se aprueba. Asignar al crear la orden pide ese mismo permiso.
- **Técnico** no es un rol fijo: se puede asignar una orden a cualquier persona con acceso vigente cuyo rol tenga `work_orders.manage`.
- Alcance: una orden de trabajo es "propia" de quien la tiene asignada y de quien la creó; un servicio contratado, de su responsable y de quien vendió su contrato. El servicio hereda responsable y sede del contrato; la orden, la sede de su servicio.
- Una orden de trabajo nace siempre de un servicio contratado activo (más adelante, también de un ticket). No se crea con un cliente suelto.
- El técnico no recibe dos órdenes que se crucen: asignar, crear con técnico y mover la fecha validan su agenda contra sus órdenes asignadas o en ejecución de toda la empresa; una orden sin hora de fin ocupa dos horas. El choque bloquea.
- El checklist de una orden es una copia de la plantilla elegida al crearla. Completar la orden exige sus ítems obligatorios. Con ellos marcados queda Completado y se aprueba o se devuelve (con motivo); aprobado, no cambia. **Quien ejecuta la orden no aprueba su checklist**, salvo que la empresa desactive la segregación de funciones (el mismo ajuste de las cotizaciones).
- Un servicio contratado solo se activa o reactiva con su contrato vigente, y no se completa ni se cancela con órdenes de trabajo abiertas. Activar uno recurrente crea su instancia recurrente una sola vez; la instancia sigue al servicio.
- Lo que la base garantiza: motivo en suspender, bloquear y cancelar; técnico en una orden asignada o en ejecución; una instancia recurrente por servicio; los ítems de un checklist no se borran.
- La ficha del servicio contratado es una ventana sobre el listado; la de la orden, una página con tarjetas movibles.
- Quien no puede abrir la pantalla de inicio (Clientes y actores) va a la primera pantalla del menú que su rol sí abre.
- **Proyectos** (2026-10-13): nacen de un servicio contratado activo; su ingreso es lo pactado en ese servicio. Cerrar exige tareas cerradas y entregables aprobados, y es un permiso aparte (`projects.approve`). El margen usa solo horas y costos aprobados, y es un dato del proyecto: quien lo ve, ve su margen aunque no alcance cada registro.
- **Trabajar las tareas** (`tasks.manage`) es un permiso aparte de gestionar el proyecto (`projects.manage`): quien ejecuta no pausa, cancela ni cambia el presupuesto. Las tareas se mueven solo con el proyecto en ejecución; un control obligatorio impide darla por hecha.
- **Entregables:** sin documento no pasan a revisión; el documento es el archivo subido (ver Archivo del entregable). Gestionar y revisar son permisos distintos.
- **Horas:** cada quien registra las suyas; no se solapan; un registro dura como mucho 12 horas; **nadie aprueba sus propias horas, sin excepción**. No se editan ni se borran: rechazadas, se registran de nuevo. Toman el costo por hora de la persona (Usuarios) al registrarse.
- **Costos:** siempre de un proyecto. Quien lo registró no lo aprueba, salvo que la empresa desactive la segregación de funciones.
- Alcance: un proyecto es "propio" de quien lo lleva, de quien lo creó y de quien tiene una tarea suya; las horas, de quien las trabajó; un costo, de quien lo registró.
- Módulos del plan: proyectos, tareas y entregables en Proyectos; horas y costos en Timesheets.
- **Ficha del proyecto** (2026-10-13, [cambios/2026-10-13_proyecto-ficha-con-pestanas.md](cambios/2026-10-13_proyecto-ficha-con-pestanas.md)): sigue la forma del prototipo, con cinco indicadores y pestañas a todo el ancho; las tarjetas movibles quedan solo dentro de "Resumen y estados". El listado conserva tablero y tabla. Regla general: la disposición del prototipo manda y las reglas propias (tarjetas movibles, tabla) se aplican encima sin cambiarla.
- **Archivo del entregable** (2026-10-13): el documento de un entregable es un archivo subido, con versiones que no se destruyen; lo guarda `App\Modules\Documents\Support\DocumentStore` (lista cerrada de tipos, huella comprobada, carpeta por empresa, descarga con enlace temporal). Adjuntar pide `deliverables.manage` y descargar `deliverables.view`, no los permisos de Documentos. Desde el 2026-10-22 pasa por el antivirus (simulado por ahora: ver Documentos). Todo archivo nuevo que se adjunte a un registro debe pasar por esa pieza.
- **Agenda** (2026-10-13, [cambios/2026-10-13_operaciones-agenda.md](cambios/2026-10-13_operaciones-agenda.md)): vista semanal del prototipo y, encima, vista de mes, filtro por persona (por la API), cancelados ocultos y un color por persona (nunca verde, rojo ni ámbar, que son estados); sin tabla ni exportar. Las órdenes de trabajo programadas se leen de sus propias órdenes, no se copian. Un cruce de horario **avisa** al agendar un evento (se puede guardar igual y queda en auditoría) y **bloquea** al asignar una orden de trabajo. Cancelar pide motivo; los eventos no se borran. Permisos `agenda.view`, `agenda.create` y `agenda.manage` bajo el módulo Agenda del plan; un evento es "propio" de su responsable y de quien lo agendó. El aviso de cruce no dice con qué choca si quien agenda no puede verlo.
- **App del técnico** (2026-10-13, [cambios/2026-10-13_operaciones-app-del-tecnico.md](cambios/2026-10-13_operaciones-app-del-tecnico.md)): aplicación web instalable dentro de este proyecto (`/campo`), no una app de tienda. Conserva todo lo del prototipo. Sin conexión, los cambios se guardan en el teléfono y se sincronizan a mano, en orden, por las rutas normales de la orden de trabajo; decide el estado de la orden, no que otra persona la haya editado; lo rechazado queda en el historial de la orden. La ubicación de la visita son coordenadas escritas en la orden; la ruta se ordena en línea recta; el mapa es real (Leaflet con OpenStreetMap) y, sin conexión o si no carga, se muestra el esquemático del prototipo con un aviso. La foto de evidencia es un documento del ítem y lo marca como hecho. Sin permisos nuevos (`work_orders.view` para abrirla).
- En un listado con tablero, pulsar la vista que ya está activa no hace nada (antes vaciaba la lista).
- **Plantillas de checklist** (2026-10-14): pantalla propia en Operaciones (no está en el prototipo). Permisos `checklists.view/manage/export` (Operaciones ve y gestiona, Gerencia ve, Administrador todo, Técnico no). Servicio asociado (la OT de ese servicio la propone), evidencia obligatoria por ítem (se marca solo con su foto; lo exige la base), duplicar e importar desde Excel. No se borran: se desactivan; sus ítems se retiran al editar. Cambiar una plantilla no toca las OT que ya la usan.
- **El contrato arrastra a sus servicios contratados** (2026-10-14): suspenderlo los suspende; reactivarlo reactiva solo los que se suspendieron con él; terminarlo los cancela; vencido, completa los que estaban en marcha. No se termina ni vence con OT abiertas. Las rutas antiguas `/tasks` están desconectadas.
- **Gestión de servicios** (2026-11-19, [cambios/2026-11-19_gestion-de-servicios.md](cambios/2026-11-19_gestion-de-servicios.md)): el proyecto es el expediente del servicio, con pestañas nuevas en su ficha (Plan, Equipo y especialistas, Bitácora, Cambios, Informes) y la tarjeta Rentabilidad. Un hito con aprobación del cliente solo lo completa el cliente desde su portal (también la base); con monto, al completarse deja un evento por facturar, uno por hito. El especialista externo es un Proveedor y se activa (`projects.approve`) con una orden de compra aprobada del mismo proveedor y moneda, que queda ligada al proyecto; su costo es el subtotal de esa orden. La bitácora es de solo alta y la escribe también quien trabaja tareas. Una solicitud de cambio la aprueba otra persona (también la base) y aplicarla suma horas e ingreso al presupuesto. Los informes se envían en PDF al portal y no cambian. Sin permisos nuevos: gestionar es `projects.manage` y decidir `projects.approve`. El margen resta los especialistas. Avisa al 80 % de horas o presupuesto. Quien está en el equipo ve el proyecto con alcance propio. Portal: secciones «Mis proyectos» (Admin y Solo lectura) y «Aprobar hitos» (Admin).

### Finanzas y CxC (2026-10-13)
- Primera parte ([cambios/2026-10-13_finanzas-facturacion-cxc-y-cobros.md](cambios/2026-10-13_finanzas-facturacion-cxc-y-cobros.md)): Por facturar, Comprobantes, Cuentas por cobrar y Cobros. Segunda parte ([cambios/2026-10-13_finanzas-recurrencia-bancos-y-facturacion-electronica.md](cambios/2026-10-13_finanzas-recurrencia-bancos-y-facturacion-electronica.md)): Recurrencia, Bancos y caja y Facturación electrónica.
- **Evento facturable:** lo que ya se puede cobrar. Nace al completar una orden de trabajo de un servicio "Por evento" (uno por orden) o a mano. Un evento no se factura dos veces.
- **Comprobante:** nace en borrador desde eventos por facturar del mismo cliente y moneda; la factura exige RUC. Al emitirse recibe serie y correlativo (`F001`, `B001`), fija los datos del cliente y crea su cuenta por cobrar. **Emitido, no se modifica**: se corrige con una nota de crédito por el total (`FC01`, `BC01`), que no se emite mientras tenga cobros aplicados. Un borrador se descarta y sus eventos vuelven a quedar por facturar.
- **Nada se envía a SUNAT** mientras no haya proveedor de facturación electrónica: el comprobante queda "Sin enviar" y el sistema lo dice. No se simula.
- **Listo para el proveedor** ([cambios/2026-10-13_finanzas-listo-para-proveedor-sunat.md](cambios/2026-10-13_finanzas-listo-para-proveedor-sunat.md)): todo envío pasa por `App\Modules\Finance\Fiscal\FiscalGateway`. Conectar un proveedor es escribir su clase (`FiscalProvider`), registrarla en `config/fiscal.php` y poner su código en la empresa. El proveedor es por empresa. Se envía después de guardar la emisión, nunca dentro de ella; un fallo de comunicación deja el comprobante emitido y "Rechazado" con su motivo, para reintentar. Las credenciales no van en la base.
- **Cuenta por cobrar:** su saldo es la suma de sus movimientos y lo lleva la base; "vencida" se calcula por la fecha, no es un estado.
- **Cobro:** se aplica a cuentas del mismo cliente y moneda, la que vence antes primero; lo que sobra es anticipo. Se concilia una vez. Un reembolso revierte aplicaciones si hace falta y nunca borra el cobro.
- Comprobantes, cuentas por cobrar, cobros, reembolsos, eventos y movimientos **no se borran** (la aplicación no tiene ese permiso en la base).
- Permisos por recurso: `billing.*` (Ver, Crear, Gestionar, Aprobar, Exportar), `receivables.*` (Ver, Gestionar, Exportar), `payments.*` (Ver, Crear, Gestionar, Aprobar, Exportar). **Emitir y corregir es `billing.approve`; conciliar y reembolsar, `payments.approve`.** El tipo de cambio tiene permiso propio (`fiscal.view`, `fiscal.manage`), separado de facturación.
- Alcance en tres recursos nuevos (Facturación, Cuentas por cobrar, Cobros). Un evento o comprobante es "propio" de quien vendió el contrato y de quien lo preparó; una cuenta por cobrar, de quien vendió; un cobro, de quien lo registró. La vista del cliente lee comprobantes y saldo por sus modelos.
- En dólares, el comprobante guarda el tipo de cambio de venta del día de emisión y el cobro el de su fecha; la diferencia queda guardada, sin asiento contable.
- **Recurrencia:** la instancia recurrente guarda lo pactado (precio, cantidad, moneda, vigencia) y no el catálogo. Cada periodo vencido de una instancia activa deja un solo evento facturable; lo que falla se reintenta con la misma clave. Se procesa con el botón o con la orden diaria `recurring:run-cycles` (necesita el programador del servidor). A mano se adelanta un ciclo, hasta 40 días. Renovar extiende la vigencia y guarda la anterior; el precio nuevo vale desde el próximo ciclo. La instancia sigue a su servicio contratado y, además, Finanzas puede suspender o cancelar su cobro. Permisos `recurring.*` (Ver, Crear = procesar ciclos, Gestionar, Exportar) y alcance propio (de quien lleva el servicio y de quien vendió el contrato).
- **Corregir un gasto de caja** (2026-10-14): su centro de costo o su cuenta se corrigen con motivo (`treasury.manage`); la corrección queda registrada, el asiento se extorna y se rehace; la base no deja cambiar la clasificación sin su corrección. El importe, la fecha y la caja no cambian.
- **Bancos y caja:** el saldo de una cuenta es la suma de sus movimientos; no hay saldo editable. Cobros, reembolsos, transferencias, gastos de caja, constancias de detracción y lo registrado desde un extracto dejan su movimiento. Un movimiento no se modifica ni se borra: solo se concilia, una vez. Tipo y moneda de una cuenta no cambian. Un cobro sin cuenta elegida va a la única posible; si hay varias, se exige elegir. El extracto se importa como CSV, empareja por importe exacto y fecha (±3 días) con prioridad al n.º de operación, y no entra dos veces. Caja chica con tope por comprobante (S/ 350 si no define otro), sin saldo negativo, y arqueo que no ajusta el saldo. Desde el 2026-10-14 ([cambios/2026-10-14_tesoreria-caja-chica-extractos-transferencias.md](cambios/2026-10-14_tesoreria-caja-chica-extractos-transferencias.md)): el gasto de caja lleva centro de costo y cuenta de gasto del plan (obligatorios, lo exige la base en los nuevos); el extracto guarda su archivo (DocumentStore) y se consulta su historial; cada transferencia tiene su registro y la base garantiza misma moneda, saldo y que sus movimientos le correspondan. Tesorería no es un módulo aparte: en el kit es un capítulo con una sola pantalla, Bancos y caja. Permisos `treasury.*` (Ver, Crear = operar, Gestionar = cuentas y conciliación a mano, Exportar); sin alcance.
- **Facturación electrónica:** la configuración fiscal de la empresa (series, modo de emisión, detracciones) vive en `fiscal_configurations`. Las series son editables y un correlativo solo se adelanta. **Sin configurar no se calcula detracción.** Detracción (códigos del Anexo 3, en soles enteros) y retención del 3 % aplican a facturas por más de S/ 700; se deciden en el borrador (automática, un código, retención o no aplica), quedan fijadas al emitir y su constancia se registra una sola vez, bajando la cuenta por cobrar. Agente de retención es un dato del cliente. En contingencia se emite con serie propia y nada se envía; al restablecer sale por el proveedor y, sin proveedor, sigue pendiente de informar. La comunicación de baja la presenta el proveedor (`FiscalVoidProvider`); sin proveedor no hay bajas. Configurar es un permiso propio (`fiscal.configure`), aparte de registrar el tipo de cambio (`fiscal.manage`).

- **Cobranza automática** (2026-11-19, [cambios/2026-11-19_tarifarios-cobranza-sla-flujo-de-caja.md](cambios/2026-11-19_tarifarios-cobranza-sla-flujo-de-caja.md)): escalera de reglas por días respecto del vencimiento (−30 a +365) con correo, aviso en el portal, aviso interno o WhatsApp (sin proveedor: omitido). Cada regla se aplica una vez por cuenta por cobrar (la base); si se juntan varias de la misma acción, sale la más avanzada. Tarea diaria `collections:run` a las 08:00; el botón «Enviar recordatorios de cobranza» corre las mismas reglas. Promesa de pago (mejora propia): hasta esa fecha no hay cobranza; pasada, queda incumplida. Ver es `receivables.view`, configurar y correr `receivables.manage`. El estado de cuenta del cliente sale también desde su ficha.
- **Flujo de caja** (2026-11-19): 13 semanas en soles; saldo inicial de bancos y caja sin la cuenta de detracciones; entradas = cuentas por cobrar por vencer y ciclos recurrentes a los días de crédito del cliente; salidas = cuentas por pagar y órdenes de compra aprobadas sin facturar; lo vencido aparte. Solo consulta (`treasury.view`).

### Compras y CxP (2026-10-13)
- Detalle en [cambios/2026-10-13_compras-ordenes-comprobantes-y-cuentas-por-pagar.md](cambios/2026-10-13_compras-ordenes-comprobantes-y-cuentas-por-pagar.md). Cuelga del módulo Finanzas del plan.
- **Orden de compra:** se pide en borrador, se envía a aprobación (eso es gestionarla) y la aprueba **otra persona** (segregación de funciones, el mismo ajuste de las cotizaciones). Solo se edita en borrador. Se recibe por porcentaje, sin pasar del 100 %; cerrar exige una recepción; anular pide motivo y que no tenga comprobantes vivos.
- **Comprobante de proveedor:** no se registra dos veces (proveedor + tipo + serie-número); registrado no se modifica; del mismo proveedor y moneda que su orden. **Aprobar para pago** exige el cruce de 3 vías: lo facturado de la orden dentro de la tolerancia de la empresa (2 % si no la cambió) de lo recibido. Aprobado no se anula. Su validez ante SUNAT no se consulta (no se simula).
- **Detracción de compras:** con el código del Anexo 3 que trae la factura, sobre el total en soles si pasa de S/ 700, en soles enteros. **Retención de 4.ª:** 8 % en recibos por honorarios por más de S/ 1500; la cuenta por pagar nace con el neto.
- **Cuenta por pagar:** una por comprobante aprobado; su saldo es la suma de sus movimientos y lo lleva la base.
- **Pago a proveedor:** un proveedor y una moneda por pago, de una cuenta de banco o caja con saldo suficiente; deja su movimiento en Bancos y caja. Separa la detracción pendiente: incluida, sale al Banco de la Nación con su constancia y la cuenta queda pagada; sin incluirla, la cuenta queda abierta por la detracción. En dólares, la detracción sale de una cuenta en soles.
- Órdenes, comprobantes, cuentas por pagar, movimientos y pagos no se borran.
- Permisos `purchases.*` (Ver, Crear, Gestionar, Aprobar, Exportar), `payables.*` (Ver, Crear = registrar, Gestionar = anular, Aprobar = aprobar comprobantes, **Pagar** = registrar y revertir pagos, Exportar) y `budgets.manage` (crear centros de costo). Reparto: Gerencia ve, aprueba y exporta pero **no paga** (desde el 2026-10-14, a pedido tuyo: quien aprueba el gasto no saca el dinero); Operaciones pide y recibe en su sede; Finanzas pide y recibe, y lleva cuentas por pagar y pagos.
- **Revertir un pago a proveedor** (2026-10-14): con motivo; las cuentas por pagar recuperan lo pagado con un movimiento, el dinero vuelve con otro y el asiento se extorna; el pago queda revertido, no se borra. Un pago que incluyó el depósito de la detracción no se revierte.
- La **tolerancia del cruce de 3 vías** es una regla de la empresa (0 % a 10 %, 2 % si no se cambia), en Roles y permisos → Reglas de la empresa mientras no exista Configuración.
- Alcance en dos recursos nuevos: Órdenes de compra (propia = quien la pidió) y Cuentas por pagar (propio = quien lo registró).
- Centros de costo con alta rápida desde Compras (tabla `cost_centers`, no se borran); desde el 2026-10-14 se gestionan en Contabilidad, las cuentas de gasto salen del plan de cuentas y la orden de compra se controla contra el presupuesto aprobado (avisa y deja aprobar).
- La cuenta de detracciones del proveedor es un dato del rol Proveedor en Clientes y actores.

### Contabilidad (2026-10-14)
- Detalle en [cambios/2026-10-14_contabilidad.md](cambios/2026-10-14_contabilidad.md). Cuelga del módulo Finanzas del plan.
- **Todo documento deja su asiento en la misma operación** en que se registra (venta, nota de crédito, cobro, aplicación en dólares, reembolso, constancia, compra aprobada, pago a proveedor, caja chica, comisión y abono del extracto, transferencia, apertura); una baja aceptada lo extorna. Un documento tiene un solo asiento vigente. Todo asiento pasa por `App\Modules\Accounting\Support\Ledger`; las reglas están en `Support\Posting`.
- Un asiento cuadra, usa cuentas imputables y activas, cae en un periodo abierto y **no se edita: se extorna** (con motivo, una vez). Lo garantiza la base.
- Moneda funcional, soles: lo que está en dólares se lleva a soles con el tipo de cambio que guarda el documento; las diferencias de cambio de cobros y pagos van a 6761 / 7761.
- **Plan de cuentas por empresa**, sembrado con el subconjunto del PCGE del prototipo (más la 40172); se agregan cuentas; código y tipo no cambian; las cuentas de las reglas automáticas no se desactivan ni se subdividen.
- **Periodos** AAAA-MM: solo se cierra uno terminado y con la conciliación bancaria al día; reabrir pide motivo; un documento con fecha en un periodo cerrado se contabiliza hoy.
- **Presupuesto**: uno por año, por centro de costo y cuenta, en doce meses iguales; se prepara en borrador, lo aprueba quien tenga `budgets.approve` y se reabre con motivo. Ejecutado = libro diario; comprometido = órdenes de compra aprobadas sin facturar. La orden que supera el disponible se aprueba con advertencia registrada.
- Permisos `accounting.*` (Ver, Crear = asiento manual, Gestionar = plan de cuentas, Aprobar = extornar y periodos, Exportar) y `budgets.*` (Ver, Gestionar, Aprobar, Exportar), con el reparto del prototipo. Alcance nuevo "Centros de costo y presupuestos" (propio = responsable o quien lo creó; Sede = centros de sus sedes); la contabilidad no lleva alcance.
- Lo registrado antes de Contabilidad se contabiliza con `php artisan accounting:post-pending` (no duplica).
- **Cierre de ejercicio** (2026-10-14, [cambios/2026-10-14_pendientes-resueltos.md](cambios/2026-10-14_pendientes-resueltos.md)): asiento al 31 de diciembre que salda ingresos y gastos contra 5911 (utilidad) o 5921 (pérdida); cierra diciembre y el presupuesto del año. Solo un año terminado, después del anterior y con enero a noviembre cerrados. Se deshace reabriendo el ejercicio (extorno el mismo 31 de diciembre), nunca extornándolo desde el libro diario. El estado de resultados y lo ejecutado del presupuesto no cuentan el cierre ni su extorno. El presupuesto también se cierra con su botón "Cerrar ejercicio" (quien aprueba presupuestos), sin asiento.
- **Importar asientos** (2026-10-14): ImportModal y plantilla Excel; cada asiento se valida entero y el que tiene un error no entra. Origen propio "Importado". **PDF del asiento** con la composición de los demás documentos.

### Soporte (2026-10-15)
- Detalle en [cambios/2026-10-15_soporte-tickets-sla-garantias.md](cambios/2026-10-15_soporte-tickets-sla-garantias.md). Módulo Soporte del plan.
- **Ticket:** Abierto → Clasificado (triage: prioridad P1–P4 y SLA) → Asignado → En atención ⇄ Esperando cliente → Resuelto → Cerrado, y Reabierto. Se asigna solo clasificado; resolver pide la resolución y reabrir el motivo (lo exige la base). Escalar sube una prioridad y recalcula la resolución desde ese momento.
- **SLA:** se calcula al clasificar con la política de la prioridad, el calendario laboral de la empresa y el contrato (Premium = un porcentaje del tiempo, 50 % si no se cambia). Esperando cliente pausa el reloj y la pausa se suma al vencimiento; reabrir recalcula desde ese momento. Cambiar el calendario no mueve los tickets ya clasificados. "En riesgo" = 75 % del plazo consumido.
- **Calendario laboral y SLA** (Administración): horario por día, modo por prioridad (horario hábil o 24×7), tiempos por prioridad, porcentaje Premium y feriados (se retiran, no se borran). Por defecto, el del prototipo: oficina de Lima, feriados de Perú, P1 en 24×7. Depende del módulo Soporte.
- **Conversación:** respuestas públicas y notas internas; los mensajes no se editan ni se borran y el portal nunca escribe notas internas.
- **Garantía:** cobertura = última OT completada del servicio contratado (o su inicio) + meses de garantía del servicio; se valida al registrar el reclamo; aprobar exige que esté cubierto (también la base); rechazar pide motivo y resolver pide cómo. Un reclamo por ticket. Las condiciones de garantía son un dato del servicio en el Catálogo. No factura.
- Permisos `tickets.*` (Ver, Crear, Gestionar = atender, Aprobar = escalar, Exportar), `warranty.*` (Ver, Crear, Gestionar = validar y resolver, Aprobar, Exportar) y `sla.view/manage`, con el reparto del prototipo; los `support.*` de antes se renombraron. Rol **Soporte** de prueba (`LocalSupportSeeder`).
- Alcance en Tickets (propio = quien lo atiende, quien lo registró y quien vendió el contrato del cliente; con Equipo, además lo del equipo y la bandeja sin tomar) y en Garantías (propio = quien lo registró y quien atiende su ticket).
- "Crear OT" desde el ticket: sobre un servicio contratado activo del cliente, una por ticket; usa el mismo alta que la pantalla de órdenes de trabajo (`Operations/Support/WorkOrders`).

### Tarifarios y SLA por contrato (2026-11-19)
- **Tarifarios** ([cambios/2026-11-19_tarifarios-cobranza-sla-flujo-de-caja.md](cambios/2026-11-19_tarifarios-cobranza-sla-flujo-de-caja.md)): generales o de un cliente, en soles o dólares, Borrador → Vigente → Vencido. Las líneas solo cambian en borrador (versión nueva para cambiar un vigente) y nunca hay dos vigentes cruzados para el mismo cliente y moneda (la base). Precio: tarifario del contrato vigente del cliente > del cliente > general > catálogo; la línea de la cotización guarda su origen. El contrato en borrador elige su tarifario. Permisos `rate_cards.*` (módulo Servicios). Sin perfiles ni recargos por ahora.
- **SLA por contrato:** reglas por prioridad para un contrato, un servicio o los dos, con penalidad y tope; orden contrato + servicio > contrato > servicio > política de la empresa (el factor Premium solo en la política). El ticket guarda el origen de su SLA. `sla:watch` avisa una vez el riesgo (75 %) y el vencimiento. El cumplimiento estima la penalidad (% por ticket incumplido sobre lo facturado del contrato en el mes, hasta el tope); no emite notas de crédito. Permisos `sla.view` / `sla.manage`. El SLA de las órdenes de trabajo queda para después.

### Activos fijos (2026-11-19)
- **Activos fijos** ([cambios/2026-11-19_activos-fijos.md](cambios/2026-11-19_activos-fijos.md)): módulo ACTIVOS (Profesional y Enterprise), en soles. En uso ⇄ En reparación → Depreciado (automático) → Dado de baja (no vuelve). Depreciación lineal o de saldo decreciente desde el mes en que entra en uso, una línea por activo y mes y nunca bajo el residual (la base); la tarea del día 1 deprecia el mes anterior y pone al día los atrasados. Asientos en la contabilidad interna, todos en `AssetPosting` (para cambiarlos por el hecho contable si se decide D-43): depreciación D 6814 / H 3913, baja D 3913 + D 6551 / H 33xx (venta: D 1653 / H 7561), reclasificación D 33xx / H gasto al registrar desde un comprobante ya contabilizado. Compras acepta cuentas 33. Custodio, ubicación y sede cambian solo con un traslado (historial). Permisos `assets.*` con alcance (lo propio = custodio o quien lo registró).

### Inventario y almacén (2026-11-24)
- **Inventario** ([cambios/2026-11-24_inventario.md](cambios/2026-11-24_inventario.md)): módulo INVENTARIO (Profesional y Enterprise). Costeo por promedio ponderado por almacén (D-47 propuesto; por confirmar con jefatura), calculado por la base. Stock nunca negativo y kárdex solo alta (la app no escribe el saldo ni edita movimientos). Almacén principal, de sede o móvil del técnico (con custodio). Consumo en OT o proyecto deja su costo ya aprobado; devolución lo revierte. Traslados con diferencia como ajuste; tomas con segregación (aprueba otra persona). La orden de compra lleva artículo y almacén por línea y se recibe por cantidades (cuenta 25, la recepción no deja asiento). Asientos en `InventoryPosting`: consumo D 6563 / H 25xx, ajustes contra 6563. Alcance: lo propio = el almacén que se custodia; registrar (`create`) es mover stock y crear artículos o almacenes es `manage`. El mínimo vale para almacenes principal y de sede.

### Portal de clientes (2026-10-22)
- Detalle en [cambios/2026-10-22_portal-de-clientes.md](cambios/2026-10-22_portal-de-clientes.md). Módulo del plan "Portal de clientes" (`PORTAL`) en Base, Profesional y Enterprise; sin él, el cliente entra y ve "Portal desactivado".
- El cliente entra por el mismo `/login`, siempre con verificación en dos pasos, y va a `/portal`, con su propia barra (no el menú del sistema). Una cuenta es del sistema **o** del portal (lo garantiza la base); una sesión del portal no abre ninguna ruta interna ni al revés.
- El cliente y la empresa salen de la cuenta, nunca de lo que envíe el navegador. Lo de otro cliente "no existe" (404). Sin borradores, notas internas, credenciales ni auditoría.
- Roles del portal del prototipo: Portal Admin, Portal Finanzas y Solo lectura. Solo lectura ve sus tickets pero no los crea ni los responde (2026-10-23). Una sección se abre si el rol la incluye y si la empresa tiene el módulo del que salen sus datos.
- Usuarios del portal: los invita la empresa o el Portal Admin del cliente, con un código de 8 caracteres válido 7 días; como mucho 10 vigentes por cliente; siempre un Portal Admin activo; nadie se desactiva ni cambia su rol. No se borran.
- La empresa gestiona en Administración → Usuarios del portal (permisos `portal_users.*`: Administrador todo, Gerencia ve), donde también publica y retira **avisos** del portal (a un cliente o a todos).
- El cliente aprueba o rechaza (con motivo) una cotización enviada y vigente; queda como decisión "desde el portal". La segregación de funciones no aplica al cliente.
- Solicitudes del portal: con CRM nace además una oportunidad (fuente "Portal cliente", responsable quien vende al cliente); se atiende desde la oportunidad: cotizarla deja la solicitud Cotizada y perderla, Rechazada. Sin CRM, la bandeja de siempre.
- Documentos del portal: sus contratos (no borradores, salvo los firmados) con el PDF que arma el sistema (firmado, con sus sellos), y los entregables aprobados o entregados de sus proyectos y los documentos marcados como visibles en el portal; enlace temporal de 5 minutos registrado en auditoría.
- La respuesta del cliente a un ticket que esperaba al cliente lo devuelve a atención y su reloj sigue con la pausa sumada (la misma regla que "Retomar").
- Pagar en línea se ve y avisa que no está disponible: no se simula nada.
- **Firma electrónica de contratos** (2026-10-22, RN-COM-09/13): firma simple dentro del sistema. La empresa envía a firma un borrador (huella SHA-256 del contenido; firmante = un Portal Admin activo del cliente; vence a los 15 días; una pendiente por contrato); firman el cliente en el portal (nombre exacto + código al correo + aceptación) y la empresa (`contracts.approve`, también con código), en cualquier orden; si el contrato cambió después del envío no se firma; el cliente puede rechazar con motivo y la empresa anular. Cada firma guarda fecha, IP, navegador y evidencia, y no cambia. La regla "Exigir la firma electrónica para activar un contrato" (Reglas de la empresa) está apagada si no se cambia. Aunque esté apagada, un contrato enviado a firma (pendiente o rechazada) no se activa hasta que firmen las dos partes o se anule la solicitud. Un proveedor acreditado (D-06 del kit) se conectaría en `ContractSignatures`.
- En Roles y permisos, "Cliente (Portal)" se muestra como en el prototipo pero **de solo lectura**: lo que ve el cliente lo deciden los roles del portal (`PortalAccess`), nunca la matriz de la empresa, para que nadie le dé por error un permiso interno.

### Documentos (2026-10-22)

Detalle en [cambios/2026-10-22_documentos.md](cambios/2026-10-22_documentos.md).

- Todo archivo pasa por `DocumentStore`: lista cerrada de tipos, huella comprobada, carpeta por empresa, antivirus, versiones que no se destruyen y descarga solo por enlace temporal (5 minutos) que queda registrado. Un archivo idéntico a una versión anterior no se vuelve a subir.
- Permisos: ver, subir (incluye versión nueva), gestionar (editar, mostrar u ocultar en el portal y archivar) y exportar, con el reparto de la matriz del prototipo.
- Alcance: lo propio es lo que la persona subió; Sede, la sede del documento (la de quien lo sube). En la ficha de un registro que la persona ve (contrato, proyecto, OT, cliente) aparecen todos sus documentos. Los extractos bancarios solo con permiso de Tesorería.
- Un documento se vincula a un cliente o actor, un contrato, un proyecto o una OT. "Visible en el portal" exige gestionar documentos y un vínculo con algo de un cliente. El cliente ve los vinculados a él, a los contratos que ve en su portal, a sus proyectos y a sus OT. Archivado o en cuarentena, no lo ve.
- Antivirus simulado mientras no haya uno real ([propuesta-antivirus.md](propuesta-antivirus.md)): reconoce solo archivos de prueba y marca cada archivo con el motor que lo analizó. Con amenaza: en Documentos queda "En cuarentena" y nunca se entrega; en los demás adjuntos se rechaza.
- Archivar no tiene vuelta atrás: el documento ya no se edita ni recibe versiones, pero se puede descargar (salvo un archivo con amenaza). La base no deja borrar documentos, versiones, vínculos ni archivos.

### Panel de control y Notificaciones (2026-10-23)

Detalle en [cambios/2026-10-23_panel-de-control-y-notificaciones.md](cambios/2026-10-23_panel-de-control-y-notificaciones.md).

- El sistema abre en el **Panel de control**, salvo quien ejecuta órdenes de trabajo sin asignarlas, que entra a la App del técnico. Cada bloque del panel sigue el permiso, el alcance y el plan: sin permiso no sale; sin módulo en el plan, sale con candado.
- Una notificación le llega a quien tiene el permiso para actuar y alcanza el registro, nunca según el nombre del rol, y no a quien hizo la operación. Todo aviso nuevo pasa por `App\Services\Notifier`.
- Las preferencias de Mi perfil mandan: sin "En la aplicación" no hay campana; con "Correo" sale un correo después de guardar (si falla, la operación queda). WhatsApp no tiene proveedor.
- Cada persona ve solo sus notificaciones; la base no deja cambiar su texto, borrarlas ni volver a "no leída". Los avisos por fecha se ven en "Requiere tu atención" del panel, no como notificación.

### Marca de la empresa (2026-10-23)

- Configuración tiene dos pestañas (2026-11-02): General (identidad y región, vigencia por defecto de cotizaciones, enlaces) y Marca de la empresa.
- Cada empresa define su marca en Configuración → Marca de la empresa (`tenant.manage`): logo, color principal y secundario y contacto del pie. Detalle en [cambios/2026-10-23_marca-de-la-empresa-y-documentos-corporativos.md](cambios/2026-10-23_marca-de-la-empresa-y-documentos-corporativos.md).
- El logo nunca se guarda como llegó: el servidor lo vuelve a dibujar como PNG acotado; SVG no se acepta. Los colores se proponen desde el logo y se pueden cambiar.
- La marca va en todos los PDF, en los Excel exportados, en la barra del portal y en los correos que recibe el cliente. Un color claro se oscurece donde hace falta para que se lea. Sin marca, todo sigue con el azul de siempre.
- Apariencia (2026-12-11): Configuración queda con General · Logos e íconos · Apariencia · Documentos · Página de ingreso · Respaldo, una pregunta por pestaña. Los colores se eligen en «Apariencia» (temas listos, acento en la interfaz, contraste AA, tipografía incluida en la app, modo por omisión que no pisa la elección de cada persona, logo oscuro e ícono). El panel de `/e/<empresa>` se edita en «Página de ingreso» (título resaltado, fondo, lado, aviso que se apaga solo). No se traen esquinas, densidad, tarjetas de portada ni elección de perfil. El logo no cambia los colores (subirlo, cambiarlo o quitarlo); sus colores se ofrecen con «Usar los colores del logo». Los documentos (PDF y Excel) usan los colores de la apariencia o, si se elige en Marca, unos propios; los correos siguen la apariencia. Detalle en [cambios/2026-12-11_apariencia-por-empresa.md](cambios/2026-12-11_apariencia-por-empresa.md).

### Seguridad y aislamiento (2026-11-01)

- Detalle en [cambios/2026-11-01_seguridad-y-aislamiento.md](cambios/2026-11-01_seguridad-y-aislamiento.md). Administración → Seguridad y aislamiento (`/security`); la abre quien ve la auditoría.
- Sin demostraciones: la prueba de aislamiento intenta leer registros reales de otra empresa y los controles se comprueban contra la base y la configuración.
- Política por empresa (`App\Services\SecurityPolicy`): código para todos, duración de la sesión (1–12 h), "Recordarme" y cierre por inactividad. Se aplica al ingresar y, la inactividad, en cada petición (`SetTenantContext`). Superadmin y portal no la siguen.
- Las contraseñas incorrectas quedan en la auditoría de la empresa. `tenant_status_log` tiene ya su regla de aislamiento: todas las tablas con `tenant_id` la tienen.

### Reglas de aprobación (2026-11-01)

- Detalle en [cambios/2026-11-01_reglas-de-aprobacion.md](cambios/2026-11-01_reglas-de-aprobacion.md). Administración → Reglas de aprobación (`/approval-rules`), del módulo Cotizaciones.
- Una cotización en borrador que supera una regla (monto total en soles o descuento de línea en %) necesita autorización interna nivel por nivel antes de enviarse. Cada nivel lo autorizan los roles que la empresa elige; quien creó la cotización no la autoriza y una persona no decide dos niveles (lo garantiza la base). Si cambian montos o descuentos, se anula. Sin reglas, nada cambia; la empresa nace sin reglas.
- Lo lleva `App\Modules\Services\Support\QuotationAuthorization`. La aprobación posterior (Gerencia, portal) no cambia.

### Notificaciones (2026-11-01)

- Detalle en [cambios/2026-11-01_notificaciones.md](cambios/2026-11-01_notificaciones.md). Administración → Notificaciones (`/messaging`), del plan base.
- Todo correo por un evento de la empresa pasa por `App\Services\MessageCenter`: plantilla de la empresa o texto del sistema, registro en `outgoing_messages` (no se reescribe ni se borra), envío después de responder, reintento a pedido. Un evento nuevo que mande correo se agrega a `MessageCenter::INTERNAL` o `CUSTOMER`.
- Correos al cliente en 4 eventos (cotización enviada, comprobante emitido, respuesta y resolución de su ticket): a sus usuarios del portal o, si no tiene, a su correo principal. Nunca una nota interna.
- La apertura se mide con una imagen invisible (`/api/m/{token}.gif`): es aproximada.

### Importación masiva (2026-11-01)

- Detalle en [cambios/2026-11-01_importacion-masiva.md](cambios/2026-11-01_importacion-masiva.md). Administración → Importación masiva (`/imports`), del plan base.
- Toda importación fila por fila pasa por `App\Services\ImportReport`: valida con `dry_run` (todo se deshace al final) y deja el historial (`import_jobs`, solo alta y lectura). Un importador nuevo usa esa pieza y su entrada en `ImportController::ENTITIES`.
- Importar pide `imports.create` además del permiso de crear de la entidad, también desde cada listado. El historial lleva alcance (lo propio = lo que la persona importó).
- Los leads importados nacen Nuevos, a nombre de quien importa, con las reglas del formulario.

### Auditoría (2026-10-08)
- Pantalla de solo lectura en Control → Auditoría (`/audit`). Detalle en [cambios/2026-10-08_auditoria.md](cambios/2026-10-08_auditoria.md).
- Permisos `audit.view` y `audit.export`, sin módulo del plan. Como en el prototipo, los tienen Administrador y Gerencia.
- **La auditoría no tiene alcance:** quien tiene `audit.view` ve los movimientos de toda la empresa y de todos los módulos, también los que su rol no abre. Es un permiso para pocos.
- Los textos de acciones y entidades viven en `App\Services\AuditCatalog`: una acción o entidad nueva que se registre debe añadirse ahí (si no, se muestra con su código).
- La API nunca entrega el valor de una clave con nombre de secreto, aunque un registro lo hubiera guardado.
- El detalle se abre en una ventana sobre el listado (no en una página ni en el panel lateral del prototipo), para no perder los filtros.

### Menú lateral
- `MENU_ITEMS` (en `apps/web/src/components/layout/AppShell.tsx`) replica los grupos y el orden del prototipo.
- Las pantallas que aún no existen van con `soon: true`: se ven atenuadas y no navegan. En modo íconos la barra muestra un ícono por módulo (los mismos que desplegada) y al pulsarlo abre un panel con sus pantallas (2026-10-06). Al construir una se cambia `soon` por `href` + `module` + `requiredPermission`.
- Los grupos que cada persona abre o cierra se recuerdan en su navegador (2026-10-08); un grupo que nunca tocó arranca abierto si tiene alguna pantalla construida y plegado si no.
- **Clientes y actores** (`/actors`) reemplaza a Clientes, Proveedores y Empleados desde el 2026-10-08. Los tres están **desconectados, no eliminados**: no salen en el menú y sus rutas llevan a `/actors`, pero sus pantallas, componentes y API siguen en el repo. Sin botón Asignar. El inicio de la empresa es `/actors` y el buscador de la cabecera busca ahí.
- "Servicios" pasó a llamarse "Catálogo de servicios", como en el prototipo (2026-10-05).
- Módulo fuera del plan → candado "Plan". Módulo en el plan pero sin permiso → oculto. Los datos vienen de `GET /v1/me/access`.

- En modo oscuro la barra baja de tono (mismo azul, más profundo) y la pantalla activa se pinta con el azul vivo del logo; en claro no cambia. Sus colores son las variables `--side-…` de `globals.css` (2026-10-12).

### Módulos y permisos
- Solo CLIENTES, PROVEEDORES y EMPLEADOS son obligatorios (`is_core`) y comparten el permiso `core`. El resto sigue al plan.
- La relación módulo → permisos vive en `module_catalog.permission_prefixes`.
- Aprobar o rechazar cotizaciones es un permiso propio, `quotations.approve` (2026-10-05). Los permisos de un módulo son todos los de la tabla `permissions` que empiezan con su prefijo, no solo `view` y `manage`.
- La matriz de "Roles y permisos" muestra las acciones que existen en la tabla `permissions` (Ver, Crear, Gestionar, Aprobar, Exportar, Eliminar, según el recurso), no las seis del prototipo en todos; desde el 2026-10-08 tiene la columna Alcance. Ver y editar la matriz depende de `users.view` / `users.manage`. El rol Administrador no se recorta.
- Un ítem del menú sin `module` no depende del plan (pantallas de administración de la empresa).
- **Exportar es un permiso aparte de ver** (`<recurso>.export`, 2026-10-08) en los nueve listados que se exportan; lo comprueba la API, cada exportación queda en auditoría y ningún listado entrega más de 200 filas por página. Ventas no exporta; quien veía un listado conserva exportarlo. Monedas y tipo de cambio queda fuera. Un listado nuevo: su permiso por migración, su entrada en `ListExport::RESOURCES`, `permission` en `ExportButtons` / `SelectionBar` y `recordExport` antes de generar el archivo. Detalle en [cambios/2026-10-08_permiso-de-exportar.md](cambios/2026-10-08_permiso-de-exportar.md).
- Los botones (`Btn` de `proto.tsx`) no usan las clases `.app-surface` / `.app-muted` para su fondo y su texto: esas clases ganan a las de "al pasar el cursor" y el botón se queda sin reacción (corregido el 2026-10-08 en los secundarios y fantasma).
- Una acción que el rol no permite no se esconde: el botón aparece deshabilitado, con candado y "Tu rol no tiene permiso …" al pasar el cursor (`Btn permission="…"` y `LinkBtn` en `proto.tsx`). Lo que sí se oculta es la pantalla entera en el menú. Si se abre por su dirección, la pantalla dice que el rol no tiene permiso (o que no está en el plan) y lleva a la primera que sí abre (2026-10-14).
- Una lectura que el servidor no contesta en 30 s se corta y la pantalla ofrece Reintentar; los guardados no se cortan (2026-10-14).
- Las cabeceras de las tablas bajan a dos líneas si no caben; el botón de opciones de la columna no ocupa ancho (2026-10-14).
- Usuarios: un rol por usuario; desactivar es quitar el acceso a la empresa (`tenant_users.status`), no borrar la cuenta. El usuario nuevo no recibe contraseña: la crea con un código por correo. La cuenta se vincula a un empleado existente (`employees.user_id`), no se crea el empleado.
- Orden directa: una cotización aprobada se convierte en orden sin contrato, una sola vez, si la empresa lo permite (`tenants.configuration.direct_order`, activo si no se indica). Los permisos `orders.*` vienen con el módulo Contratos.
- Contratos: nacen solo desde una cotización aprobada, vigentes desde mañana por un año. En borrador se editan vigencia, SLA y condiciones (no las líneas). Activar pide `contracts.approve`. El SLA se guarda en el contrato.
- Órdenes: secuencia lineal Borrador → Confirmada → En ejecución → Completada; cancelar (con motivo) solo desde Borrador o Confirmada. Todas las transiciones piden `orders.manage` (no hay permiso de aprobar). La orden se abre en una página con tarjetas, no en el panel lateral del prototipo. Crear una orden desde una cotización o un contrato lleva al listado de Órdenes.
- Solicitudes del portal: bandeja sin ficha. Cotizar toma la solicitud y abre la cotización con cliente y servicio; al guardarla la solicitud queda Cotizada. Ver la bandeja pide `portal.view`, rechazar `portal.manage` y cotizar `quotations.manage`; los permisos `portal.*` vienen con el módulo Cotizaciones. Todas van por "ERP directo" hasta que exista el pipeline de CRM.
- Un botón, columna o tarjeta del prototipo cuya función aún no existe se muestra igual y avisa que no está disponible (p. ej. Pagar en línea del portal, Credential Vault).
- Clientes y actores: los roles son Cliente, Proveedor, Contacto y Empleado. El rol Contacto es una persona enlazada a una organización ("Contacto de"); no tiene tabla propia, vive en `persons.metadata`, y convive con los datos de contacto (teléfonos, correos, direcciones) de siempre. Una identidad se ve inactiva si se dio de baja o si ninguno de sus roles sigue activo; inactivar o reactivar desde ahí cambia la identidad y todos sus roles. Sus columnas personalizadas son propias (tipo `Party`), aparte de las de los tres módulos. Sector y nivel de SLA van en `organizations.metadata`.
- Los PDF (cotización, contrato, orden) comparten la composición de `lib/document-pdf.ts`; cada documento solo aporta sus datos.
- Segregación de funciones: quien crea una cotización no la aprueba. Es un ajuste por empresa (`tenants.configuration.segregation`), activo si no se indica; rechazar no tiene esa restricción.

### Comercial
- Las pantallas nuevas se arman con las piezas de `apps/web/src/components/ui/proto.tsx` (medidas del prototipo, colores del logo, tema oscuro incluido).
- Verde, rojo y ámbar se usan solo como colores de estado; todo lo demás es el azul del logo.
- Los colores de las pantallas son variables con valor para claro y para oscuro (`--p-…` y `--app-…` en `globals.css`). En lo nuevo no se escriben colores fijos en las clases (salvo el azul de los botones y el blanco sobre él, iguales en los dos temas). El tema se aplica antes de pintar, también en el inicio de sesión; la landing no tiene oscuro (2026-10-08, [cambios/2026-10-08_modo-oscuro.md](cambios/2026-10-08_modo-oscuro.md)).
- Las cotizaciones se emiten en soles o en dólares. En dólares usan el tipo de cambio de venta vigente (el más reciente registrado hasta hoy) y lo guardan; sin tipo de cambio registrado no se puede cotizar en dólares.
- El tipo de cambio se registra a mano en Finanzas → Monedas y tipo de cambio (permiso `billing.manage`); o se trae con "Actualizar desde SUNAT" (2026-10-13: lee el archivo público de SUNAT; si no responde, no se guarda nada). Uno por día: registrar o traer otro el mismo día lo corrige.
- Los desplegables con muchas opciones usan `SearchSelect` (`proto.tsx`), con buscador.
- El precio del catálogo siempre está en soles y sin IGV, como en el prototipo: los servicios no tienen moneda propia. La moneda (PEN o USD) se elige en la cotización y el precio se convierte con el tipo de cambio del día; la pantalla "Monedas y tipo de cambio" ya existe (2026-10-05).
- "Afecto a IGV: Sí (18%)" en la ficha del servicio es un texto fijo, igual que en el prototipo (todos los servicios nacen afectos). Se deja así por ahora (2026-10-05).
- Una cotización sin origen registrado (`source_type` vacío) es "Directa".
- El precio de un servicio no se edita: cada cambio es una versión nueva y la anterior se cierra.
- Los textos explicativos que el prototipo pone bajo el título de cada pantalla (flujos tipo "Categoría → Servicio → …") son de la demo y no se traen.
- Cuando el prototipo pide una regla que la API no tenía (activar solo con precio, motivo al rechazar, categoría obligatoria), se implementa la regla del prototipo y se anota en el registro de cambios como lógica que cambió.
- Lo que depende de una pantalla que aún no existe (tipo de cambio, reglas de aprobación, órdenes, portal) queda fuera hasta construir esa pantalla.
- Una nueva versión de cotización recibe un correlativo nuevo, no el sufijo `-v2` del prototipo, para no tocar el generador de correlativos.
- El historial de servicios y cotizaciones se lee de `audit_logs`; no hay tabla de historial aparte.
- Los listados nuevos llevan casillas de selección, barra de exportar, Excel con el formato del de Clientes (en azul del logo) y la paginación completa; todo sale de `proto.tsx` y `lib/export-table.ts`, para que las pantallas siguientes lo reutilicen.
- Las tablas de los listados llevan `tableId` en `DataTable`: cabecera y casillas fijas, columnas que se mueven (la primera no) y se inmovilizan (inmovilizar cualquiera inmoviliza también la primera; liberar la primera libera todas). Se recuerda en el navegador. Las columnas personalizadas son solo de Clientes y actores. Todo listado nuevo debe llevar su `tableId`.
- El orden de un listado lo aplica la API (`?sort=&dir=`, con `App\Services\ListSort`), nunca el navegador sobre la página visible. Cada columna ordenable lleva `sortKey` en la web y su entrada en el controlador. Total y Valor ordenan por el número, sin convertir moneda.
- "Filtrar por esta columna" existe en Clientes y actores, Cotizaciones, Contratos, Órdenes, Servicios y Solicitudes (no en Tipo de cambio ni Usuarios). Lo aplica la API (`?filters=`, con `App\Services\ColumnFilters`) sobre todo el listado; exportar respeta filtros y orden. Un dato tiene un solo filtro: si la columna ya tiene filtro arriba (Estado, Rol, Categoría, Modalidad, Origen), la opción abre ese. Los filtros activos se ven como etiquetas y "Limpiar filtros" quita todos, también los de arriba. La pieza web es `components/dashboard/ColumnFilters.tsx`.
- En una pantalla, lo principal (el listado, la ficha) se pide primero; los indicadores y las listas de los filtros van después con `apiFetchLater`. Una lectura repetida mientras la primera sigue en curso no se envía otra vez (2026-10-12, [cambios/2026-10-12_carga-de-pantallas-crm.md](cambios/2026-10-12_carga-de-pantallas-crm.md)).
- Un listado no pide datos fila por fila: lo que la tabla muestra viaja en la respuesta del listado (p. ej. `custom_values` en `/parties`).
- En todos los listados "/" lleva al buscador y Escape lo borra y luego lo suelta; lo da el buscador compartido (`SearchInput`), no cada pantalla (2026-10-08).
- En todos los listados un clic en la fila abre la ficha. Donde además se edita en la tabla (Clientes y actores), la edición va con el lápiz de la celda o con doble clic.
- En teléfono (hasta 639 px) las tablas se muestran como tarjetas con la regla `.proto-tbl` de `globals.css`: toda tabla nueva debe llevar la clase y `data-label` en cada celda (`DataTable` ya lo hace).
- Las tarjetas de las fichas se pueden reordenar (`SortableBoard` en `components/ui/sortable-cards.tsx`); el orden se guarda en el navegador de cada persona, no en el servidor. Las fichas nuevas deben armarse con él.

### Acceso
- La página pública y el sistema van en dominios distintos (como `midominio.com` y `app.midominio.com`), con un solo proyecto web: `proxy.ts` decide según `SITE_URL` y `APP_URL`. Sin esas variables todo vive en un dominio. En local: `localhost:3000` y `app.localhost:3000`. Falta elegir el dominio real.
- Verificación en dos pasos por **código enviado al correo** (no aplicación autenticadora). Obligatoria para superadmin, rol ADMIN del tenant y usuarios de portal.
- Sesiones de 8 h, o 30 días con "Recordarme". Se permiten varias sesiones a la vez. Cada sesión guarda desde qué navegador se abrió y si pasó la verificación en dos pasos; en Mi perfil la persona ve las suyas y puede cerrar las demás (2026-10-08, [cambios/2026-10-08_mi-perfil.md](cambios/2026-10-08_mi-perfil.md)).
- 5 contraseñas incorrectas bloquean la cuenta 15 minutos.
- El superadmin es `users.is_super_admin` (no un rol), no puede pertenecer a un tenant (triggers) y tiene auditoría propia en `platform_audit_logs`.
- Los módulos de un plan son los de `module_catalog`: uno por grupo de pantallas del menú del ERP (15, con Compras y Contabilidad aparte de Finanzas desde el 2026-10-23, [cambios/2026-10-23_planes-saas-y-modulos-del-erp.md](cambios/2026-10-23_planes-saas-y-modulos-del-erp.md)); el obligatorio (`is_core`: Clientes y actores) va siempre. Cambiar los módulos de un plan no cambia a las empresas que ya lo tienen: se aplica desde la ficha del tenant ("Aplicar módulos del plan"). Apagar un módulo no borra datos (2026-10-23).
- Una empresa aprovisionada desde la consola nace "En alta"; al activarla, su administrador recibe un código para crear su contraseña (vale 3 días). Los cambios de estado, salvo Activar, piden motivo y quedan en `tenant_status_log` (2026-10-23).
- La consola de plataforma solo abre con un superadmin activo y una sesión que pasó la verificación en dos pasos. Su panel no muestra datos de negocio de las empresas: solo totales y conteos. Quedan auditados los accesos rechazados y las exportaciones; abrir el panel no (2026-10-22).
- **Modo supervisor (2026-12-10):** desde la ficha de una empresa en la consola, un superadmin puede entrar a verla como su administrador, en **solo lectura**.
  - **No pide autorización a la empresa:** es una decisión tomada, no un olvido. No agregarla sin que se decida.
  - Cada entrada pide un motivo y la contraseña del superadmin, y dura 30 minutos.
  - Queda en la auditoría de la plataforma y en la de la empresa, que la ve en su pantalla Auditoría.
  - La solo lectura va en dos capas:
    - la API rechaza todo lo que no sea consultar y anota el intento;
    - la petición corre con la base en solo lectura (`default_transaction_read_only`).
  - No ve las contraseñas del Credential Vault, no exporta ni descarga archivos.
  - Cada pantalla que abre queda en las dos auditorías.
  - Quienes administran la empresa reciben un aviso al entrar y pueden cortar el acceso desde una franja arriba del sistema.
  - Acceso con escritura aprobado por la empresa: no existe; queda para decidir más adelante.
  - Esto amplía la regla anterior («la consola no muestra datos de negocio de las empresas»): ahora puede verlos, pero solo de este modo.
  - Detalle en `App\Services\Supervision`.

## Pendientes

Revisados el 2026-11-02 contra el prototipo, el código y la base. Del menú del prototipo están todas las pantallas salvo "Flujos end-to-end", que allí es una página de demostración (mapa CRM encendido / apagado con un recorrido simulado): se propone no traerla, o hacerla solo como ayuda.

### Antes de usarlo en serio
- **Desplegar** lo del 2026-11-04: corren las migraciones `2026_11_03_000100` a `000300` (límites del plan, guardas de empresas y módulos, fechas de Lima). Antes, revisar en el VPS que ninguna empresa real pase los límites de su plan (no se borra nada, pero no podrá crear más).
- **Antivirus real** para los archivos: la clase está hecha (2026-12-11); falta instalar `clamav-daemon` y `clamav-freshclam` en el VPS, poner `DOCUMENTS_ANTIVIRUS=clamav` y correr `php artisan documents:rescan` (ver [propuesta-antivirus.md](propuesta-antivirus.md)).
- Confirmar si se corrió `php artisan tenants:sync-permissions` en el VPS.

### Proveedores por elegir (sin ellos se muestra "pendiente" y no se simula)
- Facturación electrónica (OSE/PSE): con él, envío a SUNAT, XML y CDR, bajas y su consulta, y la validez de los comprobantes de proveedor.
- Pasarela de pago ("Pagar en línea" del portal).
- WhatsApp Business (notificaciones).
- Firma electrónica acreditada (opcional) y gestor externo para los secretos del Credential Vault.

### Funciones dentro de los módulos
- **Avisos por fecha:** hecho el 2026-12-11 con `reminders:run` (diario, 07:00 de Lima): contratos por vencer, que es también el aviso de renovación, y actividades del CRM pendientes de su fecha. Los demás de esta lista ya los cubrían sus tareas: SLA es `sla:watch`, cobranza es `collections:run`, cotizaciones es `quotations:expire`, y el arqueo con diferencia ya avisaba al registrarse. **Falta el vencimiento de garantías**, y necesita una decisión antes del código: `warranty_policies` guarda la duración en días pero el sistema no guarda desde cuándo corre la garantía de un servicio entregado. Hay que definir cuál es esa fecha (cierre de la orden de trabajo, emisión del comprobante, conformidad del cliente) y guardarla.
- **Finanzas:** renovación automática de instancias recurrentes; nota de crédito parcial; transferencias entre cuentas de distinta moneda; detracción por servicio del catálogo; eventos facturables por horas aprobadas y por hitos; editar el vencimiento de un borrador.
- **Compras:** nota de crédito de proveedor; pagos parciales y programados; revertir un pago que incluyó el depósito de la detracción.
- **Contabilidad:** libros electrónicos (PLE); reglas automáticas editables por empresa; planilla (cuentas 62); validar con un contador las cuentas del cierre (5911/5921). En Tenant A, los cobros PAG-2026-0001…0004 (anteriores a Bancos y caja) no tienen cuenta.
- **Tarifarios, cobranza y SLA:** perfiles y recargos de tarifario; SLA de órdenes de trabajo (RN-OPS-15); WhatsApp de cobranza (sin proveedor); nota de crédito por penalidad de SLA.
- **Activos fijos:** seguros, revaluación y deterioro, depreciación tributaria aparte, código de barras; decidir con contabilidad cómo se factura la venta de un activo (hoy la baja deja 1653/7561 y la factura de Facturación usaría 7041).
- **Inventario:** reservas de stock; agregar a una toma un artículo que no estaba en el sistema; confirmar D-47 (costeo).
- **Gestión de servicios:** proyecto en la ficha y el listado de Órdenes de compra; portal del especialista externo (D-29).
- **Portal instalable (HU-POR-PWA):** hecho el 2026-12-01; falta probar un aviso real en un celular con el servidor en https (claves VAPID y `composer install` en el VPS).
- ~~**API:** mensajes de validación de Laravel en castellano~~ hecho el 2026-12-11: `lang/es/validation.php` con las reglas traducidas y los nombres de los campos más frecuentes, y `APP_LOCALE=es` por omisión. El respaldo se queda en inglés a propósito, para que una clave sin traducir muestre el texto de Laravel y no la clave cruda.
- **Proveedores peruanos preconfigurados (HU-INT-PERU):** plantillas de conexión para Nubefact, Resend/SMTP, Niubiz, Izipay, Yape, Firma Perú y DocuSign, con modo de prueba. Sin empezar.
- **Compras / lotes de pago:** validar con cada banco el formato de los archivos (BCP, BBVA); editar un lote en borrador.
- **Operaciones:** App del técnico: borrar lo guardado al cerrar sesión, registrar dónde estaba el técnico; Agenda: rejilla por horas y arrastrar para reprogramar.
- **CRM:** pantalla para editar etapas y fuentes; asignar una actividad a otra persona; clientes como miembros de campaña; envío real de las comunicaciones de campaña.
- **Soporte:** reclamos de garantía desde el portal.
- **Portal:** ver los usuarios del portal en la ficha del cliente.
- **Reportes:** resumen semanal por correo (propuesto).
- **Comercial:** una cotización cuyo contrato ya generó una orden deja "Orden directa" deshabilitado (en el prototipo son independientes). Lo que Servicios y Cotizaciones aún no tienen respecto al prototipo está en [cambios/2026-10-05_comercial-campos-y-funciones.md](cambios/2026-10-05_comercial-campos-y-funciones.md).
- **Alcance:** a qué sede pertenecen los documentos anteriores (todos sin sede; solo importa con el alcance Sede); mostrar la sede en las fichas.
- **Auditoría:** guardar antes y después en más movimientos; mostrar el número del registro en vez de su identificador; decidir cuánto tiempo se conserva.
- **Sesiones:** cerrar una sesión concreta (hoy, en Mi perfil, solo todas las demás).
- **Apariencia:** cabeceras contra marcos (`frame-ancestors 'self'`; hoy ninguna, y `/login-preview` se abre en marco); la tipografía elegida no llega a los PDF; la landing aún carga sus fuentes de Google; «Desarrollado por GSCREATIVAS» del ingreso con 3.1 : 1 en claro. Botones de fábrica: blanco sobre #1B8FC9 da 3.6 : 1 en todo el sistema.

### Orden y limpieza
- Identidades repetidas en Tenant A: 5 documentos con dos registros cada uno, de los módulos separados. Lista en [cambios/2026-10-08_desconectar-clientes-proveedores-empleados.md](cambios/2026-10-08_desconectar-clientes-proveedores-empleados.md).
- Borrar de verdad Clientes, Proveedores y Empleados (pantallas, componentes, `lib/open-record.ts`, `/v1/search`), hoy solo desconectados.
- La cuenta de superadmin sigue siendo miembro de `EMP-5E380F` (Yadi SAC), membresía anterior a los triggers; el sistema la ignora. Falta decidir si se borra.
- El contenido de Planes SaaS y la landing sigue con el estilo anterior.
- Canales de soporte de la plataforma: el formulario existe en Consola → Configuración; falta poner el WhatsApp y el correo reales.
- En local, la caché de código de PHP (OPcache) está apagada: cada llamada tarda unos 0,33 s más (propuesto activarla en `C:\xampp\php\php.ini`).

### Resueltos el 2026-11-04
- Vencimiento con 7 días de gracia y solo lectura; límites del plan que bloquean el alta siguiente (en la base) y avisan desde el 80 %.
- Guardas en `tenants`, `tenant_modules` y aislamiento de `role_permissions`; roles base del kit en cada empresa nueva.
- Fechas de negocio con el calendario de Lima (`LocalTime`); tipo de cambio diario de SUNAT; App del técnico abre sin señal; pruebas E2E con Playwright. Detalle en [cambios/2026-11-04_brechas-de-codigo-del-reporte.md](cambios/2026-11-04_brechas-de-codigo-del-reporte.md).
- Sesión en cookie HttpOnly con protección contra CSRF; comando `tenants:base-roles`; pruebas E2E en GitHub.

### Resueltos desde la lista anterior (2026-11-02)
- Avisos de Notificaciones: orden de compra y comprobante de proveedor por aprobar, horas y costos por aprobar, técnico asignado, ticket nuevo, asignado y escalado; correos al cliente (cotización enviada, comprobante emitido, respuesta y resolución de su ticket).
- Correo real: SMTP activo en el VPS (en la PC de desarrollo también está en `smtp`).
- `schema_reference.sql` y la prueba de GitHub: al día (se regenera con cada migración). Es `apps/api/database/schema_reference.sql`; el `database/schema_reference.sql` de la raíz estaba atrasado a ~2026-11-02 y se eliminó el 2026-12-11, con la ruta del README corregida.
- Crear superadmins: comando `php artisan platform:super-admin`.
- Dólares en contratos, comprobantes y cobros, con su diferencia de cambio.
- Planes, catálogo de módulos y suscripciones protegidos en la base; pantallas de Administración completas (Importación masiva, Notificaciones, Reglas de aprobación, Seguridad y aislamiento).
