# Activos fijos

Fecha: 2026-11-19.

## 1. Qué se pidió

Tercer punto del cronograma de la revisión, con fecha 30/11. Es el módulo AST del kit v1.4/v1.5: D-22, D-36, RN-AST-01/02, P-AST-01 y HU-JOB-DEPRECIATION.

Aprobaste la propuesta con estas decisiones:

- **Pantalla:** Finanzas → Activos fijos (`/assets`), con su ficha en tarjetas movibles.
- **Depreciación:** lineal por defecto o de saldo decreciente, con una tarea mensual.
- **Custodia** con historial de traslados, y **mantenimientos** con la próxima fecha.
- **Asientos** en la contabilidad interna actual, con las cuentas 33, 39, 68 y 655/756. Todo en una sola pieza, para pasarlo a hecho contable si jefatura decide D-43.
- **Compras:** la cuenta 33 en el comprobante de proveedor y el botón «Registrar como activo».
- **Importar desde Excel.**
- **Módulo ACTIVOS** en los planes Profesional y Enterprise.
- **Para después:** seguros, revaluación y deterioro, depreciación tributaria aparte y código de barras.

El prototipo no tiene esta pantalla: se armó con las mismas piezas de las demás.

## 2. Base (migración `2026_11_19_000600_fixed_assets`)

### Módulo y planes

- **Módulo ACTIVOS** («Activos fijos», grupo Finanzas) en el catálogo.
- Se agregó a los planes **Profesional** y **Enterprise**.
- Quedó encendido en las empresas con esos planes vigentes.

### Tablas

| Tabla | Qué guarda | Qué garantiza la base |
|---|---|---|
| `ast_assets` | El activo: tipo de bien, marca, modelo, serie, fechas de compra y de uso, costo, residual, vida útil, método, cuenta 33, custodio, ubicación, sede, centro de costo, comprobante de origen, estado, próximo mantenimiento y datos de la baja | Valores en soles. El residual es menor que el costo y lo acumulado nunca pasa el costo menos el residual. Un activo dado de baja no cambia. Con depreciación registrada, el costo, la fecha de uso y lo acumulado al importarlo no cambian. El acumulado solo lo mueve la depreciación. No se borra |
| `ast_depreciation_lines` | Una línea por activo y mes (RN-AST-01) | Solo alta. Cada mes va después del último, cuadra con el acumulado y nunca baja del residual. La base lleva el acumulado del activo y lo deja «Depreciado» al llegar al residual |
| `ast_depreciation_runs` | Cada corrida de un mes, con su asiento | — |
| `ast_custody_moves` | Historial de custodia y traslados | Solo alta |
| `ast_maintenances` | Mantenimientos preventivos y correctivos, con costo, proveedor y próxima fecha | No se borran |

### Estados

En uso ⇄ En reparación → Depreciado (automático al llegar al residual) → Dado de baja.

- Un activo depreciado puede ir a reparación y vuelve como depreciado.
- Un activo dado de baja no vuelve.

### Plan de cuentas

Se agregaron estas cuentas en las empresas que ya tenían plan. Las empresas nuevas nacen con ellas.

| Cuenta | Nombre |
|---|---|
| 3331 | Maquinarias y equipos de explotación |
| 3341 | Vehículos motorizados |
| 3351 | Muebles y enseres |
| 3361 | Equipo para procesamiento de información (cómputo) |
| 3369 | Otros equipos |
| 3371 | Herramientas |
| 3913 | Depreciación acumulada – PPE (de naturaleza acreedora) |
| 6814 | Depreciación de propiedad, planta y equipo |
| 6551 | Costo neto de enajenación de activos inmovilizados |
| 7561 | Enajenación de activos inmovilizados |
| 1653 | Venta de activo inmovilizado – por cobrar |

También se agregaron sus cuentas título: 33, 39, 68 y 75.

El libro diario tiene tres orígenes nuevos: «Activo fijo», «Depreciación» y «Baja de activo».

### Permisos y alcance

| Permiso | Para qué |
|---|---|
| `assets.view` | Ver activos, su cuadro, custodia y mantenimientos |
| `assets.create` | Registrar (también desde un comprobante) e importar |
| `assets.manage` | Editar, trasladar, registrar mantenimientos, enviar a reparación y correr la depreciación |
| `assets.approve` | Dar de baja |
| `assets.export` | Exportar |

La matriz del kit para los roles base:

| Rol | Permisos | Alcance |
|---|---|---|
| Gerencia | ver, dar de baja, exportar | Toda la empresa |
| Operaciones | ver, registrar, gestionar | Su sede |
| Técnico | ver | Lo propio: lo que tiene a su cargo |
| Finanzas | todos | Toda la empresa |

«Lo propio» es lo que la persona tiene a su cargo (custodio) o registró. El Administrador recibe todos los permisos.

## 3. Reglas

### Depreciación (`Assets/Support/Depreciation`)

- **Cuándo empieza:** el mes en que el activo entra en uso. Si se registra con depreciación acumulada, empieza el mes que se indique.
- **Línea recta:** lo que falta depreciar entre los meses de vida que quedan. Al empezar es (costo − residual) ÷ vida útil. Si después cambia la vida útil o el residual, el cálculo se corrige solo desde el mes siguiente, sin tocar lo ya registrado.
- **Saldo decreciente:** el doble de la tasa mensual sobre el valor en libros. En el último mes de vida se deprecia todo lo que falte.
- **Tope:** nunca baja del residual (también lo garantiza la base).
- **Meses atrasados:** si un activo tiene meses sin depreciar (por ejemplo, se registró tarde), la corrida los pone al día. Deja una corrida y un asiento por mes.
- **Sin repetir:** correr dos veces el mismo mes no repite nada.
- **Reparación y baja:** un activo en reparación sigue depreciándose. Uno dado de baja ya no.
- **Tipos de bien:** cada tipo tiene su vida útil sugerida, su tope tributario y su cuenta 33. Si la tasa pasa el tope, se avisa que la diferencia no es deducible.

  | Tipo | Vida sugerida | Tope tributario | Cuenta |
  |---|---|---|---|
  | Cómputo | 48 meses | 25 % | 3361 |
  | Vehículos | 60 meses | 20 % | 3341 |
  | Maquinaria | 120 meses | 10 % | 3331 |
  | Muebles y enseres | 120 meses | 10 % | 3351 |
  | Herramientas | 120 meses | 10 % | 3371 |
  | Otros | 120 meses | 10 % | 3369 |

- **Tarea `assets:depreciate`:** corre el día 1 de cada mes a la 01:00 (Lima) y deprecia el mes anterior en cada empresa con el módulo. Acepta `--period=AAAA-MM`.

### Asientos (`Assets/Support/AssetPosting`)

Todos los asientos de activos salen de esta sola pieza.

| Hecho | Asiento |
|---|---|
| Depreciación del mes | D 6814 por centro de costo · H 3913, un asiento por corrida, con fecha del último día del mes |
| Activo desde un comprobante ya contabilizado como gasto | D 33xx · H la cuenta de gasto del comprobante (reclasificación) |
| Baja | D 3913 lo acumulado · D 6551 el valor en libros · H 33xx el costo |
| Baja por venta | Además, D 1653 · H 7561 por el precio sin IGV |

Las reglas se ven también en Plan de cuentas → Reglas automáticas.

Un activo sin comprobante (registrado a mano o importado) no deja asiento de compra: su costo ya está en los libros, o se registra con un asiento de apertura.

### Compras

- El comprobante de proveedor y la orden de compra aceptan, además de las cuentas de gasto, las cuentas 33. El campo se llama ahora «Cuenta de gasto o activo».
- **«Registrar como activo»** está en la ficha del comprobante registrado o aprobado. Propone el nombre, la fecha, el centro de costo y el costo que queda sin IGV (un comprobante puede dar varios activos, sin pasar su base).
- Lo que hace depende del comprobante:

  | Comprobante | Qué pasa |
  |---|---|
  | Aún registrado (sin aprobar) | Pasa a la cuenta 33 del activo y así se contabiliza al aprobarlo |
  | Ya aprobado con cuenta de gasto | Se reclasifica al activo |
  | Ya aprobado con cuenta 33 | No se agrega nada |

- La ficha del comprobante lista sus activos fijos.

### Baja

- **Tipos:** venta, siniestro, obsolescencia, donación o robo. Pide fecha (no futura) y motivo. Solo en una venta se indica el precio.
- **Antes de la baja** se registra la depreciación que falte hasta el mes anterior.
- **No se deshace.**

### Mantenimientos y avisos

- La próxima fecha del activo es la del mantenimiento más reciente.
- Desde 7 días antes, el activo sale con un chip en el listado y en «Requiere tu atención», para quien gestiona activos.
- También avisa si quedaron activos sin depreciar el mes anterior.
- El costo del mantenimiento es referencial: el gasto se registra con su comprobante.

### Documentos

Un documento se puede vincular a un activo: factura, garantía, tarjeta de propiedad, fotos.

## 4. Pantallas

### Finanzas → Activos fijos (`/assets`)

- **Indicadores:**
  - En uso, con los activos en reparación y los de mantenimiento por vencer.
  - Valor de compra.
  - Valor en libros.
  - Depreciación del mes anterior, con los activos que faltan depreciar.
- **Filtros:** buscador, estado (con «En libros» y «Mantenimiento por vencer»), tipo de bien, custodio, sede y filtros por columna.
- **Tabla:** selección, orden y exportar al pie. El clic en la fila abre la ficha.
- **Botones:** «Depreciar mes» (elige el mes; por defecto, el anterior), «Importar» y «Nuevo activo».

### Ficha del activo (`/assets/[id]`)

Tarjetas movibles:

- **Valor y depreciación:** barra de lo depreciado, próxima cuota, tope tributario, aviso si lo pasa y datos de la baja.
- **Datos:** con el recorrido de estados.
- **Cuadro de depreciación:** lo registrado y la proyección (12 meses o todos), con exportar.
- **Mantenimientos:** registrar o corregir, con exportar.
- **Custodia y traslados:** con exportar.
- **Documentos.**
- **Asientos contables:** con enlace al libro diario.
- **Historial.**

Botones: Editar, Trasladar, Enviar a reparación / Volver a uso y Dar de baja.

El custodio, la ubicación y la sede se cambian con «Trasladar», que deja el historial. Al editar no se cambian.

### Importar desde Excel

- Plantilla con instrucciones, listas desplegables (tipo, método, sede, centro de costo) y tres ejemplos.
- **Obligatorios:** nombre, tipo, fecha de compra y costo. Sin código, se pone el siguiente (AF-año-número). Un código repetido se omite.
- **Depreciación acumulada:** si el activo ya venía depreciándose, se indica lo acumulado y «depreciar desde» (sin ese mes, desde el mes actual).
- **Sin asientos:** importar no deja asientos.

## 5. Diferencias con el kit

| Kit | Aquí | Por qué |
|---|---|---|
| Moneda del activo PEN o USD | Solo soles | Es la moneda de la contabilidad; un comprobante en dólares entra convertido con su tipo de cambio |
| `asset.depreciated` al SaaS contable por outbox (D-43) | Asiento en la contabilidad interna, todo en `AssetPosting` | D-43 sigue sin decidir; si se decide, se cambia esa pieza |
| Sin custodia ni mantenimientos | Historial de custodia y mantenimientos con aviso | Aprobado en la propuesta |
| Una tabla de líneas | Más una tabla de corridas | Cada corrida tiene su asiento y se ve quién la corrió |
| Sin acumulado inicial | Depreciación acumulada al importar y «depreciar desde» | Para registrar activos que ya venían depreciándose |
| Endpoint de transiciones para todos los estados | Reparación por transición; la baja aparte, con `assets.approve` | La baja deja asiento y pide su propio permiso |

## 6. Otros cambios

- **`proxy.ts`:** faltaban `/rate-cards`, `/collections`, `/cash-flow` y `/sla-rules`. Se agregaron, junto con `/assets`, y `/hour-banks` en el `matcher`. Ahora una cuenta del portal o de la consola que entra a esas rutas va a su propio inicio, como en las demás.
- **Panel de control:** «Requiere tu atención» tiene un ícono nuevo para activos.

## 7. Pruebas

`AssetsTest`: 4 pruebas, 136 aserciones.

| Prueba | Qué cubre |
|---|---|
| Línea recta | Cuota y cuadro de 48 meses; puesta al día de meses atrasados con un asiento por mes; sin repetir (también la base); la base rechaza un mes repetido, un acumulado que no cuadra, bajar del residual, tocar el acumulado y borrar líneas; costo fijo tras depreciar; cambio de vida útil desde el mes siguiente; reparación; baja por venta con su asiento cuadrado; dado de baja no cambia (también la base); controles diferidos de la base |
| Saldo decreciente | Llega exactamente al residual en su último mes y queda «Depreciado» (con la tarea `assets:depreciate`); un depreciado no cambia su vida útil; vuelve de reparación como depreciado; baja por obsolescencia sin valor en libros; importado con acumulado |
| Desde un comprobante | La cuenta 33 en compras (y no otras); reclasificación desde un comprobante aprobado con gasto; tope de la base del comprobante; sin asiento con cuenta 33; un comprobante registrado pasa a la cuenta del activo; traslados en orden (solo alta); mantenimiento que pide atención; alcance «lo propio» del técnico; sin permiso de gestionar, dar de baja ni exportar |
| Importación | La propia plantilla, tal como se descarga, se importa (3 filas); código repetido omitido; sin asientos |

Además:

- `AccessScopeTest` se actualizó con el recurso nuevo.
- La batería completa pasa: 381 pruebas.
- En la web, los tipos y el lint no dan errores.
- `schema_reference.sql` se regeneró y se restaura limpio en una base vacía, como en el CI.

**En el navegador**, con revisión (Administrador) en Tenant AB:

- **Alta:** se creó AF-2026-0001 (laptop, S/ 5 280, 48 meses) desde el formulario. Propuso la vida útil y la cuota de S/ 110.
- **Importación:** se descargó la plantilla, se subió tal cual y entraron 3 activos.
- **Depreciar mes (octubre 2026):** la camioneta importada se puso al día desde febrero de 2024 (33 meses × S/ 1 800). El indicador mostró S/ 1 910 en octubre (1 800 + 110), cuadrado a mano. El libro diario recibió los 33 asientos, todos cuadrados.
- **Desde un comprobante:** se creó el F001-7788 (impresora, S/ 2 400 a 6563) y se aprobó. Con «Registrar como activo» nació AF-2026-0004 y la reclasificación D 3361 / H 6563 por S/ 2 400.
- **Ficha:**
  - Se registró un mantenimiento con próxima fecha el 24/11, que salió en «Requiere tu atención» y en el filtro.
  - Se trasladó la laptop de Tomás a Fabiola, con historial.
  - Se envió a reparación (pide motivo) y volvió a uso.
  - Se adjuntó una garantía.
- **Baja:** se vendió la laptop Dell en S/ 2 500. El asiento quedó con D 3913 1 400 · D 6551 2 800 · H 3361 4 200 · D 1653 2 500 · H 7561 2 500.
- **Tamaños:** el listado cabe a 1366 px sin barra horizontal. El listado y la ficha a 375 px, sin desborde.

## 8. Lo que queda

- **En el servidor:** al desplegar corre la migración `000600` y empieza la tarea `assets:depreciate` (día 1, 01:00).
- **Datos de prueba en Tenant AB:** AF-2026-0001 a 0004 (la 0002 dada de baja), el comprobante F001-7788 y 33 asientos de depreciación de la camioneta.
- **Roles locales de Tenant AB:** se dieron a mano los permisos de activos a Finanzas, Gerencia, Operaciones y Técnico según la matriz, porque esos roles no usan los códigos base.
- **Venta de un activo:** el comprobante de la venta se emite aparte. Si se emite desde Facturación, su asiento lleva 7041; conviene que contabilidad decida si la venta va solo por la baja (1653/7561) o por la factura.
- **Activos importados con acumulado:** el saldo de apertura de 33 y 39 se registra con un asiento manual o importado.
- **Para después:** seguros, revaluación y deterioro, depreciación tributaria aparte y código de barras.
