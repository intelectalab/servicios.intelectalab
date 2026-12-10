<?php

namespace App\Services\Assistant;

use App\Http\Controllers\DashboardController;
use App\Http\Middleware\CheckPermission;
use App\Modules\Finance\Http\Controllers\ReceivableController;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Inventory\Support\Inventory;
use App\Modules\Operations\Models\Project;
use App\Modules\Operations\Models\WorkOrder;
use App\Modules\Purchasing\Models\Payable;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Services\Models\Contract;
use App\Modules\Services\Models\Quotation;
use App\Modules\Support\Models\SupportTicket;
use App\Services\LocalTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las consultas del asistente en una empresa. Todas son de solo lectura y usan los modelos con
 * alcance (Propios, Equipo, Sede, Toda la empresa) y la sesión de la persona: devuelven lo mismo
 * que vería en la pantalla del módulo. Cada una exige su permiso y su módulo en el plan.
 */
final class TenantIntents
{
    /** Cuántas filas trae una lista; el resto, en el módulo. */
    public const LIMIT = 8;

    private const QUOTATION_STATES = ['DRAFT' => 'Borrador', 'SUBMITTED' => 'Enviada', 'APPROVED' => 'Aprobada', 'REJECTED' => 'Rechazada', 'EXPIRED' => 'Vencida', 'CANCELLED' => 'Cancelada'];

    private const PRIORITIES = ['HIGH' => 'Alta', 'NORMAL' => 'Media', 'MEDIUM' => 'Media', 'LOW' => 'Baja', 'CRITICAL' => 'Crítica', 'URGENT' => 'Urgente'];

    private const BILLED = ['ISSUED', 'CORRECTED', 'PAID', 'PARTIALLY_PAID', 'OVERDUE'];

    private string $tenantId;

    private string $userId;

    /** @var string[] */
    private array $codes;

    /** @var array<string, bool> */
    private array $modules = [];

    private ?float $rate = null;

    public function __construct(private readonly Request $request)
    {
        $this->tenantId = (string) $request->attributes->get('tenant_id');
        $this->userId = (string) $request->user()->id;
        $this->codes = $request->user()->permissionCodes();
    }

    /** @return AssistantIntent[] */
    public function all(): array
    {
        return [
            new AssistantIntent('pending', 'Mis pendientes', ['pendiente', 'pendientes', 'por hacer', 'requiere atencion', 'tengo que hacer', 'que me falta', 'mis tareas', 'por revisar', 'atrasado'],
                ['¿Qué tengo pendiente?'], null, fn () => $this->pending(), href: '/dashboard'),
            new AssistantIntent('due_week', 'Vencimientos de la semana', ['vence', 'vencen', 'vencimiento', 'vencimientos', 'esta semana', 'proximos dias', 'por vencer'],
                ['¿Qué vence esta semana?'], $this->lock('receivables.view', 'payables.view', 'contracts.view', 'quotations.view', 'work_orders.view'), fn () => $this->dueWeek()),

            new AssistantIntent('quotations_to_approve', 'Cotizaciones por aprobar', ['cotizaciones por aprobar', 'aprobar cotizaciones', 'cotizacion por aprobar', 'cotizaciones', 'cotizacion', '~aprobar', '~aprobacion', '~esperan', '~pendientes'],
                ['¿Qué cotizaciones esperan mi aprobación?'], $this->lock('quotations.approve'), fn () => $this->quotationsToApprove(), href: '/quotations'),
            new AssistantIntent('quotations_of_customer', 'Cotizaciones de un cliente', ['cotizaciones de', 'cotizaciones del cliente', 'cotizaciones', 'cotizacion', 'presupuestos'],
                ['Cotizaciones de Minera Prueba'], $this->lock('quotations.view'), fn (array $p) => $this->quotationsOf($p['name']), needs: 'name', href: '/quotations'),
            new AssistantIntent('quotation_status', 'Estado de una cotización', ['como va la cotizacion', 'estado de la cotizacion'],
                ['¿Cómo va la COT-2026-0005?'], $this->lock('quotations.view'), fn (array $p) => $this->quotation($p['code']), codePrefix: 'COT', needs: 'code'),
            new AssistantIntent('contracts_expiring', 'Contratos por vencer', ['contratos por vencer', 'contratos que vencen', 'contratos vencen', 'renovar contratos', 'contratos', 'contrato', '~vencen', '~vencer'],
                ['¿Qué contratos vencen este mes?'], $this->lock('contracts.view'), fn () => $this->contractsExpiring(), href: '/contracts'),
            new AssistantIntent('contract_status', 'Estado de un contrato', ['estado del contrato'],
                ['¿Cómo va el CTR-2026-0005?'], $this->lock('contracts.view'), fn (array $p) => $this->contract($p['code']), codePrefix: 'CTR', needs: 'code'),

            new AssistantIntent('my_work_orders', 'Mis órdenes de hoy', ['mis ordenes', 'ordenes de hoy', 'mi agenda de hoy', 'que tengo hoy', 'asignadas a mi', 'mis ot', 'mis trabajos', 'hoy'],
                ['¿Qué órdenes tengo hoy?'], $this->lock('work_orders.view'), fn () => $this->myWorkOrders(), href: '/work-orders'),
            new AssistantIntent('work_orders_attention', 'Órdenes bloqueadas o sin técnico', ['ordenes bloqueadas', 'sin tecnico', 'sin asignar', 'bloqueadas', 'ordenes de trabajo', 'ordenes', '~ot'],
                ['¿Hay órdenes bloqueadas o sin técnico?'], $this->lock('work_orders.view'), fn () => $this->workOrdersAttention(), href: '/work-orders'),
            new AssistantIntent('work_order_status', 'Estado de una orden de trabajo', ['como va la orden', 'estado de la orden'],
                ['¿Cómo va la OT-2026-0004?'], $this->lock('work_orders.view'), fn (array $p) => $this->workOrder($p['code']), codePrefix: 'OT', needs: 'code'),
            new AssistantIntent('projects_late', 'Proyectos atrasados', ['proyectos atrasados', 'proyectos retrasados', 'proyectos vencidos', 'como van los proyectos', 'proyectos', 'proyecto'],
                ['¿Qué proyectos están atrasados?'], $this->lock('projects.view'), fn () => $this->projectsLate(), href: '/projects'),
            new AssistantIntent('project_status', 'Estado de un proyecto', ['estado del proyecto'],
                ['¿Cómo va el PRY-2026-0001?'], $this->lock('projects.view'), fn (array $p) => $this->project($p['code']), codePrefix: 'PRY', needs: 'code'),

            new AssistantIntent('tickets_sla', 'Tickets con el SLA vencido o en riesgo', ['sla vencido', 'sla', 'tickets vencidos', 'tickets en riesgo', 'tickets', 'ticket', 'incidencias', 'reclamos'],
                ['¿Qué tickets tienen el SLA vencido?'], $this->lock('tickets.view'), fn () => $this->ticketsSla(), href: '/tickets'),
            new AssistantIntent('ticket_status', 'Estado de un ticket', ['como va el ticket', 'estado del ticket'],
                ['¿Cómo va el TKT-2026-0014?'], $this->lock('tickets.view'), fn (array $p) => $this->ticket($p['code']), codePrefix: 'TKT', needs: 'code'),

            new AssistantIntent('receivables_overdue', 'Cuentas por cobrar vencidas', ['cuentas vencidas', 'cuentas por cobrar', 'cobranza', 'por cobrar', 'deudas', 'morosos', 'vencidas', '~deuda'],
                ['¿Cuánto tenemos vencido por cobrar?'], $this->lock('receivables.view'), fn () => $this->receivablesOverdue(), href: '/receivables'),
            new AssistantIntent('customer_balance', 'Saldo de un cliente', ['cuanto me debe', 'cuanto debe', 'nos debe', 'me debe', 'saldo de', 'deuda de', 'saldo del cliente', 'estado de cuenta'],
                ['¿Cuánto me debe Minera Prueba?'], $this->lock('receivables.view'), fn (array $p) => $this->customerBalance($p['name']), needs: 'name', href: '/receivables'),
            new AssistantIntent('billing_month', 'Facturación del mes', ['facturacion del mes', 'cuanto facturamos', 'cuanto vendimos', 'ventas del mes', 'facturado', 'facturacion', 'ventas'],
                ['¿Cuánto facturamos este mes?'], $this->lock('billing.view'), fn () => $this->billingMonth(), href: '/invoices'),
            new AssistantIntent('sunat_rejected', 'Comprobantes rechazados por SUNAT', ['rechazados por sunat', 'rechazados', 'sunat', 'comprobantes rechazados', 'facturas rechazadas'],
                ['¿Hay comprobantes rechazados por SUNAT?'], $this->lock('billing.view'), fn () => $this->sunatRejected(), href: '/invoices'),

            new AssistantIntent('purchases_to_approve', 'Órdenes de compra por aprobar', ['ordenes de compra', 'compras por aprobar', 'orden de compra', 'compras', '~aprobar', '~aprobacion', '~esperan', '~pendientes'],
                ['¿Qué órdenes de compra esperan aprobación?'], $this->lock('purchases.approve'), fn () => $this->purchasesToApprove(), href: '/purchase-orders'),
            new AssistantIntent('inventory_low', 'Artículos bajo el mínimo', ['stock bajo', 'bajo el minimo', 'stock minimo', 'falta stock', 'reponer', 'inventario', 'stock', 'articulos'],
                ['¿Qué artículos están bajo el mínimo?'], $this->lock('inventory.view'), fn () => $this->inventoryLow(), href: '/inventory/stock?status=LOW'),

            new AssistantIntent('party_lookup', 'Datos de un cliente o proveedor', ['datos de', 'busca a', 'buscar a', 'quien es', 'telefono de', 'ruc de', 'contacto de', 'informacion de'],
                ['Datos de Minera Prueba'], $this->lock('core.view'), fn (array $p) => $this->partyLookup($p['name']), needs: 'name', href: '/actors'),
        ];
    }

    // ------------------------------------------------------------------ Respuestas

    private function pending(): array
    {
        $items = collect(app(DashboardController::class)->attentionFor($this->request))
            ->map(fn (array $item) => self::item("{$item['count']} {$item['text']}", null, null, $item['tone'], $item['href']))->all();

        return self::card('Tus pendientes', $items ? 'Lo mismo que «Requiere atención» en tu panel.' : 'No tienes pendientes por ahora.', $items, '/dashboard', 'Ir al panel');
    }

    private function dueWeek(): array
    {
        $today = LocalTime::today();
        $from = $today->toDateString();
        $to = $today->copy()->addDays(7)->toDateString();
        $items = [];

        if ($this->on('receivables.view')) {
            $row = Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->whereBetween('due_date', [$from, $to])->toBase()
                ->selectRaw('count(*) AS n, coalesce(sum('.$this->inPen('receivables.balance_amount', 'receivables.currency').'), 0) AS total')->first();
            if ($row->n > 0) {
                $items[] = self::item("{$row->n} cuentas por cobrar", 'Saldo que vence', self::money((float) $row->total), 'info', '/receivables');
            }
        }
        if ($this->on('payables.view')) {
            $row = Payable::query()->whereIn('payables.status', Payable::OPEN)->whereBetween('due_date', [$from, $to])->toBase()
                ->selectRaw('count(*) AS n, coalesce(sum('.$this->inPen('payables.balance_amount', 'payables.currency').'), 0) AS total')->first();
            if ($row->n > 0) {
                $items[] = self::item("{$row->n} cuentas por pagar", 'Saldo que vence', self::money((float) $row->total), 'warning', '/payables');
            }
        }
        if ($this->on('contracts.view')) {
            $n = Contract::query()->where('contracts.status', 'ACTIVE')->whereBetween('end_date', [$from, $to])->count();
            if ($n > 0) {
                $items[] = self::item("{$n} contratos terminan", null, null, 'warning', '/contracts');
            }
        }
        if ($this->on('quotations.view')) {
            $n = Quotation::query()->where('quotations.status', 'SUBMITTED')->whereBetween('valid_until', [$from, $to])->count();
            if ($n > 0) {
                $items[] = self::item("{$n} cotizaciones enviadas dejan de ser válidas", null, null, 'info', '/quotations');
            }
        }
        if ($this->on('work_orders.view')) {
            $n = WorkOrder::query()->whereIn('work_orders.status', WorkOrder::OPEN)
                ->whereRaw("(scheduled_start AT TIME ZONE 'America/Lima')::date BETWEEN ? AND ?", [$from, $to])->count();
            if ($n > 0) {
                $items[] = self::item("{$n} órdenes de trabajo programadas", null, null, 'info', '/work-orders');
            }
        }

        $range = 'Del '.self::date($from).' al '.self::date($to).'.';

        return self::card('Lo que vence esta semana', $items ? $range : "{$range} No vence nada de lo que puedes ver.", $items);
    }

    private function quotationsToApprove(): array
    {
        $query = Quotation::query()->where('quotations.status', 'SUBMITTED')->where('quotations.created_by', '<>', $this->userId);
        $total = (clone $query)->count();
        $rows = $query->orderBy('valid_until')->limit(self::LIMIT)->get(['id', 'quotation_number', 'customer_id', 'total', 'currency', 'valid_until']);
        $names = $this->partyNames('customers', $rows->pluck('customer_id')->all());

        return self::card('Cotizaciones por aprobar', $total ? self::count($total, 'cotización espera', 'cotizaciones esperan').' tu aprobación.' : 'No hay cotizaciones esperando tu aprobación.',
            $rows->map(fn ($q) => self::item($q->quotation_number, ($names[$q->customer_id] ?? '—').($q->valid_until ? ' · válida hasta '.self::date($q->valid_until) : ''),
                self::money((float) $q->total, $q->currency), 'info', "/quotations/{$q->id}"))->all(),
            $total > self::LIMIT ? '/quotations' : null, 'Ver todas');
    }

    private function quotationsOf(?string $name): array
    {
        if (! $name) {
            return self::ask('¿De qué cliente?', 'Escribe su nombre, por ejemplo: «cotizaciones de Minera Prueba».');
        }
        $customers = $this->customersNamed($name);
        if (! $customers) {
            return self::card('Cotizaciones', "No encontré un cliente que coincida con «{$name}».");
        }
        $rows = Quotation::query()->whereIn('customer_id', array_keys($customers))->orderByDesc('created_at')->limit(self::LIMIT)
            ->get(['id', 'quotation_number', 'customer_id', 'status', 'total', 'currency', 'created_at']);

        return self::card('Cotizaciones de '.implode(', ', array_slice(array_values($customers), 0, 2)),
            $rows->isEmpty() ? 'No tiene cotizaciones que puedas ver.' : 'Las más recientes.',
            $rows->map(fn ($q) => self::item($q->quotation_number, (self::QUOTATION_STATES[$q->status] ?? $q->status).' · '.self::date($q->created_at),
                self::money((float) $q->total, $q->currency), $q->status === 'APPROVED' ? 'success' : ($q->status === 'SUBMITTED' ? 'info' : null), "/quotations/{$q->id}"))->all(),
            '/quotations', 'Ver cotizaciones');
    }

    private function quotation(?string $code): array
    {
        $q = $code ? Quotation::query()->where('quotation_number', $code)->orderByDesc('version')->first() : null;
        if (! $q) {
            return self::notFound('la cotización', $code);
        }
        $customer = $this->partyNames('customers', [$q->customer_id])[$q->customer_id] ?? '—';

        return self::card("Cotización {$q->quotation_number}", null, [
            self::item('Estado', null, self::QUOTATION_STATES[$q->status] ?? $q->status, $q->status === 'APPROVED' ? 'success' : null),
            self::item('Cliente', null, $customer),
            self::item('Total', null, self::money((float) $q->total, $q->currency)),
            self::item('Válida hasta', null, $q->valid_until ? self::date($q->valid_until) : '—'),
            self::item('Versión', null, (string) $q->version),
        ], "/quotations/{$q->id}", 'Abrir la cotización');
    }

    private function contractsExpiring(): array
    {
        $today = LocalTime::today();
        $query = Contract::query()->where('contracts.status', 'ACTIVE')->whereBetween('end_date', [$today->toDateString(), $today->copy()->addDays(30)->toDateString()]);
        $total = (clone $query)->count();
        $rows = $query->orderBy('end_date')->limit(self::LIMIT)->get(['id', 'contract_number', 'customer_id', 'end_date', 'total_value', 'currency']);
        $names = $this->partyNames('customers', $rows->pluck('customer_id')->all());

        return self::card('Contratos por vencer (30 días)', $total ? self::count($total, 'contrato vigente termina', 'contratos vigentes terminan').' en los próximos 30 días.' : 'Ningún contrato vigente termina en los próximos 30 días.',
            $rows->map(fn ($c) => self::item($c->contract_number, ($names[$c->customer_id] ?? '—').' · termina el '.self::date($c->end_date),
                $c->total_value !== null ? self::money((float) $c->total_value, $c->currency) : null, 'warning', "/contracts/{$c->id}"))->all(),
            $total > self::LIMIT ? '/contracts' : null, 'Ver todos');
    }

    private function contract(?string $code): array
    {
        $c = $code ? Contract::query()->where('contract_number', $code)->first() : null;
        if (! $c) {
            return self::notFound('el contrato', $code);
        }
        $states = ['DRAFT' => 'Borrador', 'ACTIVE' => 'Vigente', 'SUSPENDED' => 'Suspendido', 'TERMINATED' => 'Terminado'];

        return self::card("Contrato {$c->contract_number}", null, [
            self::item('Estado', null, $states[$c->status] ?? $c->status, $c->status === 'ACTIVE' ? 'success' : null),
            self::item('Cliente', null, $this->partyNames('customers', [$c->customer_id])[$c->customer_id] ?? '—'),
            self::item('Vigencia', null, self::date($c->start_date).' – '.($c->end_date ? self::date($c->end_date) : 'sin fin')),
            self::item('Valor', null, $c->total_value !== null ? self::money((float) $c->total_value, $c->currency) : '—'),
        ], "/contracts/{$c->id}", 'Abrir el contrato');
    }

    private function myWorkOrders(): array
    {
        $today = LocalTime::today()->toDateString();
        $rows = WorkOrder::query()->where('assigned_user_id', $this->userId)->whereIn('work_orders.status', WorkOrder::OPEN)
            ->where(fn ($q) => $q->where('work_orders.status', 'IN_PROGRESS')->orWhereRaw("(scheduled_start AT TIME ZONE 'America/Lima')::date <= ?", [$today]))
            ->orderByRaw('scheduled_start NULLS LAST')->limit(self::LIMIT)->get(['id', 'code', 'title', 'status', 'scheduled_start', 'location']);

        return self::card('Tus órdenes de hoy', $rows->isEmpty() ? 'No tienes órdenes para hoy.' : 'Las de hoy, las atrasadas y las que tienes en curso.',
            $rows->map(fn ($o) => self::item("{$o->code} · {$o->title}", trim((WorkOrder::STATES[$o->status] ?? $o->status)
                .($o->scheduled_start ? ' · '.self::dateTime($o->scheduled_start) : '').($o->location ? " · {$o->location}" : '')),
                null, $o->status === 'BLOCKED' ? 'danger' : ($o->status === 'IN_PROGRESS' ? 'info' : null), "/work-orders/{$o->id}"))->all(),
            '/work-orders', 'Ver mis órdenes');
    }

    private function workOrdersAttention(): array
    {
        $blocked = WorkOrder::query()->where('work_orders.status', 'BLOCKED')->orderBy('updated_at')->limit(self::LIMIT)->get(['id', 'code', 'title', 'blocked_reason']);
        $unassigned = WorkOrder::query()->where('work_orders.status', 'PLANNED')->whereNull('assigned_user_id')->orderByRaw('scheduled_start NULLS LAST')
            ->limit(self::LIMIT)->get(['id', 'code', 'title', 'scheduled_start']);
        $items = [
            ...$blocked->map(fn ($o) => self::item("{$o->code} · {$o->title}", 'Bloqueada'.($o->blocked_reason ? ": {$o->blocked_reason}" : ''), null, 'danger', "/work-orders/{$o->id}")),
            ...$unassigned->map(fn ($o) => self::item("{$o->code} · {$o->title}", 'Sin técnico'.($o->scheduled_start ? ' · '.self::dateTime($o->scheduled_start) : ''), null, 'warning', "/work-orders/{$o->id}")),
        ];

        return self::card('Órdenes bloqueadas o sin técnico', $items
            ? self::count($blocked->count(), 'bloqueada', 'bloqueadas').' y '.self::count($unassigned->count(), 'sin técnico', 'sin técnico').'.'
            : 'No hay órdenes bloqueadas ni sin técnico.', array_slice($items, 0, self::LIMIT), '/work-orders', 'Ver órdenes de trabajo');
    }

    private function workOrder(?string $code): array
    {
        $o = $code ? WorkOrder::query()->where('code', $code)->first() : null;
        if (! $o) {
            return self::notFound('la orden de trabajo', $code);
        }
        $tech = $o->assigned_user_id ? DB::table('users')->where('id', $o->assigned_user_id)->value('name') : null;

        return self::card("Orden {$o->code}", $o->title, array_values(array_filter([
            self::item('Estado', $o->status === 'BLOCKED' ? $o->blocked_reason : null, WorkOrder::STATES[$o->status] ?? $o->status,
                $o->status === 'BLOCKED' ? 'danger' : ($o->status === 'COMPLETED' ? 'success' : null)),
            self::item('Cliente', null, $o->customer_id ? ($this->partyNames('customers', [$o->customer_id])[$o->customer_id] ?? '—') : '—'),
            self::item('Técnico', null, $tech ?? 'Sin asignar', $tech ? null : 'warning'),
            self::item('Programada', null, $o->scheduled_start ? self::dateTime($o->scheduled_start) : 'Sin fecha'),
            $o->checklist_name ? self::item('Checklist', $o->checklist_name, WorkOrder::CHECKLIST_STATES[$o->checklist_status] ?? $o->checklist_status) : null,
        ])), "/work-orders/{$o->id}", 'Abrir la orden');
    }

    private function projectsLate(): array
    {
        $today = LocalTime::today();
        $query = Project::query()->whereIn('projects.status', Project::OPEN)->whereNotNull('end_date')->where('end_date', '<', $today->toDateString());
        $total = (clone $query)->count();
        $open = Project::query()->whereIn('projects.status', ['PLANNED', 'IN_PROGRESS'])->count();
        $rows = $query->orderBy('end_date')->limit(self::LIMIT)->get(['id', 'code', 'name', 'status', 'end_date']);

        return self::card('Proyectos atrasados', ($total ? self::count($total, 'proyecto pasó', 'proyectos pasaron').' su fecha de fin' : 'Ningún proyecto pasó su fecha de fin').'. '
            .self::count($open, 'proyecto en curso o planificado', 'proyectos en curso o planificados').'.',
            $rows->map(fn ($p) => self::item("{$p->code} · {$p->name}", (Project::STATES[$p->status] ?? $p->status).' · debía terminar el '.self::date($p->end_date),
                self::count((int) Carbon::parse($p->end_date)->diffInDays($today), 'día', 'días'), 'danger', "/projects/{$p->id}"))->all(),
            '/projects', 'Ver proyectos');
    }

    private function project(?string $code): array
    {
        $p = $code ? Project::query()->where('code', $code)->first() : null;
        if (! $p) {
            return self::notFound('el proyecto', $code);
        }
        $tasks = DB::table('tasks')->where('project_id', $p->id)->selectRaw("count(*) AS total, count(*) FILTER (WHERE status = 'DONE') AS done")->first();
        $late = $p->end_date && in_array($p->status, Project::OPEN, true) && $p->end_date < LocalTime::today()->toDateString();

        return self::card("Proyecto {$p->code}", $p->name, [
            self::item('Estado', null, Project::STATES[$p->status] ?? $p->status, $late ? 'danger' : null),
            self::item('Fechas', $late ? 'Pasó su fecha de fin' : null, ($p->start_date ? self::date($p->start_date) : '—').' – '.($p->end_date ? self::date($p->end_date) : '—'), $late ? 'danger' : null),
            self::item('Tareas', null, $tasks && $tasks->total ? "{$tasks->done} de {$tasks->total} terminadas" : 'Sin tareas'),
            self::item('Responsable', null, $p->manager_user_id ? (DB::table('users')->where('id', $p->manager_user_id)->value('name') ?? '—') : '—'),
        ], "/projects/{$p->id}", 'Abrir el proyecto');
    }

    private function ticketsSla(): array
    {
        $sla = '('.SupportTicket::SLA_SQL.')';
        $query = SupportTicket::query()->whereIn('support_tickets.status', SupportTicket::UNRESOLVED)->whereRaw("{$sla} IN ('breached', 'risk')");
        $counts = (clone $query)->toBase()->selectRaw("{$sla} AS sla, count(*) AS n")->groupByRaw($sla)->pluck('n', 'sla');
        $rows = $query->select('support_tickets.id', 'ticket_number', 'subject', 'priority')->selectRaw("{$sla} AS sla")
            ->orderByRaw("{$sla} = 'breached' DESC")->orderBy('resolution_due_at')->limit(self::LIMIT)->get();
        $breached = (int) ($counts['breached'] ?? 0);
        $risk = (int) ($counts['risk'] ?? 0);

        return self::card('Tickets con el SLA vencido o en riesgo', $breached + $risk
            ? self::count($breached, 'ticket con el SLA vencido', 'tickets con el SLA vencido').' y '.self::count($risk, 'en riesgo', 'en riesgo').'.'
            : 'Ningún ticket abierto tiene el SLA vencido ni en riesgo.',
            $rows->map(fn ($t) => self::item("{$t->ticket_number} · {$t->subject}", 'Prioridad '.mb_strtolower(self::PRIORITIES[$t->priority] ?? (string) $t->priority),
                SupportTicket::SLA_STATES[$t->sla] ?? $t->sla, $t->sla === 'breached' ? 'danger' : 'warning', "/tickets/{$t->id}"))->all(),
            '/tickets', 'Ver tickets');
    }

    private function ticket(?string $code): array
    {
        $sla = '('.SupportTicket::SLA_SQL.')';
        $t = $code ? SupportTicket::query()->where('ticket_number', $code)->select('support_tickets.*')->selectRaw("{$sla} AS sla")->first() : null;
        if (! $t) {
            return self::notFound('el ticket', $code);
        }
        $agent = $t->assigned_user_id ? DB::table('users')->where('id', $t->assigned_user_id)->value('name') : null;

        return self::card("Ticket {$t->ticket_number}", $t->subject, [
            self::item('Estado', null, SupportTicket::STATES[$t->status] ?? $t->status, in_array($t->status, ['RESOLVED', 'CLOSED'], true) ? 'success' : null),
            self::item('SLA', null, SupportTicket::SLA_STATES[$t->sla] ?? $t->sla, match ($t->sla) {
                'breached' => 'danger', 'risk' => 'warning', 'met' => 'success', default => null
            }),
            self::item('Prioridad', null, self::PRIORITIES[$t->priority] ?? (string) $t->priority),
            self::item('Asignado a', null, $agent ?? 'Sin asignar', $agent ? null : 'warning'),
            self::item('Abierto', null, $t->opened_at ? self::dateTime($t->opened_at) : self::dateTime($t->created_at)),
        ], "/tickets/{$t->id}", 'Abrir el ticket');
    }

    private function receivablesOverdue(): array
    {
        $summary = app(ReceivableController::class)->summary()->getData(true);
        $days = Receivable::DAYS_OVERDUE;
        $rows = Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->whereRaw("{$days} > 0")
            ->leftJoin('invoices', 'invoices.id', '=', 'receivables.invoice_id')
            ->orderByRaw($this->inPen('receivables.balance_amount', 'receivables.currency').' DESC')->limit(5)
            ->get(['receivables.customer_id', 'receivables.balance_amount', 'receivables.currency', 'invoices.invoice_number'])->each(fn ($r) => $r->setAttribute('days', null));
        $daysById = Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->whereRaw("{$days} > 0")->toBase()
            ->selectRaw("receivables.customer_id, max({$days}) AS d")->groupBy('receivables.customer_id')->pluck('d', 'customer_id');
        $names = $this->partyNames('customers', $rows->pluck('customer_id')->all());
        $overdue = (float) $summary['overdue'];

        return self::card('Cuentas por cobrar vencidas', $overdue > 0
            ? self::money($overdue).' vencido de '.self::count((int) $summary['overdue_customers'], 'cliente', 'clientes').', de '.self::money((float) $summary['outstanding']).' por cobrar en total. Las mayores:'
            : 'No hay cuentas por cobrar vencidas. Por cobrar en total: '.self::money((float) $summary['outstanding']).'.',
            $rows->map(fn ($r) => self::item($names[$r->customer_id] ?? '—', trim(($r->invoice_number ? "{$r->invoice_number} · " : '').'hasta '.self::count((int) ($daysById[$r->customer_id] ?? 0), 'día', 'días').' de atraso'),
                self::money((float) $r->balance_amount, $r->currency), 'danger', '/receivables'))->all(),
            '/receivables', 'Ver cuentas por cobrar');
    }

    private function customerBalance(?string $name): array
    {
        if (! $name) {
            return self::ask('¿De qué cliente?', 'Escribe su nombre, por ejemplo: «¿cuánto me debe Minera Prueba?».');
        }
        $customers = $this->customersNamed($name);
        if (! $customers) {
            return self::card('Saldo del cliente', "No encontré un cliente que coincida con «{$name}».");
        }
        $days = Receivable::DAYS_OVERDUE;
        $pen = $this->inPen('receivables.balance_amount', 'receivables.currency');
        $items = [];
        foreach (array_slice($customers, 0, 3, true) as $id => $label) {
            $row = Receivable::query()->whereIn('receivables.status', Receivable::OPEN)->where('receivables.customer_id', $id)->toBase()
                ->selectRaw("count(*) AS n, coalesce(sum({$pen}), 0) AS total, coalesce(sum({$pen}) FILTER (WHERE {$days} > 0), 0) AS overdue")->first();
            $items[] = self::item($label, $row->n ? self::count((int) $row->n, 'documento pendiente', 'documentos pendientes').($row->overdue > 0 ? ' · vencido '.self::money((float) $row->overdue) : '') : 'Sin saldo pendiente',
                self::money((float) $row->total), $row->overdue > 0 ? 'danger' : ($row->n ? 'info' : 'success'), '/receivables');
        }

        return self::card('Saldo por cobrar', 'Lo que el cliente tiene pendiente con tu empresa (en soles).', $items, '/receivables', 'Ver cuentas por cobrar');
    }

    private function billingMonth(): array
    {
        [$previous, $current] = app(DashboardController::class)->billedMonths($this->request, 2);
        $count = Invoice::query()->whereIn('invoices.status', self::BILLED)->where('invoice_type', '<>', 'CREDIT_NOTE')
            ->where('issue_date', '>=', LocalTime::today()->startOfMonth()->toDateString())->count();
        $change = $previous['value'] > 0 ? round(($current['value'] - $previous['value']) / $previous['value'] * 100) : null;

        return self::card('Facturación del mes', 'En soles, con las notas de crédito restadas.', [
            self::item('Este mes', self::count($count, 'comprobante emitido', 'comprobantes emitidos'), self::money((float) $current['value']), 'info'),
            self::item('Mes anterior', null, self::money((float) $previous['value'])),
            ...($change !== null ? [self::item('Diferencia', null, ($change > 0 ? '+' : '').$change.' %', $change >= 0 ? 'success' : 'warning')] : []),
        ], '/invoices', 'Ver comprobantes');
    }

    private function sunatRejected(): array
    {
        $query = Invoice::query()->where('invoices.status', 'ISSUED')->where('fiscal_status', 'REJECTED');
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('issue_date')->limit(self::LIMIT)->get(['id', 'invoice_number', 'customer_name', 'total', 'currency', 'issue_date']);

        return self::card('Comprobantes rechazados por SUNAT', $total ? self::count($total, 'comprobante rechazado', 'comprobantes rechazados').': corrígelos y vuelve a enviarlos.' : 'No hay comprobantes rechazados por SUNAT.',
            $rows->map(fn ($i) => self::item($i->invoice_number, ($i->customer_name ?: '—').' · '.self::date($i->issue_date), self::money((float) $i->total, $i->currency), 'danger', "/invoices/{$i->id}"))->all(),
            $total > self::LIMIT ? '/invoices' : null, 'Ver todos');
    }

    private function purchasesToApprove(): array
    {
        $query = PurchaseOrder::query()->where('purchase_orders.status', 'SUBMITTED')->where('purchase_orders.created_by', '<>', $this->userId);
        $total = (clone $query)->count();
        $rows = $query->orderBy('needed_by')->limit(self::LIMIT)->get(['id', 'order_number', 'supplier_id', 'total', 'currency', 'needed_by']);
        $names = $this->partyNames('suppliers', $rows->pluck('supplier_id')->all());

        return self::card('Órdenes de compra por aprobar', $total ? self::count($total, 'orden de compra espera', 'órdenes de compra esperan').' tu aprobación.' : 'No hay órdenes de compra esperando tu aprobación.',
            $rows->map(fn ($o) => self::item($o->order_number, ($names[$o->supplier_id] ?? '—').($o->needed_by ? ' · para el '.self::date($o->needed_by) : ''),
                self::money((float) $o->total, $o->currency), 'info', "/purchase-orders/{$o->id}"))->all(),
            $total > self::LIMIT ? '/purchase-orders' : null, 'Ver todas');
    }

    private function inventoryLow(): array
    {
        $any = Inventory::anyWarehouse();
        $query = DB::table('inv_stock as s')->join('inv_items as i', 'i.id', '=', 's.item_id')->join('inv_warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('s.tenant_id', $this->tenantId)->whereRaw("s.warehouse_id {$any}")->where('w.kind', '<>', 'MOBILE')->where('w.active', true)
            ->where('i.active', true)->where('i.min_stock', '>', 0)->whereColumn('s.quantity', '<=', 'i.min_stock');
        $total = (clone $query)->count();
        $rows = $query->orderByRaw('s.quantity / nullif(i.min_stock, 0)')->limit(self::LIMIT)->get(['i.code', 'i.name', 'i.unit', 'w.name as warehouse', 's.quantity', 'i.min_stock']);

        return self::card('Artículos bajo el mínimo', $total ? self::count($total, 'artículo está', 'artículos están').' en su mínimo o por debajo.' : 'Ningún artículo está bajo su mínimo.',
            $rows->map(fn ($r) => self::item("{$r->code} · {$r->name}", $r->warehouse.' · mínimo '.self::qty($r->min_stock).($r->unit ? " {$r->unit}" : ''),
                self::qty($r->quantity).($r->unit ? " {$r->unit}" : ''), (float) $r->quantity <= 0 ? 'danger' : 'warning', '/inventory/stock?status=LOW'))->all(),
            '/inventory/stock?status=LOW', 'Ver el stock');
    }

    private function partyLookup(?string $name): array
    {
        if (! $name) {
            return self::ask('¿A quién busco?', 'Escribe el nombre, RUC o DNI, por ejemplo: «datos de Minera Prueba».');
        }
        $rows = $this->partiesNamed($name)->limit(5)->get(['parties.id', 'parties.party_type', 'persons.given_names', 'persons.family_name',
            'persons.document_number', 'organizations.legal_name', 'organizations.tax_identifier']);
        if ($rows->isEmpty()) {
            return self::card('Clientes y proveedores', "No encontré a nadie que coincida con «{$name}».");
        }
        $roles = DB::table('customers')->whereIn('party_id', $rows->pluck('id'))->pluck('party_id')->flip();
        $suppliers = DB::table('suppliers')->whereIn('party_id', $rows->pluck('id'))->pluck('party_id')->flip();
        // El contacto principal de cada uno (o el primero): teléfono y correo.
        $contacts = DB::table('contacts')->whereIn('party_id', $rows->pluck('id'))->whereIn('contact_type', ['PHONE', 'WHATSAPP', 'EMAIL'])
            ->orderByDesc('is_primary')->orderBy('created_at')->get(['party_id', 'contact_type', 'value'])
            ->groupBy('party_id')->map(fn ($list) => $list->unique(fn ($c) => $c->contact_type === 'EMAIL')->pluck('value')->all());

        return self::card('Clientes y proveedores', 'Lo que coincide con «'.$name.'».', $rows->map(function ($r) use ($roles, $suppliers, $contacts) {
            $isOrg = $r->party_type === 'ORGANIZATION';
            $label = $isOrg ? $r->legal_name : trim("{$r->given_names} {$r->family_name}");
            $role = implode(' y ', array_filter([isset($roles[$r->id]) ? 'Cliente' : null, isset($suppliers[$r->id]) ? 'Proveedor' : null])) ?: 'Contacto';
            $sub = implode(' · ', array_filter([$role, $isOrg ? ($r->tax_identifier ? "RUC {$r->tax_identifier}" : null) : ($r->document_number ? "DNI {$r->document_number}" : null), ...($contacts[$r->id] ?? [])]));

            return self::item($label ?: '—', $sub, null, null, "/actors/{$r->id}");
        })->all(), '/actors', 'Ver clientes y actores');
    }

    // ------------------------------------------------------------------ Apoyo

    /** null si alguno de los permisos está disponible; "plan" si lo tiene pero sin el módulo; si no, "role". */
    private function lock(string ...$permissions): ?string
    {
        $granted = array_values(array_filter($permissions, fn (string $p) => in_array($p, $this->codes, true)));
        if (! $granted) {
            return 'role';
        }
        foreach ($granted as $permission) {
            if ($this->on($permission)) {
                return null;
            }
        }

        return 'plan';
    }

    private function on(string $permission): bool
    {
        if (! in_array($permission, $this->codes, true)) {
            return false;
        }
        $prefix = strtok($permission, '.');

        return $this->modules[$prefix] ??= CheckPermission::moduleAvailable($this->tenantId, $permission);
    }

    private function inPen(string $amount, string $currency): string
    {
        $this->rate ??= (float) (ExchangeRate::current('USD')?->sell ?? 0);

        return "CASE WHEN {$currency} = 'USD' THEN {$amount} * {$this->rate} ELSE {$amount} END";
    }

    /** Nombre visible de clientes o proveedores por su id. @return array<string, string> */
    private function partyNames(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (! $ids) {
            return [];
        }

        return DB::table($table)->join('parties', 'parties.id', '=', "{$table}.party_id")
            ->leftJoin('persons', 'persons.party_id', '=', 'parties.id')->leftJoin('organizations', 'organizations.party_id', '=', 'parties.id')
            ->whereIn("{$table}.id", $ids)
            ->get(["{$table}.id", 'parties.party_type', 'persons.given_names', 'persons.family_name', 'organizations.legal_name'])
            ->mapWithKeys(fn ($r) => [$r->id => $r->party_type === 'ORGANIZATION' ? (string) $r->legal_name : trim("{$r->given_names} {$r->family_name}")])->all();
    }

    /** Partes (personas u organizaciones) cuyo nombre, RUC o DNI tiene todas las palabras buscadas, sin importar tildes. */
    private function partiesNamed(string $name)
    {
        $haystack = "translate(lower(concat_ws(' ', persons.given_names, persons.family_name, persons.document_number, organizations.legal_name, organizations.trade_name, organizations.tax_identifier)), 'áéíóúüñ', 'aeiouun')";
        $query = DB::table('parties')->leftJoin('persons', 'persons.party_id', '=', 'parties.id')->leftJoin('organizations', 'organizations.party_id', '=', 'parties.id');
        foreach (array_slice(explode(' ', RuleEngine::normalize($name)), 0, 5) as $word) {
            if ($word !== '') {
                $query->whereRaw("{$haystack} LIKE ?", ['%'.addcslashes($word, '%_\\').'%']);
            }
        }

        return $query->orderBy('parties.created_at', 'desc');
    }

    /** Clientes que coinciden con el nombre. @return array<string, string> id => nombre */
    private function customersNamed(string $name): array
    {
        $parties = $this->partiesNamed($name)->limit(20)->pluck('parties.id');
        $ids = DB::table('customers')->whereIn('party_id', $parties)->limit(5)->pluck('id')->all();

        return $this->partyNames('customers', $ids);
    }

    public static function card(string $title, ?string $text, array $items = [], ?string $href = null, ?string $hrefLabel = null): array
    {
        return ['title' => $title, 'text' => $text, 'items' => array_values($items), 'href' => $href, 'href_label' => $href ? ($hrefLabel ?? 'Ver en el módulo') : null];
    }

    public static function item(string $label, ?string $sub = null, ?string $value = null, ?string $tone = null, ?string $href = null): array
    {
        return compact('label', 'sub', 'value', 'tone', 'href');
    }

    /** Falta un dato para responder: se pide sin consultar nada. */
    public static function ask(string $title, string $text): array
    {
        return [...self::card($title, $text), 'needs_input' => true];
    }

    private static function notFound(string $what, ?string $code): array
    {
        return self::card('No encontrado', $code ? "No encontré {$what} {$code} entre los registros que puedes ver." : "Escribe el código de {$what}.");
    }

    public static function money(float $amount, ?string $currency = 'PEN'): string
    {
        return ($currency === 'USD' ? 'US$ ' : 'S/ ').number_format($amount, 2);
    }

    public static function count(int $n, string $one, string $many): string
    {
        return $n.' '.($n === 1 ? $one : $many);
    }

    private static function qty(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
    }

    public static function date(mixed $value): string
    {
        return Carbon::parse($value)->format('d/m/Y');
    }

    private static function dateTime(mixed $value): string
    {
        return Carbon::parse($value)->setTimezone('America/Lima')->format('d/m/Y H:i');
    }
}
