<?php

namespace App\Modules\Accounting\Export;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Arma las filas de una exportación de asientos hacia el sistema contable del estudio del cliente.
 *
 * Una fila por línea de asiento, con los datos del comprobante que la originó: eso es lo que
 * importan CONCAR, CONTASIS y SISCONT, y por eso el contador no necesita el Excel de ventas sino
 * los asientos ya armados.
 *
 * Salen **todos** los asientos del periodo, los extornados incluidos, y esto es a propósito.
 *
 * Al extornar, `Ledger::reverse()` crea un asiento nuevo con las líneas invertidas y marca el
 * original como `REVERSED`. Si la exportación filtrara por `POSTED` entregaría el extorno sin el
 * asiento que extorna, y el archivo no cuadraría: el contador recibiría un abono sin su cargo.
 * Un asiento extornado no es un asiento borrado, es un hecho contable que otro asiento deshace,
 * y los dos tienen que llegar a los libros. El estado viaja en su propia columna para que se
 * distingan.
 *
 * El asiento de cierre del ejercicio también sale: `Ledger::withoutYearClose()` lo esconde de los
 * reportes de resultados, pero para los libros del contador es un asiento como cualquier otro.
 *
 * Dentro de un mismo periodo el archivo cuadra siempre, porque cada asiento cuadra por separado.
 * Un extorno registrado en otro mes que su original es el caso normal en contabilidad y se
 * resuelve importando mes por mes, como ya se trabaja.
 */
class LedgerExporter
{
    /** Códigos de la tabla 10 de SUNAT (tipo de comprobante), que es lo que esperan estos sistemas. */
    public const SUNAT_DOCUMENT_TYPES = [
        'INVOICE' => '01',          // Factura
        'RECEIPT' => '03',          // Boleta de venta
        'CREDIT_NOTE' => '07',      // Nota de crédito
        'FACTURA' => '01',
        'RECIBO_HONORARIOS' => '02', // Recibo por honorarios
    ];

    /**
     * Filas listas para escribir, ya formateadas según el formato.
     *
     * @param  array  $format  definición del formato (preset o propio de la empresa)
     * @return array{columns: array<string>, rows: array<array<string>>, totals: array{debit: float, credit: float, lines: int, entries: int}}
     */
    public static function build(string $tenantId, string $from, string $to, array $format): array
    {
        $raw = self::query($tenantId, $from, $to);

        $columns = array_values(array_filter($format['columns'], fn (string $key) => LedgerExportField::exists($key)));
        $rows = [];
        $debit = 0.0;
        $credit = 0.0;
        $entries = [];

        foreach ($raw as $line) {
            $values = self::values($line, $format);
            $rows[] = array_map(fn (string $key) => $values[$key] ?? '', $columns);
            $debit += (float) $line->debit;
            $credit += (float) $line->credit;
            $entries[$line->entry_id] = true;
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'totals' => [
                'debit' => round($debit, 2),
                'credit' => round($credit, 2),
                'lines' => count($rows),
                'entries' => count($entries),
            ],
        ];
    }

    /**
     * Las líneas de asiento del periodo, con el tercero y el comprobante de origen.
     *
     * El tercero sale de la línea (`party_id`) cuando la tiene, y si no, del comprobante: un
     * asiento de venta lleva el cliente en la factura aunque la línea del IGV no apunte a nadie.
     */
    private static function query(string $tenantId, string $from, string $to): array
    {
        return DB::table('acc_journal_lines as l')
            ->join('acc_journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->leftJoin('invoices as inv', fn ($join) => $join->on('inv.id', '=', 'e.source_id')->where('e.source_type', '=', 'INVOICE'))
            ->leftJoin('supplier_invoices as si', fn ($join) => $join->on('si.id', '=', 'e.source_id')->where('e.source_type', '=', 'SUPPLIER_INVOICE'))
            ->leftJoin('parties as p', 'p.id', '=', 'l.party_id')
            ->leftJoin('organizations as o', 'o.party_id', '=', 'p.id')
            ->leftJoin('persons as pe', 'pe.party_id', '=', 'p.id')
            ->leftJoin('cost_centers as cc', 'cc.id', '=', 'l.cost_center_id')
            ->where('e.tenant_id', $tenantId)
            ->whereBetween('e.entry_date', [$from, $to])
            ->orderBy('e.entry_date')->orderBy('e.entry_number')->orderBy('l.position')
            ->select([
                'l.entry_id', 'l.position', 'l.account_code', 'l.debit', 'l.credit', 'l.note as line_note',
                'e.entry_number', 'e.entry_date', 'e.period', 'e.description', 'e.source_type', 'e.source_number', 'e.status',
                DB::raw('COALESCE(cc.code, cc.name) AS cost_center'),
                // Tipo, serie y número del comprobante: la factura de venta los trae separados y la
                // de compra en un solo campo, que se parte por el guion habitual (F001-123).
                DB::raw("COALESCE(inv.invoice_type, si.doc_type) AS document_kind"),
                DB::raw("COALESCE(inv.series, split_part(si.doc_number, '-', 1)) AS document_serie"),
                DB::raw("COALESCE(inv.number::text, NULLIF(split_part(si.doc_number, '-', 2), ''), si.doc_number) AS document_number"),
                DB::raw('COALESCE(inv.issue_date, si.issue_date) AS document_date'),
                DB::raw('COALESCE(inv.due_date, si.due_date) AS document_due_date'),
                DB::raw("COALESCE(inv.currency, si.currency, 'PEN') AS currency"),
                DB::raw('COALESCE(inv.exchange_rate, si.exchange_rate) AS exchange_rate'),
                DB::raw("COALESCE(o.tax_identifier, pe.document_number, inv.customer_tax_id, si.supplier_tax_id) AS party_document"),
                DB::raw("COALESCE(o.legal_name, concat_ws(' ', pe.given_names, pe.family_name), inv.customer_name, si.supplier_name) AS party_name"),
            ])
            ->get()->all();
    }

    /** Cada campo del catálogo, ya escrito como lo quiere el formato. */
    private static function values(object $line, array $format): array
    {
        $date = fn (?string $value) => $value ? Carbon::parse($value)->format($format['date'] ?? 'd/m/Y') : '';
        $amount = fn ($value) => self::number($value, (int) ($format['decimals'] ?? 2), (string) ($format['decimal_separator'] ?? '.'));

        $debit = (float) $line->debit;
        $credit = (float) $line->credit;
        // Una línea es al Debe o al Haber, nunca a los dos (Ledger::post lo garantiza).
        $isDebit = $debit > 0;

        return [
            'entry_number' => (string) $line->entry_number,
            'entry_date' => $date($line->entry_date),
            'period' => (string) $line->period,
            'subdiary' => LedgerExportFormats::SUBDIARIES[$line->source_type] ?? LedgerExportFormats::DEFAULT_SUBDIARY,
            'description' => (string) $line->description,
            'source_type' => (string) $line->source_type,
            'entry_status' => $line->status === 'REVERSED' ? 'Extornado' : 'Contabilizado',

            'line_number' => (string) $line->position,
            'account_code' => (string) $line->account_code,
            'debit' => $amount($debit),
            'credit' => $amount($credit),
            'debit_credit_flag' => $isDebit ? 'D' : 'H',
            'amount' => $amount($isDebit ? $debit : $credit),
            'line_note' => (string) ($line->line_note ?? ''),
            'cost_center' => (string) ($line->cost_center ?? ''),

            'party_document' => (string) ($line->party_document ?? ''),
            'party_name' => (string) ($line->party_name ?? ''),

            'document_type' => self::SUNAT_DOCUMENT_TYPES[$line->document_kind] ?? '',
            'document_serie' => (string) ($line->document_serie ?? ''),
            'document_number' => (string) ($line->document_number ?? $line->source_number ?? ''),
            'document_date' => $date($line->document_date),
            'document_due_date' => $date($line->document_due_date),

            'currency' => (string) $line->currency,
            'currency_code' => self::currency((string) $line->currency, (string) ($format['currency'] ?? 'iso')),
            // Sin tipo de cambio en soles se deja vacío y no 1: el contador distingue «es soles»
            // de «falta el tipo de cambio», y poner 1 taparía el segundo caso.
            'exchange_rate' => $line->exchange_rate === null ? '' : self::number($line->exchange_rate, 3, (string) ($format['decimal_separator'] ?? '.')),
        ];
    }

    /** Cifra con sus decimales y el separador que pide el formato, sin separador de miles. */
    private static function number($value, int $decimals, string $separator): string
    {
        return number_format((float) $value, $decimals, $separator, '');
    }

    /** La moneda como la nombra cada sistema. */
    private static function currency(string $currency, string $style): string
    {
        return match ($style) {
            // CONCAR: moneda nacional y dólares.
            'concar' => $currency === 'USD' ? 'US' : 'MN',
            // Tabla 02 de SUNAT: 1 = soles, 2 = dólares.
            'numeric' => $currency === 'USD' ? '2' : '1',
            default => $currency,
        };
    }
}
