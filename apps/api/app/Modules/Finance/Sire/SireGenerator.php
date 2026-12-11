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
 * cuando no coinciden. Comparar es lo que se hace todos los meses; reemplazar, lo excepcional.
 *
 * Los importes van en la moneda del comprobante y el tipo de cambio viaja en su propia columna,
 * que es como lo pide el anexo. Un comprobante anulado va con los importes en 0.00 y no se
 * omite: la SUNAT lo espera así, porque su propuesta también lo tiene.
 */
class SireGenerator
{
    /**
     * @return array{rows: array<array<string>>, layout: array, totals: array, warnings: array<string>}
     */
    public static function build(string $tenantId, string $book, string $period, array $issuer): array
    {
        $rows = $book === 'RCE'
            ? self::purchases($tenantId, $period, $issuer)
            : self::sales($tenantId, $period, $issuer);

        $layout = $book === 'RCE' ? SireLayout::RCE : SireLayout::RVIE;
        $lines = [];
        $warnings = [];
        $base = 0.0;
        $igv = 0.0;
        $total = 0.0;

        foreach ($rows as $row) {
            $line = [];
            foreach ($layout as $field) {
                $line[] = self::clean($row[$field[0]] ?? '');
            }
            $lines[] = $line;
            $base += (float) ($row['_base'] ?? 0);
            $igv += (float) ($row['_igv'] ?? 0);
            $total += (float) ($row['_total'] ?? 0);
            if (($row['_warning'] ?? null) !== null) {
                $warnings[] = $row['_warning'];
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
            // Anulado: la línea va con importes en 0.00, no se omite.
            $void = in_array($invoice->status, ['VOID', 'CANCELLED'], true);
            $base = $void ? 0.0 : (float) $invoice->subtotal;
            $igv = $void ? 0.0 : (float) $invoice->tax_total;
            $total = $void ? 0.0 : (float) $invoice->total;

            $document = self::identity($invoice->customer_tax_id);

            return [
                'issuer_ruc' => $issuer['ruc'],
                'issuer_name' => $issuer['name'],
                'period' => $period,
                'car' => '',
                'issue_date' => self::date($invoice->issue_date),
                'due_date' => self::date($invoice->due_date),
                'document_type' => SireLayout::DOCUMENT_TYPES[$invoice->invoice_type] ?? '',
                'serie' => (string) ($invoice->series ?? ''),
                'number' => (string) ($invoice->number ?? $invoice->invoice_number ?? ''),
                'number_to' => '',
                'customer_document_type' => $document[0],
                'customer_document' => $document[1],
                'customer_name' => (string) ($invoice->customer_name ?? ''),
                'export_value' => self::amount(0),
                'taxable_base' => self::amount($base),
                'taxable_base_discount' => self::amount(0),
                'igv' => self::amount($igv),
                'igv_discount' => self::amount(0),
                'exempt' => self::amount(0),
                'unaffected' => self::amount(0),
                'isc' => self::amount(0),
                'ivap_base' => self::amount(0),
                'ivap' => self::amount(0),
                'other_charges' => self::amount(0),
                'total' => self::amount($total),
                'currency' => SireLayout::CURRENCIES[$invoice->currency] ?? (string) $invoice->currency,
                'exchange_rate' => $invoice->currency === 'PEN' ? '' : self::rate($invoice->exchange_rate),
                'reserved_28' => '',
                // Las notas de crédito modifican un comprobante; sin esa referencia la SUNAT la
                // rechaza. El sistema todavía no la guarda, así que se avisa en lugar de inventarla.
                'ref_issue_date' => '', 'ref_document_type' => '', 'ref_serie' => '', 'ref_number' => '',
                'contract' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => $invoice->invoice_type === 'CREDIT_NOTE'
                    ? 'Hay notas de crédito sin el comprobante que modifican. La SUNAT exige esa referencia (campos 29 a 32): hay que completarla a mano en el módulo del SIRE.'
                    : (! $void && $invoice->currency !== 'PEN' && $invoice->exchange_rate === null
                        ? 'Hay comprobantes en moneda extranjera sin tipo de cambio. El SIRE lo exige.'
                        : null),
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
                'detraction_code', 'detraction_amount',
            ]);

        return $invoices->map(function ($invoice) use ($issuer, $period) {
            $base = (float) $invoice->subtotal;
            $total = (float) $invoice->total;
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
                'number' => $parts[1] ?? '',
                'supplier_document_type' => $document[0],
                'supplier_document' => $document[1],
                'supplier_name' => (string) $invoice->supplier_name,
                'taxable_base' => self::amount($base),
                'igv' => self::amount($igv),
                'exempt' => self::amount(0),
                'unaffected' => self::amount(0),
                'isc' => self::amount(0),
                'other_charges' => self::amount(0),
                'total' => self::amount($total),
                'currency' => SireLayout::CURRENCIES[$invoice->currency] ?? (string) $invoice->currency,
                'exchange_rate' => $invoice->currency === 'PEN' ? '' : self::rate($invoice->exchange_rate),
                'detraction_code' => (string) ($invoice->detraction_code ?? ''),
                'detraction_number' => '',
                'detraction_date' => '',
                'ref_issue_date' => '', 'ref_document_type' => '', 'ref_serie' => '', 'ref_number' => '',
                '_base' => $base, '_igv' => $igv, '_total' => $total,
                '_warning' => $invoice->supplier_tax_id === null
                    ? 'Hay comprobantes de proveedor sin RUC. El RCE no los acepta así.'
                    : null,
            ];
        })->all();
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

    /** Importe con dos decimales. Un negativo lleva el signo adelante, como pide el anexo. */
    private static function amount($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private static function rate($value): string
    {
        return $value === null ? '' : number_format((float) $value, 3, '.', '');
    }

    /**
     * El contenido de un campo no puede llevar el separador: el formato no tiene escape, y un
     * pipe dentro de una razón social correría todas las columnas de esa línea.
     */
    private static function clean($value): string
    {
        return str_replace([SireLayout::SEPARATOR, "\r", "\n"], ' ', (string) $value);
    }
}
