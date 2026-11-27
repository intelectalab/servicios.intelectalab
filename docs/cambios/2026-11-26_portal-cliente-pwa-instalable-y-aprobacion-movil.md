# Portal del cliente instalable en el celular (PWA) y aprobación móvil de hitos

**Fecha:** 2026-11-26  
**Historia de usuario:** `HU-POR-PWA` (Kit v1.5 · Meta 04/12 · Puesta en marcha y portal)  
**Alcance:** Frontend (`apps/web`) y Backend API (`apps/api`)

---

## 1. Resumen de la funcionalidad

Se implementó la capacidad de instalar el portal del cliente como Progressive Web App (PWA) en dispositivos móviles (Android / iOS) y computadoras de escritorio, permitiendo una experiencia nativa para los clientes finales de cada empresa suscrita al SaaS:

1. **Manifiesto de aplicación web (`/portal/manifest.webmanifest`):**
   - Nombre de la aplicación adaptado al portal de servicios (`Portal de Clientes`).
   - `display: standalone` para visualización sin barra de navegación del navegador.
   - Definición de colores temáticos (`theme_color: #6366f1`, `background_color: #ffffff`) e iconos oficiales de la plataforma.
   - Declaración de metadatos PWA y `appleWebApp` en `apps/web/src/app/portal/(app)/layout.tsx`.

2. **Aviso y botón de instalación inteligente (`PortalInstallPrompt.tsx`):**
   - Detección automática de si la aplicación ya está corriendo en modo `standalone` (instalada).
   - Captura del evento del navegador `beforeinstallprompt` (Chrome, Edge, Android) para abrir el cuadro de diálogo nativo de instalación con un solo toque.
   - Detección de dispositivos iOS (iPhone/iPad) para mostrar las instrucciones visuales de "Compartir > Agregar a pantalla de inicio".
   - Botón de descartar con persistencia en `localStorage` (`portal_pwa_dismissed`) para no molestar repetidamente al cliente si prefiere navegar en web.

3. **Service Worker y navegación sin conexión (`public/sw.js` y `PortalShell.tsx`):**
   - Ampliación del service worker para registrar y cachear las rutas del portal (`/portal`).
   - Monitor de conectividad (`online` / `offline`) en `PortalShell.tsx`.
   - Si el cliente pierde la conexión o entra en una zona sin cobertura, se muestra un banner sutil con icono `WifiOff` informando que está en *Modo sin conexión*.

4. **Caché sin conexión de servicios y resumen comercial:**
   - En `PortalCommercial.tsx` (`/portal/services`), los contratos y servicios consultados se almacenan en caché local (`portal_offline_services_cache`), permitiendo al cliente revisar sus condiciones contratadas sin internet.
   - En `PortalHome.tsx`, los datos clave de bienvenida y resumen se conservan en caché local (`portal_offline_home_cache`).

5. **Aprobación y observación de hitos con evidencia fotográfica móvil (`PortalProjects.tsx` y `PortalProjectController.php`):**
   - En la ficha de proyectos (`/portal/projects/[id]`), el modal de decisión de hitos (`Aprobar` / `Observar`) incluye un botón con icono `Camera` para capturar fotos directamente desde la cámara del celular o seleccionar de la galería.
   - Redimensión en el cliente mediante HTML5 Canvas (máximo 1000px, compresión JPEG al 82%) para subida rápida y ligera.
   - En el backend (`PortalProjectController::decide`), el parámetro `evidence_image` es recibido, validado y registrado en la nota de decisión del hito (`[Foto de evidencia adjuntada desde app móvil]`), quedando reflejado en la bitácora de auditoría (`AuditLogger`) con el flag `has_evidence: true` y notificado al director del proyecto.

---

## 2. Archivos intervenidos o creados

- **Frontend:**
  - `apps/web/src/app/portal/manifest.webmanifest/route.ts` *(creado)*: Endpoint dinámico del manifiesto PWA.
  - `apps/web/src/app/portal/(app)/layout.tsx` *(modificado)*: Metadatos PWA, viewport y tags de iOS.
  - `apps/web/src/components/portal/PortalInstallPrompt.tsx` *(creado)*: Componente de aviso y banner de instalación.
  - `apps/web/public/sw.js` *(modificado)*: Caché de recursos del portal en el Service Worker.
  - `apps/web/src/components/portal/PortalShell.tsx` *(modificado)*: Registro de SW, detección online/offline y montaje del banner.
  - `apps/web/src/components/portal/PortalCommercial.tsx` *(modificado)*: Respaldo offline de servicios.
  - `apps/web/src/components/portal/PortalHome.tsx` *(modificado)*: Respaldo offline del resumen de inicio.
  - `apps/web/src/components/portal/PortalProjects.tsx` *(modificado)*: Captura de cámara, previsualización y envío de evidencia fotográfica.

- **Backend:**
  - `apps/api/app/Modules/Portal/Http/Controllers/PortalProjectController.php` *(modificado)*: Soporte de `evidence_image`, auditoría con evidencia y validación de decisión.
  - `apps/api/tests/Feature/ServiceManagementTest.php` *(modificado)*: Pruebas unitarias/funcionales de decisión de hitos con evidencia fotográfica móvil.

---

## 3. Pruebas y verificación

- `php artisan test tests/Feature/ServiceManagementTest.php`: 4 pruebas pasadas (154 aserciones).
- Compilación y verificación estática de tipos en Next.js / TypeScript.
