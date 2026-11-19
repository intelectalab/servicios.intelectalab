<?php

namespace App\Modules\Support\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Support\Support\SlaCalendar;
use App\Modules\Support\Support\SlaResolver;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Soporte → SLA por contrato (P-SUP-03): reglas por prioridad para un contrato, un servicio o los
 * dos (RN-SUP-07), con penalidad y tope, y el reporte de cumplimiento por contrato y mes.
 */
class SlaRuleController extends Controller
{
    private const CUSTOMER = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM customers c
        LEFT JOIN organizations o ON o.party_id = c.party_id LEFT JOIN persons p ON p.party_id = c.party_id WHERE c.id = contracts.customer_id)";

    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');

        return response()->json([
            'rules' => $this->rules($tenantId),
            'policies' => SlaCalendar::policies($tenantId)->map(fn ($p) => [
                'priority' => $p->priority, 'label' => $p->name, 'response_minutes' => (int) $p->response_minutes,
                'resolution_minutes' => (int) $p->resolution_minutes, 'mode' => $p->calendar_mode,
            ])->values(),
            'premium_factor' => SlaCalendar::for($tenantId)->premiumFactor,
            'contracts' => DB::table('contracts')->where('contracts.tenant_id', $tenantId)->whereIn('status', ['DRAFT', 'ACTIVE', 'SUSPENDED'])
                ->orderByDesc('created_at')->limit(500)
                ->get(['contracts.id', 'contracts.contract_number', 'contracts.status', 'contracts.sla_level', DB::raw(self::CUSTOMER.' AS customer')]),
            'services' => DB::table('services')->where('tenant_id', $tenantId)->whereIn('status', ['ACTIVE', 'DRAFT'])->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $data = $this->data($request);
        $this->assertFree($tenantId, $data);

        DB::transaction(function () use ($request, $tenantId, $data) {
            $id = (string) Str::uuid();
            DB::table('support_sla_rules')->insert([...$data, 'id' => $id, 'tenant_id' => $tenantId, 'active' => true, 'created_by' => $request->user()->id]);
            $this->audit($request, $id, 'sla_rule.create', $data);
        });

        return $this->index($request)->setStatusCode(201);
    }

    /** Cambia la regla o la activa/desactiva. Vale para los tickets que se clasifiquen desde ahora. */
    public function update(string $rule, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        abort_unless(Str::isUuid($rule), 404);
        $row = DB::table('support_sla_rules')->where('id', $rule)->lockForUpdate()->first() ?? abort(404);
        $data = $this->data($request);
        $active = $request->has('active') ? $request->boolean('active') : (bool) $row->active;
        if ($active) {
            $this->assertFree($tenantId, $data, $row->id);
        }

        DB::transaction(function () use ($request, $row, $data, $active) {
            DB::table('support_sla_rules')->where('id', $row->id)->update([...$data, 'active' => $active, 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit($request, $row->id, $active === (bool) $row->active ? 'sla_rule.update' : ($active ? 'sla_rule.activate' : 'sla_rule.deactivate'),
                [...$data, 'active' => $active], (array) $row);
        });

        return $this->index($request);
    }

    /** Qué SLA le tocaría a un ticket de ese contrato, servicio y prioridad (simulador). */
    public function resolve(Request $request)
    {
        $data = $request->validate([
            'contract_id' => ['nullable', 'uuid'], 'service_id' => ['nullable', 'uuid'], 'priority' => ['required', 'in:P1,P2,P3,P4'],
        ]);

        return response()->json(SlaResolver::resolve($request->attributes->get('tenant_id'), $data['contract_id'] ?? null, $data['service_id'] ?? null, $data['priority']));
    }

    /**
     * Cumplimiento por contrato en un mes: tickets resueltos (a tiempo o no), los vencidos que siguen
     * abiertos y la penalidad estimada. La penalidad de cada ticket incumplido es el porcentaje de su
     * regla sobre lo facturado del contrato ese mes (eventos facturables sin IGV), hasta el tope.
     * Es un cálculo: no emite notas de crédito.
     */
    public function compliance(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $month = (string) $request->query('month', LocalTime::today()->format('Y-m'));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => ['El mes debe tener la forma AAAA-MM.']]);
        }
        $from = Carbon::createFromFormat('Y-m-d', "{$month}-01", LocalTime::ZONE)->startOfDay();
        $to = $from->copy()->endOfMonth();

        $tickets = DB::table('support_tickets as t')
            ->leftJoin('support_sla_rules as r', 'r.id', '=', 't.sla_rule_id')
            ->where('t.tenant_id', $tenantId)->whereNotNull('t.contract_id')->whereNotNull('t.resolution_due_at')
            ->where(fn ($q) => $q->whereBetween('t.resolved_at', [$from->copy()->utc(), $to->copy()->utc()])
                ->orWhere(fn ($w) => $w->whereNull('t.resolved_at')->where('t.resolution_due_at', '<', now())->where('t.resolution_due_at', '<=', $to->copy()->utc())))
            ->when(Str::isUuid((string) $request->query('contract_id')), fn ($q) => $q->where('t.contract_id', $request->query('contract_id')))
            ->get(['t.contract_id', 't.resolved_at', 't.resolution_due_at', 't.paused_at', 't.sla_source', 'r.penalty_pct', 'r.penalty_cap_pct']);

        $billed = DB::table('billable_events')->where('tenant_id', $tenantId)->where('status', '<>', 'CANCELLED')
            ->whereNotNull('contract_id')->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->groupBy('contract_id')->selectRaw('contract_id, sum(base) AS base')->pluck('base', 'contract_id');
        $contracts = DB::table('contracts')->whereIn('id', $tickets->pluck('contract_id')->unique())
            ->get(['contracts.id', 'contracts.contract_number', 'contracts.currency', 'contracts.sla_level', DB::raw(self::CUSTOMER.' AS customer')])->keyBy('id');

        $rows = $tickets->groupBy('contract_id')->map(function ($group, $contractId) use ($contracts, $billed) {
            $resolved = $group->whereNotNull('resolved_at');
            $met = $resolved->filter(fn ($t) => $t->resolved_at <= $t->resolution_due_at)->count();
            $late = $resolved->count() - $met;
            $openBreached = $group->whereNull('resolved_at')->count();
            $breached = $group->filter(fn ($t) => ! $t->resolved_at || $t->resolved_at > $t->resolution_due_at);
            $pct = round((float) $breached->sum(fn ($t) => (float) $t->penalty_pct), 2);
            $cap = (float) ($breached->max('penalty_cap_pct') ?? 0);
            $appliedPct = $cap > 0 ? min($pct, $cap) : $pct;
            $base = round((float) ($billed[$contractId] ?? 0), 2);
            $contract = $contracts[$contractId] ?? null;

            return [
                'contract' => $contract ? ['id' => $contractId, 'number' => $contract->contract_number, 'customer' => $contract->customer, 'sla_level' => $contract->sla_level] : ['id' => $contractId],
                'currency' => $contract->currency ?? 'PEN',
                'resolved' => $resolved->count(), 'met' => $met, 'late' => $late, 'open_breached' => $openBreached,
                'compliance' => $resolved->count() ? (int) round($met / $resolved->count() * 100) : null,
                'with_rule' => $group->whereNotNull('penalty_pct')->count(),
                'billed' => $base, 'penalty_pct' => $appliedPct, 'penalty_capped' => $cap > 0 && $pct > $cap,
                'penalty' => round($base * $appliedPct / 100, 2),
            ];
        })->sortByDesc('late')->values();

        return response()->json([
            'month' => $month,
            'rows' => $rows,
            'totals' => [
                'resolved' => $rows->sum('resolved'), 'met' => $rows->sum('met'), 'late' => $rows->sum('late'), 'open_breached' => $rows->sum('open_breached'),
                'compliance' => $rows->sum('resolved') ? (int) round($rows->sum('met') / $rows->sum('resolved') * 100) : null,
            ],
        ]);
    }

    // ------------------------------------------------------------------ Apoyo

    private function rules(string $tenantId)
    {
        return DB::table('support_sla_rules as r')
            ->leftJoin('contracts', 'contracts.id', '=', 'r.contract_id')
            ->leftJoin('services as s', 's.id', '=', 'r.service_id')
            ->where('r.tenant_id', $tenantId)
            ->orderByDesc('r.active')->orderBy('contracts.contract_number')->orderBy('s.name')->orderBy('r.priority')
            ->get(['r.*', 'contracts.contract_number', DB::raw(self::CUSTOMER.' AS customer'), 's.name as service_name',
                DB::raw('(SELECT count(*) FROM support_tickets t WHERE t.sla_rule_id = r.id) AS tickets')])
            ->map(fn ($r) => [
                'id' => $r->id,
                'contract' => $r->contract_id ? ['id' => $r->contract_id, 'number' => $r->contract_number, 'customer' => $r->customer] : null,
                'service' => $r->service_id ? ['id' => $r->service_id, 'name' => $r->service_name] : null,
                'scope_label' => $r->contract_id && $r->service_id ? SlaResolver::SOURCES['CONTRACT_SERVICE'] : ($r->contract_id ? SlaResolver::SOURCES['CONTRACT'] : SlaResolver::SOURCES['SERVICE']),
                'priority' => $r->priority, 'response_minutes' => (int) $r->response_minutes, 'resolution_minutes' => (int) $r->resolution_minutes,
                'calendar_mode' => $r->calendar_mode, 'penalty_pct' => (float) $r->penalty_pct, 'penalty_cap_pct' => (float) $r->penalty_cap_pct,
                'notes' => $r->notes, 'active' => (bool) $r->active, 'tickets' => (int) $r->tickets,
            ])->values();
    }

    private function data(Request $request): array
    {
        $data = $request->validate([
            'contract_id' => ['nullable', 'uuid', 'required_without:service_id'],
            'service_id' => ['nullable', 'uuid'],
            'priority' => ['required', 'in:P1,P2,P3,P4'],
            'response_minutes' => ['required', 'integer', 'min:1', 'max:43200'],
            'resolution_minutes' => ['required', 'integer', 'gte:response_minutes', 'max:43200'],
            'calendar_mode' => ['required', 'in:BUSINESS,24X7'],
            'penalty_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'penalty_cap_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'contract_id.required_without' => 'Elige el contrato, el servicio o los dos.',
            'resolution_minutes.gte' => 'La resolución no puede ser menor que la respuesta.',
            'response_minutes.required' => 'Indica el tiempo de respuesta.', 'resolution_minutes.required' => 'Indica el tiempo de resolución.',
        ]);
        if (! empty($data['contract_id']) && ! DB::table('contracts')->where('id', $data['contract_id'])->exists()) {
            throw ValidationException::withMessages(['contract_id' => ['El contrato no existe.']]);
        }
        if (! empty($data['service_id']) && ! DB::table('services')->where('id', $data['service_id'])->exists()) {
            throw ValidationException::withMessages(['service_id' => ['El servicio no existe.']]);
        }

        return [
            'contract_id' => $data['contract_id'] ?? null, 'service_id' => $data['service_id'] ?? null, 'priority' => $data['priority'],
            'response_minutes' => (int) $data['response_minutes'], 'resolution_minutes' => (int) $data['resolution_minutes'],
            'calendar_mode' => $data['calendar_mode'], 'penalty_pct' => round((float) ($data['penalty_pct'] ?? 0), 2),
            'penalty_cap_pct' => round((float) ($data['penalty_cap_pct'] ?? 0), 2), 'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ];
    }

    private function assertFree(string $tenantId, array $data, ?string $except = null): void
    {
        $taken = DB::table('support_sla_rules')->where('tenant_id', $tenantId)->where('active', true)->where('priority', $data['priority'])
            ->where(fn ($q) => $data['contract_id'] ? $q->where('contract_id', $data['contract_id']) : $q->whereNull('contract_id'))
            ->where(fn ($q) => $data['service_id'] ? $q->where('service_id', $data['service_id']) : $q->whereNull('service_id'))
            ->when($except, fn ($q) => $q->where('id', '<>', $except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['priority' => ['Ya hay una regla activa para ese contrato, servicio y prioridad.']]);
        }
    }

    private function audit(Request $request, string $id, string $action, array $after, ?array $before = null): void
    {
        AuditLogger::log(tenantId: $request->attributes->get('tenant_id'), userId: $request->user()->id, action: $action,
            entityType: 'SlaRule', entityId: $id, beforeData: $before, afterData: $after);
    }
}
