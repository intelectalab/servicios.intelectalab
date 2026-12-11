<?php

namespace App\Modules\Accounting\Export;

use Illuminate\Support\Facades\DB;

/**
 * Formato de exportación propio de una empresa, guardado en `tenant_settings`.
 *
 * Existe porque los layouts de CONCAR, CONTASIS y SISCONT cambian entre versiones y entre
 * estudios contables. Cuando el contador de un cliente pide otro orden de columnas, otro
 * separador o otros códigos, se guarda aquí y manda sobre el preset: adaptar un cliente no
 * necesita un despliegue.
 *
 * No hay migración: `tenant_settings` ya existe, con su aislamiento por empresa y su clave única
 * por (empresa, clave).
 */
class AccountingExportSettings
{
    /** Una entrada por preset ajustado: `accounting_export.concar`, `accounting_export.contasis`… */
    private const PREFIX = 'accounting_export.';

    /** Lo que se puede ajustar de un preset. El resto del preset se mantiene. */
    private const EDITABLE = ['columns', 'delimiter', 'headers', 'date', 'decimals', 'decimal_separator', 'currency'];

    /**
     * El formato con el que se exporta: el preset, con lo que la empresa haya cambiado encima.
     *
     * @return array{label: string, note: string, columns: array, delimiter: ?string, headers: bool, date: string, decimals: int, decimal_separator: string, currency: string, customized: bool}|null
     */
    public static function resolve(string $tenantId, string $preset): ?array
    {
        $base = LedgerExportFormats::get($preset);
        if ($base === null) {
            return null;
        }

        $custom = self::stored($tenantId, $preset);

        return [...$base, ...$custom, 'customized' => $custom !== []];
    }

    /** Lo guardado para ese preset, ya validado. Vacío si la empresa no lo ha tocado. */
    public static function stored(string $tenantId, string $preset): array
    {
        $row = DB::table('tenant_settings')->where('tenant_id', $tenantId)
            ->where('setting_key', self::PREFIX.$preset)->value('setting_value');

        $value = is_string($row) ? json_decode($row, true) : $row;

        return is_array($value) ? self::clean($value) : [];
    }

    /** Guarda el ajuste de un preset. Un arreglo vacío lo devuelve al preset de fábrica. */
    public static function save(string $tenantId, string $preset, array $format): void
    {
        $clean = self::clean($format);

        if ($clean === []) {
            DB::table('tenant_settings')->where('tenant_id', $tenantId)->where('setting_key', self::PREFIX.$preset)->delete();

            return;
        }

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => self::PREFIX.$preset],
            ['setting_value' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'updated_at' => now()],
        );
    }

    /**
     * Deja solo lo que se puede ajustar y con valores que el exportador sabe escribir: lo guardado
     * viaja a `number_format` y a `Carbon::format`, así que no se acepta cualquier texto.
     */
    private static function clean(array $format): array
    {
        $clean = [];

        if (isset($format['columns']) && is_array($format['columns'])) {
            $columns = array_values(array_filter(
                array_map(fn ($key) => is_string($key) ? $key : null, $format['columns']),
                fn (?string $key) => $key !== null && LedgerExportField::exists($key),
            ));
            if ($columns !== []) {
                $clean['columns'] = array_slice($columns, 0, 60);
            }
        }
        if (isset($format['delimiter']) && is_string($format['delimiter']) && in_array($format['delimiter'], [',', ';', '|', "\t"], true)) {
            $clean['delimiter'] = $format['delimiter'];
        }
        if (isset($format['headers'])) {
            $clean['headers'] = (bool) $format['headers'];
        }
        if (isset($format['date']) && is_string($format['date']) && in_array($format['date'], ['d/m/Y', 'd-m-Y', 'Y-m-d', 'dmY', 'Ymd'], true)) {
            $clean['date'] = $format['date'];
        }
        if (isset($format['decimals']) && is_numeric($format['decimals'])) {
            $clean['decimals'] = max(0, min(4, (int) $format['decimals']));
        }
        if (isset($format['decimal_separator']) && in_array($format['decimal_separator'], ['.', ','], true)) {
            $clean['decimal_separator'] = $format['decimal_separator'];
        }
        if (isset($format['currency']) && in_array($format['currency'], ['iso', 'concar', 'numeric'], true)) {
            $clean['currency'] = $format['currency'];
        }
        return array_intersect_key($clean, array_flip(self::EDITABLE));
    }
}
