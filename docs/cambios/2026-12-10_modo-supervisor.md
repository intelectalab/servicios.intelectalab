# Modo supervisor: la consola ve una empresa en solo lectura (2026-12-10)

## Qué se pidió

Que soporte pueda entrar desde la consola a ver una empresa tal como la ve su administrador, sin poder cambiar nada y sin esperar autorización de la empresa. Que no se pida autorización es una decisión tomada; ver [decisiones-y-pendientes.md](../decisiones-y-pendientes.md), Acceso.

## Cómo funciona

1. En la consola, **Tenants / Empresas → ficha de la empresa → «Entrar como supervisor»**. Se piden un motivo (de 10 a 300 caracteres) y la contraseña del superadmin.
2. La API crea una sesión aparte, que solo vale para esa empresa y vence a los **30 minutos**. La sesión de la consola se guarda en otra cookie, también HttpOnly, para volver a ella.
3. Se abre el sistema de la empresa:
   - con todos sus módulos y el alcance de «Toda la empresa»;
   - con una franja fija arriba: «Modo supervisor», la empresa, el motivo, la cuenta regresiva y «Volver a la consola»;
   - el rol aparece como «Supervisor de plataforma (solo lectura)».
4. **Volver a la consola** (o «Salir») cierra la supervisión y devuelve la sesión de la consola. Al vencer, vuelve sola a la ficha de la empresa con el aviso «La supervisión terminó por tiempo».

## Protecciones

- **No escribe nada.** Lo que no sea consultar se rechaza con «Modo supervisor: solo puedes ver» y queda anotado en la auditoría de la plataforma.
- **Las consultas no dejan rastro en los datos.** Cada consulta corre en una transacción que siempre se deshace.
  - Hay pantallas que la primera vez crean sus datos iniciales: plan contable, embudos del CRM, calendario de SLA, tipos de ausencia. El Panel de control es una de ellas. Así se ven igual, pero no se guarda nada.
  - No salen correos ni tareas en segundo plano.
  - Lo que se envía después de responder (descargas por partes) corre con la base en solo lectura.
- **No ve** las contraseñas del Credential Vault ni descarga las copias completas: esos dos permisos no se le dan.
- **No exporta ni descarga nada.**
  - No recibe ningún permiso de exportar (`*.export`): los botones «Exportar a Excel» y «CSV» salen con candado, y la API rechaza las páginas marcadas para exportar.
  - La API no le entrega archivos: toda respuesta que sea una descarga (plantillas, planillas, lotes de pago) se cambia por «Modo supervisor: puedes ver, pero no descargar ni exportar». Tampoco recibe enlaces para bajar documentos adjuntos.
  - Cada intento queda en la auditoría de la plataforma.
- **La sesión de supervisión no abre la consola.** Para usarla hay que salir primero.
- **Rastro en dos lugares:**
  - la empresa ve en su **Auditoría** «Soporte de la plataforma entró a ver la empresa (solo lectura)», con quién y el motivo; **cada pantalla que abre**, con su dirección; y cuándo salió;
  - la plataforma ve lo mismo, más la contraseña equivocada y cada intento de cambio o de descarga.
- **La empresa se entera y puede cortar.**
  - Al entrar, quienes tienen `tenant.manage` reciben un aviso en la campana y, si lo tienen activado en Mi perfil, un correo. El texto del correo se puede ajustar en Administración → Notificaciones («Soporte de la plataforma está viendo la empresa»).
  - Mientras dure la supervisión, esas personas ven una franja arriba con quién está mirando, el motivo y hasta qué hora, y el botón **«Cortar acceso»**. Se consulta al cargar y cada minuto.
  - Cortar borra la sesión de supervisión al instante. Funciona aunque la suscripción haya vencido. Queda en las dos auditorías como salida «cortada por la empresa», y el supervisor vuelve a la consola con el aviso «La empresa cortó el acceso de supervisor».

## Archivos

- API:
  - `app/Services/Supervision.php`
  - `app/Http/Controllers/SupervisionController.php`
  - `SetTenantContext` (la rama del supervisor)
  - `EnsureIsSuperAdmin`
  - `User::hasPermission` y `permissionCodes`
  - `AccessScope`
  - `/me/access` (campo `supervision`)
  - las rutas `POST /superadmin/tenants/{id}/supervise`, `POST /supervision/exit`, `POST /supervision/resume`, `POST /supervision/screen` y, para la empresa, `GET` y `DELETE /tenant/supervision`
  - `DocumentStore::downloadUrl` (sin enlaces de descarga) y `EnsureSubscriptionWritable` (cortar con la suscripción vencida)
  - el aviso `platform.supervision_started` en `MessageCenter::INTERNAL`
  - los textos de auditoría
- Web:
  - `lib/supervision.ts`
  - `components/layout/SupervisionBar.tsx`
  - `components/superadmin/tenants/SuperviseButton.tsx`
  - `components/layout/SupervisedNotice.tsx`: la franja con «Cortar acceso» para la empresa
  - `AppShell`
  - `lib/api.ts`: al vencer, vuelve a la consola en vez de ir al ingreso.
- Pruebas: `tests/Feature/SupervisionTest.php`.

## Cómo se probó

- **Pruebas automáticas:** `SupervisionTest` (3 pruebas, 84 comprobaciones) y la suite completa (430 pruebas; `MessagingTest` ahora cuenta 37 plantillas activas por el aviso nuevo).
- **Extras, con peticiones reales a la API local** (en «Empresa Ejemplo SAC», con sesiones temporales que después se borraron):
  - sin permisos de exportar; el listado de leads se ve, pero marcado para exportar da 403, igual que registrar la exportación y bajar la plantilla de clientes;
  - la pantalla abierta queda anotada;
  - el administrador ve la sesión, el supervisor no puede cortarse a sí mismo, el administrador corta, la sesión deja de valer y la consola vuelve con «cortada».
  - Así apareció un fallo, ya corregido: esa empresa tiene la suscripción vencida y el sistema en solo lectura bloqueaba también «Cortar acceso».
- **Pantallas de consulta:** en local se abrieron todas las de la empresa que no llevan parámetros (187) con una sesión de supervisión, en E2E y en «Empresa Ejemplo SAC», la que tiene 29 módulos.
  - Antes del ajuste de la transacción, 22 fallaban porque creaban sus datos iniciales.
  - Después, ninguna falla, y la base quedó igual que antes: no se crearon ni plan contable, ni embudos, ni calendario, ni tipos de ausencia.
- **Navegador:**
  - el botón y el formulario en la ficha de la empresa;
  - el Panel de control con la franja y la cuenta regresiva;
  - un intento de alta rechazado con su mensaje;
  - «Volver a la consola», que borra la sesión y deja anotada la salida;
  - la vuelta sola al vencer, con su aviso.
- **Lo que no se probó:** la entrada con la contraseña real del superadmin; la cubre la prueba automática.

## Pendiente

- Acceso con escritura que la empresa tenga que aprobar: hoy no existe, el supervisor nunca escribe. Queda para otra tanda.
- No se vio en el navegador la franja de la empresa con «Cortar acceso» ni los candados de exportar en modo supervisor: se probaron por la API y con las pruebas automáticas.
