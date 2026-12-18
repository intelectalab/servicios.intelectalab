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
