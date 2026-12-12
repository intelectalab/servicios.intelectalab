<?php

namespace App\Modules\Core\PartyLookup;

use App\Services\UnsafeWebhookTarget;
use App\Services\Webhooks;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Consulta real contra un servicio de padrón.
 *
 * Los servicios peruanos de consulta (apis.net.pe, apiperu, decolecta y otros) exponen todos la
 * misma forma: GET con el número en la consulta y un JSON con la razón social. Por eso la
 * dirección y el nombre de los campos se configuran en config/party_lookup.php, en lugar de
 * atar el código a un proveedor: cambiar de proveedor es cambiar la configuración.
 *
 * Solo https a direcciones públicas, sin redirecciones y a la IP ya comprobada, como el resto de
 * las salidas del sistema (Webhooks::safeTarget).
 */
class HttpPartyLookupProvider implements PartyLookupProvider
{
    public function __construct(
        private readonly string $rucUrl,
        private readonly string $dniUrl,
        private readonly ?string $token,
        /** Nombre del parámetro donde va el número: `numero` en la mayoría. */
        private readonly string $queryParameter,
        /** Campo del JSON => campo de PartyIdentity. Lo define la configuración. */
        private readonly array $fieldMap,
        private readonly int $timeout,
    ) {}

    public function lookup(string $documentType, string $documentNumber): ?PartyIdentity
    {
        $url = $documentType === 'RUC' ? $this->rucUrl : $this->dniUrl;
        if ($url === '') {
            throw new PartyLookupUnavailable("No hay una dirección configurada para consultar {$documentType}.");
        }

        try {
            $target = Webhooks::safeTarget($url);
            $request = Http::acceptJson()
                ->withHeaders(['User-Agent' => 'IntelectaERP-PartyLookup/1.0'])
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
                ->connectTimeout(5)->timeout($this->timeout);

            if ($this->token !== null && $this->token !== '') {
                $request = $request->withToken($this->token);
            }

            $response = $request->get($url, [$this->queryParameter => $documentNumber]);
        } catch (UnsafeWebhookTarget $e) {
            throw new PartyLookupUnavailable($e->getMessage());
        } catch (Throwable) {
            throw new PartyLookupUnavailable('No se pudo conectar con el servicio de consulta.');
        }

        // 404 y 422 es «no existe»; el resto es el servicio fallando, y eso no es lo mismo.
        if ($response->status() === 404 || $response->status() === 422) {
            return null;
        }
        if (! $response->successful()) {
            throw new PartyLookupUnavailable("El servicio de consulta respondió {$response->status()}.");
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new PartyLookupUnavailable('El servicio de consulta no devolvió un JSON.');
        }
        // Algunos proveedores envuelven el resultado en "data".
        if (isset($body['data']) && is_array($body['data'])) {
            $body = $body['data'];
        }

        $value = fn (string $field): ?string => $this->pick($body, $this->fieldMap[$field] ?? null);

        $name = $value('name');
        if ($name === null) {
            // Sin razón social no hay nada que rellenar: lo tratamos como no encontrado.
            return null;
        }

        $givenNames = $value('given_names');
        $paternal = $value('paternal_surname');
        $maternal = $value('maternal_surname');
        // Un DNI que solo trae el nombre completo no se parte: partir un nombre peruano a ciegas
        // se equivoca seguido. La pantalla muestra el nombre completo para copiarlo.
        $familyName = trim(($paternal ?? '').' '.($maternal ?? '')) ?: null;

        return new PartyIdentity(
            documentNumber: $documentNumber,
            documentType: $documentType,
            name: $name,
            tradeName: $value('trade_name'),
            address: $value('address'),
            status: $value('status'),
            condition: $value('condition'),
            givenNames: $givenNames,
            familyName: $familyName,
            paternalSurname: $paternal,
            maternalSurname: $maternal,
        );
    }

    /**
     * Lee un campo del JSON. Acepta varios nombres separados por coma, porque los proveedores no
     * se llaman igual entre ellos: «razonSocial,nombre,nombre_o_razon_social».
     */
    private function pick(array $body, ?string $candidates): ?string
    {
        if ($candidates === null || $candidates === '') {
            return null;
        }
        foreach (explode(',', $candidates) as $key) {
            $key = trim($key);
            $value = $body[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
