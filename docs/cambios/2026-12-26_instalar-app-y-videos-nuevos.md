# Instalar la app por enlace, y videos e imágenes de la portada con el diseño nuevo

Fecha: 2026-12-26.

## Instalar la app

- Página nueva `/instalar`, para compartir por WhatsApp o correo. Es la misma idea que en Gestión Cárnica.
- Si el navegador permite instalar, sale el botón **Instalar la app**. Si no, salen los pasos para ese equipo: Android, Samsung Internet, iPhone o iPad y computadora.
- En el iPhone con otro navegador, pide abrir el enlace en Safari.
- Al abrir la app, el técnico entra a la suya y el resto a su panel. El portal de clientes conserva su propia instalación, y la página lleva hacia él.
- En el menú del usuario (arriba a la derecha) aparece **Instalar la app**. Se oculta si ya está instalada.
- Archivos: `app/(auth)/instalar`, `components/auth/InstallApp.tsx`, `lib/install-app.ts`, `layout/Header.tsx`, `proxy.ts` y `sitemap.ts`.

## Portada: videos e imágenes

- Se volvieron a grabar los cuatro videos y se rehicieron las seis imágenes: mostraban el diseño anterior.
- Mismo guion, misma empresa de ejemplo y mismos montos. Cambian las duraciones y los capítulos en `LandingVideos.tsx`.
- La imagen de la app del técnico es ahora la que ve el técnico en su celular, sin el menú de la web. En los videos, el celular muestra el toque del dedo en vez de la flecha del mouse.
- Se grabó sobre una copia de la base, que se borró al terminar.

## Gráficos

- La etiqueta «S/ 100.0 k» salía partida en dos líneas y cortada en Flujo de caja. Se dio más ancho al eje en Flujo de caja, Contabilidad, Inicio y Reportes.

## App del técnico

- La lista de repuestos de la visita se veía desordenada. Ahora cada uno muestra nombre, código y motivo a la izquierda, y la cantidad alineada a la derecha.
- El asterisco de los puntos obligatorios y el código de la orden ya no se parten en otra línea.

## Pruebas

- `/instalar`: Android, Samsung, iPhone (Safari y Chrome) y computadora, simulados; con y sin sesión, claro y oscuro. Falta probarla en un teléfono real.
- Portada en computadora y celular: los cuatro videos cargan, los capítulos saltan a su sitio y las imágenes tienen su medida.
