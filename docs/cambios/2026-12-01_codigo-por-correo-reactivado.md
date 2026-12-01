# Código por correo reactivado para los administradores (producción)

Fecha: 2026-12-01.

## 1. Qué se pidió

El 04/11 se apagó en producción la obligación del código por correo para los administradores de las empresas (`ADMIN_MFA_REQUIRED=false`), porque el correo SMTP rechazaba la contraseña. La usuaria ya había corregido la contraseña del correo, y pidió reactivarla.

## 2. Qué se cambió

- **En el `.env` de la API de producción:** `ADMIN_MFA_REQUIRED=true`. No hay cambios de código.
- **Antes de cambiarlo se comprobó que el correo funciona:** el último error SMTP del log es del 2026-11-04 a las 18:04, y no hay ninguno después.
- **A quién afecta:** solo a los administradores de las empresas del ERP, a quienes al ingresar se les pide el código que llega a su correo. El superadmin ya lo pedía. No toca otros sitios del servidor.
- **Aplica al instante:** el ERP no tiene caché de configuración y no se reinició ningún proceso.
- **Respaldo y vuelta atrás:** `/root/backups/api_env_mfa_on_20261201/`, con el `.env` anterior y un `LEEME.txt`.

## 3. Cómo se comprobó

- `artisan config:show auth` muestra `admin_mfa_required = true`.
- `/login` responde 200 y `/api/v1/me` 401, igual que antes.
- Los procesos pm2 de todos los sitios, sin reinicios nuevos.

## 4. Pendiente

- **Ingresar con una cuenta de administrador de una empresa** y confirmar que llega el código.
