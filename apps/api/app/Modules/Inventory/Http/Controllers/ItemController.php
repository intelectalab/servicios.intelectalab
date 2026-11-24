<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Support\Chart;
use App\Modules\Inventory\Support\Inventory;
use App\Modules\Inventory\Support\InventoryPosting;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ImportReport;
use App\Services\ListSort;
use App\Services\SpreadsheetImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inventario → Artículos (P-INV-01): materiales, repuestos, consumibles y herramientas con su
 * unidad, mínimo, cantidad a reponer y costo. El stock y el costo promedio que se muestran son los
 * de los almacenes que la persona alcanza. Un artículo no se borra: se desactiva.
 */
class ItemController extends Controller
{
    private const IMPORT_ALIASES = [
        'codigo' => 'codigo', 'nombre' => 'nombre', 'articulo' => 'nombre', 'tipo' => 'tipo', 'unidad' => 'unidad', 'unidad_de_medida' => 'unidad',
        'stock_minimo' => 'minimo', 'minimo' => 'minimo', 'cantidad_a_reponer' => 'reponer', 'reponer' => 'reponer',
        'costo' => 'costo', 'costo_unitario' => 'costo', 'costo_de_referencia' => 'costo', 'codigo_de_barras' => 'barras', 'barras' => 'barras',
        'cuenta' => 'cuenta', 'descripcion' => 'descripcion',
        'almacen' => 'almacen', 'stock_inicial' => 'stock_inicial', 'saldo_inicial' => 'stock_inicial', 'costo_del_stock_inicial' => 'costo_inicial', 'costo_inicial' => 'costo_inicial',
    ];

    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = $this->visible();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $qty = "(SELECT coalesce(sum(s.quantity), 0) FROM inv_stock s WHERE s.item_id = inv_items.id AND s.warehouse_id {$any})";
        $value = "(SELECT coalesce(sum(s.quantity * s.avg_cost), 0) FROM inv_stock s WHERE s.item_id = inv_items.id AND s.warehouse_id {$any})";
        $low = $this->lowSql($any);

        $query = DB::table('inv_items')->where('inv_items.tenant_id', $tenantId)
            ->select('inv_items.*')
            ->selectRaw("{$qty} AS stock_qty")
            ->selectRaw("{$value} AS stock_value")
            ->selectRaw("{$low} AS low_stock")
            ->when($status === 'ACTIVE', fn ($q) => $q->where('inv_items.active', true))
            ->when($status === 'INACTIVE', fn ($q) => $q->where('inv_items.active', false))
            ->when($status === 'LOW', fn ($q) => $q->where('inv_items.active', true)->whereRaw($low))
            ->when($status === 'OUT', fn ($q) => $q->where('inv_items.active', true)->where('inv_items.track_stock', true)->whereRaw("{$qty} = 0"))
            ->when(isset(Inventory::KINDS[$request->query('kind')]), fn ($q) => $q->where('inv_items.kind', $request->query('kind')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->whereExists(fn ($s) => $s->from('inv_stock')->whereColumn('inv_stock.item_id', 'inv_items.id')
                ->where('inv_stock.warehouse_id', $request->query('warehouse_id'))->where('inv_stock.quantity', '>', 0)))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('inv_items.code', 'ILIKE', $like)->orWhere('inv_items.name', 'ILIKE', $like)
                    ->orWhere('inv_items.barcode', $search)->orWhere('inv_items.description', 'ILIKE', $like));
            });

        ColumnFilters::apply($query, $request, [
            'code' => ColumnFilters::text('inv_items.code'),
            'name' => ColumnFilters::text('inv_items.name'),
            'stock' => ColumnFilters::number($qty),
            'min' => ColumnFilters::number('inv_items.min_stock'),
            'cost' => ColumnFilters::number('inv_items.default_cost'),
        ]);
        ListSort::apply($query, $request, [
            'code' => 'inv_items.code', 'name' => 'inv_items.name', 'kind' => ListSort::labels('inv_items.kind', array_map(fn ($k) => $k[0], Inventory::KINDS)),
            'unit' => 'inv_items.unit', 'stock' => $qty, 'min' => 'inv_items.min_stock',
            'value' => $value, 'cost' => 'inv_items.default_cost', 'status' => 'inv_items.active',
        ], fn ($q) => $q->orderByDesc('inv_items.active')->orderBy('inv_items.code'), 'inv_items.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($row) => $this->row($row));

        $active = fn () => DB::table('inv_items')->where('tenant_id', $tenantId)->where('active', true);

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'active' => $active()->count(),
                'value' => round((float) DB::table('inv_stock')->where('tenant_id', $tenantId)->whereRaw("warehouse_id {$any}")->sum(DB::raw('quantity * avg_cost')), 2),
                'low' => $active()->whereRaw($low)->count(),
                'out' => $active()->where('track_stock', true)->whereRaw("{$qty} = 0")->count(),
            ],
        ]);
    }

    /** Listas de los formularios. */
    public function options(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        Chart::require($tenantId, InventoryPosting::ACCOUNTS);

        return response()->json([
            'kinds' => collect(Inventory::KINDS)->map(fn ($k, $code) => ['value' => $code, 'label' => $k[0], 'account' => $k[1]])->values(),
            'units' => collect(Inventory::UNITS)->map(fn ($label, $code) => ['value' => $code, 'label' => "{$label} ({$code})"])->values(),
            'accounts' => collect(Chart::options($tenantId, ['ASSET']))->filter(fn ($a) => str_starts_with($a['code'], '25'))->values(),
            'warehouses' => $this->warehouses(),
            'items' => DB::table('inv_items')->where('tenant_id', $tenantId)->where('active', true)->where('track_stock', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'unit', 'barcode', 'default_cost'])->map(fn ($i) => [
                    'id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'barcode' => $i->barcode, 'default_cost' => (float) $i->default_cost,
                ]),
            'movement_types' => collect(Inventory::MOVEMENT_TYPES)->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values(),
        ]);
    }

    public function show(Request $request, string $item)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $any = $this->visible();
        $row = $this->find($tenantId, $item);
        $detail = $this->row($row);
        $detail['stock'] = DB::table('inv_stock as s')->join('inv_warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'w.custodian_id')
            ->where('s.tenant_id', $tenantId)->where('s.item_id', $row->id)->whereRaw("s.warehouse_id {$any}")
            ->orderBy('w.code')->get(['s.quantity', 's.avg_cost', 's.last_movement_at', 'w.id', 'w.code', 'w.name', 'w.kind', 'w.active', 'u.name as custodian'])
            ->map(fn ($s) => [
                'warehouse' => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'kind' => $s->kind, 'kind_label' => Inventory::WAREHOUSE_KINDS[$s->kind], 'custodian' => $s->custodian, 'active' => (bool) $s->active],
                'quantity' => (float) $s->quantity, 'avg_cost' => round((float) $s->avg_cost, 4), 'value' => round((float) $s->quantity * (float) $s->avg_cost, 2),
                'low' => $s->kind !== 'MOBILE' && (float) $row->min_stock > 0 && (float) $s->quantity <= (float) $row->min_stock,
                'last_movement_at' => $s->last_movement_at,
            ]);
        $detail['purchase_orders'] = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('i.tenant_id', $tenantId)->where('i.item_id', $row->id)->whereIn('o.status', ['APPROVED', 'PARTIALLY_RECEIVED'])
            ->orderByDesc('o.created_at')->limit(10)
            ->get(['o.id', 'o.order_number as number', 'o.status', 'i.quantity', 'i.received_qty'])
            ->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'pending' => round((float) $o->quantity - (float) $o->received_qty, 3)]);
        $detail['history'] = AuditHistory::for('InventoryItem', $row->id);

        return response()->json($detail);
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $this->validated($request, $tenantId, true);
        $id = DB::transaction(fn () => $this->create($request, $tenantId, $data));

        return response()->json($this->row($this->find($tenantId, $id)), 201);
    }

    public function update(Request $request, string $item)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($tenantId, $item);
        $data = $this->validated($request, $tenantId, false, $row);
        $values = $this->fields($data);
        $moved = DB::table('inv_movements')->where('tenant_id', $tenantId)->where('item_id', $row->id)->exists();
        // Con movimientos, la unidad y la cuenta ya no cambian: cambiarían el sentido del kárdex y de los asientos.
        foreach (['unit' => 'la unidad', 'account_code' => 'la cuenta contable'] as $field => $label) {
            if ($moved && isset($values[$field]) && $values[$field] !== $row->{$field}) {
                throw ValidationException::withMessages([$field => ["El artículo ya tiene movimientos: {$label} no cambia."]]);
            }
        }
        if ($moved && array_key_exists('track_stock', $values) && ! $values['track_stock'] && $row->track_stock) {
            throw ValidationException::withMessages(['track_stock' => ['El artículo ya tiene movimientos: sigue llevando stock (desactívalo si ya no se usa).']]);
        }
        if (array_key_exists('active', $values) && ! $values['active'] && $row->active) {
            $left = (float) DB::table('inv_stock')->where('tenant_id', $tenantId)->where('item_id', $row->id)->sum('quantity');
            if ($left > 0) {
                throw ValidationException::withMessages(['active' => ['Aún tiene '.Inventory::shown($left)." {$row->unit} en almacén: sácalo con un ajuste o un consumo antes de desactivarlo."]]);
            }
        }
        DB::transaction(function () use ($request, $tenantId, $row, $values) {
            DB::table('inv_items')->where('id', $row->id)->update([...$values, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_item.update', entityType: 'InventoryItem', entityId: $row->id,
                beforeData: array_intersect_key((array) $row, $values), afterData: $values);
        });

        return response()->json($this->row($this->find($tenantId, $row->id)));
    }

    // ------------------------------------------------------------------ Importación

    public function template(Request $request)
    {
        return SpreadsheetImport::template(
            'plantilla_importacion_articulos.xlsx',
            'Plantilla de importación de artículos',
            ['codigo', 'nombre', 'tipo', 'unidad', 'stock_minimo', 'cantidad_a_reponer', 'costo_de_referencia', 'codigo_de_barras', 'descripcion',
                'almacen', 'stock_inicial', 'costo_del_stock_inicial'],
            [
                ['MAT-001', 'Cable THW 14 AWG', 'Material', 'MTR', '100', '500', '1.20', '', 'Rollo de 100 m', 'ALM-01', '350', '1.15'],
                ['', 'Filtro de aire 20x25', 'Repuesto', 'NIU', '5', '20', '38.50', '7751234567890', '', 'ALM-01', '12', ''],
                ['CON-010', 'Cinta aislante', 'Consumible', 'NIU', '', '', '3.80', '', '', '', '', ''],
            ],
            [
                'nombre y tipo son obligatorios. El costo va en soles y sin IGV.',
                'codigo: si lo dejas en blanco se pone el siguiente (ART-año-número). Si ya existe, la fila se omite.',
                'tipo: '.implode(', ', array_map(fn ($k) => $k[0], Inventory::KINDS)).'. unidad: código de SUNAT ('.implode(', ', array_keys(Inventory::UNITS)).'); sin dato, NIU (unidad).',
                'stock_minimo: con stock igual o menor, el artículo pide reposición (en los almacenes principal y de sede).',
                'almacen y stock_inicial (opcionales): ingresan el saldo inicial en ese almacén (su código o nombre), al costo del stock inicial o, sin él, al costo de referencia.',
                'El saldo inicial no deja asiento: se entiende que ya está en tus libros.',
            ],
            [
                'tipo' => array_values(array_map(fn ($k) => $k[0], Inventory::KINDS)),
                'unidad' => array_keys(Inventory::UNITS),
                'almacen' => collect($this->warehouses())->where('active', true)->pluck('code')->all(),
            ],
            ['almacen'],
            ['nombre' => 32, 'tipo' => 16, 'descripcion' => 28, 'codigo_de_barras' => 18],
        );
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $tenantId = (string) $request->attributes->get('tenant_id');
        Chart::require($tenantId, InventoryPosting::ACCOUNTS);
        [, $rows] = SpreadsheetImport::read($request->file('file'), self::IMPORT_ALIASES, ['nombre', 'tipo']);
        $kinds = collect(Inventory::KINDS)->mapWithKeys(fn ($k, $code) => [SpreadsheetImport::normalize($k[0]) => $code, SpreadsheetImport::normalize($code) => $code])->all();
        $canMove = \App\Http\Middleware\CheckPermission::granted($request, 'inventory.create');

        return ImportReport::run($request, 'inventory_items', $rows, ['codigo', 'nombre', 'tipo', 'unidad', 'stock_inicial'],
            function (array $row) use ($request, $tenantId, $kinds, $canMove) {
                $get = fn (string $key) => trim((string) ($row[$key] ?? ''));
                $kind = $kinds[SpreadsheetImport::normalize($get('tipo'))] ?? null;
                if (! $kind) {
                    throw ValidationException::withMessages(['kind' => ['tipo no reconocido: usa uno de la lista.']]);
                }
                $code = $get('codigo');
                if ($code !== '' && DB::table('inv_items')->where('tenant_id', $tenantId)->whereRaw('upper(code) = upper(?)', [$code])->exists()) {
                    throw ValidationException::withMessages(['code' => ["El código {$code} ya existe."]]);
                }
                $input = [
                    'code' => $code ?: null, 'name' => $get('nombre'), 'kind' => $kind, 'unit' => strtoupper($get('unidad')) ?: 'NIU',
                    'min_stock' => $get('minimo') === '' ? 0 : $this->number($get('minimo')),
                    'reorder_qty' => $get('reponer') === '' ? 0 : $this->number($get('reponer')),
                    'default_cost' => $get('costo') === '' ? 0 : $this->number($get('costo')),
                    'barcode' => $get('barras') ?: null, 'description' => $get('descripcion') ?: null, 'track_stock' => true,
                ];
                $data = Validator::make($input, $this->rules(true), $this->messages())->validate();
                $this->assertUnique($tenantId, $data);
                $id = $this->create($request, $tenantId, $data, 'Importado');

                $initial = $get('stock_inicial') === '' ? 0 : (float) $this->number($get('stock_inicial'));
                if ($initial > 0) {
                    if (! $canMove) {
                        throw ValidationException::withMessages(['stock' => ['No tienes permiso para registrar el saldo inicial.']]);
                    }
                    $name = $get('almacen');
                    $warehouse = $name === '' ? null : Inventory::visibleWarehouses()
                        ->where(fn ($q) => $q->whereRaw('upper(inv_warehouses.code) = upper(?)', [$name])->orWhereRaw('lower(inv_warehouses.name) = lower(?)', [$name]))
                        ->where('inv_warehouses.active', true)->value('inv_warehouses.id');
                    if (! $warehouse) {
                        throw ValidationException::withMessages(['warehouse_id' => [$name === '' ? 'Indica el almacén del stock inicial.' : "No existe el almacén {$name} (o no lo tienes a tu alcance)."]]);
                    }
                    $cost = $get('costo_inicial') === '' ? (float) $data['default_cost'] : (float) $this->number($get('costo_inicial'));
                    Inventory::move($tenantId, $request->user()->id, [
                        'item_id' => $id, 'warehouse_id' => $warehouse, 'type' => 'INITIAL', 'quantity' => $initial, 'unit_cost' => $cost, 'reason' => 'Importación de artículos',
                    ]);
                }
            }, 'artículo(s)');
    }

    // ------------------------------------------------------------------ Apoyo

    /** Almacenes que la persona alcanza, como condición SQL («= ANY(...)»). */
    private function visible(): string
    {
        return Inventory::anyWarehouse();
    }

    /** Bajo el mínimo en algún almacén principal o de sede (el móvil se repone con traslados). */
    private function lowSql(string $any): string
    {
        return "(inv_items.track_stock AND inv_items.min_stock > 0 AND EXISTS (SELECT 1 FROM inv_stock s JOIN inv_warehouses w ON w.id = s.warehouse_id
            WHERE s.item_id = inv_items.id AND w.kind <> 'MOBILE' AND w.active AND s.warehouse_id {$any} AND s.quantity <= inv_items.min_stock))";
    }

    private function warehouses(): array
    {
        return \App\Modules\Inventory\Models\Warehouse::query()->leftJoin('users as u', 'u.id', '=', 'inv_warehouses.custodian_id')
            ->orderByDesc('inv_warehouses.active')->orderBy('inv_warehouses.code')
            ->get(['inv_warehouses.id', 'inv_warehouses.code', 'inv_warehouses.name', 'inv_warehouses.kind', 'inv_warehouses.active', 'inv_warehouses.custodian_id', 'u.name as custodian'])
            ->map(fn ($w) => ['id' => $w->id, 'code' => $w->code, 'name' => $w->name, 'kind' => $w->kind, 'kind_label' => Inventory::WAREHOUSE_KINDS[$w->kind],
                'active' => (bool) $w->active, 'custodian_id' => $w->custodian_id, 'custodian' => $w->custodian])->all();
    }

    private function find(string $tenantId, string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $any = $this->visible();
        $row = DB::table('inv_items')->where('tenant_id', $tenantId)->where('id', $id)
            ->select('inv_items.*')
            ->selectRaw("(SELECT coalesce(sum(s.quantity), 0) FROM inv_stock s WHERE s.item_id = inv_items.id AND s.warehouse_id {$any}) AS stock_qty")
            ->selectRaw("(SELECT coalesce(sum(s.quantity * s.avg_cost), 0) FROM inv_stock s WHERE s.item_id = inv_items.id AND s.warehouse_id {$any}) AS stock_value")
            ->selectRaw($this->lowSql($any).' AS low_stock')
            ->first();
        if (! $row) {
            abort(response()->json(['message' => 'Artículo no encontrado.', 'code' => 'NOT_FOUND'], 404));
        }

        return $row;
    }

    private function row(object $row): array
    {
        $qty = (float) ($row->stock_qty ?? 0);
        $value = round((float) ($row->stock_value ?? 0), 2);

        return [
            'id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'kind' => $row->kind, 'kind_label' => Inventory::KINDS[$row->kind][0],
            'unit' => $row->unit, 'unit_label' => Inventory::UNITS[$row->unit] ?? $row->unit, 'track_stock' => (bool) $row->track_stock,
            'min_stock' => (float) $row->min_stock, 'reorder_qty' => (float) $row->reorder_qty, 'default_cost' => (float) $row->default_cost,
            'currency' => $row->currency, 'account_code' => $row->account_code, 'account_label' => Chart::label((string) $row->tenant_id, $row->account_code),
            'barcode' => $row->barcode, 'description' => $row->description, 'active' => (bool) $row->active,
            'stock_qty' => $qty, 'stock_value' => $value, 'avg_cost' => $qty > 0 ? round($value / $qty, 4) : null,
            'low_stock' => (bool) ($row->low_stock ?? false),
            'created_at' => $row->created_at, 'lock_version' => (int) $row->lock_version,
        ];
    }

    private function create(Request $request, string $tenantId, array $data, ?string $note = null): string
    {
        Chart::require($tenantId, InventoryPosting::ACCOUNTS);
        $values = $this->fields($data);
        $values['code'] = ($data['code'] ?? null) ?: Inventory::number($tenantId, 'inv_items', 'ART', 4, 'code');
        $values['account_code'] = ($data['account_code'] ?? null) ?: Inventory::KINDS[$values['kind']][1];
        $id = (string) Str::uuid();
        DB::table('inv_items')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'currency' => 'PEN', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(), ...$values,
        ]);
        AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'inventory_item.create', entityType: 'InventoryItem', entityId: $id,
            afterData: $values, metadata: array_filter(['note' => $note]));

        return $id;
    }

    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_.\/]*$/'],
            'name' => [$required, 'string', 'max:200'],
            'kind' => [$required, Rule::in(array_keys(Inventory::KINDS))],
            'unit' => [$creating ? 'nullable' : 'sometimes', Rule::in(array_keys(Inventory::UNITS))],
            'track_stock' => ['sometimes', 'boolean'],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'reorder_qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'default_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'account_code' => ['nullable', 'string', 'regex:/^25\d{0,8}$/'],
            'barcode' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:2000'],
            'active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
        ];
    }

    private function messages(): array
    {
        return [
            'name.required' => 'El nombre es obligatorio.',
            'kind.required' => 'Elige el tipo de artículo.',
            'kind.in' => 'El tipo de artículo no es válido.',
            'unit.in' => 'Elige una unidad de la lista.',
            'code.regex' => 'El código solo lleva letras, números, guiones, puntos o barras.',
            'account_code.regex' => 'La cuenta debe ser una cuenta 25 (materiales, suministros y repuestos).',
            'min_stock.min' => 'El mínimo no puede ser negativo.',
            'default_cost.min' => 'El costo no puede ser negativo.',
        ];
    }

    private function validated(Request $request, string $tenantId, bool $creating, ?object $row = null): array
    {
        $data = $request->validate($this->rules($creating), $this->messages());
        if (! empty($data['account_code']) && ! Chart::postable($tenantId, $data['account_code'], ['ASSET'])) {
            throw ValidationException::withMessages(['account_code' => ['Elige una cuenta 25 imputable del plan de cuentas.']]);
        }
        $this->assertUnique($tenantId, $data, $row);

        return $data;
    }

    private function assertUnique(string $tenantId, array $data, ?object $row = null): void
    {
        if (! empty($data['code']) && DB::table('inv_items')->where('tenant_id', $tenantId)->whereRaw('upper(code) = upper(?)', [$data['code']])
            ->when($row, fn ($q) => $q->where('id', '<>', $row->id))->exists()) {
            throw ValidationException::withMessages(['code' => ['Ya hay un artículo con ese código.']]);
        }
        if (! empty($data['barcode']) && DB::table('inv_items')->where('tenant_id', $tenantId)->where('barcode', trim($data['barcode']))
            ->when($row, fn ($q) => $q->where('id', '<>', $row->id))->exists()) {
            throw ValidationException::withMessages(['barcode' => ['Ya hay un artículo con ese código de barras.']]);
        }
    }

    private function fields(array $data): array
    {
        $values = array_intersect_key($data, array_flip(['code', 'name', 'kind', 'unit', 'track_stock', 'min_stock', 'reorder_qty', 'default_cost', 'account_code', 'barcode', 'description', 'active']));
        foreach (['name', 'barcode', 'description', 'code'] as $text) {
            if (array_key_exists($text, $values)) {
                $values[$text] = trim((string) $values[$text]) ?: null;
            }
        }
        if (array_key_exists('code', $values) && $values['code'] === null) {
            unset($values['code']);
        }
        if (array_key_exists('unit', $values) && ! $values['unit']) {
            $values['unit'] = 'NIU';
        }
        foreach (['min_stock', 'reorder_qty'] as $qty) {
            if (array_key_exists($qty, $values)) {
                $values[$qty] = round((float) ($values[$qty] ?? 0), 3);
            }
        }
        if (array_key_exists('default_cost', $values)) {
            $values['default_cost'] = round((float) ($values['default_cost'] ?? 0), 2);
        }
        if (array_key_exists('account_code', $values) && ! $values['account_code']) {
            unset($values['account_code']);
        }

        return $values;
    }

    private function number(string $value): ?float
    {
        $clean = str_replace([' ', 'S/', 's/'], '', $value);
        if (preg_match('/^\d{1,3}(\.\d{3})*(,\d+)?$/', $clean)) {
            $clean = str_replace(['.', ','], ['', '.'], $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }
}
