# Tarifarios, cobranza automática, SLA por contrato y flujo de caja

Fecha: 2026-11-19.

## 1. Qué se pidió

Segundo punto del cronograma de la revisión, con fecha 27/11. Son cuatro temas del kit v1.4/v1.5:

- **Tarifarios:** D-34, RN-COM-16, P-COM-09.
- **Cobranza automática:** RN-FIN-16/17, P-FIN-08.
- **SLA por contrato:** D-34, RN-SUP-07, P-SUP-03.
- **Flujo de caja proyectado:** P-TRE-02.

Aprobaste la propuesta con estas decisiones:

- **Permisos:** permiso nuevo solo para tarifarios. La cobranza usa los de cuentas por cobrar, el SLA usa `sla.*` (no los de contratos) y el flujo de caja usa `treasury.view`.
- **Promesa de pago:** se agrega como mejora; no está en el kit.
- **Para después:** perfiles y recargos de tarifario, y el SLA de las órdenes de trabajo.
- **Orden de trabajo:** cobranza, tarifarios, SLA, flujo de caja.

Del prototipo solo salen tres cosas: el precio por versión de cada servicio, un botón manual «Enviar recordatorios de cobranza» y el factor Premium del contrato. El flujo de caja lo deja como «mejora sugerida». Las cuatro pantallas nuevas se armaron con las mismas piezas de las demás.

## 2. Cobranza automática

### Base (migración `2026_11_19_000300_collections`)

- **`collection_rules`: la escalera de reglas.** Cada regla tiene:
  - los días respecto del vencimiento, de −30 a +365;
  - una acción: correo al cliente, aviso en su portal, aviso interno o WhatsApp;
  - un saldo mínimo opcional.

  Solo puede haber una regla activa por día y acción. Las reglas no se borran: se desactivan.
- **`collection_runs`: la bitácora de envíos.** Es de solo alta y lectura. La base garantiza que **cada regla se aplique una sola vez por cuenta por cobrar** (RN-FIN-17).
- **`receivables`: promesa de pago.** Se agregan la fecha, la nota, quién la registró y cuándo. La base exige la nota.

### Reglas (`Finance/Support/Collections`)

- Una regla con días negativos avisa antes del vencimiento, y solo mientras la cuenta no vence. Con cero o más días, avisa desde ese día de atraso.
- Si a una cuenta le tocan a la vez varias reglas de la misma acción (por ejemplo, porque la tarea no corrió unos días), sale la más avanzada. Las demás quedan «Omitidas: superada por…».
- Qué hace cada acción:
  - **Correo:** «Comprobante por vencer» o «Comprobante vencido», a los usuarios del portal del cliente o a su correo principal. El texto se cambia en Administración → Notificaciones.
  - **Aviso en el portal:** se ve durante 7 días.
  - **Aviso interno:** llega a quien vendió y a quienes gestionan la cobranza.
  - **WhatsApp:** queda omitido, porque no hay proveedor.
- Si un envío falla, no queda marcado y se intenta otra vez en la siguiente corrida.
- Una cuenta con **promesa de pago** no recibe cobranza hasta el día siguiente a la fecha prometida. Pasada la fecha, queda como «Promesa incumplida» y la cobranza sigue.
- La tarea `collections:run` corre cada día a las 08:00 (Lima).

### Pantallas

- **Finanzas → Cobranza automática (`/collections`).** Esta pantalla es nueva y trae:
  - **Indicadores:** reglas activas (con la última corrida), envíos de los últimos 30 días, cuentas vencidas y promesas de pago (vigentes e incumplidas).
  - **Escalera sugerida:** si la empresa aún no tiene reglas, propone una escalera inicial (−3, +1, +15 y +30 días) que se crea con un clic.
  - **Escalera de cobranza:** tarjetas por día con su acción.
  - **Tabla de reglas:** permite editar, activar o desactivar, y exportar.
  - **Bitácora de envíos:** con buscador, filtros por resultado y acción, filtros por columna, orden y exportar. Al hacer clic en una fila se abre la cuenta por cobrar.
  - **Corrida a mano:** el botón «Correr ahora».
- **Cuentas por cobrar:**
  - **«Enviar recordatorios de cobranza»** ahora corre las reglas. Antes solo decía «aún no disponibles».
  - **Filtros nuevos:** «Con promesa de pago» y «Promesa incumplida».
  - **Columna Estado:** muestra el chip de la promesa.
  - **Ficha de la cuenta:** se puede registrar, cambiar o retirar la promesa de pago, y se ve la cobranza automática que recibió. Al cerrar la ficha, la tabla se refresca.
- **Ficha del cliente → «Estado de cuenta»:** ahora genera el mismo PDF del portal, con las cuentas que la persona alcanza. Antes decía «aún no está disponible». El PDF quedó en una sola pieza (`lib/statement-pdf.ts`), que comparten el portal y la ficha.

## 3. Tarifarios

### Base (migración `2026_11_19_000400_rate_cards`)

- **`rate_cards` y `rate_card_lines`:** tarifarios generales o de un cliente, en soles o dólares, con vigencia. Cada línea es un servicio con su precio y una cantidad mínima opcional.
- **Estados:** Borrador → Vigente → Vencido.
- **Lo que garantiza la base:**
  - **Nunca dos tarifarios vigentes que se crucen** en fechas para el mismo cliente (o generales) y la misma moneda.
  - Las líneas solo cambian en borrador. Un vigente no vuelve a borrador y un vencido no se reactiva.
  - El cliente, la moneda y el inicio de un tarifario vigente no cambian.
- `contracts.rate_card_id`: el tarifario del contrato.
- `quotation_items.price_source` y `rate_card_id`: de dónde salió el precio de cada línea.
- **Permisos `rate_cards.*`:**
  - ver, crear, gestionar y exportar, en el módulo Servicios;
  - matriz del kit: Gerencia ve, crea, gestiona y exporta; Ventas, Operaciones y Finanzas ven;
  - el Administrador tiene todos.

### Reglas (`Services/Support/PriceResolver`, RN-COM-16)

- **Precio de un servicio para un cliente, en este orden:**
  1. el tarifario del contrato vigente del cliente;
  2. el tarifario del cliente;
  3. el tarifario general;
  4. el catálogo.
- Se prefiere el tarifario en la moneda del documento. Si solo hay en la otra moneda, se convierte con el tipo de cambio de venta.
- **Versión nueva:** copia las líneas en un borrador que empieza mañana. Al activarla, la vigente vence el día anterior.
- **Dar de baja** pide motivo.
- La cotización guarda el origen de cada precio: contrato, cliente, general, catálogo o «editado» (si el precio no coincide con el que corresponde). La **versión nueva de una cotización** toma el precio del tarifario, y ya no solo el del catálogo.

### Pantallas

- **Comercial → Tarifarios (`/rate-cards`), pantalla nueva:**
  - **Listado:** indicadores (vigentes, clientes con tarifario, borradores, vencen en 30 días), filtros, filtros por columna, selección y exportar.
  - **Ficha:** precios por servicio (comparados con el catálogo, con exportar), simulador de precio, datos, contratos que lo usan e historial, en tarjetas movibles. Acciones: editar, activar, versión nueva y dar de baja.
- **Contrato en borrador → Editar:** se elige el tarifario (vigente, general o del cliente), que luego se ve en la tarjeta «Relacionado». Si se edita el contrato sin ese campo, el tarifario no cambia.
- **Editor de cotizaciones:** al agregar un servicio, propone el precio del tarifario que corresponde y su cantidad mínima. Lo indica en la línea, por ejemplo «Tarifario general TAR-2026-0001».

## 4. SLA por contrato

### Base (migración `2026_11_19_000500_sla_rules`)

- **`support_sla_rules`:** reglas por prioridad para un contrato, un servicio o los dos. Cada regla lleva:
  - minutos de respuesta y de resolución;
  - horario hábil o 24×7;
  - penalidad por incumplimiento, con tope.

  Solo puede haber una regla activa por contrato, servicio y prioridad (lo garantiza la base). Las reglas no se borran: se desactivan.
- **`support_tickets`:**
  - `sla_source` y `sla_rule_id`: de dónde salió su SLA.
  - `sla_risk_notified_at` y `sla_breached_notified_at`: cuándo avisó que entró en riesgo y cuándo venció.
- Al desplegar, los tickets que ya estaban vencidos o en riesgo quedan como avisados. Así no llega una ola de avisos el primer minuto; en local, la primera corrida avisó de golpe 8 tickets vencidos.

### Reglas (`Support/Support/SlaResolver`, RN-SUP-07)

- **SLA de un ticket, en este orden:**
  1. la regla del contrato y el servicio;
  2. la regla del contrato;
  3. la regla del servicio;
  4. la política de la empresa, con el factor Premium.

  Una regla pactada ya es el tiempo del contrato, así que el factor Premium no se le aplica.
- **Avisos:** la tarea `sla:watch` corre cada minuto y avisa **una sola vez** cuando un ticket entra en riesgo (75 % del plazo) y cuando vence. Los avisos llegan a quien lo atiende y a quienes pueden escalar. Una pausa por esperar al cliente no avisa. Reclasificar o escalar vuelve a dejar listos los avisos.
- **Cumplimiento por contrato y mes:**
  - Cuenta los tickets resueltos (a tiempo o fuera de plazo) y los vencidos que siguen abiertos.
  - La **penalidad estimada** suma el porcentaje de la regla de cada ticket incumplido y lo aplica sobre lo facturado del contrato en el mes (eventos facturables sin IGV), hasta el tope.
  - Es un cálculo: no emite notas de crédito.

### Pantallas

- **Soporte → SLA por contrato (`/sla-rules`), pantalla nueva:**
  - **Indicadores:** reglas activas, contratos con SLA propio, cumplimiento del mes y penalidad estimada.
  - **Tabla de reglas:** permite editar, activar o desactivar, y exportar.
  - **Política de la empresa:** como referencia, con enlace a Calendario laboral y SLA.
  - **Cumplimiento por contrato:** se elige el mes y se puede exportar.
- **Ficha del ticket:** la tarjeta SLA dice el **origen**, por ejemplo «Regla del contrato».
- **Modal de clasificación:** el texto explica el orden de las reglas. Se quitó la frase «el aviso llegará con Notificaciones», que ya no era cierta.

## 5. Flujo de caja (sin cambios en la base)

### Cálculo (`Finance/Http/Controllers/CashFlowController`)

El flujo cubre 13 semanas desde hoy, en soles.

| Parte | De dónde sale |
|---|---|
| Saldo inicial | Las cuentas de banco y caja. No entra la cuenta de detracciones, que solo paga tributos; se muestra aparte |
| Entradas | Cuentas por cobrar por vencer (por su vencimiento) y los ciclos de los servicios recurrentes, cobrados a los días de crédito del cliente (con IGV) |
| Salidas | Cuentas por pagar por vencer y órdenes de compra aprobadas sin facturar (por su fecha requerida, o a 30 días de aprobadas) |
| Vencido | Lo por cobrar y por pagar vencido va aparte |

En dólares se convierte con el tipo de cambio de venta de hoy. La pantalla es solo de consulta: no guarda nada.

### Pantalla

**Finanzas → Flujo de caja (`/cash-flow`)**, pantalla nueva. Trae:

- **Indicadores:** disponible hoy, entradas y salidas de las 13 semanas, y saldo al final, que dice desde qué semana queda negativo.
- **Aviso** de la primera semana con saldo negativo.
- **Gráfico:** entradas, salidas y la línea del saldo final, con la línea del cero.
- **Tabla semanal:** saldo inicial, por cobrar, recurrentes, por pagar, compras, neto y saldo final. Se puede exportar y, con un clic, ver el detalle de una semana.
- **Casilla «Sumar lo vencido a la primera semana».**
- **Detalle de movimientos:** con enlace a su documento y exportar.
- **Tarjeta «De dónde sale»:** vencidos, saldo por cuenta y tipo de cambio.

## 6. Otros cambios

- **Bolsas de horas:** con la bitácora vacía, el listado decía «No hay registros con estos filtros» aunque no hubiera filtros (el filtro por columna vacío vale `"[]"`). Se corrigió ahí y en las pantallas nuevas.
- **Avisos y correos nuevos** en Notificaciones (ahora son 36 plantillas):

  | Tipo | Aviso |
  |---|---|
  | Interno | Seguimiento de cobranza |
  | Interno | SLA de un ticket en riesgo |
  | Interno | SLA de un ticket vencido |
  | Correo al cliente | Comprobante por vencer |
  | Correo al cliente | Comprobante vencido |

## 7. Diferencias con el kit

| Kit | Aquí | Por qué |
|---|---|---|
| Recordatorio diario por cuenta y día, más reglas (dos mecanismos que se pisan) | Un solo mecanismo: la escalera; el botón la corre | Así nunca llegan dos correos por lo mismo |
| Cada regla se aplica en su día exacto | Una vez por cuenta y regla; si se juntan, la más avanzada | Si la tarea no corre un día, no se pierde el paso ni llegan tres correos juntos |
| Acción TASK (tarea) | Aviso interno | Las tareas aquí son de un proyecto |
| Tarifario con perfiles y recargos nocturno o feriado | Sin perfiles ni recargos, por ahora | El kit no define qué es «nocturno» y nada registra el perfil |
| Las líneas del tarifario se editan en cualquier estado | Solo en borrador; versión nueva para cambiar un vigente | Un precio vigente no cambia sin dejar rastro |
| Reglas de SLA con permisos de contratos | `sla.view` / `sla.manage` | Con los del kit, Ventas podía cambiar SLA y Soporte no |
| Penalidad sin base definida | % de lo facturado del contrato en el mes, con tope | Es lo que el contrato puede descontar |
| SLA de las órdenes de trabajo (RN-OPS-15) | Para después | Su prioridad no se corresponde con P1–P4 y le falta la pausa |
| Flujo de caja junto con el cierre de conciliación | Solo el flujo | El cierre ya existe en Bancos y caja |

## 8. Pruebas

| Prueba | Pruebas | Aserciones | Qué cubre |
|---|---|---|---|
| `CollectionsTest` | 2 | 76 | La escalera, los pasos superados, una vez por cuenta y regla (también la base), la bitácora de solo alta, el WhatsApp omitido, el saldo mínimo, los permisos, la promesa vigente e incumplida y el estado de cuenta |
| `RateCardsTest` | 1 | 74 | Estados, líneas solo en borrador (la base), vigencias que no se cruzan (la base), el orden de resolución (contrato > cliente > general > catálogo), el origen del precio en la cotización, la versión nueva y los permisos |
| `SlaRulesTest` | 2 | 46 | El orden de las reglas frente a la política, una regla activa por contrato, servicio y prioridad (la base), los avisos de riesgo y vencimiento una sola vez y el cumplimiento con penalidad y tope |
| `CashFlowTest` | 1 | 13 | Saldo inicial sin la cuenta de detracciones, cobros por semana, ciclo recurrente a los días de crédito, lo vencido aparte y los permisos |

Además:

- `MessagingTest` se actualizó: ahora hay 36 plantillas.
- La batería completa pasa. En la web, los tipos y el lint no dan errores.
- `schema_reference.sql` se regeneró y se restaura limpio en una base vacía, como en el CI.

**En el navegador**, con revisión (Administrador) en Tenant AB, con datos reales:

- **Cobranza automática:**
  - Se creó la escalera sugerida y se corrió a mano: 7 envíos a 4 cuentas.
    - Cuenta que vence en 2 días: el correo «por vencer».
    - Tres cuentas vencidas (6 a 7 días): el correo «vencido» y el aviso en el portal.
  - El botón de Cuentas por cobrar avisó que no quedaba nada pendiente.
  - Se registró una promesa de pago y la tabla mostró «Promesa al 22 nov. 2026».
  - El estado de cuenta de Minera generó su PDF.
- **Tarifarios:**
  - Se creó el TAR-2026-0001 con dos precios y se activó.
  - El simulador dio S/ 300 del tarifario general para Minera.
  - En una cotización nueva, el editor propuso S/ 300 con «Tarifario general TAR-2026-0001».
- **SLA por contrato:**
  - Se creó una regla P2 para el CTR-2026-0004 (30 min / 2 h, 5 % con tope del 10 %).
  - Se clasificó el TKT-2026-0009 y su ficha dijo «Origen: Regla del contrato».
  - `sla:watch` avisó los 8 tickets vencidos una sola vez.
  - El cumplimiento mostró la penalidad estimada de S/ 41,50 (5 % de S/ 830), cuadrada a mano.
- **Flujo de caja:**
  - Disponible S/ 3 760,15. Saldo negativo desde la semana 2, por una cuenta por pagar de US$ 1 180, con su aviso.
  - Se revisaron el gráfico y el detalle con los vencidos.
- Las cuatro pantallas a 375 px, sin desborde.

Para las pruebas el correo local se pasó a `log` y se devolvió a `smtp`.

## 9. Lo que queda

- **En el servidor:** al desplegar corren las migraciones `000300` a `000500`. Las tareas `collections:run` (08:00) y `sla:watch` (cada minuto) salen con el programador que ya corre.
- **Cobranza:** apenas una empresa crea sus reglas, la siguiente corrida avisa a todas sus cuentas vencidas, una vez por regla. Es lo esperado, pero conviene decirlo al cliente.
- **Roles locales de Tenant AB:** como no usan los códigos base, solo el Administrador recibió los permisos de tarifarios. En las empresas con roles base, Gerencia, Ventas, Operaciones y Finanzas los reciben según la matriz.
- **Para después:**
  - perfiles y recargos de tarifario;
  - SLA de las órdenes de trabajo;
  - WhatsApp de cobranza (sin proveedor);
  - nota de crédito automática por penalidad.
