<?php

namespace App\Modules\Finance\Sire;

use Illuminate\Support\Facades\DB;

/**
 * Confirmación de que el contador de la empresa ya cotejó el layout del SIRE con la plantilla
 * oficial de la SUNAT.
 *
 * No es burocracia: de las posiciones del archivo, varias están deducidas y no tomadas del texto
 * oficial (ver SireLayout). Mientras nadie las haya cotejado, el archivo se entrega marcado como
 * «por validar», para que nadie lo presente creyendo que está comprobado. Una vez que el contador
 * lo revisa, queda constancia de quién y cuándo.
 */
class SireSettings
{
    private const KEY = 'sire.layout_confirmed';

    /** @return array{RVIE: ?array{by: ?string, at: string}, RCE: ?array{by: ?string, at: string}} */
    public static function status(string $tenantId): array
    {
        $row = DB::table('tenant_settings')->where('tenant_id', $tenantId)->where('setting_key', self::KEY)->value('setting_value');
        $value = is_string($row) ? json_decode($row, true) : $row;
        $value = is_array($value) ? $value : [];

        return [
            'RVIE' => self::entry($value['RVIE'] ?? null),
            'RCE' => self::entry($value['RCE'] ?? null),
        ];
    }

    public static function confirmed(string $tenantId, string $book): bool
    {
        return self::status($tenantId)[$book === 'RCE' ? 'RCE' : 'RVIE'] !== null;
    }

    /** Deja constancia de la revisión, o la retira si el contador encuentra algo movido. */
    public static function confirm(string $tenantId, string $book, ?string $userName, bool $confirmed): void
    {
        $current = self::status($tenantId);
        $book = $book === 'RCE' ? 'RCE' : 'RVIE';
        $current[$book] = $confirmed ? ['by' => $userName, 'at' => now()->toIso8601String()] : null;

        $value = array_filter($current, fn ($entry) => $entry !== null);

        if ($value === []) {
            DB::table('tenant_settings')->where('tenant_id', $tenantId)->where('setting_key', self::KEY)->delete();

            return;
        }

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => self::KEY],
            ['setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()],
        );
    }

    private static function entry($value): ?array
    {
        return is_array($value) && isset($value['at'])
            ? ['by' => is_string($value['by'] ?? null) ? $value['by'] : null, 'at' => (string) $value['at']]
            : null;
    }
}
