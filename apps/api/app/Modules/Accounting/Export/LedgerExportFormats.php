<?php

namespace App\Modules\Accounting\Export;

/**
 * Formatos de exportación de asientos hacia los sistemas contables que se usan en el Perú.
 *
 * ────────────────────────────────────────────────────────────────────────────────────────────
 * IMPORTANTE, LÉASE ANTES DE LA PRIMERA EXPORTACIÓN DE UN CLIENTE
 *
 * Estos layouts son el punto de partida, no la verdad. Cada uno de estos sistemas se instala en
 * el estudio contable y su plantilla de importación cambia entre versiones, y además cada
 * estudio suele tenerla retocada. Por eso:
 *
 *   1. La primera exportación de un cliente se manda al contador **para que la revise**, no para
 *      que la importe a ciegas.
 *   2. Si el contador pide otro orden, otros encabezados u otros códigos, no se toca el código:
 *      se guarda un formato propio de esa empresa (`AccountingExportSettings`), que manda sobre
 *      el preset.
 *   3. El formato «generico» lleva todas las columnas con su nombre en castellano: sirve para que
 *      el contador diga qué necesita, y para los estudios que trabajan con Excel.
 *
 * Decirle a un cliente que «exportamos a CONCAR» y entregarle un archivo que CONCAR rechaza es
 * peor que no tener la función. El preset acelera el 80 % del trabajo; el otro 20 % es una
 * conversación con el contador.
 * ────────────────────────────────────────────────────────────────────────────────────────────
 */
class LedgerExportFormats
{
    /**
     * Preset => definición.
     *
     *   label      nombre que ve el usuario
     *   note       lo que la pantalla le advierte antes de exportar
     *   delimiter  separador de columnas del archivo de texto (null = solo Excel)
     *   headers    si la primera fila lleva los nombres de las columnas
     *   date       formato de fecha
     *   decimals   decimales de los importes
     *   decimal_separator  coma o punto
     *   currency   cómo se nombra la moneda: `iso` (PEN/USD), `concar` (MN/US), `numeric` (1/2)
     *
     * Que el importe vaya en dos columnas (Debe y Haber) o en una sola con su marca D/H, como pide
     * CONCAR, lo decide la lista de columnas: `debit` y `credit` para lo primero, `amount` y
     * `debit_credit_flag` para lo segundo. No hay un interruptor aparte.
     *   columns    las claves del catálogo (LedgerExportField), en orden
     */
    public const PRESETS = [
        'generico' => [
            'label' => 'Genérico (todas las columnas)',
            'note' => 'Todas las columnas con su nombre en castellano. Es el que conviene mandarle al contador la primera vez, para que indique qué formato necesita.',
            'delimiter' => ';',
            'headers' => true,
            'date' => 'd/m/Y',
            'decimals' => 2,
            'decimal_separator' => '.',
            'currency' => 'iso',
            'columns' => [
                'entry_number', 'entry_date', 'period', 'line_number', 'account_code',
                'debit', 'credit', 'currency', 'exchange_rate', 'description', 'line_note',
                'document_type', 'document_serie', 'document_number', 'document_date', 'document_due_date',
                'party_document', 'party_name', 'cost_center', 'source_type', 'entry_status',
            ],
        ],
        'concar' => [
            'label' => 'CONCAR',
            'note' => 'Layout de partida para CONCAR. Pídele al contador que revise este archivo antes de importarlo: el subdiario, el orden de las columnas y los códigos de documento cambian entre instalaciones.',
            'delimiter' => ',',
            'headers' => true,
            'date' => 'd/m/Y',
            'decimals' => 2,
            'decimal_separator' => '.',
            // CONCAR nombra la moneda nacional MN y el dólar US.
            'currency' => 'concar',
            'columns' => [
                'subdiary', 'entry_number', 'entry_date', 'currency_code', 'description', 'exchange_rate',
                'account_code', 'party_document', 'cost_center', 'debit_credit_flag', 'amount',
                'document_type', 'document_number', 'document_date', 'document_due_date', 'line_note',
            ],
        ],
        'contasis' => [
            'label' => 'CONTASIS',
            'note' => 'Layout de partida para CONTASIS. Confírmalo con el contador: CONTASIS importa el registro con sus propios códigos de documento y de moneda.',
            'delimiter' => '|',
            'headers' => false,
            'date' => 'd/m/Y',
            'decimals' => 2,
            'decimal_separator' => '.',
            'currency' => 'numeric',
            'columns' => [
                'entry_number', 'line_number', 'entry_date', 'account_code', 'debit', 'credit',
                'document_type', 'document_serie', 'document_number', 'document_date',
                'party_document', 'party_name', 'currency_code', 'exchange_rate', 'description',
            ],
        ],
        'siscont' => [
            'label' => 'SISCONT',
            'note' => 'Layout de partida para SISCONT. Confírmalo con el contador antes de la primera importación.',
            'delimiter' => ',',
            'headers' => false,
            'date' => 'd/m/Y',
            'decimals' => 2,
            'decimal_separator' => '.',
            'currency' => 'numeric',
            'columns' => [
                'entry_number', 'entry_date', 'account_code', 'document_type', 'document_serie',
                'document_number', 'party_document', 'description', 'debit', 'credit',
                'currency_code', 'exchange_rate', 'document_due_date',
            ],
        ],
    ];

    /** Subdiario por tipo de origen, para los sistemas que lo piden (CONCAR). */
    public const SUBDIARIES = [
        'INVOICE' => '01',
        'SUPPLIER_INVOICE' => '02',
        'PAYMENT' => '03',
        'SUPPLIER_PAYMENT' => '04',
        'REFUND' => '05',
        'WITHHOLDING' => '06',
        'TRANSFER' => '07',
        'CASH_EXPENSE' => '08',
        'FX' => '09',
    ];

    public const DEFAULT_SUBDIARY = '00';

    public static function get(string $key): ?array
    {
        return self::PRESETS[$key] ?? null;
    }

    /** Los formatos que ofrece la pantalla, con su advertencia. */
    public static function options(): array
    {
        return collect(self::PRESETS)->map(fn (array $preset, string $key) => [
            'key' => $key,
            'label' => $preset['label'],
            'note' => $preset['note'],
            'columns' => array_map(fn (string $field) => ['key' => $field, 'label' => LedgerExportField::label($field)], $preset['columns']),
        ])->values()->all();
    }
}
