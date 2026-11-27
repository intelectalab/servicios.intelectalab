# Lotes de pago masivo a proveedores (Telecrédito BCP, BBVA y CSV) con segregación de funciones

**Fecha:** 2026-11-26  
**Historias de usuario:** `HU-TRE-DOM-PAYMENT-BATCH`, `HU-P-TRE-03`, `HU-TRE-BATCH-FILE` (Kit v1.5 · D-40 y D-46)  
**Alcance:** Base de datos PostgreSQL, Backend API (`apps/api`) y Frontend Web (`apps/web`)

---

## 1. Resumen de la funcionalidad

Permite agrupar múltiples cuentas por pagar pendientes (`payables`), incluso de distintos proveedores, en un único **Lote de pago masivo bancario**, descargar el archivo plano para procesarlo en la banca por internet corporativa y conciliar/liquidar masivamente el lote.

### Aspectos clave:
1. **Flujo y estados del lote (`payment_batches`):**
   - `DRAFT` (Borrador): Selección de facturas, cuenta de cargo bancaria, fecha y formato bancario. Se calculan totales y se copian los datos bancarios de los proveedores en los ítems (`payment_batch_items`).
   - `SUBMITTED` (Por aprobar): El preparador envía el lote a revisión.
   - `APPROVED` (Aprobado): Aprobado por un usuario con permiso de aprobación.
   - `SENT` (Archivo descargado): Al descargar el archivo bancario, el lote queda registrado para seguimiento.
   - `CONFIRMED` (Confirmado y pagado): Al conciliarse con el extracto o confirmarse en tesorería, liquida masivamente todas las facturas, reduce el saldo bancario, crea los `supplier_payments` y genera el asiento contable correspondiente.
   - `REJECTED` (Rechazado con motivo) / `CANCELLED` (Anulado).

2. **Segregación de funciones obligatoria (D-40):**
   - Blindaje a nivel de base de datos (`CONSTRAINT payment_batches_segregation_check CHECK (approved_by IS NULL OR approved_by <> created_by)`) y validación estricta en el controlador: **quien arma o crea el lote no puede ser quien lo aprueba**.

3. **Formatos bancarios oficiales del Perú (D-46):**
   - **Telecrédito BCP (`.txt`):** Formato estándar de pagos a proveedores del BCP con cabecera (Tipo C: cantidad de abonos, fecha YYYYMMDD, tipo de cuenta, moneda `0001`/`1001`, cuenta de cargo y total) y detalle (Tipo D: abono a cuenta corriente/ahorros BCP o interbancaria CCI de 20 dígitos, RUC/documento, nombre del proveedor y monto).
   - **BBVA Net Cash (`.txt`):** Formato estándar de pagos masivos de BBVA con cabecera (cuenta cargo, moneda, fecha, registros e importe) y detalle (tipo abono `P` propia o `I` interbancario, cuenta/CCI y comprobante).
   - **Genérico / Excel (`.csv`):** Archivo delimitado por comas con BOM UTF-8 para apertura directa en Excel con todas las columnas de control.

4. **Interfaz de usuario ([Payables.tsx](file:///c:/ARCHIVOS/Proyecto Nuevo/erp-saas/apps/web/src/components/dashboard/purchasing/Payables.tsx)):**
   - Pestañas en la cabecera: **Cuentas por pagar**, **Lotes de pago bancarios** y **Pagos a proveedores**.
   - Barra de selección masiva: al marcar facturas (incluso de múltiples proveedores), habilita el botón **«Crear lote de pago»** (`Layers`).
   - Pantalla y modales dedicados ([PaymentBatchModals.tsx](file:///c:/ARCHIVOS/Proyecto Nuevo/erp-saas/apps/web/src/components/dashboard/purchasing/PaymentBatchModals.tsx) y [PaymentBatchesList.tsx](file:///c:/ARCHIVOS/Proyecto Nuevo/erp-saas/apps/web/src/components/dashboard/purchasing/PaymentBatchesList.tsx)) para ver detalles, enviar a aprobación, aprobar, rechazar, descargar archivo plano y confirmar pago masivo.

---

## 2. Archivos modificados y creados

- **Base de datos:**
  - `apps/api/database/migrations/2026_11_26_000100_payment_batches.php` *(creado)*: Tablas `payment_batches`, `payment_batch_items`, permisos `payment_batches.*` y restricciones de segregación.
- **Backend API:**
  - `apps/api/app/Modules/Purchasing/Models/PaymentBatch.php` *(creado)*: Modelo Eloquent del lote.
  - `apps/api/app/Modules/Purchasing/Models/PaymentBatchItem.php` *(creado)*: Modelo de cada factura en el lote.
  - `apps/api/app/Modules/Purchasing/Support/PaymentBatchFileGenerator.php` *(creado)*: Generador de archivos BCP, BBVA y CSV.
  - `apps/api/app/Modules/Purchasing/Http/Controllers/PaymentBatchController.php` *(creado)*: Endpoints de CRUD, envío, aprobación, descarga y confirmación masiva.
  - `apps/api/routes/api.php` *(modificado)*: Rutas bajo middleware de permisos.
  - `apps/api/tests/Feature/PaymentBatchTest.php` *(creado)*: Pruebas automatizadas de flujo completo.
- **Frontend Web:**
  - `apps/web/src/types/purchasing.ts` *(modificado)*: Tipos `PaymentBatch`, `PaymentBatchItem`, `PaymentBatchStatus`, `PaymentBatchFormat`.
  - `apps/web/src/lib/purchasing.ts` *(modificado)*: Constantes de estados y formatos bancarios.
  - `apps/web/src/components/dashboard/purchasing/PaymentBatchModals.tsx` *(creado)*: Modal de creación de lote y modal de detalle/acciones.
  - `apps/web/src/components/dashboard/purchasing/PaymentBatchesList.tsx` *(creado)*: Listado con filtros, búsqueda y paginación.
  - `apps/web/src/components/dashboard/purchasing/Payables.tsx` *(modificado)*: Integración de pestañas y botón de creación de lote.

---

## 3. Pruebas y verificación

- **Pruebas de backend:**
  - `php artisan test tests/Feature/PaymentBatchTest.php`: **3 pruebas pasadas (30 aserciones)**.
  - `php artisan test tests/Feature/PurchasingTest.php`: **7 pruebas pasadas (349 aserciones)**.
- **Frontend:**
  - `npx tsc --noEmit`: **0 errores de compilación**.
