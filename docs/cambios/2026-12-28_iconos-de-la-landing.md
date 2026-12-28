# Íconos de la landing (28/12/2026)

En «Modificar Landing», los botones para mover y ocultar una sección salían como `drag_indicator`, `arrow_upward` o `visibility_off`. Son los nombres de los íconos: se ven cuando su fuente no ha cargado.

**Causa:** la fuente venía de Google y pesa 4 MB. Con una conexión lenta, o si la red bloquea a Google, se veían los nombres. Pasaba también en la landing y el blog.

**Arreglo:** `apps/web/public/fonts/iconos-landing.woff2` trae solo los 55 íconos que se usan (15 KB) y se sirve desde el sistema. El navegador ya no llama a Google.

**Al agregar un ícono nuevo**, en una pantalla o en la lista de `LandingContent::ICONS`, hay que volver a generar la fuente desde `apps/web`:

```bash
node scripts/iconos-landing.mjs
```
