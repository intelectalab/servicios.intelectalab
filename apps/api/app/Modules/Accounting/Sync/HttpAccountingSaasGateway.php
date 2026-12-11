<?php

namespace App\Modules\Accounting\Sync;

use App\Services\UnsafeWebhookTarget;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Entrega real al SaaS contable: token de servicio de la empresa (Bearer) y firma HMAC del cuerpo
 * con la clave de la conexión, el mismo esquema que el SaaS de RRHH. Solo https a direcciones
 * públicas, sin redirecciones y a la IP ya comprobada.
 */
class HttpAccountingSaasGateway implements AccountingSaasGateway
{
    public function send(object $connection, array $envelope): array
    {
        $url = rtrim($connection->base_url, '/').'/api/v1/erp-sync/accounting-facts';
        try {
            $target = Webhooks::safeTarget($url);
            $secret = $connection->secret_credential_id ? VaultCrypto::revealLatest($connection->secret_credential_id) : null;
            if (! $secret) {
                throw new RuntimeException('La conexión no tiene clave de firma.');
            }
            $token = $connection->token_credential_id ? VaultCrypto::revealLatest($connection->token_credential_id) : null;
            if (! $token) {
                throw new RuntimeException('La conexión no tiene token de servicio.');
            }
            $body = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $response = Http::withToken($token)
                ->withHeaders([
                    'Accept' => 'application/json', 'User-Agent' => 'IntelectaERP-Accounting/1.0',
                    'X-Event-Id' => $envelope['event_id'],
                    'X-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret),
                ])
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
                ->connectTimeout(5)->timeout(20)
                ->withBody($body, 'application/json')->post($url);

            $ok = $response->successful() && ($response->json('ack') === true);

            return [
                'ok' => $ok, 'code' => $response->status(), 'body' => Str::limit($response->body(), 900, '…'),
                'error' => $ok ? null : ($response->successful()
                    ? 'El SaaS contable no confirmó el hecho (falta "ack": true).'
                    : "El SaaS contable respondió {$response->status()}."),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => null, 'body' => null, 'error' => $e instanceof UnsafeWebhookTarget || $e instanceof RuntimeException
                ? $e->getMessage() : 'No se pudo conectar con el SaaS contable.'];
        }
    }
}
