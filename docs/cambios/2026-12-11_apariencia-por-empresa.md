# Apariencia por empresa y página de ingreso propia

Fecha: 2026-12-11. Sigue a [2026-10-23_marca-de-la-empresa-y-documentos-corporativos.md](2026-10-23_marca-de-la-empresa-y-documentos-corporativos.md) y a [2026-12-10_pagina-de-ingreso-salir-y-bienvenida.md](2026-12-10_pagina-de-ingreso-salir-y-bienvenida.md).

## 1. Qué se pidió

Mejorar lo que cada empresa (tenant) puede personalizar de su apariencia, tomando como referencia el panel de otro sistema (gestor.eggp.edu.pe). Ese sistema solo se miró: no se guardó, aplicó ni subió nada en él.

Primero se inventariaron las opciones de los dos sistemas y se propusieron dos fases. La usuaria aprobó las dos («Sí, A y B»):

- **Fase A, «Apariencia»:** temas listos, acento en la interfaz, contraste, tipografía, modo por omisión, logo oscuro, ícono de la pestaña, vista previa y prueba en todo el sistema.
- **Fase B, «Página de ingreso»:** el panel de `/e/<empresa>` (título, fondo, lado, aviso temporal) con vista previa en computadora y celular.

**Se decidió no traer:** esquinas redondeadas, densidad, tarjetas de la portada y elección de perfil. Cambiarían la disposición del prototipo sin un beneficio claro.

## 2. Qué se cambió

### 2.1. Configuración: pestañas (orden final en 2.6)

General · Marca de la empresa · **Apariencia** · **Página de ingreso** · Respaldo y mantenimiento. Se puede abrir una directamente con `/settings?tab=appearance` o `?tab=login`.

- **Marca de la empresa** queda con el logo, los **colores de los documentos**, el pie y el PDF de ejemplo (ver 2.5). Los colores pasaron a «Apariencia». Al guardar el pie ya no se envían los colores.
- **Apariencia:**
  - **Temas listos:** 8 combinaciones de principal + acento (IntelectaERP, Institucional, Esmeralda, Bosque, Vino, Terracota, Violeta, Grafito). Un clic llena el formulario; no guarda.
  - **«Tomar colores del logo»** (si hay logo) y **«Restablecer diseño de fábrica»**. Esta solo llena el formulario: se aplica al guardar.
  - **Colores:** el principal y el **acento**, que ahora sí se usa en la interfaz:
    - la marca del menú activo;
    - la segunda serie de los gráficos;
    - el texto resaltado del ingreso;
    - la franja de los PDF, como antes.
  - **Contraste (AA), en vivo**, con cinco filas: botones en claro, enlaces en oscuro, acento sobre claro, acento sobre el principal y acento en oscuro.
    - Cada fila muestra la relación y el mínimo (4.5 : 1 para texto, 3 : 1 para gráficos).
    - Si un color no llega, el sistema usa uno ajustado y lo dice («Se usa #…»).
    - «Usar #…» se ofrece solo si ese color sirve en los tres usos del acento. Así no se arregla una fila rompiendo otra.
  - **Tipografía:** Poppins (la de siempre), Inter, Source Sans 3, Nunito Sans o la del sistema. Están incluidas en la aplicación; no se descargan de Google.
  - **Modo con el que abre el sistema:** el del equipo, claro u oscuro. Si la persona ya eligió con el botón de tema, se respeta su elección.
  - **Logo para fondo oscuro** (barra lateral, portal y panel del ingreso, sin la placa blanca) e **ícono de la pestaña**.
  - **Vista previa** de un mini sistema en claro y en oscuro, con los valores del formulario.
  - **Barra fija al pie** del formulario, siempre a la vista: dice «Cambios sin guardar» en cuanto se elige un tema, un color, la tipografía o el modo, y tiene Descartar, Probar en el sistema y «Guardar para todos». Antes el botón quedaba al final de «Tipografía y modo», fuera de la vista: en la primera prueba de la usuaria se eligió el azul, no se guardó y el sistema siguió morado. En el celular el mensaje se acorta y deja libre el botón del asistente. Durante una prueba, en Apariencia no se repite la barra de prueba de arriba (esta pantalla la reemplaza con «Terminar la prueba», «Actualizar la prueba» y «Guardar para todos»); en las demás pantallas sí aparece.
  - **«Probar en el sistema»** aplica la apariencia solo en esa pestaña del navegador, sin guardar. Una barra arriba ofrece «Guardar para todos» o «Descartar», y se puede recorrer cualquier pantalla mientras tanto. Los PDF no cambian durante la prueba.
- **Página de ingreso:**
  - enlace y bienvenida, como antes;
  - **panel de presentación:**
    - título y una parte resaltada en el color de acento;
    - fondo: líneas (el de siempre), cuadrícula, puntos, ondas, liso o una imagen con el color de la empresa encima;
    - lado del panel: izquierda o derecha;
  - **aviso temporal:** un mensaje sobre el formulario que se apaga solo a la fecha y hora indicadas (como máximo, a un año);
  - **«Así se verá»:** la página real en computadora (1280 px) o celular (390 px), que cambia con cada letra sin guardar.

### 2.2. Lo que ve el cliente

- **Sistema y portal:** colores, tipografía, acento, logo oscuro, ícono de la pestaña y modo por omisión de la empresa.
- **`/e/<empresa>`:** además, el título, el resaltado, el fondo, el lado y el aviso vigente.
- **Sin personalizar, todo se ve como antes.**

### 2.3. API

- **Migración `2026_12_11_000300_company_appearance`:** columnas nuevas en `company_branding`, todas con CHECK en la base:
  - `font`, `default_theme`;
  - `logo_dark` (+ medidas y huella), `favicon` (+ huella);
  - `login_background`, `login_bg_image` (+ huella), `login_panel_side`;
  - `login_title`, `login_highlight`, `login_notice`, `login_notice_until`.
- **Rutas nuevas,** con `tenant.manage`:
  - `PUT /v1/branding/appearance`: colores, tipografía y modo;
  - `POST /v1/branding/images/{logo-dark|favicon|login-background}` (20 por minuto);
  - `DELETE /v1/branding/images/{…}`.
- **`PUT /v1/branding/login-page`** acepta además el título, el resaltado, el fondo, el lado y el aviso con su fin.
  - El fondo «imagen» se rechaza si no hay imagen.
  - Un aviso vacío borra también su fecha.
- **`GET /v1/branding?with_login_image=1`** trae la imagen de fondo. Sin el parámetro no la trae, porque pesa.
- **Imágenes:** nunca se guardan como llegan. El servidor las vuelve a dibujar:
  - logo oscuro: PNG de hasta 800×400;
  - ícono: PNG de 64×64, recortado al centro;
  - fondo: JPEG de hasta 1600×1000 y 600 KB.
- **Auditoría:** `branding.appearance`, `branding.image`, `branding.image_removed` y `branding.login_page` (con antes y después), sin los bytes de las imágenes.
- **`/v1/public/login-brand/{slug}`** devuelve los campos nuevos. El aviso vencido se quita al leer, no solo al guardar en caché.
- **`schema_reference.sql`** regenerado. El comando de la guía duplicaba la cabecera y quitaba los comentarios de las extensiones. Se usó `pg_dump --schema-only` sin `--no-comments`, más los datos de siempre.

### 2.4. Web

- `lib/fonts.ts`: las cuatro tipografías con `next/font`; las tres nuevas sin precarga. En `globals.css`, `.app-font` usa `var(--app-font)`.
- `app/layout.tsx`:
  - se quitó la hoja de Google Fonts (Inter, Plus Jakarta y JetBrains), que nadie del sistema usaba; la landing carga las suyas en `landing.css`;
  - el arranque del tema mira la elección de la persona, luego la de la empresa (`erp.company-theme`) y luego el equipo.
- `lib/branding.ts`: temas listos, `contrastReport`, `ensureContrast`, `accentVars`, `applyCompanyLook` y el modo de prueba (`startBrandingTrial` / `endBrandingTrial`).
- Componentes nuevos:
  - `AppearanceSettings.tsx`, `LoginPageSettings.tsx`, `brandingParts.tsx`;
  - `BrandingTrialBar.tsx`;
  - la página `/login-preview`, solo de la empresa, que la vista previa abre en un marco del mismo dominio y alimenta por `postMessage`.
- El manual («Configuración» en Administración) se actualizó con las pestañas nuevas y dos preguntas frecuentes.

### 2.5. Ajuste tras la primera prueba de la usuaria: logo y colores de los documentos

Al probarlo, la usuaria vio que el logo y la apariencia chocaban:

- subir el logo reemplazaba los colores por los del logo;
- después los cambiaba en Apariencia;
- al quitar el logo, todo volvía a los colores de fábrica.

Además, desde Marca no se podían elegir los colores de los documentos. Eligió: **el logo no toca los colores** y **los documentos pueden tener colores propios**.

- **Logo:** subir, cambiar o quitar el logo ya no cambia los colores guardados; solo guarda o borra su paleta.
  - En Marca, si hay paleta, aparece «Usar los colores del logo». Abre Apariencia con esos colores en el formulario y la barra «Cambios sin guardar»: la empresa decide si los guarda.
  - Elegir la pestaña a mano no los trae.
- **Colores de los documentos** (Marca), con la casilla «Usar los colores de la apariencia», marcada por omisión:
  - marcada, los PDF y los Excel siguen al sistema, como hasta ahora, y se muestra el color en uso con «Cambiar en Apariencia»;
  - desmarcada, se eligen un principal y un acento solo para los documentos. La vista previa y el «PDF de ejemplo» los usan antes de guardar.
- **Alcance:** los colores de los documentos se usan en todos los PDF (documentos, reportes y manual), en los Excel exportados, en las plantillas de importación y en la exportación de planilla. Los correos siguen con los colores de la apariencia.
- **API:**
  - migración `2026_12_11_000400_company_document_colors`: columnas `doc_primary_color` y `doc_secondary_color`, nulas, con CHECK de formato; no se acepta un acento propio sin principal propio;
  - `PUT /v1/branding` acepta `doc_primary_color` y `doc_secondary_color`; null vuelve a «usar los de la apariencia»;
  - `GET /v1/branding` devuelve además `document_primary_color` y `document_secondary_color`, los que se usan de verdad;
  - `Branding::documentPrimary()` para los Excel del servidor.
- **Pruebas:**
  - `BrandingTest`: el logo ya no cambia los colores, ni al subirlo ni al quitarlo; nueva prueba de los colores de los documentos (validación, auditoría, guardar solo el pie, volver a los de la apariencia, la base rechaza un acento sin principal);
  - en el navegador: se subió un logo y los colores siguieron en #1B8FC9; «Usar los colores del logo» llevó sus colores a Apariencia sin guardar; con documentos en vino, el sistema siguió azul y el PDF de ejemplo salió en vino, sin azul; al quitar el logo no cambió ningún color;
  - Marca en claro y oscuro y a 375 px: sin desborde. Los únicos textos bajo 4.5 : 1 son anteriores: los botones azules de fábrica (3.6 : 1) y la pestaña sin elegir (4.3 : 1).
  - La empresa de prueba quedó como estaba: sin logo, azul de fábrica y documentos con los colores de la apariencia.

### 2.6. Pestañas reordenadas: una pregunta cada una

Con todo armado, la usuaria preguntó si se entendía o estaba desordenado. Lo estaba:

- las imágenes estaban repartidas en tres pestañas;
- los colores, en dos;
- «Marca de la empresa» ya no decía lo que tenía.

Aprobó reordenar. Configuración queda así:

| Pestaña | Contenido |
|---|---|
| General | Sin cambios |
| **Logos e íconos** | Logo (con «Usar los colores del logo»), logo para fondo oscuro e ícono de la pestaña, y «Dónde se ve cada uno»: la pestaña del navegador, los documentos y fondos claros, y la barra lateral, el portal y el ingreso |
| **Apariencia** | Temas, colores, contraste, tipografía, modo, vista previa y la barra de guardar. Ya no tiene imágenes |
| **Documentos** | Colores de los documentos, pie, vista previa y «PDF de ejemplo» (antes «Marca de la empresa») |
| Página de ingreso | Sin cambios. La imagen de fondo se queda aquí porque solo sirve para esa página |
| Respaldo y mantenimiento | Sin cambios |

- La pestaña recordada como «Marca de la empresa», o un enlace con `?tab=brand`, abre Documentos.
- Solo cambia dónde está cada cosa: ninguna regla ni dato cambió.
- **Logos que se salían de su recuadro:** un logo cuadrado (o alto) desbordaba la caja del logo, la de «Dónde se ve cada uno» y las del logo oscuro y el ícono, porque su altura máxima iba en % y dentro de esas cajas no se aplica. Ahora cada imagen tiene un tamaño máximo fijo. Se comprobó con logos cuadrados, altos y anchos en las cinco cajas, sin guardar nada (la imagen se cambió solo en pantalla).
- **Apariencia sin guardar y Documentos:** la usuaria cambiaba los colores en Apariencia y pasaba a Documentos para ver cómo quedaban, pero ahí se veían los guardados y, al volver, el borrador se había perdido. Ahora Configuración conserva el borrador de Apariencia al cambiar de pestaña. La pestaña lleva un punto («Apariencia •») mientras haya cambios sin guardar. Documentos, si usa los colores de la apariencia, los previsualiza (también en el PDF de ejemplo) con el aviso «aún no guardaste» y un enlace para volver a guardarlos. Descartar o guardar borra el borrador. Probado sin guardar nada: Vino → Documentos en vino con aviso → de vuelta en Apariencia sigue Vino → Descartar → Documentos en #1B8FC9.
- **Página de ingreso con la Apariencia sin guardar:** su vista previa también toma los colores, la tipografía y el modo del borrador de Apariencia, con el mismo aviso y «Volver a Apariencia». Su texto ya no nombra la pestaña «Marca de la empresa». Probado sin guardar: Vino → botón «Ingresar» en vino (rgb 142,31,58) → Descartar → azul de siempre.
- Se corrigió de paso la tarjeta del logo oscuro y el ícono: el ícono ocupaba el ancho y tapaba al logo. Ahora son dos columnas iguales, que se apilan en el celular.
- **Probado en el navegador**, en claro y oscuro y a 375 px:
  - las seis pestañas y la recordada «Marca» → Documentos;
  - subir los tres logos (el sistema siguió en #1B8FC9) y la vista de dónde se ve cada uno;
  - «Usar los colores del logo» → Apariencia con sus colores sin guardar;
  - sin desborde horizontal.
  - Al terminar se quitaron las imágenes de prueba: la empresa quedó como estaba.

### 2.7. Página de ingreso: la bienvenida en el panel y tarjetas informativas

La usuaria notó que la bienvenida se ve en el panel de presentación pero se editaba en la tarjeta del enlace. Pidió además tarjetas informativas, como en su sistema de referencia. El aviso temporal ya existía.

- **Formulario reordenado:**
  - «Enlace de ingreso»: solo el enlace y su nombre corto.
  - «Panel de presentación»: título, texto resaltado, **bienvenida**, **tarjetas informativas**, fondo, posición e imagen.
  - «Aviso temporal»: sin cambios.
- **Tarjetas informativas:**
  - Hasta 3, cada una con un ícono de una lista fija de 20 (con nombres en castellano: «Capas / fases», «Constancia / premio»…), un título (40 caracteres) y un texto opcional (120).
  - Se ven debajo de la bienvenida, en computadora, como las del ingreso general. El ícono va en el color de acento ajustado al panel.
  - En el celular no se muestran, para que la franja siga corta.
  - Sin tarjetas, el panel queda como antes.
- **API:**
  - migración `2026_12_11_000500_company_login_cards.php`: `login_cards jsonb` nula, con CHECK de lista de 1 a 3;
  - `PUT /v1/branding/login-page` acepta `login_cards`: lista de hasta 3 con `icon` de `Branding::LOGIN_CARD_ICONS`, `title` obligatorio y `text`, sin otras claves. Guarda sin espacios sobrantes; una lista vacía las quita y, si el campo no llega, quedan como están;
  - auditoría `branding.login_page` con antes y después;
  - la marca pública (`/v1/public/login-brand/{slug}`) entrega `cards`.
- **Pruebas:**
  - `test_the_login_panel_takes_up_to_three_info_cards`: reglas, limpieza, marca pública al instante, quitar y no tocar;
  - la lista de campos públicos incluye `cards`;
  - suite completa: 440 pasan.
  - En el navegador: tres tarjetas en la vista previa y en la página real `/e/tenant-a-prueba` (con ícono, dentro del panel). Después se quitaron y se guardó: la empresa quedó sin tarjetas, como estaba.

### 2.8. Guardar otra cosa ya no corta la prueba de apariencia

La usuaria estaba probando en el sistema los colores del logo («Probar en el sistema») y subió la imagen de fondo del ingreso: la pantalla volvió a los colores guardados, aunque la barra de prueba seguía arriba. Su borrador de Apariencia seguía intacto.

- **Causa:** `setBranding` (que se llama al guardar una imagen, el logo, el ingreso o los documentos) volvía a pintar la pantalla con lo guardado, sin mirar si había una prueba en curso.
- **Ahora:** con una prueba en curso, lo recién guardado pasa a ser la base de la prueba y la pantalla sigue con los colores que se prueban. Descartar la prueba vuelve a lo guardado, ya con la imagen nueva.
- **Probado:**
  - Vino en prueba → subir y quitar el ícono de la pestaña: la barra lateral siguió en vino y la barra de prueba arriba;
  - Descartar → colores guardados;
  - la empresa quedó como estaba (#1B8FC9, sin ícono de pestaña).

### 2.9. Subir la imagen de fondo ya no borra lo que se está escribiendo en el ingreso

La usuaria agregó tarjetas informativas y, sin guardarlas, subió y quitó la imagen de fondo: las tarjetas desaparecieron. La auditoría confirma que nunca llegaron a guardarse.

- **Causa:** al guardarse la imagen, el formulario de «Página de ingreso» se rehacía entero con lo guardado.
- **Ahora:** solo toma lo que cambió en el servidor (el fondo pasa a «Imagen subida» o vuelve a «Diagonales»). Las tarjetas, los textos y el aviso sin guardar se conservan hasta «Guardar» o «Descartar cambios».
- **Probado:** dos tarjetas y una bienvenida sin guardar → subir imagen (fondo «image», tarjetas y bienvenida siguen) → quitar imagen (fondo «lines», tarjetas siguen) → «Descartar cambios». La empresa quedó sin tarjetas, sin bienvenida y sin imagen, como estaba antes de la prueba.

## 3. Pruebas

- **API:**
  - `AppearanceTest`, nuevo, con 4 pruebas:
    - valores permitidos y auditoría; guardar el pie no toca los colores; restablecer; la base rechaza una tipografía inválida;
    - imágenes redibujadas a su tamaño, quitar, y el fondo «imagen» sin imagen → 422;
    - panel y aviso en el enlace público; el aviso se apaga al vencer; guardar solo el enlace conserva el panel;
    - permisos y aislamiento entre empresas.
  - Junto con `BrandingTest` y `TenantLoginPageTest`: 16 pruebas en verde.
  - Suite completa: 439 pruebas en verde (9613 comprobaciones), con el ajuste de 2.5.
- **Web:** `tsc` sin errores; `eslint` sin errores en los archivos tocados.
- **Navegador** (app.localhost:3000, cuenta local de Administración de Tenant A, y la cuenta local del portal):
  - tema «Institucional»: el contraste da 8.1, 3.2 y 2.6 : 1, con «Se usa #DF8B2B», igual que el sistema de referencia;
  - «Probar en el sistema», navegar al panel de control y «Descartar» vuelve al azul; «Guardar para todos» guarda y audita;
  - Inter cargada y aplicada; el modo claro de la empresa aplicado cuando la persona no eligió;
  - el botón de tema de la persona manda;
  - logo oscuro en la barra sin placa blanca; ícono en la pestaña;
  - vista previa del ingreso en computadora y celular, con título, resaltado, puntos, panel a la derecha, aviso e imagen de fondo;
  - `/e/tenant-a-prueba` sin sesión, en computadora y a 375 px, en claro y oscuro;
  - portal con la marca, la tipografía y el logo oscuro;
  - la landing sigue con Plus Jakarta Sans e Inter.
- **Contraste medido** en todos los textos de Apariencia, Página de ingreso, Marca y el portal, en claro y en oscuro y a 375 px: todo en AA y sin desborde horizontal. Se corrigió la cifra del cuadro de contraste, que en claro quedaba en 4.1 : 1: ahora el color va solo en el ícono.
- Al terminar, la marca de Tenant A se dejó como estaba (de fábrica) y se borraron la caché del ingreso y el tema guardado en el navegador de pruebas.

## 4. Pendientes que deja

- **Cabeceras contra marcos (`X-Frame-Options` / `frame-ancestors`):** no hay en ningún lado; cualquiera puede enmarcar el sistema. Es anterior a este cambio, pero ahora hay una página pensada para marco (`/login-preview`). Propuesto: `frame-ancestors 'self'`.
- **Los PDF conservan su tipografía propia:** la elegida se aplica solo en pantalla.
- **La landing sigue cargando sus fuentes desde Google** (`landing.css`).
- **«Desarrollado por GSCREATIVAS»** en la pantalla de ingreso tiene 3.1 : 1 en claro (por debajo de 4.5). Es anterior a este cambio.
- **Botones de fábrica:** el texto blanco sobre #1B8FC9 da 3.6 : 1 en todo el sistema (anterior; con una marca propia se oscurece solo).
- **En local, `127.0.0.1:3000` no hidrata la página** (el servidor de desarrollo solo acepta `app.localhost`). Para probar `/e/…` sin sesión hay que salir y usar `app.localhost`.
