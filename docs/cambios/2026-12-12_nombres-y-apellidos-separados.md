# Nombres, apellido paterno y apellido materno en cajas separadas

Fecha: 2026-12-12.

## 1. Qué se pidió

Hubo un reclamo: en el CRM, el contacto de un lead se escribía en una sola caja y, con nombres largos o compuestos, no se sabía qué parte era nombre y qué parte apellido. En las personas de Clientes y actores, los dos apellidos también iban juntos.

La usuaria aprobó la propuesta con estas decisiones:

- **Tres cajas:** Nombres, Apellido paterno y Apellido materno. El materno es opcional.
- **Cómo se muestra:** «Paterno Materno, Nombres» en listados, exportaciones y documentos, sin pasar los apellidos a mayúsculas. Los saludos de correos y los avisos siguen en el orden de siempre («Nombres Paterno»).
- **Datos que ya existían:**
  - personas con dos apellidos sin partículas: se reparten solas;
  - lo dudoso: todo en el apellido paterno, **«por revisar»**. No se adivina.
- **Exportaciones:** con las tres columnas aparte.
- **Consulta de DNI del paquete de traspaso:** se deja anotada, sin tocar esa rama (ver §6).

## 2. Base de datos

Migración aditiva `2026_12_12_000100_person_name_parts.php` (no borra ni renombra nada). Se corrió como `erp_user` y `schema_reference.sql` quedó regenerado: el diff contra el anterior es solo lo de esta migración.

**Personas (`persons`):**
- Columnas nuevas: `paternal_surname` (obligatoria), `maternal_surname`, `names_need_review` y `display_name`.
- `display_name` es una columna generada: «Paterno Materno, Nombres».
- `family_name` sigue existiendo. Un disparador la mantiene como «Paterno Materno», así que todo lo que ya la leía o buscaba sigue igual.
- Quien todavía escriba solo `family_name` (la sincronización de RRHH, las pantallas retiradas de Clientes, Proveedores y Empleados, la plantilla anterior) recibe el mismo reparto que la migración.

**Leads (`crm_leads`):**
- Columnas nuevas: `given_names`, `paternal_surname`, `maternal_surname` y `names_need_review`.
- Cuando se escriben las partes, el disparador arma `person_name` como «Paterno Materno, Nombres».
- Quien manda solo el nombre completo en `person_name` lo deja entero en el paterno, con el lead «por revisar».

**Regla de reparto** (`split_surnames`):

| Apellidos juntos | Paterno | Materno | ¿Por revisar? |
| --- | --- | --- | --- |
| «Torres» | Torres | — | No |
| «Gamboa Quispe» | Gamboa | Quispe | No |
| «de la Cruz Pérez», «del Río Paz» (con partícula) | todo | — | **Sí** |
| tres palabras o más | todo | — | **Sí** |
| vacío o «-» | vacío | — | **Sí** |

Partículas reconocidas: de, del, la, las, los, y, e, da, das, do, dos, di, van, von, der, mc, mac, san, santa.

**Resultado en la base local:**
- Personas (31): 19 con dos apellidos se repartieron solas y 9 tenían un solo apellido. 3 quedaron por revisar: dos sin apellido (una es «Corporación Ejemplo S.A.C.», cargada como persona) y «De Prueba».
- Leads con contacto (9): todos quedaron por revisar, con el nombre completo en el paterno.

Antes de migrar se guardó un respaldo de las dos tablas (solo los datos) en el scratchpad de la sesión.

## 3. API

**Clientes y actores (`/v1/parties`):**
- Recibe `given_names`, `paternal_surname` y `maternal_surname`.
- Al guardar las partes, la persona deja de estar «por revisar».
- Sigue aceptando `family_name` (los dos apellidos juntos), que la base reparte.
- Devuelve las partes, `display_name` y `names_need_review`.
- El nombre del listado y el orden por nombre usan «Paterno Materno, Nombres». La búsqueda sigue encontrando en el orden de siempre («Juan Carlos de la Cruz»).

**Leads (`/v1/crm/leads`):**
- Mismas tres cajas.
- La búsqueda encuentra también en el orden de siempre.

**Conversión:**
- Al convertir una oportunidad (organización nueva), el contacto del lead pasa con cada parte a su caja.
- Antes se cortaba el nombre en el primer espacio. Ahora, si el lead está por revisar, no se crea el contacto: los datos siguen en el lead y se corrigen ahí.
- Lo mismo en la conversión directa de lead, aunque hoy esa ruta está desactivada.

**Personal (`/v1/hr/employees`):**
- El alta de trabajador pide nombres, apellido paterno y materno (opcional).
- Listados y búsqueda iguales a los de Clientes y actores.

**Importación:**
- **Plantilla de Clientes y actores:** columnas `apellido_paterno` y `apellido_materno` en lugar de `apellidos`.
- **Plantilla de leads:** columnas `nombres`, `apellido_paterno` y `apellido_materno` en lugar de `contacto`.
- Las dos plantillas traen un ejemplo con apellido compuesto («de la Cruz»). El catálogo de Importación masiva se actualizó.
- **Archivos con la plantilla anterior:** siguen entrando. «apellidos» se reparte con la regla de arriba y no se vuelve una columna personalizada. «contacto» queda por revisar.

**Nombre en otros lugares:** se muestra «Paterno Materno, Nombres» en:
- comprobantes (boleta) y compras;
- cobranzas, flujo de caja, documentos y asientos;
- tarifas, bolsas de horas, SLA, portal (listas internas);
- órdenes de trabajo, agenda, proyectos, garantías;
- vacaciones y permisos, exportación de planilla;
- buscador general y usuarios vinculados a trabajador.

Quedan en el orden de siempre: los correos al cliente, los avisos de RRHH y de ausencias, el encabezado del portal y el asistente.

## 4. Web

- **Clientes y actores → formulario de persona:**
  - Nombres, Apellido paterno (obligatorio) y Apellido materno, en una fila.
  - Si la persona está por revisar, un aviso arriba lo dice.
- **Ficha de la persona:** «Identidad canónica» muestra las tres partes y el mismo aviso.
- **Tabla de Clientes y actores:** la edición en la celda del nombre tiene tres cajas para las personas.
- **Exportación de Clientes y actores:** columnas Nombres, Apellido paterno y Apellido materno, además de Nombre.
- **CRM → Nuevo lead / Editar lead:**
  - Nombres del contacto, Apellido paterno (obligatorios) y Apellido materno.
  - Si el lead está por revisar, el aviso muestra el texto original para separarlo.
- **Ficha del lead:** muestra las tres partes, o el aviso si falta separarlas.
- **Exportación de Leads:** las tres columnas, además de Contacto.
- **Personal → Nuevo trabajador:** las tres cajas.

## 5. Cómo se probó

- **Pruebas automáticas nuevas:**
  - **`ComercialTest::test_person_names_and_surnames_are_kept_apart`:**
    - alta con tres cajas, apellido paterno obligatorio, búsqueda en orden natural y orden por apellido;
    - `family_name` antiguo con reparto y por revisar, corrección que quita el «por revisar» y materno que se puede quitar;
    - importación con columnas nuevas y con «apellidos».
  - **`CrmTest::test_lead_contact_has_names_and_both_surnames_apart`:** contacto armado, búsqueda natural, nombre completo por revisar y corrección.
  - **`BulkImportTest`:** la propia plantilla de leads entra con las partes, y un archivo con «contacto» queda por revisar.
- **Pruebas existentes ajustadas al formato nuevo** («Quispe, Rosa» en lugar de «Rosa Quispe») y a los campos nuevos de Personal: `ComercialTest`, `CrmTest`, `FinanceTest`, `PersonalTest`, `PurchasingTest`.
- **Disparadores comprobados a mano en una transacción revertida:** cambiar solo `family_name`, corregir las partes y escribir solo `person_name`.
- Batería completa de la API (`php artisan test`): 442 pruebas, todas pasan.
- **En el navegador, a 375 px** (app.localhost:3000, Tenant AB, con la sesión de la usuaria):
  - Nuevo lead con «María del Carmen» / «de la Cruz» / «Quispe»: se crea y la ficha muestra «de la Cruz Quispe, María del Carmen» con las tres partes; la búsqueda «Carmen de la Cruz» lo encuentra. Ese lead de prueba se borró después.
  - Un lead antiguo («Marta Ríos»): la ficha muestra el aviso y el formulario muestra el texto original, con «Nombres del contacto» vacío. Al intentar guardar, pide los nombres. No se guardó.
  - Clientes y actores: el orden por nombre va por apellido. La ficha de una persona por revisar («De Prueba, Contacto») muestra el aviso y las tres partes, y su formulario tiene el aviso y las tres cajas. No se guardó.
  - Personal → Nuevo trabajador → Persona nueva: tres cajas. La lista de trabajadores muestra «Huamán Quispe, Tomás».
- `npx tsc --noEmit` sin errores y `eslint` de los archivos web sin avisos.

## 6. Pendiente y avisos

- **Consulta de RUC y DNI** (paquete de traspaso del 11/12, rama `mercado-sire-contable-padron-y-utilizacion`, todavía no integrada aquí):
  - `config/party_lookup.php` toma los apellidos solo de `apellidoPaterno`, así que **el apellido materno se pierde**;
  - al integrarla, hay que mapear `apellidoPaterno` a `paternal_surname` y `apellidoMaterno` a `maternal_surname`, y que el formulario los ponga en sus cajas.
- **Filtro por columna «Nombre»:** compara con lo que se ve («Quispe Mamani, Rosa»). Una palabra suelta funciona. «Rosa Quispe» se encuentra con el buscador del listado, no con el filtro de la columna.
- **`users.name`** (el nombre de la cuenta para entrar) no cambió: no es una ficha de persona.
- **La sincronización con el SaaS de RRHH** sigue enviando los apellidos juntos; se reparten con la misma regla.
- **Las personas y los leads «por revisar»** se corrigen abriendo su formulario y guardando.
- **En el VPS**, la migración repartirá los datos de cada empresa con la misma regla. Conviene contar antes cuántos quedarán por revisar.
