<?php

namespace App\Modules\Core\PartyLookup;

/**
 * Consulta del padrón de RUC (SUNAT) y de DNI (Reniec).
 *
 * Hay una implementación falsa para las pruebas y el entorno de demostración, y una real contra
 * un proveedor de consulta. El proveedor se elige en config/party_lookup.php.
 */
interface PartyLookupProvider
{
    /**
     * Datos del documento, o null si el padrón no lo reconoce.
     *
     * @param  string  $documentType  `RUC` u `DNI`
     * @param  string  $documentNumber  solo dígitos
     *
     * @throws PartyLookupUnavailable si el proveedor no responde o rechaza la consulta
     */
    public function lookup(string $documentType, string $documentNumber): ?PartyIdentity;
}
