<?php

namespace App\Console\Commands;

use App\Modules\Services\Support\HourBanks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cada día, en cada empresa con bolsas de horas: cierra los periodos vencidos (el exceso queda en
 * Por facturar y el saldo se arrastra según la bolsa), abre el periodo del día y revisa el umbral.
 */
class RunHourBanks extends Command
{
    protected $signature = 'hour-banks:run';

    protected $description = 'Cierra los periodos vencidos de las bolsas de horas, factura el exceso y abre el periodo del día';

    public function handle(): int
    {
        $tenants = DB::table('tenants')->where('status', 'ACTIVE')->orderBy('created_at')->pluck('id');
        $closed = 0;
        foreach ($tenants as $tenantId) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);
                if (! DB::table('hour_banks')->where('tenant_id', $tenantId)->where('status', '<>', 'CLOSED')->exists()) {
                    continue;
                }
                request()->attributes->set('tenant_id', (string) $tenantId);
                $closed += HourBanks::run((string) $tenantId);
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');
        $this->info("Bolsas de horas: {$closed} periodo(s) cerrado(s).");

        return self::SUCCESS;
    }
}
