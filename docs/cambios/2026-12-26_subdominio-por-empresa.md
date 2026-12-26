# Un subdominio por empresa

Fecha: 2026-12-26. Diseño aprobado: [docs/superpowers/specs/2026-12-26-subdominio-por-empresa-design.md](../superpowers/specs/2026-12-26-subdominio-por-empresa-design.md).

## Qué cambia

- Cada empresa entra por `{nombre-corto}.intelectaerp.com`, con su logo y sus colores, para su equipo y sus clientes del portal.
- `intelectaerp.com/ingresar` sigue: tras validar la contraseña lleva a la dirección de la empresa, con el correo ya puesto.
- En un subdominio solo entran las cuentas de esa empresa. La consola y la portada se quedan en la dirección general.
- Los correos, los avisos y los enlaces `/e/nombre` llevan a la dirección de la empresa cuando ya abre. Mientras se prepara, todo usa la general.
- Al cambiar el nombre corto, el anterior abre hasta que el nuevo esté listo.
- Configuración → Página de ingreso y la ficha de la consola muestran la dirección nueva.
- Las sesiones abiertas en la dirección general siguen hasta que se cierren.
- Sin `TENANT_URL` (servicios.intelectalab.com) nada cambia.

## Dónde está

- API: `Services/TenantSite.php`, `Console/Commands/TenantSubdomains.php` (`tenants:subdominios`), ingreso y controles de sesión. Columna nueva `tenants.subdomain_ready` (migración `2026_12_26_000100`; solo añade).
- Web: `lib/tenant-host.ts`, `proxy.ts`, `/e/[slug]` y `LoginForm.tsx`.
- Servidor: `infrastructure/deploy/subdominios.sh`.

## Encenderlo en intelectaerp.com (una sola vez)

1. Registro DNS tipo A, nombre `*`, valor `77.216.254.124`.
2. `apps/api/.env`: `TENANT_URL=https://intelectaerp.com`. Después, `php artisan config:cache` si se usa.
3. `apps/web/.env.local`, antes de compilar:
   - `NEXT_PUBLIC_API_URL=/api`. **Imprescindible:** con la dirección completa, la sesión no se guarda en el subdominio.
   - `SITE_URL=https://intelectaerp.com`, `TENANT_URL=https://intelectaerp.com` e `INTERNAL_API_URL=https://intelectaerp.com/api`. No poner `APP_URL`.
4. Desplegar.
5. nginx: `mkdir -p /etc/nginx/erp-subdominios` y `echo 'include /etc/nginx/erp-subdominios/*.conf;' > /etc/nginx/sites-enabled/zz-erp-subdominios`.
6. Cron `/etc/cron.d/erp-subdominios` con la línea que trae `subdominios.sh`. El registro queda en `/var/log/erp-subdominios.log`.

Para apagarlo: vaciar `TENANT_URL` en la API y la web, y quitar el cron.

## Pruebas

- API: `TenantSubdomainTest`, 10 pruebas, y la suite completa.
- `subdominios.sh`: con programas simulados (sin DNS, certificado que falla, cambio de nombre, nginx con error, lista vacía). Falta probarlo con certificados reales.
- Navegador, en local: ingreso general, llegada, cuenta de otra empresa, salir y celular.
- En local: `TENANT_URL=http://localhost:3000` y `TENANT_URL_READY=true`; cada empresa abre en `{nombre-corto}.localhost:3000`. Las pruebas de Playwright se corren con la API sin `TENANT_URL`.

## Al encenderlo (26/12)

Los nueve certificados salieron, pero `/ingresar` daba error 500 en los subdominios: Next está detrás de nginx con https y arranca con `-H 127.0.0.1`, y al cambiar de página dentro de `proxy.ts` se llamaba a sí mismo cifrado. Ahora ese cambio lo hace `next.config.ts`. Para repetir el caso en local: `npx next start -p 3199 -H 127.0.0.1` y pedir la página con el encabezado `X-Forwarded-Proto: https`.

También falló la activación: la base solo deja cambiar los datos de una empresa trabajando en su nombre (`guard_tenant_tables`). `tenants:subdominios --listo` ahora lo hace así, y la prueba corre sin empresa elegida, como en el servidor.

El archivo de cron lleva `PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin`: sin eso, cron no encuentra nginx.
