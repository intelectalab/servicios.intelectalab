# Constructor de la landing en la consola («Modificar Landing»)

Fecha: 2026-12-11.

## 1. Qué se pidió

En la consola del superadmin (grupo «Landing») solo se podían ordenar y ocultar algunos bloques, en un panel lateral sobre la misma landing. Se pidió algo más parecido a WordPress:

- crear **secciones nuevas** a partir de modelos que respeten el diseño de la landing;
- **editar los textos** de la landing;
- **reordenar y ocultar** secciones;
- cada sección en **castellano e inglés**, con imágenes, **vista previa**, **borrador o publicado** y **auditoría**.

Decisiones de la usuaria (aprobó la propuesta):

- Textos editables, primera fase: anuncio, portada, títulos, antetítulos y bajadas de los bloques, llamado final y pie. Los formularios y el Libro de Reclamaciones quedan fijos.
- «Casos» (con autorización del cliente) y los testimonios nuevos quedan por separado.
- Video solo de YouTube o Vimeo; no se suben MP4.

## 2. Qué se cambió

### 2.1. Base de datos (migración `2026_12_10_000100_landing_sections`)

- Tabla **`landing_sections`**, de la plataforma (`erp_app` no la puede leer; solo `erp_platform`).
- Cada sección guarda: clave (`s-` + 8 caracteres), tipo, nombre interno, **borrador** y **versión publicada** (JSON), fecha de publicación, versión para evitar que dos personas se pisen, y quién la cambió.
- La base valida la clave, el tipo y que el contenido sea un objeto.
- Es **aditiva**: no toca otras tablas.
- `schema_reference.sql` se **regeneró** en esta misma tanda (solo suma la tabla y su fila de migración), para que el CI la tenga.

### 2.2. API

- **Pública:**
  - `GET /v1/public/landing`: el orden de los bloques, los ocultos, las secciones publicadas y los textos publicados (con límite de pedidos).
  - `GET /v1/public/landing/images/{archivo}.webp`.
- **Superadmin** (`/v1/superadmin/landing/…`): listar, crear, guardar borrador, publicar, despublicar, descartar cambios, duplicar, borrar, subir imagen, textos fijos (guardar, publicar, descartar) y vista previa.
- **Protecciones:**
  - Solo el superadmin. Sin sesión responde 401 y un usuario de empresa recibe 403.
  - **Sin HTML ni scripts arbitrarios:** cada modelo tiene sus campos fijos y se descarta todo lo demás. El texto libre pasa por el mismo saneado del blog: se quitan `<script>`, atributos y enlaces peligrosos.
  - Enlaces solo `https://`, `mailto:`, rutas propias (`/…`) o anclas (`#…`).
  - El video se guarda como proveedor más identificador, nunca como una dirección libre.
  - Imágenes convertidas a WebP de máximo 1600 px, como en el blog.
  - Largos máximos, máximo 30 secciones y 200 textos.
  - Publicar exige lo obligatorio en castellano. A los testimonios y los logos se les exige además la casilla de **autorización del cliente**.
  - Si dos personas editan a la vez, el segundo guardado recibe 409: «Alguien más la cambió».
  - No se puede borrar una sección publicada: primero se despublica.
- **Auditoría** de la plataforma: `platform.landing_section.{create,update,publish,unpublish,discard,delete,image}` y `platform.landing_texts.{update,publish,discard}`, con el antes y el después.
- La tabla se agregó a las exportaciones auditadas de la consola.

### 2.3. Consola → «Modificar Landing» (`/superadmin/landing`)

- Ya no abre la landing en otra pestaña: es una pantalla de la consola.
- **Indicadores:** publicadas, cambios sin publicar, borradores y bloques ocultos.
- **Pestaña «Secciones y orden»:**
  - Una tabla con los 16 bloques de siempre y las secciones nuevas, en el orden de la landing.
  - Subir y bajar cambia el orden al instante. El ojo muestra u oculta el bloque.
  - En cada fila se ve si está en la landing, su publicación (borrador, publicada o con cambios), si falta el inglés y cuándo se cambió.
  - Clic en una sección nueva: abre su editor. Clic en un bloque fijo: lleva a sus textos.
  - Exportar a Excel o CSV al pie.
- **«Nueva sección»:** se elige uno de los 8 modelos, el nombre y dónde ubicarla (por omisión, antes del llamado final).
- **Modelos:**
  1. texto con imagen (a la izquierda o a la derecha);
  2. tarjetas de beneficios (ícono, título y texto; hasta 6);
  3. testimonios;
  4. preguntas frecuentes;
  5. llamado a la acción con botones;
  6. logos de clientes;
  7. video de YouTube o Vimeo;
  8. texto libre con el editor del blog (sin imágenes dentro).
- **Editor de sección:**
  - nombre, fondo (blanco, gris claro, gris claro con líneas o azul de marca) y pestañas Castellano e Inglés;
  - en inglés se ve el castellano como ayuda;
  - errores debajo de cada campo;
  - botones: Borrar (si es borrador) o Despublicar; Descartar cambios; Vista previa; Guardar borrador; Publicar.
- **Pestaña «Textos fijos»:**
  - los 56 textos editables, agrupados por bloque, en castellano e inglés, con el texto actual como ayuda;
  - `*palabra*` marca la palabra destacada en azul, como en la portada;
  - un campo vacío deja el texto de siempre;
  - barra fija con Descartar, Vista previa, Guardar borrador y Publicar textos.
- **Vista previa:** abre la landing en el dominio del sistema con `?preview=1`. Solo funciona con la sesión del superadmin y muestra los borradores con una franja que lo avisa.
- Los enlaces del panel, de Configuración y del manual de la consola ahora apuntan a esta pantalla. El tema del manual se reescribió.

### 2.4. Landing

- Se quitó el editor viejo: el botón flotante y el panel lateral.
- Las secciones nuevas se dibujan con las mismas clases de la landing (encabezado de sección, tarjetas de módulos, testimonios y preguntas), así se ven igual en modo claro, modo oscuro y teléfono.
- Los textos fijos se muestran desde lo publicado. Si no hay nada, queda el texto de siempre.
- **Inglés:** si un texto no tiene traducción guardada, se usa la traducción de siempre o el castellano.
- El botón «Agendar demo» de una sección abre el mismo formulario de demo. «Registrarse» lleva a Precios.
- El video usa `youtube-nocookie.com` o Vimeo con `dnt=1`.

## 3. Archivos

- API:
  - `database/migrations/2026_12_10_000100_landing_sections.php`
  - `database/schema_reference.sql`
  - `app/Modules/Subscription/Support/LandingContent.php` (nuevo)
  - `Http/Controllers/SuperAdmin/LandingSectionsController.php` (nuevo)
  - `LandingBlocksController.php` (hasta 60 claves de orden)
  - `PlatformDashboardController.php` (exportación)
  - `Support/Blog.php` (carpeta de imágenes como parámetro)
  - `routes/api.php`
  - `tests/Feature/LandingSectionsTest.php` (nuevo)
- Web:
  - `app/(marketing)/page.tsx`
  - `landing-init.ts`
  - `landing.css`
  - `landing-texts.ts` (nuevo)
  - `components/landing/LandingContent.tsx` (nuevo)
  - `components/superadmin/landing/` (nuevo):
    - `LandingEditorView.tsx`
    - `SectionEditor.tsx`
    - `RichField.tsx`
    - `sectionModels.ts`
  - `app/superadmin/landing/page.tsx` (nuevo)
  - `app/superadmin/layout.tsx`
  - `PlatformDashboardView.tsx`
  - `PlatformSettingsView.tsx`
  - `BlogEditor.tsx` (se exporta la barra de herramientas)
  - `lib/help/content/consola.ts`
  - `proxy.ts` (deja pasar `?preview=1` con sesión de plataforma)

## 4. Cómo se probó

- **API:** `LandingSectionsTest`, con 3 pruebas y 138 comprobaciones:
  - acceso: 401, 403 y 422;
  - ubicación antes del llamado final;
  - lo obligatorio para publicar;
  - que el borrador no salga en público;
  - el flujo con cambios, vista previa, descartar y borrar;
  - la auditoría;
  - que `erp_app` no pueda leer la tabla;
  - el saneado: URLs, HTML, video, íconos, largos y máximos;
  - el conflicto 409;
  - el consentimiento;
  - duplicar;
  - los textos fijos.
- Luego se corrió la suite completa de la API: pasan las 433 pruebas (9466 comprobaciones).
- **Tipos y lint de la web:** sin errores. Solo quedan avisos que ya existían y los de `<img>`.
- **Navegador:** `app.localhost:3000` como superadmin de revisión y la landing pública en `localhost:3000`:
  - se crearon secciones de los 8 modelos. Publicar una sección incompleta mostró los errores en cada campo;
  - se subió una imagen, se publicó, se borró un borrador con confirmación, se descartaron cambios y se usaron el orden y el ojo;
  - el texto libre perdió el `<script>`, y su enlace externo abre en pestaña nueva con `rel` seguro;
  - los textos fijos se guardaron como borrador, se vieron en la vista previa y no en público, y luego se publicaron;
  - en inglés se ven las traducciones guardadas y, si faltan, las de siempre;
  - las preguntas se abren y se cierran, y el botón de demo abre el formulario;
  - la exportación CSV sale con sus columnas;
  - a **375 px** no hay desborde horizontal, ni en la landing ni en la consola (tabla y editor);
  - en **modo oscuro** se ven bien la landing y la consola.
- **Arreglo durante la prueba:** el fondo «Azul de marca» usaba `.b-blue`, que la landing redefine como banda clara. Así, la sección quedaba con texto blanco sobre fondo claro. Ahora:
  - «Azul de marca» usa el azul oscuro (`.b-navy`);
  - el valor `blue` se llama «Gris claro con líneas»;
  - las secciones nuevas usan la clase `ls-s-…`, para no chocar con `.ls-cta` de la landing.
- Al terminar se dejó la base local como estaba: sin secciones, sin textos, el orden original y todo visible. También se borró la imagen de prueba.

## 5. Para desplegar

- La migración se corre como `erp_user` (como siempre con `deploy.sh`). No cambia datos existentes.
- El orden guardado antes sigue sirviendo: las secciones nuevas que no estén en él van antes del llamado final.
- Nada commiteado ni desplegado: queda pendiente de la aprobación de la usuaria.

## 6. Qué NO se tocó

- Los formularios de la landing (demo, registro, contacto), el Libro de Reclamaciones, Precios, Casos y Blog: siguen como estaban.
- No hay HTML libre ni subida de video.
