<?php

namespace App\Modules\Finance\Fiscal;

/**
 * Proveedor que además sabe consultar en qué quedó un comprobante ya presentado. Hace falta
 * cuando el proveedor puede responder `FiscalResult::pending` ("lo recibí, SUNAT aún no contesta"):
 * sin esta consulta el comprobante se quedaría pendiente para siempre.
 *
 * La usa `php artisan fiscal:poll`.
 */
interface FiscalQueryProvider extends FiscalProvider
{
    /**
     * Pregunta por un comprobante ya enviado (serie y número). Debe poder repetirse: no emite
     * nada ni cambia nada, solo lee. Si no logra comunicarse, lanza una excepción.
     *
     * @param  array  $document  el comprobante, ya normalizado (ver `FiscalDocument::from`)
     * @param  array{tax_identifier: ?string, environment: string, configuration: array}  $settings
     */
    public function query(array $document, array $settings): FiscalResult;
}
