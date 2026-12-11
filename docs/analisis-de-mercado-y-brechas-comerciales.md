# Análisis del mercado de ERP para empresas de servicios y brechas comerciales

Fecha: 2026-12-11. Commit del sistema: `76a863d`. Mercado revisado: Perú, con la categoría internacional de PSA como referencia de producto.

Este informe no mira el sistema contra su documentación — eso es [comparacion-con-el-kit-v1.5.md](comparacion-con-el-kit-v1.5.md) — sino contra lo que un comprador peruano compara cuando decide. Son dos preguntas distintas: la primera es «¿está completo lo que prometimos?» y esta es «¿por qué nos elegirían?».

## En una frase

No falta producto: falta lo que bloquea la venta. Tres cosas puntuales cierran la puerta en el Perú (exportación al sistema contable, SIRE y consulta de RUC) y una ventaja real está sin vender (la utilización del equipo, que ningún competidor local puede mostrar).

## Qué compra el mercado peruano

Precios públicos de octubre a diciembre de 2026, para situar el producto:

| Proveedor | Precio publicado | Modelo |
| --- | --- | --- |
| ACSOFT | desde S/ 49 / mes | Por plan, con topes de usuarios y comprobantes |
| KELUA | S/ 99 · S/ 249 · S/ 599 / mes | Plan + usuarios, migración incluida |
| Adiasoft | S/ 150 · S/ 350 · S/ 750 / mes | Por plan |
| iGEA | S/ 240 / mes (S/ 2 400 / año) | Un solo plan, usuarios ilimitados |
| iSiore GO | desde US$ 150 / mes | Por plan |
| Defontana Perú | US$ 70 (2 usuarios) · US$ 180 (6 usuarios) | Por plan con tope |
| Odoo | US$ 24.90 a 61 por usuario / mes | Por usuario |
| SAP Business One | US$ 74 a 91 por usuario / mes | Por usuario |

Dos lecturas:

1. **El ERP local vende plan cerrado con usuarios ilimitados; el extranjero vende por usuario.** Si `saas_plans` cobra por usuario, al comprador le sale la cuenta contra SAP en lugar de contra iGEA, y pierde por precio una comparación que no era de precio.
2. **El corredor es S/ 100 a S/ 600 al mes.** Bajar a S/ 99 para pelear con los facturadores es perder el margen sin ganar la venta: ahí el comprador no está comparando un ERP.

Casi todos esos competidores están orientados a comercio: POS, almacenes, inventario, tienda virtual. Ninguno compite de verdad en servicios.

## Los tres bloqueadores de venta

### 1. Exportación a CONCAR, CONTASIS y SISCONT — *resuelto en este lote*

Era la brecha grave: no existía nada. El contador del cliente no trabaja en este sistema, trabaja en el suyo, donde lleva la cartera completa de sus clientes, y los programas más usados en el Perú son CONCAR, SISCONT y CONTASIS. Sin esa exportación, cada venta le exige al cliente cambiar de contador o digitar todo dos veces.

No es un extra: software de S/ 150 al mes lo ofrece con seis destinos en un desplegable.

Qué se construyó: `Modules/Accounting/Export` y la pantalla **Contabilidad → Exportar al sistema contable**. Toma los asientos que ya existen, los traduce al layout de cada sistema y los entrega con vista previa. El formato se declara como datos y se puede ajustar por empresa (`tenant_settings`), porque el layout cambia entre versiones y entre estudios contables: adaptar un cliente no necesita un despliegue.

Lo que **no** resuelve: los layouts de fábrica son un punto de partida, no la verdad. La primera exportación de cada cliente va al contador para que la revise, no para que la importe a ciegas.

### 2. SIRE (RVIE y RCE) — *resuelto en este lote, con una salvedad*

Desde junio de 2026 todos los contribuyentes obligados a llevar el Registro de Ventas e Ingresos y el Registro de Compras los llevan en el SIRE. La competencia lo usa como gancho de portada: Exactus abre su web preguntando si tu ERP se adecúa al SIRE.

Qué se construyó: `Modules/Finance/Sire` y la pantalla **Finanzas → SIRE**, que arma el archivo plano del RVIE y del RCE del periodo, con el nombre que exige la SUNAT.

**Actualización del 2026-12-11, después de cotejar el layout.** La primera versión tenía 14 de las 33 posiciones del RVIE deducidas y el RCE prácticamente entero. El cotejo contra una segunda fuente independiente —el paquete `contaperu` 16.2.1, cuyo layout dice estar contrastado columna a columna contra una exportación real del SIRE y contra un RVIE y un RCE realmente presentados y aceptados— **encontró cuatro errores**, dos de ellos graves:

1. Faltaba el **ICBPER** en la posición 24 del RVIE, y eso corría «otros tributos», «total», «moneda» y «tipo de cambio» un lugar antes. El importe total habría caído en la columna de la moneda.
2. El **RCE tenía 28 campos y tiene 41** (37 informados y 4 vacíos), con tres parejas de base e IGV según a qué se destina la adquisición, el año de la DUA y la dependencia aduanera.
3. **La línea termina en pipe**, no solo separa con él. Mandar 33 campos sin ese pipe final devuelve el error 453 «la fila no cumple con la estructura».
4. **Los importes van en soles**: el registro se lleva en moneda nacional, así que un comprobante en dólares se convierte por su tipo de cambio y la moneda original viaja en su columna. Se estaban escribiendo en la moneda del comprobante.

También se corrigieron tres cosas menores: una nota de crédito va en negativo, la fecha de vencimiento va vacía salvo en los tipos que la exigen, y el texto se escribe en ASCII sin las barras que prohíbe la tabla 12 — pero esa regla es solo para el texto, no para las fechas, que llevan sus barras como parte del formato.

Después del cotejo se cerró lo que quedaba abierto: la referencia del comprobante que modifica una nota de crédito (campos 29 a 32), que no necesitaba migración porque `related_invoice_id` ya existía y la base obliga a que esté; la marca de detracción del campo 38 del RCE, que el sistema ya podía afirmar; y un error propio que el cotejo destapó, porque las notas de crédito se guardan ya en negativo y el generador les estaba aplicando el signo otra vez.

Las dos fuentes ahora coinciden en las 33 posiciones del RVIE y las 41 del RCE. Aun así el archivo se entrega marcado `POR-VALIDAR_` hasta que alguien de la empresa coteje el formato con la plantilla oficial ([cpe.sunat.gob.pe/estructura-de-archivos](https://cpe.sunat.gob.pe/estructura-de-archivos), Anexo N.º 3 para el RVIE y N.º 11 para el RCE): nadie de este lado abrió ese Excel. La pantalla muestra el formato posición por posición marcando qué confirman las dos fuentes y qué se apoya solo en la segunda. Corregir una posición es mover una línea en `SireLayout`.

### 3. Consulta automática de RUC y DNI — *resuelto en este lote*

No existía, y es la función más barata de construir y la más visible en una demostración: el evaluador escribe un RUC y espera que el nombre aparezca solo. ACSOFT la incluye en su plan básico de S/ 49 al mes. Que falte no hace ver el producto incompleto en lo técnico; lo hace ver incompleto en lo obvio.

Qué se construyó: `Modules/Core/PartyLookup` con el patrón de proveedor del resto del sistema (falso para pruebas y demostración, real contra el servicio que se contrate), y el botón de búsqueda en el alta de organizaciones y personas. Avisa cuando el padrón muestra el RUC de baja o con domicilio no habido, sin bloquear el alta. La respuesta queda en caché común a todas las empresas, porque un RUC es público y la consulta se paga.

## La ventaja que estaba sin vender

El sistema ya tenía el registro de horas con aprobación, bolsas de horas, costo horario, rentabilidad por proyecto, contratos con SLA, órdenes de trabajo con evidencia fotográfica y geolocalización, y portal del cliente. Eso es un PSA, y en el mundo la categoría se define por un número: la utilización facturable.

Faltaba justo ese número. Los siete reportes eran ventas, pipeline, cobranza, rentabilidad, SLA, renovaciones y operaciones — ninguno mira a la persona. Y los datos estaban: `time_entries` ya guarda `billable`, `hourly_cost` y el estado de aprobación.

Qué se construyó: el reporte **Utilización del equipo**, una fila por persona.

```
disponibles  = (horas semanales / 7) x (días contratado en el periodo - ausencias aprobadas)
facturables  = horas aprobadas marcadas como facturables en el periodo
utilización  = facturables / disponibles
```

Decisiones del cálculo:

- Solo cuentan las horas **aprobadas**, igual que para el costo. Las que están sin aprobar van en su propia columna, porque son las que todavía pueden mover el número.
- Quien no cargó nada **aparece** con utilización en cero: el equipo desocupado es justo lo que hay que ver.
- Una ausencia a caballo entre dos meses aporta solo los días del periodo, y quien entró a mitad del periodo se prorratea.
- La utilización del equipo se calcula sobre los totales y no como promedio de los porcentajes, para que una persona a media jornada no pese igual que una completa.
- **No descuenta feriados.** Los que el sistema guarda (`support_holidays`) cuelgan de un calendario de SLA, no de la jornada del equipo, y elegir uno sería suponer cuál manda. La utilización real es algo mayor que la que muestra el reporte.

Ese reporte es la mejor demostración que tiene el producto, porque es la que la competencia local no puede dar.

## Lo que no conviene construir ahora

| No | Por qué |
| --- | --- |
| POS y tienda virtual | Se pierde contra iGEA y no es el cliente de este producto |
| Guía de remisión | Solo si los clientes mueven materiales o equipos |
| MRP | No es el mercado |
| Agentes de IA | Gartner proyecta que el 40 % de las aplicaciones empresariales integrarán agentes de IA en 2026, frente a menos del 5 % en 2025, así que va a ser mesa de juego pronto; pero hoy una PYME peruana no paga más por eso y sí deja de comprar si no exportas a CONCAR |

## Pendiente de posicionamiento

- **Modelo de precio.** Decidir si el plan se cobra por usuario o cerrado. Afecta contra quién se compara el producto. *Lo definen las áreas encargadas; mientras tanto el sistema queda con precios de prueba.*
- **Depender de Nubefact.** Parte de la competencia vende explícitamente «sin depender de sistemas externos». Está bien para arrancar, pero es un costo variable y un argumento en contra que van a usar. Tenerlo presente para cuando el volumen justifique ser PSE.
- **Cotejar el layout del SIRE** con la plantilla oficial, una vez, y corregir `SireLayout` con lo que resulte. Ya se cotejó contra una segunda fuente y se corrigieron cuatro errores; falta el Excel de la SUNAT.
- **Validar los presets contables** con un contador real que use CONCAR, y ajustar los layouts de fábrica con lo que indique.

## Fuentes

- SUNAT, [Sistema Integrado de Registros Electrónicos (SIRE)](https://emprender.sunat.gob.pe/comprobantes-libros/registros-libros-electronicos/sistema-integrado-registros-electronicos-sire) y [estructura de archivos](https://cpe.sunat.gob.pe/estructura-de-archivos)
- Precios públicos de ACSOFT, KELUA, Adiasoft, iGEA, iSiore GO, Defontana Perú, Odoo y SAP Business One, octubre a diciembre de 2026
- Benchmark de SPI Research sobre utilización facturable en empresas de servicios profesionales
- `contaperu` 16.2.1 (PyPI), para cotejar el layout del SIRE: declara las fuentes oficiales por anexo y haber contrastado columna a columna contra archivos reales presentados y aceptados en agosto de 2026
