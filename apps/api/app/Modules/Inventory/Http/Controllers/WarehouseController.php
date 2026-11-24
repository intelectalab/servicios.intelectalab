<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Support\Inventory;
use App\Services\AccessScope;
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
 * Inventario → Almacenes (P-INV-03): principal, de sede o móvil (la unidad del técnico, con su
 * custodio). Un almacén no se borra: se desactiva cuando queda vacío.
 */
class WarehouseController extends Controller
{
    private const CUSTODIAN = '(SELECT u.name FROM users u WHERE u.id = inv_warehouses.custodian_id)';

    private const BRANCH = '(SELECT b.name FROM branches b WHERE b.id = inv_warehouses.branch_id)';

    private const VALUE = '(SELECT coalesce(sum(s.quantity * s.avg_cost), 0) FROM inv_stock s WHERE s.warehouse_id = inv_warehouses.id)';

    private const ITEMS = '(SELECT count(*) FROM inv_stock s WHERE s.warehouse_id = inv_warehouses.id AND s.quantity > 0)';

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $query = $this->listing()
            ->when($status === 'ACTIVE', fn ($q) => $q->where('inv_warehouses.active', true))
            ->when($status === 'INACTIVE', fn ($q) => $q->where('inv_warehouses.active', false))
            ->when(isset(Inventory::WAREHOUSE_KINDS[$request->query('kind')]), fn ($q) => $q->where('inv_warehouses.kind', $request->query('kind')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('inv_warehouses.branch_id', $request->query('branch_id')))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('inv_warehouses.code', 'ILIKE', $like)->orWhere('inv_warehouses.name', 'ILIKE', $like)
                    ->orWhere('inv_warehouses.address', 'ILIKE', $like)->orWhereRaw(self::CUSTODIAN.' ILIKE ?', [$like]));
            });
        ColumnFilters::apply($query, $request, [
            'code' => ColumnFilters::text('inv_warehouses.code'),
            'name' => ColumnFilters::text('inv_warehouses.name'),
            'custodian' => ColumnFilters::text(self::CUSTODIAN),
            'value' => ColumnFilters::number(self::VALUE),
        ]);
        ListSort::apply($query, $request, [
            'code' => 'inv_warehouses.code', 'name' => 'inv_warehouses.name', 'kind' => ListSort::labels('inv_warehouses.kind', Inventory::WAREHOUSE_KINDS),
            'branch' => self::BRANCH, 'custodian' => self::CUSTODIAN, 'items' => self::ITEMS, 'value' => self::VALUE, 'status' => 'inv_warehouses.active',
        ], fn ($q) => $q->orderByDesc('inv_warehouses.active')->orderBy('inv_warehouses.code'), 'inv_warehouses.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($row) => $this->row((object) $row->getAttributes()));
        $all = fn () => Warehouse::query()->where('inv_warehouses.active', true);

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'active' => $all()->count(),
                'mobile' => $all()->where('inv_warehouses.kind', 'MOBILE')->count(),
                'value' => round((float) DB::table('inv_stock')->whereIn('warehouse_id', Inventory::visibleWarehouses())->sum(DB::raw('quantity * avg_cost')), 2),
                'in_transit' => DB::table('inv_transfers')->where('status', 'IN_TRANSIT')
                    ->where(fn ($q) => $q->whereIn('to_warehouse_id', Inventory::visibleWarehouses())->orWhereIn('from_warehouse_id', Inventory::visibleWarehouses()))->count(),
            ],
        ]);
    }

    public function options(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');

        return response()->json([
            'kinds' => collect(Inventory::WAREHOUSE_KINDS)->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values(),
            'branches' => DB::table('branches')->where('tenant_id', $tenantId)->where('status', 'ACTIVE')->orderBy('name')->get(['id', 'code', 'name']),
            'users' => DB::table('tenant_users')->join('users', 'users.id', '=', 'tenant_users.user_id')
                ->where('tenant_users.tenant_id', $tenantId)->where('tenant_users.status', 'ACTIVE')->orderBy('users.name')->get(['users.id', 'users.name', 'users.email']),
            'my_branch_id' => AccessScope::branchId(),
            'scope' => AccessScope::current('inventory') ?? 'TENANT',
        ]);
    }

    public function show(Request $request, string $warehouse)
    {
        $row = $this->find($warehouse);
        $detail = $this->row($row);
        $detail['history'] = AuditHistory::for('InventoryWarehouse', $row->id);

        return response()->json($detail);
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $this->validated($request, $tenantId, true);
        $id = DB::transaction(function () use ($request, $tenantId, $data) {
            $values = $this->fields($data);
            $values['code'] = ($data['code'] ?? null) ?: Inventory::number($tenantId, 'inv_warehouses', 'ALM', 4, 'code');
            $id = (string) Str::uuid();
            DB::table('inv_warehouses')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(), ...$values,
            ]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_warehouse.create', entityType: 'InventoryWarehouse', entityId: $id, afterData: $values);

            return $id;
        });

        return response()->json($this->row($this->find($id)), 201);
    }

    public function update(Request $request, string $warehouse)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($warehouse);
        $data = $this->validated($request, $tenantId, false, $row);
        $values = $this->fields($data);
        $stocked = (float) DB::table('inv_stock')->where('warehouse_id', $row->id)->sum('quantity') > 0;
        if (isset($values['kind']) && $values['kind'] !== $row->kind && DB::table('inv_movements')->where('warehouse_id', $row->id)->exists()) {
            throw ValidationException::withMessages(['kind' => ['El almacén ya tiene movimientos: su tipo no cambia.']]);
        }
        if (array_key_exists('active', $values) && ! $values['active'] && $row->active) {
            if ($stocked) {
                throw ValidationException::withMessages(['active' => ['El almacén aún tiene stock: trasládalo o ajústalo antes de desactivarlo.']]);
            }
            if (DB::table('inv_transfers')->where('status', 'IN_TRANSIT')->where('to_warehouse_id', $row->id)->exists()) {
                throw ValidationException::withMessages(['active' => ['Hay traslados en camino a este almacén: recíbelos antes de desactivarlo.']]);
            }
        }
        $kind = $values['kind'] ?? $row->kind;
        $this->assertKind($kind, array_key_exists('custodian_id', $values) ? $values['custodian_id'] : $row->custodian_id,
            array_key_exists('branch_id', $values) ? $values['branch_id'] : $row->branch_id);

        DB::transaction(function () use ($request, $tenantId, $row, $values) {
            DB::table('inv_warehouses')->where('id', $row->id)->update([...$values, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_warehouse.update', entityType: 'InventoryWarehouse', entityId: $row->id,
                beforeData: array_intersect_key((array) $row, $values), afterData: $values);
        });

        return response()->json($this->row($this->find($row->id)));
    }

    // ------------------------------------------------------------------ Apoyo

    private function listing()
    {
        return Warehouse::query()->select('inv_warehouses.*')
            ->selectRaw(self::CUSTODIAN.' AS custodian_name')
            ->selectRaw(self::BRANCH.' AS branch_name')
            ->selectRaw(self::VALUE.' AS stock_value')
            ->selectRaw(self::ITEMS.' AS items_count')
            ->selectRaw("(SELECT count(*) FROM inv_stock s JOIN inv_items i ON i.id = s.item_id WHERE s.warehouse_id = inv_warehouses.id
                AND inv_warehouses.kind <> 'MOBILE' AND i.active AND i.min_stock > 0 AND s.quantity <= i.min_stock) AS low_count");
    }

    private function find(string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $row = $this->listing()->where('inv_warehouses.id', $id)->first();
        if (! $row) {
            abort(response()->json(['message' => 'Almacén no encontrado.', 'code' => 'NOT_FOUND'], 404));
        }

        return (object) $row->getAttributes();
    }

    private function row(object $row): array
    {
        return [
            'id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'kind' => $row->kind, 'kind_label' => Inventory::WAREHOUSE_KINDS[$row->kind],
            'branch' => $row->branch_id ? ['id' => $row->branch_id, 'name' => $row->branch_name] : null,
            'custodian' => $row->custodian_id ? ['id' => $row->custodian_id, 'name' => $row->custodian_name] : null,
            'address' => $row->address, 'notes' => $row->notes, 'active' => (bool) $row->active,
            'items_count' => (int) $row->items_count, 'stock_value' => round((float) $row->stock_value, 2), 'low_count' => (int) $row->low_count,
            'created_at' => $row->created_at, 'lock_version' => (int) $row->lock_version,
        ];
    }

    private function validated(Request $request, string $tenantId, bool $creating, ?object $row = null): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_.\/]*$/'],
            'name' => [$required, 'string', 'max:150'],
            'kind' => [$required, Rule::in(array_keys(Inventory::WAREHOUSE_KINDS))],
            'branch_id' => ['nullable', 'uuid'],
            'custodian_id' => ['nullable', 'uuid'],
            'address' => ['nullable', 'string', 'max:300'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
        ], [
            'name.required' => 'El nombre es obligatorio.',
            'kind.required' => 'Elige el tipo de almacén.',
            'code.regex' => 'El código solo lleva letras, números, guiones, puntos o barras.',
        ]);
        if (! empty($data['branch_id']) && ! DB::table('branches')->where('tenant_id', $tenantId)->where('id', $data['branch_id'])->exists()) {
            throw ValidationException::withMessages(['branch_id' => ['Elige una sede de la empresa.']]);
        }
        if (! empty($data['custodian_id']) && ! DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $data['custodian_id'])->where('status', 'ACTIVE')->exists()) {
            throw ValidationException::withMessages(['custodian_id' => ['Elige un usuario activo de la empresa.']]);
        }
        if (! empty($data['code']) && DB::table('inv_warehouses')->where('tenant_id', $tenantId)->whereRaw('upper(code) = upper(?)', [$data['code']])
            ->when($row, fn ($q) => $q->where('id', '<>', $row->id))->exists()) {
            throw ValidationException::withMessages(['code' => ['Ya hay un almacén con ese código.']]);
        }
        // Quien alcanza solo su sede crea y edita almacenes de su sede.
        if (AccessScope::current('inventory') === 'BRANCH' && array_key_exists('branch_id', $data) && $data['branch_id'] && $data['branch_id'] !== AccessScope::branchId()) {
            throw ValidationException::withMessages(['branch_id' => ['Solo registras almacenes de tu sede.']]);
        }
        if ($creating) {
            if (AccessScope::current('inventory') === 'BRANCH') {
                $data['branch_id'] ??= AccessScope::branchId();
            }
            $this->assertKind($data['kind'], $data['custodian_id'] ?? null, $data['branch_id'] ?? null);
        }

        return $data;
    }

    private function assertKind(string $kind, ?string $custodian, ?string $branch): void
    {
        if ($kind === 'MOBILE' && ! $custodian) {
            throw ValidationException::withMessages(['custodian_id' => ['Un almacén móvil necesita su custodio (el técnico que lo lleva).']]);
        }
        if ($kind === 'BRANCH' && ! $branch) {
            throw ValidationException::withMessages(['branch_id' => ['Un almacén de sede necesita su sede.']]);
        }
    }

    private function fields(array $data): array
    {
        $values = array_intersect_key($data, array_flip(['code', 'name', 'kind', 'branch_id', 'custodian_id', 'address', 'notes', 'active']));
        foreach (['code', 'name', 'address', 'notes'] as $text) {
            if (array_key_exists($text, $values)) {
                $values[$text] = trim((string) $values[$text]) ?: null;
            }
        }
        if (array_key_exists('code', $values) && $values['code'] === null) {
            unset($values['code']);
        }

        return $values;
    }
}
