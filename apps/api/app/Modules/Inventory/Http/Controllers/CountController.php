<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Modules\Inventory\Support\Inventory;
use App\Modules\Inventory\Support\InventoryPosting;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inventario → Tomas de inventario (P-INV-05, máquina invCount): Borrador → En conteo (se congela
 * lo que dice el sistema) → Por aprobar (todo contado) → Aprobada (otra persona; genera un ajuste
 * por cada diferencia y un asiento). Por aprobar puede volver a conteo; borrador y conteo se anulan.
 */
class CountController extends Controller
{
    private const WAREHOUSE = '(SELECT w.code || \' · \' || w.name FROM inv_warehouses w WHERE w.id = inv_counts.warehouse_id)';

    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = Inventory::anyWarehouse();
        $search = trim((string) $request->query('search', ''));
        $query = DB::table('inv_counts')->where('inv_counts.tenant_id', $tenantId)->whereRaw("inv_counts.warehouse_id {$any}")
            ->select('inv_counts.*')->selectRaw(self::WAREHOUSE.' AS warehouse_label')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_counts.created_by) AS created_by_name')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_counts.approved_by) AS approved_by_name')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id) AS lines_count')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL) AS counted_count')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL AND l.counted_qty <> l.system_qty) AS diff_count')
            ->selectRaw('(SELECT coalesce(sum((l.counted_qty - l.system_qty) * l.unit_cost), 0) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL) AS diff_value')
            ->when(isset(Inventory::COUNT_STATES[$request->query('status')]), fn ($q) => $q->where('inv_counts.status', $request->query('status')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('inv_counts.warehouse_id', $request->query('warehouse_id')))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('inv_counts.number', 'ILIKE', $like)->orWhere('inv_counts.note', 'ILIKE', $like)->orWhereRaw(self::WAREHOUSE.' ILIKE ?', [$like]));
            });
        ColumnFilters::apply($query, $request, [
            'number' => ColumnFilters::text('inv_counts.number'),
            'warehouse' => ColumnFilters::text(self::WAREHOUSE),
            'created' => ColumnFilters::date('inv_counts.created_at'),
        ]);
        ListSort::apply($query, $request, [
            'number' => 'inv_counts.number', 'warehouse' => self::WAREHOUSE, 'created' => 'inv_counts.created_at',
            'status' => ListSort::labels('inv_counts.status', Inventory::COUNT_STATES),
        ], fn ($q) => $q->orderByRaw("CASE inv_counts.status WHEN 'SUBMITTED' THEN 0 WHEN 'COUNTING' THEN 1 WHEN 'DRAFT' THEN 2 ELSE 3 END")->orderByDesc('inv_counts.created_at'), 'inv_counts.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($c) => $this->row($c, (string) $request->user()->id));
        $base = fn () => DB::table('inv_counts')->where('tenant_id', $tenantId)->whereRaw("warehouse_id {$any}");
        $year = now(\App\Services\LocalTime::ZONE)->startOfYear()->utc();

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'open' => $base()->whereIn('status', ['DRAFT', 'COUNTING'])->count(),
                'to_approve' => $base()->where('status', 'SUBMITTED')->count(),
                'approved_year' => $base()->where('status', 'APPROVED')->where('approved_at', '>=', $year)->count(),
                'adjusted_year' => round((float) DB::table('inv_movements')->where('tenant_id', $tenantId)->whereNotNull('count_id')->where('moved_at', '>=', $year)
                    ->whereRaw("warehouse_id {$any}")->sum(DB::raw("CASE WHEN direction = 'IN' THEN total_cost ELSE -total_cost END")), 2),
            ],
        ]);
    }

    public function show(Request $request, string $count)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');

        return response()->json($this->detail($request, $tenantId, $this->find($tenantId, $count)));
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $request->validate([
            'warehouse_id' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['warehouse_id.required' => 'Elige el almacén que se cuenta.']);
        $warehouse = Inventory::warehouse($tenantId, $data['warehouse_id']);
        if (DB::table('inv_counts')->where('tenant_id', $tenantId)->where('warehouse_id', $warehouse->id)->whereIn('status', ['DRAFT', 'COUNTING', 'SUBMITTED'])->exists()) {
            throw ValidationException::withMessages(['warehouse_id' => ["{$warehouse->code} ya tiene una toma abierta: termínala o anúlala antes de empezar otra."]]);
        }
        $id = DB::transaction(function () use ($request, $tenantId, $warehouse, $data) {
            $id = (string) Str::uuid();
            $number = Inventory::number($tenantId, 'inv_counts', 'TOM');
            DB::table('inv_counts')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'number' => $number, 'warehouse_id' => $warehouse->id, 'status' => 'DRAFT',
                'note' => trim((string) ($data['note'] ?? '')) ?: null, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_count.create', entityType: 'InventoryCount', entityId: $id,
                afterData: ['number' => $number, 'warehouse' => $warehouse->code]);

            return $id;
        });

        return response()->json($this->detail($request, $tenantId, $this->find($tenantId, $id)), 201);
    }

    /** Lo contado (solo en conteo). Una cantidad vacía deja el artículo sin contar. */
    public function lines(Request $request, string $count)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($tenantId, $count);
        if ($row->status !== 'COUNTING') {
            throw ValidationException::withMessages(['status' => ['Lo contado se registra mientras la toma está en conteo.']]);
        }
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.id' => ['required', 'uuid'],
            'lines.*.counted_qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ], ['lines.required' => 'Indica lo contado.', 'lines.*.counted_qty.min' => 'Lo contado no puede ser negativo.', 'lines.*.counted_qty.numeric' => 'Lo contado debe ser un número.']);
        $ids = DB::table('inv_count_lines')->where('count_id', $row->id)->pluck('counted_qty', 'id');
        DB::transaction(function () use ($request, $tenantId, $row, $data, $ids) {
            $changed = 0;
            foreach ($data['lines'] as $line) {
                if (! $ids->has($line['id'])) {
                    throw ValidationException::withMessages(['lines' => ['Una de las líneas no es de esta toma.']]);
                }
                $qty = $line['counted_qty'] === null || $line['counted_qty'] === '' ? null : Inventory::qty($line['counted_qty']);
                $before = $ids[$line['id']] !== null ? (float) $ids[$line['id']] : null;
                if ($qty === $before) {
                    continue;
                }
                DB::table('inv_count_lines')->where('id', $line['id'])->update([
                    'counted_qty' => $qty, 'counted_by' => $qty === null ? null : $request->user()->id, 'counted_at' => $qty === null ? null : now(),
                ]);
                $changed++;
            }
            if ($changed > 0) {
                DB::table('inv_counts')->where('id', $row->id)->update(['updated_at' => now()]);
                AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_count.lines', entityType: 'InventoryCount', entityId: $row->id,
                    metadata: ['note' => "{$changed} artículo(s) contado(s)"]);
            }
        });

        return response()->json($this->detail($request, $tenantId, $this->find($tenantId, $row->id)));
    }

    public function transition(Request $request, string $count)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $userId = (string) $request->user()->id;
        $row = $this->find($tenantId, $count);
        $data = $request->validate([
            'to' => ['required', Rule::in(['COUNTING', 'SUBMITTED', 'APPROVED', 'CANCELLED'])],
            'reason' => [Rule::requiredIf(fn () => $request->input('to') === 'CANCELLED'), 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Indica el motivo de la anulación.']);
        $to = $data['to'];
        $allowed = ['DRAFT' => ['COUNTING', 'CANCELLED'], 'COUNTING' => ['SUBMITTED', 'CANCELLED'], 'SUBMITTED' => ['COUNTING', 'APPROVED']];
        if (! in_array($to, $allowed[$row->status] ?? [], true)) {
            throw ValidationException::withMessages(['to' => ['Ese cambio no es posible desde «'.Inventory::COUNT_STATES[$row->status].'».']]);
        }
        // Aprobar exige inventory.approve; lo demás (iniciar, enviar, devolver, anular), inventory.manage.
        if ($to !== 'APPROVED' && ! CheckPermission::granted($request, 'inventory.manage')) {
            abort(response()->json(['message' => 'No tienes el permiso requerido: inventory.manage', 'code' => 'PERMISSION_DENIED'], 403));
        }
        if ($to === 'APPROVED') {
            if (! CheckPermission::granted($request, 'inventory.approve')) {
                abort(response()->json(['message' => 'No tienes el permiso requerido: inventory.approve', 'code' => 'PERMISSION_DENIED'], 403));
            }
            if ($row->created_by === $userId) {
                throw ValidationException::withMessages(['to' => ['Quien creó la toma no la aprueba: debe aprobarla otra persona.']]);
            }
        }
        if ($to === 'SUBMITTED' && DB::table('inv_count_lines')->where('count_id', $row->id)->whereNull('counted_qty')->exists()) {
            throw ValidationException::withMessages(['to' => ['Falta contar algunos artículos: registra su cantidad (0 si no hay) antes de enviar a aprobación.']]);
        }

        DB::transaction(function () use ($tenantId, $userId, $row, $to, $data) {
            $locked = DB::table('inv_counts')->where('id', $row->id)->lockForUpdate()->first();
            if ($locked->status !== $row->status) {
                throw ValidationException::withMessages(['to' => ['La toma cambió mientras tanto: actualiza la página.']]);
            }
            $values = ['status' => $to, 'updated_at' => now()];
            $note = null;
            if ($to === 'COUNTING' && $row->status === 'DRAFT') {
                $values['started_at'] = now();
                $frozen = $this->freeze($tenantId, $row);
                $note = "{$frozen} artículo(s) a contar";
            }
            if ($to === 'SUBMITTED') {
                $values['submitted_at'] = now();
            }
            if ($to === 'CANCELLED') {
                $values['cancel_reason'] = trim((string) $data['reason']);
                $note = $values['cancel_reason'];
            }
            if ($to === 'APPROVED') {
                $values['approved_by'] = $userId;
                $values['approved_at'] = now();
            }
            DB::table('inv_counts')->where('id', $row->id)->update($values);
            if ($to === 'APPROVED') {
                $note = $this->adjust($tenantId, $userId, $row);
            }
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory_count.'.strtolower($to), entityType: 'InventoryCount', entityId: $row->id,
                beforeData: ['status' => $row->status], afterData: ['status' => $to], metadata: array_filter(['from' => $row->status, 'to' => $to, 'note' => $note]));
        });

        return response()->json($this->detail($request, $tenantId, $this->find($tenantId, $row->id)));
    }

    // ------------------------------------------------------------------ Apoyo

    /** Al iniciar el conteo: una línea por artículo del almacén (con stock o con movimientos), con lo que dice el sistema. */
    private function freeze(string $tenantId, object $count): int
    {
        $rows = DB::table('inv_stock as s')->join('inv_items as i', 'i.id', '=', 's.item_id')
            ->where('s.tenant_id', $tenantId)->where('s.warehouse_id', $count->warehouse_id)->where('i.track_stock', true)
            ->where(fn ($q) => $q->where('s.quantity', '>', 0)->orWhere('i.active', true))
            ->get(['s.item_id', 's.quantity', 's.avg_cost', 'i.default_cost']);
        foreach ($rows as $r) {
            DB::table('inv_count_lines')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'count_id' => $count->id, 'item_id' => $r->item_id,
                'system_qty' => (float) $r->quantity, 'unit_cost' => (float) $r->avg_cost > 0 ? (float) $r->avg_cost : (float) $r->default_cost,
            ]);
        }

        return $rows->count();
    }

    /** RN-INV-07: un ajuste por cada diferencia (contado − sistema congelado) y un asiento con todas. */
    private function adjust(string $tenantId, string $userId, object $count): string
    {
        $lines = DB::table('inv_count_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.count_id', $count->id)->whereNotNull('l.counted_qty')->whereColumn('l.counted_qty', '<>', 'l.system_qty')
            ->get(['l.*', 'i.code']);
        foreach ($lines as $line) {
            $diff = round((float) $line->counted_qty - (float) $line->system_qty, 3);
            Inventory::move($tenantId, $userId, [
                'item_id' => $line->item_id, 'warehouse_id' => $count->warehouse_id, 'type' => $diff > 0 ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT',
                'quantity' => abs($diff), 'unit_cost' => (float) $line->unit_cost, 'count_id' => $count->id, 'reason' => "Toma de inventario {$count->number}",
            ]);
        }
        $fresh = DB::table('inv_counts')->where('id', $count->id)->first();
        InventoryPosting::count($tenantId, $fresh, $userId);

        return $lines->isEmpty() ? 'Sin diferencias' : "{$lines->count()} ajuste(s) por diferencia";
    }

    private function find(string $tenantId, string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $any = Inventory::anyWarehouse();
        $row = DB::table('inv_counts')->where('tenant_id', $tenantId)->where('id', $id)->whereRaw("warehouse_id {$any}")
            ->select('inv_counts.*')->selectRaw(self::WAREHOUSE.' AS warehouse_label')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_counts.created_by) AS created_by_name')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_counts.approved_by) AS approved_by_name')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id) AS lines_count')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL) AS counted_count')
            ->selectRaw('(SELECT count(*) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL AND l.counted_qty <> l.system_qty) AS diff_count')
            ->selectRaw('(SELECT coalesce(sum((l.counted_qty - l.system_qty) * l.unit_cost), 0) FROM inv_count_lines l WHERE l.count_id = inv_counts.id AND l.counted_qty IS NOT NULL) AS diff_value')
            ->first();
        if (! $row) {
            abort(response()->json(['message' => 'Toma de inventario no encontrada.', 'code' => 'NOT_FOUND'], 404));
        }

        return $row;
    }

    private function row(object $c, string $userId): array
    {
        return [
            'id' => $c->id, 'number' => $c->number, 'status' => $c->status, 'status_label' => Inventory::COUNT_STATES[$c->status],
            'warehouse' => ['id' => $c->warehouse_id, 'label' => $c->warehouse_label],
            'lines_count' => (int) $c->lines_count, 'counted_count' => (int) $c->counted_count, 'diff_count' => (int) $c->diff_count,
            'diff_value' => round((float) $c->diff_value, 2),
            'started_at' => $c->started_at, 'submitted_at' => $c->submitted_at, 'approved_at' => $c->approved_at, 'approved_by' => $c->approved_by_name,
            'created_by' => $c->created_by_name, 'own' => $c->created_by === $userId, 'cancel_reason' => $c->cancel_reason, 'note' => $c->note,
            'created_at' => $c->created_at, 'lock_version' => (int) $c->lock_version,
        ];
    }

    private function detail(Request $request, string $tenantId, object $row): array
    {
        $detail = $this->row($row, (string) $request->user()->id);
        $detail['lines'] = DB::table('inv_count_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.counted_by')
            ->where('l.count_id', $row->id)->orderBy('i.code')
            ->get(['l.*', 'i.code', 'i.name', 'i.unit', 'i.barcode', 'u.name as counted_by_name'])
            ->map(fn ($l) => [
                'id' => $l->id, 'item' => ['id' => $l->item_id, 'code' => $l->code, 'name' => $l->name, 'unit' => $l->unit, 'barcode' => $l->barcode],
                'system_qty' => (float) $l->system_qty, 'counted_qty' => $l->counted_qty !== null ? (float) $l->counted_qty : null,
                'difference' => $l->counted_qty !== null ? round((float) $l->counted_qty - (float) $l->system_qty, 3) : null,
                'unit_cost' => round((float) $l->unit_cost, 4),
                'difference_value' => $l->counted_qty !== null ? round(((float) $l->counted_qty - (float) $l->system_qty) * (float) $l->unit_cost, 2) : null,
                'counted_by' => $l->counted_by_name, 'counted_at' => $l->counted_at,
            ]);
        $detail['can_approve'] = $row->status === 'SUBMITTED' && $row->created_by !== (string) $request->user()->id && CheckPermission::granted($request, 'inventory.approve');
        $detail['journal_entry'] = DB::table('acc_journal_entries')->where('tenant_id', $tenantId)->where('source_type', 'INVENTORY')->where('source_id', $row->id)
            ->first(['id', 'entry_number']);
        $detail['history'] = AuditHistory::for('InventoryCount', $row->id);

        return $detail;
    }
}
