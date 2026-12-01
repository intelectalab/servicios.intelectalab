# Blog y boletín de la landing

Fecha: 2026-12-01.

## 1. Qué se pidió

La usuaria preguntó cómo se editaba el blog de la landing. No se podía:
- eran 3 artículos escritos en el código, con enlaces a `#`;
- el boletín decía «Suscripción registrada», pero no guardaba nada.

Aprobó la propuesta de hacerlo editable desde la consola, con estas decisiones:
- editor con botones (como Word);
- solo en castellano;
- imágenes en el disco del servidor;
- lo escriben y publican los superadmins.

## 2. Qué se cambió

### 2.1. Base (migración `2026_12_01_000200`)

- **`blog_posts`:**
  - campos: título, enlace (`slug`, único), resumen, etiqueta, portada, texto (HTML limpio), autor, minutos de lectura, estado (Borrador o Publicado), fecha de publicación (futura = programado) y versión;
  - controles: enlace en minúsculas y con guiones, publicado siempre con fecha, portada con nombre de imagen del blog.
- **`newsletter_subscribers`:** correo en minúsculas y único, el texto del consentimiento aceptado y su fecha (Ley 29733), la clave para darse de baja y la fecha de baja.
- Son tablas **de la plataforma**: las usa el usuario de la consola (`erp_platform`), y la app de las empresas (`erp_app`) no tiene acceso.
- Los 3 artículos de ejemplo de la landing quedan como **borradores**.

### 2.2. API

| Ruta | Para qué |
|---|---|
| `GET/POST /v1/superadmin/blog/posts`, `GET/PUT/DELETE …/{id}` | Artículos (solo superadmin). Editar con una versión vieja da 409; solo se borran borradores |
| `POST …/{id}/publish` (con `published_at` opcional), `POST …/{id}/unpublish` | Publicar ahora, programar o despublicar. No se publica sin resumen ni texto |
| `POST /v1/superadmin/blog/images` | Sube una imagen: se reduce a 1600 px de ancho y se guarda en WebP en el disco del servidor (entra en el respaldo) |
| `GET /v1/superadmin/blog/subscribers` | Suscriptores del boletín |
| `GET /v1/public/blog` (`tag`, `limit`, `page`), `GET /v1/public/blog/posts/{slug}` | Lo publicado (con fecha ya cumplida) y los artículos relacionados |
| `GET /v1/public/blog/images/{archivo}` | Imágenes del blog, con caché de un año |
| `POST /v1/public/blog/newsletter`, `POST …/newsletter/unsubscribe` | Suscribirse (con aceptación y un campo oculto contra robots; la respuesta no revela si el correo ya estaba) y darse de baja |

- **El texto se limpia al guardar** (`Blog::clean`):
  - quedan solo las etiquetas del editor (párrafos, subtítulos, negrita, cursiva, listas, citas, enlaces, imágenes y separador);
  - los enlaces externos se abren aparte, con `nofollow`;
  - solo se aceptan imágenes subidas al blog;
  - se quitan scripts, estilos, atributos y lo pegado de otros sitios.
- **Auditoría:** cada acción queda en la auditoría de la plataforma (`platform.blog.*`).

### 2.3. Consola → Blog

- **Listado:** indicadores (publicados, programados, borradores y suscriptores activos), búsqueda, tabla con exportación, y la pestaña «Suscriptores del boletín», también exportable. El envío del boletín se activa cuando vuelva el correo de la plataforma.
- **Editor:**
  - título;
  - barra de formato (negrita, cursiva, subrayado, subtítulos, listas, cita, enlace, imagen, separador, deshacer y rehacer);
  - resumen con contador, etiqueta, autor, enlace y portada;
  - botones de vista previa, guardar, publicar ahora, programar (fecha y hora de Lima), despublicar y borrar borrador;
  - avisa si hay cambios sin guardar.

### 2.4. Páginas públicas

- **`/blog`:** todos los artículos publicados, con filtro por etiqueta y páginas.
- **`/blog/[artículo]`:**
  - la página completa, armada en el servidor para que Google la indexe;
  - título, descripción y portada para cuando se comparte por WhatsApp o LinkedIn;
  - «Solicitar demo» y «Sigue leyendo».
- **`/blog/baja?token=…`:** la baja del boletín, confirmada con un botón.
- **Con dos dominios:** `proxy.ts` deja `/blog` en el dominio público.
- **La landing:**
  - muestra los 3 últimos artículos publicados; sin artículos, un aviso;
  - «Ver todos los artículos» y los enlaces «Blog» del menú y del pie llevan a `/blog`;
  - el boletín guarda el correo con su aceptación;
  - «Solicitar demo» del blog abre el formulario de la landing (`/#solicitar-demo`).

## 3. Cómo se probó

- **`BlogTest`** (3 pruebas, 72 comprobaciones):
  - limpieza del HTML (scripts, atributos, `javascript:`, iframes e imágenes externas fuera; subtítulos y enlaces bien);
  - la imagen se reduce a 1600 px;
  - borrador invisible, programado invisible y publicado visible;
  - versión vieja 409, publicar sin resumen 422, borrar publicado 422;
  - la imagen se sirve con sus cabeceras;
  - solo el superadmin entra; `erp_app` no lee las tablas;
  - boletín con aceptación, campo trampa, misma respuesta si ya estaba, y baja.
- **Navegador** (landing y `/blog` en local):
  - la sección muestra el aviso sin artículos;
  - el boletín exige la casilla, guarda el correo en la base, y el enlace de baja lo marca;
  - un artículo inexistente da 404.
- **Consola del blog:** no se probó en el navegador. El permiso para crear un superadmin local de prueba fue denegado, y la contraseña del superadmin local no está guardada. Queda cubierta por las pruebas de la API; falta mirar el editor con una sesión de superadmin.

## 4. Despliegue (2026-12-01)

- **Lo que se subió:** GitHub y el servidor quedan en `5678ea5`, junto con el Libro de Reclamaciones. `deploy.sh` respaldó antes de actualizar (`/root/backups/erp/20261201_091327_antes_deploy_deea912`; registro en `/root/backups/deploy_20261201_blog_libro.log`), corrió la migración `2026_12_01_000200`, instaló las librerías de la web (Tiptap) y la recompiló.
- **Lo que se comprobó después:**
  - la landing, `/blog` y `/blog/baja` responden 200, y un artículo inexistente, 404;
  - la API pública del blog responde vacía: los 3 artículos de ejemplo son borradores;
  - la landing tiene el enlace al blog y el formulario del boletín con la aceptación;
  - las pantallas del blog en la consola piden sesión;
  - PHP del servidor tiene WebP en GD (lo usan las imágenes);
  - de los procesos pm2, solo se reinició el del ERP; los de otros sitios quedaron igual.

## 5. Pendiente

- **Enviar el boletín:** cuando vuelva el correo de la plataforma (con el enlace de baja en cada envío).
- **Probar el editor** de la consola con una sesión de superadmin: en producción, publicar o borrar los 3 borradores de ejemplo.
