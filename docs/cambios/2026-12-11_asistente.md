# Asistente de preguntas (empresa y consola)

Fecha: 2026-12-11 (trabajo del 10/12 por la noche).

## 1. Qué se pidió

Un asistente como el del gestor de proyectos (botón redondo abajo a la derecha, Alt+K) que responda preguntas con los datos del sistema. La propuesta está en `docs/propuesta-asistente.md`.

**Decisiones de la usuaria:**

1. **Sin IA por ahora, pero listo para conectarla después.**
2. Va la primera tanda de consultas de la propuesta, tal cual.
3. Va **en la empresa y en la consola**.
4. Los **sinónimos por empresa** entran en esta primera versión.

## 2. Cómo funciona

- **Pieza intercambiable:** quien entiende la pregunta se elige con `ASSISTANT_ENGINE` (`config/assistant.php`). Hoy es `rules` (`RuleEngine`).
  - Una IA solo tendría que cumplir `AssistantEngine::interpret()`: recibir la pregunta y la lista de consultas (solo su descripción) y devolver cuál elegir y con qué código o nombre.
  - **Ni las reglas ni una IA consultan la base.** La consulta la ejecuta el ERP con la sesión de la persona: sus permisos, su alcance (Propios, Equipo, Sede, Toda la empresa), su empresa (RLS) y los módulos de su plan.
- **Reglas:**
  - Palabras clave con puntaje: una frase completa vale 4, una palabra 3 y una palabra parecida 1. El mínimo es 3.
  - Un código (COT-, OT-, TKT-, PRY-, CTR-) decide la consulta.
  - Los sinónimos de la empresa se aplican antes.
  - El nombre de un cliente sale de lo que queda de la pregunta; por ejemplo, «Minera Los Andes» conserva su «Los».
  - Los «¿cómo hago…?» y «¿dónde…?» no van a datos: los responde el manual, con los temas ya recortados por rol.
- **Consultas de la empresa** (`TenantIntents`, 21; todas de solo lectura y sobre los modelos con alcance):
  - **Generales:** mis pendientes (lo mismo que «Requiere atención» del panel; se reutiliza `DashboardController`) y lo que vence esta semana.
  - **Comercial:** cotizaciones por aprobar, cotizaciones de un cliente, estado de una cotización, contratos por vencer y estado de un contrato.
  - **Operaciones y soporte:** mis órdenes de hoy, órdenes bloqueadas o sin técnico, estado de una orden, proyectos atrasados, estado de un proyecto, tickets con el SLA vencido o en riesgo y estado de un ticket.
  - **Finanzas:** cuentas vencidas, saldo de un cliente, facturación del mes y comprobantes rechazados por SUNAT.
  - **Compras, inventario y contactos:** órdenes de compra por aprobar, artículos bajo el mínimo y datos de un cliente o proveedor.
- **Consultas de la consola** (`PlatformIntents`, 10; con el usuario de base de la consola, que solo ve datos de control): pendientes, pruebas por vencer, suscripciones por vencer, ingresos recurrentes, empresas nuevas, salud, demos, reclamos, copias de las empresas y datos de una empresa.
- **Sin permiso o sin módulo:** responde «Eso no está en tu rol» o «no está en el plan», con un candado y sin ninguna cifra. Las sugerencias solo muestran lo que la persona puede usar.
- **Sinónimos** (`assistant_aliases`, con RLS):
  - Los enseña quien tiene `tenant.manage`, con el birrete del panel; por ejemplo, «guía» = «orden de trabajo».
  - Cada alta y cada baja queda en auditoría.
- **Registro** (`assistant_questions`, con RLS):
  - Guarda qué consulta se respondió y si sirvió.
  - El texto solo se guarda cuando no se entendió, con los números cambiados por `#`, y se borra a los 90 días.
  - La app solo puede cambiar la columna `helpful`.
  - No se registran los saludos ni los «¿cómo hago…?».
  - La consola no guarda preguntas.
- **Web** (`components/assistant/AssistantPanel.tsx`):
  - Botón con el color de la empresa y Alt+K; Esc lo cierra.
  - En el teléfono ocupa toda la pantalla.
  - Respuestas en tarjetas: cada fila lleva a su registro y hay un enlace «Ver en el módulo». Pregunta «¿Te sirvió?».
  - La conversación se guarda solo en la pestaña (`sessionStorage`, últimos 40 mensajes).
  - No va en la App del técnico (`/campo`), que tiene su propio diseño sin conexión.
- **Manual:** temas nuevos «Asistente (Alt+K)» en Cuenta y «consola-asistente» en la consola.
- **Suscripción vencida:** se puede seguir preguntando, porque solo consulta (`EnsureSubscriptionWritable`).

## 3. Archivos

- **API:**
  - `database/migrations/2026_12_11_000100_assistant.php`
  - `config/assistant.php`
  - `app/Services/Assistant/` (`AssistantEngine`, `AssistantIntent`, `RuleEngine`, `Assistant`, `TenantIntents`, `PlatformIntents`)
  - `app/Http/Controllers/AssistantController.php`
  - `.../SuperAdmin/PlatformAssistantController.php`
  - Rutas en `routes/api.php`
  - En `DashboardController`, `attentionFor()` y `billedMonths()` públicos
  - `EnsureSubscriptionWritable`
  - `database/schema_reference.sql`, regenerado
- **Web:**
  - `components/assistant/AssistantPanel.tsx`
  - `searchTopics()` y los temas del asistente en `lib/help/index.ts`
  - `AppShell.tsx` y `app/superadmin/layout.tsx`

## 4. Cómo se probó

- **`tests/Feature/AssistantTest.php`:** 5 pruebas.
  - El motor reconoce códigos, palabras, sinónimos y nombres.
  - Cada persona recibe solo lo de su rol, su alcance y su plan:
    - el técnico no encuentra la orden de otro ni la de otra empresa;
    - sin permiso, no hay cifras;
    - sin el módulo, aparece el candado de plan.
  - Los clientes de otra empresa no aparecen.
  - Sinónimos y registro:
    - solo el administrador enseña palabras;
    - no se admiten duplicados, aunque cambien las mayúsculas;
    - cada alta queda auditada;
    - las preguntas se guardan sin números;
    - «¿Te sirvió?» solo lo marca quien preguntó;
    - la app no puede reescribir una pregunta.
  - Las 31 consultas se ejecutan sin error con todos los permisos.
  - La consola responde solo al superadmin.
- **40 preguntas reales de prueba:** todas se dirigen a la consulta correcta, salvo los «¿cómo…?», que van al manual a propósito.
- **Navegador, como `tecnico@erp-saas.test`:**
  - Alt+K abre el asistente con sugerencias de técnico.
  - «¿Qué órdenes tengo hoy?» muestra sus 3 órdenes.
  - «¿Cómo va la OT-2026-0007?» muestra su ficha.
  - «¿Cuánto tenemos vencido por cobrar?» responde con candado.
  - «¿Cómo registro mis horas?» muestra los pasos del manual.
  - Se ve bien en modo claro, en modo oscuro y a pantalla completa en el ancho de teléfono.
  - Sesión cerrada al terminar.
- **No se probó en el navegador:** la consola y el panel de enseñar palabras, porque esas cuentas piden un código por correo. Están cubiertos por las pruebas de la API.

## 5. Para conectar una IA más adelante

Ver «Si más adelante se conecta una IA» en `docs/propuesta-asistente.md`: qué datos salen del servidor, aviso a los clientes, límite de costo por plan y proveedor. La IA solo debería elegir la consulta. No debería redactar con las cifras, salvo que se decida lo contrario.

## 6. Corrección tras la primera prueba en producción

- **El panel se veía transparente:** usaba una variable de color que no existe (`--app-bg`). Ahora usa la del fondo de página (`--app-page`), sólida en modo claro y oscuro y con el tono de la empresa.
- **«Ver mis órdenes» parecía no hacer nada:** el panel quedaba abierto encima de la pantalla y, si ya se estaba en ella, no cambiaba nada visible. Ahora el panel se cierra al abrir cualquier enlace de una respuesta o del manual. La conversación se conserva al volver a abrirlo.
