# «Quitar plan» en la consola y barra del portal de clientes

Fecha: 2026-12-26.

## Quitar plan

- Botón **Quitar plan** en la ficha de la empresa (consola → Tenants / Empresas → Suscripción). Pide el motivo.
- La empresa queda sin suscripción, como una empresa piloto: sin vencimiento, sin límites y sin cobro. Conserva sus datos y los módulos que tenía encendidos.
- La suscripción anterior no se borra: sale como «Quitada» en el historial. En la auditoría queda quién lo hizo, cuándo, el plan que tenía y el motivo.
- Para volver a cobrarle, se le asigna un plan desde la misma ficha.
- API: `DELETE /api/v1/superadmin/tenants/{id}/plan` (`PlatformTenantController::removePlan`), con la sesión del superadmin que exige la base.

## Barra del portal de clientes

- El menú de arriba salía con letras blancas sobre fondo claro en las empresas sin marca propia. El rediseño del 24/12 cambió su color de degradado a sólido, y la barra (`PortalShell.tsx`) seguía pidiendo un degradado. El mismo fallo venía en el zip.
- La pestaña activa ya se lee en modo oscuro.
