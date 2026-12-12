# Acciones sin permiso: se ocultan en lugar de salir con candado

Fecha: 2026-12-12.

## 1. Qué se pidió

Hubo un reclamo: "en los proyectos hay opciones que, al hacer clic, dicen que no tienes permiso". La usuaria decidió **ocultar al rol lo que no puede usar**.

Hasta ahora regía la regla del prototipo (2026-10-05): sin permiso, el botón se veía deshabilitado, con candado y el mensaje «Tu rol no tiene permiso …». Desde hoy, **cada rol solo ve las acciones que puede usar**. La protección real sigue en la API: cada ruta exige su permiso y su alcance, como antes.

## 2. Qué se cambió (solo la web)

- **`Btn` y `LinkBtn`** (`components/ui/proto.tsx`): con `permission` y sin ese permiso, **no se dibujan**. Mientras se cargan los permisos tampoco aparecen, para que no se vea un botón un instante y desaparezca. Como todas las acciones del sistema usan estos dos componentes, el cambio llega a todos los módulos.
- **Kanban** (`ui/kanban.tsx`): el «Mover a…» con candado (`MoveLocked`) ya no se muestra.
- **Proyecto → Tareas:** sin `tasks.manage` no aparece el candado al lado del título de la tarea.
- **Proyecto → Entregables:** sin `deliverables.view` la pestaña no aparece.
- **Horas y costos:** las pestañas «Horas por aprobar» (sin `time_entries.approve`), «Costos por aprobar» y «Todos los costos» (sin `cost_entries.view`) no aparecen.
- **Agenda:** sin `agenda.create` no aparece el «+» de cada día.
- **Clientes y actores (tabla):**
  - sin `core.manage`, la celda muestra solo el dato, sin candado, y el menú de columnas no ofrece «Agregar columna nueva»;
  - sin `core.delete`, el menú no ofrece «Eliminar columna».
- **CRM:**
  - sin `activities.manage`, el círculo de una actividad solo muestra si está realizada y no es un botón;
  - sin `core.manage`, al convertir un lead no aparece «Crear organización + cliente».
- **Soporte → Ticket:** sin `tickets.manage` no aparece la caja de respuesta; la conversación se puede leer.
- **Flujos automáticos:** sin `workflows.manage` no aparece el interruptor; el estado se sigue leyendo («Inactivo»).
- **Respaldo y mantenimiento → Exportar datos rápidos:** solo salen los reportes que el rol puede exportar. Si no puede exportar ninguno, el bloque no aparece.

## 3. Qué no cambió, a propósito

- **Módulos fuera del plan de la empresa:** siguen en el menú con la etiqueta «Plan» (o «Apagado») y la ventana que invita a subir de plan. Esto lo maneja la barra lateral (`lockReason`), no el permiso del rol: ocultar se aplica solo a lo que el rol no puede hacer, no a lo que el plan no incluye.

- **Pantallas de configuración en modo lectura** (Marca, Apariencia, Página de ingreso, Calendario y SLA, Reglas de aprobación, Seguridad, Mensajería, Roles y permisos): quien puede verlas pero no cambiarlas sigue viendo los datos con la etiqueta «Solo lectura» o un aviso. Son datos, no botones que fallen.
- **Avisos dentro de una ficha cuando falta el permiso de ver otro módulo** (por ejemplo, «Saldos bancarios» en Cuentas por pagar o «Cotizaciones» en una oportunidad): se dejaron como estaban, con su aviso. Si también se quieren ocultar, es otro cambio.
- **API:** sin cambios.

## 4. Cómo se probó

- `npx tsc --noEmit` sin errores y `eslint` de los 11 archivos sin avisos.
- Por la API, con cada cuenta limitada de Tenant AB:
  - **Ventas y Soporte** no tienen Proyectos (403);
  - **Operaciones** lo gestiona en su sede;
  - **Técnico** solo ve sus proyectos;
  - **Finanzas** ve todos los proyectos y aprueba costos.
- En el navegador (app.localhost:3000):
  - **Finanzas**, en la lista y la ficha de PRY-2026-0003, ve cero candados y ningún «no tiene permiso». No aparecen Nuevo proyecto, Editar, Registrar horas, Nueva tarea ni la pestaña Entregables. En Costos sí aparecen Aprobar y Rechazar. En Horas y costos no aparece «Horas por aprobar».
  - **Técnico**, en la misma ficha, también ve cero candados. No aparecen Editar ni los cambios de estado del proyecto. Sí aparecen Registrar horas, Nueva tarea, Editar tarea, Mover a…, Registrar costo, los entregables y Registrar material, que corresponde a su permiso de inventario para el consumo en campo.
- Las sesiones de prueba se cerraron con «Salir».
