<?php

namespace App\Console\Commands;

use App\Modules\Accounting\Sync\AccountingSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Entrega al SaaS contable los hechos contables que esperan en la bandeja (D-43). Solo trabaja en
 * las empresas que tienen esa conexión activa; las demás siguen con su contabilidad interna y aquí
 * no hay nada que hacer.
 */
class SyncAccounting extends Command
{
    protected $signature = 'accounting:sync {--tenant= : Código de una empresa} {--limit=100 : Hechos por empresa}';

    protected $description = 'Entrega al SaaS contable los hechos contables pendientes, con reintentos';

    public function handle(): int
    {
        $tenants = DB::table('accounting_connections as c')
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->where('c.status', 'ACTIVE')->where('t.status', 'ACTIVE')
            ->when($this->option('tenant'), fn ($q) => $q->where('t.code', $this->option('tenant')))
            ->orderBy('t.created_at')->get(['t.id', 't.code']);

        $total = 0;
        foreach ($tenants as $tenant) {
            // Los hechos están bajo RLS: hay que entrar al contexto de la empresa.
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);

            $tried = AccountingSync::deliverDue($tenant->id, max(1, (int) $this->option('limit')));
            if ($tried > 0) {
                $pending = DB::table('accounting_facts')->where('tenant_id', $tenant->id)->whereIn('status', ['PENDING', 'RETRY'])->count();
                $dead = DB::table('accounting_facts')->where('tenant_id', $tenant->id)->where('status', 'DEAD')->count();
                $this->line("{$tenant->code}: {$tried} intentados · {$pending} en cola · {$dead} fallidos");
                $total += $tried;
            }
        }

        $this->info("Total: {$total} hechos contables intentados");

        return self::SUCCESS;
    }
}
