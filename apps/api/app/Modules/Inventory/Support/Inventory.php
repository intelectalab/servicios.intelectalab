<?php

namespace App\Modules\Inventory\Support;

use App\Modules\Inventory\Models\Warehouse;
use App\Services\LocalTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario y almacén (kit v1.5 D-42). Aquí se registran todos los movimientos: el kárdex es solo
 * alta y la base (apply_inv_movement) bloquea la fila del saldo, valoriza la salida al promedio
 * vigente, recalcula el promedio de la entrada y rechaza una salida mayor al disponible. Costeo
 * por promedio ponderado por almacén (D-47).
 */
class Inventory
{
    /** Tipo de artículo => [nombre, cuenta 25 por defecto]. */
    public const KINDS = [
        'MATERIAL' => ['Material', '2511'],
        'REPUESTO' => ['Repuesto', '2531'],
        'CONSUMIBLE' => ['Consumible', '2521'],
        'HERRAMIENTA' => ['Herramienta', '2521'],
    ];

    /** Unidades de medida (códigos de SUNAT, catálogo 03). */
    public const UNITS = [
        'NIU' => 'Unidad', 'MTR' => 'Metro', 'KGM' => 'Kilogramo', 'LTR' => 'Litro', 'GLL' => 'Galón', 'BX' => 'Caja',
        'PK' => 'Paquete', 'RO' => 'Rollo', 'SET' => 'Juego', 'PR' => 'Par', 'MTK' => 'Metro cuadrado',
    ];

    public const WAREHOUSE_KINDS = ['MAIN' => 'Principal', 'BRANCH' => 'De sede', 'MOBILE' => 'Móvil (técnico)'];

    public const MOVEMENT_TYPES = [
        'INITIAL' => 'Saldo inicial', 'PURCHASE_RECEIPT' => 'Ingreso por compra', 'CONSUMPTION' => 'Consumo', 'RETURN' => 'Devolución',
        'TRANSFER_OUT' => 'Traslado (salida)', 'TRANSFER_IN' => 'Traslado (entrada)', 'ADJUSTMENT_IN' => 'Ajuste (entrada)', 'ADJUSTMENT_OUT' => 'Ajuste (salida)',
    ];

    /** Lo que se registra a mano desde Stock y kárdex (los demás salen de su documento). */
    public const MANUAL_TYPES = ['INITIAL', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT'];

    public const IN_TYPES = ['INITIAL', 'PURCHASE_RECEIPT', 'RETURN', 'TRANSFER_IN', 'ADJUSTMENT_IN'];

    public const TRANSFER_STATES = ['DRAFT' => 'Borrador', 'IN_TRANSIT' => 'En tránsito', 'RECEIVED' => 'Recibido', 'CANCELLED' => 'Anulado'];

    public const COUNT_STATES = ['DRAFT' => 'Borrador', 'COUNTING' => 'En conteo', 'SUBMITTED' => 'Por aprobar', 'APPROVED' => 'Aprobada', 'CANCELLED' => 'Anulada'];

    /**
     * Registra un movimiento y devuelve la fila guardada (con su costo y el saldo resultante).
     * Debe llamarse dentro de una transacción.
     *
     * @param  array{item_id: string, warehouse_id: string, type: string, quantity: float, unit_cost?: float, reason?: ?string,
     *               work_order_id?: ?string, project_id?: ?string, purchase_order_item_id?: ?string, transfer_id?: ?string,
     *               count_id?: ?string, reverses_id?: ?string, moved_at?: mixed}  $data
     */
    public static function move(string $tenantId, string $userId, array $data): object
    {
        $id = (string) Str::uuid();
        DB::table('inv_movements')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'number' => self::number($tenantId, 'inv_movements', 'MOV', 6),
            'item_id' => $data['item_id'], 'warehouse_id' => $data['warehouse_id'], 'type' => $data['type'],
            'direction' => in_array($data['type'], self::IN_TYPES, true) ? 'IN' : 'OUT',
            'quantity' => round((float) $data['quantity'], 3), 'unit_cost' => round((float) ($data['unit_cost'] ?? 0), 6),
            'work_order_id' => $data['work_order_id'] ?? null, 'project_id' => $data['project_id'] ?? null,
            'purchase_order_item_id' => $data['purchase_order_item_id'] ?? null, 'transfer_id' => $data['transfer_id'] ?? null,
            'count_id' => $data['count_id'] ?? null, 'reverses_id' => $data['reverses_id'] ?? null,
            'client_op_id' => $data['client_op_id'] ?? null,
            'reason' => isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null,
            'moved_at' => $data['moved_at'] ?? DB::raw('clock_timestamp()'), 'user_id' => $userId,
            'created_at' => DB::raw('clock_timestamp()'),
        ]);

        return DB::table('inv_movements')->where('id', $id)->first();
    }

    /** Saldo y promedio de un artículo en un almacén (cero si nunca tuvo). */
    public static function stock(string $tenantId, string $itemId, string $warehouseId): object
    {
        return DB::table('inv_stock')->where('tenant_id', $tenantId)->where('item_id', $itemId)->where('warehouse_id', $warehouseId)
            ->first(['quantity', 'reserved', 'avg_cost']) ?? (object) ['quantity' => 0, 'reserved' => 0, 'avg_cost' => 0];
    }

    /**
     * Correlativo por empresa y año (PREFIJO-AAAA-000001). Ordena por el número, no por el texto,
     * para que el 10000 venga después del 9999. Dentro de una transacción.
     */
    public static function number(string $tenantId, string $table, string $prefix, int $digits = 4, string $column = 'number'): string
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ["{$tenantId}:{$table}:{$column}"]);
        $year = LocalTime::today()->format('Y');
        $last = DB::table($table)->where('tenant_id', $tenantId)->where($column, 'like', "{$prefix}-{$year}-%")
            ->whereRaw("{$column} ~ ?", ['^'.preg_quote($prefix).'-[0-9]{4}-[0-9]+$'])
            ->max(DB::raw("(regexp_replace({$column}, '^.*-', ''))::int"));

        return sprintf('%s-%s-%0'.$digits.'d', $prefix, $year, ((int) $last) + 1);
    }

    /**
     * Condición SQL «= ANY('{...}'::uuid[])» con los almacenes que la persona alcanza. Los ids son
     * uuid leídos de la base: no llevan nada que escapar.
     */
    public static function anyWarehouse(): string
    {
        $ids = array_filter(self::visibleWarehouses()->pluck('inv_warehouses.id')->all(), fn ($id) => Str::isUuid((string) $id));

        return "= ANY('{".implode(',', $ids)."}'::uuid[])";
    }

    /** Almacenes que la persona alcanza (su sede, el que custodia o todos), para filtrar lo demás. */
    public static function visibleWarehouses()
    {
        return Warehouse::query()->select('inv_warehouses.id');
    }

    /** Un almacén que la persona alcanza, o 422 con el campo indicado. */
    public static function warehouse(string $tenantId, ?string $id, string $field = 'warehouse_id', bool $active = true): object
    {
        $row = $id && Str::isUuid($id) ? Warehouse::query()->where('inv_warehouses.id', $id)->first() : null;
        if (! $row) {
            throw ValidationException::withMessages([$field => ['Elige un almacén que tengas a tu alcance.']]);
        }
        if ($active && ! $row->active) {
            throw ValidationException::withMessages([$field => ["El almacén {$row->code} está inactivo."]]);
        }

        return (object) $row->getAttributes();
    }

    /** Un artículo activo de la empresa que lleva stock, o 422. */
    public static function item(string $tenantId, ?string $id, string $field = 'item_id'): object
    {
        $row = $id && Str::isUuid($id) ? DB::table('inv_items')->where('tenant_id', $tenantId)->where('id', $id)->first() : null;
        if (! $row) {
            throw ValidationException::withMessages([$field => ['Elige un artículo de la lista.']]);
        }
        if (! $row->active || ! $row->track_stock) {
            throw ValidationException::withMessages([$field => ["El artículo {$row->code} está inactivo o no lleva stock."]]);
        }

        return $row;
    }

    public static function qty(float|string|null $value): float
    {
        return round((float) $value, 3);
    }

    /** Cantidad para mostrar: sin ceros de más (2.5, no 2.500). */
    public static function shown(float|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }
}
