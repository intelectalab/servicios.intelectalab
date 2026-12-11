<?php

namespace App\Modules\Accounting\Sync;

/**
 * Lo que el ERP necesita del SaaS contable para entregarle un hecho contable. Una clase real
 * (`HttpAccountingSaasGateway`) y una de pruebas (`FakeAccountingSaasGateway`) cumplen este
 * contrato, igual que con el SaaS de RRHH.
 */
interface AccountingSaasGateway
{
    /**
     * Entrega un hecho contable. Debe poder repetirse sin duplicarlo: el mismo `event_id` puede
     * llegar otra vez en un reintento, y el SaaS contable lo reconoce por ahí.
     *
     * @param  object  $connection  fila de `accounting_connections`
     * @param  array  $envelope  el sobre con `event_id` y el hecho
     * @return array{ok: bool, code: ?int, body: ?string, error: ?string}
     */
    public function send(object $connection, array $envelope): array;
}
