# Pie de la landing, Casos editables y videos cortos

Fecha: 2026-12-01.

## 1. Qué se pidió

Tres arreglos de la landing:

1. **Las tres tarjetas de video** (Tesorería, Inventario y Pagos masivos) abrían el video principal. La usuaria eligió grabarlas de verdad.
2. **Enlaces del pie que iban a `#`:**
   - crear las páginas con contenido (Nosotros y Contacto comercial);
   - quitar las demás por ahora (Documentación API, Novedades, Partners, Centro de ayuda y Estado del servicio).
3. **«Casos»:** eran ejemplos inventados. La usuaria pidió poder agregarlos desde la consola.

## 2. Qué se cambió

### 2.1. Pie y páginas nuevas

- **Pie:** quedan solo los enlaces que llevan a algo. Nosotros y Contacto comercial van a sus páginas, y se quitaron los cinco que no tenían contenido.
- **`/nosotros`:**
  - qué es IntelectaERP y a quién sirve;
  - cuatro principios, cada uno respaldado por algo que el sistema hace hoy:
    - un solo dato de la cotización al asiento;
    - hecho para Perú;
    - datos aislados por empresa;
    - acompañamiento en la puesta en marcha;
  - los datos de la empresa: razón social, RUC y dirección, los mismos del Libro de Reclamaciones (`COMPLAINTS_PROVIDER_*`).
- **`/contacto`:**
  - demo de 30 minutos;
  - WhatsApp y correo, con el horario de atención;
  - los canales salen de Consola → Configuración: lo que cambie el superadmin se ve en la página en un minuto.
- **Diseño:** ambas usan la cabecera y el pie del blog, viven en el dominio público y Google las indexa.

### 2.2. Casos editables (migración `2026_12_01_000500`)

- **Tabla `landing_cases`**, de la plataforma. Cada caso guarda:
  - quién lo dice, y el rubro y la ciudad;
  - el testimonio;
  - hasta 2 cifras;
  - el orden, si está publicado y si el cliente autorizó publicarlo.
- **La base no deja publicar un caso sin esa autorización.**
- **API:**
  - `GET /v1/public/landing-cases` devuelve los 3 primeros publicados, por orden;
  - `GET/POST/PUT/DELETE /v1/superadmin/landing-cases` para la consola, con auditoría.
- **Consola → Casos** (nuevo en el menú):
  - indicadores de en la landing, publicados y borradores;
  - tabla con el estado de cada caso: en la landing, publicado fuera de los 3 primeros, o borrador;
  - formulario con las cifras y la casilla de autorización (sin ella no se puede marcar «Publicar»);
  - borrar con confirmación, y exportar.
- **Landing:**
  - muestra los casos publicados, con el primero destacado; la cuadrícula se ajusta a 1, 2 o 3 casos;
  - **sin casos publicados, el bloque y el enlace «Casos» del pie no se muestran**; en el modo edición queda un aviso para el superadmin;
  - se quitaron los tres testimonios de ejemplo y la nota «Contenido de ejemplo».

### 2.3. Videos cortos

- **Cada tarjeta abre su propio video** (`public/videos/{tesoreria,inventario,pagos-masivos}.mp4`) en un modal nuevo, con su póster y su duración real.
- **El video se pausa al cerrar el modal.**

- **Formato:** grabados en el sistema real con la empresa de ejemplo «Servicios Técnicos Andinos S.A.C.» (EMP-973A9D, solo en la base local). Son MP4 H.264 1920x1080 a 25 fps constantes, sin zoom (los fotogramas se capturan del navegador y ffmpeg los arma a ritmo fijo), con las tarjetas y los subtítulos del video principal.

| Video | Duración | Tamaño | Qué muestra |
|---|---|---|---|
| `tesoreria.mp4` | 1:24 | 8,4 MB | Flujo de caja a 13 semanas con el detalle de una semana; cuentas por cobrar y por pagar y órdenes de compra que lo alimentan |
| `inventario.mp4` | 1:43 | 9,8 MB | Almacenes (central, de obra y la camioneta del técnico), stock y traslados; el técnico consume material en la OT desde su teléfono; el stock y el kárdex bajan |
| `pagos-masivos.mp4` | 2:21 | 13,9 MB | Cuenta bancaria en la ficha del proveedor; lote de 4 facturas; aprobación de Gerencia; archivo del banco; confirmación, y el banco y el flujo actualizados |

- **Datos de ejemplo:** se cargaron por la API, solo en esa empresa (proveedores con cuenta, facturas de compra y venta, órdenes de compra, contratos, almacén de obra, artículos y una OT). Los guiones y el montaje quedaron fuera del repo.
- **Errores del sistema vistos al grabar (no arreglados, ver pendientes).**

## 3. Cómo se probó

- **`LandingCaseTest`:**
  - publicar exige la autorización, y la base también lo impide;
  - como máximo 2 cifras;
  - la landing recibe solo los 3 primeros publicados, por orden, y no ve la autorización;
  - despublicar, borrar, auditoría y exportación;
  - `erp_app` no lee la tabla.
- **La suite completa:** 409 pruebas en verde.
- **Navegador**, en una compilación de producción local:
  - **landing sin casos:** no se ve el bloque ni el enlace del pie;
  - **landing con dos casos** de prueba (cargados en la base local y borrados después): el bloque y el enlace se ven, con la cuadrícula a dos columnas;
  - **pie:** solo enlaces con destino; quedan los íconos de redes sociales (ver pendientes);
  - **`/nosotros` y `/contacto`:** cargan con los datos de la empresa y los canales, y en celular (390 px) no se desbordan;
  - **consola → Casos**, con la API simulada (no hay sesión de superadmin local): crear un caso con cifra, autorización y publicación; «Publicar» deshabilitado sin autorización; borrar.

## 4. Despliegue (2026-12-01)

- **Lo que se subió:** GitHub y el servidor quedan en `a1d2884`. `deploy.sh` respaldó antes de actualizar (`/root/backups/erp/20261201_140332_antes_deploy_f5aa0ac`; registro en `/root/backups/deploy_20261201_landing.log`), corrió la migración `2026_12_01_000500` y recompiló la web.
- **Lo que se comprobó después:**
  - `/nosotros` y `/contacto` responden con el RUC y los canales;
  - los tres videos y sus pósters se sirven, también por partes, para poder adelantar;
  - la landing tiene las tres tarjetas nuevas y ya no los enlaces quitados;
  - no hay casos publicados, así que el bloque «Casos» no se muestra;
  - la consola de casos pide sesión;
  - sin errores en el log de la API;
  - de los procesos pm2, solo se reinició el del ERP.

## 5. Pendiente

- **Contacto de la plataforma en producción:** WhatsApp y correo siguen con datos de ejemplo (51999999998, soporte@erp-saas.com), y `/contacto` los muestra. Hay que poner los reales en Consola → Configuración.
- **Íconos de redes sociales del pie** (LinkedIn, YouTube, Facebook y X): siguen yendo a `#`. Faltan las direcciones reales, o quitarlos.
- **Promesas de la landing que no se cumplen hoy:**
  - el bloque de seguridad dice «Respaldos diarios cifrados… con recuperación a un punto en el tiempo», y producción no tiene respaldos diarios ni fuera del servidor;
  - dice «API abierta y documentada», y no hay documentación pública.
  - Conviene ajustar los textos o cumplirlos.
- **Errores vistos al grabar los videos** (los tres primeros, arreglados en [2026-12-01_lotes-de-pago-y-menu-landing.md](2026-12-01_lotes-de-pago-y-menu-landing.md)):
  1. **Finanzas no puede armar lotes de pago:** el formulario del lote pide las cuentas de cargo a `/v1/supplier-payments/options`, que exige `payables.pay`. Un rol con `payment_batches.create` sin ese permiso ve «No hay cuentas bancarias activas en PEN».
  2. **El detalle del lote se cierra al descargar el archivo del banco**, porque se recarga la lista; hay que volver a abrirlo para confirmar.
  3. **Al guardar una ficha en Clientes y actores**, el aviso dice «Party actualizada» (en inglés).
  4. **El archivo del banco no entra en el visor:** las líneas largas del TXT se cortan a la derecha.
  5. **Hora de una OT creada por la API** sin zona horaria: se ve 5 horas antes. Puede ser solo cómo se envió.
