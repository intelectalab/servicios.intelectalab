<?php

namespace App\Console\Commands;

use App\Modules\Assets\Support\Depreciation;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * HU-JOB-DEPRECIATION: el día 1 de cada mes, en cada empresa con Activos fijos, deprecia el mes
 * anterior (y pone al día los meses atrasados) con su asiento. Correrla dos veces no repite nada.
 */
class DepreciateAssets extends Command
{
    protected $signature = 'assets:depreciate {--period= : Mes a depreciar (AAAA-MM); por defecto, el anterior}';

    protected $description = 'Deprecia los activos fijos del mes anterior (una línea por activo y mes) y deja su asiento';

    public function handle(): int
    {
        $period = (string) ($this->option('period') ?: Depreciation::lastClosedPeriod());
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $this->error('El mes debe tener la forma AAAA-MM.');

            return self::FAILURE;
        }
        $tenants = DB::table('tenants')->where('status', 'ACTIVE')->orderBy('created_at')->pluck('id');
        $total = ['assets' => 0, 'amount' => 0.0];
        foreach ($tenants as $tenantId) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);
                $enabled = DB::table('tenant_modules')->where('tenant_id', $tenantId)->whereRaw("upper(module_code) = 'ACTIVOS'")->where('enabled', true)->exists();
                if (! $enabled || ! DB::table('ast_assets')->where('tenant_id', $tenantId)->where('status', '<>', 'DISPOSED')->exists()) {
                    continue;
                }
                request()->attributes->set('tenant_id', (string) $tenantId);
                $summary = Depreciation::run((string) $tenantId, $period, null, 'SCHEDULE');
                if ($summary['lines'] > 0) {
                    AuditLogger::log(tenantId: (string) $tenantId, userId: null, action: 'asset.depreciate', entityType: 'AssetDepreciation', entityId: null,
                        metadata: ['note' => "Tarea mensual · hasta {$period}", 'periods' => $summary['periods'], 'assets' => $summary['assets'], 'amount' => $summary['amount']]);
                }
                $total['assets'] += $summary['assets'];
                $total['amount'] = round($total['amount'] + $summary['amount'], 2);
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');
        $this->info("Activos fijos: {$total['assets']} activo(s) depreciado(s) hasta {$period} por S/ {$total['amount']}.");

        return self::SUCCESS;
    }
}
