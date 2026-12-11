<?php

namespace App\Modules\Finance\Gateways;

use App\Modules\Accounting\Support\Posting;
use App\Modules\Core\Models\Customer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Support\Billing;
use App\Modules\Finance\Support\PaymentApplication;
use App\Modules\Finance\Support\Treasury;
use App\Services\AuditLogger;
use App\Services\SequentialNumberGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Intentos de pago en línea del portal: abrirlos y cerrarlos.
 *
 * Reglas que no se negocian, porque aquí entra dinero:
 *
 * - El ERP no decide si un pago entró. Solo lo cierra con un `PaymentOutcome` que viene de un
 *   aviso firmado del proveedor o de preguntarle a su API.
 * - Importe y moneda del proveedor tienen que coincidir con el intento. Si no, el intento queda
 *   fallido con su motivo y **no** se crea cobro: antes dejar un pago sin aplicar que aplicar un
 *   importe que nadie cuadró.
 * - Cerrar dos veces no cobra dos veces. El aviso se guarda por su identificador (único) y el
 *   intento se bloquea y se comprueba antes de tocar nada; las pasarelas reintentan sus avisos.
 * - Un comprobante no tiene dos intentos pagados (índice único en la base).
 *
 * El cobro que se crea es uno normal: método PASARELA, origen GATEWAY, con su movimiento en la
 * cuenta, su asiento y su aplicación a cuentas por cobrar por `PaymentApplication`, la misma ruta
 * que la pantalla de Cobros.
 */
class PaymentIntents
{
    /** Minutos que vale un intento antes de darlo por vencido. */
    public const TTL_MINUTES = 60;

    public static function gateway(string $provider): PaymentGateway
    {
        $class = config('payments.providers')[$provider] ?? null;
        if (! $class) {
            throw new RuntimeException("Pasarela de pago desconocida: {$provider}.");
        }

        return app($class);
    }

    /** Pasarelas que la empresa tiene activas, para ofrecerlas en el portal. */
    public static function available(string $tenantId): array
    {
        return DB::table('payment_gateway_connections')
            ->where('tenant_id', $tenantId)->where('status', 'ACTIVE')
            ->orderBy('provider')->get(['id', 'provider', 'environment'])
            ->filter(fn ($row) => isset(config('payments.providers')[$row->provider]))
            ->map(fn ($row) => [
                'provider' => $row->provider,
                'name' => self::gateway($row->provider)->name(),
                'environment' => $row->environment,
            ])->values()->all();
    }

    /**
     * Abre (o reutiliza) el intento de pago de un comprobante y devuelve lo que el navegador
     * necesita para continuar.
     *
     * @param  array{name: ?string, email: ?string, document: ?string, return_url: string, cancel_url: string}  $context
     */
    public static function start(string $tenantId, Invoice $invoice, string $provider, ?string $portalUserId, array $context): array
    {
        $connection = DB::table('payment_gateway_connections')
            ->where('tenant_id', $tenantId)->where('provider', $provider)->where('status', 'ACTIVE')->first();
        if (! $connection) {
            throw ValidationException::withMessages(['provider' => ['Esa pasarela de pago no está conectada.']]);
        }

        $pending = self::amountDue($tenantId, $invoice);
        if ($pending < 0.01) {
            throw ValidationException::withMessages(['invoice' => ['Ese comprobante ya no tiene saldo pendiente.']]);
        }
        if (DB::table('payment_intents')->where('tenant_id', $tenantId)->where('invoice_id', $invoice->id)->where('status', 'PAID')->exists()) {
            throw ValidationException::withMessages(['invoice' => ['Ese comprobante ya se pagó en línea.']]);
        }
        // En dólares el cobro necesita el tipo de cambio del día para medir la diferencia de
        // cambio. Se exige ahora: mejor no abrir el pago que cerrarlo sin poder cuadrarlo.
        if ($invoice->currency === 'USD' && ! \App\Modules\Finance\Models\ExchangeRate::current('USD')?->sell) {
            throw ValidationException::withMessages(['invoice' => ['Todavía no se puede pagar en línea en dólares: falta el tipo de cambio del día.']]);
        }

        $intent = DB::transaction(function () use ($tenantId, $invoice, $provider, $connection, $portalUserId, $pending) {
            // Un intento abierto del mismo comprobante y proveedor que ya venció se cierra.
            DB::table('payment_intents')->where('tenant_id', $tenantId)->where('invoice_id', $invoice->id)
                ->whereIn('status', ['CREATED', 'PENDING'])->where('expires_at', '<', now())
                ->update(['status' => 'EXPIRED', 'updated_at' => now()]);

            $id = (string) Str::uuid();
            DB::table('payment_intents')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'connection_id' => $connection->id,
                'provider' => $provider,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'reference' => self::reference($invoice),
                'amount' => $pending,
                'currency' => $invoice->currency,
                'status' => 'CREATED',
                'portal_user_id' => $portalUserId,
                'raw' => json_encode(['invoice_number' => $invoice->invoice_number]),
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]);

            return DB::table('payment_intents')->where('id', $id)->first();
        });

        // La llamada a la pasarela va fuera de la transacción: puede tardar.
        $intent->raw = json_decode((string) $intent->raw, true) ?: [];
        try {
            $start = self::gateway($provider)->start($connection, $intent, $context);
        } catch (\Throwable $e) {
            report($e);
            DB::table('payment_intents')->where('id', $intent->id)->update([
                'status' => 'FAILED',
                'failure_reason' => Str::limit('No se pudo abrir el pago: '.$e->getMessage(), 490, '…'),
                'updated_at' => now(),
            ]);
            throw ValidationException::withMessages(['provider' => ['No se pudo abrir el pago con '.self::gateway($provider)->name().'. Vuelve a intentarlo en unos minutos.']]);
        }

        DB::table('payment_intents')->where('id', $intent->id)->update([
            'status' => 'PENDING',
            'provider_reference' => isset($start['provider_reference']) ? Str::limit((string) $start['provider_reference'], 190, '') : null,
            'updated_at' => now(),
        ]);

        AuditLogger::log(
            tenantId: $tenantId, userId: null, action: 'payment_intent.start',
            entityType: 'PaymentIntent', entityId: $intent->id,
            metadata: ['provider' => $provider, 'amount' => $pending, 'note' => $invoice->invoice_number],
        );

        return [...$start, 'intent_id' => $intent->id, 'reference' => $intent->reference, 'amount' => $pending, 'currency' => $intent->currency];
    }

    /**
     * Cierra un intento con lo que dijo el proveedor. Idempotente: si ya estaba pagado, no hace
     * nada. Devuelve el estado con el que quedó.
     */
    public static function settle(string $tenantId, string $intentId, PaymentOutcome $outcome): string
    {
        return DB::transaction(function () use ($tenantId, $intentId, $outcome) {
            $intent = DB::table('payment_intents')->where('tenant_id', $tenantId)->where('id', $intentId)->lockForUpdate()->first();
            if (! $intent) {
                return 'MISSING';
            }
            // Ya cerrado: un aviso repetido no cobra otra vez.
            if ($intent->status === 'PAID') {
                return 'PAID';
            }

            if (! $outcome->paidOk()) {
                DB::table('payment_intents')->where('id', $intent->id)->update([
                    'status' => $outcome->status === 'CANCELLED' ? 'CANCELLED' : ($outcome->status === 'PENDING' ? 'PENDING' : 'FAILED'),
                    'provider_reference' => $outcome->reference ? Str::limit($outcome->reference, 190, '') : $intent->provider_reference,
                    'failure_reason' => $outcome->message ? Str::limit($outcome->message, 490, '…') : null,
                    // Si el proveedor no mandó cuerpo, se conserva el que ya había (nunca JSON null).
                    'raw' => json_encode($outcome->raw ?: (json_decode((string) $intent->raw, true) ?: [])),
                    'updated_at' => now(),
                ]);

                return $outcome->status;
            }

            // Pagado: el importe y la moneda tienen que ser los del intento.
            $expected = round((float) $intent->amount, 2);
            $paid = round((float) $outcome->amount, 2);
            if ($outcome->currency !== $intent->currency || abs($paid - $expected) > 0.01) {
                $reason = "El proveedor informó {$paid} {$outcome->currency} y el intento era de {$expected} {$intent->currency}. No se registró el cobro: revísalo a mano.";
                DB::table('payment_intents')->where('id', $intent->id)->update([
                    'status' => 'FAILED',
                    'provider_reference' => $outcome->reference ? Str::limit($outcome->reference, 190, '') : $intent->provider_reference,
                    'failure_reason' => Str::limit($reason, 490, '…'),
                    'raw' => json_encode($outcome->raw),
                    'updated_at' => now(),
                ]);
                AuditLogger::log(
                    tenantId: $tenantId, userId: null, action: 'payment_intent.mismatch',
                    entityType: 'PaymentIntent', entityId: $intent->id,
                    metadata: ['note' => $reason, 'provider' => $intent->provider],
                );

                return 'MISMATCH';
            }

            $payment = self::createPayment($tenantId, $intent, $outcome);

            DB::table('payment_intents')->where('id', $intent->id)->update([
                'status' => 'PAID',
                'provider_reference' => $outcome->reference ? Str::limit($outcome->reference, 190, '') : $intent->provider_reference,
                'payment_id' => $payment->id,
                'paid_at' => now(),
                'failure_reason' => null,
                'raw' => json_encode($outcome->raw),
                'updated_at' => now(),
            ]);

            DB::table('payment_gateway_connections')->where('id', $intent->connection_id)->update(['last_event_at' => now()]);

            return 'PAID';
        });
    }

    /** El cobro que deja un pago en línea: uno normal, con su movimiento, su asiento y su aplicación. */
    private static function createPayment(string $tenantId, object $intent, PaymentOutcome $outcome): Payment
    {
        $account = Treasury::destinationFor($tenantId, $intent->currency, 'PASARELA', null);
        // El tipo de cambio del día del cobro: con él se mide la diferencia de cambio al aplicarlo.
        $rate = $intent->currency === 'USD' ? \App\Modules\Finance\Models\ExchangeRate::current('USD')?->sell : null;

        $payment = Payment::create([
            'tenant_id' => $tenantId,
            'customer_id' => $intent->customer_id,
            'payment_number' => SequentialNumberGenerator::next($tenantId, 'payments', 'payment_number', 'PAG'),
            'amount' => round((float) $outcome->amount, 2),
            'currency' => $intent->currency,
            'exchange_rate' => $rate,
            'payment_method' => 'PASARELA',
            // El número de operación es el identificador del pago en la pasarela.
            'reference' => $outcome->reference ? Str::limit($outcome->reference, 250, '') : $intent->reference,
            'provider_reference' => $outcome->reference ? Str::limit($outcome->reference, 250, '') : null,
            'source' => 'GATEWAY',
            'financial_account_id' => $account?->id,
            'status' => 'CONFIRMED',
            'paid_at' => now(),
            'metadata' => ['gateway' => $intent->provider, 'intent_id' => $intent->id],
            'created_by' => null,
        ]);

        AuditLogger::log(
            tenantId: $tenantId, userId: null, action: 'payment.create',
            entityType: 'Payment', entityId: $payment->id,
            metadata: ['to' => 'CONFIRMED', 'amount' => (float) $payment->amount, 'method' => 'PASARELA', 'source' => 'GATEWAY', 'provider' => $intent->provider],
        );

        if ($account) {
            $customer = Customer::with('party.person', 'party.organization')->where('tenant_id', $tenantId)->find($intent->customer_id);
            Treasury::paymentIn($payment, $account, Billing::identity($customer)['name'], null);
        }
        Posting::payment($tenantId, $payment->id, null);

        // Se aplica al comprobante que se estaba pagando; si sobra, a las demás cuentas del cliente.
        $receivableId = DB::table('receivables')->where('tenant_id', $tenantId)->where('invoice_id', $intent->invoice_id)->value('id');
        PaymentApplication::apply($payment, $receivableId ? [$receivableId] : null, null);
        if (PaymentApplication::free($payment) >= 0.01) {
            PaymentApplication::apply($payment, null, null);
        }

        return $payment;
    }

    /** Lo que falta cobrar del comprobante. */
    public static function amountDue(string $tenantId, Invoice $invoice): float
    {
        $balance = DB::table('receivables')->where('tenant_id', $tenantId)->where('invoice_id', $invoice->id)->value('balance_amount');

        return round((float) ($balance ?? $invoice->total), 2);
    }

    /** Referencia propia, corta y única, que viaja a la pasarela y vuelve en su aviso. */
    private static function reference(Invoice $invoice): string
    {
        return Str::limit('PAG-'.preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $invoice->invoice_number)).'-'.strtoupper(Str::random(6)), 58, '');
    }
}
