# Propuesta: asistente de preguntas del ERP

*Para decidir antes de construir. Fecha: 2026-12-10.*

## De dónde sale

El gestor de proyectos que compartieron (gestor.eggp.edu.pe) tiene un **asistente**: un botón redondo abajo a la derecha (también Alt+K) que responde preguntas escritas con palabras propias. Lo revisé solo mirando, sin enviarle preguntas. Funciona así:

- **No usa inteligencia artificial.** Busca palabras clave en la pregunta y le asigna un puntaje a cada respuesta posible; si ninguna llega al mínimo, dice que no entendió.
- **Preguntas de ejemplo según el perfil.** Al consultor le sugiere «¿Qué tengo pendiente?», al jefe «¿Qué tengo por revisar?» y al administrador «¿Cómo van los proyectos?».
- **Responde con datos** que pide a su propio servidor:
  - un resumen de pendientes;
  - el contexto de un proyecto por su código;
  - listas como vencimientos o atrasados;
  - los datos de una persona o una entidad.
- **15 guías de «cómo hacer»** (subir un entregable, calificar, restaurar desde la papelera, activar la verificación en dos pasos…). Cada una trae sus pasos, un botón que lleva a la pantalla y la pregunta «¿Le sirvió?».
- **Aprende sinónimos:** guarda cómo llama la institución a sus cosas.
- **Avisa en el panel:** «El asistente encontró pendientes: 17 actividades atrasadas».

## Lo que ya tiene el ERP y se reutiliza

- **El panel de control** (`DashboardController`) ya calcula, según los permisos de cada persona:
  - lo que requiere atención: cotizaciones por aprobar, tickets con el SLA vencido o en riesgo, cuentas vencidas, clientes sobre su límite, comprobantes rechazados por SUNAT, órdenes bloqueadas o sin técnico, etc.;
  - los indicadores de cada módulo.
- **El buscador** (`/search`) encuentra clientes, proveedores y trabajadores.
- **El manual** (`lib/help`) tiene 80 temas con pasos, acciones, preguntas frecuentes y sinónimos de búsqueda. Desde hoy, además, se recorta según el rol. Esas son las guías de «cómo hacer»: no hay que escribirlas de nuevo.
- **Las protecciones de siempre:** la separación entre empresas (RLS), los permisos, el alcance de cada rol (Propios, Sede, Equipo) y los módulos del plan.

## Cómo lo haría

### 1. Una pieza intercambiable que entiende la pregunta

Igual que el antivirus (`AntivirusScanner`), el que entiende la pregunta sería una pieza que se elige en el `.env`:

```
ASSISTANT_ENGINE=rules   # hoy: reglas, sin costo y sin enviar datos a nadie
# ASSISTANT_ENGINE=llm   # más adelante, si se decide
```

Las dos piezas cumplen el mismo contrato:

- **Reciben:** la pregunta, y la lista de *consultas* que esa persona puede usar (ya filtrada por permisos y plan).
- **Devuelven:** qué consulta ejecutar y con qué datos (por ejemplo: `receivables.overdue`, sin parámetros; `work_order.status`, con el código `OT-2026-0042`), o qué tema del manual mostrar.

**Ni las reglas ni la IA tocan la base de datos.** Solo eligen una consulta de la lista. Las consultas las corre el ERP, con la sesión de la persona, así que respetan siempre la empresa, los permisos y el alcance. Si mañana se conecta una IA, no puede ver nada que la persona no vea, ni ejecutar acciones.

### 2. Un catálogo de consultas (solo lectura)

Cada consulta se declara una sola vez con:

- su permiso;
- su módulo;
- sus palabras clave y preguntas de ejemplo;
- la función que la responde, reutilizando la lógica del panel donde exista;
- un enlace «Ver en el módulo», con el filtro aplicado.

Primera tanda propuesta, unas 20 consultas:

| Área | Consultas |
|---|---|
| Pendientes | ¿Qué tengo pendiente? (lo mismo que «Requiere atención» del panel, para esa persona) · ¿Qué vence esta semana? |
| Comercial | Cotizaciones por aprobar · Cotizaciones de un cliente · ¿Cómo va la cotización COT-…? · Contratos por vencer |
| Operaciones | Mis órdenes de hoy (técnico) · Órdenes bloqueadas o sin técnico · ¿Cómo va la OT-…? · Proyectos atrasados |
| Soporte | Tickets con el SLA vencido o en riesgo · ¿Cómo va el ticket …? |
| Finanzas | Cuentas vencidas (total y las mayores) · ¿Cuánto me debe el cliente X? · Facturación del mes · Comprobantes rechazados por SUNAT |
| Compras e inventario | Órdenes de compra por aprobar · Artículos bajo el stock mínimo |
| Personas | Datos de un cliente o proveedor (con el buscador ya existente) |

A eso se suman las **80 guías del manual** como respuestas de «cómo hacer»: cada una con sus pasos, «Ir al módulo» y «Ver en el manual».

### 3. Pantalla

- Botón flotante abajo a la derecha y atajo Alt+K, en el panel de la empresa y en la consola. En la consola, las consultas serían de la plataforma: empresas por vencer, solicitudes de demo, copias fallidas…
- Preguntas de ejemplo según lo que la persona puede usar: al técnico, sus órdenes; a finanzas, las cuentas vencidas.
- Respuestas en tarjetas: una cifra con su enlace, o una lista corta de hasta 8 filas con «Ver todo en el módulo».
- Si la pregunta pide algo sin permiso, responde «Eso no está en tu rol» con un candado. Nunca dice la cifra.
- «¿Te sirvió?» al pie de cada respuesta. Las preguntas que no entendió quedan registradas (sin datos personales) para mejorar las reglas.
- Con los colores de la empresa y el modo oscuro.

### 4. Sinónimos por empresa (opcional)

Como en el gestor, el administrador podría enseñarle palabras propias: «guía» = orden de trabajo, «boleta» = comprobante. Se guardan por empresa, con RLS.

## Si más adelante se conecta una IA

Ya quedaría preparado: solo se cambia la pieza del punto 1. Antes habría que decidir:

- **Qué sale del servidor.** Para elegir la consulta, basta con enviar la pregunta y los nombres de las consultas permitidas, sin datos de la empresa. Si además se quiere que la IA *redacte* la respuesta con las cifras, esas cifras sí saldrían al proveedor.
- **Aviso a los clientes:** sus datos (y los de sus clientes) pasarían por un tercero. Conviene que cada empresa lo active ella misma (apagado por defecto) y que se mencione en la política de privacidad.
- **Costo:** se paga por consulta. Habría que poner un límite por empresa y por plan; la tabla de planes ya tiene el campo `consumption` para eso.
- **Proveedor y región** de los datos.

## Esfuerzo estimado

| Parte | Qué incluye |
|---|---|
| API | Catálogo de consultas, motor de reglas, endpoint `POST /assistant/ask` (solo lectura, con límite de peticiones), registro de las preguntas no entendidas, pruebas por permiso, alcance y empresa |
| Web | Botón y panel, tarjetas de respuesta, preguntas de ejemplo por rol, conexión con el manual |
| Consola | Sus propias consultas de plataforma |

Haría primero la API con unas 20 consultas y las guías del manual, y la pantalla de la empresa; la consola y los sinónimos, después.

## Para decidir

1. ¿Empezamos con la primera tanda de consultas de la tabla, o quieres agregar o quitar alguna?
2. ¿También en la consola, o solo para las empresas al principio?
3. ¿Sinónimos por empresa en esta primera versión, o después?
