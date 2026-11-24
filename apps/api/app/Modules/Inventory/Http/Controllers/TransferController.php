<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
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
 * Inventario → Traslados entre almacenes (P-INV-04, máquina invTransfer): Borrador → En tránsito
 * (sale del origen al despachar) → Recibido (entra al destino lo recibido; la diferencia exige
 * motivo y queda como ajuste de salida en el destino). Un borrador se anula con motivo.
 */
class TransferController extends Controller
{
    private const FROM = '(SELECT w.code || \' · \' || w.name FROM inv_warehouses w WHERE w.id = inv_transfers.from_warehouse_id)';

    private const TO = '(SELECT w.code || \' · \' || w.name FROM inv_warehouses w WHERE w.id = inv_transfers.to_warehouse_id)';

    private const VALUE = "(SELECT coalesce(sum(m.total_cost), 0) FROM inv_movements m WHERE m.transfer_id = inv_transfers.id AND m.type = 'TRANSFER_OUT')";

    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = Inventory::anyWarehouse();
        $search = trim((string) $request->query('search', ''));
        $query = DB::table('inv_transfers')->where('inv_transfers.tenant_id', $tenantId)
            ->whereRaw("(inv_transfers.from_warehouse_id {$any} OR inv_transfers.to_warehouse_id {$any})")
            ->select('inv_transfers.*')
            ->selectRaw(self::FROM.' AS from_label')->selectRaw(self::TO.' AS to_label')->selectRaw(self::VALUE.' AS shipped_value')
            ->selectRaw('(SELECT count(*) FROM inv_transfer_lines l WHERE l.transfer_id = inv_transfers.id) AS lines_count')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_transfers.created_by) AS created_by_name')
            ->when(isset(Inventory::TRANSFER_STATES[$request->query('status')]), fn ($q) => $q->where('inv_transfers.status', $request->query('status')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where(fn ($w) => $w->where('inv_transfers.from_warehouse_id', $request->query('warehouse_id'))
                ->orWhere('inv_transfers.to_warehouse_id', $request->query('warehouse_id'))))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('inv_transfers.number', 'ILIKE', $like)->orWhere('inv_transfers.note', 'ILIKE', $like)
                    ->orWhereRaw(self::FROM.' ILIKE ?', [$like])->orWhereRaw(self::TO.' ILIKE ?', [$like]));
            });
        ColumnFilters::apply($query, $request, [
            'number' => ColumnFilters::text('inv_transfers.number'),
            'from' => ColumnFilters::text(self::FROM),
            'to' => ColumnFilters::text(self::TO),
            'created' => ColumnFilters::date('inv_transfers.created_at'),
        ]);
        ListSort::apply($query, $request, [
            'number' => 'inv_transfers.number', 'from' => self::FROM, 'to' => self::TO, 'value' => self::VALUE,
            'created' => 'inv_transfers.created_at', 'status' => ListSort::labels('inv_transfers.status', Inventory::TRANSFER_STATES),
        ], fn ($q) => $q->orderByRaw("CASE inv_transfers.status WHEN 'IN_TRANSIT' THEN 0 WHEN 'DRAFT' THEN 1 ELSE 2 END")->orderByDesc('inv_transfers.created_at'), 'inv_transfers.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($t) => $this->row($t));
        $base = fn () => DB::table('inv_transfers')->where('tenant_id', $tenantId)->whereRaw("(from_warehouse_id {$any} OR to_warehouse_id {$any})");

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'draft' => $base()->where('status', 'DRAFT')->count(),
                'in_transit' => $base()->where('status', 'IN_TRANSIT')->count(),
                'to_receive' => DB::table('inv_transfers')->where('tenant_id', $tenantId)->where('status', 'IN_TRANSIT')->whereRaw("to_warehouse_id {$any}")->count(),
                'in_transit_value' => round((float) DB::table('inv_movements')->where('tenant_id', $tenantId)->where('type', 'TRANSFER_OUT')
                    ->whereIn('transfer_id', $base()->where('status', 'IN_TRANSIT')->select('id'))->sum('total_cost'), 2),
            ],
        ]);
    }

    public function show(Request $request, string $transfer)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($tenantId, $transfer);

        return response()->json($this->detail($tenantId, $row));
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $this->validated($request, $tenantId);
        $id = DB::transaction(function () use ($request, $tenantId, $data) {
            $id = (string) Str::uuid();
            $number = Inventory::number($tenantId, 'inv_transfers', 'TRA');
            DB::table('inv_transfers')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'number' => $number, 'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'], 'status' => 'DRAFT', 'note' => $data['note'], 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->saveLines($tenantId, $id, $data['lines']);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_transfer.create', entityType: 'InventoryTransfer', entityId: $id,
                afterData: ['number' => $number, 'lines' => count($data['lines'])]);

            return $id;
        });

        return response()->json($this->detail($tenantId, $this->find($tenantId, $id)), 201);
    }

    /** Solo un borrador cambia sus almacenes, artículos y cantidades. */
    public function update(Request $request, string $transfer)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($tenantId, $transfer);
        if ($row->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => ['Solo se edita un traslado en borrador.']]);
        }
        $data = $this->validated($request, $tenantId);
        DB::transaction(function () use ($request, $tenantId, $row, $data) {
            DB::table('inv_transfers')->where('id', $row->id)->update([
                'from_warehouse_id' => $data['from_warehouse_id'], 'to_warehouse_id' => $data['to_warehouse_id'], 'note' => $data['note'], 'updated_at' => now(),
            ]);
            DB::table('inv_transfer_lines')->where('transfer_id', $row->id)->delete();
            $this->saveLines($tenantId, $row->id, $data['lines']);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_transfer.update', entityType: 'InventoryTransfer', entityId: $row->id,
                afterData: ['lines' => count($data['lines'])]);
        });

        return response()->json($this->detail($tenantId, $this->find($tenantId, $row->id)));
    }

    /** Despachar (sale del origen) o anular un borrador. */
    public function transition(Request $request, string $transfer)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $userId = (string) $request->user()->id;
        $row = $this->find($tenantId, $transfer);
        $data = $request->validate([
            'to' => ['required', Rule::in(['IN_TRANSIT', 'CANCELLED'])],
            'reason' => [Rule::requiredIf(fn () => $request->input('to') === 'CANCELLED'), 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Indica el motivo de la anulación.']);
        if ($row->status !== 'DRAFT') {
            throw ValidationException::withMessages(['to' => ['Solo un traslado en borrador se despacha o se anula.']]);
        }
        if ($data['to'] === 'CANCELLED') {
            DB::transaction(function () use ($tenantId, $userId, $row, $data) {
                DB::table('inv_transfers')->where('id', $row->id)->update(['status' => 'CANCELLED', 'cancel_reason' => trim($data['reason']), 'updated_at' => now()]);
                AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory_transfer.cancel', entityType: 'InventoryTransfer', entityId: $row->id,
                    beforeData: ['status' => 'DRAFT'], afterData: ['status' => 'CANCELLED'], metadata: ['from' => 'DRAFT', 'to' => 'CANCELLED', 'note' => trim($data['reason'])]);
            });

            return response()->json($this->detail($tenantId, $this->find($tenantId, $row->id)));
        }
        // Despacha quien alcanza el almacén de origen.
        Inventory::warehouse($tenantId, $row->from_warehouse_id, 'from_warehouse_id');
        if (! DB::table('inv_warehouses')->where('tenant_id', $tenantId)->where('id', $row->to_warehouse_id)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['to_warehouse_id' => ['El almacén de destino está inactivo: cambia el destino antes de despachar.']]);
        }
        $lines = DB::table('inv_transfer_lines')->where('transfer_id', $row->id)->get();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => ['Agrega al menos un artículo antes de despachar.']]);
        }

        DB::transaction(function () use ($tenantId, $userId, $row, $lines) {
            // El traslado se bloquea: dos despachos a la vez no sacan el stock dos veces.
            $locked = DB::table('inv_transfers')->where('id', $row->id)->lockForUpdate()->first();
            if ($locked->status !== 'DRAFT') {
                throw ValidationException::withMessages(['to' => ['El traslado ya fue despachado o anulado.']]);
            }
            foreach ($lines as $line) {
                Inventory::item($tenantId, $line->item_id, 'lines');
                Inventory::move($tenantId, $userId, [
                    'item_id' => $line->item_id, 'warehouse_id' => $row->from_warehouse_id, 'type' => 'TRANSFER_OUT', 'quantity' => (float) $line->quantity,
                    'transfer_id' => $row->id, 'reason' => "Traslado {$row->number}",
                ]);
            }
            DB::table('inv_transfers')->where('id', $row->id)->update(['status' => 'IN_TRANSIT', 'shipped_at' => now(), 'shipped_by' => $userId, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory_transfer.ship', entityType: 'InventoryTransfer', entityId: $row->id,
                beforeData: ['status' => 'DRAFT'], afterData: ['status' => 'IN_TRANSIT'], metadata: ['from' => 'DRAFT', 'to' => 'IN_TRANSIT']);
        });

        return response()->json($this->detail($tenantId, $this->find($tenantId, $row->id)));
    }

    /** Recibir con las cantidades reales (RN-INV-06). */
    public function receive(Request $request, string $transfer)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $userId = (string) $request->user()->id;
        $row = $this->find($tenantId, $transfer);
        if ($row->status !== 'IN_TRANSIT') {
            throw ValidationException::withMessages(['status' => ['Solo se recibe un traslado en tránsito.']]);
        }
        // Recibe quien alcanza el almacén de destino.
        Inventory::warehouse($tenantId, $row->to_warehouse_id, 'to_warehouse_id', false);
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'uuid'],
            'lines.*.received_quantity' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['lines.required' => 'Indica lo recibido de cada artículo.', 'lines.*.received_quantity.required' => 'Indica lo recibido de cada artículo.']);
        $lines = DB::table('inv_transfer_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')->where('l.transfer_id', $row->id)
            ->get(['l.*', 'i.code', 'i.unit'])->keyBy('id');
        $received = collect($data['lines'])->mapWithKeys(fn ($l) => [$l['id'] => Inventory::qty($l['received_quantity'])]);
        if ($received->keys()->sort()->values()->all() !== $lines->keys()->sort()->values()->all()) {
            throw ValidationException::withMessages(['lines' => ['Indica lo recibido de todos los artículos del traslado.']]);
        }
        $short = false;
        foreach ($lines as $id => $line) {
            if ($received[$id] > (float) $line->quantity + 0.0005) {
                throw ValidationException::withMessages(['lines' => ["De {$line->code} se enviaron ".Inventory::shown($line->quantity)." {$line->unit}: no se recibe más de eso."]]);
            }
            $short = $short || $received[$id] < (float) $line->quantity - 0.0005;
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($short && $reason === '') {
            throw ValidationException::withMessages(['reason' => ['Llegó menos de lo enviado: indica el motivo de la diferencia.']]);
        }

        DB::transaction(function () use ($tenantId, $userId, $row, $lines, $received, $reason, $short) {
            $locked = DB::table('inv_transfers')->where('id', $row->id)->lockForUpdate()->first();
            if ($locked->status !== 'IN_TRANSIT') {
                throw ValidationException::withMessages(['status' => ['El traslado ya fue recibido.']]);
            }
            foreach ($lines as $id => $line) {
                $out = DB::table('inv_movements')->where('transfer_id', $row->id)->where('item_id', $line->item_id)->where('type', 'TRANSFER_OUT')->first();
                DB::table('inv_transfer_lines')->where('id', $id)->update(['received_quantity' => $received[$id]]);
                // Entra lo enviado al costo con que salió; lo que no llegó sale como ajuste con su motivo.
                Inventory::move($tenantId, $userId, [
                    'item_id' => $line->item_id, 'warehouse_id' => $row->to_warehouse_id, 'type' => 'TRANSFER_IN', 'quantity' => (float) $line->quantity,
                    'unit_cost' => (float) $out->unit_cost, 'transfer_id' => $row->id, 'reason' => "Traslado {$row->number}",
                ]);
                $missing = round((float) $line->quantity - $received[$id], 3);
                if ($missing > 0) {
                    $adjust = Inventory::move($tenantId, $userId, [
                        'item_id' => $line->item_id, 'warehouse_id' => $row->to_warehouse_id, 'type' => 'ADJUSTMENT_OUT', 'quantity' => $missing,
                        'transfer_id' => $row->id, 'reason' => "Diferencia en el traslado {$row->number}: {$reason}",
                    ]);
                    InventoryPosting::movement($tenantId, $adjust, $userId, $row->number);
                }
            }
            DB::table('inv_transfers')->where('id', $row->id)->update([
                'status' => 'RECEIVED', 'received_at' => now(), 'received_by' => $userId, 'difference_reason' => $short ? $reason : null, 'updated_at' => now(),
            ]);
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'inventory_transfer.receive', entityType: 'InventoryTransfer', entityId: $row->id,
                beforeData: ['status' => 'IN_TRANSIT'], afterData: ['status' => 'RECEIVED'],
                metadata: ['from' => 'IN_TRANSIT', 'to' => 'RECEIVED', 'note' => $short ? "Con diferencia: {$reason}" : 'Completo']);
        });

        return response()->json($this->detail($tenantId, $this->find($tenantId, $row->id)));
    }

    // ------------------------------------------------------------------ Apoyo

    private function validated(Request $request, string $tenantId): array
    {
        $data = $request->validate([
            'from_warehouse_id' => ['required', 'uuid'],
            'to_warehouse_id' => ['required', 'uuid', 'different:from_warehouse_id'],
            'note' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'uuid', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ], [
            'from_warehouse_id.required' => 'Elige el almacén de origen.',
            'to_warehouse_id.required' => 'Elige el almacén de destino.',
            'to_warehouse_id.different' => 'El destino debe ser otro almacén.',
            'lines.required' => 'Agrega al menos un artículo.',
            'lines.*.item_id.distinct' => 'Cada artículo va una sola vez.',
            'lines.*.quantity.gt' => 'Cada artículo necesita una cantidad mayor que cero.',
        ]);
        Inventory::warehouse($tenantId, $data['from_warehouse_id'], 'from_warehouse_id');
        // El destino puede ser cualquier almacén activo de la empresa (no solo los propios).
        $to = DB::table('inv_warehouses')->where('tenant_id', $tenantId)->where('id', $data['to_warehouse_id'])->first();
        if (! $to || ! $to->active) {
            throw ValidationException::withMessages(['to_warehouse_id' => ['Elige un almacén de destino activo.']]);
        }
        foreach ($data['lines'] as $line) {
            Inventory::item($tenantId, $line['item_id'], 'lines');
        }

        return [...$data, 'note' => trim((string) ($data['note'] ?? '')) ?: null];
    }

    private function saveLines(string $tenantId, string $transferId, array $lines): void
    {
        foreach ($lines as $line) {
            DB::table('inv_transfer_lines')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'transfer_id' => $transferId, 'item_id' => $line['item_id'], 'quantity' => Inventory::qty($line['quantity']),
            ]);
        }
    }

    private function find(string $tenantId, string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $any = Inventory::anyWarehouse();
        $row = DB::table('inv_transfers')->where('tenant_id', $tenantId)->where('id', $id)
            ->whereRaw("(from_warehouse_id {$any} OR to_warehouse_id {$any})")
            ->select('inv_transfers.*')->selectRaw(self::FROM.' AS from_label')->selectRaw(self::TO.' AS to_label')->selectRaw(self::VALUE.' AS shipped_value')
            ->selectRaw('(SELECT count(*) FROM inv_transfer_lines l WHERE l.transfer_id = inv_transfers.id) AS lines_count')
            ->selectRaw('(SELECT u.name FROM users u WHERE u.id = inv_transfers.created_by) AS created_by_name')
            ->first();
        if (! $row) {
            abort(response()->json(['message' => 'Traslado no encontrado.', 'code' => 'NOT_FOUND'], 404));
        }

        return $row;
    }

    private function row(object $t): array
    {
        return [
            'id' => $t->id, 'number' => $t->number, 'status' => $t->status, 'status_label' => Inventory::TRANSFER_STATES[$t->status],
            'from' => ['id' => $t->from_warehouse_id, 'label' => $t->from_label], 'to' => ['id' => $t->to_warehouse_id, 'label' => $t->to_label],
            'lines_count' => (int) $t->lines_count, 'shipped_value' => round((float) $t->shipped_value, 2),
            'shipped_at' => $t->shipped_at, 'received_at' => $t->received_at, 'difference_reason' => $t->difference_reason, 'cancel_reason' => $t->cancel_reason,
            'note' => $t->note, 'created_at' => $t->created_at, 'created_by' => $t->created_by_name, 'lock_version' => (int) $t->lock_version,
        ];
    }

    private function detail(string $tenantId, object $row): array
    {
        $any = Inventory::anyWarehouse();
        $mine = fn (string $warehouseId) => (bool) DB::selectOne("SELECT 1 AS ok FROM inv_warehouses WHERE tenant_id = ? AND id = ? AND id {$any}", [$tenantId, $warehouseId]);
        $detail = $this->row($row);
        $detail['lines'] = DB::table('inv_transfer_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.transfer_id', $row->id)->orderBy('i.code')
            ->get(['l.id', 'l.quantity', 'l.received_quantity', 'i.id as item_id', 'i.code', 'i.name', 'i.unit'])
            ->map(function ($l) use ($tenantId, $row) {
                $stock = Inventory::stock($tenantId, $l->item_id, $row->from_warehouse_id);
                $out = DB::table('inv_movements')->where('transfer_id', $row->id)->where('item_id', $l->item_id)->where('type', 'TRANSFER_OUT')->first(['unit_cost', 'total_cost']);

                return [
                    'id' => $l->id, 'item' => ['id' => $l->item_id, 'code' => $l->code, 'name' => $l->name, 'unit' => $l->unit],
                    'quantity' => (float) $l->quantity, 'received_quantity' => $l->received_quantity !== null ? (float) $l->received_quantity : null,
                    'available' => round((float) $stock->quantity - (float) $stock->reserved, 3),
                    'unit_cost' => $out ? round((float) $out->unit_cost, 4) : round((float) $stock->avg_cost, 4),
                    'value' => $out ? round((float) $out->total_cost, 2) : round((float) $l->quantity * (float) $stock->avg_cost, 2),
                ];
            });
        $detail['can_ship'] = $row->status === 'DRAFT' && $mine($row->from_warehouse_id);
        $detail['can_receive'] = $row->status === 'IN_TRANSIT' && $mine($row->to_warehouse_id);
        $detail['history'] = AuditHistory::for('InventoryTransfer', $row->id);

        return $detail;
    }
}
