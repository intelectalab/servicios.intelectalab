<?php

namespace App\Modules\Accounting\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Entrega de los hechos contables que esperan en `accounting_facts`, con reintentos y cola de
 * fallidos. Mismo esquema que los envíos al SaaS de RRHH: cinco intentos con espera creciente y,
 * al último, el hecho queda DEAD para reenviarlo a mano desde la pantalla.
 */
class AccountingSync
{
    public const MAX_ATTEMPTS = 5;

    /** Minutos de espera entre intentos. */
    private const BACKOFF = [1, 5, 30, 120];

    public static function gateway(): AccountingSaasGateway
    {
        return app(AccountingSaasGateway::class);
    }

    /** Un intento de entrega (fuera de transacción: la llamada puede tardar). */
    public static function deliver(string $tenantId, string $factId): string
    {
        $fact = DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('id', $factId)->first();
        if (! $fact || ! in_array($fact->status, ['PENDING', 'RETRY'], true)) {
            return $fact->status ?? 'MISSING';
        }

        $connection = DB::table('accounting_connections')->where('id', $fact->connection_id)->first();
        if (! $connection || $connection->status !== 'ACTIVE') {
            // La empresa desactivó el SaaS contable: el hecho espera, no se pierde ni se reintenta en vano.
            DB::table('accounting_facts')->where('id', $fact->id)->update([
                'next_attempt_at' => now()->addMinutes(30),
                'last_error' => 'La conexión con el SaaS contable está desactivada.',
            ]);

            return 'WAITING';
        }

        $envelope = [
            'event_id' => $fact->event_id,
            'tenant_ruc' => DB::table('companies')->where('tenant_id', $tenantId)->value('tax_identifier'),
            ...(json_decode((string) $fact->payload, true) ?: []),
        ];

        $result = self::gateway()->send($connection, $envelope);
        $attempt = (int) $fact->attempts + 1;
        $status = $result['ok'] ? 'SENT' : ($attempt >= self::MAX_ATTEMPTS ? 'DEAD' : 'RETRY');

        DB::table('accounting_facts')->where('id', $fact->id)->update([
            'status' => $status,
            'attempts' => $attempt,
            'response_code' => $result['code'],
            'last_error' => $result['ok'] ? null : Str::limit((string) $result['error'], 490, '…'),
            'sent_at' => $result['ok'] ? now() : null,
            'next_attempt_at' => $status === 'RETRY' ? now()->addMinutes(self::BACKOFF[min($attempt - 1, count(self::BACKOFF) - 1)]) : null,
        ]);

        if ($result['ok']) {
            DB::table('accounting_connections')->where('id', $connection->id)->update(['last_event_at' => now()]);
        }

        return $status;
    }

    /** Entrega los que ya tocan. Devuelve cuántos se intentaron. */
    public static function deliverDue(string $tenantId, int $limit = 100): int
    {
        $due = DB::table('accounting_facts')->where('tenant_id', $tenantId)->whereIn('status', ['PENDING', 'RETRY'])
            ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit($limit)->pluck('id');

        foreach ($due as $id) {
            self::deliver($tenantId, $id);
        }

        return $due->count();
    }

    /** Vuelve a poner en cola un hecho fallido, desde la pantalla. */
    public static function requeue(string $tenantId, string $factId): bool
    {
        return DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('id', $factId)
            ->whereIn('status', ['DEAD', 'RETRY'])
            ->update(['status' => 'RETRY', 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null]) > 0;
    }
}
