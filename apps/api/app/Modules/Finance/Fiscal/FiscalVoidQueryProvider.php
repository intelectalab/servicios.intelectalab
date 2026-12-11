<?php

namespace App\Modules\Finance\Fiscal;

/**
 * Proveedor que sabe consultar en qué quedó una comunicación de baja. SUNAT resuelve las bajas por
 * ticket, no al momento, así que sin esta consulta una baja aceptada por SUNAT se quedaría
 * "pendiente" en el ERP y el comprobante nunca pasaría a anulado.
 *
 * La usa `php artisan fiscal:poll`.
 */
interface FiscalVoidQueryProvider extends FiscalVoidProvider
{
    /**
     * Pregunta por una baja ya presentada. Debe poder repetirse: solo lee. Si no logra
     * comunicarse, lanza una excepción.
     *
     * @param  array  $document  el comprobante, ya normalizado (ver `FiscalDocument::from`)
     * @param  string|null  $ticket  el ticket que devolvió el proveedor al presentar la baja, si lo dio
     * @param  array{tax_identifier: ?string, environment: string, configuration: array}  $settings
     */
    public function queryVoid(array $document, ?string $ticket, array $settings): FiscalResult;
}
