<?php

namespace App\Console\Commands;

use App\Modules\Inventory\Support\Inventory;
use App\Services\LocalTime;
use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Alertas de reposición (HU-JOB-INV-REORDER, RN-INV-08): cada día, por cada artículo con stock
 * igual o menor a su mínimo en un almacén principal o de sede, un aviso a quienes gestionan el
 * inventario de ese almacén, una sola vez por artículo, almacén y día. El almacén móvil del técnico
 * se repone con traslados, no con compras.
 */
class InventoryReorder extends Command
{
    protected $signature = 'inventory:reorder';

    protected $description = 'Avisa los artículos bajo su mínimo (una vez por artículo, almacén y día)';

    public function handle(): int
    {
        $today = LocalTime::today()->toDateString();
        $sent = 0;
        $tenants = DB::table('tenants')->where('status', 'ACTIVE')->orderBy('created_at')->pluck('id');
        foreach ($tenants as $tenantId) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenantId]);
                $enabled = DB::table('tenant_modules')->where('tenant_id', $tenantId)->whereRaw("upper(module_code) = 'INVENTARIO'")->where('enabled', true)->exists();
                if (! $enabled) {
                    continue;
                }
                request()->attributes->set('tenant_id', (string) $tenantId);
                $low = DB::table('inv_stock as s')->join('inv_items as i', 'i.id', '=', 's.item_id')->join('inv_warehouses as w', 'w.id', '=', 's.warehouse_id')
                    ->where('s.tenant_id', $tenantId)->where('w.kind', '<>', 'MOBILE')->where('w.active', true)->where('i.active', true)->where('i.track_stock', true)
                    ->where('i.min_stock', '>', 0)->whereColumn('s.quantity', '<=', 'i.min_stock')
                    ->whereNotExists(fn ($q) => $q->from('inv_reorder_notices as n')->whereColumn('n.item_id', 's.item_id')->whereColumn('n.warehouse_id', 's.warehouse_id')->where('n.notified_on', $today))
                    ->get(['s.item_id', 's.warehouse_id', 's.quantity', 'i.code', 'i.name', 'i.unit', 'i.min_stock', 'i.reorder_qty', 'w.code as warehouse_code', 'w.branch_id']);
                if ($low->isEmpty()) {
                    continue;
                }
                $holders = Notifier::withPermission('inventory.manage');
                foreach ($low as $row) {
                    $inserted = DB::table('inv_reorder_notices')->insertOrIgnore([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'item_id' => $row->item_id, 'warehouse_id' => $row->warehouse_id,
                        'notified_on' => $today, 'quantity' => $row->quantity,
                    ]);
                    if (! $inserted) {
                        continue;
                    }
                    // Solo a quien alcanza ese almacén (su sede o toda la empresa).
                    $recipients = array_values(array_filter($holders, function (string $userId) use ($tenantId, $row) {
                        $query = \App\Modules\Inventory\Models\Warehouse::ignoringAccessScope()->whereKey($row->warehouse_id);
                        \App\Services\AccessScope::applyFor($query, 'inventory', (string) $tenantId, $userId);

                        return $query->exists();
                    }));
                    $text = "{$row->code} · {$row->name}: quedan ".Inventory::shown($row->quantity)." {$row->unit} en {$row->warehouse_code} (mínimo ".Inventory::shown($row->min_stock).')'
                        .((float) $row->reorder_qty > 0 ? '. Reponer '.Inventory::shown($row->reorder_qty)." {$row->unit}." : '.');
                    Notifier::send('inventory.reorder', 'Artículo bajo su mínimo', $text, "/inventory/items/{$row->item_id}", $recipients);
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');
        $this->info("Inventario: {$sent} aviso(s) de reposición.");

        return self::SUCCESS;
    }
}
