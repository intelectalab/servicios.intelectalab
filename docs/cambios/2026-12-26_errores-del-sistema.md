# Errores del sistema en la consola (26/12/2026)

Consola → Plataforma → **Errores del sistema** (`/superadmin/errores`). Hasta ahora las fallas solo quedaban en el archivo de registro del servidor y, si una pantalla se rompía, la persona veía una página genérica.

## Qué guarda

| Origen | Cuándo |
|---|---|
| Servidor | La API terminó en una respuesta 500 o mayor (menos 503, que es mantenimiento) |
| Pantalla | Una pantalla se rompió o un botón falló en el navegador |
| Tarea automática | Falló una tarea programada, un trabajo en cola o un comando |

No son errores: datos obligatorios, permisos, sesiones vencidas, registros que no existen, cortes de internet ni extensiones del navegador.

- **Agrupa.** La misma falla (origen, lugar y mensaje sin números) es una fila que suma veces.
- **Estados.** Abierto, Resuelto (si vuelve, se reabre) e Ignorado (suma veces, pero no se reabre ni avisa). Cada cambio queda en la auditoría de plataforma.
- **Limpieza.** Cada noche se borran los cerrados que no ocurren hace 90 días y los abiertos que no se repiten hace 180.

## Privacidad y protección

- No se guarda lo que la persona envió ni los valores de las consultas. Correos, números de 8 cifras o más, claves y parámetros de las direcciones se tapan antes de guardar. El rastro técnico va sin argumentos.
- La tabla `platform_errors` es solo del usuario de la consola (`erp_platform`): la aplicación de las empresas no la lee ni la escribe. La empresa se guarda en `target_tenant_id` porque la fila no es de ella.
- El aviso de las pantallas (`POST /api/v1/public/client-errors`) es público, porque también puede fallar la página de ingreso: 20 por minuto por persona, 100 errores nuevos por hora, y la empresa la decide el servidor, no el navegador.
- Guardar un error nunca cambia la respuesta: si falla, queda una línea en el registro.

## Avisos por correo

**Apagados** hasta que se escriba al menos un correo (máximo 5) en «Avisos por correo». Un mismo error avisa una vez por hora (se puede cambiar, de 5 a 1440 minutos); uno resuelto que vuelve avisa al momento. Tope: 20 avisos por hora.

## Qué ve la persona

«Esta pantalla falló», con «Reintentar» y «Recargar la página», sin perder el menú. Si la causa es que se publicó una versión con la pestaña abierta, dice «Hay una versión nueva» y pide recargar; eso no se guarda como error.

## Archivos y despliegue

- API: `PlatformErrors.php`, `PlatformErrorController.php`, `PlatformErrorMail.php`, `bootstrap/app.php`, `PlatformIntents.php` (el asistente de la consola también los cuenta).
- Web: `PlatformErrorsView.tsx`, `ScreenError.tsx`, `ErrorReporter.tsx`, `client-errors.ts`, los `error.tsx` y `global-error.tsx`.
- Migración `2026_12_26_000200_platform_errors` (solo añade). `PLATFORM_ERRORS=false` en el `.env` apaga el registro.
- Pruebas: `PlatformErrorsTest`.
