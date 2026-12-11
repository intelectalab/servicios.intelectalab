# Editor de la landing en vivo — diseño corto

Fecha: 2026-12-11. Construido sobre el commit 4f9db2b (constructor de la landing).

## Intención

La usuaria (y quien lo pidió) quiere que «Modificar Landing» se parezca a WordPress: **ver la página mientras se edita**, y **arrastrar las secciones** para reordenarlas sobre la página.

## Enfoques considerados

1. **Panel al lado de la página real (como «Personalizar» de WordPress).** Elegido.
2. Editar escribiendo sobre la página (como Elementor). Descartado:
   - choca con el traductor y las animaciones de la landing;
   - las listas, las imágenes y el video igual necesitan un panel;
   - es más frágil.

## Diseño

- **Pantalla `/superadmin/landing`:** abre por omisión en **«Editar en vivo»**. La vista actual (tabla con indicadores y exportación) queda como **«Lista»**: no se quita nada.
- **Izquierda, el panel:**
  - lista de bloques, cada uno con su asa para arrastrar, el ojo y «+ Nueva sección»;
  - al elegir un bloque, su formulario: el mismo editor de sección, o los textos fijos de ese bloque;
  - «← Volver a la lista».
- **Derecha, la página:** un iframe con la landing real (`/?preview=1&live=1`, mismo dominio del sistema). La landing es la misma, no una copia.
  - Cada cambio del panel llega al instante con `postMessage` (comprobando el origen): secciones, textos, orden y ocultos, **sin guardar**.
  - Al pasar el mouse por una sección o un texto, se marca con un contorno; un clic lo abre en el panel.
  - Cada sección muestra una barra pequeña con el asa, subir, bajar y ocultar. Arrastrar sobre la página muestra la línea donde quedará.
  - En modo en vivo, los enlaces y botones de la página no navegan.
- **Barra superior:** computadora, tablet o celular (ancho del iframe), castellano o inglés, claro u oscuro; «Guardar borrador» y «Publicar cambios».
- **Todo pasa a borrador hasta publicar** (cambio respecto de hoy: el orden y los ocultos se aplicaban al instante):
  - se agrega un borrador del orden y los ocultos (`landing_blocks_draft`), como ya tienen los textos;
  - **«Publicar cambios»** publica de una vez el orden, los textos y las secciones con cambios;
  - las secciones a las que les falta algo obligatorio se señalan y no se publican.
  - La auditoría sigue igual, con una acción por cosa publicada.
- **Aviso al salir** si hay cambios sin guardar.
- **Consola a 375 px:** pestañas «Panel» y «Página», porque no caben los dos.

## Lo que decide quien construye

- Detalles visuales del contorno y de la barra de la sección, siempre con las variables `--p-…` y el modo oscuro.
- El nombre de los mensajes entre el panel y la página.

## Pruebas

- **API:** borrador del orden y los ocultos (guardar, vista previa frente a público, publicar todo, descartar) y que solo el superadmin pueda usarlo.
- **Navegador** (`app.localhost:3000`, a 375 px y en modo oscuro):
  - escribir y verlo al instante;
  - clic en la página que abre el formulario;
  - arrastrar en el panel y sobre la página;
  - celular e inglés;
  - publicar todo y comprobarlo en la página pública;
  - aviso al salir.
