# Inventario y almacén

Fecha: 2026-11-23 / 24.

## 1. Qué se pidió

Punto del cronograma prometido en la revisión: inventario y almacén del kit v1.5 (D-42, RN-INV-01…08, pantallas P-INV-01…05; meta 03/12). El prototipo no trae nada de inventario: las pantallas salen del kit, con el estilo de las demás.

Decisiones de la usuaria (propuesta aprobada el 2026-11-23, «Sí, empieza»):

1. **Costeo (D-47):** promedio ponderado por almacén, como propone el kit. Si jefatura decide otro método, se cambia en una sola pieza (`apply_inv_movement`).
2. **Asientos:** sí, como en Activos fijos, todos en `InventoryPosting` (si se decide D-43, ahí se cambia el asiento por el hecho contable).
3. **Planes:** módulo nuevo `INVENTARIO` en Profesional y Enterprise.
4. **El costo del material usado en una OT o proyecto queda aprobado de inmediato** (el stock ya salió). Los costos que se registran a mano siguen pidiendo aprobación.

Para después: registrar materiales sin señal desde la app del técnico (HU-INV-FIELD, fase 4 del kit) y las reservas de stock.

## 2. Qué se cambió

### 2.1. Base (migración `2026_11_23_000100_inventory`)

- **Tablas nuevas** (todas aisladas por empresa con RLS):

  | Tabla | Para qué |
  |---|---|
  | `inv_items` | Artículos: material, repuesto, consumible o herramienta, con unidad (SUNAT), mínimo, cantidad a reponer, costo de referencia, cuenta 25 y código de barras |
  | `inv_warehouses` | Almacenes: principal, de sede (exige sede) o móvil del técnico (exige custodio) |
  | `inv_stock` | Saldo por artículo y almacén con su costo promedio |
  | `inv_movements` | Kárdex: cada entrada o salida con el saldo y el promedio resultantes |
  | `inv_transfers`, `inv_transfer_lines` | Traslados entre almacenes |
  | `inv_counts`, `inv_count_lines` | Tomas de inventario |
  | `inv_reorder_notices` | Un aviso de reposición por artículo, almacén y día |

- **Columnas nuevas:** `purchase_order_items.item_id`, `warehouse_id`, `received_qty`; `cost_entries.inventory_movement_id` (única).
- **Lo que garantiza la base:**
  - **El stock nunca es negativo (RN-INV-01).** Una salida mayor al disponible se rechaza con `INSUFFICIENT_STOCK`, aunque dos personas descuenten a la vez: cada movimiento bloquea la fila del saldo.
  - **Promedio ponderado (RN-INV-02):** lo calcula la base al registrar el movimiento. La salida se valoriza al promedio vigente.
  - **El saldo solo lo mueve el kárdex (RN-INV-03).** La app no puede escribir en `inv_stock` (lo hace una función del dueño de las tablas) ni editar o borrar movimientos: un error se corrige con un movimiento inverso.
  - Cada tipo de movimiento con su documento: el consumo con su OT o proyecto, la devolución con su consumo, el traslado con su traslado, el ingreso con su línea de la orden de compra y el ajuste con su motivo (o su toma).
  - Una devolución no pasa lo consumido y vuelve al mismo almacén, al costo con que salió.
  - Traslado: no va al mismo almacén; despachado ya no cambia sus cantidades; recibido o anulado ya no cambia; anular exige motivo.
  - Toma: una sola abierta por almacén; lo del sistema queda congelado al iniciar el conteo; lo contado solo cambia en conteo; **aprueba una persona distinta de quien la creó (RN-INV-07)**; aprobada o anulada ya no cambia.
  - La línea de la orden de compra solo cambia en borrador; al recibir solo sube lo recibido, sin pasar lo pedido.
- **Plan de cuentas:** 25 Materiales auxiliares, suministros y repuestos (2511, 2521, 2531). Origen de asiento nuevo `INVENTORY` («Inventario»).
- **Permisos** `inventory.*`, según la matriz del kit:

  | Rol | Permisos |
  |---|---|
  | Gerencia | ve, aprueba tomas y exporta (toda la empresa) |
  | Operaciones | ve, registra, gestiona y aprueba (su sede) |
  | Técnico | ve y registra (su almacén móvil) |
  | Finanzas | ve y exporta |

  El Administrador tiene todo. Lo «propio» es el almacén que la persona custodia o creó. Registrar (`create`) es mover stock: saldos iniciales, consumos, devoluciones, ajustes, traslados y tomas. Crear o editar artículos y almacenes, despachar y recibir es `manage`, para que el técnico no cree artículos.

### 2.2. Cómo funciona

- **Entradas:** saldo inicial (sin asiento: ya está en los libros), ajuste de entrada con motivo, ingreso desde la orden de compra (RN-INV-04) y entrada de un traslado.
- **Salidas:** consumo en una OT o proyecto, ajuste de salida con motivo y salida de un traslado.
- **Consumo (RN-INV-05):** descuenta del almacén (el técnico usa su almacén móvil) y crea el costo directo de la OT o del proyecto, aprobado, al costo promedio. La devolución baja ese costo en lo devuelto; devuelto todo, el costo queda rechazado con el motivo «Material devuelto al almacén».
- **Traslado (RN-INV-06):** Borrador → En tránsito (sale del origen) → Recibido (entra al destino). Si llega menos, se pide el motivo y la diferencia sale como ajuste en el destino, con su asiento. Despacha quien alcanza el almacén de origen y recibe quien alcanza el de destino.
- **Toma (RN-INV-07):** Borrador → En conteo → Por aprobar → Aprobada. Se puede devolver a conteo, y anular en borrador o en conteo. Al aprobar, cada diferencia (contado − sistema congelado) queda como ajuste, con un solo asiento por toma.
- **Reposición (RN-INV-08):** la tarea `inventory:reorder` (cada día a las 07:30, Lima) avisa los artículos con stock igual o menor a su mínimo, una vez por artículo, almacén y día, a quienes gestionan ese almacén. El mínimo vale para los almacenes principal y de sede: el móvil se repone con traslados.
- **Asientos (`InventoryPosting`):**

  | Movimiento | Asiento |
  |---|---|
  | Compra | El comprobante del proveedor en la cuenta 25 (D 25xx · H 4212). La recepción no deja asiento, para no contarla dos veces |
  | Consumo | D 6563 Suministros y repuestos · H 25xx |
  | Devolución | D 25xx · H 6563 |
  | Ajuste | Faltante: D 6563 · H 25xx. Sobrante: D 25xx · H 6563 |
  | Saldo inicial y traslados | Sin asiento |

### 2.3. Orden de compra (Compras)

- Cada línea puede llevar un **artículo y el almacén donde entra**. Esa línea va a la cuenta 25 del artículo (la API lo exige).
- Al **recibir**, se indica la cantidad que llegó de cada artículo, que entra a su almacén al costo de la orden (en soles al tipo de cambio del día si es en dólares). Si todas las líneas son de artículos, el porcentaje recibido se calcula solo, por valor; si hay líneas de servicios, se pide el porcentaje como siempre.
- Las órdenes sin artículos funcionan igual que antes.
- Compras ahora acepta cuentas 25 en la orden y en el comprobante del proveedor (antes: gasto o 33).

### 2.4. API

| Ruta | Para qué |
|---|---|
| `GET/POST /inventory/items`, `GET/PATCH /inventory/items/{id}` | Artículos con stock, valor y costo promedio en los almacenes que la persona alcanza |
| `GET /inventory/items/options` | Listas de los formularios |
| `GET /inventory/items/template`, `POST /inventory/items/import` | Plantilla Excel e importación (con saldo inicial opcional) |
| `GET/POST /inventory/warehouses`, `GET/PATCH /inventory/warehouses/{id}`, `GET /inventory/warehouses/options` | Almacenes |
| `GET /inventory/stock` | Stock por artículo y almacén con alerta de mínimo |
| `GET/POST /inventory/movements` | Kárdex valorizado; registrar saldo inicial, ajuste, consumo o devolución |
| `GET /inventory/valuation` | Valorización a una fecha, por almacén y por tipo |
| `GET /inventory/materials` | Materiales de una OT o un proyecto |
| `GET/POST /inventory/transfers`, `GET/PATCH /inventory/transfers/{id}`, `POST …/transitions`, `POST …/receive` | Traslados |
| `GET/POST /inventory/counts`, `GET /inventory/counts/{id}`, `PUT …/lines`, `POST …/transitions` | Tomas |

Todas exigen el módulo `INVENTARIO`. Los listados exportan con `inventory.export`; las altas son idempotentes y las ediciones llevan la versión del registro.

### 2.5. Pantallas (grupo «Inventario» en el menú)

| Pantalla | Qué muestra |
|---|---|
| Artículos (`/inventory/items`) | Indicadores (activos, valor, bajo mínimo, sin stock), filtros, exportar, alta e importación. La ficha muestra el stock por almacén, las compras en camino, los datos, el historial y el kárdex a todo el ancho |
| Stock y kárdex (`/inventory/stock`) | Pestañas Stock (con alerta de mínimo), Kárdex (filtros por artículo, almacén, tipo y fechas) y Valorización a una fecha; botón «Ajuste o saldo inicial» |
| Almacenes (`/inventory/warehouses`) | Principal, de sede y móviles, con su valor y lo que está bajo mínimo |
| Traslados (`/inventory/transfers`) | Lista y ficha: despachar, recibir con cantidades reales y motivo de diferencia, anular |
| Tomas de inventario (`/inventory/counts`) | Lista y ficha: iniciar conteo, contar (con lector de código de barras: cada lectura suma 1), enviar, aprobar (otra persona) o devolver a conteo |

Además:

- **Tarjeta «Materiales»** en la ficha de la OT y en el resumen del proyecto: registrar material (con lector) y devolverlo.
- **«Requiere tu atención»** avisa los artículos bajo su mínimo, los traslados por recibir y las tomas por aprobar.
- El lector de código de barras funciona como teclado: escribe el código y un Enter.

## 3. Cómo se probó

- **Pruebas automáticas** (`InventoryTest`, 4 pruebas, 144 comprobaciones):
  - promedio 10 a 5 + 10 a 7 = 6;
  - `INSUFFICIENT_STOCK`;
  - consumo con su costo aprobado y su asiento;
  - devolución parcial y total;
  - la base rechaza tocar el saldo, editar o borrar el kárdex y dejar el stock negativo;
  - traslado con diferencia y su asiento;
  - toma con segregación (en la API y en la base) y su asiento;
  - orden de compra recibida por cantidades;
  - alcance del técnico en su almacén móvil;
  - reposición una vez por día;
  - importar la propia plantilla con saldo inicial.
- Se actualizó `AccessScopeTest` (el alcance nuevo `inventory`). La suite completa da 385 pruebas en verde.
- **En el navegador**, en Tenant AB, a 1366 × 768 y sin errores de consola, se cargaron datos por la propia app:
  - almacén central y la camioneta de Óscar;
  - 5 artículos;
  - un traslado con diferencia y otro en camino;
  - consumo y devolución en OT-2026-0008;
  - una toma con dos diferencias.
- **Con otras cuentas:**
  - Óscar (Operaciones) solo ve su camioneta, no puede sacar del almacén central y recibió el traslado en camino.
  - La toma la aprobó admin@, no quien la creó; quedó el asiento AS-2026-11-0010.
  - La orden de compra OC-2026-0002 con dos artículos se aprobó con otra cuenta y se recibió desde la pantalla por cantidades: la cinta pasó de 7 a 37 en el central, con nuevo promedio S/ 3.4378, y la orden quedó en 87.38 % recibida.
- **Permisos dados a mano** en Tenant AB (sus roles no son los base), como con Activos: Gerencia, Operaciones (sede), Técnico (propio) y Finanzas.

## 4. Pendiente

- **D-47:** confirmar con jefatura el costeo (se usó promedio ponderado).
- Materiales sin señal desde la app del técnico (HU-INV-FIELD) y reservas de stock.
- En una toma no se puede agregar un artículo que aparezca en el almacén sin estar en el sistema: se registra después con un ajuste de entrada.
