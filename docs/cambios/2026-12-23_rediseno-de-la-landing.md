# Rediseño de la página de inicio

Fecha: 2026-12-23.

## 1. Qué se pidió

La landing se veía «muy hecha por IA». Se pidió un aspecto profesional y ejecutivo, con los videos del sistema, y revisar software similar del mercado para mejorar la experiencia. La propuesta visual se aprobó antes de pasarla al código.

## 2. Qué cambió a la vista

- **Pantallas reales** en lugar del panel dibujado de la portada. Salen de los videos del propio sistema (`public/landing/*.webp`).
- **Cómo funciona** sigue una sola orden, OT-2026-0003: asignación, app del técnico, factura, conciliación y asientos.
- **Videos** (`LandingVideos.tsx`, reemplaza a `DemoVideoPlayer.tsx`): un reproductor con los cuatro videos y los capítulos del principal. Ya no hay modales de video.
- **Planes** en una tabla que se compara fila por fila.
- Tipografía Libre Franklin, servida por el propio sitio (`next/font`). También la usan el blog, Nosotros, Contacto y las páginas legales.
- El naranja queda solo en el logo, el foco del teclado y el video elegido.
- Idioma y tema pasan al pie. Sin elección propia, la página se ve en claro.
- El chat ya no flota: se abre desde Preguntas y desde el pie. El Libro de Reclamaciones está en el pie.

Bloques que ya no están: anuncio superior, cifras, sectores, antes y después, beneficios por área e integraciones.

## 3. Qué se tomó del mercado

| Visto en | Qué hacen | Qué se hizo aquí |
| --- | --- | --- |
| Jobber y Siigo Perú | Formularios de pocos datos | La demo pide 4 datos; fecha, modalidad y demás van plegados y son opcionales |
| Jobber (precios) | Ayuda a elegir plan y prueba sin tarjeta a la vista | «Marque lo que necesita» propone el plan más económico que lo cubre; «Sin tarjeta» junto a la prueba |
| Siigo Perú | WhatsApp y teléfono visibles | Enlace de WhatsApp en Preguntas y en el pie, si la consola tiene un número |
| Propio | En el celular la tabla se cortaba | Un plan a la vez, con selector; «Agendar demo» siempre en la cabecera |

## 4. Editor de la consola (Modificar Landing)

- Sigue funcionando igual. Hay textos nuevos para editar: los cinco pasos y los de Planes.
- **El orden guardado en producción es el anterior** y nombra bloques que ya no existen. `components/landing/blocks.ts` (`currentBlocks`) lo detecta y usa el orden nuevo, conservando los ocultos y las secciones creadas en la consola. No hace falta migración: al guardar desde la consola queda el nuevo.

## 5. Datos de los planes

- Precios, módulos y días de prueba salen de la API, como antes.
- La landing inventaba el límite de usuarios cuando el plan no lo tenía (por eso Enterprise decía 15 y Profesional 50). Ahora Enterprise dice «Consúltenos». Profesional conserva 50 en `ANNOUNCED_USERS`, porque ya estaba publicado. **Al cargar el límite en Consola → Planes, manda ese.**
- El chat respondía «desde $299 y $499», precios que no existen. Ahora remite a la sección Planes.
- Los extras en dólares se reemplazaron por «Pedir una cotización».

## 6. Limpieza

`landing.css` bajó de 92 KB a 32 KB: se quitaron los estilos que ya nadie usaba. Lo propio de la página de inicio está en `landing-home.css` (clases `lp-*`).

## 7. Cómo se probó

- `npx tsc --noEmit` y `next build` sin errores; `npm run lint` sin errores.
- En Chrome, contra una API simulada con los planes de producción y el orden guardado actual: escritorio, tableta y celular; claro y oscuro; español e inglés; reproducción, cambio de video y capítulos; elección de plan, contratar y prueba; demo, boletín, Libro de Reclamaciones, páginas legales, chat y WhatsApp.
- Editor en vivo: cambio de textos, orden, bloques ocultos, sección nueva y selección con clic, enviando los mismos mensajes que la consola.
- **No se probó** contra la API real ni entrando a la consola.

## 8. Pendiente

- Usuarios de Enterprise: cargar el límite en Consola → Planes.
- La respuesta sobre el OSE dice que no hace falta contratar uno: confirmar con el estado de Nubefact.
- Publicar casos reales en Consola → Casos: hoy la página no muestra clientes.
