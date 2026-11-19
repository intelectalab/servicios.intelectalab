<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Support\Collections;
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
 * Finanzas → Cobranza automática: la escalera de reglas, la bitácora de envíos, la corrida a mano,
 * la promesa de pago de una cuenta por cobrar y el estado de cuenta de un cliente.
 */
class CollectionController extends Controller
{
    private const RECEIVABLE = "(SELECT i.invoice_number FROM invoices i JOIN receivables r ON r.id = collection_runs.receivable_id WHERE i.id = r.invoice_id)";

    private const CUSTOMER = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name))
        FROM receivables r JOIN customers c ON c.id = r.customer_id
        LEFT JOIN organizations o ON o.party_id = c.party_id LEFT JOIN persons p ON p.party_id = c.party_id
        WHERE r.id = collection_runs.receivable_id)";

    /** Reglas, con lo que muestra la pantalla arriba. */
    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $today = LocalTime::today()->toDateString();
        $since = LocalTime::today()->subDays(30)->toDateString();
        $runs = DB::table('collection_runs')->where('tenant_id', $tenantId)->where('run_date', '>=', $since)
            ->selectRaw("count(*) FILTER (WHERE status = 'SENT') AS sent, count(*) FILTER (WHERE status = 'SKIPPED') AS skipped, count(DISTINCT receivable_id) AS receivables")
            ->first();
        $open = Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->where('receivables.balance_amount', '>', 0);

        return response()->json([
            'rules' => DB::table('collection_rules as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
                ->where('r.tenant_id', $tenantId)
                ->orderByDesc('r.active')->orderBy('r.days_offset')->orderBy('r.action')
                ->get(['r.*', 'u.name as creator'])
                ->map(fn ($r) => [
                    'id' => $r->id, 'name' => $r->name, 'days_offset' => (int) $r->days_offset, 'action' => $r->action,
                    'action_label' => Collections::ACTIONS[$r->action], 'min_amount' => (float) $r->min_amount, 'active' => (bool) $r->active,
                    'sent' => (int) DB::table('collection_runs')->where('rule_id', $r->id)->where('status', 'SENT')->count(),
                    'created_by' => $r->creator, 'lock_version' => (int) $r->lock_version,
                ]),
            'kpis' => [
                'active_rules' => (int) DB::table('collection_rules')->where('tenant_id', $tenantId)->where('active', true)->count(),
                'sent_30' => (int) $runs->sent,
                'receivables_30' => (int) $runs->receivables,
                'promises' => (clone $open)->whereNotNull('receivables.promise_date')->where('receivables.promise_date', '>=', $today)->count(),
                'broken_promises' => (clone $open)->whereNotNull('receivables.promise_date')->where('receivables.promise_date', '<', $today)->count(),
                'overdue' => (clone $open)->whereRaw(Receivable::DAYS_OVERDUE.' > 0')->count(),
            ],
            'actions' => collect(Collections::ACTIONS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'suggested' => collect(Collections::SUGGESTED)->map(fn ($s) => ['days_offset' => $s[0], 'name' => $s[1], 'action' => $s[2]]),
            'last_run' => DB::table('audit_logs')->where('tenant_id', $tenantId)->where('action', 'collection.run')->max('created_at'),
        ]);
    }

    public function store(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $data = $this->ruleData($request);
        $this->assertFree($tenantId, $data);

        DB::transaction(function () use ($request, $tenantId, $data) {
            $id = (string) Str::uuid();
            DB::table('collection_rules')->insert([...$data, 'id' => $id, 'tenant_id' => $tenantId, 'active' => true, 'created_by' => $request->user()->id]);
            $this->audit($request, $id, 'collection_rule.create', $data);
        });

        return $this->index($request)->setStatusCode(201);
    }

    public function update(string $rule, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $row = $this->find($rule);
        $data = $this->ruleData($request);
        $active = $request->has('active') ? $request->boolean('active') : (bool) $row->active;
        if ($active) {
            $this->assertFree($tenantId, $data, $row->id);
        }

        DB::transaction(function () use ($request, $row, $data, $active) {
            DB::table('collection_rules')->where('id', $row->id)->update([...$data, 'active' => $active, 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit($request, $row->id, $active === (bool) $row->active ? 'collection_rule.update' : ($active ? 'collection_rule.activate' : 'collection_rule.deactivate'),
                [...$data, 'active' => $active], (array) $row);
        });

        return $this->index($request);
    }

    /** Crea la escalera sugerida, solo si la empresa aún no tiene reglas. */
    public function suggested(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        if (DB::table('collection_rules')->where('tenant_id', $tenantId)->exists()) {
            throw ValidationException::withMessages(['rules' => ['La empresa ya tiene reglas de cobranza.']]);
        }
        DB::transaction(function () use ($request, $tenantId) {
            foreach (Collections::SUGGESTED as [$offset, $name, $action]) {
                $id = (string) Str::uuid();
                $data = ['name' => $name, 'days_offset' => $offset, 'action' => $action, 'min_amount' => 0];
                DB::table('collection_rules')->insert([...$data, 'id' => $id, 'tenant_id' => $tenantId, 'active' => true, 'created_by' => $request->user()->id]);
                $this->audit($request, $id, 'collection_rule.create', $data);
            }
        });

        return $this->index($request)->setStatusCode(201);
    }

    /** Corre la cobranza ahora (el botón «Enviar recordatorios de cobranza»). */
    public function run(Request $request)
    {
        $counts = Collections::run($request->attributes->get('tenant_id'), $request->user()->id, 'MANUAL');

        return response()->json($counts);
    }

    /** Bitácora de envíos: buscar, filtrar, ordenar y exportar sobre todo el registro. */
    public function runs(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $query = DB::table('collection_runs')
            ->join('collection_rules as rule', 'rule.id', '=', 'collection_runs.rule_id')
            ->leftJoin('users as u', 'u.id', '=', 'collection_runs.created_by')
            ->where('collection_runs.tenant_id', $request->attributes->get('tenant_id'))
            // Solo de las cuentas por cobrar que la persona alcanza.
            ->whereIn('collection_runs.receivable_id', Receivable::query()->select('receivables.id'))
            ->when(isset(Collections::STATUSES[$request->query('status')]), fn ($q) => $q->where('collection_runs.status', $request->query('status')))
            ->when(isset(Collections::ACTIONS[$request->query('action')]), fn ($q) => $q->where('collection_runs.action', $request->query('action')))
            ->when($request->filled('receivable_id') && Str::isUuid((string) $request->query('receivable_id')), fn ($q) => $q->where('collection_runs.receivable_id', $request->query('receivable_id')))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw(self::RECEIVABLE.' ILIKE ?', [$like])->orWhereRaw(self::CUSTOMER.' ILIKE ?', [$like])->orWhere('rule.name', 'ILIKE', $like));
            })
            ->select('collection_runs.*', 'rule.name as rule_name', 'rule.days_offset', 'u.name as user_name')
            ->selectRaw(self::RECEIVABLE.' AS invoice_number')
            ->selectRaw(self::CUSTOMER.' AS customer_name');

        ColumnFilters::apply($query, $request, [
            'invoice' => ColumnFilters::text(self::RECEIVABLE),
            'customer' => ColumnFilters::text(self::CUSTOMER),
            'rule' => ColumnFilters::text('rule.name'),
            'date' => ColumnFilters::date('collection_runs.run_date'),
        ]);
        ListSort::apply($query, $request, [
            'date' => 'collection_runs.run_date',
            'invoice' => self::RECEIVABLE,
            'customer' => 'lower('.self::CUSTOMER.')',
            'rule' => 'lower(rule.name)',
            'status' => 'collection_runs.status',
        ], fn ($q) => $q->orderByDesc('collection_runs.created_at')->orderByDesc('collection_runs.id'), 'collection_runs.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($r) => [
            'id' => $r->id, 'run_date' => $r->run_date, 'receivable_id' => $r->receivable_id, 'invoice_number' => $r->invoice_number,
            'customer' => $r->customer_name, 'rule' => $r->rule_name, 'days_offset' => (int) $r->days_offset,
            'action' => $r->action, 'action_label' => Collections::ACTIONS[$r->action], 'status' => $r->status,
            'status_label' => Collections::STATUSES[$r->status], 'detail' => $r->detail,
            'origin' => $r->origin === 'MANUAL' ? 'A mano'.($r->user_name ? " · {$r->user_name}" : '') : 'Tarea diaria',
            'created_at' => $r->created_at,
        ]);

        return response()->json($page);
    }

    /** Promesa de pago: hasta esa fecha la cuenta no recibe cobranza. */
    public function promise(string $receivable, Request $request)
    {
        $row = $this->receivable($receivable);
        if (! in_array($row->status, Receivable::OPEN, true)) {
            throw ValidationException::withMessages(['promise_date' => ['La cuenta por cobrar ya no tiene saldo.']]);
        }
        $data = $request->validate([
            'promise_date' => ['required', 'date', 'after_or_equal:'.LocalTime::today()->toDateString(), 'before_or_equal:'.LocalTime::today()->addDays(180)->toDateString()],
            'note' => ['required', 'string', 'max:500'],
        ], [
            'promise_date.required' => 'Indica la fecha prometida.', 'promise_date.after_or_equal' => 'La fecha prometida no puede ser pasada.',
            'promise_date.before_or_equal' => 'La fecha prometida no puede pasar de 180 días.', 'note.required' => 'Anota quién lo prometió y cómo.',
        ]);

        DB::transaction(function () use ($request, $row, $data) {
            $row->update(['promise_date' => $data['promise_date'], 'promise_note' => trim($data['note']), 'promise_by' => $request->user()->id, 'promise_at' => now()]);
            AuditLogger::log(tenantId: $row->tenant_id, userId: $request->user()->id, action: 'receivable.promise', entityType: 'Receivable', entityId: $row->id,
                metadata: ['note' => 'Promesa de pago al '.date('d/m/Y', strtotime($data['promise_date'])).': '.trim($data['note'])]);
        });

        return app(ReceivableController::class)->show($row->id);
    }

    public function clearPromise(string $receivable, Request $request)
    {
        $row = $this->receivable($receivable);
        if (! $row->promise_date) {
            throw ValidationException::withMessages(['promise_date' => ['La cuenta no tiene promesa de pago.']]);
        }
        DB::transaction(function () use ($request, $row) {
            $row->update(['promise_date' => null, 'promise_note' => null, 'promise_by' => null, 'promise_at' => null]);
            AuditLogger::log(tenantId: $row->tenant_id, userId: $request->user()->id, action: 'receivable.promise_clear', entityType: 'Receivable', entityId: $row->id);
        });

        return app(ReceivableController::class)->show($row->id);
    }

    /** Estado de cuenta de un cliente (el mismo del portal), con las cuentas que la persona alcanza. */
    public function statement(Request $request)
    {
        $customerId = (string) $request->query('customer_id', '');
        abort_unless(Str::isUuid($customerId), 404);
        $today = LocalTime::today()->toDateString();
        $rows = Receivable::query()->join('invoices', 'invoices.id', '=', 'receivables.invoice_id')
            ->where('receivables.customer_id', $customerId)->where('receivables.status', '!=', 'CANCELLED')
            ->orderBy('invoices.issue_date')->orderBy('invoices.invoice_number')
            ->get(['invoices.invoice_number', 'invoices.invoice_type', 'invoices.issue_date', 'receivables.due_date',
                'receivables.original_amount', 'receivables.balance_amount', 'receivables.currency', 'receivables.status']);
        $customer = DB::table('customers')->where('id', $customerId)->first();
        abort_unless($customer, 404);

        AuditLogger::log(tenantId: $request->attributes->get('tenant_id'), userId: $request->user()->id, action: 'receivable.statement',
            entityType: 'Customer', entityId: $customerId, metadata: ['rows' => $rows->count()]);

        return response()->json([
            'customer' => \App\Modules\Portal\Support\PortalCustomer::of($customerId),
            'customer_name' => Collections::customerName($customerId),
            'date' => $today,
            'rows' => $rows->map(fn ($row) => [
                'invoice_number' => $row->invoice_number, 'invoice_type' => $row->invoice_type,
                'issue_date' => $row->issue_date, 'due_date' => $row->due_date?->toDateString(),
                'original_amount' => (float) $row->original_amount, 'balance_amount' => (float) $row->balance_amount,
                'currency' => $row->currency, 'status' => $row->status,
                'overdue' => in_array($row->status, Receivable::OPEN, true) && $row->due_date && $row->due_date->toDateString() < $today,
            ])->values(),
            'totals' => $rows->groupBy('currency')->map(fn ($group, $currency) => [
                'currency' => $currency,
                'original' => round((float) $group->sum('original_amount'), 2),
                'balance' => round((float) $group->sum('balance_amount'), 2),
            ])->values(),
        ]);
    }

    // ------------------------------------------------------------------ Apoyo

    private function ruleData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'days_offset' => ['required', 'integer', 'between:-30,365'],
            'action' => ['required', Rule::in(array_keys(Collections::ACTIONS))],
            'min_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'name.required' => 'El nombre es obligatorio.', 'days_offset.required' => 'Indica los días respecto del vencimiento.',
            'days_offset.between' => 'Los días van de −30 (antes del vencimiento) a 365.', 'action.required' => 'Elige la acción.',
        ]);

        return ['name' => trim($data['name']), 'days_offset' => (int) $data['days_offset'], 'action' => $data['action'], 'min_amount' => round((float) ($data['min_amount'] ?? 0), 2)];
    }

    private function assertFree(string $tenantId, array $data, ?string $except = null): void
    {
        $taken = DB::table('collection_rules')->where('tenant_id', $tenantId)->where('active', true)
            ->where('days_offset', $data['days_offset'])->where('action', $data['action'])
            ->when($except, fn ($q) => $q->where('id', '<>', $except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['days_offset' => ['Ya hay una regla activa con esa acción ese día.']]);
        }
    }

    private function find(string $rule): object
    {
        abort_unless(Str::isUuid($rule), 404);

        return DB::table('collection_rules')->where('id', $rule)->lockForUpdate()->first() ?? abort(404);
    }

    private function receivable(string $receivable): Receivable
    {
        abort_unless(Str::isUuid($receivable), 404);

        return Receivable::query()->lockForUpdate()->findOrFail($receivable);
    }

    private function audit(Request $request, string $id, string $action, array $after, ?array $before = null): void
    {
        AuditLogger::log(tenantId: $request->attributes->get('tenant_id'), userId: $request->user()->id, action: $action,
            entityType: 'CollectionRule', entityId: $id, beforeData: $before, afterData: $after);
    }
}
