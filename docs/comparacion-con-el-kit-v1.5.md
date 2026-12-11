# Comparación del sistema actual con el kit de desarrollo v1.5

Fecha: 2026-12-10. Kit revisado: `IntelectaERP_Documentacion_v1.5` (del 2026-11-06), con `docs/13-AMPLIACION-V1.5.md` y el contrato `docs/14-INTEGRACION-RRHH.md`. Commit del sistema: `bbfb30e`. **No se cambió nada del sistema para hacer esta comparación**: solo lectura del código, de las migraciones y de los documentos del kit; no se ejecutó la aplicación ni las pruebas.

Esta revisión reemplaza a [comparacion-con-el-kit.md](comparacion-con-el-kit.md), que es del 2026-10-08 y compara contra el kit anterior (138 tablas, 392 operaciones, 158 historias). Ese informe ya no refleja el sistema: decía «Compras, Tesorería, Contabilidad: nada» y «Portal del cliente: no existe», y las tres cosas están hechas.

## En una frase

En lo funcional el sistema está prácticamente completo contra la v1.5: **93 de las 94 pantallas existen** y los cinco módulos nuevos del kit (bolsas de horas, pagos masivos, inventario, personal básico y conexión con el SaaS de RRHH) están implementados y protegidos en la base. **La brecha real es una sola, pero grande: D-43 no se aplicó** — el ERP sigue llevando contabilidad propia en lugar de publicar hechos contables al SaaS contable.

## Qué trae la v1.5 frente a la v1.4

| Tema | v1.4 | v1.5 |
| --- | --- | --- |
| Contabilidad | El ERP generaba asientos y los enviaba al SaaS contable | El ERP **no tiene contabilidad** (D-43): publica hechos contables por `AccountingGateway` |
| Personal | Planilla completa | **Solo básico** (D-44): trabajadores, puestos, jornada, costo por hora, ausencias |
| Inventario | Fuera de alcance | **Módulo INV nuevo** (D-42) |
| Bolsas de horas | Solo `budget_hours` del proyecto | **Incluidas** (D-39) |
| Pagos a proveedores | Uno por proveedor | **Además, lotes masivos** (D-40) |
| Proveedor de planilla | Genérico | **El SaaS de RRHH propio** (D-45, cerrada después de la entrega) |

Conteos que pide: 165 tablas, 504 operaciones de API en 379 rutas, 140 reglas, 94 pantallas, 206 historias en 5 fases.

## Resultado por números

| Medida | Kit v1.5 pide | Sistema hoy |
| --- | --- | --- |
| Tablas | 165 | **217** |
| Rutas de API | 379 (504 operaciones) | **585** únicas (698 declaraciones) |
| Pantallas | 94 | **86** con pantalla propia · **7** como pestaña dentro de otra · **1** ausente |
| Módulos nuevos de la v1.5 (5) | — | **4 completos** (D-39, D-40, D-42, D-44/45) · **1 sin aplicar** (D-43) |
| Pruebas | plantillas Pest + E2E del kit | **75** pruebas propias + E2E con Playwright, en el CI |
| Volumen | — | ~98 000 líneas de web · ~59 000 líneas de API |

**Comparar por nombre de tabla no sirve.** El sistema nació antes del kit y usa su propia nomenclatura (`quotations`, `contracts`, `parties`) en lugar de la del kit (`com_quotations`, `com_contracts`, `core_parties`): de las 165 tablas del kit solo 18 coinciden de nombre. Eso es la decisión del 2026-10-08 (el kit es guía, no plano), no un atraso. Por eso esta comparación se hizo por concepto y no por nombre.

Sí se adoptó la nomenclatura del kit en los módulos nuevos: `inv_items`, `inv_stock`, `inv_movements`, `inv_warehouses`, `inv_transfers`, `inv_transfer_lines`, `inv_counts`, `inv_count_lines`, `ast_assets`, `hr_payroll_exports`, `hr_sync_runs`, `hr_sync_unmatched`, `acc_journal_entries`, `acc_journal_lines`.

---

## 1. Los deltas de la v1.5, uno por uno

| Decisión | Estado | Comprobado en |
| --- | --- | --- |
| **D-39** Bolsas de horas | **Hecho.** `hour_banks` y `hour_bank_periods`; consumo, alerta de umbral, cierre con exceso facturable, pantalla propia y vista del portal | `2026_11_19_000100_hour_banks.php`, `/hour-banks*`, `/portal/hour-banks` |
| **D-40** Pagos masivos | **Hecho.** `payment_batches` y `payment_batch_items`; archivo del banco Telecrédito BCP, BBVA y CSV, aprobación por otra persona y confirmación por ítem | `2026_11_26_000100_payment_batches.php`, `PaymentBatchFileGenerator.php`, `/payment-batches*` |
| **D-42** Inventario | **Hecho, y bien protegido en la base.** Las 8 tablas del kit más `inv_reorder_notices`. Kárdex solo inserción (`REVOKE` real sobre `inv_movements`), stock nunca negativo por `CHECK`, costo promedio calculado por disparador de la base y no por la app, `REVOKE INSERT ON inv_stock FROM erp_app` | `2026_11_23_000100_inventory.php`, `/inventory/*` |
| **D-43** Contabilidad fuera del ERP | **No aplicado.** Ver sección 2 | — |
| **D-44** Personal básico | **Hecho.** `hr_employees` sin sueldo, régimen pensionario, fondo ni CUSPP; con `weekly_hours`, `hourly_cost` y `payroll_external_id`. `hr_payroll_exports` versionado con envío | `2026_11_16_000100_personal_module.php`, `/hr/payroll-exports*` |
| **D-45** SaaS de RRHH propio | **Hecho y completo contra el contrato.** Webhook `POST /webhooks/hr-saas` con firma HMAC y `throttle`, idempotencia por `external_version`, `hr_sync_runs`, `hr_sync_unmatched`, bandeja de emparejamiento (P-HRM-05), `FakeHrSaasGateway` para programar sin el otro lado y `HttpHrSaasGateway` para producción | `HrWebhookController.php`, `HrSaasSync.php`, `/hr/sync/*` |

**Decisiones que seguían abiertas en el kit:**

- **D-46** (formatos de pago masivo por banco): implementada a falta de validar los archivos con BCP y BBVA. Ya figura como pendiente propio.
- **D-47** (método de costeo): implementado como promedio ponderado por almacén, la propuesta del kit. Pendiente de confirmar con jefatura; ya figura como pendiente propio.
- **D-48** (contrato del payload con el SaaS contable): abierta, y **bloqueada por D-43**: mientras la contabilidad siga dentro del ERP no hay payload que acordar.

## 2. La única brecha grande: D-43

La v1.5 da D-43 por tomada: el ERP deja de tener contabilidad y pasa a publicar *hechos contables* al SaaS contable. Pide eliminar 8 tablas (`acc_accounts`, `acc_periods`, `acc_posting_rules`, `acc_journal_entries`, `acc_journal_lines`, `acc_ple_exports`, más las dos de planilla), retirar `/accounting/*`, renombrar el recurso de permisos `accounting` a `accounting_sync`, el módulo `ACCOUNTING` a `ACCOUNTING_SYNC`, y cambiar la pantalla P-ACC-07 por «Integración contable: hechos enviados al SaaS contable».

En el sistema sigue todo lo contrario, y a propósito:

- Viven `acc_journal_entries`, `acc_journal_lines`, `financial_accounts`, `budgets` y `budget_lines`.
- Viven las rutas `/journal-entries*`, `/ledger/trial-balance`, `/ledger/accounts/{code}`, `/financial-statements`, con asiento manual, extorno, periodos y cierre de ejercicio.
- Viven las pantallas Plan de cuentas, Libro diario, Mayor y balance de comprobación y Estados financieros.
- El módulo del plan se sigue llamando `CONTABILIDAD`.
- No existe `/accounting-sync/events`, ni `/accounting-sync/mapping`, ni `AccountingGateway`, ni la pantalla P-ACC-07.

Esto es coherente con lo que ya está escrito en [decisiones-y-pendientes.md](decisiones-y-pendientes.md): los asientos de activos fijos se concentraron en `AssetPosting` y los de inventario en `InventoryPosting` precisamente «para cambiarlos por el hecho contable si se decide D-43». Es decir: **el equipo trata D-43 como abierta y dejó el trabajo preparado para cuando se decida**, mientras el kit la da por cerrada. Antes de tocar nada hay que resolver esa discrepancia con quien entregó el kit.

Si se decide aplicarla, el trabajo está acotado: los dos puntos de asiento ya están aislados, falta el gateway, la bandeja de eventos de salida, la pantalla y acordar D-48.

## 3. Las 8 pantallas que no calzan exacto

Siete existen y funcionan, pero viven dentro de otra pantalla en vez de tener su propia ruta. Solo difiere la navegación.

| Pantalla del kit | Ruta que pide | Dónde está hoy |
| --- | --- | --- |
| P-OPS-04 Expediente del servicio | `/servicios-gestion/[id]` | Pestaña de `/projects/[id]` |
| P-OPS-08 Fases e hitos | `/servicios-gestion/[id]/plan` | Pestaña de `/projects/[id]` |
| P-OPS-09 Especialistas externos | `/servicios-gestion/[id]/especialistas` | Pestaña de `/projects/[id]` |
| P-OPS-10 Bitácora técnica | `/servicios-gestion/[id]/bitacora` | Pestaña de `/projects/[id]` |
| P-OPS-11 Solicitudes de cambio | `/servicios-gestion/cambios` | Pestaña de `/projects/[id]` |
| P-OPS-12 Informes al cliente | `/servicios-gestion/[id]/informes` | Pestaña de `/projects/[id]` |
| P-TRE-03 Pagos masivos | `/finanzas/pagos-masivos` | Pestaña de `/payables` (Cuentas por pagar) |

Las seis tablas de Gestión de Servicios existen: `project_phases`, `project_milestones`, `project_external_assignments`, `project_technical_logs`, `project_change_requests`, `project_reports`, con sus rutas `/projects/{project}/phases`, `/milestones`, `/external`, `/logs`, `/reports`.

**La única ausente es P-ACC-07 · Integración contable**, por lo de la sección 2.

## 4. Dos cosas concretas que conviene arreglar

### 4.1 El dump de esquema de la raíz está atrasado y el README apunta a él

Hay dos archivos con el mismo nombre:

| Archivo | Tablas | Estado |
| --- | --- | --- |
| `apps/api/database/schema_reference.sql` | 217 | **Al día.** Es el que carga el CI |
| `database/schema_reference.sql` | 120 | **Atrasado** a cerca del 2026-11-02 |

El de la raíz no tiene `inv_items`, `hour_banks`, `payment_batches`, `ast_assets`, `hr_payroll_exports` ni ninguna de las tablas de noviembre y diciembre, y tampoco trae filas de la tabla `migrations`. El paso 2 de instalación del [README](../README.md) manda restaurar **ese**: quien instale de cero siguiendo el README arranca sin doce módulos.

Además, [decisiones-y-pendientes.md](decisiones-y-pendientes.md) afirma que `schema_reference.sql` está «al día (se regenera con cada migración)». Eso vale para el de `apps/api`, no para el de la raíz.

Qué hacer: dejar un solo archivo (el de `apps/api`, que ya usa el CI), borrar o reemplazar el de la raíz, y corregir la ruta del README.

### 4.2 Cero `data-testid` en la web

El kit los llama «no negociables» y el informe del 2026-10-08 ya los marcaba como ausentes. Dos meses después siguen en **cero** en toda `apps/web/src`, así que ninguna prueba E2E del kit puede correr.

El riesgo es bajo porque el sistema tiene su propio E2E con Playwright desde el 2026-11-04 y corre en el CI. Lo que queda es que las pruebas del kit son especificación no ejecutable: sirven para leer, no para comprobar.

## 5. Lo técnico del kit que sigue sin adoptarse (y es decisión, no atraso)

Igual que en el informe anterior, por la decisión del 2026-10-08:

- Nomenclatura de tablas propia.
- Rutas en inglés (`/quotations`, `/actors`) y no en español.
- Respuestas sin el sobre `{data}` / `{data, meta}` del kit; errores en formato de Laravel.
- Listados con `search`, `sort` + `dir`, `filters` en lugar de `q`, `sort=-campo`, `filter[estado]`.
- Permisos por módulo (ver / gestionar / aprobar / exportar) en lugar de por recurso.
- Datos de demostración del kit (las dos empresas, `andina` y `pacifico`): no son cargables, los nombres de tabla no coinciden.

**Lo que sí se adoptó por partes:** el punto único de transición `/transitions` existe en los recursos nuevos — `/assets/{asset}/transitions`, `/counts/{count}/transitions`, `/transfers/{transfer}/transitions`, `/hour-banks/{hourBank}/transitions`, `/tenants/{tenant}/transitions` — aunque no hay tabla `state_transitions` y el resto de los módulos sigue con una ruta por acción. También están los middleware `idempotency` y `record.version`.

## 6. Lo que no se verificó

- **No se comprobaron los criterios de aceptación de las 206 historias una por una.** Esta comparación midió tablas, rutas y pantallas. Para lo primero haría falta ejecutar el sistema y sus pruebas.
- No se ejecutó la aplicación ni las pruebas para este informe.
- No se contaron las 140 reglas de negocio una por una; se verificaron las nuevas de la v1.5 (RN-INV de kárdex y stock, RN-HRM de sincronización, segregación en tomas y lotes).
- No se comparó el contrato `api/openapi.yaml` operación por operación: 504 contra 585 rutas no son comparables de frente porque la forma de las rutas difiere.
- No se revisó lo visual ni la accesibilidad.
