<?php

namespace App\Modules\Core\PartyLookup;

/**
 * Padrón de mentira, para las pruebas y la demostración: reconoce unos pocos documentos fijos
 * y nada más. No sale a la red.
 *
 * El RUC 20100070970 es el de SUNAT, público y fácil de reconocer en una demostración. Los
 * otros son casos que la pantalla tiene que saber mostrar: uno de baja y uno no habido.
 */
class FakePartyLookupProvider implements PartyLookupProvider
{
    /** Documentos que reconoce, para que las pruebas no dependan de la red. */
    public const KNOWN = [
        'RUC:20100070970' => ['name' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS Y DE ADMINISTRACION TRIBUTARIA', 'address' => 'AV. GARCILASO DE LA VEGA NRO. 1472 LIMA - LIMA - LIMA', 'status' => 'ACTIVO', 'condition' => 'HABIDO'],
        'RUC:20607431117' => ['name' => 'GRUPO DE SOLUCIONES CREATIVAS S.A.C.', 'trade_name' => 'GRUPO DE SOLUCIONES CREATIVAS', 'status' => 'ACTIVO', 'condition' => 'HABIDO'],
        'RUC:20512333797' => ['name' => 'EMPRESA DE PRUEBA DE BAJA S.A.C.', 'status' => 'BAJA DE OFICIO', 'condition' => 'NO HABIDO'],
        'DNI:12345678' => ['name' => 'PEREZ QUISPE, JUAN CARLOS', 'given_names' => 'JUAN CARLOS', 'family_name' => 'PEREZ QUISPE', 'paternal_surname' => 'PEREZ', 'maternal_surname' => 'QUISPE'],
    ];

    /** Si se pone en true, cada consulta falla: así se prueba la ruta de «no responde». */
    public static bool $unavailable = false;

    public function lookup(string $documentType, string $documentNumber): ?PartyIdentity
    {
        if (self::$unavailable) {
            throw new PartyLookupUnavailable('El padrón de prueba está configurado como no disponible.');
        }

        $row = self::KNOWN[$documentType.':'.$documentNumber] ?? null;
        if ($row === null) {
            return null;
        }

        return new PartyIdentity(
            documentNumber: $documentNumber,
            documentType: $documentType,
            name: $row['name'],
            tradeName: $row['trade_name'] ?? null,
            address: $row['address'] ?? null,
            status: $row['status'] ?? null,
            condition: $row['condition'] ?? null,
            givenNames: $row['given_names'] ?? null,
            familyName: $row['family_name'] ?? null,
            paternalSurname: $row['paternal_surname'] ?? null,
            maternalSurname: $row['maternal_surname'] ?? null,
        );
    }
}
