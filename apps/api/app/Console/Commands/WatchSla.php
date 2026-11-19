<?php

namespace App\Console\Commands;

use App\Modules\Support\Support\SlaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cada minuto, en cada empresa con tickets abiertos: avisa una vez cuando un SLA entra en riesgo
 * (75 % del plazo) y cuando vence (HU-JOB-SLA). Una pausa por esperar al cliente no avisa.
 */
class WatchSla extends Command
{
    protected $signature = 'sla:watch';

    protected $description = 'Avisa los tickets cuyo SLA entra en riesgo o vence';

    public function handle(): int
    {
        $tenants = DB::table('tenants')->where('status', 'ACTIVE')->orderBy('created_at')->pluck('id');
        $total = ['risk' => 0, 'breached' => 0];
        foreach ($tenants as $tenantId) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);
                if (! DB::table('support_tickets')->where('tenant_id', $tenantId)->whereNull('resolved_at')->whereNotNull('resolution_due_at')->exists()) {
                    continue;
                }
                request()->attributes->set('tenant_id', (string) $tenantId);
                foreach (SlaResolver::watch((string) $tenantId) as $key => $count) {
                    $total[$key] += $count;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');
        $this->info("SLA: {$total['risk']} en riesgo, {$total['breached']} vencido(s).");

        return self::SUCCESS;
    }
}
