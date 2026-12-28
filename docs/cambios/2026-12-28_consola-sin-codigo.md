# Consola: quitar el código de ingreso a un superadmin (28/12/2026)

Lo pidió gerencia: que una persona pueda entrar a la consola solo con su correo y su contraseña.

## Cómo se usa

En **Consola → Usuarios SuperAdmin**, cada cuenta activa tiene el botón **«Quitar código»** (o **«Exigir código»**, si ya se le quitó). Se confirma con la contraseña de quien hace el cambio.

- De fábrica nada cambia: todos siguen ingresando con código.
- Es por persona, no para toda la consola.
- La cuenta sin código se ve en la lista como «Ingresa sin código» y sale así al exportar.
- Al volver a exigirlo se cierran las sesiones que entraron sin código.
- Si a la persona se le quita el acceso y luego se la reactiva, vuelve con código.

## Qué se expone

Quien consiga la contraseña de esa cuenta entra a la consola, con todas las empresas. Debe ser larga y no usarse en otro sitio.

## Protecciones

- Solo puede quitarlo quien ingresó con código. Una cuenta sin código no puede quitárselo a otra. Lo comprueban la API y la base (`guard_super_admin_mfa_exempt`).
- Quitarlo, exigirlo y los intentos con contraseña incorrecta quedan en la auditoría de la plataforma.
- El bloqueo por intentos fallidos sigue igual.

## Qué cambió por dentro

- Migración `2026_12_28_000100_super_admin_mfa_exempt`: columna `users.mfa_exempt` (falso de fábrica) y `platform_session_user()`, que ahora acepta también la sesión sin código de una cuenta eximida. Se corre con `erp_user`.
- `POST /api/v1/superadmin/users/{id}/mfa` (`exempt`, `password`).
- Pruebas: `tests/Feature/SuperAdminMfaExemptTest.php`.
