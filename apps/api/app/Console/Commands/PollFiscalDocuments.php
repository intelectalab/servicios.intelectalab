<?php

namespace App\Console\Commands;

use App\Modules\Finance\Fiscal\FiscalGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cierra lo que quedó a medias con SUNAT. Sin esta tarea, dos cosas se quedarían pendientes para
 * siempre, porque nada vuelve a preguntar por ellas:
 *
 * 1. Un comprobante que el proveedor recibió y que SUNAT aún no había resuelto (PENDING). Se le
 *    pregunta con `consultar_comprobante`.
 * 2. Una comunicación de baja que SUNAT resolvió por ticket. Se le pregunta con
 *    `consultar_anulacion`; si fue aceptada, el comprobante queda anulado y su cuenta por cobrar
 *    sin saldo, igual que si la respuesta hubiera llegado al momento.
 *
 * Además reintenta los comprobantes que quedaron "En envío" sin ninguna respuesta guardada: pasa
 * cuando el proceso se corta justo después de emitir, antes de que el proveedor contestara.
 *
 *   php artisan fiscal:poll                  todas las empresas
 *   php artisan fiscal:poll --tenant=EMP-1   una sola
 *   php artisan fiscal:poll --minutes=10     solo lo que lleva más de 10 minutos esperando
 */
class PollFiscalDocuments extends Command
{
    protected $signature = 'fiscal:poll {--tenant= : Código de una empresa} {--minutes=5 : Minutos que debe llevar esperando}';

    protected $description = 'Pregunta a SUNAT por los comprobantes y las bajas que quedaron pendientes, y los cierra';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $since = now()->subMinutes($minutes);

        $tenants = DB::table('tenants')
            ->when($this->option('tenant'), fn ($q) => $q->where('code', $this->option('tenant')))
            ->where('status', 'ACTIVE')->orderBy('created_at')->get(['id', 'code']);

        $totals = ['consultados' => 0, 'resueltos' => 0, 'reenviados' => 0, 'bajas' => 0];

        foreach ($tenants as $tenant) {
            // Comprobantes y bajas están bajo RLS: hay que entrar al contexto de la empresa.
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);

            if (! FiscalGateway::providerFor($tenant->id)) {
                continue;
            }

            $moved = 0;

            // 1) Comprobantes pendientes. El que no tiene respuesta guardada nunca llegó a enviarse.
            $pending = DB::table('invoices')
                ->leftJoin('fiscal_documents', 'fiscal_documents.invoice_id', '=', 'invoices.id')
                ->where('invoices.tenant_id', $tenant->id)
                ->where('invoices.fiscal_status', 'PENDING')
                ->whereNotNull('invoices.number')
                ->where('invoices.issued_at', '<=', $since)
                ->orderBy('invoices.issued_at')
                ->get(['invoices.id', 'invoices.invoice_number', 'fiscal_documents.sent_at']);

            foreach ($pending as $invoice) {
                if ($invoice->sent_at === null) {
                    // Nunca salió: se vuelve a enviar, que es lo que haría el botón de reintento.
                    FiscalGateway::send($invoice->id, $tenant->id);
                    $totals['reenviados']++;

                    continue;
                }
                if (! FiscalGateway::supportsQuery($tenant->id)) {
                    continue;
                }
                $totals['consultados']++;
                $status = FiscalGateway::poll($invoice->id, $tenant->id);
                if ($status !== null && $status !== 'PENDING') {
                    $totals['resueltos']++;
                    $moved++;
                    $this->line("  {$tenant->code} · {$invoice->invoice_number}: {$status}");
                }
            }

            // 2) Bajas pendientes de ticket.
            if (FiscalGateway::supportsQuery($tenant->id)) {
                $voids = DB::table('fiscal_void_requests')
                    ->where('tenant_id', $tenant->id)->where('status', 'PENDING')
                    ->where('created_at', '<=', $since)
                    ->orderBy('created_at')->pluck('id');

                foreach ($voids as $requestId) {
                    $status = FiscalGateway::pollVoid($requestId, $tenant->id);
                    if ($status !== null && $status !== 'PENDING') {
                        $totals['bajas']++;
                        $moved++;
                        $this->line("  {$tenant->code} · baja {$requestId}: {$status}");
                    }
                }
            }

            if ($moved > 0 || $pending->isNotEmpty()) {
                $this->line("{$tenant->code}: {$pending->count()} pendientes · {$moved} resueltos");
            }
        }

        $this->info("Total: {$totals['consultados']} consultados · {$totals['resueltos']} comprobantes resueltos · {$totals['bajas']} bajas resueltas · {$totals['reenviados']} reenviados");

        return self::SUCCESS;
    }
}
