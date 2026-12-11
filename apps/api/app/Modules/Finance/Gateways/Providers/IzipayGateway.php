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
 * Izipay (plataforma Lyra / micuentaweb). El pago se dibuja dentro del portal: el ERP pide un
 * `formToken` al servidor de Izipay y el navegador lo usa con la clave pública para mostrar el
 * formulario, así que la tarjeta nunca pasa por el ERP.
 *
 * Credenciales que entrega Izipay (prueba y producción por separado):
 *   merchant_id           = USERNAME, el identificador de la tienda
 *   secret_credential_id  = PASSWORD, la clave de la API (va en el Basic)
 *   public_key            = PUBLIC_KEY, la que usa el navegador (no es secreta)
 *   webhook_credential_id = HMAC_SHA256, la clave con la que se firma la respuesta
 *
 * El aviso (IPN) llega con `kr-answer` (un JSON en texto) y `kr-hash`. La firma se comprueba con
 * HMAC-SHA256 sobre `kr-answer`; cuál de las dos claves se usó lo dice `kr-hash-key`: `password`
 * en el aviso de servidor a servidor y `sha256_hmac` en el que vuelve por el navegador.
 */
class IzipayGateway implements PaymentGateway
{
    private const BASE = 'https://api.micuentaweb.pe';

    public function name(): string
    {
        return 'Izipay';
    }

    public function start(object $connection, object $intent, array $context): array
    {
        // Izipay recibe el importe en céntimos, en entero.
        $response = $this->call($connection, '/api-payment/V4/Charge/CreatePayment', [
            'amount' => (int) round((float) $intent->amount * 100),
            'currency' => $intent->currency,
            'orderId' => $intent->reference,
            'customer' => array_filter([
                'email' => $context['email'] ?? null,
                'reference' => $intent->customer_id,
                'billingDetails' => array_filter([
                    'firstName' => $context['name'] ?? null,
                    'identityCode' => $context['document'] ?? null,
                    'country' => 'PE',
                ], fn ($value) => $value !== null && $value !== ''),
            ], fn ($value) => $value !== null && $value !== []),
        ]);

        $formToken = $response['answer']['formToken'] ?? null;
        if (! $formToken) {
            throw new RuntimeException('Izipay no devolvió el formToken: '.Str::limit(json_encode($response['answer'] ?? $response), 300, '…'));
        }

        return [
            'kind' => 'form',
            'provider_reference' => $intent->reference,
            'form_token' => $formToken,
            'public_key' => $connection->public_key,
            // El navegador necesita saber a qué entorno apunta para cargar la librería correcta.
            'endpoint' => self::BASE,
        ];
    }

    public function verify(object $connection, string $body, array $headers, array $query): ?array
    {
        // El aviso llega como formulario, no como JSON.
        parse_str($body, $form);
        $answer = $form['kr-answer'] ?? null;
        $hash = $form['kr-hash'] ?? null;
        if (! is_string($answer) || ! is_string($hash)) {
            return null;
        }

        $key = ($form['kr-hash-key'] ?? 'password') === 'sha256_hmac'
            ? $this->credential($connection->webhook_credential_id, 'la clave HMAC-SHA256')
            : $this->credential($connection->secret_credential_id, 'la clave de la API');

        // Izipay firma el texto tal cual viaja, con las barras sin escapar.
        $signed = str_replace('\\/', '/', $answer);
        if (! hash_equals(hash_hmac('sha256', $signed, $key), $hash)) {
            return null;
        }

        $data = json_decode($signed, true);
        if (! is_array($data)) {
            return null;
        }

        $reference = $data['orderDetails']['orderId'] ?? null;
        $transaction = $data['transactions'][0] ?? [];
        $uuid = $transaction['uuid'] ?? null;

        return [
            // Izipay no manda un id de aviso: el de la transacción más su estado sirve de clave.
            'event_id' => 'izipay:'.($uuid ?? $reference).':'.($data['orderStatus'] ?? 'UNKNOWN'),
            'provider_reference' => $uuid,
            'reference' => $reference,
            'outcome' => $this->outcome($data),
        ];
    }

    public function fetch(object $connection, string $providerReference): PaymentOutcome
    {
        $response = $this->call($connection, '/api-payment/V4/Order/Get', ['orderId' => $providerReference]);
        $answer = $response['answer'] ?? [];

        return $this->outcome(is_array($answer) ? $answer : []);
    }

    /** Traduce el estado de la orden de Izipay. */
    private function outcome(array $data): PaymentOutcome
    {
        $transaction = $data['transactions'][0] ?? [];
        $raw = $this->withoutSecrets($data);
        $amount = isset($transaction['amount']) ? round(((int) $transaction['amount']) / 100, 2) : null;
        $currency = $transaction['currency'] ?? ($data['orderDetails']['orderCurrency'] ?? null);
        $uuid = $transaction['uuid'] ?? null;

        return match ((string) ($data['orderStatus'] ?? '')) {
            'PAID' => $amount !== null && $currency !== null
                ? PaymentOutcome::paid($amount, $currency, $uuid, 'Pago aprobado por Izipay.', $raw)
                : PaymentOutcome::pending('Izipay informó el pago sin importe; se vuelve a consultar.', $uuid, $raw),
            'RUNNING', 'PARTIALLY_PAID' => PaymentOutcome::pending('Izipay está procesando el pago.', $uuid, $raw),
            'ABANDONED' => PaymentOutcome::cancelled('El cliente abandonó el pago.', $raw),
            default => PaymentOutcome::failed(
                Str::limit((string) ($transaction['detailedErrorMessage'] ?? $transaction['errorMessage'] ?? 'Izipay rechazó el pago.'), 400, '…'),
                $uuid,
                $raw,
            ),
        };
    }

    /** POST a la API de Izipay con Basic usuario:clave. */
    private function call(object $connection, string $path, array $payload): array
    {
        $url = self::BASE.$path;
        $target = Webhooks::safeTarget($url);
        $password = $this->credential($connection->secret_credential_id, 'la clave de la API');

        $response = Http::withBasicAuth((string) $connection->merchant_id, $password)
            ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'IntelectaERP-Pay/1.0'])
            ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
            ->connectTimeout(5)->timeout(30)
            ->post($url, $payload);

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("Izipay respondió {$response->status()} sin JSON entendible.");
        }
        if (($json['status'] ?? '') === 'ERROR') {
            throw new RuntimeException('Izipay rechazó la petición: '.Str::limit((string) ($json['answer']['errorMessage'] ?? 'sin detalle'), 300, '…'));
        }

        return $json;
    }

    private function credential(?string $credentialId, string $what): string
    {
        $value = $credentialId ? VaultCrypto::revealLatest($credentialId) : null;
        if (! $value) {
            throw new RuntimeException("La conexión con Izipay no tiene {$what}.");
        }

        return $value;
    }

    private function withoutSecrets(array $data): array
    {
        unset($data['kr-hash'], $data['kr-answer-type']);

        return $data;
    }
}
