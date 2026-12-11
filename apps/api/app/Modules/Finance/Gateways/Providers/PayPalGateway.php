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
 * PayPal (Orders v2). El ERP crea la orden con intención de cobro y manda al cliente al enlace de
 * aprobación. Aprobar **no** es cobrar: el dinero entra al capturar, así que el ERP captura él
 * mismo al recibir el aviso y solo cuenta el pago si la captura queda COMPLETED.
 *
 * Credenciales:
 *   merchant_id           = Client ID
 *   secret_credential_id  = Client Secret
 *   configuration.webhook_id = id del webhook configurado en PayPal (hace falta para verificarlo)
 *
 * La firma del aviso no se calcula aquí: se le pide a PayPal que la verifique
 * (`/v1/notifications/verify-webhook-signature`), que es el método que ellos documentan.
 */
class PayPalGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'PayPal';
    }

    public function start(object $connection, object $intent, array $context): array
    {
        $order = $this->call($connection, 'post', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                // Los dos vuelven en el aviso: por ahí se reconoce el intento.
                'custom_id' => $intent->reference,
                'invoice_id' => $intent->reference,
                'amount' => [
                    'currency_code' => $intent->currency,
                    'value' => number_format((float) $intent->amount, 2, '.', ''),
                ],
            ]],
            'payment_source' => ['paypal' => [
                'experience_context' => [
                    'return_url' => $context['return_url'],
                    'cancel_url' => $context['cancel_url'],
                    'user_action' => 'PAY_NOW',
                    'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
                ],
            ]],
        ], ['PayPal-Request-Id' => $intent->reference]);

        $approve = collect($order['links'] ?? [])->firstWhere('rel', 'payer-action')
            ?? collect($order['links'] ?? [])->firstWhere('rel', 'approve');
        if (! isset($approve['href'])) {
            throw new RuntimeException('PayPal no devolvió el enlace de aprobación.');
        }

        return [
            'kind' => 'redirect',
            'provider_reference' => $order['id'] ?? null,
            'url' => $approve['href'],
        ];
    }

    public function verify(object $connection, string $body, array $headers, array $query): ?array
    {
        $event = json_decode($body, true);
        if (! is_array($event) || empty($event['id'])) {
            return null;
        }

        $webhookId = $this->configuration($connection)['webhook_id'] ?? null;
        if (! $webhookId) {
            return null;
        }

        // Es PayPal quien dice si la firma es buena.
        try {
            $check = $this->call($connection, 'post', '/v1/notifications/verify-webhook-signature', [
                'auth_algo' => $headers['paypal-auth-algo'] ?? '',
                'cert_url' => $headers['paypal-cert-url'] ?? '',
                'transmission_id' => $headers['paypal-transmission-id'] ?? '',
                'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
                'transmission_time' => $headers['paypal-transmission-time'] ?? '',
                'webhook_id' => $webhookId,
                'webhook_event' => $event,
            ]);
        } catch (RuntimeException $e) {
            report($e);

            return null;
        }
        if (($check['verification_status'] ?? '') !== 'SUCCESS') {
            return null;
        }

        $resource = $event['resource'] ?? [];
        $type = (string) ($event['event_type'] ?? '');
        $reference = $resource['custom_id']
            ?? $resource['invoice_id']
            ?? ($resource['purchase_units'][0]['custom_id'] ?? null);

        // La orden es el identificador con el que se captura.
        $orderId = $type === 'CHECKOUT.ORDER.APPROVED'
            ? ($resource['id'] ?? null)
            : ($resource['supplementary_data']['related_ids']['order_id'] ?? null);

        $outcome = match (true) {
            // Aprobada: hay que capturarla; hasta que la captura salga COMPLETED no hay dinero.
            $type === 'CHECKOUT.ORDER.APPROVED' && $orderId !== null => $this->capture($connection, $orderId),
            $type === 'PAYMENT.CAPTURE.COMPLETED' => $this->captureOutcome($resource),
            $type === 'PAYMENT.CAPTURE.DENIED' => PaymentOutcome::failed('PayPal denegó la captura.', $resource['id'] ?? null, $resource),
            in_array($type, ['CHECKOUT.ORDER.VOIDED', 'PAYMENT.CAPTURE.REVERSED'], true) => PaymentOutcome::cancelled('PayPal anuló la orden.', $resource),
            default => null,
        };

        return [
            'event_id' => 'paypal:'.$event['id'],
            'provider_reference' => $orderId ?? ($resource['id'] ?? null),
            'reference' => $reference,
            'outcome' => $outcome,
        ];
    }

    public function fetch(object $connection, string $providerReference): PaymentOutcome
    {
        $order = $this->call($connection, 'get', "/v2/checkout/orders/{$providerReference}");
        $status = (string) ($order['status'] ?? '');

        // Aprobada pero sin capturar: se captura ahora, que es lo que hace entrar el dinero.
        if ($status === 'APPROVED') {
            return $this->capture($connection, $providerReference);
        }
        if ($status === 'COMPLETED') {
            $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? [];

            return $this->captureOutcome($capture);
        }

        return match ($status) {
            'CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED' => PaymentOutcome::pending('El cliente aún no aprobó el pago en PayPal.', $providerReference, $order),
            'VOIDED' => PaymentOutcome::cancelled('La orden de PayPal fue anulada.', $order),
            default => PaymentOutcome::failed('PayPal informó la orden como '.($status ?: 'desconocida').'.', $providerReference, $order),
        };
    }

    /** Captura la orden aprobada. Es idempotente del lado de PayPal: capturar dos veces da el mismo pago. */
    private function capture(object $connection, string $orderId): PaymentOutcome
    {
        try {
            $result = $this->call($connection, 'post', "/v2/checkout/orders/{$orderId}/capture", [], ['PayPal-Request-Id' => 'cap-'.$orderId]);
        } catch (RuntimeException $e) {
            report($e);

            // Ya capturada: se lee la orden para quedarse con la captura que existe.
            $order = $this->call($connection, 'get', "/v2/checkout/orders/{$orderId}");
            $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;

            return $capture ? $this->captureOutcome($capture) : PaymentOutcome::pending('No se pudo capturar todavía; se vuelve a intentar.', $orderId);
        }

        $capture = $result['purchase_units'][0]['payments']['captures'][0] ?? [];

        return $this->captureOutcome($capture);
    }

    /** Una captura solo cuenta como pago si quedó COMPLETED. */
    private function captureOutcome(array $capture): PaymentOutcome
    {
        $status = (string) ($capture['status'] ?? '');
        $amount = isset($capture['amount']['value']) ? round((float) $capture['amount']['value'], 2) : null;
        $currency = $capture['amount']['currency_code'] ?? null;
        $reference = $capture['id'] ?? null;

        if ($status === 'COMPLETED' && $amount !== null && $currency !== null) {
            return PaymentOutcome::paid($amount, $currency, $reference, 'Pago capturado en PayPal.', $capture);
        }

        return match ($status) {
            'PENDING' => PaymentOutcome::pending('PayPal dejó la captura pendiente'.(isset($capture['status_details']['reason']) ? ': '.$capture['status_details']['reason'] : '.'), $reference, $capture),
            'DECLINED', 'FAILED' => PaymentOutcome::failed('PayPal rechazó la captura.', $reference, $capture),
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentOutcome::failed('La captura fue devuelta en PayPal.', $reference, $capture),
            default => PaymentOutcome::pending('PayPal no confirmó la captura todavía.', $reference, $capture),
        };
    }

    private function base(object $connection): string
    {
        return $connection->environment === 'PRODUCTION' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    }

    /** Token de aplicación (client_credentials). Se pide en cada operación: son llamadas puntuales. */
    private function token(object $connection): string
    {
        $url = $this->base($connection).'/v1/oauth2/token';
        $target = Webhooks::safeTarget($url);
        $secret = $this->credential($connection->secret_credential_id, 'el client secret');

        $response = Http::withBasicAuth((string) $connection->merchant_id, $secret)
            ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'IntelectaERP-Pay/1.0'])
            ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
            ->connectTimeout(5)->timeout(20)
            ->asForm()->post($url, ['grant_type' => 'client_credentials']);

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException("PayPal no entregó el token de acceso (respondió {$response->status()}).");
        }

        return $token;
    }

    private function call(object $connection, string $method, string $path, array $payload = [], array $headers = []): array
    {
        $url = $this->base($connection).$path;
        $target = Webhooks::safeTarget($url);

        $request = Http::withToken($this->token($connection))
            ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'IntelectaERP-Pay/1.0', ...$headers])
            ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
            ->connectTimeout(5)->timeout(30);

        $response = $method === 'get' ? $request->get($url) : $request->post($url, $payload);

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("PayPal respondió {$response->status()} sin JSON entendible.");
        }
        if (! $response->successful()) {
            throw new RuntimeException("PayPal respondió {$response->status()}: ".Str::limit((string) ($json['message'] ?? $json['name'] ?? 'sin detalle'), 300, '…'));
        }

        return $json;
    }

    private function configuration(object $connection): array
    {
        return json_decode($connection->configuration ?? '{}', true) ?: [];
    }

    private function credential(?string $credentialId, string $what): string
    {
        $value = $credentialId ? VaultCrypto::revealLatest($credentialId) : null;
        if (! $value) {
            throw new RuntimeException("La conexión con PayPal no tiene {$what}.");
        }

        return $value;
    }
}
