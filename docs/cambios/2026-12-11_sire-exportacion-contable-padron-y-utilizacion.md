# SIRE, exportación al sistema contable, consulta de padrón y utilización del equipo

Fecha: 2026-12-11. Rama: `mercado-sire-contable-padron-y-utilizacion`. Nada subido a GitHub.

Cuatro funciones que salieron de [analisis-de-mercado-y-brechas-comerciales.md](../analisis-de-mercado-y-brechas-comerciales.md): las tres que bloqueaban la venta en el Perú y la que estaba sin vender.

## 1. Exportación al sistema contable (CONCAR, CONTASIS, SISCONT)

El contador del cliente no trabaja en este sistema, trabaja en el suyo. Sin esta exportación, cada venta le exige al cliente cambiar de contador o digitar todo dos veces.

- `Modules/Accounting/Export/LedgerExportField` — catálogo de los 24 datos que puede llevar una fila.
- `Modules/Accounting/Export/LedgerExportFormats` — los layouts de CONCAR, CONTASIS, SISCONT y uno genérico, **declarados como datos**: el orden de columnas, el separador, el formato de fecha y de cifra y la forma de nombrar la moneda. Un formato es una lista ordenada de claves del catálogo, no código.
- `Modules/Accounting/Export/LedgerExporter` — una fila por línea de asiento, con el tercero y el comprobante que la originó.
- `Modules/Accounting/Export/AccountingExportSettings` — formato propio por empresa en `tenant_settings` (sin migración: la tabla ya existía y no la usaba nadie). Lo guardado manda sobre el preset, y se valida antes de guardarse porque viaja a `number_format` y a `Carbon::format`.
- `LedgerExportController` + pantalla **Contabilidad → Exportar al sistema contable**: vista previa de las primeras 25 filas, totales del debe y el haber, y armado del formato propio arrastrando columnas.

**Un error que se encontró y se corrigió antes de terminar.** La primera versión filtraba `status = 'POSTED'`. Pero `Ledger::reverse()` crea un asiento nuevo con las líneas invertidas y marca el original como `REVERSED`: ese filtro habría entregado el extorno **sin el asiento que extorna**, y el archivo no habría cuadrado. Salen todos los asientos del periodo, con el estado en su propia columna.

La cuadratura está garantizada por la base: hay un disparador diferido (`trg_acc_journal_lines_balanced`) que no deja confirmar un asiento descuadrado, y la exportación trae asientos completos. La bandera de la pantalla es una red, no algo de lo que dependa el resultado.

**Lo que falta:** validar los layouts de fábrica con un contador que use CONCAR. La primera exportación de cada cliente va al contador para que la revise, no para que la importe a ciegas.

## 2. SIRE: RVIE y RCE

Desde junio de 2026 todos los obligados a llevar el registro de ventas y el de compras los llevan en el SIRE.

- `Modules/Finance/Sire/SireLayout` — la estructura de los dos archivos, con **el nivel de comprobación de cada posición**: `OK` si el orden viene del texto del anexo oficial, `DED` si está deducido de fuentes secundarias.
- `Modules/Finance/Sire/SireFileName` — el nombre del archivo, las 33 posiciones. Esto sí está comprobado una por una, y es lo más fácil de equivocar: la SUNAT rechaza por un dígito sin decir cuál.
- `Modules/Finance/Sire/SireGenerator` — las líneas del periodo. Un comprobante anulado va con importes en 0.00 y no se omite, porque la propuesta de la SUNAT también lo trae. Avisa de las notas de crédito sin el comprobante que modifican y de los comprobantes en moneda extranjera sin tipo de cambio.
- `Modules/Finance/Sire/SireSettings` — constancia de que alguien cotejó el layout con la plantilla oficial.
- `SireController` + pantalla **Finanzas → SIRE**: vista previa de las líneas tal como van en el archivo, totales para cruzar con la propuesta de la SUNAT, y el formato posición por posición marcando qué está comprobado y qué no.

**Cotejo del layout, hecho el mismo día.** La primera versión de este lote tenía 14 de las 33 posiciones del RVIE deducidas y el RCE prácticamente entero. Se cotejó contra una segunda fuente independiente (`contaperu` 16.2.1, de PyPI, cuyo layout declara estar contrastado columna a columna contra una exportación real del SIRE y contra un RVIE y un RCE realmente presentados y aceptados en agosto de 2026) y **aparecieron cuatro errores**:

1. **Faltaba el ICBPER en la posición 24 del RVIE.** Eso corría «otros tributos», «total», «moneda» y «tipo de cambio» un lugar antes: el importe total habría caído en la columna de la moneda.
2. **El RCE tenía 28 campos y tiene 41** (37 informados más los 38 a 41, que el Anexo 11 pide vacíos, al revés que el Anexo 3 de ventas). Lleva tres parejas de base e IGV según a qué se destina la adquisición —gravadas, gravadas y no gravadas, y no gravadas—, el año de la DUA y la dependencia aduanera.
3. **La línea termina en pipe**, no solo separa con él. 33 campos sin ese pipe final, o los campos 34 a 40 mandados vacíos, devuelven el error 453 «la fila no cumple con la estructura».
4. **Los importes van en soles.** El registro de ventas y el de compras se llevan en moneda nacional: un comprobante en dólares se convierte por su tipo de cambio y la moneda original viaja en su columna. Se estaban escribiendo en la moneda del comprobante.

Y tres cosas menores que también se corrigieron: una nota de crédito se anota en negativo; la fecha de vencimiento va vacía salvo en los tipos que la exigen («una fecha de más es una validación de más»); y el texto se escribe en ASCII, sin las barras que prohíbe la tabla 12. Esto último **solo aplica al texto**: la primera versión del saneado lo aplicaba a todo y convertía «10/11/2026» en «10-11-2026», que es justo lo que la SUNAT rechaza. Ese error se encontró revisando la salida del comprobador, no leyendo el código.

Las dos fuentes coinciden ahora en las 33 posiciones del RVIE y las 41 del RCE, y cada posición lleva anotado de dónde sale su orden: `anexo` cuando lo confirman las dos, `contraste` cuando se apoya solo en la segunda.

Aun así el archivo se descarga marcado `POR-VALIDAR_` hasta que alguien de la empresa lo confirme en la pantalla: nadie de este lado abrió el Excel de la SUNAT. La pantalla muestra el formato posición por posición con esa marca. Corregir una posición es mover una línea en `SireLayout`.

### Lo que faltaba del SIRE, cerrado el mismo día

**La referencia de la nota de crédito (campos 29 a 32 del RVIE), sin migración.** Resultó que `invoices.related_invoice_id` ya existía y que la base **obliga** a que toda nota de crédito lo tenga, junto con su motivo (`invoices_credit_note_check`). Así que la referencia no había que guardarla: había que leerla. El generador une `invoices` consigo misma por ese enlace y toma la fecha, el tipo, la serie y el número del comprobante enlazado — de la misma fuente que los emitió, no de un número guardado en texto. El único aviso que queda es cuando el comprobante enlazado se quedó en borrador y todavía no tiene número.

**Y en el camino apareció un error que yo mismo había metido al corregir el layout.** Las notas de crédito se guardan **ya en negativo** desde que se crean (`InvoiceController`: `'subtotal' => -1 * $invoice->subtotal`), y yo les estaba aplicando el signo otra vez en el generador. Una nota de S/ 1 180 habría salido en **+1 180**, y el registro habría sumado la venta en lugar de restarla. Se vio al consultar la base con una nota de crédito real, no leyendo el código. Ahora los importes se escriben con el signo que ya traen, y si alguna llegara en positivo la pantalla avisa en lugar de corregirla sola.

**La marca de detracción (campo 38 del RCE).** Es una «D» en las filas sujetas al SPOT, según el Anexo 8 §8.4, y la propuesta de la SUNAT también las marca: mandarla vacía hacía que las dos no coincidieran justo en las filas que al contador le importan. Sale de `supplier_invoices.detraction_code` o `detraction_amount`, que el sistema ya calculaba para la cuenta por pagar. El RVIE no tiene esa columna en ninguno de sus 40 campos: la detracción es solo de compras.

**El IGV de la compra sale de su propia columna.** Estaba restando la base al total, lo que contaba como impuesto cualquier otro cargo del comprobante. `supplier_invoices.tax` existe, es `NOT NULL` y trae el IGV.

## 3. Consulta automática de RUC y DNI

- `Modules/Core/PartyLookup` — el patrón de proveedor del resto del sistema: interfaz, uno falso con documentos fijos (pruebas y demostración) y uno real. La dirección y los nombres de campo del proveedor se configuran, porque cada servicio peruano nombra distinto la razón social.
- `PartyLookupController` + el botón de búsqueda en el alta de organizaciones y personas (`ActorForm`).

Decisiones:

- **«No existe» y «el servicio no responde» son cosas distintas.** Un 404 es que el padrón no lo reconoce; un 503 es que no se sabe, y entonces la pantalla deja escribir los datos a mano en lugar de bloquear el alta.
- No sobreescribe lo que ya está escrito: si alguien corrigió la razón social a mano, la consulta no se la pisa.
- Avisa cuando el RUC está de baja o con domicilio no habido, sin bloquear: facturar o no es decisión del área contable.
- La respuesta queda en caché común a todas las empresas (un RUC es público) y el «no encontrado» también, para no pagar una consulta por cada tecleo.

**Para usarlo en producción** hay que contratar un servicio de consulta y llenar `PARTY_LOOKUP_URL_RUC`, `PARTY_LOOKUP_URL_DNI` y `PARTY_LOOKUP_TOKEN`, y revisar los nombres de campo de `config/party_lookup.php` contra la documentación del proveedor.

## 4. Reporte de utilización del equipo

Es el número con el que se dirige una empresa de servicios, y no salía de ningún otro reporte: rentabilidad mira el proyecto, productividad mira la orden de trabajo, y ninguno miraba a la persona.

```
disponibles  = (horas semanales / 7) x (días contratado en el periodo - ausencias aprobadas)
facturables  = horas aprobadas marcadas como facturables en el periodo
utilización  = facturables / disponibles
```

- Una fila por persona. Quien no cargó nada aparece con utilización en cero: el equipo desocupado es lo accionable, y el orden por omisión lo pone arriba.
- Solo cuentan las horas **aprobadas**, igual que para el costo. Las que faltan aprobar van en su columna, porque son las que todavía pueden mover el número.
- Las horas cargadas sin ficha de empleado se enlazan por usuario, o se perderían.
- La utilización del equipo se calcula sobre los totales, no como promedio de los porcentajes: así una persona a media jornada no pesa igual que una completa.
- **No descuenta feriados.** Los que el sistema guarda (`support_holidays`) cuelgan de un calendario de SLA y no de la jornada del equipo; elegir uno sería suponer cuál manda. La utilización real es algo mayor que la que muestra el reporte.

Cambio menor en el ayudante `kpi()`: acepta `higherIsBetter`, porque el formato `hours` asumía que bajar es bueno (sirve para el tiempo de atención) y en las horas facturables es al revés. Sin valor, la pantalla se comporta igual que antes.

Cambio menor en `AccessScope`: `applyByUserColumn()`, para que un listado que agrupa por persona respete el mismo alcance que el listado de horas. No cambia nada de lo que ya existía.

## Qué se comprobó y qué no

Se levantó un PostgreSQL 16 local y se cargó `apps/api/database/schema_reference.sql` (218 tablas) para correr el SQL de verdad:

- **Utilización:** la aritmética sale exacta en los cinco casos que se le pusieron — una ausencia a caballo entre octubre y noviembre que debe aportar solo 3 días, alguien que entró el 16 y debe prorratearse, horas de otro mes, horas rechazadas, y horas cargadas sin ficha de empleado. Ana: (48/7) × (30 − 3) = 185.14 disponibles, 100 facturables, 54.0 %. Luis: (24/7) × 15 = 51.43 disponibles, 40 facturables por enlace de usuario.
- **Exportación contable:** la consulta corre con el plan de la base y usa índices. Con cuatro asientos de prueba (venta en soles, compra en dólares, un asiento extornado y su extorno) devuelve 9 líneas y cuadra: 3 292.00 al debe y 3 292.00 al haber. La serie y el número se parten bien tanto de `invoices` (separados) como de `supplier_invoices` (juntos, `E001-456`).
- **SIRE:** el RVIE sale con 33 campos y 33 separadores (32 entre campos y el final), el RCE con 41 y 41. Un pipe dentro de una razón social se reemplaza por espacio, «CONSTRUCCIÓN & DISEÑO S.A.C. / AV. ESPAÑA» se escribe «CONSTRUCCION & DISENO S.A.C. - AV. ESPANA» conservando el «&», las fechas quedan en DD/MM/AAAA, una factura en dólares a 3.752 escribe 4427.36 en el total con «USD» y «3.752» en sus columnas, y una nota de crédito sale con la base, el IGV y el total en negativo. El nombre del archivo da las 33 posiciones exactas, incluido el caso sin movimiento y el identificador 080400 del RCE.
- **Web:** `npx tsc --noEmit` limpio y `npm run lint` con 0 errores y 20 advertencias, todas anteriores y en otros archivos.
- **PHP:** `php -l` sin errores en los 20 archivos tocados; los namespaces siguen PSR-4.

**Lo que no se pudo correr:** la suite de pruebas. El proyecto pide PHP 8.4 y el entorno tiene 8.3.6, y el repositorio de paquetes no trae php8.4. Quedan 60 pruebas nuevas sin ejecutar (`PartyLookupTest`, `UtilizationReportTest`, `LedgerExportTest`, `SireTest`).

## Al desplegar

- No hay migraciones nuevas: el formato contable propio y la constancia del SIRE usan `tenant_settings`.
- Correr `php artisan test`, sobre todo las cuatro clases nuevas.
- Si el VPS usa `config:cache`, regenerarla: hay un `config/party_lookup.php` nuevo.
- Cotejar el layout del SIRE con la plantilla oficial de la SUNAT y confirmarlo en la pantalla. Ya se cotejó contra una segunda fuente; falta el Excel.
- Mandarle al contador de un cliente real una exportación en formato CONCAR y ajustar el preset con lo que indique.
- Para la consulta de padrón, contratar el servicio y llenar las variables; mientras no se haga, queda en `fake` y reconoce solo los documentos de prueba.
