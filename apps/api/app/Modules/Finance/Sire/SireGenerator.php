<?php

namespace App\Modules\Finance\Sire;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Arma las líneas del RVIE (ventas) y del RCE (compras) del SIRE a partir de los comprobantes
 * del periodo.
 *
 * El SIRE no reemplaza a la facturación electrónica: la SUNAT ya tiene los comprobantes y arma
 * su propia propuesta. Este archivo sirve para dos cosas, las dos previstas en el Anexo N.º 3:
 * comparar la propuesta de la SUNAT con lo que dice el sistema de la empresa, y reemplazarla
 * cuando no coinciden. Comparar es lo de todos los meses; reemplazar, lo excepcional.
 *
 * Las reglas de contenido están en la cabecera de SireLayout. Las tres que más se equivocan:
 *
 *   1. **Los importes van en soles.** Un comprobante en dólares se convierte por su tipo de
 *      cambio, y la moneda y el tipo de cambio originales viajan en sus propias columnas.
 *   2. **Una nota de crédito va en negativo**, no como un importe positivo de otro tipo.
 *   3. **La línea termina en pipe.** Sin ese pipe final, la SUNAT devuelve el error 453.
 */
class SireGenerator
{
    /**
     * @param  array{ruc: string, name: string}  $issuer
     * @return array{rows: array<array<string>>, layout: array, totals: array, warnings: array<string>}
     */
    public static function build(string $tenantId, string $book, string $period, array $issuer): array
    {
        $documents = $book === 'RCE'
            ? self::purchases($tenantId, $period, $issuer)
            : self::sales($tenantId, $period, $issuer);

        $layout = SireLayout::of($book);
        $lines = [];
        $warnings = [];
        $base = 0.0;
        $igv = 0.0;
        $total = 0.0;

        foreach ($documents as $document) {
            $line = [];
            foreach ($layout as $field) {
                $line[] = self::clean($document[$field[0]] ?? '', in_array($field[0], SireLayout::TEXT_FIELDS, true));
            }
            $lines[] = $line;
            $base += (float) ($document['_base'] ?? 0);
            $igv += (float) ($document['_igv'] ?? 0);
            $total += (float) ($document['_total'] ?? 0);
            if (($document['_warning'] ?? null) !== null) {
                $warnings[] = $document['_warning'];
            }
        }

        return [
            'rows' => $lines,
            'layout' => SireLayout::describe($book),
            'totals' => [
                'rows' => count($lines),
                'base' => round($base, 2),
                'igv' => round($igv, 2),
                'total' => round($total, 2),
            ],
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** Una línea ya armada, con su pipe final. */
    public static function line(array $fields): string
    {
        return implode(SireLayout::SEPARATOR, $fields).(SireLayout::TRAILING_SEPARATOR ? SireLayout::SEPARATOR : '');
    }

    /** Comprobantes de venta del periodo: el RVIE. */
    private static function sales(string $tenantId, string $period, array $issuer): array
    {
        $invoices = DB::table('invoices as i')
            // El comprobante que modifica una nota de crédito: la base obliga a que lo tenga
            // (`invoices_credit_note_check`), así que para una nota el enlace siempre está. Lo
            // que puede faltar es su número o su fecha, si quedó en borrador.
            ->leftJoin('invoices as ref', 'ref.id', '=', 'i.related_invoice_id')
            ->where('i.tenant_id', $tenantId)
            ->whereNotNull('i.issue_date')
            ->whereRaw("to_char(i.issue_date, 'YYYYMM') = ?", [$period])
            // Un borrador todavía no es un comprobante y no entra en el registro de ventas.
            ->whereIn('i.status', ['ISSUED', 'CORRECTED', 'PAID', 'PARTIALLY_PAID', 'OVERDUE', 'VOID', 'CANCELLED'])
            ->orderBy('i.issue_date')->orderBy('i.series')->orderBy('i.number')
            ->get([
                'i.id', 'i.invoice_type', 'i.series', 'i.number', 'i.invoice_number', 'i.issue_date', 'i.due_date',
                'i.currency', 'i.exchange_rate', 'i.subtotal', 'i.tax_total', 'i.total', 'i.status',
                'i.customer_tax_id', 'i.customer_name', 'i.related_invoice_id',
                'ref.issue_date as ref_issue_date', 'ref.invoice_type as ref_invoice_type',
                'ref.series as ref_series', 'ref.number as ref_number', 'ref.invoice_number as ref_invoice_number',
            ]);

        return $invoices->map(function ($invoice) use ($issuer, $period) {
            // Anulado: la línea va con importes en 0.00, no se omite. La propuesta de la SUNAT
            // también lo trae, así que omitirlo haría que las dos no coincidan.
            $void = in_array($invoice->status, ['VOID', 'CANCELLED'], true);
            $rate = self::usableRate($invoice->currency, $invoice->exchange_rate);

            // Los importes se escriben con el signo que ya tienen guardado: una nota de crédito
            // se registra en negativo desde que se crea (InvoiceController), así que volver a
            // aplicarle el signo acá la dejaría en positivo y el registro sumaría la venta en
            // lugar de restarla. Si alguna llegara en positivo, se avisa más abajo.
            $base = $void ? 0.0 : self::toPen($invoice->subtotal, $rate);
            $igv = $void ? 0.0 : self::toPen($invoice->tax_total, $rate);
            $total = $void ? 0.0 : self::toPen($invoice->total, $rate);

            $document = self::identity($invoice->customer_tax_id);
            $type = SireLayout::DOCUMENT_TYPES[$invoice->invoice_type] ?? '';
            $reference = self::reference($invoice);

            return [
                'issuer_ruc' => $issuer['ruc'],
                'issuer_name' => $issuer['name'],
                'period' => $period,
                'car' => '',
                'issue_date' => self::date($invoice->issue_date),
                // La fecha de vencimiento es opcional y solo la llevan unos pocos tipos: una
                // fecha de más es una validación de más.
                'due_date' => in_array($type, SireLayout::DUE_DATE_TYPES, true) ? self::date($invoice->due_date) : '',
                'document_type' => $type,
                'serie' => (string) ($invoice->series ?? ''),
                'number' => self::number($invoice->number ?? $invoice->invoice_number),
                'number_to' => '',
                'customer_document_type' => $document[0],
                'customer_document' => $document[1],
                'customer_name' => (string) ($invoice->customer_name ?? ''),
                'export_value' => self::amount(0),
                'taxable_base' => self::amount($base),
                // El sistema no guarda los descuentos aparte de la base: van en cero y la base
                // ya viene neta. Si algún día se registran por separado, estos dos campos los
                // llevan en negativo y el 15 y el 17 pasan a ser la suma con signo.
                'taxable_base_discount' => self::amount(0),
                'igv' => self::amount($igv),
                'igv_discount' => self::amount(0),
                'exempt' => self::amount(0),
                'unaffected' => self::amount(0),
                'isc' => self::amount(0),
                'ivap_base' => self::amount(0),
                'ivap' => self::amount(0),
                'icbper' => self::amount(0),
                'other_charges' => self::amount(0),
                'total' => self::amount($total),
                'currency' => SireLayout::CURRENCIES[$invoice->currency] ?? (string) $invoice->currency,
                'exchange_rate' => $invoice->currency === 'PEN' ? '' : self::rate($invoice->exchange_rate),
                // El comprobante que modifica la nota de crédito. Sin esta referencia la SUNAT
                // la rechaza, y sale del enlace que la base ya obliga a guardar.
                'ref_issue_date' => $reference['issue_date'],
                'ref_document_type' => $reference['document_type'],
                'ref_serie' => $reference['serie'],
                'ref_number' => $reference['number'],
                'contract' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => self::saleWarning($invoice, $void, $rate, $reference),
            ];
        })->all();
    }

    /** Comprobantes de proveedor del periodo: el RCE. */
    private static function purchases(string $tenantId, string $period, array $issuer): array
    {
        $invoices = DB::table('supplier_invoices')
            ->where('tenant_id', $tenantId)
            ->whereRaw("to_char(issue_date, 'YYYYMM') = ?", [$period])
            ->orderBy('issue_date')->orderBy('doc_number')
            ->get([
                'id', 'doc_type', 'doc_number', 'issue_date', 'due_date', 'currency', 'exchange_rate',
                'subtotal', 'tax', 'total', 'supplier_tax_id', 'supplier_name', 'status',
                'detraction_code', 'detraction_amount',
            ]);

        return $invoices->map(function ($invoice) use ($issuer, $period) {
            $rate = self::usableRate($invoice->currency, $invoice->exchange_rate);
            $base = self::toPen($invoice->subtotal, $rate);
            $total = self::toPen($invoice->total, $rate);
            // El IGV sale de su propia columna y no de restar la base al total: así una compra
            // con otros cargos no los cuenta como impuesto.
            $igv = self::toPen($invoice->tax, $rate);

            $document = self::identity($invoice->supplier_tax_id);
            // El número viene junto (F001-123): el SIRE pide serie y número por separado.
            $parts = explode('-', (string) $invoice->doc_number, 2);

            return [
                'issuer_ruc' => $issuer['ruc'],
                'issuer_name' => $issuer['name'],
                'period' => $period,
                'car' => '',
                'issue_date' => self::date($invoice->issue_date),
                'due_date' => self::date($invoice->due_date),
                'document_type' => SireLayout::DOCUMENT_TYPES[$invoice->doc_type] ?? '',
                'serie' => $parts[0] ?? '',
                'dua_year' => '',
                'number' => self::number($parts[1] ?? ''),
                'number_to' => '',
                'supplier_document_type' => $document[0],
                'supplier_document' => $document[1],
                'supplier_name' => (string) $invoice->supplier_name,
                // Una empresa de servicios compra para operaciones gravadas: la primera pareja.
                // Las otras dos quedan en cero. Clasificar mal una compra cambia el crédito
                // fiscal, y DG es lo que el sistema ya asume al imputar el gasto.
                'base_dg' => self::amount($base),
                'igv_dg' => self::amount($igv),
                'base_dgng' => self::amount(0),
                'igv_dgng' => self::amount(0),
                'base_dng' => self::amount(0),
                'igv_dng' => self::amount(0),
                'non_taxable' => self::amount(0),
                'isc' => self::amount(0),
                'icbper' => self::amount(0),
                'other_charges' => self::amount(0),
                'total' => self::amount($total),
                'currency' => SireLayout::CURRENCIES[$invoice->currency] ?? (string) $invoice->currency,
                'exchange_rate' => $invoice->currency === 'PEN' ? '' : self::rate($invoice->exchange_rate),
                'ref_issue_date' => '', 'ref_document_type' => '', 'ref_serie' => '',
                'customs_office' => '', 'ref_number' => '', 'goods_class' => '', 'contract' => '',
                'participation' => '', 'imb' => '', 'original_car' => '',
                // Campo 38: una «D» en las filas sujetas al SPOT. Es el único de los cuatro
                // finales que lleva dato: el sistema ya sabe qué compras tienen detracción, y la
                // propuesta de la SUNAT también las marca, así que mandarlo vacío haría que las
                // dos no coincidan justo en las filas que al contador le importan.
                'detraction_mark' => self::detractionMark($invoice),
                'note_type' => '', 'document_state' => '', 'inconsistencies' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => $invoice->supplier_tax_id === null
                    ? 'Hay comprobantes de proveedor sin RUC. El RCE no los acepta así.'
                    : ($invoice->currency !== 'PEN' && $rate === null
                        ? 'Hay comprobantes en moneda extranjera sin tipo de cambio. El registro se lleva en soles, así que sin el tipo de cambio el importe no se puede convertir.'
                        : null),
            ];
        })->all();
    }

    /**
     * Los campos 29 a 32 del RVIE: el comprobante que modifica una nota de crédito.
     *
     * Solo las notas lo llevan; el resto va vacío. La referencia sale del comprobante enlazado,
     * y no del número guardado en texto, para que el tipo y la serie salgan de la misma fuente
     * que los emitió.
     *
     * @return array{issue_date: string, document_type: string, serie: string, number: string, missing: bool}
     */
    private static function reference(object $invoice): array
    {
        $empty = ['issue_date' => '', 'document_type' => '', 'serie' => '', 'number' => '', 'missing' => false];

        if (! in_array($invoice->invoice_type, SireLayout::NEGATIVE_TYPES, true)) {
            return $empty;
        }

        $number = $invoice->ref_number ?? null;
        $serie = $invoice->ref_series ?? null;
        // El enlace existe siempre, pero el comprobante enlazado puede no estar numerado todavía
        // (quedó en borrador): entonces la referencia no se puede armar y hay que avisar.
        if ($serie === null || $number === null || $invoice->ref_issue_date === null) {
            return [...$empty, 'missing' => true];
        }

        return [
            'issue_date' => self::date($invoice->ref_issue_date),
            'document_type' => SireLayout::DOCUMENT_TYPES[$invoice->ref_invoice_type] ?? '',
            'serie' => (string) $serie,
            'number' => self::number($number),
            'missing' => false,
        ];
    }

    private static function saleWarning(object $invoice, bool $void, ?float $rate, array $reference): ?string
    {
        if ($reference['missing']) {
            return 'Hay notas de crédito cuyo comprobante de origen todavía no está emitido, así que no se puede armar la referencia que la SUNAT exige (campos 29 a 32). Emite el comprobante o corrige la nota antes de presentar el registro.';
        }
        // Una nota de crédito se guarda en negativo. Si llega en positivo, el registro sumaría la
        // venta en lugar de restarla, y eso no se arregla solo: hay que revisar el comprobante.
        if (! $void && in_array($invoice->invoice_type, SireLayout::NEGATIVE_TYPES, true) && (float) $invoice->total > 0) {
            return 'Hay notas de crédito con importes en positivo. En el registro tienen que ir en negativo: revisa esos comprobantes antes de presentar.';
        }
        if (! $void && $invoice->currency !== 'PEN' && $rate === null) {
            return 'Hay comprobantes en moneda extranjera sin tipo de cambio. El registro se lleva en soles, así que sin el tipo de cambio el importe no se puede convertir.';
        }

        return null;
    }

    /**
     * Campo 38 del RCE: «D» si el comprobante está sujeto a detracción, vacío si no.
     *
     * Vale con que tenga código o importe: el código llega del catálogo 54 al registrar la
     * compra y el importe lo calcula el sistema, y cualquiera de los dos basta para afirmar que
     * la operación está sujeta al SPOT. El RVIE no tiene esta columna: es solo de compras.
     */
    private static function detractionMark(object $invoice): string
    {
        $code = trim((string) ($invoice->detraction_code ?? ''));

        return $code !== '' || (float) ($invoice->detraction_amount ?? 0) > 0 ? 'D' : '';
    }

    /**
     * Tipo de cambio con el que se convierte a soles, o null si no se puede convertir.
     *
     * Para un comprobante en soles es 1. Para uno en otra moneda sin tipo de cambio registrado
     * es null: el importe se escribe tal cual y se avisa, porque inventar un tipo de cambio
     * cambiaría una cifra que se declara.
     */
    private static function usableRate(?string $currency, $rate): ?float
    {
        if ($currency === 'PEN' || $currency === null) {
            return 1.0;
        }

        return $rate === null || (float) $rate <= 0 ? null : (float) $rate;
    }

    private static function toPen($amount, ?float $rate): float
    {
        return round((float) $amount * ($rate ?? 1.0), 2);
    }

    /** Tipo y número de documento de identidad, con los códigos de la tabla 2. */
    private static function identity(?string $document): array
    {
        $clean = preg_replace('/\D/', '', (string) $document) ?? '';
        if (strlen($clean) === 11) {
            return [SireLayout::IDENTITY_TYPES['RUC'], $clean];
        }
        if (strlen($clean) === 8) {
            return [SireLayout::IDENTITY_TYPES['DNI'], $clean];
        }
        // Sin documento: la RS 138-2023 manda un guion en los dos campos para los emitidos por OSE.
        return $clean === '' ? ['-', '-'] : ['', $clean];
    }

    private static function date(?string $value): string
    {
        return $value ? Carbon::parse($value)->format(SireLayout::DATE_FORMAT) : '';
    }

    /** El número del comprobante va sin ceros a la izquierda. */
    private static function number($value): string
    {
        $text = ltrim((string) $value, '0');

        return $text === '' && (string) $value !== '' ? '0' : $text;
    }

    /** Importe con dos decimales. El cero se escribe 0.00 y un negativo lleva el signo adelante. */
    private static function amount($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private static function rate($value): string
    {
        return $value === null ? '' : number_format((float) $value, 3, '.', '');
    }

    /**
     * Texto apto para un campo del archivo.
     *
     * Siempre: fuera los controles y el separador. El formato no tiene escape, así que el pipe se
     * quita en lugar de protegerse — uno dentro de una razón social correría todas las columnas
     * de esa línea.
     *
     * Solo en los campos de texto libre: las tildes y la Ñ se pliegan a su letra, porque el
     * archivo va en ASCII, y «/» y «\» pasan a «-», porque la tabla 12 los prohíbe. En los demás
     * campos no se toca nada de eso: las barras de una fecha DD/MM/AAAA son parte del formato, y
     * aplicarles la regla convertía «10/11/2026» en «10-11-2026».
     *
     * El «&» se conserva, porque las razones sociales lo llevan.
     */
    private static function clean($value, bool $freeText = false): string
    {
        $text = (string) $value;
        // Siempre: fuera los controles y el separador.
        $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? $text;
        $text = str_replace(SireLayout::SEPARATOR, ' ', $text);

        if ($freeText) {
            // La tabla 12 prohíbe estas dos barras en el texto.
            $text = str_replace(['/', '\\'], ['-', '-'], $text);
            // Tildes y Ñ a su letra: se separa la letra de su tilde (forma NFD) y se quita la tilde.
            // No se usa iconv para esto porque según el servidor escribe "'O" o "N~" en vez de la letra.
            $decomposed = class_exists(\Normalizer::class) ? \Normalizer::normalize($text, \Normalizer::FORM_D) : false;
            if (is_string($decomposed)) {
                $text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $text;
            } else {
                $folded = @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
                if (is_string($folded)) {
                    $text = str_replace(['~', '`', '^', '"'], '', $folded);
                }
            }
            // Lo que no sea ASCII imprimible se descarta.
            $text = preg_replace('/[^\x20-\x7E]/', '', $text) ?? $text;
        }

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }
}
