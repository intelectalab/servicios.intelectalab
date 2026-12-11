<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CheckPermission;
use App\Modules\Core\Models\Employee;
use App\Modules\Crm\Models\CrmOpportunity;
use App\Modules\Finance\Http\Controllers\ReceivableController;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Models\RecurringInstance;
use App\Modules\Operations\Http\Controllers\ProjectController;
use App\Modules\Operations\Models\Project;
use App\Modules\Operations\Models\WorkOrder;
use App\Modules\Services\Models\Quotation;
use App\Modules\Support\Models\SupportTicket;
use App\Services\AccessScope;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Services\LocalTime;

/**
 * Reportes (Control → Reportes). Cada reporte lee de su módulo con los mismos modelos que sus
 * listados, así que respeta el alcance de quien lo mira (Propios, Equipo, Sede, Empresa) y solo
 * existe si la empresa tiene el módulo y el rol puede verlo. Se exportan como cualquier listado
 * (`?export=1` exige `reports.export` y queda en auditoría).
 */
class ReportController extends Controller
{
    /** Clave => [nombre, permiso del módulo de donde salen los datos]. */
    public const REPORTS = [
        'ventas' => ['Ventas y cotizaciones', 'quotations.view'],
        'pipeline' => ['Pipeline CRM', 'opportunities.view'],
        'cobranza' => ['Cobranza y antigüedad', 'receivables.view'],
        'rentabilidad' => ['Rentabilidad por proyecto', 'projects.view'],
        'sla' => ['Cumplimiento de SLA', 'tickets.view'],
        'renovaciones' => ['Renovaciones próximas', 'recurring.view'],
        'operaciones' => ['Productividad operativa', 'work_orders.view'],
        'utilizacion' => ['Utilización del equipo', 'time_entries.view'],
    ];

    private const USER = '(SELECT u.name FROM users u WHERE u.id = %s)';

    /** Fecha de Lima de una columna con hora, para filtrar y mostrar por día. */
    private const LIMA_DAY = "(%s AT TIME ZONE 'America/Lima')::date";

    /**
     * Los reportes que la persona puede abrir (módulo activo y permiso del módulo) y sus últimas
     * exportaciones de reportes ("Mis exportaciones"), tomadas de la auditoría.
     */
    public function index(Request $request)
    {
        $exports = DB::table('audit_logs')
            ->where('user_id', $request->user()->id)->where('action', 'reports.export')
            ->orderByDesc('created_at')->limit(10)->get(['metadata', 'created_at'])
            ->map(function ($row) {
                $data = json_decode((string) $row->metadata, true) ?: [];
                parse_str((string) ($data['filters'] ?? ''), $filters);
                $key = is_string($filters['report'] ?? null) ? $filters['report'] : null;

                return [
                    'report' => $key,
                    'label' => self::REPORTS[$key][0] ?? 'Reporte',
                    'format' => $data['format'] ?? null,
                    'rows' => (int) ($data['rows'] ?? 0),
                    'selection' => (bool) ($data['selection'] ?? false),
                    'at' => Carbon::parse($row->created_at)->toIso8601String(),
                ];
            });

        return response()->json([
            'reports' => collect(self::REPORTS)
                ->filter(fn (array $report) => CheckPermission::granted($request, $report[1]))
                ->map(fn (array $report, string $key) => ['key' => $key, 'label' => $report[0]])
                ->values(),
            'exports' => $exports,
        ]);
    }

    public function show(Request $request, string $report)
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        $permission = self::REPORTS[$report][1];
        if (! CheckPermission::granted($request, $permission)) {
            return response()->json(['message' => "No tienes el permiso requerido: {$permission}", 'code' => 'PERMISSION_DENIED'], 403);
        }

        $spec = $this->{$report}();
        $query = $spec['query'];

        // Rango de fechas (en los reportes que tienen una fecha propia).
        if (isset($spec['date'])) {
            $from = $this->date($request->query('from'));
            $to = $this->date($request->query('to'));
            $query->when($from, fn ($q) => $q->whereRaw("{$spec['date']} >= ?", [$from]))
                ->when($to, fn ($q) => $q->whereRaw("{$spec['date']} <= ?", [$to]));
        }

        // Los resúmenes (gráficos) cuentan sobre el alcance y el rango, sin los filtros por columna.
        $base = clone $query;

        ColumnFilters::apply($query, $request, $spec['filters']);
        ListSort::apply($query, $request, $spec['sorts'], $spec['default'], $spec['tiebreak']);

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform($spec['row']);

        if ($request->boolean('export')) {
            return response()->json([...$page->toArray(), 'summary' => null, 'kpis' => null, 'period' => null]);
        }

        $period = $this->period($request);

        return response()->json([
            ...$page->toArray(),
            'summary' => ($spec['summary'] ?? fn () => null)($base),
            'kpis' => $this->{'kpis'.ucfirst($report)}($base, $period),
            'period' => $period,
        ]);
    }

    /**
     * Periodo de los indicadores que se comparan: el rango elegido (sin "hasta", hasta hoy; sin
     * "desde", los 30 días previos) o, sin rango, lo que va del mes. El anterior es un periodo de la
     * misma cantidad de días justo antes (sin rango: los mismos días del mes anterior).
     *
     * @return array{from: string, to: string, prev_from: string, prev_to: string, custom: bool}
     */
    private function period(Request $request): array
    {
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));
        $today = now('America/Lima')->startOfDay();

        if (! $from && ! $to) {
            $start = $today->copy()->startOfMonth();
            $prevStart = $start->copy()->subMonthNoOverflow();
            $prevEnd = $prevStart->copy()->addDays(min($today->day, $prevStart->daysInMonth) - 1);

            return ['from' => $start->toDateString(), 'to' => $today->toDateString(), 'prev_from' => $prevStart->toDateString(), 'prev_to' => $prevEnd->toDateString(), 'custom' => false];
        }

        $end = $to ? Carbon::parse($to, 'America/Lima') : $today;
        $start = $from ? Carbon::parse($from, 'America/Lima') : $end->copy()->subDays(29);

        // Meses completos (p. ej. octubre): se comparan con los mismos meses justo antes (septiembre).
        if ($start->day === 1 && $end->isSameDay($end->copy()->endOfMonth()) && $start->lte($end)) {
            $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;

            return [
                'from' => $start->toDateString(), 'to' => $end->toDateString(),
                'prev_from' => $start->copy()->subMonthsNoOverflow($months)->toDateString(), 'prev_to' => $start->copy()->subDay()->toDateString(),
                'custom' => true,
            ];
        }

        $days = (int) $start->diffInDays($end) + 1;

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'prev_from' => $start->copy()->subDays($days)->toDateString(), 'prev_to' => $start->copy()->subDay()->toDateString(),
            'custom' => true,
        ];
    }

    /** Un indicador: cifra, formato y, si se compara, la del periodo anterior. */
    /**
     * @param  bool|null  $higherIsBetter  si subir es lo bueno. Sin valor la pantalla lo decide por
     *                                     el formato: en horas bajar es bueno (tiempo de atención) y
     *                                     en el resto subir. Se pasa explícito donde esa regla no
     *                                     aplica, como las horas facturables.
     */
    private static function kpi(string $label, float|int|null $value, string $format, float|int|null $previous = null, ?string $hint = null, ?bool $higherIsBetter = null): array
    {
        return ['label' => $label, 'value' => $value, 'format' => $format, 'previous' => $previous, 'hint' => $hint, 'higher_is_better' => $higherIsBetter];
    }

    private static function pct(float|int $part, float|int $whole): ?int
    {
        return $whole > 0 ? (int) round($part / $whole * 100) : null;
    }

    // --- Indicadores de cada reporte (sobre el alcance de quien mira) ---------------------------

    private function kpisVentas($base, array $period): array
    {
        $day = sprintf(self::LIMA_DAY, 'quotations.created_at');
        $pen = $this->inPen('quotations.total', 'quotations.currency', 'quotations.exchange_rate');
        $stats = function (string $from, string $to) use ($day, $pen) {
            $row = Quotation::query()->whereRaw("{$day} BETWEEN ? AND ?", [$from, $to])->where('quotations.status', '<>', 'CANCELLED')
                ->toBase()->selectRaw("count(*) AS n, coalesce(sum({$pen}), 0) AS amount,
                    count(*) FILTER (WHERE quotations.status = 'APPROVED') AS approved,
                    count(*) FILTER (WHERE quotations.status IN ('SUBMITTED', 'APPROVED', 'REJECTED', 'EXPIRED')) AS sent")->first();

            return [(float) $row->amount, (int) $row->n, self::pct((int) $row->approved, (int) $row->sent)];
        };
        [$amount, $count, $rate] = $stats($period['from'], $period['to']);
        [$prevAmount, $prevCount, $prevRate] = $stats($period['prev_from'], $period['prev_to']);

        return [
            self::kpi('Total cotizado', round($amount, 2), 'money', round($prevAmount, 2), 'En soles, sin las canceladas'),
            self::kpi('Cotizaciones', $count, 'count', $prevCount),
            self::kpi('Aprobación', $rate, 'percent', $prevRate, 'Aprobadas sobre las enviadas'),
        ];
    }

    private function kpisPipeline($base, array $period): array
    {
        $rate = (float) (ExchangeRate::current('USD')?->sell ?? 0);
        $pen = "CASE WHEN crm_opportunities.currency = 'USD' THEN crm_opportunities.expected_value * {$rate} ELSE crm_opportunities.expected_value END";
        $row = $base->toBase()->select(DB::raw("
            count(*) FILTER (WHERE crm_opportunities.status = 'OPEN') AS open_count,
            coalesce(sum({$pen}) FILTER (WHERE crm_opportunities.status = 'OPEN'), 0) AS open_amount,
            coalesce(sum({$pen} * crm_opportunities.probability / 100) FILTER (WHERE crm_opportunities.status = 'OPEN'), 0) AS weighted,
            count(*) FILTER (WHERE crm_opportunities.status = 'WON') AS won,
            count(*) FILTER (WHERE crm_opportunities.status = 'LOST') AS lost"))->first();

        return [
            self::kpi('Pipeline abierto', round((float) $row->open_amount, 2), 'money', null, "{$row->open_count} oportunidades abiertas"),
            self::kpi('Ponderado', round((float) $row->weighted, 2), 'money', null, 'Monto por probabilidad de cierre'),
            self::kpi('Tasa de cierre', self::pct((int) $row->won, (int) $row->won + (int) $row->lost), 'percent', null, 'Ganadas sobre las cerradas'),
        ];
    }

    private function kpisCobranza($base, array $period): array
    {
        $summary = app(ReceivableController::class)->summary()->getData(true);

        return [
            self::kpi('Saldo por cobrar', $summary['outstanding'], 'money', null, "{$summary['open_count']} cuentas con saldo"),
            self::kpi('Vencido', $summary['overdue'], 'money', null, "{$summary['overdue_customers']} clientes con deuda vencida"),
            self::kpi('Vencido sobre el saldo', self::pct($summary['overdue'], $summary['outstanding']), 'percent'),
        ];
    }

    private function kpisRentabilidad($base, array $period): array
    {
        $t = ProjectController::totals();
        $row = $base->toBase()->where('projects.status', '<>', 'CANCELLED')->select(DB::raw("
            coalesce(sum(projects.budget_revenue), 0) AS revenue,
            coalesce(sum(({$t['labor_cost']}) + ({$t['other_cost']})), 0) AS cost"))->first();
        $revenue = (float) $row->revenue;
        $cost = (float) $row->cost;
        $pct = self::pct($revenue - $cost, $revenue);

        return [
            self::kpi('Ingreso presupuestado', round($revenue, 2), 'money', null, 'Proyectos no cancelados'),
            self::kpi('Costo real', round($cost, 2), 'money', null, 'Horas y costos aprobados'),
            self::kpi('Margen', round($revenue - $cost, 2), 'money', null, $pct !== null ? "{$pct} % del ingreso" : null),
        ];
    }

    private function kpisSla($base, array $period): array
    {
        $sla = SupportTicket::SLA_SQL;
        $counts = (clone $base)->toBase()->select(DB::raw("({$sla}) AS state"), DB::raw('count(*) AS total'))->groupByRaw('1')->pluck('total', 'state');
        $with = $counts->except('none')->sum();
        $onTime = (int) ($counts['met'] ?? 0) + (int) ($counts['ok'] ?? 0);

        return [
            self::kpi('Cumplimiento', self::pct($onTime, $with), 'percent', null, 'A tiempo o cumplidos sobre los que tienen SLA'),
            self::kpi('Vencidos', (int) ($counts['breached'] ?? 0), 'count'),
            self::kpi('En riesgo', (int) ($counts['risk'] ?? 0), 'count', null, '75 % del plazo consumido'),
        ];
    }

    private function kpisRenovaciones($base, array $period): array
    {
        $amount = 'recurring_service_instances.unit_price * recurring_service_instances.quantity';
        $row = $base->toBase()->select(DB::raw("
            count(*) FILTER (WHERE recurring_service_instances.end_date BETWEEN (now() AT TIME ZONE 'America/Lima')::date AND (now() AT TIME ZONE 'America/Lima')::date + 30) AS n30,
            coalesce(sum({$amount}) FILTER (WHERE recurring_service_instances.end_date BETWEEN (now() AT TIME ZONE 'America/Lima')::date AND (now() AT TIME ZONE 'America/Lima')::date + 30), 0) AS a30,
            count(*) FILTER (WHERE recurring_service_instances.end_date BETWEEN (now() AT TIME ZONE 'America/Lima')::date AND (now() AT TIME ZONE 'America/Lima')::date + 90) AS n90,
            count(*) FILTER (WHERE recurring_service_instances.end_date < (now() AT TIME ZONE 'America/Lima')::date) AS overdue"))->first();

        return [
            self::kpi('Vencen en 30 días', (int) $row->n30, 'count', null, 'S/ '.number_format((float) $row->a30, 2).' por ciclo'),
            self::kpi('Vencen en 90 días', (int) $row->n90, 'count'),
            self::kpi('Vigencia pasada sin renovar', (int) $row->overdue, 'count', null, 'Siguen activas con la fecha de fin ya pasada'),
        ];
    }

    private function kpisOperaciones($base, array $period): array
    {
        $day = sprintf(self::LIMA_DAY, 'work_orders.completed_at');
        $stats = function (string $from, string $to) use ($day) {
            $row = WorkOrder::query()->where('work_orders.status', 'COMPLETED')->whereRaw("{$day} BETWEEN ? AND ?", [$from, $to])
                ->toBase()->selectRaw('count(*) AS n, avg(extract(epoch FROM work_orders.completed_at - work_orders.started_at)) / 3600 AS hours')->first();

            return [(int) $row->n, $row->hours !== null ? round((float) $row->hours, 1) : null];
        };
        [$done, $hours] = $stats($period['from'], $period['to']);
        [$prevDone, $prevHours] = $stats($period['prev_from'], $period['prev_to']);
        $open = WorkOrder::query()->whereIn('work_orders.status', WorkOrder::OPEN)->count();

        return [
            self::kpi('Completadas', $done, 'count', $prevDone),
            self::kpi('Tiempo promedio de atención', $hours, 'hours', $prevHours, 'Del inicio al cierre'),
            self::kpi('Abiertas hoy', $open, 'count', null, 'Planificadas, asignadas, en ejecución o bloqueadas'),
        ];
    }

    // ------------------------------------------------------------------------------------------

    private function ventas(): array
    {
        $customer = ListSort::customerName('quotations');
        $day = sprintf(self::LIMA_DAY, 'quotations.created_at');
        $pen = $this->inPen('quotations.total', 'quotations.currency', 'quotations.exchange_rate');

        return [
            'query' => Quotation::query()->select('quotations.*')->selectRaw("{$customer} AS customer_name"),
            'date' => $day,
            'filters' => [
                'number' => ColumnFilters::text('quotations.quotation_number'),
                'customer' => ColumnFilters::text($customer),
                'total' => ColumnFilters::number('quotations.total'),
                'date' => ColumnFilters::date($day),
            ],
            'sorts' => [
                'number' => 'quotations.quotation_number',
                'customer' => $customer,
                'status' => 'quotations.status',
                'total' => 'quotations.total',
                'date' => 'quotations.created_at',
            ],
            'default' => fn ($q) => $q->orderByDesc('quotations.created_at'),
            'tiebreak' => 'quotations.id',
            'row' => fn (Quotation $q) => [
                'id' => $q->id,
                'number' => $q->quotation_number,
                'customer' => $q->customer_name,
                'source' => $q->source_type,
                'status' => $q->status,
                'currency' => $q->currency,
                'total' => (float) $q->total,
                'date' => $q->created_at?->timezone('America/Lima')->toDateString(),
            ],
            // Total cotizado por mes (en soles), los últimos 6 meses, dentro del alcance.
            'summary' => function () use ($day, $pen) {
                $start = now('America/Lima')->startOfMonth()->subMonths(5);
                $sums = Quotation::query()->whereRaw("{$day} >= ?", [$start->toDateString()])
                    ->selectRaw("to_char({$day}, 'YYYY-MM') AS month, coalesce(sum({$pen}), 0) AS amount")
                    ->groupByRaw('1')->toBase()->pluck('amount', 'month');

                return ['months' => collect(range(0, 5))->map(function (int $i) use ($start, $sums) {
                    $month = $start->copy()->addMonths($i);

                    return ['key' => $month->format('Y-m'), 'amount' => round((float) ($sums[$month->format('Y-m')] ?? 0), 2)];
                })->all()];
            },
        ];
    }

    private function pipeline(): array
    {
        $customer = ListSort::customerName('crm_opportunities');
        $stage = '(SELECT s.name FROM crm_pipeline_stages s WHERE s.id = crm_opportunities.stage_id)';
        $owner = sprintf(self::USER, 'crm_opportunities.owner_user_id');

        return [
            'query' => CrmOpportunity::query()->select('crm_opportunities.*')
                ->selectRaw("{$customer} AS customer_name, {$stage} AS stage_name, {$owner} AS owner_name"),
            'filters' => [
                'opportunity' => ColumnFilters::text("concat_ws(' ', crm_opportunities.opportunity_number, crm_opportunities.name, {$customer})"),
                'stage' => ColumnFilters::text($stage),
                'amount' => ColumnFilters::number('crm_opportunities.expected_value'),
                'owner' => ColumnFilters::text($owner),
            ],
            'sorts' => [
                'opportunity' => 'lower(crm_opportunities.name)',
                'stage' => $stage,
                'status' => 'crm_opportunities.status',
                'amount' => 'crm_opportunities.expected_value',
                'probability' => 'crm_opportunities.probability',
                'owner' => $owner,
            ],
            'default' => fn ($q) => $q->orderByDesc('crm_opportunities.created_at'),
            'tiebreak' => 'crm_opportunities.id',
            'row' => fn (CrmOpportunity $o) => [
                'id' => $o->id,
                'number' => $o->opportunity_number,
                'name' => $o->name,
                'customer' => $o->customer_name,
                'stage' => $o->stage_name,
                'status' => $o->status,
                'currency' => $o->currency,
                'amount' => (float) $o->expected_value,
                'probability' => (int) round((float) $o->probability),
                'owner' => $o->owner_name,
            ],
        ];
    }

    private function cobranza(): array
    {
        $customer = ListSort::customerName('receivables');
        $invoice = ReceivableController::INVOICE_NUMBER;

        return [
            'query' => Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->select('receivables.*')
                ->selectRaw("{$customer} AS customer_name, {$invoice} AS invoice_number, ".Receivable::DAYS_OVERDUE.' AS days_overdue'),
            'filters' => [
                'invoice' => ColumnFilters::text($invoice),
                'customer' => ColumnFilters::text($customer),
                'due' => ColumnFilters::date('receivables.due_date'),
                'balance' => ColumnFilters::number('receivables.balance_amount'),
            ],
            'sorts' => [
                'invoice' => $invoice,
                'customer' => $customer,
                'due' => 'receivables.due_date',
                'balance' => 'receivables.balance_amount',
            ],
            'default' => fn ($q) => $q->orderBy('receivables.due_date'),
            'tiebreak' => 'receivables.id',
            'row' => function (Receivable $r) {
                $days = $r->days_overdue !== null ? (int) $r->days_overdue : null;

                return [
                    'id' => $r->id,
                    'invoice' => $r->invoice_number,
                    'customer' => $r->customer_name,
                    'due_date' => $r->due_date?->toDateString(),
                    'days_overdue' => max($days ?? 0, 0),
                    'bucket' => Receivable::bucketOf($days),
                    'status' => $r->status,
                    'currency' => $r->currency,
                    'balance' => (float) $r->balance_amount,
                ];
            },
            // Saldo por tramo de antigüedad (en soles): el mismo resumen de Cuentas por cobrar.
            'summary' => fn () => collect(app(ReceivableController::class)->summary()->getData(true))->only(['aging', 'missing_rate'])->all(),
        ];
    }

    private function rentabilidad(): array
    {
        $t = ProjectController::totals();
        $customer = ListSort::customerName('projects');
        $cost = "({$t['labor_cost']}) + ({$t['other_cost']})";
        $margin = "projects.budget_revenue - ({$t['labor_cost']}) - ({$t['other_cost']})";

        return [
            'query' => Project::query()->select('projects.*')->selectRaw("{$customer} AS customer_name")
                ->selectRaw(collect($t)->map(fn (string $sql, string $as) => "({$sql}) AS {$as}")->implode(', ')),
            'filters' => [
                'project' => ColumnFilters::text("concat_ws(' ', projects.code, projects.name, {$customer})"),
                'revenue' => ColumnFilters::number('projects.budget_revenue'),
                'margin' => ColumnFilters::number($margin),
            ],
            'sorts' => [
                'project' => 'lower(projects.name)',
                'revenue' => 'projects.budget_revenue',
                'cost' => $cost,
                'margin' => $margin,
                'margin_pct' => "CASE WHEN projects.budget_revenue > 0 THEN ({$margin}) / projects.budget_revenue END",
                'status' => 'projects.status',
            ],
            'default' => fn ($q) => $q->orderByDesc('projects.created_at'),
            'tiebreak' => 'projects.id',
            'row' => function (Project $p) {
                $estimate = (float) $p->estimate_total;
                $tasks = (int) $p->tasks_total;
                $progress = $estimate > 0 ? (float) $p->estimate_done / $estimate : ($tasks > 0 ? (int) $p->tasks_done / $tasks : 0);
                $revenue = (float) $p->budget_revenue;
                $cost = round((float) $p->labor_cost + (float) $p->other_cost, 2);
                $margin = round($revenue - $cost, 2);

                return [
                    'id' => $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'customer' => $p->customer_name,
                    'status' => $p->status,
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'margin' => $margin,
                    'margin_pct' => $revenue > 0 ? (int) round($margin / $revenue * 100) : 0,
                    'progress' => (int) round($progress * 100),
                ];
            },
        ];
    }

    private function sla(): array
    {
        $customer = ListSort::customerName('support_tickets');
        $sla = SupportTicket::SLA_SQL;

        return [
            'query' => SupportTicket::query()->select('support_tickets.*')->selectRaw("{$customer} AS customer_name, ({$sla}) AS sla_status"),
            'date' => sprintf(self::LIMA_DAY, 'support_tickets.opened_at'),
            'filters' => [
                'ticket' => ColumnFilters::text("concat_ws(' ', support_tickets.ticket_number, support_tickets.subject)"),
                'customer' => ColumnFilters::text($customer),
                'opened' => ColumnFilters::date(sprintf(self::LIMA_DAY, 'support_tickets.opened_at')),
            ],
            'sorts' => [
                'ticket' => 'support_tickets.ticket_number',
                'customer' => $customer,
                'priority' => 'support_tickets.priority',
                'status' => 'support_tickets.status',
                'sla' => ListSort::labels("({$sla})", SupportTicket::SLA_STATES),
                'opened' => 'support_tickets.opened_at',
            ],
            'default' => fn ($q) => $q->orderByDesc('support_tickets.opened_at'),
            'tiebreak' => 'support_tickets.id',
            'row' => fn (SupportTicket $t) => [
                'id' => $t->id,
                'number' => $t->ticket_number,
                'subject' => $t->subject,
                'customer' => $t->customer_name,
                'priority' => $t->priority,
                'status' => $t->status,
                'sla' => $t->sla_status,
                'opened_at' => $t->opened_at?->toIso8601String(),
            ],
            // Cuántos tickets hay en cada estado del SLA, dentro del alcance y del rango de fechas.
            'summary' => fn ($base) => ['sla' => $base->toBase()->select(DB::raw("({$sla}) AS state"), DB::raw('count(*) AS total'))
                ->groupByRaw('1')->pluck('total', 'state')->map(fn ($n) => (int) $n)],
        ];
    }

    private function renovaciones(): array
    {
        $customer = ListSort::customerName('recurring_service_instances');
        $service = '(SELECT s.name FROM contracted_services cs JOIN services s ON s.id = cs.service_id WHERE cs.id = recurring_service_instances.contracted_service_id)';
        $amount = 'recurring_service_instances.unit_price * recurring_service_instances.quantity';

        return [
            'query' => RecurringInstance::query()->where('recurring_service_instances.status', 'ACTIVE')
                ->whereNotNull('recurring_service_instances.end_date')
                ->select('recurring_service_instances.*')->selectRaw("{$customer} AS customer_name, {$service} AS service_name"),
            'date' => 'recurring_service_instances.end_date',
            'filters' => [
                'customer' => ColumnFilters::text($customer),
                'service' => ColumnFilters::text($service),
                'end' => ColumnFilters::date('recurring_service_instances.end_date'),
                'amount' => ColumnFilters::number($amount),
            ],
            'sorts' => [
                'customer' => $customer,
                'service' => $service,
                'end' => 'recurring_service_instances.end_date',
                'amount' => $amount,
            ],
            'default' => fn ($q) => $q->orderBy('recurring_service_instances.end_date'),
            'tiebreak' => 'recurring_service_instances.id',
            'row' => fn (RecurringInstance $r) => [
                'id' => $r->id,
                'customer' => $r->customer_name,
                'service' => $r->service_name,
                'frequency' => $r->frequency,
                'end_date' => $r->end_date?->toDateString(),
                'days_left' => $r->end_date ? (int) LocalTime::today()->diffInDays($r->end_date, false) : null,
                'currency' => $r->currency,
                'amount' => round((float) $r->unit_price * (float) $r->quantity, 2),
            ],
        ];
    }

    private function operaciones(): array
    {
        $customer = ListSort::customerName('work_orders');
        $tech = sprintf(self::USER, 'work_orders.assigned_user_id');
        $day = sprintf(self::LIMA_DAY, 'work_orders.scheduled_start');

        return [
            'query' => WorkOrder::query()->select('work_orders.*')->selectRaw("{$customer} AS customer_name, {$tech} AS technician"),
            'date' => $day,
            'filters' => [
                'order' => ColumnFilters::text("concat_ws(' ', work_orders.code, work_orders.title, {$customer})"),
                'technician' => ColumnFilters::text($tech),
                'scheduled' => ColumnFilters::date($day),
            ],
            'sorts' => [
                'order' => 'work_orders.code',
                'technician' => $tech,
                'status' => 'work_orders.status',
                'priority' => "CASE work_orders.priority WHEN 'HIGH' THEN 1 WHEN 'NORMAL' THEN 2 ELSE 3 END",
                'scheduled' => 'work_orders.scheduled_start',
            ],
            'default' => fn ($q) => $q->orderByDesc('work_orders.scheduled_start'),
            'tiebreak' => 'work_orders.id',
            'row' => fn (WorkOrder $w) => [
                'id' => $w->id,
                'code' => $w->code,
                'title' => $w->title,
                'customer' => $w->customer_name,
                'technician' => $w->technician,
                'status' => $w->status,
                'priority' => $w->priority,
                'scheduled_at' => $w->scheduled_start ? Carbon::parse($w->scheduled_start)->toIso8601String() : null,
            ],
            // Órdenes por estado, dentro del alcance y del rango de fechas.
            'summary' => fn ($base) => ['states' => $base->toBase()->select('work_orders.status', DB::raw('count(*) AS total'))
                ->groupBy('work_orders.status')->pluck('total', 'status')->map(fn ($n) => (int) $n)],
        ];
    }

    /**
     * Utilización del equipo: qué parte de las horas disponibles de cada persona se facturó.
     *
     * Es el número con el que se dirige una empresa de servicios, y el que no sale de ningún otro
     * reporte: rentabilidad mira el proyecto, productividad mira la orden de trabajo, y ninguno
     * mira a la persona. Una fila por persona, no por registro de horas, para que quien no cargó
     * nada también aparezca — el equipo desocupado es justo lo que hay que ver.
     *
     * Cómo se calcula:
     *
     *   disponibles  = (horas semanales / 7) x (días contratado en el periodo - días de ausencia
     *                  aprobada). Las horas semanales ya traen la semana laboral de la empresa
     *                  (48 h en el régimen general peruano), así que una semana de calendario
     *                  completa equivale a esas horas.
     *   facturables  = horas aprobadas marcadas como facturables en el periodo.
     *   utilización  = facturables / disponibles.
     *
     * Solo cuentan las horas aprobadas, igual que para el costo (ver TimeEntry). Las que están
     * sin aprobar van en su propia columna, porque son las que todavía pueden mover el número y
     * quien lee el reporte tiene que saber que falta aprobarlas.
     *
     * No descuenta feriados: un feriado sin ausencia registrada sigue contando como disponible,
     * así que la utilización real es algo mayor que la que muestra el reporte. Los feriados que el
     * sistema guarda (`support_holidays`) cuelgan de un calendario de SLA, no de la jornada del
     * equipo: una empresa puede tener varios calendarios o ninguno, y elegir uno aquí sería
     * suponer cuál manda. Descontarlos pide un calendario laboral propio de la empresa.
     *
     * El periodo sale de `request()` y no del parámetro porque `show()` arma la especificación sin
     * pasarle la petición, y cambiar esa firma tocaría los siete reportes que ya funcionan.
     */
    private function utilizacion(): array
    {
        $period = $this->period(request());
        $range = [$period['from'], $period['to']];

        $person = "(SELECT concat_ws(' ', pe.given_names, pe.family_name) FROM persons pe WHERE pe.party_id = employees.person_party_id)";

        // Días del periodo en que la persona estuvo contratada. Sin fecha de ingreso se asume que
        // ya estaba; sin fecha de cese, que sigue. GREATEST con 0 cubre a quien entró después del
        // periodo o cesó antes: esa persona tiene 0 disponibles, no días negativos.
        $employedDays = "GREATEST(0, (LEAST(COALESCE(employees.termination_date, ?::date), ?::date)
            - GREATEST(COALESCE(employees.hire_date, ?::date), ?::date)) + 1)";
        $employedBindings = [$period['to'], $period['to'], $period['from'], $period['from']];

        // Días de ausencia aprobada que caen dentro del periodo (una ausencia a caballo entre dos
        // meses solo aporta los días de este).
        $leaveDays = "(SELECT COALESCE(SUM(GREATEST(0, (LEAST(l.date_to, ?::date) - GREATEST(l.date_from, ?::date)) + 1)), 0)
            FROM hr_leave_requests l
            WHERE l.employee_id = employees.id AND l.status = 'APPROVED'
              AND l.date_from <= ?::date AND l.date_to >= ?::date)";
        $leaveBindings = [$period['to'], $period['from'], $period['to'], $period['from']];

        $available = "ROUND((employees.weekly_hours / 7.0) * GREATEST(0, {$employedDays} - {$leaveDays}), 2)";
        $availableBindings = [...$employedBindings, ...$leaveBindings];

        // Las horas de una persona: por su ficha de empleado, o por su usuario cuando el registro
        // no quedó atado a la ficha (el alta por usuario deja employee_id en nulo).
        $hours = fn (string $extra) => "(SELECT COALESCE(SUM(t.hours), 0) FROM time_entries t
            WHERE (t.employee_id = employees.id OR (t.employee_id IS NULL AND employees.user_id IS NOT NULL AND t.user_id = employees.user_id))
              AND (t.started_at AT TIME ZONE 'America/Lima')::date BETWEEN ?::date AND ?::date
              AND {$extra})";

        $billable = $hours("t.status = 'APPROVED' AND t.billable");
        $nonBillable = $hours("t.status = 'APPROVED' AND NOT t.billable");
        $pending = $hours("t.status = 'SUBMITTED'");

        $utilization = "CASE WHEN {$available} > 0 THEN ROUND(100.0 * {$billable} / ({$available}), 1) ELSE NULL END";
        $utilizationBindings = [...$availableBindings, ...$range, ...$availableBindings];

        $query = Employee::query()
            ->select('employees.id', 'employees.position', 'employees.weekly_hours', 'employees.user_id')
            ->selectRaw("{$person} AS person_name")
            ->selectRaw("{$available} AS available_hours", $availableBindings)
            ->selectRaw("{$billable} AS billable_hours", $range)
            ->selectRaw("{$nonBillable} AS non_billable_hours", $range)
            ->selectRaw("{$pending} AS pending_hours", $range)
            ->selectRaw("{$utilization} AS utilization", $utilizationBindings)
            // Quien cesó antes del periodo no tiene nada que mostrar; quien cesó dentro, sí.
            ->where(fn ($q) => $q->whereNull('employees.termination_date')->orWhere('employees.termination_date', '>=', $period['from']))
            ->where(fn ($q) => $q->whereNull('employees.hire_date')->orWhere('employees.hire_date', '<=', $period['to']));

        // Una persona lista personas, pero los datos son horas: el mismo alcance que el listado
        // de horas, para que nadie vea la carga de quien no le corresponde.
        AccessScope::applyByUserColumn($query, 'time_entries', 'employees.user_id', 'employees.branch_id');

        return [
            'query' => $query,
            // Sin 'date': el rango no filtra a la persona, entra en el cálculo de sus horas.
            'filters' => [
                'person' => ColumnFilters::text($person),
                'position' => ColumnFilters::text('employees.position'),
            ],
            'sorts' => [
                'person' => $person,
                'position' => 'employees.position',
                'available' => 'available_hours',
                'billable' => 'billable_hours',
                'utilization' => 'utilization',
            ],
            // De menos a más utilización: arriba queda quien está desocupado, que es lo accionable.
            'default' => fn ($q) => $q->orderByRaw('utilization ASC NULLS LAST'),
            'tiebreak' => 'employees.id',
            'row' => fn (Employee $e) => [
                'id' => $e->id,
                'person' => $e->person_name,
                'position' => $e->position,
                'weekly_hours' => (float) $e->weekly_hours,
                'available_hours' => (float) $e->available_hours,
                'billable_hours' => (float) $e->billable_hours,
                'non_billable_hours' => (float) $e->non_billable_hours,
                'pending_hours' => (float) $e->pending_hours,
                'utilization' => $e->utilization === null ? null : (float) $e->utilization,
            ],
        ];
    }

    /**
     * Utilización del equipo, horas facturables y horas sin aprobar del periodo, contra el periodo
     * anterior. La utilización del equipo se calcula sobre los totales y no como promedio de los
     * porcentajes de cada persona: así una persona a media jornada no pesa igual que una completa.
     */
    private function kpisUtilizacion($base, array $period): array
    {
        $totals = function (string $from, string $to) {
            $employed = "GREATEST(0, (LEAST(COALESCE(employees.termination_date, ?::date), ?::date)
                - GREATEST(COALESCE(employees.hire_date, ?::date), ?::date)) + 1)";
            $leave = "(SELECT COALESCE(SUM(GREATEST(0, (LEAST(l.date_to, ?::date) - GREATEST(l.date_from, ?::date)) + 1)), 0)
                FROM hr_leave_requests l
                WHERE l.employee_id = employees.id AND l.status = 'APPROVED'
                  AND l.date_from <= ?::date AND l.date_to >= ?::date)";
            $hours = fn (string $extra) => "(SELECT COALESCE(SUM(t.hours), 0) FROM time_entries t
                WHERE (t.employee_id = employees.id OR (t.employee_id IS NULL AND employees.user_id IS NOT NULL AND t.user_id = employees.user_id))
                  AND (t.started_at AT TIME ZONE 'America/Lima')::date BETWEEN ?::date AND ?::date
                  AND {$extra})";

            $query = Employee::query()
                ->where(fn ($q) => $q->whereNull('employees.termination_date')->orWhere('employees.termination_date', '>=', $from))
                ->where(fn ($q) => $q->whereNull('employees.hire_date')->orWhere('employees.hire_date', '<=', $to));
            AccessScope::applyByUserColumn($query, 'time_entries', 'employees.user_id', 'employees.branch_id');

            $row = $query->toBase()->selectRaw(
                "COALESCE(SUM((employees.weekly_hours / 7.0) * GREATEST(0, {$employed} - {$leave})), 0) AS available,
                 COALESCE(SUM({$hours("t.status = 'APPROVED' AND t.billable")}), 0) AS billable,
                 COALESCE(SUM({$hours("t.status = 'SUBMITTED'")}), 0) AS pending",
                [$to, $to, $from, $from, $to, $from, $to, $from, $from, $to, $from, $to]
            )->first();

            $available = (float) ($row->available ?? 0);
            $billable = (float) ($row->billable ?? 0);

            return [
                $available > 0 ? round(100 * $billable / $available, 1) : null,
                round($billable, 1),
                round((float) ($row->pending ?? 0), 1),
            ];
        };

        [$rate, $billable, $pending] = $totals($period['from'], $period['to']);
        [$prevRate, $prevBillable] = $totals($period['prev_from'], $period['prev_to']);

        return [
            self::kpi('Utilización del equipo', $rate, 'percent', $prevRate, 'Horas facturables sobre horas disponibles'),
            self::kpi('Horas facturables', $billable, 'hours', $prevBillable, null, true),
            self::kpi('Horas sin aprobar', $pending, 'hours', null, 'Todavía pueden mover la utilización'),
        ];
    }

    // ------------------------------------------------------------------------------------------

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** Importe en soles: lo que está en dólares, con el tipo de cambio del documento o el vigente. */
    private function inPen(string $amount, string $currency, string $rate): string
    {
        $current = (float) (ExchangeRate::current('USD')?->sell ?? 0);

        return "CASE WHEN {$currency} = 'USD' THEN {$amount} * coalesce({$rate}, {$current}) ELSE {$amount} END";
    }
}
