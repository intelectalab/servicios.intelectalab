<?php

namespace App\Modules\Accounting\Export;

/**
 * Catálogo de los datos que el sistema puede poner en cada fila de una exportación contable.
 *
 * Un formato (CONCAR, CONTASIS, SISCONT…) no es más que una lista ordenada de estas claves: lo
 * que cambia entre sistemas es el orden, el encabezado y el formato de la cifra, no el dato. Por
 * eso los formatos se declaran como datos (ver LedgerExportFormats) y no como código: adaptar
 * una exportación al sistema del contador de un cliente no necesita programar nada.
 *
 * Una fila de exportación es una **línea de asiento**, no un asiento: los sistemas contables
 * peruanos importan el detalle y agrupan por el número de asiento.
 */
class LedgerExportField
{
    /** Clave => [nombre visible, tipo]. El tipo decide cómo se escribe la celda. */
    public const FIELDS = [
        // Cabecera del asiento (se repite en cada línea, como esperan estos sistemas).
        'entry_number' => ['Número de asiento', 'text'],
        'entry_date' => ['Fecha del asiento', 'date'],
        'period' => ['Periodo', 'text'],
        'subdiary' => ['Subdiario', 'text'],
        'description' => ['Glosa', 'text'],
        'source_type' => ['Tipo de origen', 'text'],
        // Un asiento extornado sigue siendo un hecho contable y se exporta; la columna lo distingue.
        'entry_status' => ['Estado del asiento', 'text'],

        // Línea.
        'line_number' => ['Nº de línea', 'integer'],
        'account_code' => ['Cuenta contable', 'text'],
        'debit' => ['Debe', 'amount'],
        'credit' => ['Haber', 'amount'],
        // CONCAR y otros no traen dos columnas: traen una de importe y una marca D/H.
        'debit_credit_flag' => ['D/H', 'text'],
        'amount' => ['Importe', 'amount'],
        'line_note' => ['Glosa de la línea', 'text'],
        'cost_center' => ['Centro de costo', 'text'],

        // Tercero de la línea (el «anexo» de CONCAR).
        'party_document' => ['RUC o documento del tercero', 'text'],
        'party_name' => ['Nombre del tercero', 'text'],

        // Comprobante que originó el asiento.
        'document_type' => ['Tipo de comprobante', 'text'],
        'document_serie' => ['Serie', 'text'],
        'document_number' => ['Número', 'text'],
        'document_date' => ['Fecha del comprobante', 'date'],
        'document_due_date' => ['Fecha de vencimiento', 'date'],

        // Moneda.
        'currency' => ['Moneda', 'text'],
        'currency_code' => ['Código de moneda', 'text'],
        'exchange_rate' => ['Tipo de cambio', 'rate'],
    ];

    /** Nombre visible de una clave, para los encabezados y la pantalla. */
    public static function label(string $key): string
    {
        return self::FIELDS[$key][0] ?? $key;
    }

    public static function type(string $key): string
    {
        return self::FIELDS[$key][1] ?? 'text';
    }

    public static function exists(string $key): bool
    {
        return isset(self::FIELDS[$key]);
    }

    /** El catálogo como lo muestra la pantalla al armar un formato propio. */
    public static function catalog(): array
    {
        return collect(self::FIELDS)->map(fn (array $field, string $key) => [
            'key' => $key, 'label' => $field[0], 'type' => $field[1],
        ])->values()->all();
    }
}
