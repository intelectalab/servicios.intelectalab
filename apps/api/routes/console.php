<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Limpia de la base las sesiones (tokens) que ya vencieron hace más de un día.
Illuminate\Support\Facades\Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Cada madrugada, los ciclos vencidos de los servicios recurrentes dejan su evento facturable.
Illuminate\Support\Facades\Schedule::command('recurring:run-cycles')->dailyAt('05:00');

// Cada madrugada, las cotizaciones enviadas que pasaron su fecha de validez quedan Vencidas (RN-COM-05).
// Hora de Lima: a las 00:10 (05:10 UTC) la fecha UTC ya coincide con la de Perú.
Illuminate\Support\Facades\Schedule::command('quotations:expire')->dailyAt('00:10')->timezone('America/Lima');

// Cada madrugada, las credenciales del Vault cuya fecha de vencimiento pasó quedan Expiradas
// (la pantalla ya las muestra así desde que vencen; esto deja el cambio en la base y en auditoría).
Illuminate\Support\Facades\Schedule::command('credentials:expire')->dailyAt('00:15')->timezone('America/Lima');

// Cada minuto, los webhooks salientes pendientes y los reintentos que ya toca (Control → Integraciones).
// Sin solaparse: si un envío lento demora, el minuto siguiente no lo repite.
Illuminate\Support\Facades\Schedule::command('webhooks:deliver')->everyMinute()->withoutOverlapping(10);

// SaaS de RRHH: cambios recibidos que quedaron pendientes y envíos con reintentos.
Illuminate\Support\Facades\Schedule::command('hr-saas:process')->everyMinute()->withoutOverlapping(10);

// SUNAT: comprobantes que el proveedor recibió y SUNAT aún no resolvió, y bajas pendientes de
// ticket. Sin esto se quedarían pendientes para siempre: nada más vuelve a preguntar por ellos.
Illuminate\Support\Facades\Schedule::command('fiscal:poll')->everyFiveMinutes()->withoutOverlapping(15);

// SaaS contable (D-43): hechos contables pendientes de entregar, con reintentos. Solo trabaja en
// las empresas que tienen esa conexión activa.
Illuminate\Support\Facades\Schedule::command('accounting:sync')->everyMinute()->withoutOverlapping(10);

// Pasarelas de pago: pagos en línea que quedaron abiertos porque su aviso se perdió. Se le
// pregunta a la pasarela; preguntar no cobra dos veces.
Illuminate\Support\Facades\Schedule::command('payments:poll')->everyFiveMinutes()->withoutOverlapping(15);

// Avisos por fecha: contratos por vencer (que es también el aviso de renovación) y actividades del
// CRM pendientes de su fecha. Temprano, para que estén al abrir la jornada. No repite un aviso ya
// enviado, así que correrla de nuevo el mismo día no molesta a nadie.
Illuminate\Support\Facades\Schedule::command('reminders:run')->dailyAt('07:00')->timezone('America/Lima');

// Bolsas de horas: cierra los periodos vencidos (factura el exceso), abre el del día y revisa el umbral.
Illuminate\Support\Facades\Schedule::command('hour-banks:run')->dailyAt('00:20')->timezone('America/Lima');

// Tipo de cambio diario (INT-FX): SUNAT publica el del día por la mañana; se intenta a las 09:00
// y se reintenta a las 13:00 por si aún no estaba (no pisa lo que ya se guardó ese día).
Illuminate\Support\Facades\Schedule::command('exchange-rates:sunat')->dailyAt('09:00')->timezone('America/Lima');
Illuminate\Support\Facades\Schedule::command('exchange-rates:sunat')->dailyAt('13:00')->timezone('America/Lima');

// Cobranza automática (P-FIN-08): cada mañana aplica la escalera de reglas a las cuentas por cobrar
// con saldo; cada regla, una sola vez por cuenta (RN-FIN-17).
Illuminate\Support\Facades\Schedule::command('collections:run')->dailyAt('08:00')->timezone('America/Lima');

// Activos fijos (HU-JOB-DEPRECIATION): el día 1 de cada mes deprecia el mes anterior con su asiento.
Illuminate\Support\Facades\Schedule::command('assets:depreciate')->monthlyOn(1, '01:00')->timezone('America/Lima');

// Inventario (HU-JOB-INV-REORDER): cada mañana avisa los artículos bajo su mínimo, una vez por artículo, almacén y día.
Illuminate\Support\Facades\Schedule::command('inventory:reorder')->dailyAt('07:30')->timezone('America/Lima');

// SLA de tickets (HU-JOB-SLA): cada minuto avisa una sola vez los que entran en riesgo y los que vencen.
Illuminate\Support\Facades\Schedule::command('sla:watch')->everyMinute()->withoutOverlapping(10);

// Copias de datos de las empresas (Configuración → Respaldo y mantenimiento): genera las que quedaron
// en cola, marca como fallidas las que se cortaron y borra el archivo de las vencidas.
Illuminate\Support\Facades\Schedule::command('tenant-backups:maintain')->everyMinute()->withoutOverlapping(60);

// Errores del sistema (consola): borra los cerrados hace 90 días y los que no se repiten desde hace 180.
Illuminate\Support\Facades\Schedule::call(fn () => \App\Modules\Subscription\Support\PlatformErrors::prune())->name('platform-errors:prune')->dailyAt('03:40')->timezone('America/Lima');
