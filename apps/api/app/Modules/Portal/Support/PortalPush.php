<?php

namespace App\Modules\Portal\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Avisos al celular de los usuarios del portal (Web Push, HU-POR-PWA). Llegan a quienes activaron
 * los avisos en su celular, son del cliente del hecho y abren la sección del aviso (OT lista →
 * Mis servicios; comprobante → Comprobantes; hito por aprobar → Hitos).
 *
 * Se envían al confirmar la transacción y nunca rompen la operación que los origina: sin claves
 * VAPID configuradas, o si el servicio de avisos del navegador no responde, el hecho igual queda.
 */
class PortalPush
{
    /** Envío real; en las pruebas se reemplaza para no salir a internet. */
    public static ?\Closure $sender = null;

    public static function configured(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    /**
     * @param  string  $section  sección del portal que debe abrir quien recibe el aviso
     * @param  string  $url  ruta del portal que abre el aviso (p. ej. /portal/services)
     * @param  string  $tag  un aviso nuevo con la misma etiqueta reemplaza al anterior en el celular
     */
    public static function notify(string $tenantId, ?string $customerId, string $section, string $title, string $body, string $url, string $tag): void
    {
        if (! $customerId || ! self::configured()) {
            return;
        }
        DB::afterCommit(function () use ($tenantId, $customerId, $section, $title, $body, $url, $tag) {
            try {
                self::send($tenantId, $customerId, $section, [
                    'title' => mb_substr($title, 0, 80), 'body' => mb_substr($body, 0, 180), 'url' => $url, 'tag' => $tag,
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    private static function send(string $tenantId, string $customerId, string $section, array $payload): void
    {
        $modules = PortalAccess::modules($tenantId);
        $subscriptions = DB::table('portal_push_subscriptions as s')
            ->join('portal_users as pu', 'pu.id', '=', 's.portal_user_id')
            ->where('s.tenant_id', $tenantId)->where('pu.customer_id', $customerId)->where('pu.status', 'ACTIVE')
            ->get(['s.id', 's.endpoint', 's.p256dh', 's.auth', 'pu.role'])
            ->filter(fn ($row) => in_array($section, PortalAccess::sections((string) $row->role, $modules), true));
        if ($subscriptions->isEmpty()) {
            return;
        }

        $results = (self::$sender ?? \Closure::fromCallable([self::class, 'deliver']))($subscriptions->values()->all(), $payload);

        $gone = [];
        $sent = [];
        foreach ($results as $id => $status) {
            if ($status === 'gone') {
                $gone[] = $id;
            } elseif ($status === 'sent') {
                $sent[] = $id;
            }
        }
        if ($gone) {
            DB::table('portal_push_subscriptions')->whereIn('id', $gone)->delete();
        }
        if ($sent) {
            DB::table('portal_push_subscriptions')->whereIn('id', $sent)->update(['last_sent_at' => now()]);
        }
    }

    /**
     * Envía con la librería minishlink/web-push. Devuelve id => sent | gone | failed.
     *
     * @param  array<int, object>  $subscriptions
     * @return array<string, string>
     */
    private static function deliver(array $subscriptions, array $payload): array
    {
        // En Windows (XAMPP), PHP debe arrancar con OPENSSL_CONF apuntando a su openssl.cnf o el
        // cifrado falla (queda en el log); en el servidor Linux no hace falta.
        $push = new WebPush([
            'VAPID' => [
                'subject' => (string) config('services.webpush.subject'),
                'publicKey' => (string) config('services.webpush.public_key'),
                'privateKey' => (string) config('services.webpush.private_key'),
            ],
        ], ['TTL' => 86400, 'urgency' => 'normal'], 5);

        $byEndpoint = [];
        foreach ($subscriptions as $row) {
            $byEndpoint[$row->endpoint] = $row->id;
            $push->queueNotification(
                Subscription::create(['endpoint' => $row->endpoint, 'publicKey' => $row->p256dh, 'authToken' => $row->auth, 'contentEncoding' => 'aes128gcm']),
                json_encode($payload, JSON_UNESCAPED_UNICODE),
            );
        }

        $results = [];
        foreach ($push->flush() as $report) {
            $id = $byEndpoint[$report->getEndpoint()] ?? null;
            if (! $id) {
                continue;
            }
            $results[$id] = $report->isSuccess() ? 'sent' : ($report->isSubscriptionExpired() ? 'gone' : 'failed');
            if (! $report->isSuccess() && ! $report->isSubscriptionExpired()) {
                Log::warning('Aviso al celular del portal no enviado: '.$report->getReason());
            }
        }

        return $results;
    }
}
