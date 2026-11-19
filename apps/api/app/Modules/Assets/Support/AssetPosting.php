<?php

namespace App\Modules\Assets\Support;

use App\Modules\Accounting\Support\Chart;
use App\Modules\Accounting\Support\Ledger;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de los activos fijos, todos en esta pieza: si jefatura decide llevar la contabilidad
 * fuera del ERP (D-43), aquí se cambia el asiento por el hecho contable que se envía, y nada más.
 *
 * - Activo registrado desde un comprobante ya contabilizado como gasto: se reclasifica al activo
 *   (D 33xx · H la cuenta de gasto del comprobante), para no tener gasto y depreciación a la vez.
 *   Si el comprobante ya usó una cuenta 33, no hace falta nada.
 * - Depreciación del mes: D 6814 por centro de costo · H 3913, un asiento por corrida.
 * - Baja: D 3913 lo acumulado · D 6551 el valor en libros · H 33xx el costo; en una venta además
 *   D 1653 · H 7561 por el precio de venta.
 *
 * Un activo sin comprobante (importado o registrado a mano) no deja asiento de compra: su costo ya
 * está en los libros (o se registra con un asiento de apertura).
 */
class AssetPosting
{
    /** Cuentas que usan los activos fijos (se agregan al plan de la empresa si le faltan). */
    public const ACCOUNTS = ['1653', '33', '3331', '3341', '3351', '3361', '3369', '3371', '39', '3913', '6551', '68', '6814', '75', '7561'];

    public const DEPRECIATION_EXPENSE = '6814';

    public const ACCUMULATED = '3913';

    public const DISPOSAL_COST = '6551';

    public const DISPOSAL_INCOME = '7561';

    public const SALE_RECEIVABLE = '1653';

    /** Las reglas, como se muestran en Plan de cuentas → Reglas automáticas. */
    public const RULES = [
        ['event' => 'asset.registered', 'label' => 'Activo registrado desde un comprobante contabilizado como gasto', 'lines' => 'D 33xx Activo fijo · H 63xx/65xx Gasto del comprobante'],
        ['event' => 'asset.depreciated', 'label' => 'Depreciación mensual de activos fijos', 'lines' => 'D 6814 Depreciación (por centro de costo) · H 3913 Depreciación acumulada'],
        ['event' => 'asset.disposed', 'label' => 'Baja de un activo fijo', 'lines' => 'D 3913 Acumulada · D 6551 Valor en libros · H 33xx Costo (venta: D 1653 · H 7561)'],
    ];

    /** Reclasificación al activo de lo que el comprobante llevó a gasto. */
    public static function reclassification(string $tenantId, object $asset, object $invoice, ?string $userId): ?string
    {
        if ($invoice->status !== 'APPROVED' || str_starts_with((string) $invoice->expense_account, '33')) {
            return null;
        }
        if (! Ledger::entryFor($tenantId, 'SUPPLIER_INVOICE', $invoice->id)) {
            return null;
        }
        Chart::require($tenantId, self::ACCOUNTS);
        $amount = round((float) $asset->acquisition_cost, 2);

        return Ledger::post($tenantId, $asset->acquisition_date,
            "Activo fijo {$asset->code} · {$asset->name} · desde {$invoice->doc_number}",
            ['type' => 'ASSET', 'id' => $asset->id, 'number' => $asset->code], [
                ['account' => $asset->account_code, 'debit' => $amount, 'note' => 'Reclasificación al activo fijo'],
                ['account' => $invoice->expense_account, 'credit' => $amount, 'cost_center_id' => $invoice->cost_center_id],
            ], $userId);
    }

    /** Depreciación de una corrida: el gasto por centro de costo contra la depreciación acumulada. */
    public static function depreciation(string $tenantId, string $runId, ?string $userId): ?string
    {
        $run = DB::table('ast_depreciation_runs')->where('tenant_id', $tenantId)->where('id', $runId)->first();
        if (! $run) {
            return null;
        }
        Chart::require($tenantId, self::ACCOUNTS);
        $byCenter = DB::table('ast_depreciation_lines')->where('run_id', $runId)
            ->groupBy('cost_center_id')->get(['cost_center_id', DB::raw('sum(amount) AS amount')]);
        $total = round((float) $byCenter->sum('amount'), 2);
        if ($total <= 0) {
            return null;
        }
        $lines = $byCenter->map(fn ($row) => ['account' => self::DEPRECIATION_EXPENSE, 'debit' => round((float) $row->amount, 2), 'cost_center_id' => $row->cost_center_id])->all();
        $lines[] = ['account' => self::ACCUMULATED, 'credit' => $total];

        return Ledger::post($tenantId, Depreciation::periodEnd($run->period), "Depreciación de activos fijos · {$run->period}",
            ['type' => 'DEPRECIATION', 'id' => $run->id, 'number' => "DEP-{$run->period}"], $lines, $userId);
    }

    /** Baja: sale el costo y lo acumulado; la diferencia es costo neto de enajenación; la venta, ingreso. */
    public static function disposal(string $tenantId, object $asset, ?string $userId): ?string
    {
        Chart::require($tenantId, self::ACCOUNTS);
        $cost = round((float) $asset->acquisition_cost, 2);
        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $book = round($cost - $accumulated, 2);
        $sale = $asset->disposal_type === 'SALE' ? round((float) $asset->disposal_amount, 2) : 0.0;
        $type = Depreciation::DISPOSAL_TYPES[$asset->disposal_type] ?? $asset->disposal_type;

        $lines = [
            ['account' => self::ACCUMULATED, 'debit' => $accumulated],
            ['account' => self::DISPOSAL_COST, 'debit' => $book, 'cost_center_id' => $asset->cost_center_id, 'note' => "Valor en libros · {$type}"],
            ['account' => $asset->account_code, 'credit' => $cost],
        ];
        if ($sale > 0) {
            $lines[] = ['account' => self::SALE_RECEIVABLE, 'debit' => $sale, 'note' => 'Precio de venta por cobrar'];
            $lines[] = ['account' => self::DISPOSAL_INCOME, 'credit' => $sale];
        }

        return Ledger::post($tenantId, $asset->disposed_on, "Baja de activo fijo {$asset->code} · {$asset->name} · {$type}",
            ['type' => 'ASSET_DISPOSAL', 'id' => $asset->id, 'number' => $asset->code], $lines, $userId);
    }
}
