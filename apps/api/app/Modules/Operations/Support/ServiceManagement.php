<?php

namespace App\Modules\Operations\Support;

use App\Modules\Finance\Models\BillableEvent;
use App\Modules\Finance\Support\Billing;
use App\Modules\Operations\Models\Project;
use App\Modules\Purchasing\Support\Purchasing;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gestión de servicios sobre el proyecto (kit v1.4/v1.5, D-30 a D-33): fases e hitos, equipo,
 * especialistas externos, bitácora técnica, solicitudes de cambio, informes y rentabilidad.
 * Aquí viven las reglas que comparten la ficha del proyecto, el portal del cliente y las
 * aprobaciones de horas y costos.
 */
class ServiceManagement
{
    public const MILESTONE_STATES = [
        'PENDING' => 'Pendiente', 'IN_PROGRESS' => 'En curso', 'AWAITING_CLIENT' => 'Por aprobar (cliente)',
        'COMPLETED' => 'Completado', 'REJECTED' => 'Observado por el cliente', 'CANCELLED' => 'Cancelado',
    ];

    public const PHASE_STATES = ['PENDING' => 'Pendiente', 'IN_PROGRESS' => 'En curso', 'DONE' => 'Terminada'];

    public const ASSIGNMENT_STATES = ['PROPOSED' => 'Propuesta', 'ACTIVE' => 'Activa', 'COMPLETED' => 'Completada', 'CANCELLED' => 'Cancelada'];

    public const CHANGE_STATES = [
        'DRAFT' => 'Borrador', 'SUBMITTED' => 'En evaluación', 'APPROVED' => 'Aprobada', 'REJECTED' => 'Rechazada', 'APPLIED' => 'Aplicada',
    ];

    public const REPORT_STATES = ['DRAFT' => 'Borrador', 'SENT' => 'Enviado'];

    public const LOG_CATEGORIES = [
        'BUG_FIX' => 'Corrección de error', 'ARCHITECTURE' => 'Arquitectura', 'FEATURE' => 'Funcionalidad', 'CONFIG' => 'Configuración',
        'PERFORMANCE' => 'Rendimiento', 'SECURITY' => 'Seguridad', 'INTEGRATION' => 'Integración', 'DOCUMENTATION' => 'Documentación', 'OTHER' => 'Otro',
    ];

    /** Desde este porcentaje de horas o de presupuesto consumido, el proyecto avisa (HU-OPS-PROFIT). */
    public const ALERT_PCT = 80;

    /** Una orden de compra paga a un especialista desde que está aprobada. */
    public const PAYABLE_PO_STATES = ['APPROVED', 'PARTIALLY_RECEIVED', 'RECEIVED', 'CLOSED'];

    /** Lo que cuesta un especialista: el subtotal de su orden de compra, desde que se activa. */
    public const EXTERNAL_COST_SQL = "SELECT COALESCE(sum(po.subtotal), 0) FROM project_external_assignments ea
        JOIN purchase_orders po ON po.id = ea.purchase_order_id
        WHERE ea.project_id = projects.id AND ea.status IN ('ACTIVE', 'COMPLETED')";

    /** Moneda del proyecto: la de su contrato. */
    public static function currency(Project $project): string
    {
        $currency = $project->contract_id ? DB::table('contracts')->where('id', $project->contract_id)->value('currency') : null;

        return in_array($currency, ['PEN', 'USD'], true) ? $currency : 'PEN';
    }

    // ------------------------------------------------------------------ Ficha

    /** Todo lo de gestión de servicios que muestra la ficha del proyecto. */
    public static function payload(Project $project, array $metrics): array
    {
        $milestones = self::milestones($project->id);

        return [
            'currency' => self::currency($project),
            'phases' => self::phases($project->id, $milestones),
            'milestones' => $milestones,
            'members' => self::members($project),
            'external' => self::external($project->id),
            'logs' => self::logs($project->id),
            'change_requests' => self::changeRequests($project->id),
            'reports' => self::reports($project->id),
            'profitability' => self::profitability($project, $metrics),
        ];
    }

    public static function milestones(string $projectId, bool $forPortal = false): array
    {
        return DB::table('project_milestones as m')
            ->leftJoin('portal_users as pu', 'pu.id', '=', 'm.decided_by_portal_user_id')
            ->leftJoin('users as du', 'du.id', '=', 'pu.user_id')
            ->leftJoin('billable_events as be', 'be.id', '=', 'm.billable_event_id')
            ->where('m.project_id', $projectId)
            ->orderBy('m.position')->orderBy('m.created_at')
            ->get(['m.*', 'du.name as decided_by_name', 'be.status as event_status'])
            ->map(fn ($m) => array_filter([
                'id' => $m->id,
                'phase_id' => $m->phase_id,
                'position' => (int) $m->position,
                'name' => $m->name,
                'description' => $m->description,
                'due_date' => $m->due_date,
                'hours_estimated' => $m->hours_estimated !== null ? (float) $m->hours_estimated : null,
                'client_approval_required' => (bool) $m->client_approval_required,
                'billing_amount' => $m->billing_amount !== null ? (float) $m->billing_amount : null,
                'status' => $m->status,
                'status_label' => self::MILESTONE_STATES[$m->status],
                'submitted_at' => $m->submitted_at,
                'decided_by' => $m->decided_by_name,
                'decided_at' => $m->decided_at,
                'decision_note' => $m->decision_note,
                'completed_on' => $m->completed_on,
                'cancel_reason' => $forPortal ? null : $m->cancel_reason,
                'billable_event_id' => $forPortal ? null : $m->billable_event_id,
                'event_status' => $forPortal ? null : $m->event_status,
                'overdue' => $m->due_date && $m->due_date < LocalTime::today()->toDateString() && ! in_array($m->status, ['COMPLETED', 'CANCELLED'], true),
            ], fn ($value) => $value !== null))
            ->values()->all();
    }

    /** Una fase está terminada con todos sus hitos cerrados, en curso si alguno empezó y pendiente si no. */
    public static function phases(string $projectId, array $milestones): array
    {
        return DB::table('project_phases')->where('project_id', $projectId)->orderBy('position')->orderBy('created_at')->get()
            ->map(function ($phase) use ($milestones) {
                $own = array_values(array_filter($milestones, fn ($m) => ($m['phase_id'] ?? null) === $phase->id));
                $live = array_filter($own, fn ($m) => $m['status'] !== 'CANCELLED');
                $closed = array_filter($live, fn ($m) => $m['status'] === 'COMPLETED');
                $status = $live && count($closed) === count($live) ? 'DONE'
                    : (array_filter($live, fn ($m) => $m['status'] !== 'PENDING') ? 'IN_PROGRESS' : 'PENDING');

                return [
                    'id' => $phase->id, 'position' => (int) $phase->position, 'name' => $phase->name,
                    'starts_on' => $phase->starts_on, 'ends_on' => $phase->ends_on,
                    'status' => $status, 'status_label' => self::PHASE_STATES[$status],
                    'milestones' => count($live), 'completed' => count($closed),
                ];
            })->values()->all();
    }

    /** Equipo interno: papel, horas asignadas, horas aprobadas en el proyecto y su costo por hora. */
    public static function members(Project $project): array
    {
        $worked = DB::table('time_entries')->where('project_id', $project->id)->where('status', 'APPROVED')
            ->groupBy('user_id')->selectRaw('user_id, sum(hours) AS worked')->pluck('worked', 'user_id');

        return DB::table('project_members as pm')
            ->join('users as u', 'u.id', '=', 'pm.user_id')
            ->leftJoin('tenant_users as tu', fn ($j) => $j->on('tu.user_id', '=', 'pm.user_id')->where('tu.tenant_id', '=', $project->tenant_id))
            ->where('pm.project_id', $project->id)
            ->orderBy('u.name')
            ->get(['pm.id', 'pm.user_id', 'pm.role', 'pm.hours_allocated', 'u.name', 'tu.hourly_cost', 'tu.status as access'])
            ->map(fn ($m) => [
                'id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->name, 'role' => $m->role,
                'hours_allocated' => $m->hours_allocated !== null ? (float) $m->hours_allocated : null,
                'hours_worked' => round((float) ($worked[$m->user_id] ?? 0), 2),
                'hourly_cost' => (float) $m->hourly_cost,
                'active' => $m->access === 'ACTIVE',
                'is_manager' => $m->user_id === $project->manager_user_id,
            ])->values()->all();
    }

    public static function external(string $projectId): array
    {
        return DB::table('project_external_assignments as ea')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'ea.purchase_order_id')
            ->leftJoin('project_phases as ph', 'ph.id', '=', 'ea.phase_id')
            ->where('ea.project_id', $projectId)
            ->orderBy('ea.created_at')
            ->get(['ea.*', DB::raw(Purchasing::supplierName('ea').' as supplier_name'), 'po.order_number', 'po.status as po_status',
                'po.subtotal as po_subtotal', 'po.currency as po_currency', 'ph.name as phase_name'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'supplier' => ['id' => $a->supplier_id, 'name' => $a->supplier_name],
                'phase' => $a->phase_id ? ['id' => $a->phase_id, 'name' => $a->phase_name] : null,
                'scope' => $a->scope,
                'rate_type' => $a->rate_type,
                'rate_amount' => (float) $a->rate_amount,
                'currency' => $a->currency,
                'hours_estimated' => $a->hours_estimated !== null ? (float) $a->hours_estimated : null,
                'hours_actual' => $a->hours_actual !== null ? (float) $a->hours_actual : null,
                'estimated_amount' => self::estimatedAmount($a),
                // Lo real es lo que se compró: el subtotal de su orden de compra.
                'actual_amount' => in_array($a->status, ['ACTIVE', 'COMPLETED'], true) && $a->po_subtotal !== null ? (float) $a->po_subtotal : null,
                'purchase_order' => $a->purchase_order_id ? [
                    'id' => $a->purchase_order_id, 'number' => $a->order_number, 'status' => $a->po_status,
                    'subtotal' => (float) $a->po_subtotal, 'currency' => $a->po_currency,
                ] : null,
                'status' => $a->status,
                'status_label' => self::ASSIGNMENT_STATES[$a->status],
                'cancel_reason' => $a->cancel_reason,
                'activated_at' => $a->activated_at,
                'completed_at' => $a->completed_at,
            ])->values()->all();
    }

    public static function estimatedAmount(object $assignment): float
    {
        return round($assignment->rate_type === 'HOURLY'
            ? (float) $assignment->rate_amount * (float) $assignment->hours_estimated
            : (float) $assignment->rate_amount, 2);
    }

    public static function logs(string $projectId): array
    {
        return DB::table('project_technical_logs as l')
            ->join('users as u', 'u.id', '=', 'l.author_user_id')
            ->leftJoin('project_milestones as m', 'm.id', '=', 'l.milestone_id')
            ->where('l.project_id', $projectId)
            ->orderByDesc('l.log_date')->orderByDesc('l.created_at')
            ->get(['l.*', 'u.name as author_name', 'm.name as milestone_name', DB::raw(Purchasing::supplierName('l').' as supplier_name')])
            ->map(fn ($l) => [
                'id' => $l->id, 'log_date' => $l->log_date, 'category' => $l->category, 'category_label' => self::LOG_CATEGORIES[$l->category],
                'title' => $l->title, 'description' => $l->description, 'root_cause' => $l->root_cause, 'solution' => $l->solution,
                'minutes' => $l->minutes !== null ? (int) $l->minutes : null,
                'budget_impact' => $l->budget_impact !== null ? (float) $l->budget_impact : null,
                'schedule_impact_days' => $l->schedule_impact_days !== null ? (int) $l->schedule_impact_days : null,
                'author' => $l->author_name,
                'milestone' => $l->milestone_id ? ['id' => $l->milestone_id, 'name' => $l->milestone_name] : null,
                'specialist' => $l->supplier_id ? ['id' => $l->supplier_id, 'name' => $l->supplier_name] : null,
                'created_at' => $l->created_at,
            ])->values()->all();
    }

    public static function changeRequests(string $projectId): array
    {
        return DB::table('project_change_requests as c')
            ->join('users as cu', 'cu.id', '=', 'c.created_by')
            ->leftJoin('users as du', 'du.id', '=', 'c.decided_by')
            ->leftJoin('users as au', 'au.id', '=', 'c.applied_by')
            ->leftJoin('documents as d', 'd.id', '=', 'c.document_id')
            ->where('c.project_id', $projectId)
            ->orderByDesc('c.created_at')->orderByDesc('c.code')
            ->get(['c.*', 'cu.name as creator', 'du.name as decider', 'au.name as applier', 'd.title as document_title'])
            ->map(fn ($c) => [
                'id' => $c->id, 'code' => $c->code, 'title' => $c->title, 'description' => $c->description,
                'origin' => $c->origin, 'requested_by_name' => $c->requested_by_name,
                'impact_hours' => (float) $c->impact_hours, 'impact_amount' => (float) $c->impact_amount, 'currency' => $c->currency,
                'status' => $c->status, 'status_label' => self::CHANGE_STATES[$c->status],
                'created_by' => ['id' => $c->created_by, 'name' => $c->creator],
                'created_at' => $c->created_at, 'submitted_at' => $c->submitted_at,
                'decided_by' => $c->decider, 'decided_at' => $c->decided_at, 'decision_note' => $c->decision_note,
                'applied_by' => $c->applier, 'applied_at' => $c->applied_at,
                'document' => $c->document_id ? ['id' => $c->document_id, 'title' => $c->document_title] : null,
            ])->values()->all();
    }

    public static function reports(string $projectId): array
    {
        return DB::table('project_reports as r')
            ->leftJoin('users as su', 'su.id', '=', 'r.sent_by')
            ->leftJoin('users as cu', 'cu.id', '=', 'r.created_by')
            ->where('r.project_id', $projectId)
            ->orderByDesc('r.period_end')->orderByDesc('r.created_at')->orderByDesc('r.code')
            ->get(['r.*', 'su.name as sender', 'cu.name as creator'])
            ->map(fn ($r) => self::reportRow($r))->values()->all();
    }

    public static function reportRow(object $r, bool $forPortal = false): array
    {
        return array_filter([
            'id' => $r->id, 'code' => $r->code, 'period_start' => $r->period_start, 'period_end' => $r->period_end,
            'summary' => $r->summary, 'snapshot' => json_decode((string) $r->snapshot, true) ?: [],
            'status' => $r->status, 'status_label' => self::REPORT_STATES[$r->status],
            'document_id' => $r->document_id,
            'sent_at' => $r->sent_at,
            'sent_by' => $forPortal ? null : ($r->sender ?? null),
            'sent_to' => $forPortal ? null : $r->sent_to,
            'created_by' => $forPortal ? null : ($r->creator ?? null),
            'created_at' => $r->created_at,
        ], fn ($value) => $value !== null);
    }

    // ------------------------------------------------------------------ Rentabilidad

    /**
     * RN-OPS-14: rentabilidad = facturado − (horas aprobadas × costo hora + costos aprobados +
     * especialistas externos). Se calcula al pedirla, no se guarda. Lo facturado son los eventos
     * de los hitos del proyecto (sin IGV), emitidos o por facturar.
     */
    public static function profitability(Project $project, array $metrics): array
    {
        $events = DB::table('billable_events')->where('source_type', 'CONTRACT_MILESTONE')->where('status', '<>', 'CANCELLED')
            ->whereIn('source_id', fn ($q) => $q->select('id')->from('project_milestones')->where('project_id', $project->id))
            ->selectRaw("COALESCE(sum(base) FILTER (WHERE status = 'INVOICED'), 0) AS invoiced, COALESCE(sum(base) FILTER (WHERE status = 'PENDING'), 0) AS pending")
            ->first();
        $invoiced = round((float) $events->invoiced, 2);
        $pending = round((float) $events->pending, 2);
        $billed = round($invoiced + $pending, 2);
        $cost = (float) $metrics['cost'];
        $revenue = (float) $project->budget_revenue;
        $budgetHours = (float) $project->budget_hours;
        $budgetCost = (float) $project->budget_cost;
        $hoursPct = $budgetHours > 0 ? (int) round($metrics['hours'] / $budgetHours * 100) : null;
        $budgetPct = $budgetCost > 0 ? (int) round($cost / $budgetCost * 100) : null;
        $billingMilestones = (int) DB::table('project_milestones')->where('project_id', $project->id)
            ->whereNotNull('billing_amount')->where('status', '<>', 'CANCELLED')->count();

        return [
            'revenue' => $revenue,
            'billed' => $billed,
            'invoiced' => $invoiced,
            'pending_billing' => $pending,
            'billing_milestones' => $billingMilestones,
            'labor_cost' => (float) $metrics['labor_cost'],
            'other_cost' => (float) $metrics['other_cost'],
            'external_cost' => (float) $metrics['external_cost'],
            'cost' => $cost,
            'profit' => round($billed - $cost, 2),
            'profit_pct' => $billed > 0 ? (int) round(($billed - $cost) / $billed * 100) : null,
            'expected_margin' => round($revenue - $cost, 2),
            'hours_pct' => $hoursPct,
            'budget_pct' => $budgetPct,
            'alert_pct' => self::ALERT_PCT,
            'hours_alert' => $hoursPct !== null && $hoursPct >= self::ALERT_PCT,
            'budget_alert' => $budgetPct !== null && $budgetPct >= self::ALERT_PCT,
        ];
    }

    /**
     * Revisa el consumo del proyecto y avisa una vez al llegar al 80 % de las horas o del
     * presupuesto. Si vuelve a bajar (una solicitud de cambio amplió el presupuesto), el aviso se
     * rearma. Se llama al aprobar horas o costos, al activar un especialista y al aplicar un cambio.
     */
    public static function checkAlerts(string $projectId): void
    {
        $project = Project::ignoringAccessScope()->select('projects.*')
            ->selectSub(self::laborSql(), 'labor')
            ->selectSub("SELECT COALESCE(sum(c.amount), 0) FROM cost_entries c WHERE c.project_id = projects.id AND c.status = 'APPROVED'", 'other')
            ->selectSub(self::EXTERNAL_COST_SQL, 'external')
            ->selectSub("SELECT COALESCE(sum(h.hours), 0) FROM time_entries h WHERE h.project_id = projects.id AND h.status = 'APPROVED'", 'hours')
            ->find($projectId);
        if (! $project || ! in_array($project->status, Project::OPEN, true)) {
            return;
        }

        $hoursPct = (float) $project->budget_hours > 0 ? (float) $project->hours / (float) $project->budget_hours * 100 : 0;
        $cost = (float) $project->labor + (float) $project->other + (float) $project->external;
        $budgetPct = (float) $project->budget_cost > 0 ? $cost / (float) $project->budget_cost * 100 : 0;

        $alerts = [];
        $changes = [];
        foreach (['hours' => [$hoursPct, 'alert_hours_at', 'de las horas presupuestadas'], 'budget' => [$budgetPct, 'alert_budget_at', 'del costo presupuestado']] as [$pct, $column, $text]) {
            if ($pct >= self::ALERT_PCT && ! $project->{$column}) {
                $changes[$column] = now();
                $alerts[] = (int) round($pct).' % '.$text;
            } elseif ($pct < self::ALERT_PCT && $project->{$column}) {
                $changes[$column] = null;
            }
        }
        if ($changes) {
            DB::table('projects')->where('id', $project->id)->update($changes);
        }
        if ($alerts) {
            Notifier::send('project.consumption_alert', 'Proyecto cerca de su presupuesto',
                "{$project->code} · {$project->name}: ".implode(' y ', $alerts).'.',
                "/projects/{$project->id}",
                [$project->manager_user_id, ...Notifier::withPermission('projects.approve', $project)]);
        }
    }

    public static function laborSql(): string
    {
        return "SELECT COALESCE(sum(h.hours * h.hourly_cost), 0) FROM time_entries h WHERE h.project_id = projects.id AND h.status = 'APPROVED'";
    }

    // ------------------------------------------------------------------ Hitos

    /**
     * Al completarse un hito con monto a facturar deja su evento facturable (uno por hito:
     * RN-FIN-01). Debe llamarse dentro de la transacción que completa el hito.
     */
    public static function billMilestone(object $milestone, Project $project, string $userId): ?string
    {
        if ($milestone->billing_amount === null || (float) $milestone->billing_amount <= 0) {
            return null;
        }
        $existing = BillableEvent::ignoringAccessScope()->where('source_type', 'CONTRACT_MILESTONE')->where('source_id', $milestone->id)->value('id');
        if ($existing) {
            return $existing;
        }

        $base = round((float) $milestone->billing_amount, 2);
        $event = BillableEvent::create([
            'tenant_id' => $project->tenant_id,
            'source_type' => 'CONTRACT_MILESTONE',
            'source_id' => $milestone->id,
            'customer_id' => $project->customer_id,
            'contract_id' => $project->contract_id,
            'description' => Str::limit("{$project->code} · Hito: {$milestone->name}", 500, ''),
            'base' => $base,
            'amount' => Billing::withTax($base),
            'currency' => self::currency($project),
            'status' => 'PENDING',
            'idempotency_key' => "milestone:{$milestone->id}",
            'owner_user_id' => Billing::sellerOf($project->contract_id),
            'created_by' => $userId,
            'branch_id' => $project->branch_id,
        ]);

        AuditLogger::log(
            tenantId: $project->tenant_id,
            userId: $userId,
            action: 'billable_event.create',
            entityType: 'BillableEvent',
            entityId: $event->id,
            metadata: ['to' => 'PENDING', 'source' => 'CONTRACT_MILESTONE', 'amount' => (float) $event->amount, 'note' => "{$project->code} · {$milestone->name}"],
        );

        return $event->id;
    }

    // ------------------------------------------------------------------ Informes

    /** Foto del periodo para el informe al cliente: sin costos internos ni notas. */
    public static function snapshot(Project $project, string $from, string $to, array $metrics): array
    {
        $milestones = self::milestones($project->id, true);
        $hoursPeriod = (float) DB::table('time_entries')->where('project_id', $project->id)->where('status', 'APPROVED')
            ->whereRaw('(started_at AT TIME ZONE ?)::date BETWEEN ? AND ?', [LocalTime::ZONE, $from, $to])->sum('hours');

        return [
            'project' => ['code' => $project->code, 'name' => $project->name, 'status' => Project::STATES[$project->status] ?? $project->status],
            'progress' => $metrics['progress'],
            'hours' => ['period' => round($hoursPeriod, 2), 'total' => $metrics['hours'], 'budget' => (float) $project->budget_hours],
            'milestones' => array_map(fn ($m) => [
                'name' => $m['name'], 'status' => $m['status_label'], 'due_date' => $m['due_date'] ?? null, 'completed_on' => $m['completed_on'] ?? null,
            ], $milestones),
            'milestones_completed_in_period' => count(array_filter($milestones, fn ($m) => isset($m['completed_on']) && $m['completed_on'] >= $from && $m['completed_on'] <= $to)),
            'deliverables' => DB::table('deliverables')->where('project_id', $project->id)->whereIn('status', ['APPROVED', 'DELIVERED'])
                ->orderBy('created_at')->get(['name', 'status', 'delivered_at'])
                ->map(fn ($d) => ['name' => $d->name, 'status' => $d->status === 'DELIVERED' ? 'Entregado' : 'Aprobado', 'delivered_at' => $d->delivered_at ? substr($d->delivered_at, 0, 10) : null])->all(),
            'changes' => DB::table('project_change_requests')->where('project_id', $project->id)->where('status', 'APPLIED')
                ->whereRaw('(applied_at AT TIME ZONE ?)::date BETWEEN ? AND ?', [LocalTime::ZONE, $from, $to])
                ->get(['code', 'title', 'impact_hours'])->map(fn ($c) => ['code' => $c->code, 'title' => $c->title, 'impact_hours' => (float) $c->impact_hours])->all(),
            'technical_work' => DB::table('project_technical_logs')->where('project_id', $project->id)->whereBetween('log_date', [$from, $to])
                ->groupBy('category')->orderBy('category')->get([DB::raw('category'), DB::raw('count(*) as total')])
                ->map(fn ($l) => ['category' => self::LOG_CATEGORIES[$l->category], 'total' => (int) $l->total])->all(),
        ];
    }
}
