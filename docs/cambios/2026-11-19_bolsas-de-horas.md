# Bolsas de horas

Fecha: 2026-11-19.

## 1. Qué se pidió

Primer punto del cronograma de la revisión: las bolsas de horas del kit v1.5 (D-39, RN-COM-19/20, pantallas P-COM-10 y P-POR-11). Son horas prepagadas por contrato y servicio, con alerta de umbral, arrastre del saldo y exceso facturado al cierre del periodo.

## 2. Qué se cambió

### 2.1. Base (migración `2026_11_19_000100_hour_banks`)

- **Tablas nuevas:**
  - `hour_banks`: la bolsa de un servicio contratado. Lleva horas por periodo, frecuencia (mensual, trimestral o anual), arrastre (no o al periodo siguiente) con tope, tarifa de la hora adicional, moneda del contrato, umbral de alerta, vigencia, estado y motivo.
  - `hour_bank_periods`: cada periodo, con las horas incluidas, arrastradas, usadas, de exceso y las que pasan al siguiente. Guarda también el aviso enviado y el evento facturable.
- **Otros cambios en la base:**
  - `time_entries.hour_bank_period_id`: a qué periodo descontó cada registro de horas.
  - Los eventos facturables aceptan el origen `HOUR_BANK_OVERAGE`.
- **Lo que garantiza la base:**
  - Horas y tarifa positivas, y umbral entre 1 y 100 %.
  - Fechas coherentes y tope de arrastre solo si la bolsa arrastra.
  - Motivo al suspender o cerrar.
  - Una sola bolsa abierta por servicio contratado y un periodo por fecha de inicio.
  - Un periodo cerrado no se reabre ni cambia sus horas, y una bolsa cerrada no vuelve.
  - Las tablas están aisladas por empresa (RLS) y no se borran.
- **Permisos:** `hour_banks.view`, `create`, `manage`, `approve` (cerrar periodos) y `export`, con la matriz del kit:

  | Rol | Permisos |
  |---|---|
  | Gerencia | ve, crea, cierra periodos y exporta |
  | Ventas | ve y crea las suyas |
  | Operaciones | ve las de su sede |
  | Finanzas | ve, crea, gestiona y exporta |
  | Soporte | ve |

  El Administrador tiene todo. Hay alcance por rol: «propio» es del vendedor del contrato y «sede» es la sede del contrato. Cuelga del módulo Contratos.

### 2.2. Cómo funciona (`HourBanks`)

- **Periodos:** son de calendario (mes, trimestre o año), recortados al inicio y al fin de la bolsa. Cada periodo trae las horas por periodo completas.
- **Consumo (RN-COM-19):**
  - Al aprobar horas de una OT o de un proyecto, se descuentan del periodo que les toca por fecha. Si ese periodo ya cerró, van al periodo actual.
  - La bolsa se reconoce por el servicio contratado de la OT o del proyecto.
- **Aviso de umbral:** al llegar al umbral, el responsable recibe un aviso y el cliente ve un aviso en su portal hasta que termina el periodo. Se avisa una sola vez por periodo.
- **Cierre (RN-COM-20):**
  - Exceso = usadas − (incluidas + arrastradas). Queda en Por facturar como evento «Horas adicionales» con IGV, uno solo por periodo aunque se cierre dos veces.
  - El saldo no usado pasa al siguiente periodo si la bolsa arrastra, hasta el tope.
  - Un periodo se cierra a mano desde su último día. Si no, lo cierra la tarea `hour-banks:run`, cada día a las 00:20 (Lima).
- **Estados:**
  - Vigente ↔ Suspendida: las horas aprobadas mientras está suspendida no se descuentan.
  - Cerrada (con motivo): factura el exceso del periodo abierto sin arrastrar y ya no se reabre.
- **Alta:** al crear la bolsa se descuentan también las horas ya aprobadas del servicio desde su fecha de inicio.
- **Cambios de condiciones:** valen desde el próximo periodo. El periodo abierto conserva sus horas incluidas. La frecuencia y el inicio no se cambian: para eso se cierra la bolsa y se crea otra.

### 2.3. API

| Ruta | Para qué |
|---|---|
| `GET/POST /hour-banks` | Lista con indicadores, filtros, orden y exportación; alta |
| `GET /hour-banks/options` | Servicios contratados vigentes sin bolsa abierta |
| `GET/PATCH /hour-banks/{id}` | Ficha con periodos, horas y historial; edición |
| `GET /hour-banks/{id}/periods/{p}/entries` | Horas de un periodo |
| `POST /hour-banks/{id}/transitions` | Cambiar estado |
| `POST /hour-banks/{id}/periods/{p}/close` | Cerrar un periodo |
| `POST /hour-banks/run` | La tarea diaria, a mano |
| `GET /portal/hour-banks` | El cliente ve sus bolsas (sección «Mis servicios») |

### 2.4. Pantallas

- **Comercial → Bolsas de horas (`/hour-banks`):**
  - Indicadores: vigentes, en alerta, con exceso y exceso por facturar. El exceso se muestra en horas y en dinero, por moneda.
  - Lista con filtros, entre ellos «En alerta» y «Con exceso», filtros por columna y exportar al pie.
  - Columna «Consumo del periodo»: barra con la marca del umbral, ámbar desde el umbral y rojo pasado el 100 %.
  - Botones «Nueva bolsa» y «Procesar periodos».
- **Ficha (`/hour-banks/[id]`), en tarjetas movibles:**

  | Tarjeta | Qué muestra |
  |---|---|
  | Periodo actual | Barra grande con incluidas, arrastradas, usadas, saldo, exceso estimado y aviso enviado, y el botón «Cerrar periodo», que solo se habilita desde el último día |
  | Condiciones | Horas, frecuencia, arrastre, tarifa, umbral, vigencia y notas |
  | Periodos | Al hacer clic en un periodo se ven sus horas. Los cerrados enlazan a Por facturar |
  | Horas consumidas | Con exportar al pie |
  | Historial | Cambios de la bolsa |

  Acciones: editar (vale desde el próximo periodo), suspender o reactivar, y cerrar la bolsa, con motivo y aviso de lo que se factura.
- **Por facturar:** reconoce el origen «Bolsa de horas (exceso)» en la columna y en su filtro.
- **Portal del cliente → Bolsas de horas** (sección «Mis servicios»):
  - Cada bolsa muestra su saldo del periodo con la barra, las horas consumidas y los últimos periodos.
  - Aclara a cuánto se factura la hora adicional al cierre.

## 3. Pruebas

- `HourBanksTest`: 3 pruebas y 62 aserciones. Cubren:
  - el consumo al aprobar horas;
  - un solo aviso al llegar al 80 %;
  - el cierre con un solo evento facturable (100 + IGV = 118) aunque se cierre dos veces;
  - el periodo cerrado que la base no deja reabrir;
  - el arrastre con tope de 3 h;
  - la tarea diaria que cierra el mes vencido;
  - que una bolsa suspendida no descuenta;
  - el cierre de la bolsa con el exceso facturado;
  - el módulo, los permisos y el alcance propio de Ventas.
- `AccessScopeTest` actualizado con el recurso nuevo.
- Batería completa: 367 pruebas en verde. Web: tipos y lint sin errores.
- `schema_reference.sql` se regeneró con el bloque de planes del repositorio. Se restaura limpio en una base vacía, como en el CI.
- **En el navegador** (escritorio a 1366 px y teléfono a 375 px, sin desborde ni errores de consola), con la cuenta local de revisión y el portal de prueba:
  - Se crearon tres bolsas en Tenant AB a partir de las horas que ya había:
    - BH-2026-0001: octubre con 3,5 h de 3, así que 0,5 h × S/ 60 = S/ 30 pasaron a Por facturar.
    - BH-2026-0002: octubre con 5 h de 8.
    - BH-2026-0003: noviembre con 4,5 h de 5 (90 %, aviso enviado).
  - La tarea diaria cerró los periodos de octubre.
  - Se revisaron la lista, la ficha, el formulario, Por facturar y el portal del cliente.
  - La tabla de periodos se compactó porque se cortaba dentro de su tarjeta.

## 4. Lo que queda

- En el servidor: la migración corre al desplegar. La tarea `hour-banks:run` sale con el programador que ya corre cada minuto.

