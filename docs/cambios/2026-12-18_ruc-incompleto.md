# RUC incompleto: el SIRE decía «Falta el RUC» aunque había uno

Fecha: 2026-12-18.

## Qué pasaba

En **Finanzas → SIRE** salía «Falta el RUC de la empresa. Complétalo en Facturación electrónica», pero Facturación electrónica mostraba un RUC: `2015203487`.

- Ese RUC tiene **10 dígitos**. El SIRE exige 11 y lo trataba como si no hubiera RUC.
- **De dónde salió:** Facturación electrónica nunca guardó un RUC propio, así que mostraba el de la empresa, escrito al registrarse desde la landing.
- El formulario de registro (`StoreTenantRequest`) aceptaba cualquier texto de hasta 50 caracteres.
- En cambio, Facturación electrónica (`FiscalController`) sí exige 11 dígitos al guardar, y la consola al crear una empresa (`PlatformTenantController`) también.

## Qué cambió

1. **SIRE** (`SireController::issuer`):
   - sin RUC sigue diciendo «Falta el RUC…»;
   - con uno incompleto dice cuál es y cuántos dígitos tiene: «El RUC de la empresa (2015203487) no es válido: tiene 10 dígitos y debe tener 11. Corrígelo en Facturación electrónica → Editar configuración…».
2. **Registro de empresas:** el RUC debe tener 11 dígitos y empezar con 10, 15, 16, 17 o 20, la misma regla que Facturación electrónica.
   - API: `StoreTenantRequest`.
   - Formulario (`TenantRegisterModal`): solo deja escribir números, hasta 11, y avisa antes de pasar al segundo paso.
3. **Facturación electrónica:** junto al RUC del emisor aparece «No válido», más un aviso con los dígitos que tiene y cómo corregirlo («Editar configuración»).
4. **Pantalla del SIRE:** debajo del RUC del emisor sale la misma indicación.

## Para la empresa que ya tiene el RUC incompleto

Entrar a **Finanzas → Facturación electrónica → Editar configuración** y poner el RUC completo. Al guardar, también se corrige en los datos de la empresa y el SIRE lo toma.

## Pruebas

- `SireTest::test_un_ruc_incompleto_se_avisa_como_incompleto_y_no_como_faltante`.
- `TenantRegisterMailsTest::test_registration_rejects_a_ruc_that_is_not_eleven_digits`: rechaza 10 dígitos, 12 dígitos, uno que empieza con 30 y uno con una letra.

## Después: «No se pudo generar el archivo» al descargar el SIRE

Con el RUC ya corregido, «Descargar archivo» seguía fallando aunque la vista previa cargaba bien.

- **No era por falta de datos.** Sin comprobantes, el sistema igual arma el archivo vacío, con el indicador «sin movimiento» en el nombre.
- **La causa:** la descarga pedía `/api/api/v1/sire/download`, y el servidor respondía 404 («no existe»).
  - `NEXT_PUBLIC_API_URL` ya termina en `/api`, y la pantalla le agregaba otro `/api`.
  - Se vio en el registro de nginx de cubo.
- **Comprobación:** la dirección correcta (`/api/v1/sire/download`) responde 401 sin sesión, o sea, existe.
- **El mismo error estaba en «Exportar al sistema contable»** (`LedgerExport.tsx`). Las dos pantallas vinieron en el paquete del 11/12.
- **Arreglo:** las dos piden `${NEXT_PUBLIC_API_URL}/v1/…` con los mismos encabezados que el resto del sistema (`APP_HEADERS`), igual que la descarga de las copias en Respaldo.

## Después: el SIRE se descarga en ZIP, listo para subir

La SUNAT recibe el `.TXT` comprimido en un `.zip` que se llama igual (solo cambia la extensión). Antes había que comprimirlo a mano.

- **«Descargar archivo» entrega el ZIP** con el TXT adentro: `LE…TXT` dentro de `LE….zip`. El contenido es el mismo: pipe final y CRLF.
- **La marca «POR-VALIDAR_» ahora sí llega al archivo descargado.** Mientras el contador no coteje el formato, el ZIP y el TXT llevan ese prefijo, así la SUNAT lo rechaza si alguien lo sube sin cotejar.
  - Antes la pantalla guardaba el archivo con el nombre de la vista previa e ignoraba el que mandaba el servidor, así que el prefijo se perdía.
  - Ahora usa el nombre que da la API.
- **En pantalla**, bajo el periodo, se ve el nombre del TXT y el del ZIP que se sube.
- **Prueba:** `SireTest::test_se_descarga_un_zip_con_el_txt_adentro_y_el_mismo_nombre`.

## Después: Guzzle 7.19.1 por un aviso de seguridad

- El 17/12 se publicó un aviso de gravedad alta para `guzzlehttp/guzzle` (GHSA-jxpx-53gf-mvvw), la librería con la que la API llama a servicios externos. `composer audit` detuvo el CI de la empresa.
- Se actualizó `guzzlehttp/guzzle` de 7.18.0 a 7.19.1 y `guzzlehttp/psr7` de 2.13.7 a 2.13.8. Solo cambia `composer.lock`.
- `composer audit` sale limpio y pasan las 555 pruebas de la API.
