<?php

namespace App\Modules\Services\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Services\Models\HourBank;
use App\Modules\Services\Support\HourBanks;
use App\Services\AccessScope;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use App\Services\LocalTime;
use App\Services\SequentialNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Comercial → Bolsas de horas (P-COM-10, kit v1.5 D-39). Horas prepagadas por contrato y servicio,
 * con barra de consumo del periodo, umbral, arrastre y exceso a facturar. Estados: Vigente →
 * Suspendida ↔ Vigente → Cerrada (cerrar factura el exceso del periodo abierto).
 */
class HourBankController extends Controller
{
    private const CUSTOMER = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM customers c
        LEFT JOIN organizations o ON o.party_id = c.party_id LEFT JOIN persons p ON p.party_id = c.party_id WHERE c.id = hour_banks.customer_id)";

    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $today = LocalTime::today()->toDateString();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

        $query = $this->listing($today)
            ->when(isset(HourBanks::STATES[$status]), fn ($q) => $q->where('hour_banks.status', $status))
            ->when($status === 'ALERT', fn ($q) => $q->where('hour_banks.status', 'ACTIVE')->whereRaw('cur.hours_used >= (cur.hours_included + cur.hours_rolled_in) * hour_banks.alert_pct / 100'))
            ->when($status === 'OVER', fn ($q) => $q->whereRaw('cur.hours_used > cur.hours_included + cur.hours_rolled_in'))
            ->when($request->filled('contract_id'), fn ($q) => $q->where('hour_banks.contract_id', $request->query('contract_id')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('hour_banks.customer_id', $request->query('customer_id')))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('hour_banks.code', 'ILIKE', $like)->orWhereRaw(self::CUSTOMER.' ILIKE ?', [$like])
                    ->orWhere('services.name', 'ILIKE', $like)->orWhere('contracts.contract_number', 'ILIKE', $like));
            });

        ColumnFilters::apply($query, $request, [
            'code' => ColumnFilters::text('hour_banks.code'),
            'customer' => ColumnFilters::text(self::CUSTOMER),
            'service' => ColumnFilters::text('services.name'),
            'hours' => ColumnFilters::number('hour_banks.hours_per_period'),
            'rate' => ColumnFilters::number('hour_banks.overage_rate'),
            'starts' => ColumnFilters::date('hour_banks.starts_on'),
        ]);
        ListSort::apply($query, $request, [
            'code' => 'hour_banks.code', 'customer' => self::CUSTOMER, 'service' => 'services.name', 'contract' => 'contracts.contract_number',
            'hours' => 'hour_banks.hours_per_period', 'rate' => 'hour_banks.overage_rate', 'starts' => 'hour_banks.starts_on',
            'used' => 'coalesce(cur.hours_used / nullif(cur.hours_included + cur.hours_rolled_in, 0), 0)',
            'status' => ListSort::labels('hour_banks.status', HourBanks::STATES),
        ], fn ($q) => $q->orderByRaw("CASE hour_banks.status WHEN 'ACTIVE' THEN 0 WHEN 'SUSPENDED' THEN 1 ELSE 2 END")->orderBy('hour_banks.code'), 'hour_banks.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($row) => $this->row($row));

        $open = $this->listing($today)->where('hour_banks.status', 'ACTIVE');

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'active' => (clone $open)->count(),
                'alert' => (clone $open)->whereRaw('cur.hours_used >= (cur.hours_included + cur.hours_rolled_in) * hour_banks.alert_pct / 100')->count(),
                'over' => (clone $open)->whereRaw('cur.hours_used > cur.hours_included + cur.hours_rolled_in')->count(),
                'overage_hours' => round((float) (clone $open)->sum(DB::raw('greatest(cur.hours_used - cur.hours_included - cur.hours_rolled_in, 0)')), 2),
                // Montos por moneda: no se suman soles con dólares.
                'overage_amount' => round((float) (clone $open)->where('hour_banks.currency', 'PEN')->sum(DB::raw('greatest(cur.hours_used - cur.hours_included - cur.hours_rolled_in, 0) * hour_banks.overage_rate')), 2),
                'overage_amount_usd' => round((float) (clone $open)->where('hour_banks.currency', 'USD')->sum(DB::raw('greatest(cur.hours_used - cur.hours_included - cur.hours_rolled_in, 0) * hour_banks.overage_rate')), 2),
            ],
        ]);
    }

    /** Servicios contratados vigentes que pueden tener bolsa (sin otra abierta). */
    public function options(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $rows = DB::table('contracted_services as cs')
            ->join('contracts as c', 'c.id', '=', 'cs.contract_id')
            ->join('services as s', 's.id', '=', 'cs.service_id')
            ->where('cs.tenant_id', $tenantId)->whereIn('cs.status', ['ACTIVE', 'PENDING'])->whereIn('c.status', ['ACTIVE', 'DRAFT'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('hour_banks as b')->whereColumn('b.contracted_service_id', 'cs.id')->where('b.status', '<>', 'CLOSED'))
            ->orderBy('c.contract_number')->limit(500)
            ->get(['cs.id', 'cs.start_date', 'cs.end_date', 'c.id as contract_id', 'c.contract_number', 'c.currency', 's.name as service',
                DB::raw("(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', pe.given_names, pe.family_name)) FROM customers cu LEFT JOIN organizations o ON o.party_id = cu.party_id LEFT JOIN persons pe ON pe.party_id = cu.party_id WHERE cu.id = cs.customer_id) as customer")]);

        return response()->json([
            'contracted_services' => $rows,
            'frequencies' => collect(HourBanks::FREQUENCIES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'rollover' => collect(HourBanks::ROLLOVER)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
        ]);
    }

    public function show(Request $request, string $hourBank)
    {
        $today = LocalTime::today()->toDateString();
        $row = $this->find($hourBank, $today);
        $detail = $this->row($row);
        $detail['periods'] = DB::table('hour_bank_periods as p')->leftJoin('billable_events as e', 'e.id', '=', 'p.billable_event_id')
            ->where('p.hour_bank_id', $row->id)->orderByDesc('p.period_start')
            ->get(['p.*', 'e.status as event_status', 'e.amount as event_amount'])
            ->map(fn ($p) => $this->periodRow($p, $row));
        $current = $row->period_id;
        $detail['entries'] = $current ? $this->entries($current) : [];
        $detail['history'] = AuditHistory::for('HourBank', $row->id);

        return response()->json($detail);
    }

    /** Horas de un periodo (para la ficha y el portal). */
    public function periodEntries(Request $request, string $hourBank, string $period)
    {
        $row = $this->find($hourBank, LocalTime::today()->toDateString());
        abort_unless(DB::table('hour_bank_periods')->where('id', $period)->where('hour_bank_id', $row->id)->exists(), 404);

        return response()->json(['data' => $this->entries($period)]);
    }

    public function store(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $this->validated($request, true);
        $contracted = DB::table('contracted_services as cs')->join('contracts as c', 'c.id', '=', 'cs.contract_id')
            ->where('cs.tenant_id', $tenantId)->where('cs.id', $data['contracted_service_id'])
            ->first(['cs.id', 'cs.contract_id', 'cs.service_id', 'cs.customer_id', 'cs.branch_id', 'cs.status', 'c.currency', 'c.created_by', 'c.status as contract_status', 'c.branch_id as contract_branch']);
        if (! $contracted || in_array($contracted->status, ['CANCELLED', 'COMPLETED'], true) || in_array($contracted->contract_status, ['TERMINATED', 'EXPIRED'], true)) {
            throw ValidationException::withMessages(['contracted_service_id' => ['Elige un servicio contratado vigente.']]);
        }
        if (DB::table('hour_banks')->where('tenant_id', $tenantId)->where('contracted_service_id', $contracted->id)->where('status', '<>', 'CLOSED')->exists()) {
            throw ValidationException::withMessages(['contracted_service_id' => ['Ese servicio ya tiene una bolsa de horas abierta.']]);
        }

        $id = DB::transaction(function () use ($request, $tenantId, $data, $contracted) {
            $id = (string) Str::uuid();
            DB::table('hour_banks')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'code' => SequentialNumberGenerator::next($tenantId, 'hour_banks', 'code', 'BH'),
                'contract_id' => $contracted->contract_id, 'contracted_service_id' => $contracted->id, 'service_id' => $contracted->service_id,
                'customer_id' => $contracted->customer_id, 'branch_id' => $contracted->branch_id ?? $contracted->contract_branch,
                'owner_user_id' => $contracted->created_by ?? $request->user()->id,
                'currency' => in_array($contracted->currency, ['PEN', 'USD'], true) ? $contracted->currency : 'PEN',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ...$this->fields($data),
            ]);
            $bank = DB::table('hour_banks')->where('id', $id)->first();
            HourBanks::periodFor($bank, max($bank->starts_on, LocalTime::today()->toDateString()));
            $assigned = HourBanks::backfill($bank, $request->user()->id);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'hour_bank.create', entityType: 'HourBank', entityId: $id,
                afterData: [...$this->fields($data), 'hours_assigned' => $assigned]);

            return $id;
        });

        return response()->json($this->row($this->find($id, LocalTime::today()->toDateString())), 201);
    }

    /** Cambios de condiciones: valen desde el próximo periodo (el abierto conserva sus horas incluidas). */
    public function update(Request $request, string $hourBank)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($hourBank, LocalTime::today()->toDateString());
        if ($row->status === 'CLOSED') {
            throw ValidationException::withMessages(['status' => ['Una bolsa cerrada no se edita.']]);
        }
        $data = $this->validated($request, false);
        $values = $this->fields($data);
        unset($values['starts_on']);
        DB::transaction(function () use ($request, $tenantId, $row, $values) {
            DB::table('hour_banks')->where('id', $row->id)->update([...$values, 'updated_at' => now()]);
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'hour_bank.update', entityType: 'HourBank', entityId: $row->id,
                beforeData: array_intersect_key((array) $row, $values), afterData: $values);
        });

        return response()->json($this->row($this->find($row->id, LocalTime::today()->toDateString())));
    }

    /** Vigente ↔ Suspendida; Cerrada (con motivo) factura el exceso del periodo abierto y no vuelve. */
    public function transition(Request $request, string $hourBank)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $row = $this->find($hourBank, LocalTime::today()->toDateString());
        $data = $request->validate([
            'to' => ['required', Rule::in(['ACTIVE', 'SUSPENDED', 'CLOSED'])],
            'reason' => [Rule::requiredIf(fn () => $request->input('to') !== 'ACTIVE'), 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Indica el motivo.']);
        $allowed = ['ACTIVE' => ['SUSPENDED', 'CLOSED'], 'SUSPENDED' => ['ACTIVE', 'CLOSED'], 'CLOSED' => []][$row->status] ?? [];
        if (! in_array($data['to'], $allowed, true)) {
            throw ValidationException::withMessages(['to' => ['Ese cambio de estado no está permitido.']]);
        }
        DB::transaction(function () use ($request, $tenantId, $row, $data) {
            $bank = DB::table('hour_banks')->where('id', $row->id)->first();
            if ($data['to'] === 'CLOSED') {
                foreach (DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->where('status', 'OPEN')->orderBy('period_start')->get() as $period) {
                    HourBanks::close($bank, $period, $request->user()->id, true);
                }
            }
            DB::table('hour_banks')->where('id', $row->id)->update([
                'status' => $data['to'], 'status_reason' => $data['to'] === 'ACTIVE' ? null : trim($data['reason']), 'updated_at' => now(),
            ]);
            if ($data['to'] === 'ACTIVE') {
                HourBanks::periodFor($bank, LocalTime::today()->toDateString());
            }
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'hour_bank.'.strtolower($data['to'] === 'ACTIVE' ? 'reactivate' : ($data['to'] === 'SUSPENDED' ? 'suspend' : 'close')),
                entityType: 'HourBank', entityId: $row->id, beforeData: ['status' => $row->status], afterData: ['status' => $data['to']],
                metadata: ['from' => $row->status, 'to' => $data['to'], 'note' => $data['reason'] ?? null]);
        });

        return response()->json($this->row($this->find($row->id, LocalTime::today()->toDateString())));
    }

    /** RN-COM-20: cerrar un periodo terminado (o el de hoy, en su último día). */
    public function closePeriod(Request $request, string $hourBank, string $period)
    {
        $row = $this->find($hourBank, LocalTime::today()->toDateString());
        $target = DB::table('hour_bank_periods')->where('id', $period)->where('hour_bank_id', $row->id)->first()
            ?? abort(response()->json(['message' => 'Periodo no encontrado.', 'code' => 'NOT_FOUND'], 404));
        if ($target->status === 'CLOSED') {
            throw ValidationException::withMessages(['period' => ['El periodo ya está cerrado.']]);
        }
        if ($target->period_end > LocalTime::today()->toDateString()) {
            throw ValidationException::withMessages(['period' => ['El periodo aún no termina: se cierra desde su último día.']]);
        }
        $closed = DB::transaction(fn () => HourBanks::close(DB::table('hour_banks')->where('id', $row->id)->first(), $target, $request->user()->id));

        return response()->json($this->periodRow($closed, $row));
    }

    /** Tarea diaria a mano (la misma que corre cada mañana). */
    public function run(Request $request)
    {
        $closed = HourBanks::run((string) $request->attributes->get('tenant_id'), $request->user()->id);

        return response()->json(['closed_periods' => $closed]);
    }

    // ------------------------------------------------------------------ Portal

    /** Portal del cliente: sus bolsas con el saldo del periodo y las horas consumidas. */
    public function portal(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $customerId = (string) $request->attributes->get('portal_customer_id');
        $today = LocalTime::today()->toDateString();
        $banks = DB::table('hour_banks')->join('services', 'services.id', '=', 'hour_banks.service_id')
            ->join('contracts', 'contracts.id', '=', 'hour_banks.contract_id')
            ->where('hour_banks.tenant_id', $tenantId)->where('hour_banks.customer_id', $customerId)->where('hour_banks.status', '<>', 'CLOSED')
            ->orderBy('services.name')
            ->get(['hour_banks.*', 'services.name as service_name', 'contracts.contract_number']);

        return response()->json(['data' => $banks->map(function ($bank) use ($today) {
            $periods = DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->orderByDesc('period_start')->limit(6)->get();
            $current = $periods->first(fn ($p) => $p->period_start <= $today && $p->period_end >= $today) ?? $periods->first();

            return [
                'id' => $bank->id, 'code' => $bank->code, 'service' => $bank->service_name, 'contract' => $bank->contract_number,
                'frequency_label' => HourBanks::FREQUENCIES[$bank->frequency], 'hours_per_period' => (float) $bank->hours_per_period,
                'rollover' => $bank->rollover, 'max_rollover_hours' => (float) $bank->max_rollover_hours, 'overage_rate' => (float) $bank->overage_rate,
                'currency' => $bank->currency, 'alert_pct' => (float) $bank->alert_pct, 'status' => $bank->status, 'status_label' => HourBanks::STATES[$bank->status],
                'current' => $current ? $this->periodRow($current, $bank) : null,
                'entries' => $current ? $this->entries($current->id, false) : [],
                'periods' => $periods->map(fn ($p) => $this->periodRow($p, $bank))->values(),
            ];
        })->values()]);
    }

    // ------------------------------------------------------------------ Apoyo

    private function listing(string $today)
    {
        return HourBank::query()
            ->join('services', 'services.id', '=', 'hour_banks.service_id')
            ->join('contracts', 'contracts.id', '=', 'hour_banks.contract_id')
            ->leftJoin('hour_bank_periods as cur', fn ($j) => $j->on('cur.hour_bank_id', '=', 'hour_banks.id')
                ->where('cur.period_start', '<=', $today)->where('cur.period_end', '>=', $today))
            ->select('hour_banks.*', 'services.name as service_name', 'contracts.contract_number', DB::raw(self::CUSTOMER.' as customer_name'),
                'cur.id as period_id', 'cur.period as period_label', 'cur.period_start', 'cur.period_end', 'cur.hours_included as cur_included',
                'cur.hours_rolled_in as cur_rolled_in', 'cur.hours_used as cur_used', 'cur.status as cur_status', 'cur.alert_sent_at as cur_alert')
            ->tap(fn ($q) => AccessScope::apply($q, 'hour_banks'));
    }

    private function find(string $id, string $today): object
    {
        $row = $this->listing($today)->where('hour_banks.id', $id)->first();
        if (! $row) {
            abort(response()->json(['message' => 'Bolsa de horas no encontrada.', 'code' => 'NOT_FOUND'], 404));
        }

        return (object) $row->getAttributes();
    }

    private function row($row): array
    {
        $row = is_object($row) && method_exists($row, 'getAttributes') ? (object) $row->getAttributes() : (object) $row;
        $available = $row->period_id ? (float) $row->cur_included + (float) $row->cur_rolled_in : null;
        $used = $row->period_id ? (float) $row->cur_used : null;

        return [
            'id' => $row->id, 'code' => $row->code,
            'customer' => ['id' => $row->customer_id, 'name' => $row->customer_name],
            'contract' => ['id' => $row->contract_id, 'number' => $row->contract_number],
            'service' => ['id' => $row->service_id, 'name' => $row->service_name], 'contracted_service_id' => $row->contracted_service_id,
            'hours_per_period' => (float) $row->hours_per_period, 'frequency' => $row->frequency, 'frequency_label' => HourBanks::FREQUENCIES[$row->frequency],
            'rollover' => $row->rollover, 'rollover_label' => HourBanks::ROLLOVER[$row->rollover], 'max_rollover_hours' => (float) $row->max_rollover_hours,
            'overage_rate' => (float) $row->overage_rate, 'currency' => $row->currency, 'alert_pct' => (float) $row->alert_pct,
            'starts_on' => $row->starts_on, 'ends_on' => $row->ends_on, 'status' => $row->status, 'status_label' => HourBanks::STATES[$row->status],
            'status_reason' => $row->status_reason, 'notes' => $row->notes, 'owner_user_id' => $row->owner_user_id,
            'current' => $row->period_id ? [
                'id' => $row->period_id, 'period' => $row->period_label, 'period_start' => $row->period_start, 'period_end' => $row->period_end,
                'hours_included' => (float) $row->cur_included, 'hours_rolled_in' => (float) $row->cur_rolled_in, 'available' => $available,
                'hours_used' => $used, 'remaining' => round(max(0, $available - $used), 2), 'overage' => round(max(0, $used - $available), 2),
                'pct' => $available > 0 ? round($used / $available * 100, 1) : 0, 'alert' => $available > 0 && $used >= $available * (float) $row->alert_pct / 100,
                'alert_sent_at' => $row->cur_alert, 'status' => $row->cur_status,
            ] : null,
            'lock_version' => (int) $row->lock_version,
        ];
    }

    private function periodRow(object $p, object $bank): array
    {
        $available = (float) $p->hours_included + (float) $p->hours_rolled_in;
        $used = (float) $p->hours_used;
        $overage = $p->status === 'CLOSED' ? (float) $p->overage_hours : round(max(0, $used - $available), 2);

        return [
            'id' => $p->id, 'period' => $p->period, 'period_start' => $p->period_start, 'period_end' => $p->period_end,
            'hours_included' => (float) $p->hours_included, 'hours_rolled_in' => (float) $p->hours_rolled_in, 'available' => $available,
            'hours_used' => $used, 'remaining' => round(max(0, $available - $used), 2), 'overage_hours' => $overage,
            'overage_amount' => round($overage * (float) $bank->overage_rate, 2), 'hours_rolled_out' => (float) $p->hours_rolled_out,
            'pct' => $available > 0 ? round($used / $available * 100, 1) : 0, 'alert_sent_at' => $p->alert_sent_at,
            'status' => $p->status, 'status_label' => $p->status === 'OPEN' ? 'Abierto' : 'Cerrado', 'closed_at' => $p->closed_at,
            'billable_event_id' => $p->billable_event_id, 'event_status' => $p->event_status ?? null,
        ];
    }

    private function entries(string $periodId, bool $internal = true): array
    {
        return DB::table('time_entries as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('work_orders as w', 'w.id', '=', 't.work_order_id')->leftJoin('projects as p', 'p.id', '=', 't.project_id')
            ->where('t.hour_bank_period_id', $periodId)->where('t.status', 'APPROVED')->orderByDesc('t.started_at')->limit(300)
            ->get(['t.id', 't.started_at', 't.hours', 't.description', 'u.name as user_name', 'w.code as wo_code', 'w.title as wo_title', 'p.code as project_code', 'p.name as project_name'])
            ->map(fn ($e) => [
                'id' => $e->id, 'date' => Carbon::parse($e->started_at)->setTimezone('America/Lima')->toDateString(), 'hours' => (float) $e->hours,
                'work' => $e->wo_code ? "{$e->wo_code} · {$e->wo_title}" : ($e->project_code ? "{$e->project_code} · {$e->project_name}" : null),
                'description' => $e->description, 'person' => $e->user_name,
            ])->all();
    }

    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'contracted_service_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'hours_per_period' => [$required, 'numeric', 'gt:0', 'max:100000'],
            'frequency' => [$creating ? 'required' : 'prohibited', Rule::in(array_keys(HourBanks::FREQUENCIES))],
            'rollover' => [$required, Rule::in(array_keys(HourBanks::ROLLOVER))],
            'max_rollover_hours' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'overage_rate' => [$required, 'numeric', 'gt:0', 'max:1000000'],
            'alert_pct' => [$required, 'numeric', 'min:1', 'max:100'],
            'starts_on' => [$creating ? 'required' : 'prohibited', 'date'],
            'ends_on' => ['nullable', 'date', $creating ? 'after_or_equal:starts_on' : 'nullable'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'contracted_service_id.required' => 'Elige el contrato y servicio.',
            'hours_per_period.required' => 'Indica las horas por periodo.',
            'hours_per_period.gt' => 'Las horas por periodo deben ser más de cero.',
            'overage_rate.required' => 'Indica la tarifa de la hora adicional.',
            'overage_rate.gt' => 'La tarifa debe ser mayor que cero.',
            'starts_on.required' => 'Indica desde cuándo rige.',
            'ends_on.after_or_equal' => 'El fin no puede ser antes del inicio.',
            'frequency.prohibited' => 'La frecuencia no se cambia: cierra la bolsa y crea otra.',
            'starts_on.prohibited' => 'El inicio no se cambia.',
        ]);
    }

    private function fields(array $data): array
    {
        $values = array_intersect_key($data, array_flip(['hours_per_period', 'frequency', 'rollover', 'max_rollover_hours', 'overage_rate', 'alert_pct', 'starts_on', 'ends_on', 'notes']));
        if (isset($values['rollover']) && $values['rollover'] === 'NONE') {
            $values['max_rollover_hours'] = 0;
        } elseif (array_key_exists('max_rollover_hours', $values)) {
            $values['max_rollover_hours'] = (float) ($values['max_rollover_hours'] ?? 0);
        }
        if (array_key_exists('notes', $values)) {
            $values['notes'] = trim((string) $values['notes']) ?: null;
        }

        return $values;
    }
}
