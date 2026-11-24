<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Support\Inventory;
use App\Modules\Inventory\Support\InventoryPosting;
use App\Modules\Operations\Models\Project;
use App\Modules\Operations\Models\WorkOrder;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use App\Services\LocalTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inventario → Stock y kárdex (P-INV-02): saldo por artículo y almacén con su costo promedio y la
 * alerta de mínimo; kárdex valorizado; valorización a una fecha; y los movimientos que se registran
 * a mano (saldo inicial y ajustes con motivo). También los materiales de una OT o un proyecto:
 * consumo (descuenta del almacén y deja su costo aprobado) y devolución (revierte los dos).
 */
class StockController extends Controller
{
    private const ITEM = 'inv_items';

    public function stock(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = Inventory::anyWarehouse();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $low = "(w.kind <> 'MOBILE' AND i.min_stock > 0 AND s.quantity <= i.min_stock)";

        $query = DB::table('inv_stock as s')->join('inv_items as i', 'i.id', '=', 's.item_id')->join('inv_warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'w.custodian_id')
            ->where('s.tenant_id', $tenantId)->whereRaw("s.warehouse_id {$any}")
            ->select(['s.id', 's.quantity', 's.reserved', 's.avg_cost', 's.last_movement_at', 'i.id as item_id', 'i.code as item_code', 'i.name as item_name',
                'i.kind', 'i.unit', 'i.min_stock', 'i.reorder_qty', 'i.active as item_active', 'w.id as warehouse_id', 'w.code as warehouse_code',
                'w.name as warehouse_name', 'w.kind as warehouse_kind', 'u.name as custodian'])
            ->selectRaw("{$low} AS low")
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('s.warehouse_id', $request->query('warehouse_id')))
            ->when($request->filled('item_id'), fn ($q) => $q->where('s.item_id', $request->query('item_id')))
            ->when(isset(Inventory::KINDS[$request->query('kind')]), fn ($q) => $q->where('i.kind', $request->query('kind')))
            ->when($status === 'LOW', fn ($q) => $q->whereRaw($low))
            ->when($status === 'WITH', fn ($q) => $q->where('s.quantity', '>', 0))
            ->when($status === 'OUT', fn ($q) => $q->where('s.quantity', 0))
            ->when($status === '', fn ($q) => $q->where(fn ($w) => $w->where('s.quantity', '>', 0)->orWhereRaw($low)))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('i.code', 'ILIKE', $like)->orWhere('i.name', 'ILIKE', $like)->orWhere('i.barcode', $search)
                    ->orWhere('w.name', 'ILIKE', $like)->orWhere('w.code', 'ILIKE', $like));
            });
        ColumnFilters::apply($query, $request, [
            'item' => ColumnFilters::text("i.code || ' ' || i.name"),
            'warehouse' => ColumnFilters::text("w.code || ' ' || w.name"),
            'quantity' => ColumnFilters::number('s.quantity'),
            'avg_cost' => ColumnFilters::number('s.avg_cost'),
            'value' => ColumnFilters::number('s.quantity * s.avg_cost'),
        ]);
        ListSort::apply($query, $request, [
            'item' => 'i.code', 'warehouse' => 'w.code', 'quantity' => 's.quantity', 'min' => 'i.min_stock', 'avg_cost' => 's.avg_cost',
            'value' => 's.quantity * s.avg_cost', 'last' => 's.last_movement_at',
        ], fn ($q) => $q->orderByRaw("{$low} DESC")->orderBy('i.code')->orderBy('w.code'), 's.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($s) => [
            'id' => $s->id,
            'item' => ['id' => $s->item_id, 'code' => $s->item_code, 'name' => $s->item_name, 'kind' => $s->kind, 'kind_label' => Inventory::KINDS[$s->kind][0],
                'unit' => $s->unit, 'active' => (bool) $s->item_active],
            'warehouse' => ['id' => $s->warehouse_id, 'code' => $s->warehouse_code, 'name' => $s->warehouse_name, 'kind' => $s->warehouse_kind,
                'kind_label' => Inventory::WAREHOUSE_KINDS[$s->warehouse_kind], 'custodian' => $s->custodian],
            'quantity' => (float) $s->quantity, 'reserved' => (float) $s->reserved, 'available' => round((float) $s->quantity - (float) $s->reserved, 3),
            'min_stock' => (float) $s->min_stock, 'reorder_qty' => (float) $s->reorder_qty,
            'avg_cost' => round((float) $s->avg_cost, 4), 'value' => round((float) $s->quantity * (float) $s->avg_cost, 2),
            'low' => (bool) $s->low, 'last_movement_at' => $s->last_movement_at,
        ]);

        $base = fn () => DB::table('inv_stock as s')->join('inv_items as i', 'i.id', '=', 's.item_id')->join('inv_warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('s.tenant_id', $tenantId)->whereRaw("s.warehouse_id {$any}");
        $month = now(LocalTime::ZONE)->startOfMonth()->utc();

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'value' => round((float) $base()->sum(DB::raw('s.quantity * s.avg_cost')), 2),
                'lines' => $base()->where('s.quantity', '>', 0)->count(),
                'low' => $base()->whereRaw($low)->count(),
                'consumed_month' => round((float) DB::table('inv_movements')->where('tenant_id', $tenantId)->whereRaw("warehouse_id {$any}")
                    ->where('moved_at', '>=', $month)->whereIn('type', ['CONSUMPTION'])->sum('total_cost')
                    - (float) DB::table('inv_movements')->where('tenant_id', $tenantId)->whereRaw("warehouse_id {$any}")
                        ->where('moved_at', '>=', $month)->where('type', 'RETURN')->sum('total_cost'), 2),
                'month' => now(LocalTime::ZONE)->format('Y-m'),
            ],
        ]);
    }

    /** Kárdex valorizado: por artículo, almacén, tipo, OT, proyecto y fechas. */
    public function movements(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = Inventory::anyWarehouse();
        $search = trim((string) $request->query('search', ''));
        $query = DB::table('inv_movements as m')->join('inv_items as i', 'i.id', '=', 'm.item_id')->join('inv_warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('work_orders as wo', 'wo.id', '=', 'm.work_order_id')->leftJoin('projects as p', 'p.id', '=', 'm.project_id')
            ->leftJoin('inv_transfers as t', 't.id', '=', 'm.transfer_id')->leftJoin('inv_counts as c', 'c.id', '=', 'm.count_id')
            ->leftJoin('purchase_order_items as poi', 'poi.id', '=', 'm.purchase_order_item_id')->leftJoin('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
            ->where('m.tenant_id', $tenantId)->whereRaw("m.warehouse_id {$any}")
            ->select(['m.*', 'i.code as item_code', 'i.name as item_name', 'i.unit', 'w.code as warehouse_code', 'w.name as warehouse_name', 'u.name as user_name',
                'wo.code as wo_code', 'p.code as project_code', 'p.name as project_name', 't.number as transfer_number', 'c.number as count_number',
                'po.id as po_id', 'po.order_number as po_number'])
            ->selectRaw("(SELECT coalesce(sum(r.quantity), 0) FROM inv_movements r WHERE r.reverses_id = m.id AND r.type = 'RETURN') AS returned")
            ->when($request->filled('item_id'), fn ($q) => $q->where('m.item_id', $request->query('item_id')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('m.warehouse_id', $request->query('warehouse_id')))
            ->when(isset(Inventory::MOVEMENT_TYPES[$request->query('type')]), fn ($q) => $q->where('m.type', $request->query('type')))
            ->when($request->query('direction') === 'IN' || $request->query('direction') === 'OUT', fn ($q) => $q->where('m.direction', $request->query('direction')))
            ->when($request->filled('work_order_id'), fn ($q) => $q->where('m.work_order_id', $request->query('work_order_id')))
            ->when($request->filled('project_id'), fn ($q) => $q->where('m.project_id', $request->query('project_id')))
            ->when($request->filled('transfer_id'), fn ($q) => $q->where('m.transfer_id', $request->query('transfer_id')))
            ->when($request->filled('count_id'), fn ($q) => $q->where('m.count_id', $request->query('count_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('m.moved_at', '>=', $this->limaDay((string) $request->query('from'))))
            ->when($request->filled('to'), fn ($q) => $q->where('m.moved_at', '<', $this->limaDay((string) $request->query('to'))->addDay()))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('m.number', 'ILIKE', $like)->orWhere('i.code', 'ILIKE', $like)->orWhere('i.name', 'ILIKE', $like)
                    ->orWhere('m.reason', 'ILIKE', $like)->orWhere('wo.code', 'ILIKE', $like)->orWhere('p.code', 'ILIKE', $like));
            });
        ColumnFilters::apply($query, $request, [
            'number' => ColumnFilters::text('m.number'),
            'item' => ColumnFilters::text("i.code || ' ' || i.name"),
            'quantity' => ColumnFilters::number('m.quantity'),
            'total' => ColumnFilters::number('m.total_cost'),
            'date' => ColumnFilters::date('m.moved_at'),
        ]);
        ListSort::apply($query, $request, [
            'date' => 'm.moved_at', 'number' => 'm.number', 'item' => 'i.code', 'warehouse' => 'w.code',
            'type' => ListSort::labels('m.type', Inventory::MOVEMENT_TYPES), 'quantity' => 'm.quantity', 'unit_cost' => 'm.unit_cost', 'total' => 'm.total_cost',
            'balance' => 'm.balance_qty_after',
        ], fn ($q) => $q->orderByDesc('m.moved_at')->orderByDesc('m.created_at'), 'm.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 500));
        $page->getCollection()->transform(fn ($m) => $this->movementRow($m));

        return response()->json($page->toArray());
    }

    /** Valorización del inventario a una fecha, por almacén y por tipo de artículo. */
    public function valuation(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $request->validate(['date' => ['nullable', 'date', 'before_or_equal:'.LocalTime::today()->toDateString()]], ['date.before_or_equal' => 'La fecha no puede ser futura.']);
        $date = (string) ($request->query('date') ?: LocalTime::today()->toDateString());
        $until = $this->limaDay($date)->addDay();
        $any = Inventory::anyWarehouse();
        // El último movimiento de cada artículo y almacén hasta esa fecha da su saldo y su promedio.
        $rows = DB::select("SELECT DISTINCT ON (m.item_id, m.warehouse_id) m.item_id, m.warehouse_id, m.balance_qty_after, m.avg_cost_after,
                i.kind, i.code, i.name, i.unit, w.code AS warehouse_code, w.name AS warehouse_name, w.kind AS warehouse_kind
            FROM inv_movements m JOIN inv_items i ON i.id = m.item_id JOIN inv_warehouses w ON w.id = m.warehouse_id
            WHERE m.tenant_id = ? AND m.warehouse_id {$any} AND m.moved_at < ?
            ORDER BY m.item_id, m.warehouse_id, m.moved_at DESC, m.created_at DESC", [$tenantId, $until]);
        $lines = collect($rows)->filter(fn ($r) => (float) $r->balance_qty_after > 0)->map(fn ($r) => [
            'item' => ['id' => $r->item_id, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->unit, 'kind' => $r->kind, 'kind_label' => Inventory::KINDS[$r->kind][0]],
            'warehouse' => ['id' => $r->warehouse_id, 'code' => $r->warehouse_code, 'name' => $r->warehouse_name, 'kind_label' => Inventory::WAREHOUSE_KINDS[$r->warehouse_kind]],
            'quantity' => (float) $r->balance_qty_after, 'avg_cost' => round((float) $r->avg_cost_after, 4),
            'value' => round((float) $r->balance_qty_after * (float) $r->avg_cost_after, 2),
        ])->sortBy(fn ($l) => $l['warehouse']['code'].' '.$l['item']['code'])->values();

        return response()->json([
            'date' => $date,
            'total' => round($lines->sum('value'), 2),
            'by_warehouse' => $lines->groupBy('warehouse.id')->map(fn ($g) => ['warehouse' => $g[0]['warehouse'], 'items' => $g->count(), 'value' => round($g->sum('value'), 2)])->values(),
            'by_kind' => $lines->groupBy('item.kind')->map(fn ($g) => ['kind' => $g[0]['item']['kind'], 'label' => $g[0]['item']['kind_label'], 'items' => $g->count(), 'value' => round($g->sum('value'), 2)])->values(),
            'lines' => $lines,
        ]);
    }

    /**
     * Registrar un movimiento: saldo inicial o ajuste (con motivo), consumo en una OT o proyecto, o
     * la devolución de un consumo. Idempotente con la cabecera Idempotency-Key.
     */
    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $userId = (string) $request->user()->id;
        $data = $request->validate([
            'type' => ['required', Rule::in(['INITIAL', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT', 'CONSUMPTION', 'RETURN'])],
            'item_id' => ['required_unless:type,RETURN', 'nullable', 'uuid'],
            'warehouse_id' => ['required_unless:type,RETURN', 'nullable', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'reason' => ['nullable', 'string', 'max:500'],
            'work_order_id' => ['nullable', 'uuid'],
            'project_id' => ['nullable', 'uuid'],
            'reverses_id' => ['required_if:type,RETURN', 'nullable', 'uuid'],
        ], [
            'type.required' => 'Elige el tipo de movimiento.',
            'item_id.required_unless' => 'Elige el artículo.',
            'warehouse_id.required_unless' => 'Elige el almacén.',
            'quantity.required' => 'Indica la cantidad.',
            'quantity.gt' => 'La cantidad debe ser mayor que cero.',
            'reverses_id.required_if' => 'Elige el consumo que se devuelve.',
        ]);
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($data['type'] === 'RETURN') {
            return $this->returnConsumption($request, $tenantId, $userId, $data, $reason);
        }
        $item = Inventory::item($tenantId, $data['item_id']);
        $warehouse = Inventory::warehouse($tenantId, $data['warehouse_id']);
        $qty = Inventory::qty($data['quantity']);

        if (in_array($data['type'], ['ADJUSTMENT_IN', 'ADJUSTMENT_OUT'], true) && $reason === '') {
            throw ValidationException::withMessages(['reason' => ['Un ajuste necesita su motivo.']]);
        }
        $target = null;
        if ($data['type'] === 'CONSUMPTION') {
            $target = $this->target($data);
        }
        $cost = null;
        if (in_array($data['type'], ['INITIAL', 'ADJUSTMENT_IN'], true)) {
            $stock = Inventory::stock($tenantId, $item->id, $warehouse->id);
            // Sin costo indicado: el promedio del almacén o, si nunca tuvo, el de referencia del artículo.
            $cost = array_key_exists('unit_cost', $data) && $data['unit_cost'] !== null ? (float) $data['unit_cost']
                : ((float) $stock->avg_cost > 0 ? (float) $stock->avg_cost : (float) $item->default_cost);
        }
        if ($data['type'] === 'INITIAL' && DB::table('inv_movements')->where('tenant_id', $tenantId)->where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->exists()) {
            throw ValidationException::withMessages(['type' => ["{$item->code} ya tiene movimientos en {$warehouse->code}: usa un ajuste de entrada."]]);
        }

        $movement = DB::transaction(function () use ($request, $tenantId, $userId, $data, $item, $warehouse, $qty, $reason, $target, $cost) {
            $movement = Inventory::move($tenantId, $userId, [
                'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'type' => $data['type'], 'quantity' => $qty, 'unit_cost' => $cost ?? 0,
                'reason' => $reason, 'work_order_id' => $target['work_order_id'] ?? null, 'project_id' => $target['project_id'] ?? null,
            ]);
            $label = null;
            if ($data['type'] === 'CONSUMPTION') {
                $this->costEntry($tenantId, $userId, $movement, $item, $target);
                $label = $target['label'];
            }
            InventoryPosting::movement($tenantId, $movement, $userId, $label);
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory.'.strtolower($data['type']), entityType: 'InventoryItem', entityId: $item->id,
                afterData: ['movement' => $movement->number, 'warehouse' => $warehouse->code, 'quantity' => $qty, 'unit_cost' => (float) $movement->unit_cost, 'total' => (float) $movement->total_cost],
                metadata: ['note' => Inventory::MOVEMENT_TYPES[$data['type']].' · '.Inventory::shown($qty)." {$item->unit} · {$warehouse->code}".($label ? " · {$label}" : '').($reason !== '' ? " · {$reason}" : '')]);

            return $movement;
        });

        return response()->json($this->movementRow($this->movementFor($tenantId, $movement->id)), 201);
    }

    /** Materiales de una OT o un proyecto: lo consumido, lo devuelto y lo que queda por devolver. */
    public function materials(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $target = $this->target($request->only(['work_order_id', 'project_id']), false);
        $rows = DB::table('inv_movements as m')->join('inv_items as i', 'i.id', '=', 'm.item_id')->join('inv_warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)->where('m.type', 'CONSUMPTION')
            ->where($target['work_order_id'] ? 'm.work_order_id' : 'm.project_id', $target['work_order_id'] ?? $target['project_id'])
            ->orderByDesc('m.moved_at')
            ->get(['m.*', 'i.code as item_code', 'i.name as item_name', 'i.unit', 'w.code as warehouse_code', 'w.name as warehouse_name', 'u.name as user_name',
                DB::raw("(SELECT coalesce(sum(r.quantity), 0) FROM inv_movements r WHERE r.reverses_id = m.id AND r.type = 'RETURN') AS returned"),
                DB::raw("(SELECT coalesce(sum(r.total_cost), 0) FROM inv_movements r WHERE r.reverses_id = m.id AND r.type = 'RETURN') AS returned_cost")]);
        $any = Inventory::anyWarehouse();
        $visible = collect(DB::select("SELECT id FROM inv_warehouses WHERE tenant_id = ? AND id {$any}", [$tenantId]))->pluck('id')->all();

        return response()->json([
            'data' => $rows->map(fn ($m) => [
                ...$this->movementRow($m),
                'returned' => (float) $m->returned, 'pending' => round((float) $m->quantity - (float) $m->returned, 3),
                'net_cost' => round((float) $m->total_cost - (float) $m->returned_cost, 2),
                'can_return' => in_array($m->warehouse_id, $visible, true) && (float) $m->quantity > (float) $m->returned,
            ]),
            'total' => round((float) $rows->sum('total_cost') - (float) $rows->sum('returned_cost'), 2),
            'locked' => $target['locked'],
        ]);
    }

    // ------------------------------------------------------------------ Apoyo

    /** El instante en que empieza ese día en Lima (las horas se guardan en UTC). */
    private function limaDay(string $date): \Illuminate\Support\Carbon
    {
        try {
            return \Illuminate\Support\Carbon::parse(substr($date, 0, 10), LocalTime::ZONE)->startOfDay()->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => ['La fecha no es válida.']]);
        }
    }

    private function returnConsumption(Request $request, string $tenantId, string $userId, array $data, string $reason)
    {
        $original = DB::table('inv_movements')->where('tenant_id', $tenantId)->where('id', $data['reverses_id'])->where('type', 'CONSUMPTION')->first();
        if (! $original) {
            throw ValidationException::withMessages(['reverses_id' => ['No encontramos ese consumo.']]);
        }
        $warehouse = Inventory::warehouse($tenantId, $original->warehouse_id, 'reverses_id', false);
        $item = DB::table('inv_items')->where('id', $original->item_id)->first();
        $target = $this->target(['work_order_id' => $original->work_order_id, 'project_id' => $original->project_id]);
        $qty = Inventory::qty($data['quantity']);
        $returned = (float) DB::table('inv_movements')->where('reverses_id', $original->id)->where('type', 'RETURN')->sum('quantity');
        if ($returned + $qty > (float) $original->quantity + 0.0005) {
            throw ValidationException::withMessages(['quantity' => ['Se puede devolver hasta '.Inventory::shown((float) $original->quantity - $returned)." {$item->unit}."]]);
        }

        $movement = DB::transaction(function () use ($tenantId, $userId, $original, $warehouse, $item, $target, $qty, $reason) {
            $movement = Inventory::move($tenantId, $userId, [
                'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'type' => 'RETURN', 'quantity' => $qty, 'reverses_id' => $original->id,
                'reason' => $reason !== '' ? $reason : "Devolución de {$original->number}",
            ]);
            // El costo del consumo baja en lo devuelto; devuelto todo, deja de contar (queda rechazado con el motivo).
            $entry = DB::table('cost_entries')->where('tenant_id', $tenantId)->where('inventory_movement_id', $original->id)->first();
            if ($entry) {
                $left = round((float) $original->quantity - (float) DB::table('inv_movements')->where('reverses_id', $original->id)->where('type', 'RETURN')->sum('quantity'), 3);
                $update = $left > 0
                    ? ['quantity' => $left, 'amount' => round($left * (float) $original->unit_cost, 2)]
                    : ['status' => 'REJECTED', 'approved' => false, 'reject_reason' => "Material devuelto al almacén ({$movement->number})"];
                DB::table('cost_entries')->where('id', $entry->id)->update([...$update, 'updated_at' => now()]);
            }
            InventoryPosting::movement($tenantId, $movement, $userId, $target['label']);
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory.return', entityType: 'InventoryItem', entityId: $item->id,
                afterData: ['movement' => $movement->number, 'reverses' => $original->number, 'quantity' => $qty, 'total' => (float) $movement->total_cost],
                metadata: ['note' => 'Devolución · '.Inventory::shown($qty)." {$item->unit} · {$warehouse->code} · {$target['label']}"]);

            return $movement;
        });

        return response()->json($this->movementRow($this->movementFor($tenantId, $movement->id)), 201);
    }

    /** La OT o el proyecto del consumo, que la persona alcanza y que no está anulado. */
    private function target(array $data, bool $forWrite = true): array
    {
        $wo = $data['work_order_id'] ?? null;
        $project = $data['project_id'] ?? null;
        if (! $wo && ! $project) {
            throw ValidationException::withMessages(['work_order_id' => ['Indica la orden de trabajo o el proyecto donde se usó el material.']]);
        }
        if ($wo) {
            $row = Str::isUuid((string) $wo) ? WorkOrder::query()->find($wo) : null;
            if (! $row) {
                throw ValidationException::withMessages(['work_order_id' => ['No encontramos esa orden de trabajo (o no la tienes a tu alcance).']]);
            }
            $locked = $row->status === 'CANCELLED';
            if ($forWrite && $locked) {
                throw ValidationException::withMessages(['work_order_id' => ['La orden de trabajo está anulada: no registra materiales.']]);
            }

            return ['work_order_id' => $row->id, 'project_id' => null, 'label' => $row->code, 'branch_id' => $row->branch_id, 'locked' => $locked];
        }
        $row = Str::isUuid((string) $project) ? Project::query()->find($project) : null;
        if (! $row) {
            throw ValidationException::withMessages(['project_id' => ['No encontramos ese proyecto (o no lo tienes a tu alcance).']]);
        }
        $locked = in_array($row->status, ['CANCELLED', 'COMPLETED'], true);
        if ($forWrite && $locked) {
            throw ValidationException::withMessages(['project_id' => ['El proyecto está terminado o anulado: no registra materiales.']]);
        }

        return ['work_order_id' => null, 'project_id' => $row->id, 'label' => $row->code, 'branch_id' => $row->branch_id, 'locked' => $locked];
    }

    /** RN-INV-05: el consumo deja su costo directo, aprobado (el material ya salió del almacén). */
    private function costEntry(string $tenantId, string $userId, object $movement, object $item, array $target): void
    {
        DB::table('cost_entries')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'project_id' => $target['project_id'], 'work_order_id' => $target['work_order_id'],
            'category' => 'Materiales', 'description' => Str::limit("{$item->code} · {$item->name} ({$movement->number})", 500, ''),
            'quantity' => (float) $movement->quantity, 'unit_cost' => round((float) $movement->unit_cost, 4), 'amount' => round((float) $movement->total_cost, 2),
            'currency' => 'PEN', 'incurred_at' => LocalTime::today()->toDateString(), 'approved' => true, 'status' => 'APPROVED',
            'approved_by' => $userId, 'approved_at' => now(), 'created_by' => $userId, 'branch_id' => $target['branch_id'],
            'inventory_movement_id' => $movement->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function movementFor(string $tenantId, string $id): object
    {
        return DB::table('inv_movements as m')->join('inv_items as i', 'i.id', '=', 'm.item_id')->join('inv_warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)->where('m.id', $id)
            ->first(['m.*', 'i.code as item_code', 'i.name as item_name', 'i.unit', 'w.code as warehouse_code', 'w.name as warehouse_name', 'u.name as user_name']);
    }

    private function movementRow(object $m): array
    {
        $source = match (true) {
            ! empty($m->wo_code ?? null) => ['kind' => 'work_order', 'id' => $m->work_order_id, 'label' => $m->wo_code],
            ! empty($m->project_code ?? null) => ['kind' => 'project', 'id' => $m->project_id, 'label' => $m->project_code],
            ! empty($m->transfer_number ?? null) => ['kind' => 'transfer', 'id' => $m->transfer_id, 'label' => $m->transfer_number],
            ! empty($m->count_number ?? null) => ['kind' => 'count', 'id' => $m->count_id, 'label' => $m->count_number],
            ! empty($m->po_number ?? null) => ['kind' => 'purchase_order', 'id' => $m->po_id, 'label' => $m->po_number],
            default => null,
        };

        return [
            'id' => $m->id, 'number' => $m->number, 'type' => $m->type, 'type_label' => Inventory::MOVEMENT_TYPES[$m->type], 'direction' => $m->direction,
            'item' => ['id' => $m->item_id, 'code' => $m->item_code, 'name' => $m->item_name, 'unit' => $m->unit],
            'warehouse' => ['id' => $m->warehouse_id, 'code' => $m->warehouse_code, 'name' => $m->warehouse_name],
            'quantity' => (float) $m->quantity, 'unit_cost' => round((float) $m->unit_cost, 4), 'total_cost' => round((float) $m->total_cost, 2),
            'balance_after' => (float) $m->balance_qty_after, 'avg_cost_after' => round((float) $m->avg_cost_after, 4),
            'reason' => $m->reason, 'source' => $source, 'reverses_id' => $m->reverses_id, 'returned' => isset($m->returned) ? (float) $m->returned : 0.0,
            'moved_at' => $m->moved_at, 'user' => $m->user_name,
        ];
    }
}
