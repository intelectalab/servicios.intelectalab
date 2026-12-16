# Portal de clientes: un usuario puede ingresar sin el código de verificación

Fecha: 2026-12-15.

## 1. Qué se pidió

Un cliente pidió un usuario del portal que entre directo, sin el código que llega por correo. Hasta ahora el portal lo pedía siempre, sin excepción.

Se decidió hacerlo **por usuario** y **solo desde la empresa**, no para todo el portal.

## 2. Qué se cambió

- **Base:** `portal_users.mfa_exempt` (boolean, falso por defecto). Migración `2026_12_15_000100_portal_users_mfa_exempt`: solo añade la columna, así que nada cambia para nadie hasta que alguien la marque. `schema_reference.sql` regenerado.
- **Regla de ingreso** (`AuthController::requiresMfa`), en este orden:
  1. el superadmin, siempre con código;
  2. si la política de la empresa exige el código a todos, se pide también a los del portal (la exención no aplica);
  3. el usuario activo del portal eximido entra solo con su contraseña;
  4. el resto, como antes.
- **API de la empresa** (`PATCH /v1/portal-users/{id}` con `mfa_exempt`):
  - exige `portal_users.manage`;
  - cada cambio queda en la auditoría como `portal_user.mfa_exempt` (antes y después);
  - el listado devuelve `mfa_exempt`;
  - el resumen devuelve `mfa_exempt` (cuántos activos entran sin código) y `policy_requires_mfa`;
  - el KPI «Con verificación en dos pasos» ya no cuenta a los eximidos.
- **Portal del cliente:** el Portal Admin **no** puede quitarse el código ni quitárselo a su equipo. Su ruta valida solo rol y estado y descarta ese campo.
- **Seguridad y aislamiento:** nuevo control «Código de verificación en el portal de clientes». Queda en aviso cuando algún usuario activo entra sin código y dice cuántos son.
- **Web, Administración → Usuarios del portal:**
  - botón «Quitar código» / «Exigir código» en la fila. No aparece en usuarios desactivados ni sin permiso;
  - una ventana de confirmación explica el riesgo y avisa si la política de la empresa lo anula;
  - la fila muestra «Ingresa sin código»;
  - el Excel añade la columna «Código al ingresar».
- **Ayuda:** nueva acción y pregunta frecuente en «Usuarios del portal»; texto de la ayuda general ajustado.

## 3. Cómo se probó

- `PortalTest::test_company_can_let_one_portal_user_in_without_the_code` comprueba:
  - el Portal Admin no puede eximirse;
  - sin `portal_users.manage`, la API responde 403;
  - con permiso se guarda y queda en la auditoría;
  - el resumen y el control de Seguridad cuentan bien;
  - el eximido entra sin código y sin correo, y otro usuario del mismo cliente sigue con código;
  - con la política «código para todos» se le vuelve a pedir;
  - al exigirlo de nuevo, vuelve a pedirse.
- `PortalTest` completo: 14 de 14; suite completa de la API: 549 de 549.
- `npx tsc --noEmit` sin errores y `eslint` de los archivos cambiados sin avisos.
- **No se probó en el navegador:** los servidores locales estaban apagados y no tengo las contraseñas de las cuentas de prueba.
