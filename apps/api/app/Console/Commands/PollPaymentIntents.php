<?php

namespace App\Console\Commands;

use App\Modules\Finance\Gateways\PaymentIntents;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cierra los pagos en línea que quedaron a medias. Hace falta porque un aviso de la pasarela puede
 * perderse (el servidor estaba caído, la red falló, el cliente cerró el navegador a mitad):
 *
 * - Intento abierto con referencia del proveedor: se le pregunta a la pasarela en qué quedó. Si ya
 *   estaba pagado, se registra el cobro ahora; si fue rechazado, queda fallido con su motivo.
 * - Intento vencido sin referencia del proveedor (nunca llegó a la pasarela): se da por vencido.
 *
 * Preguntar no cobra dos veces: `PaymentIntents::settle` bloquea el intento y no hace nada si ya
 * estaba pagado.
 *
 *   php artisan payments:poll                  todas las empresas
 *   php artisan payments:poll --tenant=EMP-1   una sola
 *   php artisan payments:poll --minutes=5      solo lo que lleva más de 5 minutos abierto
 */
class PollPaymentIntents extends Command
{
    protected $signature = 'payments:poll {--tenant= : Código de una empresa} {--minutes=5 : Minutos que debe llevar abierto}';

    protected $description = 'Pregunta a las pasarelas por los pagos en línea que quedaron abiertos y los cierra';

    public function handle(): int
    {
        $since = now()->subMinutes(max(1, (int) $this->option('minutes')));

        $tenants = DB::table('payment_gateway_connections as c')
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->where('c.status', 'ACTIVE')->where('t.status', 'ACTIVE')
            ->when($this->option('tenant'), fn ($q) => $q->where('t.code', $this->option('tenant')))
            ->distinct()->orderBy('t.code')->get(['t.id', 't.code']);

        $totals = ['consultados' => 0, 'cobrados' => 0, 'cerrados' => 0, 'vencidos' => 0];

        foreach ($tenants as $tenant) {
            // Los intentos están bajo RLS: hay que entrar al contexto de la empresa.
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);

            $open = DB::table('payment_intents')
                ->where('tenant_id', $tenant->id)->whereIn('status', ['CREATED', 'PENDING'])
                ->where('created_at', '<=', $since)
                ->orderBy('created_at')->get(['id', 'provider', 'provider_reference', 'connection_id', 'expires_at', 'reference']);

            foreach ($open as $intent) {
                // Nunca llegó a la pasarela y ya venció: se cierra como vencido.
                if (! $intent->provider_reference) {
                    if ($intent->expires_at !== null && $intent->expires_at < now()) {
                        DB::table('payment_intents')->where('id', $intent->id)->update(['status' => 'EXPIRED', 'updated_at' => now()]);
                        AuditLogger::log(
                            tenantId: $tenant->id, userId: null, action: 'payment_intent.expire',
                            entityType: 'PaymentIntent', entityId: $intent->id,
                            metadata: ['provider' => $intent->provider, 'note' => $intent->reference],
                        );
                        $totals['vencidos']++;
                    }

                    continue;
                }

                $connection = DB::table('payment_gateway_connections')->where('id', $intent->connection_id)->where('status', 'ACTIVE')->first();
                if (! $connection) {
                    continue;
                }

                $totals['consultados']++;
                try {
                    $outcome = PaymentIntents::gateway($intent->provider)->fetch($connection, $intent->provider_reference);
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }

                $status = PaymentIntents::settle($tenant->id, $intent->id, $outcome);
                if ($status === 'PAID') {
                    $totals['cobrados']++;
                    $this->line("  {$tenant->code} · {$intent->reference}: cobrado");
                } elseif (! in_array($status, ['PENDING', 'MISSING'], true)) {
                    $totals['cerrados']++;
                    $this->line("  {$tenant->code} · {$intent->reference}: {$status}");
                }
            }
        }

        $this->info("Total: {$totals['consultados']} consultados · {$totals['cobrados']} cobrados · {$totals['cerrados']} cerrados · {$totals['vencidos']} vencidos");

        return self::SUCCESS;
    }
}
