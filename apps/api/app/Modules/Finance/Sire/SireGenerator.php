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
        $invoices = DB::table('invoices')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('issue_date')
            ->whereRaw("to_char(issue_date, 'YYYYMM') = ?", [$period])
            // Un borrador todavía no es un comprobante y no entra en el registro de ventas.
            ->whereIn('status', ['ISSUED', 'CORRECTED', 'PAID', 'PARTIALLY_PAID', 'OVERDUE', 'VOID', 'CANCELLED'])
            ->orderBy('issue_date')->orderBy('series')->orderBy('number')
            ->get([
                'id', 'invoice_type', 'series', 'number', 'invoice_number', 'issue_date', 'due_date',
                'currency', 'exchange_rate', 'subtotal', 'tax_total', 'total', 'status',
                'customer_tax_id', 'customer_name',
            ]);

        return $invoices->map(function ($invoice) use ($issuer, $period) {
            // Anulado: la línea va con importes en 0.00, no se omite. La propuesta de la SUNAT
            // también lo trae, así que omitirlo haría que las dos no coincidan.
            $void = in_array($invoice->status, ['VOID', 'CANCELLED'], true);
            $rate = self::usableRate($invoice->currency, $invoice->exchange_rate);
            // Una nota de crédito se anota en negativo.
            $sign = in_array($invoice->invoice_type, SireLayout::NEGATIVE_TYPES, true) ? -1 : 1;

            $base = $void ? 0.0 : self::toPen($invoice->subtotal, $rate) * $sign;
            $igv = $void ? 0.0 : self::toPen($invoice->tax_total, $rate) * $sign;
            $total = $void ? 0.0 : self::toPen($invoice->total, $rate) * $sign;

            $document = self::identity($invoice->customer_tax_id);
            $type = SireLayout::DOCUMENT_TYPES[$invoice->invoice_type] ?? '';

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
                // Una nota de crédito modifica un comprobante; sin esa referencia la SUNAT la
                // rechaza. El sistema todavía no la guarda, así que se avisa en lugar de inventarla.
                'ref_issue_date' => '', 'ref_document_type' => '', 'ref_serie' => '', 'ref_number' => '',
                'contract' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => self::saleWarning($invoice, $void, $rate),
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
                'subtotal', 'total', 'supplier_tax_id', 'supplier_name', 'status',
            ]);

        return $invoices->map(function ($invoice) use ($issuer, $period) {
            $rate = self::usableRate($invoice->currency, $invoice->exchange_rate);
            $base = self::toPen($invoice->subtotal, $rate);
            $total = self::toPen($invoice->total, $rate);
            // El IGV de una compra sale de la diferencia: la tabla guarda la base y el total.
            $igv = round($total - $base, 2);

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
                // 35 a 41: el Anexo 11 pide que se manden vacíos.
                'participation' => '', 'imb' => '', 'original_car' => '',
                'detraction_mark' => '', 'note_type' => '', 'document_state' => '', 'inconsistencies' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => $invoice->supplier_tax_id === null
                    ? 'Hay comprobantes de proveedor sin RUC. El RCE no los acepta así.'
                    : ($invoice->currency !== 'PEN' && $rate === null
                        ? 'Hay comprobantes en moneda extranjera sin tipo de cambio. El registro se lleva en soles, así que sin el tipo de cambio el importe no se puede convertir.'
                        : null),
            ];
        })->all();
    }

    private static function saleWarning(object $invoice, bool $void, ?float $rate): ?string
    {
        if (in_array($invoice->invoice_type, SireLayout::NEGATIVE_TYPES, true)) {
            return 'Hay notas de crédito sin el comprobante que modifican. La SUNAT exige esa referencia (campos 29 a 32): hay que completarla en el módulo del SIRE.';
        }
        if (! $void && $invoice->currency !== 'PEN' && $rate === null) {
            return 'Hay comprobantes en moneda extranjera sin tipo de cambio. El registro se lleva en soles, así que sin el tipo de cambio el importe no se puede convertir.';
        }

        return null;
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
            // Tildes y Ñ a su letra, carácter por carácter, para no perder la letra entera.
            $folded = @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
            if (is_string($folded)) {
                // Algunas versiones de iconv escriben "N~" o "'O": se queda solo la letra.
                $text = preg_replace('/[^\x20-\x7E]/', '', str_replace(['~', '`', '^', '"'], '', $folded)) ?? $text;
            }
        }

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }
}
