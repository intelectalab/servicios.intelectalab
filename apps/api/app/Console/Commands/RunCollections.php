<?php

namespace App\Console\Commands;

use App\Modules\Finance\Support\Collections;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cada mañana, en cada empresa con reglas de cobranza activas: aplica la escalera a sus cuentas
 * por cobrar con saldo (correo, aviso en el portal o aviso interno). Cada regla, una vez por cuenta.
 */
class RunCollections extends Command
{
    protected $signature = 'collections:run';

    protected $description = 'Aplica las reglas de cobranza automática a las cuentas por cobrar con saldo';

    public function handle(): int
    {
        $tenants = DB::table('tenants')->where('status', 'ACTIVE')->orderBy('created_at')->pluck('id');
        $sent = 0;
        foreach ($tenants as $tenantId) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);
                if (! DB::table('collection_rules')->where('tenant_id', $tenantId)->where('active', true)->exists()) {
                    continue;
                }
                request()->attributes->set('tenant_id', (string) $tenantId);
                $sent += Collections::run((string) $tenantId, null)['sent'];
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');
        $this->info("Cobranza automática: {$sent} envío(s).");

        return self::SUCCESS;
    }
}
