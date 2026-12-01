# Revisión de las mejoras del 26/11

Fecha: 2026-11-30.

## 1. Qué se pidió

La usuaria pidió revisar el proyecto y sus pruebas después de los commits 944a395, c4c87a6 y 4118e5b. Esos commits traen:

- la landing nueva;
- los lotes de pago;
- el asistente de bienvenida con plantillas por rubro;
- los materiales sin señal en la app de campo;
- el portal instalable.

Había que verificar que todo funcionara y arreglar lo que no.

## 2. Qué se encontró y cómo se arregló

### 2.1. Lotes de pago a proveedores

| Hallazgo | Arreglo |
|---|---|
| `payment_batches` y `payment_batch_items` **sin aislamiento por empresa (RLS)**, a diferencia de todas las demás tablas de empresa | Migración `2026_11_30_000100_payment_batches_hardening`: RLS `tenant_isolation` en las dos tablas y una llave que impide que un detalle apunte al lote de otra empresa |
| Los permisos `payment_batches.*` no pertenecían a ningún módulo: funcionaban sin Compras y la pantalla Roles no los mostraba | El prefijo `payment_batches` pasa al módulo `COMPRAS`. En los roles base, Gerencia ve y aprueba, y Finanzas ve, arma, aprueba y confirma (nunca su propio lote) |
| Al proveedor se le pagaba **el saldo completo, con la detracción incluida** | Se transfiere solo el neto, como en el pago manual. La detracción sigue pendiente para depositarla desde Cuentas por pagar |
| Sin cuenta bancaria del proveedor, se usaba su **cuenta de detracciones** o una cuenta `00000000000000000000` | El lote se rechaza nombrando a los proveedores sin cuenta |
| El archivo del banco llevaba el **RUC en ceros** | Se guarda el RUC o DNI del proveedor (`beneficiary_document`) y va en el archivo BCP y en el CSV |
| Al confirmar no se revisaba el saldo de la cuenta | Se exige saldo suficiente, igual que en el pago manual |
| Si una factura se había pagado por otro lado, su línea quedaba «incluida» en un lote confirmado | La línea queda rechazada con el motivo |

### 2.2. Consumo de material en la OT y app de campo

| Hallazgo | Arreglo |
|---|---|
| Quien gestionaba la OT podía sacar material **sin el permiso de inventario** | La ruta exige `inventory.create` (y con él, el módulo Inventario), con el mismo límite de envíos que el kárdex |
| Reenviado desde la cola sin señal después de 24 horas (cuando vence la idempotencia), un consumo **se descontaba dos veces** | La clave del cambio queda en el movimiento (`inv_movements.client_op_id`, única por empresa, migración `2026_11_30_000200`). Un reenvío devuelve el mismo consumo |
| Una respuesta «el mismo cambio aún se procesa» (409) se marcaba como rechazada | Se queda en la cola y se reintenta |
| La ruta del técnico mostraba stock y costos **sin el permiso de ver inventario**, y solo los primeros 200 artículos por código, aunque no hubiera stock | Solo con `inventory.view`, y solo los artículos con stock en su almacén |

### 2.3. Asistente de bienvenida y plantillas por rubro

| Hallazgo | Arreglo |
|---|---|
| Aplicar la plantilla otra vez **duplicaba el catálogo** (MAN-PREV-2, MAN-PREV-3…) | El servicio que ya existe se deja como está y se informa |
| Frecuencias que la base no acepta (anual, bimestral…) daban **error 500** | Solo se aceptan las que la base admite, y el precio tiene tope |
| El paso de **series nunca guardaba**: siempre daba error, lo ocultaba y marcaba el paso como hecho | Envía todas las series que pide la API (conserva las de notas y contingencia) y muestra el error sin avanzar |
| El avance se guardaba reescribiendo toda la configuración de la empresa, y otra pantalla podía perder lo suyo | Solo se cambia la clave `onboarding`, con la fila bloqueada |

### 2.4. Portal del cliente

| Hallazgo | Arreglo |
|---|---|
| La foto de la aprobación del hito **se descartaba**: solo se anotaba que se había adjuntado, y se aceptaba cualquier texto de cualquier tamaño | Se valida que sea una imagen (máximo unos 4 MB) y se guarda como documento interno del proyecto, con antivirus y huella. La observación indica el documento |
| Sin señal, cualquier página del portal abría **la última visitada** | Cada página se guarda con su ruta; sin señal se abre la pedida, o el inicio. Activar el acceso no se guarda |
| El aviso «mostrando información guardada en tu celular» no era cierto | Ahora dice que los datos se actualizarán cuando vuelva la señal |

### 2.5. Otros

- **Código de verificación:** con `APP_DEBUG` encendido se escribía en el log y además **se devolvía en la respuesta** del ingreso. Ahora solo queda en el log y solo con `APP_ENV=local`.
- **Enlace «Modificar Landing» del superadmin:** si faltaba `SITE_URL` al compilar, apuntaba a `localhost:3000`. Ahora es relativo, en el mismo dominio.
- **Lint de la web:** tenía 68 errores (61 de ellos en el script copiado de la landing). Se corrigieron los efectos de React y en `landing-init.ts` se desactivaron esas dos reglas, con su motivo. Quedan 0 errores y 22 avisos.

### 2.6. Pedidos de la usuaria después de la revisión

- **Cuenta bancaria del proveedor.** En la ficha del actor, con el rol Proveedor, junto a la cuenta de detracciones, ahora se registran Banco (lista de bancos y cajas del Perú), Número de cuenta y CCI (20 dígitos). La migración `2026_11_30_000300` agrega las columnas en `suppliers`, con sus controles: CCI de 20 dígitos, cuenta solo con números y guiones, y banco obligatorio si hay cuenta. Los lotes de pago toman esa cuenta. Si falta, el aviso indica dónde registrarla. El cambio queda en el historial del actor. Una pantalla que solo envía la cuenta de detracciones no borra la bancaria.
- **Modo edición de la landing para todos.** El orden y los bloques ocultos se guardan en la configuración de la plataforma (`platform_settings`, clave `landing_blocks`):
  - `PUT /v1/superadmin/landing-blocks` solo lo usa el superadmin y deja registro en la auditoría de la plataforma;
  - `GET /v1/public/landing-blocks` lo pide la landing al cargar, para todos los visitantes;
  - el editor guarda solo, con un aviso de estado.
  - Antes se guardaba en el `localStorage` de quien editaba. Además, `?edit=1` ya no muestra el botón del editor a cualquiera: hace falta la sesión del superadmin.
  - Con dos dominios (`midominio.com` y `app.midominio.com`), las cookies de sesión son del dominio del sistema. Por eso «Modificar Landing» abre la landing ahí (`/?edit=1`), solo con sesión de superadmin; sin ella, lleva a la landing pública. Antes lo redirigía al dominio público, donde el editor no veía la sesión, y en local entraba en un bucle de redirecciones. `NEXT_PUBLIC_SITE_URL` ya no se usa.

### 2.6 bis. Landing: chat, idioma y video

Decisiones de la usuaria: el chat pasa a WhatsApp y el video es una grabación real del sistema.

- **Chat:**
  - **Antes:** era simulado. Decía «En línea · responde en minutos» y «un consultor le responderá», pero los mensajes no llegaban a nadie.
  - **Ahora:**
    - el botón flotante es una píldora azul marino con borde naranja y la etiqueta «¿Hablamos?»; en el celular se ve solo el ícono;
    - los temas rápidos responden al instante;
    - lo demás sigue por WhatsApp con el número de soporte de la consola (Configuración), con la consulta ya escrita;
    - el pie muestra el correo y el horario reales;
    - la lectura pública es `GET /v1/public/contact`, que solo devuelve WhatsApp, correo y horario.
- **Idioma ES / EN:**
  - **Antes:** el botón EN no traducía nada.
  - **Ahora:**
    - un diccionario con 738 textos (`landing-en.ts`) traduce la página completa, incluidos modales, atributos visibles y el título;
    - `landing-i18n.ts` guarda el original para volver al castellano y traduce al vuelo lo que React o el chat agregan después;
    - la elección queda guardada en el navegador y cambia el `lang` de la página;
    - el selector ya se ve en el celular: el encabezado se compacta y no desborda a 360 px.
  - **Al cambiar o agregar un texto en la landing, hay que agregar su traducción en `landing-en.ts`.**
- **Arreglo de paso:** en desarrollo, el script de la landing se iniciaba dos veces, así que cada clic contaba doble (el chat se abría y se cerraba en el mismo clic). Ahora se inicia una sola vez por página.
- **Video:** el reproductor pasa el video real con portada y capítulos que se pueden saltar (marca el que se está viendo), con un botón de demo en vivo. La grabación (empresa de ejemplo, 4 capítulos) va en un commit aparte; hasta entonces el reproductor pasa el video anterior de `public/demo-intelectaerp.mp4`, y los tiempos de los capítulos son provisionales.

### 2.6 ter. Marca por defecto: IntelectaERP

Con el visto bueno de la usuaria, la marca por defecto del sistema pasa de GSCreativas a IntelectaERP. Aplica en:
- la barra lateral (normal y compacta);
- el ingreso (logo de color sobre blanco, versión blanca sobre el panel azul);
- la pantalla de bloqueo;
- el ícono de la pestaña;
- los íconos de la app instalable y del portal;
- el logo de los correos.

El isotipo es el de la landing: barras blancas en un cuadrado azul con esquina naranja, y el texto en Plus Jakarta Sans.

- **Archivos:** están en `public/brand/` con nombre nuevo (`intelectaerp-logo.png`, `-logo-blanco.png`, `-icono.png`, `-app-192.png`, `-app-512.png`), para que ningún navegador, caché de imágenes ni app instalada siga mostrando el logo anterior. `public/logo.png` y `public/logo-blanco.png` (los de Creativas) se quitaron; `favicon.jpg` y `icons/app-*.png` quedan como estaban, sin uso. El logo de los correos se reemplazó en `apps/api/resources/mail/logo.png`.
- **Lo que no cambia:**
  - «Powered by GsCreativas» y «Desarrollado por GSCREATIVAS» al pie;
  - la razón social del proveedor en la landing y los términos;
  - los colores del sistema (azul #1B8FC9);
  - la empresa con logo propio, que sigue viendo el suyo.

### 2.7. Permisos de la base local restaurados

Con el visto bueno de la usuaria, a `erp_app` se le quitaron todos los permisos sobre las tablas y se le volvieron a dar los de `schema_reference.sql`, más SELECT, INSERT y UPDATE en `payment_batches` y `payment_batch_items`. Los permisos de las funciones, las secuencias, el esquema, los privilegios por defecto y los otros usuarios (`erp_platform` y `erp_console`) ya coincidían, y no se tocaron. El resultado es idéntico a la referencia, más esas dos tablas.

El respaldo y la vuelta atrás están en `respaldos/permisos-erp_app_20261130/` (fuera de git), con su LEEME. Solo afecta a la base de la PC, no al servidor.

## 3. Cómo se probó

- **La base local no sirve para correr la suite.** Alguien dio a `erp_app` permisos generales a mano: puede borrar en 199 tablas, frente a 91 en el esquema de referencia, y modificar `audit_logs`, `permissions` y `tenants`. Además le falta un permiso de columna en `supplier_payments`. Con eso fallaban 48 pruebas, sobre todo las de protecciones, y una se quedaba esperando un bloqueo. Lo más probable es que ese permiso general se haya dado para que funcionaran los lotes, cuya migración no daba ningún permiso a la app. La migración nueva da los permisos justos.
- **Por eso la suite se corrió en una base temporal** (`erp_saas_check`): `schema_reference.sql` más las tres migraciones posteriores. Después de corregir las pruebas que suponían mal, los archivos tocados pasan completos: 56 pruebas. Esto cubre lotes, campo, asistente, gestión de servicios, inventario, alcance, protecciones y plataforma. En la corrida completa fallaron 9:
  - 4 se corrigieron: 3 eran suposiciones de mis pruebas nuevas y 1 era el prefijo nuevo de Compras.
  - 2 necesitan empresas en la base; en la base local una pasa y la otra choca con los permisos que se dieron a mano.
  - 3 dependen de la hora: se corrieron el 30/11 a las 22:xx de Lima, cuando en UTC ya era diciembre. La del panel de plataforma esperaba «2026-11» y recibió «2026-12». Hay que volver a correrlas de día para confirmar.
- **Pruebas nuevas o ampliadas:**
  - **lotes:** neto sin la detracción, proveedor sin cuenta, RUC en el archivo, saldo insuficiente, RLS y módulo Compras apagado;
  - **campo:** reenvío después del vencimiento sin duplicar, sin `inventory.create` da 403, sin `inventory.view` no ve stock;
  - **asistente:** aplicar dos veces no duplica, frecuencia anual da 422 y el avance conserva lo demás de la configuración;
  - **portal:** una foto que no es imagen da 422; una imagen se guarda como documento del proyecto.
- **Web:** `tsc` sin errores; lint con 0 errores y 22 avisos.
- **Navegador** (Edge sin ventana, 1366 × 768, como revision@ en Tenant AB, sin errores de consola):
  - el paso de series guarda (PUT 200, sin cambiar las series de la empresa);
  - `/bienvenida` y Cuentas por pagar cargan;
  - armar un lote con un proveedor sin cuenta da el aviso con su nombre.
  - El portal no se probó en el navegador, porque su cuenta de prueba tiene una contraseña generada. Queda cubierto por las pruebas.

- **Después de restaurar los permisos locales:**
  - **suite completa sobre la base local:** 394 pruebas en verde y 4 fallas. Las 4 dependen del cruce de mes entre UTC y Lima: 3 de Contabilidad y 1 del panel de plataforma;
  - **pruebas nuevas:**
    - cuenta bancaria del proveedor: ficha, validaciones y uso en el lote;
    - bloques de la landing: guardar como superadmin, lectura pública y rechazo a una cuenta de empresa;
    - contacto público;
  - **navegador:**
    - ficha del proveedor con banco, cuenta y CCI, con el aviso de CCI corto;
    - la landing en inglés: solo quedan en castellano nombres propios;
    - el chat con el paso a WhatsApp;
    - el celular a 390 y 360 px;
    - la marca y el azul unificado en el ingreso y la landing.

## 4. Pendiente

- **`schema_reference.sql`:** regenerarlo cuando se suban estas migraciones (ya se puede, porque los permisos locales están limpios).
- **Fechas en UTC:** el panel de plataforma (y quizá el cierre de periodos) toma el mes en UTC y no en Lima: falla entre las 19:00 y la medianoche del último día del mes. Es anterior a estos commits.
- **Formatos bancarios BCP y BBVA:** se armaron sin la especificación oficial de cada banco. Hay que validarlos con el banco antes de usarlos de verdad.
