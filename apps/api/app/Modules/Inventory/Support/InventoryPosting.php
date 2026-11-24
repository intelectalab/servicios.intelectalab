<?php

namespace App\Modules\Inventory\Support;

use App\Modules\Accounting\Support\Chart;
use App\Modules\Accounting\Support\Ledger;
use App\Services\LocalTime;
use Illuminate\Support\Facades\DB;

/**
 * Asientos del inventario, todos en esta pieza: si jefatura decide llevar la contabilidad fuera
 * del ERP (D-43), aquí se cambia el asiento por el hecho contable que se envía, y nada más.
 *
 * - La compra entra al almacén con el comprobante del proveedor en la cuenta 25 (D 25xx · H 4212):
 *   la recepción de la orden de compra no deja asiento, para no contarla dos veces.
 * - Consumo en una OT o proyecto: D 6563 Suministros y repuestos · H 25xx, al costo promedio.
 * - Devolución de un consumo: el inverso (D 25xx · H 6563), al costo con que salió.
 * - Ajuste (a mano, por diferencia de traslado o por toma de inventario): faltante D 6563 · H 25xx;
 *   sobrante D 25xx · H 6563. Una toma deja un solo asiento con todas sus diferencias.
 * - Saldo inicial y traslados: sin asiento (el saldo inicial ya está en los libros; un traslado
 *   no cambia de cuenta).
 */
class InventoryPosting
{
    /** Cuentas que usa el inventario (se agregan al plan de la empresa si le faltan). */
    public const ACCOUNTS = ['25', '2511', '2521', '2531', '65', '6563'];

    public const EXPENSE = '6563';

    /** Las reglas, como se muestran en Plan de cuentas → Reglas automáticas. */
    public const RULES = [
        ['event' => 'inventory.consumed', 'label' => 'Consumo de materiales en una OT o proyecto', 'lines' => 'D 6563 Suministros y repuestos · H 25xx Almacén (al costo promedio)'],
        ['event' => 'inventory.returned', 'label' => 'Devolución de materiales al almacén', 'lines' => 'D 25xx Almacén · H 6563 (al costo con que salió)'],
        ['event' => 'inventory.adjusted', 'label' => 'Ajuste de inventario (a mano, traslado o toma)', 'lines' => 'Faltante: D 6563 · H 25xx · Sobrante: D 25xx · H 6563'],
    ];

    /** Asiento de un movimiento suelto (consumo, devolución o ajuste). Los demás no dejan asiento. */
    public static function movement(string $tenantId, object $movement, ?string $userId, ?string $label = null): ?string
    {
        $amount = round((float) $movement->total_cost, 2);
        if ($amount <= 0 || ! in_array($movement->type, ['CONSUMPTION', 'RETURN', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT'], true)) {
            return null;
        }
        Chart::require($tenantId, self::ACCOUNTS);
        $item = DB::table('inv_items')->where('id', $movement->item_id)->first(['code', 'name', 'account_code']);
        $in = $movement->direction === 'IN';
        $type = Inventory::MOVEMENT_TYPES[$movement->type];

        return Ledger::post($tenantId, LocalTime::today()->toDateString(),
            "{$type} · {$item->code} {$item->name} · ".Inventory::shown($movement->quantity).($label ? " · {$label}" : ''),
            ['type' => 'INVENTORY', 'id' => $movement->id, 'number' => $movement->number], [
                ['account' => $in ? $item->account_code : self::EXPENSE, 'debit' => $amount],
                ['account' => $in ? self::EXPENSE : $item->account_code, 'credit' => $amount, 'note' => $movement->reason],
            ], $userId);
    }

    /** Una toma aprobada: un asiento con el faltante y el sobrante de cada cuenta 25. */
    public static function count(string $tenantId, object $count, ?string $userId): ?string
    {
        $rows = DB::table('inv_movements as m')->join('inv_items as i', 'i.id', '=', 'm.item_id')
            ->where('m.tenant_id', $tenantId)->where('m.count_id', $count->id)
            ->groupBy('i.account_code', 'm.direction')->get(['i.account_code', 'm.direction', DB::raw('sum(m.total_cost) AS amount')]);
        $lines = [];
        foreach ($rows as $row) {
            $amount = round((float) $row->amount, 2);
            if ($amount <= 0) {
                continue;
            }
            $in = $row->direction === 'IN';
            $lines[] = ['account' => $in ? $row->account_code : self::EXPENSE, 'debit' => $amount, 'note' => $in ? 'Sobrante' : 'Faltante'];
            $lines[] = ['account' => $in ? self::EXPENSE : $row->account_code, 'credit' => $amount];
        }
        if (! $lines) {
            return null;
        }
        Chart::require($tenantId, self::ACCOUNTS);

        return Ledger::post($tenantId, LocalTime::today()->toDateString(), "Toma de inventario {$count->number} · diferencias",
            ['type' => 'INVENTORY', 'id' => $count->id, 'number' => $count->number], $lines, $userId);
    }
}
