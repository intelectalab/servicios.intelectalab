# Entrega al área de desarrollo

Fecha: 2026-12-11. Rama: `mercado-sire-contable-padron-y-utilizacion`, siete commits sobre `bbfb30e` (`main`): seis de trabajo y este documento. **Nada subido a GitHub.**

Este documento es el traspaso. Está escrito para quien continúe el trabajo, con o sin Claude, y dice tres cosas: qué quedó hecho, qué falta y cómo, y dónde están los hoyos en los que yo me caí para que nadie se vuelva a caer.

---

## 0. Lo primero: el código todavía no sale de ningún lado

La rama existe solo en el entorno donde se trabajó, que se limpia en unos días, y no se subió a GitHub por indicación expresa. **Antes de cualquier otra cosa hay que mover el código.** Dos formas:

1. **Subirlo a GitHub** (`git push -u origin mercado-sire-contable-padron-y-utilizacion`) y abrir el PR. Es lo normal, pero necesita la autorización que todavía no se dio.
2. **Pasar el paquete sin tocar GitHub**: se entregó un archivo `intelectaerp-sire-y-mercado.bundle` junto con este documento. Es un bundle de git, con los seis commits. Se usa así, desde un clon limpio del repositorio:

```bash
git clone https://github.com/intelectalab/servicios.intelectalab
cd servicios.intelectalab
git fetch /ruta/al/intelectaerp-sire-y-mercado.bundle mercado-sire-contable-padron-y-utilizacion:mercado-sire-contable-padron-y-utilizacion
git switch mercado-sire-contable-padron-y-utilizacion
git log --oneline bbfb30e..HEAD   # deben salir los siete commits
```

El procedimiento de arriba se probó: se clonó el repositorio en `bbfb30e`, se aplicó el bundle y llegaron los siete commits con todos los archivos.

Si el bundle se pierde, el trabajo se pierde. No hay otra copia.

---

## 1. Qué hay en la rama

Los seis commits de trabajo, 105 archivos, en orden (el séptimo es este documento):

| Commit | Qué trae |
| --- | --- |
| `62d42a8` | Informe de comparación contra el kit v1.5 (solo documentación) |
| `842b3b1` | Facturación electrónica con Nubefact, antivirus real con ClamAV, envío de hechos contables al SaaS contable, y pasarelas de pago del portal (Izipay, Mercado Pago, PayPal), con sus cuatro pantallas |
| `76a863d` | Un solo `schema_reference.sql`, mensajes de validación en castellano, avisos por fecha de contratos y actividades |
| `6102742` | SIRE, exportación de asientos a CONCAR/CONTASIS/SISCONT, consulta de RUC y DNI, reporte de utilización del equipo |
| `33b21d4` | Cotejo del layout del SIRE: cuatro errores corregidos |
| `30df072` | SIRE: referencia de la nota de crédito, marca de detracción del RCE, y el signo de la nota de crédito |

Cada uno tiene su entrada en [README.md](README.md) y su changelog en `docs/cambios/`. El razonamiento comercial detrás de los últimos tres está en [analisis-de-mercado-y-brechas-comerciales.md](analisis-de-mercado-y-brechas-comerciales.md).

**No hay migraciones nuevas en los últimos tres commits.** El formato contable propio de cada empresa y la constancia del cotejo del SIRE usan `tenant_settings`, que ya existía sin usarse. Sí hay dos migraciones en `842b3b1` (sincronización contable y pasarelas de pago).

---

## 2. Lo que falta, con instrucciones

Ordenado por lo que bloquea. Los tres primeros no los puede cerrar nadie de desarrollo solo.

### 2.1 Correr la suite de pruebas  ← **lo primero que hay que hacer**

**Nunca se ejecutó.** El proyecto pide PHP 8.4 y el entorno de trabajo tenía 8.3.6, sin paquete de 8.4 disponible. Quedan **60 pruebas nuevas sin correr**:

| Archivo | Pruebas | Qué cubre |
| --- | --- | --- |
| `tests/Feature/PartyLookupTest.php` | 11 | Consulta de RUC y DNI |
| `tests/Feature/UtilizationReportTest.php` | 9 | Aritmética de la utilización |
| `tests/Feature/LedgerExportTest.php` | 11 | Exportación contable |
| `tests/Feature/SireTest.php` | 29 | Formato del RVIE y del RCE |

```bash
cd apps/api && composer install && php artisan test
```

Priorizar, en este orden:

1. `SireTest` y `LedgerExportTest`, porque escriben archivos que van a la SUNAT y al contador.
2. **`PaymentApplication`**, del commit `842b3b1`: ahí se extrajo lógica de dinero que ya funcionaba (`PaymentController`) para compartirla con las pasarelas. Es el cambio de mayor riesgo de toda la rama, porque toca una ruta de cobros que ya estaba en producción. Correr todo lo de `Finance`, no solo lo nuevo.

Lo que sí se verificó, y cómo, está en la sección 4.

### 2.2 Cotejar el layout del SIRE con la plantilla oficial  ← necesita una persona con el Excel

Es la única cosa que le falta al SIRE para quedar cerrado, y son minutos.

1. Bajar las plantillas de <https://cpe.sunat.gob.pe/estructura-de-archivos>: **Anexo N.º 3** para el RVIE y **Anexo N.º 11** para el RCE.
2. Abrir en el sistema **Finanzas → SIRE**, elegir el libro y pulsar «Ver el formato campo por campo». La pantalla lista las posiciones con una marca: «Del anexo» cuando dos fuentes independientes confirman el orden, «Por contraste» cuando solo lo respalda la segunda.
3. Comparar posición por posición contra el Excel. Si algo está movido, **corregir `app/Modules/Finance/Sire/SireLayout.php`**: es un arreglo de `posición => [clave, origen, nota]` y no hay lógica que dependa del orden. Mover una línea alcanza.
4. Cuando cuadre, pulsar «Ya lo cotejé con la plantilla oficial». Desde ahí el archivo deja de descargarse con el prefijo `POR-VALIDAR_`.

De dónde salió el layout actual, y por qué hay dos niveles de confianza, está en la cabecera de `SireLayout.php`. Resumen: 19 posiciones del RVIE salen del texto oficial de los anexos; el resto se cotejó contra `contaperu` 16.2.1 (PyPI), cuyo layout declara estar contrastado columna a columna contra archivos reales presentados y aceptados en agosto de 2026. Las dos fuentes coinciden en todo.

### 2.3 Validar los presets contables con un contador  ← necesita un contador

Los layouts de CONCAR, CONTASIS y SISCONT que trae el sistema son un **punto de partida**, no la verdad: cada uno cambia entre versiones y cada estudio contable suele tenerlos retocados.

1. Abrir **Contabilidad → Exportar al sistema contable**, elegir un periodo con movimiento y el formato **Genérico**, que trae todas las columnas con su nombre en castellano.
2. Mandárselo al contador de un cliente real con una sola pregunta: en qué formato lo necesita.
3. Con la respuesta, ajustar desde «Ajustar el formato»: orden de columnas, separador, formato de fecha y de cifra, y cómo se nombra la moneda. **Lo que se guarde ahí es por empresa y manda sobre el preset**, así que adaptar un cliente no necesita desplegar.
4. Si un formato resulta mal para todos, ahí sí corregir el preset de fábrica en `app/Modules/Accounting/Export/LedgerExportFormats.php`, que también es declarativo.

### 2.4 Contratar lo que el sistema ya sabe usar

| Qué | Para qué | Qué hay que hacer |
| --- | --- | --- |
| Servicio de consulta de padrón | Que el RUC y el DNI se completen solos | Llenar `PARTY_LOOKUP_URL_RUC`, `PARTY_LOOKUP_URL_DNI`, `PARTY_LOOKUP_TOKEN` y poner `PARTY_LOOKUP_DRIVER=http`. **Revisar los nombres de campo de `config/party_lookup.php`** contra la documentación del proveedor: cada servicio peruano nombra distinto la razón social, y por eso el mapa es configurable. Mientras siga en `fake`, reconoce solo unos documentos de prueba |
| Nubefact | Emitir de verdad a SUNAT | Contratar y cargar la URL y el token en Facturación electrónica. Confirmar el formato de `fecha_de_emision` durante la homologación: está en `d-m-Y` y `NubefactProvider` tiene anotada la alternativa |
| Izipay, Mercado Pago, PayPal | Cobrar desde el portal | Credenciales por pasarela en su pantalla |
| ClamAV | Antivirus real de adjuntos | `apt install clamav-daemon clamav-freshclam`, poner `DOCUMENTS_ANTIVIRUS=clamav`, y correr `php artisan documents:rescan` para revisar lo que entró con el simulado |

### 2.5 Decisiones de negocio pendientes

| Qué | Estado |
| --- | --- |
| **Modelo de precio** | Sin definir, y los planes quedan con **precios de prueba** a propósito. Lo definen las áreas encargadas. Importa más de lo que parece: si se cobra por usuario, el comprador compara contra SAP; si se cobra por plan cerrado, compara contra los ERP locales. El corredor peruano es S/ 100 a S/ 600 al mes, casi siempre con usuarios ilimitados |
| **Dominio** | Ver la sección 3, que tiene una contradicción que conviene resolver antes de desplegar |
| **Fecha de inicio de la garantía** | `warranty_policies` guarda la duración en días, pero no hay de dónde contarla. Decidir si corre desde el cierre de la orden de trabajo, la emisión del comprobante o la conformidad del cliente. Es una decisión más una migración |
| D-29, D-46, D-47, D-48, D-43 | Siguen abiertas en [decisiones-y-pendientes.md](decisiones-y-pendientes.md) |

### 2.6 Al desplegar

- Correr las dos migraciones de `842b3b1` y regenerar `apps/api/database/schema_reference.sql`.
- Si el VPS usa `config:cache`, **regenerarla**: cambió el valor por omisión de `APP_LOCALE` y hay un `config/party_lookup.php` nuevo.
- Revisar las seis pantallas nuevas en el navegador: pasarelas de pago, sincronización contable, exportación al sistema contable, SIRE, el reporte de utilización, y el modal de pago del portal.
- Confirmar la ruta de la librería `kr-payment-form` de Izipay en el portal.

---

## 3. La consulta del dominio

**La arquitectura está decidida; el nombre, formalmente no.** Y hay una contradicción en el repositorio que conviene cerrar antes de desplegar.

Lo decidido (2026-10-08, ver `cambios/2026-10-08_dos-dominios-landing-y-sistema.md`): la página pública y el sistema viven en **dominios distintos**, con un solo proyecto web. `proxy.ts` decide según `SITE_URL` y `APP_URL`; sin esas variables todo cae en un dominio. En local son `localhost:3000` y `app.localhost:3000`.

Lo que dice el pendiente, en [decisiones-y-pendientes.md](decisiones-y-pendientes.md): *«Falta elegir el dominio real.»*

Lo que el código ya da por elegido, en la landing y en el guion del video:

| Dónde | Qué dice |
| --- | --- |
| `apps/web/src/app/(marketing)/page.tsx` | `intelectaerp.com` en el pie, `app.intelectaerp.com/finanzas/rentabilidad` en el ejemplo de pantalla |
| Misma landing, contacto y legales | `ventas@intelectaerp.com`, `privacidad@intelectaerp.com`, «el texto completo se publica en intelectaerp.com/legal» |
| `apps/web/src/components/superadmin/blog/BlogEditor.tsx` | El enlace de cada artículo se muestra como `intelectaerp.com/blog/…` |
| `scripts/generate_demo_video.py` | Las cuatro URLs del video son `app.intelectaerp.com/...` |
| `apps/api/.env.example`, `apps/web/.env.example` | Siguen en `localhost` |

O sea: **la landing, los correos de contacto y el video ya venden `intelectaerp.com`, pero el pendiente sigue abierto y la configuración sigue en localhost.** Dos salidas, y cualquiera sirve siempre que se elija:

1. **Confirmar `intelectaerp.com`**: registrar el dominio si no está, apuntar `SITE_URL=https://intelectaerp.com` y `APP_URL=https://app.intelectaerp.com`, crear los buzones `ventas@` y `privacidad@` (el de privacidad no es decorativo: lo exige la Ley 29733, que la propia landing cita), y cerrar el pendiente.
2. **Elegir otro nombre**: entonces hay que cambiar la landing, los dos correos, el `BlogEditor` y el guion del video, porque hoy dicen otra cosa.

Lo que no conviene es desplegar así, con el texto público prometiendo un dominio y la configuración apuntando a otro.

---

## 4. Qué se verificó y cómo (para no repetir trabajo)

Sin poder correr la suite, se verificó por otros medios. Esto es lo que ya está comprobado y no hace falta volver a comprobar a mano:

**Se levantó un PostgreSQL 16 local y se cargó `apps/api/database/schema_reference.sql`** (218 tablas), para correr el SQL de verdad contra el esquema real. Es un truco útil y se puede repetir:

```bash
initdb -D /tmp/pgdata -A trust -U postgres
pg_ctl -D /tmp/pgdata -o "-k /tmp -p 5433 -c listen_addresses=''" start
psql -h /tmp -p 5433 -U postgres -c "CREATE ROLE erp_user LOGIN SUPERUSER;" \
  -c "CREATE ROLE erp_app LOGIN;" -c "CREATE ROLE erp_platform LOGIN;" \
  -c "CREATE ROLE erp_console LOGIN;" -c "CREATE DATABASE erp OWNER erp_user;"
psql -h /tmp -p 5433 -U postgres -d erp -f apps/api/database/schema_reference.sql
```

Con eso se comprobó:

- **Utilización:** la aritmética sale exacta en cinco casos límite — una ausencia a caballo entre octubre y noviembre que debe aportar solo 3 días, alguien que entró el 16 y debe prorratearse, horas de otro mes, horas rechazadas, y horas cargadas sin ficha de empleado. Ana: (48/7) × (30 − 3) = 185.14 disponibles, 100 facturables, 54.0 %. Luis: (24/7) × 15 = 51.43 disponibles y 40 facturables enlazadas por usuario.
- **Exportación contable:** la consulta usa índices. Con cuatro asientos de prueba (venta en soles, compra en dólares, un asiento extornado y su extorno) devuelve 9 líneas y cuadra: 3 292.00 al debe y 3 292.00 al haber.
- **SIRE:** el RVIE sale con 33 campos y 33 separadores (32 entre campos y el pipe final), el RCE con 41 y 41. Una factura de US$ 1 180 a 3.752 escribe 4427.36 con «USD» y «3.752» en sus columnas. Una nota de crédito sale en negativo y con `10/11/2026 | 01 | F001 | 123` en los campos 29 a 32. Una compra con código de detracción 037 lleva «D» en el 38. El nombre del archivo da las 33 posiciones exactas.
- **Web:** `npx tsc --noEmit` limpio y `npm run lint` con 0 errores y 20 advertencias, todas anteriores y en otros archivos.
- **PHP:** `php -l` sin errores en todo lo tocado, y los namespaces siguen PSR-4.

**`npm run build` falla**, y no es por estos cambios: no puede bajar las tipografías de Google Fonts desde el entorno de trabajo. Se comprobó guardando `apps/web` y reconstruyendo: falla igual. En un entorno con salida a internet debería pasar.

---

## 5. Los hoyos en los que me caí

Esto es lo más útil de todo el documento, y la razón por la que vale leerlo antes de tocar el código. Cada uno es un error que cometí y que la base de datos, o una verificación, destapó.

**La base de datos sabe más que la documentación.** Varias veces me corrigió: un disparador diferido (`trg_acc_journal_lines_balanced`) impide que exista un asiento descuadrado, las cuentas del diario tienen que ser imputables (`7011` no existe; la de ingresos es `7041`), `invoices_credit_note_check` obliga a que toda nota de crédito tenga su enlace y su motivo, y `users` no tiene `tenant_id` porque la relación va por `tenant_users`. **Conviene consultar el esquema antes de suponer.**

**El filtro por estado `POSTED` en la exportación contable era un error silencioso.** `Ledger::reverse()` crea un asiento nuevo invertido y marca el original como `REVERSED`. Filtrar por `POSTED` entregaba el extorno **sin el asiento que extorna**, y el archivo no cuadraba. Salen todos, con el estado en su columna.

**Las notas de crédito ya se guardan en negativo.** `InvoiceController` las crea con `'subtotal' => -1 * $invoice->subtotal`. Al corregir el layout del SIRE les apliqué el signo otra vez, y una nota de S/ 1 180 habría salido en **+1 180**: el registro habría sumado la venta en lugar de restarla. Mi propia prueba tenía la misma suposición equivocada. **Si se toca el signo de algo, hay que mirar cómo se guarda.**

**La regla de sanear texto no va en todos los campos.** La tabla 12 del SIRE prohíbe `/` y `\` en el texto, y yo la apliqué a toda la línea: las fechas salían `10-11-2026` en lugar de `10/11/2026`, que es justo lo que la SUNAT rechaza. Solo los campos de texto libre se sanean; están listados en `SireLayout::TEXT_FIELDS`.

**Deducir un layout a partir de fuentes secundarias no alcanza.** La primera versión del SIRE tenía 14 de las 33 posiciones del RVIE deducidas y el RCE entero. El cotejo contra una segunda fuente encontró cuatro errores, dos graves: faltaba el ICBPER en la posición 24 (lo que corría el total a la columna de la moneda) y el RCE tenía 28 campos cuando tiene 41. **Para un archivo que se presenta a la SUNAT, dos fuentes que coincidan es el mínimo.**

**Y uno de criterio, no de código:** al principio llamé «interfaz vacía» a la facturación electrónica, cuando el seam ya estaba construido y probado. Leer de más antes de concluir sale más barato que corregir una conclusión.

---

## 6. Dónde está cada cosa

| Qué | Dónde |
| --- | --- |
| SIRE | `apps/api/app/Modules/Finance/Sire/` · pantalla `apps/web/src/components/dashboard/finance/Sire.tsx` |
| Exportación contable | `apps/api/app/Modules/Accounting/Export/` · pantalla `.../accounting/LedgerExport.tsx` |
| Consulta de padrón | `apps/api/app/Modules/Core/PartyLookup/` · botón en `.../actors/ActorForm.tsx` |
| Utilización | `ReportController::utilizacion()` y `kpisUtilizacion()` · columnas en `.../reports/ReportsView.tsx` |
| Pasarelas de pago | `apps/api/app/Modules/Finance/Gateways/` · pantallas `PaymentGateways.tsx` y `PortalPayModal.tsx` |
| Sincronización contable | `apps/api/app/Modules/Accounting/Sync/` · pantalla `AccountingSync.tsx` |
| Antivirus | `apps/api/app/Modules/Documents/Antivirus/ClamAvScanner.php` |
| Facturación electrónica | `apps/api/app/Modules/Finance/Fiscal/Providers/NubefactProvider.php` |

Las decisiones y lo que sigue abierto, en [decisiones-y-pendientes.md](decisiones-y-pendientes.md). El índice de toda la documentación, en [README.md](README.md).
