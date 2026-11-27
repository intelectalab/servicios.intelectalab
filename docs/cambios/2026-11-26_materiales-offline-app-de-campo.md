# Consumo de repuestos e insumos sin señal en la App del técnico (/campo · HU-INV-FIELD)

Fecha: 2026-11-26.

## 1. Qué se pidió

Habilitar el consumo de materiales y repuestos desde la aplicación móvil de campo (`/campo` · `HU-INV-FIELD`, Fase 4 del kit v1.5):
1. El técnico de campo debe poder registrar materiales y repuestos utilizados durante la ejecución de una Orden de Trabajo (OT).
2. Los materiales deben descontarse del almacén móvil asignado al técnico (camioneta o maletín con `kind = 'MOBILE'` y `custodian_id = user->id`).
3. El técnico puede registrar materiales aún sin tener señal de internet / conexión (modo offline): los consumos quedan guardados localmente en la cola de IndexedDB del dispositivo con la etiqueta `en teléfono`.
4. Al recuperar la conexión, la sincronización en lote (`syncQueue`) envía los consumos a la API de forma idempotente con su `Idempotency-Key`, descontando el stock del kárdex y generando el costo directo aprobado en la orden de trabajo (`cost_entries` en categoría `Materiales`).
5. Debe incluir soporte para búsqueda rápida por código/nombre y lector de código de barras.

## 2. Qué se cambió

### 2.1. Backend (API)

- **`FieldController.php` (`GET /api/v1/field/route`):**
  - Si el módulo `INVENTARIO` está activo en la empresa:
    - Retorna `mobile_warehouse`: el almacén móvil asignado al técnico consultado (`kind = 'MOBILE'` y custodio el usuario).
    - Retorna `stock_items`: catálogo de artículos con stock disponible en su vehículo, unidades de medida y códigos de barra, para que queden cacheados en el teléfono del técnico (`saveRoute`).
    - En cada orden de trabajo de la ruta, retorna `materials`: el listado de materiales ya consumidos en la orden.
- **`WorkOrderController.php` (`POST /api/v1/work-orders/{workOrder}/materials`):**
  - Nuevo endpoint bajo permiso `work_orders.manage`.
  - Valida que la OT esté abierta (no cancelada ni completada).
  - Valida stock disponible con bloqueo pesimista en PostgreSQL.
  - Registra el movimiento de consumo en `inv_movements` (`type = 'CONSUMPTION'`).
  - Genera automáticamente la entrada de costo en `cost_entries` con estado `APPROVED` y vinculada a `inventory_movement_id` (RN-INV-05).
  - Registra el asiento contable (`InventoryPosting`) y la auditoría (`AuditLogger`).
- **`routes/api.php`:**
  - Registrada la ruta `POST /work-orders/{workOrder}/materials`.

### 2.2. Frontend (Web & PWA de Campo)

- **`apps/web/src/types/operations.ts`:**
  - Definidas interfaces `FieldMaterial` y `FieldStockItem`.
  - Agregado `materials?: FieldMaterial[]` a `FieldOrder`.
  - Agregado `mobile_warehouse` y `stock_items` a `FieldRoute`.
- **`apps/web/src/lib/field-queue.ts`:**
  - Agregado tipo de operación `"material"` a `FieldOpKind`.
  - Agregados campos `warehouseId?: string; quantity?: number;` a la interfaz `FieldOp`.
  - En `send(op)`: maneja el envío de operaciones tipo `material` llamando a `POST /v1/work-orders/{op.workOrderId}/materials` con cabecera `Idempotency-Key`.
- **`apps/web/src/components/dashboard/operations/FieldApp.tsx`:**
  - Añadido `DONE_TEXT.material = "Material registrado"`.
  - En `VisitCard`:
    - Muestra la tarjeta/sección con los repuestos y materiales utilizados (servidor y pendientes offline).
    - Para los ítems guardados en el teléfono sin señal, muestra la etiqueta destacada `en teléfono` con botón para descartar de la cola antes de enviar.
    - Añadido botón «Repuesto» en la barra de acciones de la visita en progreso.
  - Nuevo modal `FieldMaterialModal`:
    - Muestra el almacén móvil de origen.
    - Entrada con soporte para lector de código de barras.
    - Selector/buscador reactivo de artículos disponibles en el vehículo.
    - Campo de cantidad con validación numérica y unidad SUNAT.
    - Campo de motivo / nota de aplicación.
    - Guarda en IndexedDB de inmediato si el dispositivo está sin señal (`offline`).

## 3. Pruebas realizadas

- **Pruebas automáticas (`OperationsFieldTest.php`):**
  - Verificada la inclusión de `mobile_warehouse` y `stock_items` en la ruta `/field/route`.
  - Verificado el registro de consumo de repuestos desde el almacén móvil.
  - Verificado el descuento de saldo en `inv_stock`.
  - Verificada la creación del registro aprobado en `cost_entries`.
  - Verificado el rechazo ante stock insuficiente y ante órdenes completadas/cerradas.
  - Resultado: **3/3 pruebas pasando (120 comprobaciones exitosas)**.
- **Pruebas de suite de inventario (`InventoryTest.php`):**
  - 4/4 pruebas pasando (144 comprobaciones).
- **Compilación TypeScript (`apps/web`):**
  - `npx tsc --noEmit` completado con 0 errores.
