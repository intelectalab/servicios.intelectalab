<?php

namespace App\Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Support\Chart;
use App\Modules\Accounting\Support\Ledger;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Support\AssetPosting;
use App\Modules\Assets\Support\Depreciation;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Support\Purchasing;
use App\Services\AccessScope;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ImportReport;
use App\Services\ListSort;
use App\Services\LocalTime;
use App\Services\SequentialNumberGenerator;
use App\Services\SpreadsheetImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Finanzas → Activos fijos (P-AST-01, kit v1.4 D-22/D-36). Equipos, vehículos y mobiliario con su
 * custodio, sede y centro de costo; depreciación mensual con su asiento; custodia con historial de
 * traslados; mantenimientos con la próxima fecha; y baja (venta, siniestro, obsolescencia,
 * donación o robo). Se registran a mano, desde un comprobante de proveedor o importados de Excel.
 */
class AssetController extends Controller
{
    /** Días antes de la próxima fecha en que un mantenimiento ya pide atención. */
    public const MAINTENANCE_NOTICE_DAYS = 7;

    private const CUSTODIAN = '(SELECT u.name FROM users u WHERE u.id = ast_assets.custodian_user_id)';

    private const BRANCH = '(SELECT b.name FROM branches b WHERE b.id = ast_assets.branch_id)';

    private const BOOK_VALUE = '(ast_assets.acquisition_cost - ast_assets.accumulated_depreciation)';

    private const IMPORT_ALIASES = [
        'codigo' => 'codigo', 'nombre' => 'nombre', 'activo' => 'nombre', 'tipo' => 'tipo', 'tipo_de_bien' => 'tipo', 'categoria' => 'tipo',
        'marca' => 'marca', 'modelo' => 'modelo', 'serie' => 'serie', 'numero_de_serie' => 'serie',
        'fecha_de_compra' => 'fecha_compra', 'fecha_compra' => 'fecha_compra', 'fecha_de_adquisicion' => 'fecha_compra',
        'en_uso_desde' => 'en_uso_desde', 'fecha_de_uso' => 'en_uso_desde',
        'costo' => 'costo', 'costo_sin_igv' => 'costo', 'valor_de_compra' => 'costo', 'valor_residual' => 'residual', 'residual' => 'residual',
        'vida_util_meses' => 'vida_util', 'vida_util' => 'vida_util', 'metodo' => 'metodo',
        'depreciacion_acumulada' => 'acumulada', 'acumulada' => 'acumulada', 'depreciar_desde' => 'depreciar_desde',
        'custodio' => 'custodio', 'correo_del_custodio' => 'custodio', 'ubicacion' => 'ubicacion', 'sede' => 'sede',
        'centro_de_costo' => 'centro_costo', 'notas' => 'notas',
    ];

    private const IMPORT_HEADERS = [
        'codigo', 'nombre', 'tipo', 'marca', 'modelo', 'serie', 'fecha_compra', 'en_uso_desde', 'costo', 'residual', 'vida_util', 'metodo',
        'acumulada', 'depreciar_desde', 'custodio', 'ubicacion', 'sede', 'centro_costo', 'notas',
    ];

    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $soon = LocalTime::today()->addDays(self::MAINTENANCE_NOTICE_DAYS)->toDateString();

        $query = $this->listing()
            ->when(isset(Depreciation::STATES[$status]), fn ($q) => $q->where('ast_assets.status', $status))
            ->when($status === 'IN_SERVICE', fn ($q) => $q->where('ast_assets.status', '<>', 'DISPOSED'))
            ->when($status === 'MAINTENANCE', fn ($q) => $q->where('ast_assets.status', '<>', 'DISPOSED')->where('ast_assets.next_maintenance_on', '<=', $soon))
            ->when(isset(Depreciation::CATEGORIES[$request->query('category')]), fn ($q) => $q->where('ast_assets.category', $request->query('category')))
            ->when($request->filled('custodian_id'), fn ($q) => $request->query('custodian_id') === 'none'
                ? $q->whereNull('ast_assets.custodian_user_id') : $q->where('ast_assets.custodian_user_id', $request->query('custodian_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('ast_assets.branch_id', $request->query('branch_id')))
            ->when($request->filled('supplier_invoice_id'), fn ($q) => $q->where('ast_assets.supplier_invoice_id', $request->query('supplier_invoice_id')))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('ast_assets.code', 'ILIKE', $like)->orWhere('ast_assets.name', 'ILIKE', $like)
                    ->orWhere('ast_assets.serial_number', 'ILIKE', $like)->orWhere('ast_assets.brand', 'ILIKE', $like)
                    ->orWhere('ast_assets.model', 'ILIKE', $like)->orWhere('ast_assets.location', 'ILIKE', $like)
                    ->orWhereRaw(self::CUSTODIAN.' ILIKE ?', [$like]));
            });

        ColumnFilters::apply($query, $request, [
            'code' => ColumnFilters::text('ast_assets.code'),
            'name' => ColumnFilters::text('ast_assets.name'),
            'custodian' => ColumnFilters::text(self::CUSTODIAN),
            'location' => ColumnFilters::text("concat_ws(' ', ast_assets.location, ".self::BRANCH.')'),
            'cost' => ColumnFilters::number('ast_assets.acquisition_cost'),
            'book' => ColumnFilters::number(self::BOOK_VALUE),
            'acquired' => ColumnFilters::date('ast_assets.acquisition_date'),
            'maintenance' => ColumnFilters::date('ast_assets.next_maintenance_on'),
        ]);
        ListSort::apply($query, $request, [
            'code' => 'ast_assets.code', 'name' => 'ast_assets.name', 'category' => ListSort::labels('ast_assets.category', array_map(fn ($c) => $c[0], Depreciation::CATEGORIES)),
            'custodian' => self::CUSTODIAN, 'location' => "concat_ws(' ', ".self::BRANCH.', ast_assets.location)',
            'cost' => 'ast_assets.acquisition_cost', 'book' => self::BOOK_VALUE, 'acquired' => 'ast_assets.acquisition_date',
            'depreciated' => 'ast_assets.accumulated_depreciation / nullif(ast_assets.acquisition_cost - ast_assets.salvage_value, 0)',
            'maintenance' => 'ast_assets.next_maintenance_on', 'status' => ListSort::labels('ast_assets.status', Depreciation::STATES),
        ], fn ($q) => $q->orderByRaw("CASE ast_assets.status WHEN 'DISPOSED' THEN 1 ELSE 0 END")->orderByDesc('ast_assets.code'), 'ast_assets.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($row) => $this->row((object) $row->getAttributes()));

        $live = fn () => Asset::query()->where('ast_assets.status', '<>', 'DISPOSED');
        $month = Depreciation::lastClosedPeriod();

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'in_service' => $live()->count(),
                'in_repair' => $live()->where('ast_assets.status', 'IN_REPAIR')->count(),
                'cost' => round((float) $live()->sum('ast_assets.acquisition_cost'), 2),
                'book_value' => round((float) $live()->sum(DB::raw(self::BOOK_VALUE)), 2),
                'month' => $month,
                'month_amount' => round((float) DB::table('ast_depreciation_lines')->where('tenant_id', $tenantId)->where('period', $month)
                    ->whereIn('asset_id', Asset::query()->select('ast_assets.id'))->sum('amount'), 2),
                // Activos que ya debían depreciar ese mes y aún no lo tienen registrado.
                'month_pending' => $live()->where('ast_assets.depreciation_from', '<=', $month)
                    ->where(fn ($q) => $q->whereNull('ast_assets.last_depreciated_period')->orWhere('ast_assets.last_depreciated_period', '<', $month))
                    ->whereColumn('ast_assets.accumulated_depreciation', '<', DB::raw('ast_assets.acquisition_cost - ast_assets.salvage_value'))->count(),
                'maintenance_due' => $live()->where('ast_assets.next_maintenance_on', '<=', $soon)->count(),
            ],
        ]);
    }

    /** Listas de los formularios: tipos de bien con su vida sugerida, custodios, sedes, centros de costo. */
    public function options(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        Chart::require($tenantId, AssetPosting::ACCOUNTS);

        return response()->json([
            'categories' => collect(Depreciation::CATEGORIES)->map(fn ($c, $code) => [
                'value' => $code, 'label' => $c[0], 'life_months' => $c[1], 'tax_rate_pct' => $c[2], 'account' => $c[3], 'account_label' => Chart::label($tenantId, $c[3]),
            ])->values(),
            'methods' => collect(Depreciation::METHODS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'disposal_types' => collect(Depreciation::DISPOSAL_TYPES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'users' => $this->users($tenantId),
            'branches' => DB::table('branches')->where('tenant_id', $tenantId)->where('status', 'ACTIVE')->orderBy('name')->get(['id', 'code', 'name']),
            'cost_centers' => Purchasing::costCenters($tenantId),
            'suppliers' => Purchasing::suppliers($tenantId),
            'accounts' => collect(Chart::options($tenantId, ['ASSET']))->filter(fn ($a) => Purchasing::isAssetAccount($a['code']))->values(),
            'current_period' => LocalTime::today()->format('Y-m'),
            'last_closed_period' => Depreciation::lastClosedPeriod(),
        ]);
    }

    /** Lo que propone el comprobante de proveedor para registrar el activo (y lo que ya se registró de él). */
    public function fromInvoice(Request $request, string $supplierInvoice)
    {
        $invoice = $this->invoice($supplierInvoice);
        $registered = DB::table('ast_assets')->where('supplier_invoice_id', $invoice->id)->orderBy('code')->get(['id', 'code', 'name', 'acquisition_cost', 'status']);
        $base = $this->invoiceBase($invoice);
        $category = $this->categoryOfAccount((string) $invoice->expense_account);

        return response()->json([
            'invoice' => [
                'id' => $invoice->id, 'doc_number' => $invoice->doc_number, 'description' => $invoice->description, 'status' => $invoice->status,
                'supplier' => ['id' => $invoice->supplier_id, 'name' => $invoice->supplier_name], 'issue_date' => $invoice->issue_date?->toDateString(),
                'currency' => $invoice->currency, 'subtotal' => (float) $invoice->subtotal, 'base_pen' => $base,
                'expense_account' => $invoice->expense_account, 'expense_account_label' => Purchasing::accountLabel($invoice->expense_account),
                'cost_center_id' => $invoice->cost_center_id, 'is_asset_account' => Purchasing::isAssetAccount($invoice->expense_account),
            ],
            'registered' => $registered->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'cost' => (float) $a->acquisition_cost, 'status' => $a->status]),
            'remaining' => round(max(0, $base - (float) $registered->sum('acquisition_cost')), 2),
            'suggested' => ['name' => Str::limit((string) $invoice->description, 200, ''), 'category' => $category],
        ]);
    }

    public function show(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        $detail = $this->row($row);
        $detail['schedule'] = Depreciation::schedule($row);
        $detail['custody'] = DB::table('ast_custody_moves as m')
            ->leftJoin('users as fu', 'fu.id', '=', 'm.from_user_id')->leftJoin('users as tu', 'tu.id', '=', 'm.to_user_id')
            ->leftJoin('branches as fb', 'fb.id', '=', 'm.from_branch_id')->leftJoin('branches as tb', 'tb.id', '=', 'm.to_branch_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'm.created_by')
            ->where('m.asset_id', $row->id)->orderByDesc('m.moved_on')->orderByDesc('m.created_at')
            ->get(['m.id', 'm.moved_on', 'm.reason', 'm.from_location', 'm.to_location', 'fu.name as from_user', 'tu.name as to_user', 'fb.name as from_branch', 'tb.name as to_branch', 'cu.name as by'])
            ->map(fn ($m) => [
                'id' => $m->id, 'moved_on' => $m->moved_on, 'from_user' => $m->from_user, 'to_user' => $m->to_user, 'from_location' => $m->from_location,
                'to_location' => $m->to_location, 'from_branch' => $m->from_branch, 'to_branch' => $m->to_branch, 'reason' => $m->reason, 'by' => $m->by,
            ]);
        $detail['maintenances'] = $this->maintenances($row->id);
        $detail['journal_entries'] = DB::table('acc_journal_entries as e')
            ->where('e.tenant_id', $tenantId)
            ->where(fn ($q) => $q->where(fn ($own) => $own->whereIn('e.source_type', ['ASSET', 'ASSET_DISPOSAL'])->where('e.source_id', $row->id))
                ->orWhere(fn ($dep) => $dep->where('e.source_type', 'DEPRECIATION')
                    ->whereIn('e.source_id', DB::table('ast_depreciation_lines')->where('asset_id', $row->id)->select('run_id'))))
            ->orderBy('e.entry_date')->orderBy('e.entry_number')
            ->get(['e.id', 'e.entry_number', 'e.entry_date', 'e.description', 'e.source_type', 'e.status'])
            ->map(fn ($e) => ['id' => $e->id, 'number' => $e->entry_number, 'date' => $e->entry_date, 'description' => $e->description,
                'source' => Ledger::SOURCES[$e->source_type] ?? $e->source_type, 'status' => $e->status]);
        $detail['history'] = AuditHistory::for('Asset', $row->id);

        return response()->json($detail);
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $this->validated($request, true);
        $invoice = isset($data['supplier_invoice_id']) ? $this->invoice($data['supplier_invoice_id']) : null;
        if ($invoice) {
            $this->assertInvoiceRoom($invoice, (float) $data['acquisition_cost']);
        }

        $id = DB::transaction(function () use ($request, $tenantId, $data, $invoice) {
            $id = $this->create($request, $tenantId, $data, $invoice);
            $asset = DB::table('ast_assets')->where('id', $id)->first();
            if ($invoice) {
                $this->linkInvoice($request, $tenantId, $asset, $invoice);
            }

            return $id;
        });

        return response()->json($this->row($this->find($id)), 201);
    }

    /** Edición. Con depreciación registrada, el costo, la fecha de uso y lo acumulado al importarlo ya no cambian. */
    public function update(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        if ($row->status === 'DISPOSED') {
            throw ValidationException::withMessages(['status' => ['Un activo dado de baja no se edita.']]);
        }
        $data = $this->validated($request, false, $row);
        $values = $this->fields($data);
        $locked = $row->last_depreciated_period !== null;
        foreach (['acquisition_cost', 'in_service_date', 'opening_accumulated', 'depreciation_from', 'acquisition_date'] as $field) {
            if ($locked && array_key_exists($field, $values) && (string) $values[$field] !== (string) $row->{$field}
                && ! ($field === 'acquisition_cost' && round((float) $values[$field], 2) === round((float) $row->{$field}, 2))
                && ! ($field === 'opening_accumulated' && round((float) $values[$field], 2) === round((float) $row->{$field}, 2))) {
                throw ValidationException::withMessages([$field => ['Con depreciación registrada, el costo, las fechas y la depreciación acumulada inicial ya no cambian.']]);
            }
            if ($locked) {
                unset($values[$field]);
            }
        }
        if ($row->status === 'FULLY_DEPRECIATED') {
            foreach (['salvage_value', 'useful_life_months', 'method'] as $field) {
                if (array_key_exists($field, $values) && (string) $values[$field] !== (string) $row->{$field}
                    && ! (in_array($field, ['salvage_value'], true) && round((float) $values[$field], 2) === round((float) $row->{$field}, 2))) {
                    throw ValidationException::withMessages([$field => ['Un activo depreciado ya no cambia su valor residual, vida útil ni método.']]);
                }
                unset($values[$field]);
            }
        }
        // Custodio, ubicación y sede cambian con un traslado (queda en el historial), no al editar.
        unset($values['custodian_user_id'], $values['location'], $values['branch_id']);
        if (array_key_exists('opening_accumulated', $values)) {
            $values['accumulated_depreciation'] = $values['opening_accumulated'];
        }
        $cost = (float) ($values['acquisition_cost'] ?? $row->acquisition_cost);
        $salvage = (float) ($values['salvage_value'] ?? $row->salvage_value);
        $accumulated = (float) ($values['accumulated_depreciation'] ?? $row->accumulated_depreciation);
        if ($salvage >= $cost) {
            throw ValidationException::withMessages(['salvage_value' => ['El valor residual debe ser menor que el costo.']]);
        }
        if ($accumulated > $cost - $salvage + 0.001) {
            throw ValidationException::withMessages(['salvage_value' => ['Con ese valor residual, lo ya depreciado pasaría el monto depreciable.']]);
        }
        if (isset($values['category'])) {
            $values['tax_rate_pct'] = Depreciation::CATEGORIES[$values['category']][2];
        }
        // La cuenta 33 cambia solo mientras el activo no tiene asientos (depreciación o reclasificación).
        $posted = $locked || Ledger::entryFor($tenantId, 'ASSET', $row->id);
        if ($posted) {
            if (isset($values['account_code']) && $values['account_code'] !== $row->account_code) {
                throw ValidationException::withMessages(['account_code' => ['El activo ya tiene asientos: su cuenta contable no cambia.']]);
            }
            unset($values['account_code']);
        } elseif (isset($values['category']) && ! isset($values['account_code']) && $values['category'] !== $row->category) {
            $values['account_code'] = Depreciation::CATEGORIES[$values['category']][3];
        }
        if ($row->supplier_invoice_id && isset($values['acquisition_cost'])) {
            $this->assertInvoiceRoom($this->invoice($row->supplier_invoice_id), (float) $values['acquisition_cost'], $row->id);
        }

        DB::transaction(function () use ($request, $tenantId, $row, $values) {
            DB::table('ast_assets')->where('id', $row->id)->update([...$values, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.update', entityType: 'Asset', entityId: $row->id,
                beforeData: array_intersect_key((array) $row, $values), afterData: $values);
        });

        return response()->json($this->row($this->find($row->id)));
    }

    /** En uso ⇄ En reparación. Al volver, queda Depreciado si ya llegó al residual. */
    public function transition(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        $data = $request->validate([
            'to' => ['required', Rule::in(['IN_REPAIR', 'ACTIVE'])],
            'reason' => [Rule::requiredIf(fn () => $request->input('to') === 'IN_REPAIR'), 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Indica el motivo de la reparación.']);
        $fully = round((float) $row->accumulated_depreciation, 2) >= round((float) $row->acquisition_cost - (float) $row->salvage_value, 2);
        if ($data['to'] === 'IN_REPAIR' && ! in_array($row->status, ['ACTIVE', 'FULLY_DEPRECIATED'], true)) {
            throw ValidationException::withMessages(['to' => ['Solo un activo en uso o depreciado se envía a reparación.']]);
        }
        if ($data['to'] === 'ACTIVE' && $row->status !== 'IN_REPAIR') {
            throw ValidationException::withMessages(['to' => ['Solo un activo en reparación vuelve a uso.']]);
        }
        $to = $data['to'] === 'ACTIVE' && $fully ? 'FULLY_DEPRECIATED' : $data['to'];

        DB::transaction(function () use ($request, $tenantId, $row, $data, $to) {
            DB::table('ast_assets')->where('id', $row->id)->update([
                'status' => $to, 'status_reason' => $to === 'IN_REPAIR' ? trim((string) $data['reason']) : null,
                'updated_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: $to === 'IN_REPAIR' ? 'asset.repair' : 'asset.back_in_service',
                entityType: 'Asset', entityId: $row->id, beforeData: ['status' => $row->status], afterData: ['status' => $to],
                metadata: ['from' => $row->status, 'to' => $to, 'note' => $data['reason'] ?? null]);
        });

        return response()->json($this->row($this->find($row->id)));
    }

    /**
     * Baja (venta, siniestro, obsolescencia, donación o robo). Antes se pone al día la depreciación
     * hasta el mes anterior a la baja; luego sale de los libros con su asiento. No vuelve.
     */
    public function dispose(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        if ($row->status === 'DISPOSED') {
            throw ValidationException::withMessages(['status' => ['El activo ya está dado de baja.']]);
        }
        $data = $request->validate([
            'disposed_on' => ['required', 'date', 'after_or_equal:'.$row->in_service_date, 'before_or_equal:'.LocalTime::today()->toDateString()],
            'disposal_type' => ['required', Rule::in(array_keys(Depreciation::DISPOSAL_TYPES))],
            'disposal_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'disposed_on.required' => 'Indica la fecha de la baja.',
            'disposed_on.after_or_equal' => 'La baja no puede ser antes de que el activo entrara en uso.',
            'disposed_on.before_or_equal' => 'La fecha de la baja no puede ser futura.',
            'disposal_type.required' => 'Elige el tipo de baja.',
            'reason.required' => 'Indica el motivo.',
        ]);
        $amount = $data['disposal_type'] === 'SALE' ? round((float) ($data['disposal_amount'] ?? 0), 2) : 0.0;
        if ($data['disposal_type'] === 'SALE' && $amount <= 0) {
            throw ValidationException::withMessages(['disposal_amount' => ['Indica el precio de venta (sin IGV).']]);
        }
        if ($row->last_depreciated_period && $row->last_depreciated_period >= Depreciation::period($data['disposed_on'])) {
            throw ValidationException::withMessages(['disposed_on' => ["La depreciación ya está registrada hasta {$row->last_depreciated_period}: la baja va desde el mes siguiente."]]);
        }

        $entry = DB::transaction(function () use ($request, $tenantId, $row, $data, $amount) {
            $upTo = Depreciation::previousPeriod(Depreciation::period($data['disposed_on']));
            $caught = $upTo >= $row->depreciation_from ? Depreciation::run($tenantId, $upTo, $request->user()->id, 'DISPOSAL', $row->id) : ['lines' => 0];
            DB::table('ast_assets')->where('id', $row->id)->update([
                'status' => 'DISPOSED', 'disposed_on' => $data['disposed_on'], 'disposal_type' => $data['disposal_type'], 'disposal_amount' => $amount,
                'disposal_reason' => trim($data['reason']), 'disposed_by' => $request->user()->id, 'status_reason' => null,
                'updated_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            $asset = DB::table('ast_assets')->where('id', $row->id)->first();
            $entry = AssetPosting::disposal($tenantId, $asset, $request->user()->id);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.dispose', entityType: 'Asset', entityId: $row->id,
                beforeData: ['status' => $row->status], afterData: ['status' => 'DISPOSED', 'disposal_type' => $data['disposal_type'], 'disposal_amount' => $amount],
                metadata: ['from' => $row->status, 'to' => 'DISPOSED', 'note' => trim($data['reason']), 'type' => Depreciation::DISPOSAL_TYPES[$data['disposal_type']],
                    'months_caught_up' => $caught['lines'], 'book_value' => round((float) $asset->acquisition_cost - (float) $asset->accumulated_depreciation, 2)]);

            return $entry;
        });

        return response()->json([...$this->row($this->find($row->id)), 'journal_entry_id' => $entry]);
    }

    /** Traslado: cambia el custodio, la ubicación o la sede y queda en el historial de custodia. */
    public function move(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        if ($row->status === 'DISPOSED') {
            throw ValidationException::withMessages(['status' => ['Un activo dado de baja no se traslada.']]);
        }
        $data = $request->validate([
            'moved_on' => ['required', 'date', 'before_or_equal:'.LocalTime::today()->toDateString()],
            'custodian_user_id' => ['nullable', 'uuid'],
            'location' => ['nullable', 'string', 'max:200'],
            'branch_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['moved_on.required' => 'Indica la fecha del traslado.', 'moved_on.before_or_equal' => 'La fecha no puede ser futura.']);
        $this->assertUser($tenantId, $data['custodian_user_id'] ?? null);
        $this->assertBranch($tenantId, $data['branch_id'] ?? null);
        $to = ['custodian_user_id' => $data['custodian_user_id'] ?? null, 'location' => trim((string) ($data['location'] ?? '')) ?: null, 'branch_id' => $data['branch_id'] ?? null];
        if ($to['custodian_user_id'] === $row->custodian_user_id && $to['location'] === $row->location && $to['branch_id'] === $row->branch_id) {
            throw ValidationException::withMessages(['custodian_user_id' => ['No cambió nada: elige otro custodio, ubicación o sede.']]);
        }

        DB::transaction(function () use ($request, $tenantId, $row, $data, $to) {
            DB::table('ast_custody_moves')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'asset_id' => $row->id, 'moved_on' => $data['moved_on'],
                'from_user_id' => $row->custodian_user_id, 'to_user_id' => $to['custodian_user_id'], 'from_location' => $row->location, 'to_location' => $to['location'],
                'from_branch_id' => $row->branch_id, 'to_branch_id' => $to['branch_id'], 'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'created_by' => $request->user()->id,
                // La hora real (no la de la transacción) ordena dos traslados del mismo día.
                'created_at' => DB::raw('clock_timestamp()'),
            ]);
            DB::table('ast_assets')->where('id', $row->id)->update([...$to, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.move', entityType: 'Asset', entityId: $row->id,
                beforeData: ['custodian_user_id' => $row->custodian_user_id, 'location' => $row->location, 'branch_id' => $row->branch_id], afterData: $to,
                metadata: ['note' => $data['reason'] ?? null]);
        });

        return response()->json($this->row($this->find($row->id)));
    }

    /** Mantenimiento hecho (preventivo o correctivo), con su costo y la próxima fecha. */
    public function storeMaintenance(Request $request, string $asset)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        if ($row->status === 'DISPOSED') {
            throw ValidationException::withMessages(['status' => ['Un activo dado de baja no recibe mantenimientos.']]);
        }
        $data = $this->maintenanceData($request, $tenantId);
        DB::transaction(function () use ($request, $tenantId, $row, $data) {
            $id = (string) Str::uuid();
            DB::table('ast_maintenances')->insert(['id' => $id, 'tenant_id' => $tenantId, 'asset_id' => $row->id, 'created_by' => $request->user()->id, ...$data]);
            $this->syncNextMaintenance($row->id);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.maintenance', entityType: 'Asset', entityId: $row->id,
                afterData: $data, metadata: ['note' => ($data['kind'] === 'PREVENTIVE' ? 'Preventivo' : 'Correctivo').' · '.$data['description']]);
        });

        return response()->json(['data' => $this->maintenances($row->id), 'asset' => $this->row($this->find($row->id))], 201);
    }

    public function updateMaintenance(Request $request, string $asset, string $maintenance)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($asset);
        if ($row->status === 'DISPOSED') {
            throw ValidationException::withMessages(['status' => ['Un activo dado de baja no cambia.']]);
        }
        $current = DB::table('ast_maintenances')->where('asset_id', $row->id)->where('id', $maintenance)->first()
            ?? abort(response()->json(['message' => 'Mantenimiento no encontrado.', 'code' => 'NOT_FOUND'], 404));
        $data = $this->maintenanceData($request, $tenantId);
        DB::transaction(function () use ($request, $tenantId, $row, $current, $data) {
            DB::table('ast_maintenances')->where('id', $current->id)->update([...$data, 'updated_at' => now()]);
            $this->syncNextMaintenance($row->id);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.maintenance_update', entityType: 'Asset', entityId: $row->id,
                beforeData: array_intersect_key((array) $current, $data), afterData: $data, metadata: ['note' => $data['description']]);
        });

        return response()->json(['data' => $this->maintenances($row->id), 'asset' => $this->row($this->find($row->id))]);
    }

    /** Corridas de depreciación (las de los activos que la persona alcanza). */
    public function runs(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $rows = DB::table('ast_depreciation_runs as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->leftJoin('acc_journal_entries as e', 'e.id', '=', 'r.journal_entry_id')
            ->where('r.tenant_id', $tenantId)->orderByDesc('r.period')->orderByDesc('r.created_at')->limit(60)
            ->get(['r.id', 'r.period', 'r.origin', 'r.assets_count', 'r.total_amount', 'r.created_at', 'u.name as user', 'e.id as entry_id', 'e.entry_number', 'e.status as entry_status']);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->id, 'period' => $r->period, 'origin' => $r->origin, 'origin_label' => ['MANUAL' => 'A mano', 'SCHEDULE' => 'Tarea mensual', 'DISPOSAL' => 'Al dar de baja'][$r->origin] ?? $r->origin,
            'assets' => (int) $r->assets_count, 'amount' => (float) $r->total_amount, 'at' => $r->created_at, 'user' => $r->user,
            'journal_entry' => $r->entry_id ? ['id' => $r->entry_id, 'number' => $r->entry_number, 'status' => $r->entry_status] : null,
        ])]);
    }

    /** «Depreciar mes»: lo mismo que hace la tarea del día 1, para el mes elegido (y los atrasados). */
    public function depreciate(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], [
            'period.required' => 'Elige el mes.', 'period.regex' => 'El mes no es válido.',
        ]);
        if ($data['period'] > LocalTime::today()->format('Y-m')) {
            throw ValidationException::withMessages(['period' => ['No se deprecia un mes que aún no empieza.']]);
        }
        $summary = Depreciation::run($tenantId, $data['period'], $request->user()->id, 'MANUAL');
        if ($summary['lines'] > 0) {
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.depreciate', entityType: 'AssetDepreciation', entityId: null,
                metadata: ['note' => "Hasta {$data['period']}", 'periods' => $summary['periods'], 'assets' => $summary['assets'], 'amount' => $summary['amount']]);
        }

        return response()->json($summary);
    }

    // ------------------------------------------------------------------ Importación

    public function template(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');

        return SpreadsheetImport::template(
            'plantilla_importacion_activos_fijos.xlsx',
            'Plantilla de importación de activos fijos',
            ['codigo', 'nombre', 'tipo', 'marca', 'modelo', 'serie', 'fecha_de_compra', 'en_uso_desde', 'costo', 'valor_residual', 'vida_util_meses',
                'metodo', 'depreciacion_acumulada', 'depreciar_desde', 'correo_del_custodio', 'ubicacion', 'sede', 'centro_de_costo', 'notas'],
            [
                ['', 'Laptop Dell Latitude 5440', 'Equipo de cómputo', 'Dell', 'Latitude 5440', 'CN-0X1Y2Z', '15/03/2025', '15/03/2025', '4200', '0', '48', 'Línea recta', '1400', '', '', 'Oficina de ventas', '', '', ''],
                ['AF-CAM-01', 'Camioneta Hilux 4x4', 'Vehículos', 'Toyota', 'Hilux', 'MR0FB8CD', '10/01/2024', '01/02/2024', '128000', '20000', '60', 'Línea recta', '', '', '', 'Cochera sede norte', '', '', 'Placa ABC-123'],
                ['', 'Escritorio en L', 'Muebles y enseres', '', '', '', '05/11/2026', '', '850', '', '', '', '', '', '', 'Gerencia', '', '', ''],
            ],
            [
                'nombre, tipo, fecha_de_compra y costo son obligatorios. El costo va en soles y sin IGV.',
                'codigo: si lo dejas en blanco se pone el siguiente (AF-año-número). Si ya existe, la fila se omite.',
                'tipo: '.implode(', ', array_map(fn ($c) => $c[0], Depreciation::CATEGORIES)).'. Sin vida útil, se usa la sugerida del tipo (cómputo 48 meses, vehículos 60, los demás 120).',
                'en_uso_desde: si se deja en blanco, la fecha de compra. La depreciación empieza ese mes.',
                'metodo: Línea recta o Saldo decreciente (sin dato, Línea recta).',
                'depreciacion_acumulada: lo ya depreciado antes de registrarlo aquí. depreciar_desde (mes, p. ej. 11/2026): desde qué mes deprecia el sistema; con acumulada y sin este dato, desde el mes actual.',
                'correo_del_custodio: el correo de un usuario de la empresa. sede y centro_de_costo: su código o nombre.',
                'Importar no deja asientos: el costo y lo acumulado de un activo importado ya están en tus libros (o regístralos con un asiento de apertura).',
            ],
            [
                'tipo' => array_values(array_map(fn ($c) => $c[0], Depreciation::CATEGORIES)),
                'metodo' => array_values(Depreciation::METHODS),
                'sede' => DB::table('branches')->where('tenant_id', $tenantId)->where('status', 'ACTIVE')->orderBy('name')->pluck('name')->all(),
                'centro_de_costo' => DB::table('cost_centers')->where('tenant_id', $tenantId)->where('active', true)->orderBy('code')
                    ->get(['code', 'name'])->map(fn ($c) => "{$c->code} · {$c->name}")->all(),
            ],
            ['sede', 'centro_de_costo'],
            ['nombre' => 34, 'tipo' => 20, 'correo_del_custodio' => 28, 'ubicacion' => 22, 'centro_de_costo' => 24, 'notas' => 28],
        );
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $tenantId = (string) $request->attributes->get('tenant_id');
        Chart::require($tenantId, AssetPosting::ACCOUNTS);
        [, $rows] = SpreadsheetImport::read($request->file('file'), self::IMPORT_ALIASES, ['nombre', 'tipo', 'costo', 'fecha_compra']);
        $categories = collect(Depreciation::CATEGORIES)->mapWithKeys(fn ($c, $code) => [SpreadsheetImport::normalize($c[0]) => $code, SpreadsheetImport::normalize($code) => $code])->all();
        $methods = ['linea_recta' => 'STRAIGHT_LINE', 'lineal' => 'STRAIGHT_LINE', 'saldo_decreciente' => 'DECLINING_BALANCE', 'straight_line' => 'STRAIGHT_LINE', 'declining_balance' => 'DECLINING_BALANCE'];
        $current = LocalTime::today()->format('Y-m');

        return ImportReport::run($request, 'assets', $rows, ['codigo', 'nombre', 'tipo', 'costo', 'fecha_compra'],
            function (array $row) use ($request, $tenantId, $categories, $methods, $current) {
                $get = fn (string $key) => trim((string) ($row[$key] ?? ''));
                $category = $categories[SpreadsheetImport::normalize($get('tipo'))] ?? null;
                if (! $category) {
                    throw ValidationException::withMessages(['category' => ['tipo no reconocido: usa uno de la lista.']]);
                }
                $method = $get('metodo') === '' ? 'STRAIGHT_LINE' : ($methods[SpreadsheetImport::normalize($get('metodo'))] ?? null);
                if (! $method) {
                    throw ValidationException::withMessages(['method' => ['metodo debe ser Línea recta o Saldo decreciente.']]);
                }
                $date = fn (string $key) => $get($key) === '' ? null : SpreadsheetImport::date($get($key));
                $accumulated = $get('acumulada') === '' ? 0 : $this->number($get('acumulada'));
                $from = $get('depreciar_desde');
                if ($from !== '') {
                    $from = preg_match('/^(\d{1,2})[\/\-](\d{4})$/', $from, $m) ? sprintf('%04d-%02d', $m[2], $m[1])
                        : (preg_match('/^(\d{4})-(\d{2})/', $from, $m) ? "{$m[1]}-{$m[2]}" : substr((string) SpreadsheetImport::date($from), 0, 7));
                }
                $code = $get('codigo');
                if ($code !== '' && DB::table('ast_assets')->where('tenant_id', $tenantId)->whereRaw('upper(code) = upper(?)', [$code])->exists()) {
                    throw ValidationException::withMessages(['code' => ["El código {$code} ya existe."]]);
                }
                $custodian = null;
                if ($get('custodio') !== '') {
                    $custodian = DB::table('tenant_users')->join('users', 'users.id', '=', 'tenant_users.user_id')->where('tenant_users.tenant_id', $tenantId)
                        ->whereRaw('lower(users.email) = lower(?)', [$get('custodio')])->value('users.id');
                    if (! $custodian) {
                        throw ValidationException::withMessages(['custodian_user_id' => ["No hay un usuario de la empresa con el correo {$get('custodio')}."]]);
                    }
                }
                $branch = $get('sede') === '' ? null : DB::table('branches')->where('tenant_id', $tenantId)
                    ->where(fn ($q) => $q->whereRaw('upper(code) = upper(?)', [$get('sede')])->orWhereRaw('lower(name) = lower(?)', [$get('sede')]))->value('id');
                if ($get('sede') !== '' && ! $branch) {
                    throw ValidationException::withMessages(['branch_id' => ["No existe la sede {$get('sede')}."]]);
                }
                $centerCode = trim(explode('·', $get('centro_costo'))[0]);
                $center = $centerCode === '' ? null : DB::table('cost_centers')->where('tenant_id', $tenantId)
                    ->where(fn ($q) => $q->whereRaw('upper(code) = upper(?)', [$centerCode])->orWhereRaw('lower(name) = lower(?)', [$centerCode]))->value('id');
                if ($centerCode !== '' && ! $center) {
                    throw ValidationException::withMessages(['cost_center_id' => ["No existe el centro de costo {$centerCode}."]]);
                }

                $input = [
                    'code' => $code ?: null, 'name' => $get('nombre'), 'category' => $category, 'brand' => $get('marca') ?: null, 'model' => $get('modelo') ?: null,
                    'serial_number' => $get('serie') ?: null, 'acquisition_date' => $date('fecha_compra'), 'in_service_date' => $date('en_uso_desde') ?? $date('fecha_compra'),
                    'acquisition_cost' => $get('costo') === '' ? null : $this->number($get('costo')),
                    'salvage_value' => $get('residual') === '' ? 0 : $this->number($get('residual')),
                    'useful_life_months' => $get('vida_util') === '' ? Depreciation::CATEGORIES[$category][1] : $get('vida_util'),
                    'method' => $method, 'opening_accumulated' => $accumulated,
                    'depreciation_from' => $from !== '' ? $from : ($accumulated > 0 ? $current : null),
                    'custodian_user_id' => $custodian, 'location' => $get('ubicacion') ?: null, 'branch_id' => $branch, 'cost_center_id' => $center,
                    'notes' => $get('notas') ?: null,
                ];
                $data = Validator::make($input, $this->rules(true), $this->messages())->validate();
                $this->assertConsistent($data);
                $this->create($request, $tenantId, $data, null, 'Importado');
            }, 'activo(s)');
    }

    // ------------------------------------------------------------------ Apoyo

    private function listing()
    {
        return Asset::query()
            ->select('ast_assets.*')
            ->selectRaw(self::CUSTODIAN.' AS custodian_name')
            ->selectRaw(self::BRANCH.' AS branch_name')
            ->selectRaw(Purchasing::costCenterName('ast_assets').' AS cost_center_name')
            ->selectRaw(Purchasing::supplierName('ast_assets').' AS supplier_name')
            ->selectRaw('(SELECT si.doc_number FROM supplier_invoices si WHERE si.id = ast_assets.supplier_invoice_id) AS invoice_number');
    }

    private function find(string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $row = $this->listing()->where('ast_assets.id', $id)->first();
        if (! $row) {
            abort(response()->json(['message' => 'Activo fijo no encontrado.', 'code' => 'NOT_FOUND'], 404));
        }

        return (object) $row->getAttributes();
    }

    private function row(object $row): array
    {
        $tenantId = (string) $row->tenant_id;
        $cost = (float) $row->acquisition_cost;
        $accumulated = (float) $row->accumulated_depreciation;
        $depreciable = $cost - (float) $row->salvage_value;
        $soon = LocalTime::today()->addDays(self::MAINTENANCE_NOTICE_DAYS)->toDateString();
        $category = Depreciation::CATEGORIES[$row->category];

        return [
            'id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'description' => $row->description,
            'category' => $row->category, 'category_label' => $category[0],
            'brand' => $row->brand, 'model' => $row->model, 'serial_number' => $row->serial_number,
            'acquisition_date' => $row->acquisition_date, 'in_service_date' => $row->in_service_date,
            'acquisition_cost' => $cost, 'salvage_value' => (float) $row->salvage_value, 'useful_life_months' => (int) $row->useful_life_months,
            'method' => $row->method, 'method_label' => Depreciation::METHODS[$row->method], 'annual_rate' => Depreciation::annualRate((int) $row->useful_life_months),
            'tax_rate_pct' => $row->tax_rate_pct !== null ? (float) $row->tax_rate_pct : null,
            'tax_warning' => Depreciation::taxWarning($row->category, (int) $row->useful_life_months),
            'currency' => $row->currency, 'account_code' => $row->account_code, 'account_label' => Chart::label($tenantId, $row->account_code),
            'opening_accumulated' => (float) $row->opening_accumulated, 'depreciation_from' => $row->depreciation_from,
            'accumulated_depreciation' => $accumulated, 'book_value' => round($cost - $accumulated, 2),
            'depreciated_pct' => $depreciable > 0 ? round($accumulated / $depreciable * 100, 1) : 100.0,
            'last_depreciated_period' => $row->last_depreciated_period, 'next_amount' => Depreciation::nextAmount($row),
            'location' => $row->location, 'branch' => $row->branch_id ? ['id' => $row->branch_id, 'name' => $row->branch_name] : null,
            'custodian' => $row->custodian_user_id ? ['id' => $row->custodian_user_id, 'name' => $row->custodian_name] : null,
            'cost_center' => $row->cost_center_id ? ['id' => $row->cost_center_id, 'name' => $row->cost_center_name] : null,
            'supplier' => $row->supplier_id ? ['id' => $row->supplier_id, 'name' => $row->supplier_name] : null,
            'supplier_invoice' => $row->supplier_invoice_id ? ['id' => $row->supplier_invoice_id, 'doc_number' => $row->invoice_number] : null,
            'status' => $row->status, 'status_label' => Depreciation::STATES[$row->status], 'status_reason' => $row->status_reason,
            'next_maintenance_on' => $row->next_maintenance_on,
            'maintenance_due' => $row->status !== 'DISPOSED' && $row->next_maintenance_on !== null && $row->next_maintenance_on <= $soon,
            'disposal' => $row->status === 'DISPOSED' ? [
                'on' => $row->disposed_on, 'type' => $row->disposal_type, 'type_label' => Depreciation::DISPOSAL_TYPES[$row->disposal_type] ?? $row->disposal_type,
                'amount' => (float) $row->disposal_amount, 'reason' => $row->disposal_reason,
            ] : null,
            'notes' => $row->notes, 'created_at' => $row->created_at, 'lock_version' => (int) $row->lock_version,
        ];
    }

    private function maintenances(string $assetId): array
    {
        $supplierName = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM suppliers s
            LEFT JOIN organizations o ON o.party_id = s.party_id LEFT JOIN persons p ON p.party_id = s.party_id WHERE s.id = m.supplier_id)";

        return DB::table('ast_maintenances as m')->leftJoin('users as u', 'u.id', '=', 'm.created_by')
            ->where('m.asset_id', $assetId)->orderByDesc('m.performed_on')->orderByDesc('m.created_at')
            ->get(['m.*', 'u.name as by', DB::raw("{$supplierName} AS supplier_name")])
            ->map(fn ($m) => [
                'id' => $m->id, 'performed_on' => $m->performed_on, 'kind' => $m->kind, 'kind_label' => $m->kind === 'PREVENTIVE' ? 'Preventivo' : 'Correctivo',
                'description' => $m->description, 'supplier' => $m->supplier_id ? ['id' => $m->supplier_id, 'name' => $m->supplier_name] : null,
                'cost' => (float) $m->cost, 'next_due_on' => $m->next_due_on, 'by' => $m->by,
            ])->all();
    }

    /** La próxima fecha del activo: la del mantenimiento más reciente que la indique. */
    private function syncNextMaintenance(string $assetId): void
    {
        $next = DB::table('ast_maintenances')->where('asset_id', $assetId)->orderByDesc('performed_on')->orderByDesc('created_at')->value('next_due_on');
        DB::table('ast_assets')->where('id', $assetId)->update(['next_maintenance_on' => $next, 'updated_at' => now()]);
    }

    private function maintenanceData(Request $request, string $tenantId): array
    {
        $data = $request->validate([
            'performed_on' => ['required', 'date', 'before_or_equal:'.LocalTime::today()->toDateString()],
            'kind' => ['required', Rule::in(['PREVENTIVE', 'CORRECTIVE'])],
            'description' => ['required', 'string', 'max:1000'],
            'supplier_id' => ['nullable', 'uuid'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'next_due_on' => ['nullable', 'date', 'after:performed_on'],
        ], [
            'performed_on.required' => 'Indica la fecha del mantenimiento.',
            'performed_on.before_or_equal' => 'La fecha no puede ser futura: la próxima va en «Próximo mantenimiento».',
            'kind.required' => 'Elige si fue preventivo o correctivo.',
            'description.required' => 'Describe qué se hizo.',
            'next_due_on.after' => 'El próximo mantenimiento debe ser después de este.',
        ]);
        if (! empty($data['supplier_id']) && ! DB::table('suppliers')->where('tenant_id', $tenantId)->where('id', $data['supplier_id'])->exists()) {
            throw ValidationException::withMessages(['supplier_id' => ['Elige un proveedor de la empresa.']]);
        }

        return [
            'performed_on' => $data['performed_on'], 'kind' => $data['kind'], 'description' => trim($data['description']),
            'supplier_id' => $data['supplier_id'] ?? null, 'cost' => round((float) ($data['cost'] ?? 0), 2), 'next_due_on' => $data['next_due_on'] ?? null,
        ];
    }

    /** Alta (a mano, desde un comprobante o importada), con la custodia inicial en el historial. */
    private function create(Request $request, string $tenantId, array $data, ?SupplierInvoice $invoice, ?string $note = null): string
    {
        Chart::require($tenantId, AssetPosting::ACCOUNTS);
        $values = $this->fields($data);
        $values['code'] = ($data['code'] ?? null) ?: SequentialNumberGenerator::next($tenantId, 'ast_assets', 'code', 'AF');
        $values['account_code'] = ($data['account_code'] ?? null) ?: Depreciation::CATEGORIES[$values['category']][3];
        $values['tax_rate_pct'] = Depreciation::CATEGORIES[$values['category']][2];
        $values['in_service_date'] ??= $values['acquisition_date'];
        $values['depreciation_from'] = ($values['depreciation_from'] ?? null) ?: Depreciation::period($values['in_service_date']);
        $values['accumulated_depreciation'] = $values['opening_accumulated'] ?? 0;
        if ($invoice) {
            $values['supplier_invoice_id'] = $invoice->id;
            $values['supplier_id'] = $invoice->supplier_id;
            $values['cost_center_id'] ??= $invoice->cost_center_id;
        }
        if (! array_key_exists('branch_id', $values) || ! $values['branch_id']) {
            $values['branch_id'] = AccessScope::branchId();
        }

        $id = (string) Str::uuid();
        DB::table('ast_assets')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'currency' => 'PEN', 'status' => 'ACTIVE',
            'created_by' => $request->user()->id, 'updated_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(), ...$values,
        ]);
        if (($values['custodian_user_id'] ?? null) || ($values['location'] ?? null)) {
            DB::table('ast_custody_moves')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'asset_id' => $id, 'moved_on' => $values['in_service_date'],
                'to_user_id' => $values['custodian_user_id'] ?? null, 'to_location' => $values['location'] ?? null, 'to_branch_id' => $values['branch_id'] ?? null,
                'reason' => 'Asignación inicial', 'created_by' => $request->user()->id,
            ]);
        }
        AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'asset.create', entityType: 'Asset', entityId: $id,
            afterData: $values, metadata: array_filter(['note' => $note ?? ($invoice ? "Desde el comprobante {$invoice->doc_number}" : null)]));

        return $id;
    }

    /** Del comprobante: si aún no se aprueba, pasa a la cuenta del activo; si ya se contabilizó como gasto, se reclasifica. */
    private function linkInvoice(Request $request, string $tenantId, object $asset, SupplierInvoice $invoice): void
    {
        if ($invoice->status === 'REGISTERED' && ! Purchasing::isAssetAccount($invoice->expense_account)) {
            $before = $invoice->expense_account;
            DB::table('supplier_invoices')->where('id', $invoice->id)->update(['expense_account' => $asset->account_code, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'supplier_invoice.asset_account', entityType: 'SupplierInvoice', entityId: $invoice->id,
                beforeData: ['expense_account' => $before], afterData: ['expense_account' => $asset->account_code],
                metadata: ['note' => "Registrado como activo fijo {$asset->code}"]);

            return;
        }
        $entry = AssetPosting::reclassification($tenantId, $asset, (object) $invoice->getAttributes(), $request->user()->id);
        AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'supplier_invoice.asset', entityType: 'SupplierInvoice', entityId: $invoice->id,
            metadata: ['note' => "Registrado como activo fijo {$asset->code}".($entry ? ' (gasto reclasificado al activo)' : '')]);
    }

    private function invoice(string $id): SupplierInvoice
    {
        abort_unless(Str::isUuid($id), 404);
        // Por su modelo: solo el comprobante que la persona alcanza.
        $invoice = SupplierInvoice::query()->find($id);
        if (! $invoice) {
            throw ValidationException::withMessages(['supplier_invoice_id' => ['No encontramos ese comprobante de proveedor.']]);
        }
        if (! in_array($invoice->status, ['REGISTERED', 'APPROVED'], true)) {
            throw ValidationException::withMessages(['supplier_invoice_id' => ['Solo un comprobante registrado o aprobado se registra como activo.']]);
        }

        return $invoice;
    }

    /** Base del comprobante en soles (sin IGV), que es el tope de lo que se registra como activo. */
    private function invoiceBase(SupplierInvoice $invoice): float
    {
        $rate = $invoice->currency === 'USD' && (float) $invoice->exchange_rate > 0 ? (float) $invoice->exchange_rate : 1.0;

        return round((float) $invoice->subtotal * $rate, 2);
    }

    private function assertInvoiceRoom(SupplierInvoice $invoice, float $cost, ?string $exceptId = null): void
    {
        $base = $this->invoiceBase($invoice);
        $used = (float) DB::table('ast_assets')->where('supplier_invoice_id', $invoice->id)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->sum('acquisition_cost');
        if (round($used + $cost, 2) > $base + 0.01) {
            $left = number_format(max(0, $base - $used), 2, '.', ',');
            throw ValidationException::withMessages(['acquisition_cost' => ["El costo pasa lo que queda del comprobante {$invoice->doc_number} sin IGV (S/ {$left})."]]);
        }
    }

    private function categoryOfAccount(string $account): ?string
    {
        foreach (Depreciation::CATEGORIES as $code => $category) {
            if ($category[3] === $account) {
                return $code;
            }
        }

        return null;
    }

    private function users(string $tenantId): array
    {
        return DB::table('tenant_users')->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)->where('tenant_users.status', 'ACTIVE')
            ->orderBy('users.name')->get(['users.id', 'users.name', 'users.email'])->all();
    }

    private function assertUser(string $tenantId, ?string $userId): void
    {
        if ($userId && ! DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $userId)->where('status', 'ACTIVE')->exists()) {
            throw ValidationException::withMessages(['custodian_user_id' => ['Elige un usuario activo de la empresa.']]);
        }
    }

    private function assertBranch(string $tenantId, ?string $branchId): void
    {
        if ($branchId && ! DB::table('branches')->where('tenant_id', $tenantId)->where('id', $branchId)->exists()) {
            throw ValidationException::withMessages(['branch_id' => ['Elige una sede de la empresa.']]);
        }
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

    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_.\/]*$/'],
            'name' => [$required, 'string', 'max:200'],
            'category' => [$required, Rule::in(array_keys(Depreciation::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:2000'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'acquisition_date' => [$required, 'date', 'before_or_equal:'.LocalTime::today()->toDateString()],
            'in_service_date' => ['nullable', 'date'],
            'acquisition_cost' => [$required, 'numeric', 'gt:0', 'max:999999999999'],
            'salvage_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'useful_life_months' => [$required, 'integer', 'min:1', 'max:1200'],
            'method' => [$required, Rule::in(array_keys(Depreciation::METHODS))],
            'account_code' => ['nullable', 'string', 'regex:/^33\d{0,8}$/'],
            'opening_accumulated' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'depreciation_from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'custodian_user_id' => ['nullable', 'uuid'],
            'location' => ['nullable', 'string', 'max:200'],
            'branch_id' => ['nullable', 'uuid'],
            'cost_center_id' => ['nullable', 'uuid'],
            'supplier_invoice_id' => [$creating ? 'nullable' : 'prohibited', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function messages(): array
    {
        return [
            'name.required' => 'El nombre es obligatorio.',
            'category.required' => 'Elige el tipo de bien.',
            'category.in' => 'El tipo de bien no es válido.',
            'acquisition_date.required' => 'Indica la fecha de compra.',
            'acquisition_date.before_or_equal' => 'La fecha de compra no puede ser futura.',
            'acquisition_cost.required' => 'Indica el costo sin IGV.',
            'acquisition_cost.gt' => 'El costo debe ser mayor que cero.',
            'acquisition_cost.numeric' => 'El costo debe ser un número.',
            'useful_life_months.required' => 'Indica la vida útil en meses.',
            'useful_life_months.integer' => 'La vida útil va en meses enteros.',
            'method.required' => 'Elige el método de depreciación.',
            'code.regex' => 'El código solo lleva letras, números, guiones, puntos o barras.',
            'depreciation_from.regex' => 'El mes de inicio no es válido.',
            'supplier_invoice_id.prohibited' => 'El comprobante de origen no se cambia.',
        ];
    }

    private function validated(Request $request, bool $creating, ?object $row = null): array
    {
        $data = $request->validate($this->rules($creating), $this->messages());
        $tenantId = (string) $request->attributes->get('tenant_id');
        $this->assertUser($tenantId, $data['custodian_user_id'] ?? null);
        $this->assertBranch($tenantId, $data['branch_id'] ?? null);
        if (! empty($data['cost_center_id']) && ! DB::table('cost_centers')->where('tenant_id', $tenantId)->where('id', $data['cost_center_id'])->exists()) {
            throw ValidationException::withMessages(['cost_center_id' => ['Elige un centro de costo de la empresa.']]);
        }
        if (! empty($data['account_code']) && ! Chart::postable($tenantId, $data['account_code'], ['ASSET'])) {
            throw ValidationException::withMessages(['account_code' => ['Elige una cuenta 33 imputable del plan de cuentas.']]);
        }
        if (! empty($data['code']) && DB::table('ast_assets')->where('tenant_id', $tenantId)->whereRaw('upper(code) = upper(?)', [$data['code']])
            ->when($row, fn ($q) => $q->where('id', '<>', $row->id))->exists()) {
            throw ValidationException::withMessages(['code' => ['Ya hay un activo con ese código.']]);
        }
        $this->assertConsistent([
            'acquisition_date' => $data['acquisition_date'] ?? $row?->acquisition_date,
            'in_service_date' => array_key_exists('in_service_date', $data) ? $data['in_service_date'] : $row?->in_service_date,
            'acquisition_cost' => $data['acquisition_cost'] ?? $row?->acquisition_cost,
            'salvage_value' => array_key_exists('salvage_value', $data) ? $data['salvage_value'] : $row?->salvage_value,
            'opening_accumulated' => array_key_exists('opening_accumulated', $data) ? $data['opening_accumulated'] : $row?->opening_accumulated,
            'depreciation_from' => array_key_exists('depreciation_from', $data) ? $data['depreciation_from'] : $row?->depreciation_from,
        ]);

        return $data;
    }

    /** Fechas, costo, residual y acumulado que cuadran entre sí (la base lo comprueba también). */
    private function assertConsistent(array $data): void
    {
        $acquired = $data['acquisition_date'] ?? null;
        $inService = ($data['in_service_date'] ?? null) ?: $acquired;
        if ($acquired && $inService && $inService < $acquired) {
            throw ValidationException::withMessages(['in_service_date' => ['El activo no puede entrar en uso antes de comprarse.']]);
        }
        $cost = (float) ($data['acquisition_cost'] ?? 0);
        $salvage = (float) ($data['salvage_value'] ?? 0);
        if ($cost > 0 && $salvage >= $cost) {
            throw ValidationException::withMessages(['salvage_value' => ['El valor residual debe ser menor que el costo.']]);
        }
        $opening = (float) ($data['opening_accumulated'] ?? 0);
        if ($cost > 0 && $opening > $cost - $salvage + 0.001) {
            throw ValidationException::withMessages(['opening_accumulated' => ['La depreciación acumulada no puede pasar el costo menos el residual.']]);
        }
        $from = $data['depreciation_from'] ?? null;
        if ($from && $inService && $from < substr((string) $inService, 0, 7)) {
            throw ValidationException::withMessages(['depreciation_from' => ['La depreciación no puede empezar antes del mes en que el activo entra en uso.']]);
        }
    }

    private function fields(array $data): array
    {
        $values = array_intersect_key($data, array_flip([
            'name', 'category', 'description', 'brand', 'model', 'serial_number', 'acquisition_date', 'in_service_date', 'acquisition_cost',
            'salvage_value', 'useful_life_months', 'method', 'account_code', 'opening_accumulated', 'depreciation_from', 'custodian_user_id',
            'location', 'branch_id', 'cost_center_id', 'notes',
        ]));
        foreach (['name', 'description', 'brand', 'model', 'serial_number', 'location', 'notes'] as $text) {
            if (array_key_exists($text, $values)) {
                $values[$text] = trim((string) $values[$text]) ?: null;
            }
        }
        foreach (['acquisition_cost', 'salvage_value', 'opening_accumulated'] as $money) {
            if (array_key_exists($money, $values)) {
                $values[$money] = round((float) ($values[$money] ?? 0), 2);
            }
        }
        if (array_key_exists('in_service_date', $values) && ! $values['in_service_date']) {
            $values['in_service_date'] = $values['acquisition_date'] ?? null;
            if ($values['in_service_date'] === null) {
                unset($values['in_service_date']);
            }
        }
        if (array_key_exists('account_code', $values) && ! $values['account_code']) {
            unset($values['account_code']);
        }
        if (array_key_exists('depreciation_from', $values) && ! $values['depreciation_from']) {
            unset($values['depreciation_from']);
        }

        return $values;
    }
}
