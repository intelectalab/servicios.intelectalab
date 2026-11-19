<?php

namespace App\Modules\Services\Support;

use App\Modules\Finance\Models\BillableEvent;
use App\Modules\Finance\Support\Billing;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bolsas de horas (kit v1.5, D-39).
 *
 * - Periodos de calendario (mes, trimestre o año), recortados al inicio y fin de la bolsa. Cada
 *   periodo trae las horas por periodo completas.
 * - RN-COM-19: las horas aprobadas de las OT y los proyectos del servicio contratado se descuentan
 *   del periodo abierto que les corresponde por fecha (o del periodo actual, si el suyo ya cerró).
 *   Al llegar al umbral se avisa al responsable y al cliente (aviso en su portal), una vez por periodo.
 * - RN-COM-20: al cerrar el periodo, el exceso (usadas − incluidas − arrastradas) queda como evento
 *   facturable HOUR_BANK_OVERAGE (uno por periodo), y el saldo no usado pasa al siguiente periodo si
 *   la bolsa arrastra, hasta el tope.
 */
class HourBanks
{
    public const FREQUENCIES = ['MONTHLY' => 'Mensual', 'QUARTERLY' => 'Trimestral', 'YEARLY' => 'Anual'];

    public const ROLLOVER = ['NONE' => 'No se arrastra', 'NEXT_PERIOD' => 'Al periodo siguiente'];

    public const STATES = ['ACTIVE' => 'Vigente', 'SUSPENDED' => 'Suspendida', 'CLOSED' => 'Cerrada'];

    /** Límites de calendario y etiqueta del periodo que contiene la fecha, recortados a la bolsa. */
    public static function bounds(object $bank, string $date): ?array
    {
        if ($date < $bank->starts_on || ($bank->ends_on && $date > $bank->ends_on)) {
            return null;
        }
        $day = Carbon::parse($date);
        [$start, $end, $label] = match ($bank->frequency) {
            'QUARTERLY' => [$day->copy()->firstOfQuarter(), $day->copy()->lastOfQuarter(), $day->year.'-T'.$day->quarter],
            'YEARLY' => [$day->copy()->startOfYear(), $day->copy()->endOfYear(), (string) $day->year],
            default => [$day->copy()->startOfMonth(), $day->copy()->endOfMonth(), $day->format('Y-m')],
        };
        $start = max($start->toDateString(), $bank->starts_on);
        $end = $bank->ends_on ? min($end->toDateString(), $bank->ends_on) : $end->toDateString();

        return [$start, $end, $label];
    }

    /** El periodo que contiene la fecha; lo crea (con el saldo arrastrado del anterior) si no existe. */
    public static function periodFor(object $bank, string $date): ?object
    {
        $bounds = self::bounds($bank, $date);
        if (! $bounds) {
            return null;
        }
        [$start, $end, $label] = $bounds;
        $period = DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('period_start', $start)->first();
        if ($period) {
            return $period;
        }
        $previous = DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('period_end', '<', $start)
            ->orderByDesc('period_end')->first();
        $rolledIn = $previous && $previous->status === 'CLOSED' && Carbon::parse($previous->period_end)->addDay()->toDateString() === $start
            ? (float) $previous->hours_rolled_out : 0;
        DB::table('hour_bank_periods')->insertOrIgnore([
            'tenant_id' => $bank->tenant_id, 'hour_bank_id' => $bank->id, 'period' => $label, 'period_start' => $start, 'period_end' => $end,
            'hours_included' => $bank->hours_per_period, 'hours_rolled_in' => $rolledIn, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('period_start', $start)->first();
    }

    /** Servicio contratado de unas horas: el de su OT o el de su proyecto. */
    public static function contractedServiceOf(object $entry): ?string
    {
        if ($entry->work_order_id) {
            return DB::table('work_orders')->where('id', $entry->work_order_id)->value('contracted_service_id');
        }
        if ($entry->project_id) {
            return DB::table('projects')->where('id', $entry->project_id)->value('contracted_service_id');
        }

        return null;
    }

    /** RN-COM-19: descuenta unas horas aprobadas de la bolsa de su servicio (si tiene una vigente). */
    public static function assign(object $entry, ?string $userId = null): ?object
    {
        $contracted = self::contractedServiceOf($entry);
        if (! $contracted) {
            return null;
        }
        $bank = DB::table('hour_banks')->where('tenant_id', $entry->tenant_id)->where('contracted_service_id', $contracted)
            ->where('status', 'ACTIVE')->first();
        if (! $bank) {
            return null;
        }
        $date = Carbon::parse($entry->started_at)->setTimezone('America/Lima')->toDateString();
        $period = self::periodFor($bank, $date);
        if (! $period) {
            return null;
        }
        if ($period->status === 'CLOSED') {
            // Horas aprobadas tarde: van al periodo actual (el suyo ya se facturó).
            $period = self::periodFor($bank, LocalTime::today()->toDateString());
            if (! $period || $period->status === 'CLOSED') {
                return null;
            }
        }
        DB::table('time_entries')->where('id', $entry->id)->update(['hour_bank_period_id' => $period->id]);
        self::recount($period->id);
        self::checkAlert($bank, $period->id, $userId);

        return DB::table('hour_bank_periods')->where('id', $period->id)->first();
    }

    /** Horas usadas del periodo = suma de las horas aprobadas asignadas. */
    public static function recount(string $periodId): void
    {
        $used = (float) DB::table('time_entries')->where('hour_bank_period_id', $periodId)->where('status', 'APPROVED')->sum('hours');
        DB::table('hour_bank_periods')->where('id', $periodId)->where('status', 'OPEN')->update(['hours_used' => round($used, 2)]);
    }

    /** Aviso de umbral: al responsable y al cliente, una sola vez por periodo. */
    public static function checkAlert(object $bank, string $periodId, ?string $userId): void
    {
        $period = DB::table('hour_bank_periods')->where('id', $periodId)->first();
        if (! $period) {
            return;
        }
        $available = (float) $period->hours_included + (float) $period->hours_rolled_in;
        if ($period->alert_sent_at || $available <= 0 || (float) $period->hours_used < $available * (float) $bank->alert_pct / 100) {
            return;
        }
        $marked = DB::table('hour_bank_periods')->where('id', $periodId)->whereNull('alert_sent_at')->update(['alert_sent_at' => now()]);
        if (! $marked) {
            return;
        }
        $service = DB::table('services')->where('id', $bank->service_id)->value('name');
        $pct = (int) round((float) $period->hours_used / $available * 100);
        $text = "La bolsa de horas de {$service} ({$bank->code}) va en {$pct} % del periodo {$period->period}: "
            .self::hours((float) $period->hours_used).' de '.self::hours($available).'.';
        $recipients = array_values(array_filter([$bank->owner_user_id]));
        if ($recipients) {
            Notifier::send('hour_bank.alert', 'Bolsa de horas cerca del límite', $text, "/hour-banks/{$bank->id}", $recipients);
        }
        // Al cliente: aviso en su portal durante el periodo.
        DB::table('portal_notices')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $bank->tenant_id, 'customer_id' => $bank->customer_id,
            'body' => Str::limit($text.' Las horas adicionales se facturan al cierre del periodo.', 990, ''),
            'link' => '/portal/hour-banks', 'expires_at' => Carbon::parse($period->period_end)->endOfDay(), 'created_by' => $userId, 'created_at' => now(),
        ]);
        AuditLogger::log(tenantId: $bank->tenant_id, userId: $userId, action: 'hour_bank.alert', entityType: 'HourBank', entityId: $bank->id,
            afterData: ['period' => $period->period, 'used' => (float) $period->hours_used, 'available' => $available]);
    }

    /**
     * RN-COM-20: cierra el periodo. El exceso queda como evento facturable (uno por periodo) y el
     * saldo pasa al siguiente si la bolsa arrastra. Debe llamarse dentro de una transacción.
     */
    public static function close(object $bank, object $period, ?string $userId, bool $finalClose = false): object
    {
        $period = DB::table('hour_bank_periods')->where('id', $period->id)->lockForUpdate()->first();
        if ($period->status === 'CLOSED') {
            return $period;
        }
        self::recount($period->id);
        $period = DB::table('hour_bank_periods')->where('id', $period->id)->first();
        $available = round((float) $period->hours_included + (float) $period->hours_rolled_in, 2);
        $used = (float) $period->hours_used;
        $overage = round(max(0, $used - $available), 2);
        $rolledOut = ! $finalClose && $bank->rollover === 'NEXT_PERIOD' ? round(min(max(0, $available - $used), (float) $bank->max_rollover_hours), 2) : 0;

        $eventId = null;
        if ($overage > 0) {
            $existing = BillableEvent::ignoringAccessScope()->where('source_type', 'HOUR_BANK_OVERAGE')->where('source_id', $period->id)->first();
            if ($existing) {
                $eventId = $existing->id;
            } else {
                $service = DB::table('services')->where('id', $bank->service_id)->value('name');
                $base = round($overage * (float) $bank->overage_rate, 2);
                $event = BillableEvent::create([
                    'tenant_id' => $bank->tenant_id, 'source_type' => 'HOUR_BANK_OVERAGE', 'source_id' => $period->id,
                    'customer_id' => $bank->customer_id, 'contract_id' => $bank->contract_id,
                    'description' => Str::limit("Horas adicionales · {$service} · periodo {$period->period} · ".self::hours($overage).' × '.number_format((float) $bank->overage_rate, 2), 500, ''),
                    'base' => $base, 'amount' => Billing::withTax($base), 'currency' => $bank->currency, 'status' => 'PENDING',
                    'idempotency_key' => "hourbank:{$period->id}", 'owner_user_id' => $bank->owner_user_id, 'created_by' => $userId,
                    'branch_id' => $bank->branch_id,
                ]);
                $eventId = $event->id;
                AuditLogger::log(tenantId: $bank->tenant_id, userId: $userId, action: 'billable_event.create', entityType: 'BillableEvent', entityId: $event->id,
                    metadata: ['to' => 'PENDING', 'source' => 'HOUR_BANK_OVERAGE', 'amount' => (float) $event->amount, 'note' => "{$bank->code} · {$period->period}"]);
            }
        }

        DB::table('hour_bank_periods')->where('id', $period->id)->update([
            'overage_hours' => $overage, 'hours_rolled_out' => $rolledOut, 'status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $userId,
            'billable_event_id' => $eventId,
        ]);
        // Si el periodo siguiente ya existe (abierto), recibe el saldo arrastrado.
        $next = Carbon::parse($period->period_end)->addDay()->toDateString();
        DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('period_start', $next)->where('status', 'OPEN')
            ->update(['hours_rolled_in' => $rolledOut]);
        AuditLogger::log(tenantId: $bank->tenant_id, userId: $userId, action: 'hour_bank.period_close', entityType: 'HourBank', entityId: $bank->id,
            afterData: ['period' => $period->period, 'used' => $used, 'available' => $available, 'overage' => $overage, 'rolled_out' => $rolledOut]);

        return DB::table('hour_bank_periods')->where('id', $period->id)->first();
    }

    /**
     * Tarea diaria de la empresa (contexto ya puesto): cierra los periodos vencidos, abre el del día
     * y revisa el umbral. Devuelve cuántos periodos cerró.
     */
    public static function run(string $tenantId, ?string $userId = null): int
    {
        $today = LocalTime::today()->toDateString();
        $closed = 0;
        $banks = DB::table('hour_banks')->where('tenant_id', $tenantId)->where('status', '<>', 'CLOSED')->get();
        foreach ($banks as $bank) {
            DB::transaction(function () use ($bank, $today, $userId, &$closed) {
                $expired = DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('status', 'OPEN')
                    ->where('period_end', '<', $today)->orderBy('period_start')->get();
                foreach ($expired as $period) {
                    self::close($bank, $period, $userId);
                    $closed++;
                }
                if ($bank->status === 'ACTIVE') {
                    $current = self::periodFor($bank, $today);
                    if ($current && $current->status === 'OPEN') {
                        self::recount($current->id);
                        self::checkAlert($bank, $current->id, $userId);
                    }
                }
            });
        }

        return $closed;
    }

    /** Asigna a la bolsa nueva las horas aprobadas que ya había de su servicio desde que empieza. */
    public static function backfill(object $bank, ?string $userId): int
    {
        $entries = DB::table('time_entries as t')
            ->leftJoin('work_orders as w', 'w.id', '=', 't.work_order_id')
            ->leftJoin('projects as p', 'p.id', '=', 't.project_id')
            ->where('t.tenant_id', $bank->tenant_id)->where('t.status', 'APPROVED')->whereNull('t.hour_bank_period_id')
            ->where(fn ($q) => $q->where('w.contracted_service_id', $bank->contracted_service_id)->orWhere('p.contracted_service_id', $bank->contracted_service_id))
            ->where('t.started_at', '>=', Carbon::parse($bank->starts_on, 'America/Lima')->startOfDay()->utc())
            ->select('t.*')->get();
        foreach ($entries as $entry) {
            self::assign($entry, $userId);
        }

        return $entries->count();
    }

    public static function hours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.').' h';
    }
}
