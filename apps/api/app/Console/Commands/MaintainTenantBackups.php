<?php

namespace App\Console\Commands;

use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController;
use App\Services\TenantBackup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class MaintainTenantBackups extends Command
{
    protected $signature = 'tenant-backups:maintain';

    protected $description = 'Copias de datos de las empresas: genera las que quedaron en cola, cierra las interrumpidas y borra las vencidas';

    public function handle(): int
    {
        // Todas las empresas (también las bloqueadas: sus copias vencidas igual se borran).
        $tenants = DB::table('tenants')->orderBy('created_at')->get(['id', 'code']);
        $totals = ['run' => 0, 'stale' => 0, 'expired' => 0];

        foreach ($tenants as $tenant) {
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);
            try {
                foreach (TenantBackup::maintain() as $key => $count) {
                    $totals[$key] += $count;
                }
            } catch (Throwable $e) {
                $this->error("{$tenant->code}: {$e->getMessage()}");
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        // Señal para la consola de que las tareas programadas están corriendo.
        Cache::put(PlatformMaintenanceController::SCHEDULER_KEY, now()->toIso8601String(), now()->addDay());

        if (array_sum($totals) > 0) {
            $this->info("Generadas {$totals['run']}, interrumpidas {$totals['stale']}, vencidas {$totals['expired']}.");
        }

        return self::SUCCESS;
    }
}
