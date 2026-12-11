<?php

namespace App\Modules\Accounting\Sync;

/**
 * Simulador del SaaS contable, para programar y probar sin el otro lado (igual que el del SaaS de
 * RRHH). Nunca en producción: lo decide `config('services.accounting_saas.driver')`.
 */
class FakeAccountingSaasGateway implements AccountingSaasGateway
{
    /** Sobres entregados, para que las pruebas los revisen. */
    public static array $sent = [];

    /** ok, reject (contesta sin ack) o fail (no se puede comunicar). */
    public static string $answer = 'ok';

    public function send(object $connection, array $envelope): array
    {
        self::$sent[] = $envelope;

        return match (self::$answer) {
            'reject' => ['ok' => false, 'code' => 200, 'body' => '{"ack":false}', 'error' => 'El SaaS contable no confirmó el hecho (falta "ack": true).'],
            'fail' => ['ok' => false, 'code' => null, 'body' => null, 'error' => 'No se pudo conectar con el SaaS contable.'],
            default => ['ok' => true, 'code' => 200, 'body' => '{"ack":true}', 'error' => null],
        };
    }
}
