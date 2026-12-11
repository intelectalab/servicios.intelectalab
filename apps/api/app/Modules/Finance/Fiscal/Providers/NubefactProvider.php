<?php

namespace App\Modules\Finance\Fiscal\Providers;

use App\Modules\Finance\Fiscal\FiscalQueryProvider;
use App\Modules\Finance\Fiscal\FiscalResult;
use App\Modules\Finance\Fiscal\FiscalVoidQueryProvider;
use App\Modules\Finance\Support\Billing;
use App\Services\UnsafeWebhookTarget;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Nubefact (OSE / PSE): el ERP le manda el comprobante como JSON y Nubefact arma el XML, lo firma,
 * lo presenta a SUNAT y guarda la CDR. El ERP nunca firma ni habla con SUNAT.
 *
 * Cada empresa tiene su propia RUTA y su propio TOKEN, que entrega Nubefact al contratar. Se
 * guardan así:
 *
 *   fiscal_configurations.provider_code = 'nubefact'
 *   fiscal_configurations.configuration = {"nubefact": {"url": "https://api.nubefact.com/api/v1/<uuid>",
 *                                                       "token_credential_id": "<id del Credential Vault>"}}
 *
 * El token no se guarda en claro: vive en el Credential Vault y aquí solo se lee en el momento del
 * envío (igual que el token del SaaS de RRHH). La RUTA pasa por las mismas comprobaciones que los
 * webhooks salientes: solo https, puerto 443, a una IP pública y sin redirecciones.
 *
 * Operaciones que usa de su API: `generar_comprobante`, `consultar_comprobante`,
 * `generar_anulacion` y `consultar_anulacion`.
 *
 * Nota de homologación: `fecha_de_emision` va en formato d-m-Y, que es el del manual de Nubefact.
 * Si en las pruebas de homologación la rechazara, el formato alternativo que acepta es Y-m-d: está
 * en la constante DATE_FORMAT, no repartido por el archivo.
 */
class NubefactProvider implements FiscalQueryProvider, FiscalVoidQueryProvider
{
    /** Formato de fecha del manual de Nubefact. Ver la nota de homologación de arriba. */
    private const DATE_FORMAT = 'd-m-Y';

    /** Tipo de comprobante del ERP => código de Nubefact. */
    private const TYPES = ['INVOICE' => 1, 'RECEIPT' => 2, 'CREDIT_NOTE' => 3];

    /** Moneda del ERP => código de Nubefact. */
    private const CURRENCIES = ['PEN' => 1, 'USD' => 2, 'EUR' => 3];

    /** Tipo de documento del receptor: el ERP ya trae el código de SUNAT; sin documento, Nubefact espera "-". */
    private const CUSTOMER_DOCUMENT = ['6' => 6, '1' => 1, '0' => '-'];

    public function name(): string
    {
        return 'Nubefact';
    }

    public function send(array $document, array $settings): FiscalResult
    {
        $payload = $this->comprobante($document);
        $response = $this->call($payload, $settings);

        // Reintento de algo ya presentado: Nubefact lo rechaza por duplicado. No es un error del
        // comprobante, así que se pregunta en qué quedó en lugar de dejarlo rechazado.
        if ($this->looksDuplicated($response)) {
            return $this->query($document, $settings);
        }

        return $this->result($response);
    }

    public function query(array $document, array $settings): FiscalResult
    {
        $response = $this->call([
            'operacion' => 'consultar_comprobante',
            'tipo_de_comprobante' => $this->type($document),
            'serie' => $document['series'],
            'numero' => (int) $document['number'],
        ], $settings);

        return $this->result($response);
    }

    public function void(array $document, string $reason, array $settings): FiscalResult
    {
        $response = $this->call([
            'operacion' => 'generar_anulacion',
            'tipo_de_comprobante' => $this->type($document),
            'serie' => $document['series'],
            'numero' => (int) $document['number'],
            'motivo' => Str::limit($reason, 250, ''),
            'codigo_unico' => '',
        ], $settings);

        return $this->voidResult($response);
    }

    public function queryVoid(array $document, ?string $ticket, array $settings): FiscalResult
    {
        $response = $this->call(array_filter([
            'operacion' => 'consultar_anulacion',
            'tipo_de_comprobante' => $this->type($document),
            'serie' => $document['series'],
            'numero' => (int) $document['number'],
            'sunat_ticket_numero' => $ticket,
        ], fn ($value) => $value !== null), $settings);

        return $this->voidResult($response);
    }

    // ------------------------------------------------------------------ armado del comprobante

    /** El comprobante normalizado del ERP, traducido al JSON que espera Nubefact. */
    private function comprobante(array $document): array
    {
        $totals = $document['totals'];
        $isCreditNote = $document['type'] === 'CREDIT_NOTE';
        $corrects = $document['corrects'] ?? null;
        $customer = $document['customer'];
        $issuerAddress = $document['issuer']['address'] ?? null;

        return array_filter([
            'operacion' => 'generar_comprobante',
            'tipo_de_comprobante' => $this->type($document),
            'serie' => $document['series'],
            'numero' => (int) $document['number'],
            // 1 = venta interna. El ERP no emite exportaciones ni anticipos.
            'sunat_transaction' => 1,
            'cliente_tipo_de_documento' => self::CUSTOMER_DOCUMENT[(string) ($customer['document_type_code'] ?? '0')] ?? '-',
            'cliente_numero_de_documento' => (string) ($customer['document_number'] ?? ''),
            'cliente_denominacion' => Str::limit((string) ($customer['name'] ?? ''), 250, ''),
            'cliente_direccion' => Str::limit((string) ($customer['address'] ?? ''), 250, ''),
            'cliente_email' => (string) ($customer['email'] ?? ''),
            'fecha_de_emision' => $this->date($document['issue_date'] ?? null),
            'fecha_de_vencimiento' => $this->date($document['due_date'] ?? null),
            'moneda' => self::CURRENCIES[$document['currency']] ?? 1,
            'tipo_de_cambio' => $document['currency'] === 'PEN' ? '' : $this->amount($document['exchange_rate'] ?? null),
            'porcentaje_de_igv' => $this->amount($totals['tax_rate'] ?? Billing::TAX_RATE),
            'total_gravada' => $this->amount($totals['taxable']),
            'total_igv' => $this->amount($totals['tax']),
            'total' => $this->amount($totals['total']),
            // Detracción: Nubefact solo necesita saber que la tiene; el monto lo informa el ERP en la ficha.
            'detraccion' => ($document['withholding']['type'] ?? null) === 'DETRACTION',
            'observaciones' => $this->notes($document),
            // Una nota de crédito dice a qué comprobante corrige y por qué.
            'documento_que_se_modifica_tipo' => $isCreditNote ? (int) ltrim((string) ($corrects['type_code'] ?? '01'), '0') : '',
            'documento_que_se_modifica_serie' => $isCreditNote ? $this->seriesOf($corrects['full_number'] ?? '') : '',
            'documento_que_se_modifica_numero' => $isCreditNote ? $this->numberOf($corrects['full_number'] ?? '') : '',
            'tipo_de_nota_de_credito' => $isCreditNote ? (int) ($corrects['reason_code'] ?? 1) : '',
            // Los correos al cliente los manda el ERP, con su propia plantilla y su bitácora.
            'enviar_automaticamente_al_cliente' => false,
            'formato_de_pdf' => 'A4',
            'generado_por_contingencia' => (bool) ($document['contingency'] ?? false),
            'items' => $this->items($document),
        ], fn ($value) => $value !== null);
    }

    private function items(array $document): array
    {
        $rate = (float) ($document['totals']['tax_rate'] ?? Billing::TAX_RATE);

        return array_map(function (array $line) use ($rate) {
            $quantity = (float) $line['quantity'];
            $unitValue = (float) $line['unit_value'];
            // El ERP guarda el valor unitario sin IGV y el total con IGV; Nubefact pide los dos.
            $subtotal = round($unitValue * $quantity, 2);
            $total = (float) $line['total'];

            return [
                // ZZ = servicio, la unidad del catálogo 03 de SUNAT que corresponde a lo que vende el ERP.
                'unidad_de_medida' => 'ZZ',
                'codigo' => (string) $line['position'],
                'descripcion' => Str::limit((string) $line['description'], 490, ''),
                'cantidad' => $this->amount($quantity),
                'valor_unitario' => $this->amount($unitValue),
                'precio_unitario' => $this->amount($quantity > 0 ? $total / $quantity : $unitValue * (1 + $rate / 100)),
                'subtotal' => $this->amount($subtotal),
                // 1 = gravado, operación onerosa. Todos los servicios del ERP nacen afectos.
                'tipo_de_igv' => 1,
                'igv' => $this->amount($line['tax']),
                'total' => $this->amount($total),
                'anticipo_regularizacion' => false,
            ];
        }, $document['lines']);
    }

    /** Observaciones del comprobante: la nota de contingencia y la de detracción, si las hay. */
    private function notes(array $document): string
    {
        $notes = [];
        if ($document['contingency'] ?? false) {
            $notes[] = \App\Modules\Finance\Support\FiscalSettings::CONTINGENCY_NOTE;
        }
        $withholding = $document['withholding'] ?? null;
        if (($withholding['type'] ?? null) === 'DETRACTION' && ! empty($withholding['account'])) {
            $notes[] = 'Detracción '.$this->amount($withholding['rate']).'% · cuenta del Banco de la Nación '.$withholding['account'];
        }

        return Str::limit(implode(' · ', $notes), 990, '');
    }

    // ------------------------------------------------------------------ llamada y respuestas

    /** POST a la RUTA de la empresa. Lanza si no logra comunicarse; devuelve el JSON si respondió. */
    private function call(array $payload, array $settings): array
    {
        [$url, $token] = $this->credentials($settings);
        $target = Webhooks::safeTarget($url);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = Http::withHeaders([
            'Authorization' => "Token token={$token}",
            'Accept' => 'application/json',
            'User-Agent' => 'IntelectaERP-Fiscal/1.0',
        ])
            ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]]])
            ->connectTimeout(5)->timeout(30)
            ->withBody($body, 'application/json')->post($url);

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("Nubefact respondió {$response->status()} sin JSON entendible.");
        }

        // 5xx o una respuesta sin contenido útil no son un rechazo del comprobante: es un fallo de
        // comunicación, y se trata como tal para que el reintento tenga sentido.
        if ($response->serverError()) {
            throw new RuntimeException("Nubefact respondió {$response->status()}.");
        }

        return $json;
    }

    /**
     * RUTA y TOKEN de la empresa. El token sale del Credential Vault en el momento de usarlo.
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(array $settings): array
    {
        $stored = $settings['configuration']['nubefact'] ?? [];
        $url = trim((string) ($stored['url'] ?? ''));
        if ($url === '') {
            throw new RuntimeException('La empresa no tiene configurada la RUTA de Nubefact.');
        }

        $credentialId = $stored['token_credential_id'] ?? null;
        $token = $credentialId ? VaultCrypto::revealLatest((string) $credentialId) : null;
        if (! $token) {
            throw new RuntimeException('La empresa no tiene guardado el token de Nubefact en el Credential Vault.');
        }

        return [$url, $token];
    }

    /** Respuesta de un comprobante (enviado o consultado) traducida al resultado que entiende el ERP. */
    private function result(array $response): FiscalResult
    {
        $raw = $this->withoutSecrets($response);

        // Nubefact informa los errores del comprobante en `errors`.
        $errors = $this->errorMessage($response);
        if ($errors !== null) {
            return FiscalResult::rejected($errors, $this->code($response), $raw);
        }

        $accepted = $response['aceptada_por_sunat'] ?? null;
        $status = strtoupper((string) ($response['sunat_status'] ?? ''));

        if ($accepted === true || $status === 'ACEPTADO') {
            return FiscalResult::accepted(
                message: $this->message($response) ?? 'Aceptada por SUNAT.',
                code: $this->code($response),
                hash: $this->hash($response),
                cdr: $this->cdr($response),
                raw: $raw,
            );
        }
        if ($accepted === false || in_array($status, ['RECHAZADO', 'ANULADO'], true)) {
            return FiscalResult::rejected($this->message($response) ?? 'SUNAT no aceptó el comprobante.', $this->code($response), $raw);
        }

        // Nubefact lo tiene pero SUNAT aún no contestó: lo resuelve `fiscal:poll`. Un comprobante no
        // lleva ticket; el ticket es solo cosa de las bajas.
        return FiscalResult::pending($this->message($response), null, $raw);
    }

    /** Respuesta de una baja. Su `code` es el ticket de SUNAT mientras esté pendiente. */
    private function voidResult(array $response): FiscalResult
    {
        $raw = $this->withoutSecrets($response);

        $errors = $this->errorMessage($response);
        if ($errors !== null) {
            return FiscalResult::rejected($errors, $this->code($response), $raw);
        }

        $accepted = $response['aceptada_por_sunat'] ?? null;
        $ticket = $response['sunat_ticket_numero'] ?? $response['ticket'] ?? null;

        if ($accepted === true) {
            return FiscalResult::accepted(
                message: $this->message($response) ?? 'Baja aceptada por SUNAT.',
                code: $ticket ? (string) $ticket : $this->code($response),
                hash: $this->hash($response),
                cdr: $this->cdr($response),
                raw: $raw,
            );
        }
        if ($accepted === false) {
            return FiscalResult::rejected($this->message($response) ?? 'SUNAT no aceptó la baja.', $ticket ? (string) $ticket : $this->code($response), $raw);
        }

        // Presentada: SUNAT entrega un ticket y resuelve después. El ticket viaja en `code`, que es
        // lo que `FiscalGateway` guarda en `fiscal_void_requests.ticket` para volver a preguntar.
        return FiscalResult::pending($this->message($response), $ticket ? (string) $ticket : null, $raw);
    }

    /** @return string|null el texto de error del comprobante, o null si no hubo */
    private function errorMessage(array $response): ?string
    {
        $errors = $response['errors'] ?? null;
        if ($errors === null || $errors === '' || $errors === []) {
            return null;
        }
        $text = is_array($errors) ? implode(' · ', array_map(fn ($e) => is_array($e) ? implode(' ', $e) : (string) $e, $errors)) : (string) $errors;

        return Str::limit(trim($text), 900, '…') ?: 'Nubefact rechazó el comprobante.';
    }

    private function message(array $response): ?string
    {
        foreach (['sunat_description', 'sunat_note', 'sunat_soap_error'] as $key) {
            $value = trim((string) ($response[$key] ?? ''));
            if ($value !== '' && $value !== '[]') {
                return Str::limit($value, 900, '…');
            }
        }

        return null;
    }

    private function code(array $response): ?string
    {
        $code = $response['sunat_responsecode'] ?? null;

        return $code === null || $code === '' ? null : Str::limit((string) $code, 90, '');
    }

    /** El resumen del XML firmado. El ERP solo lo guarda si tiene los 64 caracteres que espera su columna. */
    private function hash(array $response): ?string
    {
        $hash = trim((string) ($response['codigo_hash'] ?? $response['digest_value'] ?? ''));

        return $hash === '' ? null : $hash;
    }

    private function cdr(array $response): ?string
    {
        foreach (['enlace_del_cdr', 'key', 'enlace'] as $key) {
            $value = trim((string) ($response[$key] ?? ''));
            if ($value !== '') {
                return Str::limit($value, 190, '');
            }
        }

        return null;
    }

    /** Lo que se guarda de la respuesta. Nunca el token ni las cabeceras. */
    private function withoutSecrets(array $response): array
    {
        unset($response['token'], $response['authorization']);

        return $response;
    }

    private function looksDuplicated(array $response): bool
    {
        $text = mb_strtolower((string) $this->errorMessage($response));

        return $text !== '' && (str_contains($text, 'ya exist') || str_contains($text, 'duplicad') || str_contains($text, 'ya fue regist'));
    }

    // ------------------------------------------------------------------ utilidades

    private function type(array $document): int
    {
        $type = (string) $document['type'];
        if (! isset(self::TYPES[$type])) {
            throw new RuntimeException("Nubefact no recibe comprobantes de tipo {$type}.");
        }

        return self::TYPES[$type];
    }

    private function date(?string $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return date(self::DATE_FORMAT, strtotime($date));
    }

    /** Importes con 2 decimales y punto, sin separador de miles: como los pide Nubefact. */
    private function amount(float|int|string|null $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function seriesOf(string $fullNumber): string
    {
        return explode('-', $fullNumber)[0] ?? '';
    }

    private function numberOf(string $fullNumber): int
    {
        $parts = explode('-', $fullNumber);

        return (int) ($parts[1] ?? 0);
    }
}
