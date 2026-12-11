# Modificar Landing: editor en vivo, arrastrar y orden en borrador

Fecha: 2026-12-11. Sigue a [2026-12-11_constructor-de-landing.md](2026-12-11_constructor-de-landing.md) (commit 4f9db2b).

## 1. Qué se pidió

El constructor de la landing estaba bien, pero se pidió que se pareciera a WordPress: **ver la página mientras se edita**, y también **arrastrar las secciones** para ordenarlas sobre la página.

Se eligió la opción «panel al lado de la página», como el «Personalizar» de WordPress. Se descartó escribir directo sobre la página (como Elementor) porque:

- choca con el traductor y las animaciones de la landing;
- las listas, las imágenes y el video igual necesitan un panel.

La usuaria también aprobó que **el orden y los ocultos queden en borrador**. Antes se aplicaban al instante para todos los visitantes. Ahora un solo botón, «Publicar cambios», publica todo junto.

El diseño está en `docs/superpowers/specs/2026-12-11-landing-editor-en-vivo-design.md`.

## 2. Qué se cambió

### 2.1. Consola → Modificar Landing

- **Dos formas de editar**, en pestañas: **«Editar en vivo»** (por omisión) y **«Lista»**. «Lista» es la pantalla anterior, con indicadores, tabla, exportación y ventana de cada sección: no se quitó nada.
- **«Editar en vivo»:**
  - **Izquierda, el panel:**
    - la lista de bloques, cada uno con su asa para arrastrar, flechas, ojo y estado;
    - «Nueva sección»;
    - botones «Textos de» para el anuncio, la portada y el pie, que no son bloques ordenables.
  - Al elegir un bloque, el panel muestra:
    - en una sección nueva, sus campos (los mismos de la ventana), con «Despublicar» o «Borrar»;
    - en un bloque fijo, sus textos fijos.
  - **Derecha, la landing real** en un marco (`/?preview=1&live=1`, en el mismo dominio del sistema). **Cada letra se ve al instante**, sin guardar.
  - **Clic en la página:**
    - un texto abre el formulario de su bloque, con ese campo enfocado;
    - una sección abre su formulario.
    - Mientras se edita, los enlaces y botones de la página no hacen nada.
  - **Al pasar el mouse** por la página:
    - un contorno marca la sección, y una línea punteada naranja marca el texto;
    - aparece la barra de la sección: asa para arrastrar, nombre, subir, bajar y ocultar.
    - Al arrastrar, una línea naranja marca dónde quedará.
  - **Barra superior:**
    - vista de computadora, tablet (768 px) o celular (375 px);
    - castellano o inglés (también elige el idioma de los campos);
    - página clara u oscura (no cambia el tema de la consola);
    - **página completa**: la vista ocupa toda la pantalla, sin el panel, con lo que aún no se guardó. Arriba tiene computadora, tablet o celular, el idioma y «Volver al editor» (también con Esc). Al pulsar un texto vuelve al editor con ese campo listo para escribir;
    - el estado: cambios sin guardar, borrador sin publicar o todo publicado;
    - Descartar, Guardar borrador y **Publicar cambios**.
  - **En un teléfono o una tableta**, el panel y la página se alternan con dos pestañas. Tocar un texto de la página vuelve al panel.
  - **Aviso al salir:** el navegador pregunta antes de cerrar con cambios sin guardar. Cambiar a «Lista» con cambios sin guardar muestra un aviso, para no perderlos.
- **«Publicar cambios»:**
  - primero guarda lo pendiente, y luego publica de una vez el orden, los ocultos, los textos y cada sección con cambios o sin publicar;
  - una sección a la que le falta algo obligatorio no se publica: el panel la abre con el campo marcado y el aviso dice qué falta.
- **«Lista»:** subir, bajar y ocultar ahora quedan en borrador. Tiene su propio botón «Publicar cambios», y el indicador «Cambios sin publicar» cuenta también el orden.
- El manual de la consola («Modificar Landing») se reescribió para el editor en vivo.

### 2.2. API

- **Orden en borrador:** nueva clave `landing_blocks_draft`.
  - `PUT /v1/superadmin/landing-blocks` ahora guarda ahí; los visitantes siguen leyendo `landing_blocks`.
  - Crear una sección la ubica en el orden en borrador. Borrarla la quita de los dos órdenes.
  - La vista previa usa el borrador.
- **`POST /v1/superadmin/landing/publish`:** publica el orden, los textos y las secciones con cambios. Devuelve cuántas cosas publicó y las secciones que no pudo publicar, con sus errores.
- **`POST /v1/superadmin/landing/discard`:** el orden, los textos y las secciones con cambios vuelven a lo publicado. Las secciones nunca publicadas siguen como borrador.
- **Auditoría:** las mismas acciones de antes, una por cada cosa publicada o descartada. El orden queda como `platform.settings_updated`, con la clave en `meta`.

### 2.3. Landing

- **Modo en vivo** (`?preview=1&live=1`, solo dentro del marco de la consola):
  - recibe el borrador por `postMessage`; los dos lados comprueban el origen y la ventana que envía;
  - marca cada texto editable (`data-t`) y esconde el chat, el aviso de cookies y los botones flotantes;
  - el idioma y el tema de la vista no se guardan en el navegador.
- **Sin cambios para los visitantes:** las secciones nuevas ya no se rehacen con cada letra. Solo se rehacen si cambia qué secciones hay, su modelo o su fondo.

### 2.4. Archivos

- API:
  - `LandingBlocksController.php`
  - `LandingSectionsController.php`
  - `routes/api.php`
  - `tests/Feature/LandingSectionsTest.php`
  - `tests/Feature/PlatformTenantsTest.php`
- Web, nuevos:
  - `components/landing/live.ts`
  - `components/landing/LiveOverlay.tsx`
  - `components/superadmin/landing/LiveEditor.tsx`
  - `components/superadmin/landing/LandingAdmin.tsx`
- Web, cambiados:
  - `components/landing/LandingContent.tsx`
  - `app/(marketing)/page.tsx` → `LandingPage.tsx`, y un `page.tsx` nuevo del servidor
  - `lib/blog-server.ts`
  - `landing-i18n.ts`
  - `landing.css`
  - `SectionEditor.tsx` (sus campos se separaron para usarlos también en el panel)
  - `LandingEditorView.tsx`
  - `app/superadmin/landing/page.tsx`
  - `lib/help/content/consola.ts`

### 2.5. Arreglo: textos publicados que aparecían «después de un rato»

- **Qué pasaba:** al recargar la landing se veía primero el texto de siempre (p. ej. «Agendar demo de 30 min») y unos segundos después el publicado («25 min»). La página se armaba en el navegador con los textos de fábrica y recién luego pedía a la API lo publicado.
- **Ahora** el servidor web lee lo publicado (`/v1/public/landing`) antes de enviar la página. Así llegan desde el primer momento los textos, el orden, los ocultos y las secciones nuevas, y Google también ve los textos editados.
  - `app/(marketing)/page.tsx` es ahora la página del servidor; la landing pasó a `LandingPage.tsx`.
  - `fetchLandingContent()` en `lib/blog-server.ts` guarda la respuesta 30 s. Un cambio publicado tarda hasta 30 s en verse.
  - El orden y los ocultos publicados van como CSS en la misma página, para que no se vean un instante en su lugar de siempre.
  - Si el servidor no logra leer la API, la página la pide desde el navegador, como antes. La vista previa y el editor en vivo no cambian.
- **Probado:** el HTML que entrega el servidor ya trae «Agendar demo de 25 min»; en el navegador, sin errores en la consola y con el orden correcto.

## 3. Cómo se probó

- **API:**
  - prueba nueva `test_order_is_a_draft_and_publish_all_publishes_everything_that_is_complete`:
    - el orden y los ocultos en borrador no cambian la landing pública, y la vista previa sí los muestra;
    - publicar todo publica el orden, los ocultos, los textos y la sección completa, y devuelve la incompleta con sus errores;
    - descartar todo vuelve a lo publicado;
    - una empresa recibe 403.
  - Se actualizaron las pruebas que esperaban el orden al instante.
  - Suite completa de la API: 434 pruebas, todas pasan.
- **Tipos y lint de la web:** sin errores.
- **Navegador:** `app.localhost:3000`, superadmin de revisión, a 1440 px, 1280 px y 375 px, en modo claro y oscuro.
  - Clic en el título de la portada dentro de la página: se abrió «Portada» con ese campo enfocado. Lo escrito, con `*resaltado*`, se vio al instante en la página.
  - El contorno y la barra de la sección aparecieron al pasar el mouse.
  - Arrastrar «Módulos» sobre la página (barra) y en la lista del panel con el mouse: el orden cambió en los dos lados.
    - **Arreglo:** el arrastre nativo del navegador no respondía y no sirve en pantallas táctiles. La lista usa ahora el mismo arrastre con puntero que la página, con un asa más grande.
  - Nueva sección «Tarjetas de beneficios»: se vio en la página mientras se escribía, antes del llamado final.
  - «Publicar cambios» con una tarjeta sin título: publicó el orden y dejó la sección fuera, con el campo marcado. Con la tarjeta completa se publicó, y la API pública mostró el orden y la sección.
  - Inglés: la página en inglés, con los campos en inglés y el castellano como ayuda. El idioma no quedó guardado en el navegador.
  - Vista de celular de 375 px y página clara con la consola oscura: la consola no cambió de tema.
  - Consola a 375 px en modo oscuro:
    - sin desborde;
    - pestañas Panel y Página;
    - tocar un texto de la página volvió al panel con el campo enfocado.
  - Aviso al ir a «Lista» con cambios sin guardar. «Descartar», con confirmación, devolvió la página a lo publicado.
  - En «Lista»: bajar un bloque quedó en borrador, y su «Publicar cambios» lo publicó.
  - La landing pública (`localhost:3000`) se ve igual que antes.
- **Al terminar:**
  - se borró la sección de prueba;
  - se dejó el orden original publicado, con todo visible y sin textos cambiados;
  - se devolvió `MAIL_MAILER` a `smtp` (se pasó a `log` solo para leer el código de ingreso) y el tema oscuro de la consola;
  - se cerró la sesión de prueba.

## 4. Para desplegar

- No hay migraciones nuevas.
- **Al desplegar, el orden publicado no cambia.** No existe aún un borrador del orden: la consola parte del orden publicado.
- **Revisar en el VPS que el servidor web no envíe `X-Frame-Options: DENY` ni `frame-ancestors 'none'`** para el dominio del sistema. Si lo hace, la página no carga dentro del marco del editor. Basta con `SAMEORIGIN`: el marco es del mismo dominio. En el repo no hay ninguna de esas cabeceras. No se pudo revisar el servidor desde aquí.

## 5. Resultado de la suite completa

Pasan las 434 pruebas de la API (9504 comprobaciones).
