# Rediseño del sistema por dentro, según el rol

Fecha: 2026-12-23. Pedido del cliente: el sistema se veía «muy técnico» y «muy IA»; pidió una vista más profesional y ejecutiva, y presentar herramientas y datos según el rol.

Solo cambia `apps/web`. No hay cambios de API, permisos, base de datos ni variables de entorno. Ninguna ruta cambió.

## Qué cambió

### Inicio por puesto de trabajo (`components/dashboard/home/DashboardView.tsx`)

- Reemplaza al «Panel de control». Orden: qué empezar, etapas del trabajo, por atender, herramientas, resultados.
- **Del pedido al cobro:** Por vender → En trabajo → Por facturar → Por cobrar, con lo que hay en cada etapa. Se arma con los datos que `GET /v1/dashboard` ya entregaba; con menos de dos etapas al alcance, no sale.
- **Por atender:** la frase y el verbo de cada pendiente salen de `PENDING` en `lib/workspace.ts` (clave de la API → singular, plural, acción). Una clave nueva de la API que no esté ahí sale con el texto de la API.
- Ya no se muestran el identificador interno de cada movimiento ni «Qué está funcionando» cuando no hay conexiones. La exportación de la actividad sigue en Historial de cambios.

### El puesto se deduce de los permisos (`lib/workspace.ts`)

`workFocus()` decide entre dirección, ventas, operaciones, finanzas, soporte, campo y general. **Nunca usa el nombre del rol**, porque cada empresa puede llamarlo como quiera. De él dependen los botones de arriba, «Tu día a día» y el orden de los gráficos.

### Menú (`lib/menu.ts` y `components/layout/Sidebar.tsx`)

- `MENU_ITEMS` pasó de `AppShell.tsx` a `lib/menu.ts`. Cada pantalla tiene `hint` (qué hace) y, si cambió de nombre, `aka` (el anterior: Ctrl K lo sigue encontrando).
- Arriba, «Tu día a día»: hasta 8 pantallas, elegidas con la estrella. Se guardan en el navegador (`erp-favorites-<puesto>`).
- Las áreas arrancan plegadas, salvo la de la pantalla abierta. Lo que la persona abre o cierra se recuerda, como antes.
- «Mi perfil» queda solo en el menú de usuario de la cabecera; el usuario ya no se repite en la barra.
- La consola de la plataforma usa la misma barra, sin «Tu día a día» y con sus grupos abiertos.

| Antes | Ahora |
| --- | --- |
| Panel de control | Inicio |
| Pipeline | Oportunidades |
| Puntuación de leads | Prioridad de leads |
| Clientes y actores | Clientes y contactos |
| Solicitudes del portal | Solicitudes de clientes |
| Tickets y SLA | Tickets de atención |
| SLA por contrato | Tiempos de atención |
| Calendario laboral y SLA | Horario laboral y feriados |
| Recurrencia | Servicios recurrentes |
| Pasarelas de pago | Pagos en línea |
| SIRE (ventas y compras) | Registro de ventas y compras (SIRE) |
| Auditoría | Historial de cambios |
| Credential Vault | Bóveda de claves |
| Workflows | Automatizaciones |
| Seguridad y aislamiento | Seguridad |

También cambiaron textos dentro de las pantallas: OT → orden de trabajo, CORE → ya registrado, SLA → plazo, Kanban → tablero, snapshot → acordado. El manual quedó al día.

### Accesos directos que abren el formulario (`lib/open-new.ts`)

`/work-orders?nuevo=1` abre el formulario al llegar, si la persona puede crear. Funciona en órdenes de trabajo, tickets, cobros, leads y clientes.

### Aspecto

- Letra Libre Franklin en lugar de Poppins. La clave `poppins` guardada en las empresas se conserva para no tocar sus datos, pero ahora muestra Libre Franklin.
- Color de acción `#13688F` (`--p-accent` en `globals.css`), con contraste AA para texto blanco. Los `#1B8FC9` fijos de las pantallas pasaron a la variable; por eso ya no hacen falta las reglas `.tenant-brand [class*=…]`.
- Barra lateral de un solo tono; las marcas de empresa se siguen aplicando.
- `Kpis` es una franja con divisiones, sin franja de color ni ícono en cuadro. `Filters` ya no va en una caja. Tarjetas con línea fina, sin sombra. Sin etiquetas en mayúsculas.
- Página de ingreso nueva. La de cada empresa (`/e/…`) conserva su fondo y sus textos.

## Referencias del mercado

Jobber (trabajo e ingresos por etapa y lista de pendientes), Oracle NetSuite (centros por rol), Microsoft Business Central (acciones y pendientes por rol) y SAP Fiori (pendientes, apps favoritas e indicadores en la misma página).

## Qué se probó

Tipos y lint sin errores. En Chrome, con una API simulada que usa la matriz de `BaseRoles.php`: inicio de administrador, gerencia, ventas, operaciones, finanzas y soporte, app del técnico, claro y oscuro, computadora y celular, marca de empresa y plan reducido. Se abrieron las 76 pantallas: 71 cargan sin errores ni desbordes. Las otras 5 (activos, órdenes de compra, comprobantes de proveedor, ausencias e historial) no se pudieron revisar con esos datos simulados; fallan igual con la versión anterior.

## Pendiente

- Probar con la API real, sobre todo esas cinco pantallas.
- `npm run build` normal: se compiló con webpack y fuentes locales, por falta de acceso a Google Fonts.
- Los mensajes de error que envía la API aún dicen «Clientes y actores» y «Credential Vault». No se tocaron porque sus pruebas comprueban esos textos.
