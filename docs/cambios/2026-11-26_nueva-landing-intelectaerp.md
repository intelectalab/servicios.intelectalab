# Nueva landing page comercial oficial de IntelectaERP (Fidelidad 1:1, Modo Oscuro, Editor de Bloques y Micro-animaciones)

Fecha: 2026-11-26.

## 1. Qué se pidió

1. **Corrección de Íconos:** Resolver la ausencia de visualización de íconos Material Symbols en botones y componentes flotantes (Libro de Reclamaciones, Chat, etc.).
2. **Micro-animaciones y Dinamismo:** Incorporar movimiento sutil, sobrio y ejecutivo para evitar que la página se sienta estática o artificial.
3. **Editor de Bloques para Superadmin:** Habilitar el panel de edición y reordenamiento de bloques (`#edit-fab` y `#drawer`) presente en el prototipo, accesible para superadministradores y desde el panel ERP (`Administración → Personalizar Landing`).
4. **Modo Claro / Modo Oscuro:** Implementar conmutador de tema visual (Light/Dark) con persistencia y tokens completos de diseño.

## 2. Qué se cambió

### 2.1. Corrección Definitiva de Íconos (`Material Symbols Outlined`)
- En `apps/web/src/app/layout.tsx`: se incorporaron enlaces `<link rel="preconnect">` y carga de alta prioridad de la fuente Google Fonts `Material Symbols Outlined` directamente en el `<head>`.
- En `apps/web/src/app/(marketing)/landing.css`:
  - Se eliminó la regla bloqueante `html:not(.ms-ok) .ms { color: transparent !important; }` que ocultaba los íconos si fallaba o tardaba la verificación.
  - Se estandarizó la clase `.ms` con alineación vertical media y tipografía de respaldo.
  - La clase `ms-ok` se inyecta de forma síncrona en el arranque tanto en SSR como en cliente.

### 2.2. Modo Claro y Oscuro con Botón en Cabecera
- Se levantó la restricción en `THEME_BOOT` de `layout.tsx` que excluía la ruta pública `/`.
- En la cabecera sticky (`header.top`), junto al selector de idiomas (ES/EN), se agregó el botón `#theme-toggle` con ícono reactivo (`dark_mode` / `light_mode`).
- Al hacer clic, conmuta `document.documentElement.dataset.theme`, persiste la elección en `localStorage` y actualiza inmediatamente todas las variables de superficie, fondo, texto y bordes.

### 2.3. Editor de Bloques para Administradores (`#edit-fab` y `#drawer`)
- Se implementó el drawer lateral del prototipo con lista completa de las 16 secciones reordenables.
- Funcionalidades activas:
  - Arrastrar y soltar (drag & drop) para cambiar el orden de los bloques en vivo.
  - Botones subir (`arrow_upward`) y bajar (`arrow_downward`).
  - Ojo de visibilidad (`visibility` / `visibility_off`) para ocultar o mostrar bloques individuales.
  - Al hacer clic en el nombre de un bloque, la página se desplaza suavemente hacia él y parpadea con un halo azul (`.flash`).
  - Botón «Restablecer» para devolver la página a su configuración inicial.
  - Persistencia del orden y visibilidad en `localStorage` bajo la clave `ie-blocks-v1`.
- Activación y acceso:
  - Se activa si el usuario es superadmin/admin en el ERP, si la URL incluye `?edit=1` o el hash `#editar`.
  - En la barra lateral del ERP (`apps/web/src/components/layout/AppShell.tsx`), bajo la sección **Administración**, se añadió el acceso directo **«Personalizar Landing»** hacia `/?edit=1#editar`.

### 2.4. Movimiento Sutil y Micro-interacciones
- **Panel ERP Hero (`.dash`):** Animación de flotación suave en bucle continuo (`floatDash 7s ease-in-out infinite`) con pausa y elevación refinada al pasar el cursor.
- **Toast de SUNAT (`.toast`):** Entrada animada con deslizamiento suave y desvanecimiento (`toastSlideIn`).
- **Gráfico de Barras SVG:** Crecimiento vertical animado (`barRise`).
- **Tarjetas y Módulos (`.mod`, `.sector`, `.plan`, `.testi`):** Micro-elevación al hover (`translateY(-4px)` a `-8px`) con sombra difusa ejecutiva.
- **Indicadores en vivo:** Efecto de pulso en bucle (`pulseDot`) en el indicador de sistemas operativos y estado de servicio.
- **Botones:** Micro-transiciones de presión y elevación interactiva.

## 3. Cómo se probó

- **TypeScript:** `npx tsc --noEmit` completado con **0 errores**.
- **Servidor Web:** Petición HTTP a `http://localhost:3000/` respondiendo **200 OK** con etiquetas de fuentes precargadas, botón de cambio de tema, drawer de bloques y animaciones CSS activas.
