# Revisión del diseño con cada rol (26/12/2026)

Se recorrieron todas las pantallas con los ocho roles de la empresa y los tres del portal de clientes, en computadora, tablet y celular, en claro y en oscuro. Ninguna página se desbordaba hacia los lados; se corrigieron estos detalles:

| Dónde | Qué pasaba | Cómo quedó |
|---|---|---|
| Listados en el celular (Clientes, Leads, Usuarios, Cobranza, Notificaciones) | Nombres, correos y códigos largos se salían de su tarjeta | Bajan de línea |
| Barra de arriba en celular y tablet | El título se cortaba («Cliente…») | Sin migas en esos tamaños; el título puede ir en dos líneas. El buscador ancho y el nombre del usuario aparecen desde 1280 px |
| Avisos amarillos y rojos (plan, suscripción) en el celular | La etiqueta se partía en tres líneas | En una línea, con el texto debajo |
| Fichas en pantallas de 1024 px | Se cortaba el nombre del responsable | Baja de línea |
| Consola, Planes SaaS en pantallas medianas | Se cortaban los nombres de los módulos | Una tarjeta por fila en tablet, dos hasta 1280 px y tres desde ahí |
| Consola, ventana «Nuevo plan» en el celular | Los módulos y características se salían de su recuadro | Un dato por fila |
| Puesta en marcha, lotes de pago, aviso de instalar del portal y Configuración de la consola, en modo oscuro | Letra blanca sobre celeste | Fondo más oscuro |

Archivos: `globals.css`, `Header.tsx`, `GlobalSearch.tsx`, `AppShell.tsx`, `proto.tsx`, `OnboardingWizard.tsx`, `PaymentBatchesList.tsx`, `PortalInstallPrompt.tsx`, `PlansView.tsx`, `SaasPlanDrawer.tsx`, `PlatformSettingsView.tsx`.

La consola de la plataforma se recorrió con la sesión del superadministrador (17 pantallas y 3 fichas, sus pestañas y ventanas principales), sin guardar nada.

## Colores del tema de fábrica

El tema «IntelectaERP» se calculaba a partir del celeste del logo (`#1B8FC9`), así que la vista previa, «Probar en el sistema» y las empresas que subían su logo sin elegir color volvían a los azules anteriores al rediseño. Ahora ese tema usa siempre los colores del sistema: menú, botones, portal de clientes y página de ingreso.

- Lo guardado no cambia: `#1B8FC9` sigue significando «sin color propio». Las empresas con otro color se ven igual.
- Con un color de acento propio se respeta el acento sobre los colores de fábrica.
- Los PDF, Excel y correos siguen con el celeste del logo.
- Los valores están en `FACTORY_VARS` (`lib/branding.ts`) y repiten los de `globals.css`: si se cambian en uno, se cambian en el otro.
