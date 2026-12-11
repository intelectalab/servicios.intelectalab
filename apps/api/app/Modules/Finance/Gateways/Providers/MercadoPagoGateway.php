<?php

namespace App\Modules\Finance\Gateways\Providers;

use App\Modules\Finance\Gateways\PaymentGateway;
use App\Modules\Finance\Gateways\PaymentOutcome;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mercado Pago (Checkout Pro). El ERP crea una preferencia y manda al cliente al enlace de pago;
 * el aviso vuelve firmado y solo trae un identificador, así que el estado se le pregunta siempre
 * a su API: lo que diga el aviso no se cree sin comprobarlo.
 *
 * Credenciales:
 *   secret_credential_id  = Access Token de la aplicación
 *   webhook_credential_id = clave secreta de los webhooks (la que da el panel al configurarlos)
 *
 * Firma del aviso: cabecera `x-signature: ts=<ms>,v1=<hex>`. Se arma
 * `id:<data.id>;request-id:<x-request-id>;ts:<ts>;` y se compara su HMAC-SHA256 con `v1`.
 */
class MercadoPagoGateway implements PaymentGateway
{
    private const BASE = 'https://api.mercadopago.com';

    /** Lo que se acepta de desfase del aviso, en segundos: más viejo que esto no se procesa. */
    private const MAX_AGE = 600;

    public function name(): string
    {
        return 'Mercado Pago';
    }

    public function start(object $connection, object $intent, array $context): array
    {
        $response = $this->call($connection, 'post', '/checkout/preferences', [
            'items' => [[
                'id' => $intent->reference,
                'title' => 'Comprobante '.($intent->raw['invoice_number'] ?? $intent->reference),
                'quantity' => 1,
                'currency_id' => $intent->currency,
                'unit_price' => round((float) $intent->amount, 2),
            ]],
            'payer' => array_filter([
                'email' => $context['email'] ?? null,
                'name' => $context['name'] ?? null,
            ], fn ($value) => $value !== null && $value !== ''),
            // Nuestra referencia vuelve en el pago: es por donde se reconoce el intento.
            'external_reference' => $intent->reference,
            'back_urls' => [
                'success' => $context['return_url'],
                'pending' => $context['return_url'],
                'failure' => $context['cancel_url'],
            ],
            'auto_return' => 'approved',
            'binary_mode' => true,
        ]);

        $url = $connection->environment === 'PRODUCTION'
            ? ($response['init_point'] ?? null)
            : ($response['sandbox_init_point'] ?? $response['init_point'] ?? null);
        if (! $url) {
            throw new RuntimeException('Mercado Pago no devolvió el enlace de pago.');
        }

        return [
            'kind' => 'redirect',
            'provider_reference' => $response['id'] ?? null,
            'url' => $url,
        ];
    }

    public function verify(object $connection, string $body, array $headers, array $query): ?array
    {
        $signature = $headers['x-signature'] ?? '';
        $requestId = $headers['x-request-id'] ?? '';
        $dataId = (string) ($query['data.id'] ?? $query['id'] ?? '');
        if ($signature === '' || $dataId === '') {
            return null;
        }

        $parts = [];
        foreach (explode(',', $signature) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, null);
            if ($key !== null && $value !== null) {
                $parts[trim($key)] = trim($value);
            }
        }
        $ts = $parts['ts'] ?? null;
        $v1 = $parts['v1'] ?? null;
        if (! $ts || ! $v1) {
            return null;
        }

        // El ts viene en milisegundos. Un aviso demasiado viejo se descarta (anti-replay).
        $age = abs(time() - (int) round(((float) $ts) / 1000));
        if ($age > self::MAX_AGE) {
            return null;
        }

        // Mercado Pago pide el id en minúsculas cuando es alfanumérico.
        $manifestId = ctype_digit($dataId) ? $dataId : mb_strtolower($dataId);
        $manifest = "id:{$manifestId};request-id:{$requestId};ts:{$ts};";
        $secret = $this->credential($connection->webhook_credential_id, 'la clave secreta de los webhooks');
        if (! hash_equals(hash_hmac('sha256', $manifest, $secret), $v1)) {
            return null;
        }

        // El aviso solo trae el id: el estado se le pregunta a su API, que es la fuente de verdad.
        $outcome = null;
        $reference = null;
        try {
            $payment = $this->call($connection, 'get', "/v1/payments/{$dataId}");
            $reference = $payment['external_reference'] ?? null;
            $outcome = $this->outcome($payment);
        } catch (RuntimeException $e) {
            report($e);
        }

        return [
            'event_id' => 'mercadopago:'.$dataId.':'.$ts,
            'provider_reference' => $dataId,
            'reference' => $reference,
            'outcome' => $outcome,
        ];
    }

    public function fetch(object $connection, string $providerReference): PaymentOutcome
    {
        return $this->outcome($this->call($connection, 'get', "/v1/payments/{$providerReference}"));
    }

    /** Traduce el estado del pago de Mercado Pago. */
    private function outcome(array $payment): PaymentOutcome
    {
        $raw = $this->withoutSecrets($payment);
        // Lo realmente acreditado, no lo que se intentó.
        $amount = isset($payment['transaction_details']['total_paid_amount'])
            ? round((float) $payment['transaction_details']['total_paid_amount'], 2)
            : (isset($payment['transaction_amount']) ? round((float) $payment['transaction_amount'], 2) : null);
        $currency = $payment['currency_id'] ?? null;
        $reference = isset($payment['id']) ? (string) $payment['id'] : null;
        $detail = Str::limit((string) ($payment['status_detail'] ?? ''), 400, '…');

        return match ((string) ($payment['status'] ?? '')) {
            'approved' => $amount !== null && $currency !== null
                ? PaymentOutcome::paid($amount, $currency, $reference, 'Pago aprobado por Mercado Pago.', $raw)
                : PaymentOutcome::pending('Mercado Pago informó el pago sin importe; se vuelve a consultar.', $reference, $raw),
            'pending', 'in_process', 'authorized' => PaymentOutcome::pending('Mercado Pago está procesando el pago'.($detail !== '' ? ": {$detail}" : '.'), $reference, $raw),
            'cancelled' => PaymentOutcome::cancelled('El cliente canceló el pago.', $raw),
            default => PaymentOutcome::failed($detail !== '' ? $detail : 'Mercado Pago rechazó el pago.', $reference, $raw),
        };
    }

    private function call(object $connection, string $method, string $path, array $payload = []): array
    {
        $url = self::BASE.$path;
        $target = Webhooks::safeTarget($url);
        $token = $this->credential($connection->secret_credential_id, 'el access token');

        $request = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'IntelectaERP-Pay/1.0'])
            ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
            ->connectTimeout(5)->timeout(30);

        $response = $method === 'get' ? $request->get($url) : $request->post($url, $payload);

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("Mercado Pago respondió {$response->status()} sin JSON entendible.");
        }
        if (! $response->successful()) {
            throw new RuntimeException("Mercado Pago respondió {$response->status()}: ".Str::limit((string) ($json['message'] ?? 'sin detalle'), 300, '…'));
        }

        return $json;
    }

    private function credential(?string $credentialId, string $what): string
    {
        $value = $credentialId ? VaultCrypto::revealLatest($credentialId) : null;
        if (! $value) {
            throw new RuntimeException("La conexión con Mercado Pago no tiene {$what}.");
        }

        return $value;
    }

    private function withoutSecrets(array $payment): array
    {
        // Datos de la tarjeta y del pagador que el ERP no necesita guardar.
        unset($payment['card'], $payment['payer'], $payment['metadata'], $payment['charges_details']);

        return $payment;
    }
}
