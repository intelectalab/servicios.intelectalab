<?php

namespace App\Modules\Assets\Support;

use App\Services\LocalTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Depreciación de los activos fijos (RN-AST-01, HU-JOB-DEPRECIATION).
 *
 * - Empieza el mes en que el activo entra en uso (o, si se importó con depreciación acumulada, el
 *   mes que se indicó) y nunca baja del valor residual.
 * - Línea recta: lo que falta depreciar entre los meses de vida que quedan. Al empezar es
 *   (costo − residual) ÷ vida útil; si después cambia la vida útil o el residual, el cálculo se
 *   corrige solo desde ese mes, sin tocar lo ya registrado.
 * - Saldo decreciente: el doble de la tasa mensual sobre el valor en libros, con tope en el
 *   residual. En el último mes de vida se deprecia todo lo que falte.
 * - Una línea por activo y mes, solo alta: correr dos veces el mismo mes no repite nada. Si un
 *   activo tiene meses atrasados (se registró tarde), la corrida los pone al día, mes por mes.
 * - Un activo dado de baja no se deprecia más; uno en reparación sigue depreciándose.
 */
class Depreciation
{
    /** Tipo de bien => [nombre, vida útil sugerida en meses, tope tributario anual (%), cuenta 33]. */
    public const CATEGORIES = [
        'COMPUTO' => ['Equipo de cómputo', 48, 25.0, '3361'],
        'VEHICULO' => ['Vehículos', 60, 20.0, '3341'],
        'MAQUINARIA' => ['Maquinaria y equipo', 120, 10.0, '3331'],
        'MOBILIARIO' => ['Muebles y enseres', 120, 10.0, '3351'],
        'HERRAMIENTA' => ['Herramientas', 120, 10.0, '3371'],
        'OTRO' => ['Otros bienes', 120, 10.0, '3369'],
    ];

    public const METHODS = ['STRAIGHT_LINE' => 'Línea recta', 'DECLINING_BALANCE' => 'Saldo decreciente'];

    public const STATES = ['ACTIVE' => 'En uso', 'IN_REPAIR' => 'En reparación', 'FULLY_DEPRECIATED' => 'Depreciado', 'DISPOSED' => 'Dado de baja'];

    public const DISPOSAL_TYPES = ['SALE' => 'Venta', 'CASUALTY' => 'Siniestro', 'OBSOLESCENCE' => 'Obsolescencia', 'DONATION' => 'Donación', 'THEFT' => 'Robo'];

    /** Tope de la proyección del cuadro (100 años). */
    private const MAX_MONTHS = 1200;

    public static function period(string $date): string
    {
        return substr(Carbon::parse($date)->toDateString(), 0, 7);
    }

    public static function nextPeriod(string $period): string
    {
        return Carbon::createFromFormat('Y-m-d', "{$period}-01")->addMonthNoOverflow()->format('Y-m');
    }

    public static function previousPeriod(string $period): string
    {
        return Carbon::createFromFormat('Y-m-d', "{$period}-01")->subMonthNoOverflow()->format('Y-m');
    }

    /** Meses entre dos periodos "YYYY-MM" (0 si son el mismo). */
    public static function monthsBetween(string $from, string $to): int
    {
        [$fy, $fm] = array_map('intval', explode('-', $from));
        [$ty, $tm] = array_map('intval', explode('-', $to));

        return ($ty - $fy) * 12 + ($tm - $fm);
    }

    /** El último día del periodo, "YYYY-MM-DD". */
    public static function periodEnd(string $period): string
    {
        return Carbon::createFromFormat('Y-m-d', "{$period}-01")->endOfMonth()->toDateString();
    }

    /** "2026-10" → "octubre 2026". */
    public static function periodLabel(string $period): string
    {
        $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'setiembre', 'octubre', 'noviembre', 'diciembre'];
        [$year, $month] = explode('-', $period);

        return $months[(int) $month - 1]." {$year}";
    }

    /** El mes que deprecia la tarea del día 1: el anterior al de hoy (Lima). */
    public static function lastClosedPeriod(): string
    {
        return self::previousPeriod(LocalTime::today()->format('Y-m'));
    }

    /** Tasa anual que resulta de la vida útil (100 % ÷ años). */
    public static function annualRate(int $lifeMonths): float
    {
        return round(1200 / max($lifeMonths, 1), 2);
    }

    /** Aviso si la tasa pasa el tope tributario de su tipo de bien (la diferencia no es deducible). */
    public static function taxWarning(string $category, int $lifeMonths): ?string
    {
        $cap = self::CATEGORIES[$category][2] ?? null;
        $rate = self::annualRate($lifeMonths);
        if ($cap === null || $rate <= $cap + 0.001) {
            return null;
        }
        $years = rtrim(rtrim(number_format(100 / $cap, 1, ',', ''), '0'), ',');

        return "La tasa anual ({$rate} %) pasa el tope tributario de ".self::CATEGORIES[$category][0]." ({$cap} %, {$years} años): la diferencia no es deducible para el impuesto a la renta.";
    }

    /** Depreciación de un mes, dado lo acumulado antes de ese mes. */
    public static function amountFor(object $asset, string $period, float $accumulated): float
    {
        $cost = (float) $asset->acquisition_cost;
        $pending = round($cost - (float) $asset->salvage_value - $accumulated, 2);
        if ($pending <= 0) {
            return 0.0;
        }
        $life = (int) $asset->useful_life_months;
        $remaining = $life - self::monthsBetween(self::period($asset->in_service_date), $period);
        if ($remaining <= 1) {
            return $pending;
        }
        $amount = $asset->method === 'DECLINING_BALANCE'
            ? round(($cost - $accumulated) * 2 / $life, 2)
            : round($pending / $remaining, 2);

        return max(0.0, min($amount, $pending));
    }

    /**
     * Cuadro de depreciación: lo registrado y la proyección hasta llegar al residual.
     *
     * @return array<int, array{period: string, amount: float, accumulated: float, book_value: float, projected: bool, run_id: ?string}>
     */
    public static function schedule(object $asset): array
    {
        $rows = [];
        $cost = (float) $asset->acquisition_cost;
        $lines = DB::table('ast_depreciation_lines')->where('asset_id', $asset->id)->orderBy('period')->get(['period', 'amount', 'accumulated_after', 'book_value_after', 'run_id']);
        foreach ($lines as $line) {
            $rows[] = ['period' => $line->period, 'amount' => (float) $line->amount, 'accumulated' => (float) $line->accumulated_after,
                'book_value' => (float) $line->book_value_after, 'projected' => false, 'run_id' => $line->run_id];
        }
        if ($asset->status === 'DISPOSED') {
            return $rows;
        }
        $accumulated = (float) $asset->accumulated_depreciation;
        $period = $asset->last_depreciated_period ? self::nextPeriod($asset->last_depreciated_period) : $asset->depreciation_from;
        for ($i = 0; $i < self::MAX_MONTHS; $i++) {
            $amount = self::amountFor($asset, $period, $accumulated);
            if ($amount <= 0) {
                break;
            }
            $accumulated = round($accumulated + $amount, 2);
            $rows[] = ['period' => $period, 'amount' => $amount, 'accumulated' => $accumulated, 'book_value' => round($cost - $accumulated, 2), 'projected' => true, 'run_id' => null];
            $period = self::nextPeriod($period);
        }

        return $rows;
    }

    /** Depreciación estimada del próximo mes por registrar (0 si ya no deprecia). */
    public static function nextAmount(object $asset): float
    {
        if ($asset->status === 'DISPOSED') {
            return 0.0;
        }
        $period = $asset->last_depreciated_period ? self::nextPeriod($asset->last_depreciated_period) : $asset->depreciation_from;

        return self::amountFor($asset, $period, (float) $asset->accumulated_depreciation);
    }

    /**
     * Deprecia hasta el mes indicado (incluido) los activos que estén atrasados: una corrida por mes,
     * con su asiento. Idempotente: lo ya registrado no se repite.
     *
     * @return array{periods: string[], assets: int, lines: int, amount: float}
     */
    public static function run(string $tenantId, string $upTo, ?string $userId, string $origin = 'MANUAL', ?string $assetId = null): array
    {
        return DB::transaction(function () use ($tenantId, $upTo, $userId, $origin, $assetId) {
            // Dos corridas a la vez en la misma empresa no se pisan.
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ["{$tenantId}:assets:depreciation"]);

            $assets = DB::table('ast_assets')->where('tenant_id', $tenantId)->where('status', '<>', 'DISPOSED')
                ->where('depreciation_from', '<=', $upTo)
                ->where(fn ($q) => $q->whereNull('last_depreciated_period')->orWhere('last_depreciated_period', '<', $upTo))
                ->whereColumn('accumulated_depreciation', '<', DB::raw('acquisition_cost - salvage_value'))
                ->when($assetId, fn ($q) => $q->where('id', $assetId))
                ->orderBy('code')->get();

            // Lo que toca a cada activo, mes por mes (cada mes depende de lo acumulado antes).
            $byPeriod = [];
            foreach ($assets as $asset) {
                $accumulated = (float) $asset->accumulated_depreciation;
                $period = $asset->last_depreciated_period ? self::nextPeriod($asset->last_depreciated_period) : $asset->depreciation_from;
                while ($period <= $upTo) {
                    $amount = self::amountFor($asset, $period, $accumulated);
                    if ($amount <= 0) {
                        break;
                    }
                    $accumulated = round($accumulated + $amount, 2);
                    $byPeriod[$period][] = [
                        'asset_id' => $asset->id, 'amount' => $amount, 'accumulated_after' => $accumulated,
                        'book_value_after' => round((float) $asset->acquisition_cost - $accumulated, 2), 'cost_center_id' => $asset->cost_center_id,
                    ];
                    $period = self::nextPeriod($period);
                }
            }
            ksort($byPeriod);

            $summary = ['periods' => [], 'assets' => 0, 'lines' => 0, 'amount' => 0.0];
            $touched = [];
            foreach ($byPeriod as $period => $lines) {
                $runId = (string) Str::uuid();
                DB::table('ast_depreciation_runs')->insert([
                    'id' => $runId, 'tenant_id' => $tenantId, 'period' => $period, 'origin' => $origin, 'created_by' => $userId,
                ]);
                $total = 0.0;
                foreach ($lines as $line) {
                    // La base comprueba el orden de los meses y el residual, y lleva el acumulado del activo.
                    DB::table('ast_depreciation_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'run_id' => $runId, 'period' => $period, ...$line]);
                    $total = round($total + $line['amount'], 2);
                    $touched[$line['asset_id']] = true;
                }
                $entryId = AssetPosting::depreciation($tenantId, $runId, $userId);
                DB::table('ast_depreciation_runs')->where('id', $runId)->update([
                    'assets_count' => count($lines), 'total_amount' => $total, 'journal_entry_id' => $entryId,
                ]);
                $summary['periods'][] = $period;
                $summary['lines'] += count($lines);
                $summary['amount'] = round($summary['amount'] + $total, 2);
            }
            $summary['assets'] = count($touched);

            return $summary;
        });
    }
}
