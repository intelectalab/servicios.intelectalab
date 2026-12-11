<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Gateways\PaymentIntents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Avisos de las pasarelas de pago. Llegan sin sesión, así que esta es la única puerta del ERP que
 * atiende a un tercero, y se trata como tal:
 *
 * - La empresa no viene del aviso: viene del id de conexión que va en la propia URL
 *   (`/webhooks/payments/{provider}/{connection}`), y se resuelve con una función de la base que
 *   solo devuelve el tenant de una conexión activa.
 * - Antes de tocar nada se comprueba la firma del proveedor. Si no cuadra, se responde 202 y se
 *   descarta: a un tercero no se le cuenta qué falló.
 * - El mismo aviso puede llegar varias veces (las pasarelas reintentan). Se guarda por su
 *   identificador, que es único en la base: el duplicado no vuelve a cobrar.
 * - Siempre se responde 202 si el aviso era legítimo, incluso si el intento ya estaba cerrado.
 *   Un 5xx haría que la pasarela reintente para siempre.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, string $connectionId)
    {
        if (! isset(config('payments.providers')[$provider])) {
            return response()->json(['received' => true], 202);
        }

        // De qué empresa es este aviso. La función de la base solo responde por conexiones activas.
        $tenantId = DB::selectOne('SELECT payment_connection_tenant(?, ?) AS tenant_id', [$provider, $connectionId])->tenant_id ?? null;
        if (! $tenantId) {
            return response()->json(['received' => true], 202);
        }

        // Desde aquí se trabaja dentro de la empresa (RLS). Va al alcance de la sesión, no de la
        // transacción (como hace el middleware del portal): comprobar la firma puede implicar
        // llamar al proveedor, y eso no debe pasar con una transacción abierta.
        DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);

        $connection = DB::table('payment_gateway_connections')->where('tenant_id', $tenantId)->where('id', $connectionId)->first();
        if (! $connection) {
            return response()->json(['received' => true], 202);
        }

        $gateway = PaymentIntents::gateway($provider);
        $headers = collect($request->headers->all())->mapWithKeys(fn ($values, $key) => [strtolower($key) => is_array($values) ? ($values[0] ?? '') : $values])->all();

        try {
            $event = $gateway->verify($connection, $request->getContent(), $headers, $request->query());
        } catch (Throwable $e) {
            report($e);
            $event = null;
        }

        // Firma que no cuadra: se descarta en silencio.
        if (! $event || empty($event['event_id'])) {
            return response()->json(['received' => true], 202);
        }

        // Aviso repetido: la clave única lo frena. Si no se insertó, ya se procesó.
        $eventId = Str::limit((string) $event['event_id'], 190, '');
        $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'provider' => $provider,
            'external_id' => $eventId,
            'received_at' => now(),
        ]);
        if (! $inserted) {
            return response()->json(['received' => true, 'duplicate' => true], 202);
        }

        $intent = $this->findIntent($tenantId, $provider, $event);
        $outcome = $event['outcome'] ?? null;

        // Sin intento no hay nada que cerrar (puede ser un aviso de otra integración del comercio).
        if (! $intent || ! $outcome) {
            DB::table('payment_webhook_events')->where('provider', $provider)->where('external_id', $eventId)
                ->update(['intent_id' => $intent->id ?? null, 'outcome' => $intent ? 'SIN_ESTADO' : 'SIN_INTENTO']);

            return response()->json(['received' => true], 202);
        }

        $status = PaymentIntents::settle($tenantId, $intent->id, $outcome);

        DB::table('payment_webhook_events')->where('provider', $provider)->where('external_id', $eventId)
            ->update(['intent_id' => $intent->id, 'outcome' => Str::limit($status, 12, '')]);

        return response()->json(['received' => true], 202);
    }

    /** El intento al que se refiere el aviso: por nuestra referencia o por el id del proveedor. */
    private function findIntent(string $tenantId, string $provider, array $event): ?object
    {
        $query = DB::table('payment_intents')->where('tenant_id', $tenantId)->where('provider', $provider);

        if (! empty($event['reference'])) {
            $byReference = (clone $query)->where('reference', $event['reference'])->first(['id', 'status']);
            if ($byReference) {
                return $byReference;
            }
        }
        if (! empty($event['provider_reference'])) {
            return (clone $query)->where('provider_reference', $event['provider_reference'])->orderByDesc('created_at')->first(['id', 'status']);
        }

        return null;
    }
}
