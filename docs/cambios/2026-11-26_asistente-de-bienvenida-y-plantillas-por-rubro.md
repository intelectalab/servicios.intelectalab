# Asistente de puesta en marcha (/bienvenida) y plantillas de catálogo por rubro

Fecha: 2026-11-26.

## 1. Qué se pidió

Completar el primer bloque del hito de **Puesta en marcha y portal** del kit v1.5 (meta 04/12):
1. **Asistente de puesta en marcha (HU-P-SEC-11, pantalla `/bienvenida`)**: una guía paso a paso para que el administrador de una empresa nueva configure su sistema al ingresar por primera vez (datos de la empresa, sedes, usuarios, catálogo, series de comprobantes, cuentas bancarias y resumen).
2. **Plantillas de servicios por rubro (HU-ONB-TEMPLATES)**: que la empresa no empiece con el catálogo vacío, pudiendo seleccionar su rubro (Mantenimiento, Desarrollo de software/TI, Consultoría, Seguridad, Limpieza) e importar servicios recomendados con un solo clic, editando previamente los precios sugeridos.
3. Cada paso se puede saltar y retomar después, y el sistema recuerda en cuál se quedó.
4. Solo lo ve quien puede editar la configuración (`tenant.manage`).

---

## 2. Qué se construyó

### 2.1. Backend (API Laravel)

- **Controlador nuevo:** `App\Modules\Core\Http\Controllers\OnboardingController`
  - `GET /api/v1/onboarding/status`: devuelve el estado actual del asistente (`completed`, `current_step`, `completed_steps`, `industry`, `completed_at`, `dismissed`), datos fiscales de la empresa y estadísticas en tiempo real (cantidad de sedes, usuarios activos, servicios registrados, cuentas bancarias y series configuradas).
  - `PUT /api/v1/onboarding/progress`: actualiza el paso actual, pasos completados, rubro elegido o marca la finalización (`completed: true`), persistiendo en la columna JSON `tenants.configuration['onboarding']` y registrando auditoría en `audit_logs` (`tenant.onboarding.progress`).
  - `GET /api/v1/onboarding/templates`: catálogo maestro de 5 rubros con servicios sugeridos:
    1. **Mantenimiento y soporte técnico** (`MAN-PREV`, `MAN-CORR`, `MAN-DIAG`, `MAN-EMER`, `MAN-CALI`).
    2. **Desarrollo de software y TI** (`DEV-HORA`, `DEV-ARCH`, `DEV-BOLSA`, `DEV-QA`, `DEV-DEVOPS`).
    3. **Consultoría y servicios profesionales** (`CON-DIAG`, `CON-ASES`, `CON-CAPA`, `CON-IMPL`, `CON-HORA`).
    4. **Seguridad física y electrónica** (`SEG-CCTV`, `SEG-MONI`, `SEG-MANT`, `SEG-ACCES`, `SEG-AUDIT`).
    5. **Limpieza y servicios generales** (`LIM-INTE`, `LIM-DESI`, `LIM-VIDR`, `LIM-POST`, `LIM-JARD`).
  - `POST /api/v1/onboarding/templates/apply`: importa los servicios seleccionados al catálogo del tenant. Si la categoría no existe la crea; genera precios vigentes en `service_prices` con fecha del día; si el servicio es recurrente registra la frecuencia en `service_recurring_configs`; y si el código ya existía en la empresa genera automáticamente un sufijo correlativo (ej. `MAN-PREV-2`) evitando fallos de unicidad.

- **Rutas registradas en `apps/api/routes/api.php`:**
  - Protegidas con middleware de sesión y permiso `permission:tenant.manage`.

---

### 2.2. Frontend (Next.js / TypeScript)

- **Ruta nueva:** `/bienvenida` (`apps/web/src/app/(dashboard)/bienvenida/page.tsx`).
- **Componente asistente:** `apps/web/src/components/dashboard/onboarding/OnboardingWizard.tsx`
  - Stepper superior con indicadores de estado (activo, completado con check, pendiente) y navegación interactiva entre pasos completados.
  - **Paso 1: Empresa y marca:** visualización de razón social y RUC fiscales; edición del nombre comercial visible y verificación de moneda (PEN).
  - **Paso 2: Sedes:** listado de sedes existentes y formulario rápido para crear sedes adicionales (ej.: Sede Principal, Almacén).
  - **Paso 3: Usuarios:** contador de miembros activos y acceso para invitar al equipo comercial, operativo o administrativo.
  - **Paso 4: Catálogo por rubro:** tarjetas visuales con íconos Lucide para los 5 rubros; tabla de servicios sugeridos con casillas de verificación, badges de modalidad (Recurrente, Por evento, Único), unidad y campos de precio editable antes de importar; botón de importación directa con feedback visual.
  - **Paso 5: Facturación y series:** configuración de series iniciales para Facturas (F001) y Boletas (B001); explicación y enlace a OSE Nubefact.
  - **Paso 6: Cuentas bancarias:** listado de cuentas y formulario para dar de alta cuentas corrientes / ahorros en bancos peruanos (BCP, BBVA, Interbank, etc.) con moneda y número.
  - **Paso 7: Resumen y puesta en marcha:** tarjetas de resumen de todos los componentes configurados; enlaces a plantillas Excel de importación masiva de clientes y catálogo; y botón principal «Finalizar y comenzar a operar» que redirige al Dashboard.
  - Cada paso incluye el botón «Omitir este paso por ahora», «Guardar y continuar» y «Volver».

- **Integración con la plataforma:**
  - En `AppShell.tsx`: ítem de menú «Puesta en marcha» bajo la sección **Administración** con ícono `Sparkles` para usuarios con `tenant.manage`.
  - En `DashboardView.tsx`: banner informativo prominente cuando la empresa tiene la puesta en marcha pendiente o en progreso, mostrando el paso actual (`Paso X de 7`) y el botón «Continuar asistente».

---

## 3. Pruebas y verificación

- **Pruebas automáticas de API:**
  - Nueva suite `apps/api/tests/Feature/OnboardingTest.php`:
    - `requires tenant manage permission to access onboarding` (403 para usuarios sin permiso).
    - `admin can get onboarding status and defaults` (lectura correcta y valores por defecto).
    - `admin can update onboarding progress and complete` (guardado de pasos y fecha de finalización).
    - `admin can fetch industry templates` (5 rubros con servicios estructurados).
    - `admin can apply industry templates to service catalog` (creación de categorías, servicios, precios y manejo de colisión de códigos).
  - Resultado: **5 pruebas pasadas (85 aserciones)** en 0.92s.
  - Suites existentes (`PlatformTenantsTest`, `TenantLoginPageTest`, `BrandingTest`, `TenantPlanTest`): **100 % pasando (24 pruebas, 359 aserciones)**.

- **Compilación Frontend:**
  - `cd apps/web; npx tsc --noEmit` completado con **0 errores** de tipos.
