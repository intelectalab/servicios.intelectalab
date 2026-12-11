<?php

namespace App\Console\Commands;

use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Avisos por fecha, una vez al día (de la lista de pendientes: «Avisos por fecha con una tarea
 * programada»). Cubre dos de los que faltaban:
 *
 * - **Contratos por vencer**: un contrato activo cuyo fin se acerca. Es también el aviso de
 *   renovación: se renueva antes de que termine, no después.
 * - **Actividades del CRM**: una actividad con fecha, sin completar, que vence hoy o ya venció.
 *   Avisa a quien la tiene a su cargo.
 *
 * Los otros de esa lista ya tenían su tarea: el SLA en riesgo o vencido es `sla:watch`, la
 * cobranza es `collections:run`, y las cotizaciones vencidas, `quotations:expire`. El arqueo con
 * diferencia no es un aviso por fecha: avisa al registrarse, en su propio controlador.
 *
 * Falta el vencimiento de garantías, y no se hizo a propósito: `warranty_policies` guarda la
 * duración en días pero el sistema no guarda en ningún lado desde cuándo corre la garantía de un
 * servicio entregado. Decidir cuál es esa fecha (cierre de la orden de trabajo, emisión del
 * comprobante, conformidad del cliente) es una decisión de negocio, no algo que esta tarea pueda
 * suponer.
 *
 * No repite un aviso: antes de mandarlo comprueba en `notifications` si ya salió ese mismo evento
 * para ese mismo registro, así que correrla dos veces el mismo día no molesta a nadie.
 *
 *   php artisan reminders:run                todas las empresas
 *   php artisan reminders:run --days=15      avisa con 15 días de anticipación
 *   php artisan reminders:run --tenant=EMP-1 una sola empresa
 */
class RunDateReminders extends Command
{
    protected $signature = 'reminders:run {--tenant= : Código de una empresa} {--days=30 : Días de anticipación para los contratos}';

    protected $description = 'Avisa los contratos por vencer y las actividades del CRM pendientes de su fecha';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $tenants = DB::table('tenants')->where('status', 'ACTIVE')
            ->when($this->option('tenant'), fn ($q) => $q->where('code', $this->option('tenant')))
            ->orderBy('created_at')->get(['id', 'code']);

        $totals = ['contratos' => 0, 'actividades' => 0];

        foreach ($tenants as $tenant) {
            try {
                // Todo esto está bajo RLS, y Notifier lee la empresa de la petición: se ponen las dos.
                DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);
                request()->attributes->set('tenant_id', (string) $tenant->id);

                $contracts = $this->contracts((string) $tenant->id, $days);
                $activities = $this->activities((string) $tenant->id);

                $totals['contratos'] += $contracts;
                $totals['actividades'] += $activities;

                if ($contracts || $activities) {
                    $this->line("{$tenant->code}: {$contracts} contrato(s) por vencer · {$activities} actividad(es) pendiente(s)");
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        request()->attributes->remove('tenant_id');

        $this->info("Avisos: {$totals['contratos']} de contratos, {$totals['actividades']} de actividades.");

        return self::SUCCESS;
    }

    /** Contratos activos cuyo fin cae dentro de la ventana. Avisa a quien gestiona contratos. */
    private function contracts(string $tenantId, int $days): int
    {
        $rows = DB::table('contracts as c')
            ->leftJoin('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->leftJoin('parties as p', 'p.id', '=', 'cu.party_id')
            ->leftJoin('organizations as o', 'o.party_id', '=', 'p.id')
            ->leftJoin('persons as pe', 'pe.party_id', '=', 'p.id')
            ->where('c.tenant_id', $tenantId)
            ->where('c.status', 'ACTIVE')
            ->whereNotNull('c.end_date')
            ->whereBetween('c.end_date', [now()->toDateString(), now()->addDays($days)->toDateString()])
            ->orderBy('c.end_date')
            ->get(['c.id', 'c.contract_number', 'c.end_date', 'o.legal_name', 'pe.given_names', 'pe.family_name']);

        $sent = 0;
        foreach ($rows as $contract) {
            $link = "/contracts/{$contract->id}";
            if ($this->alreadySent($tenantId, 'contract.expiring', $link)) {
                continue;
            }

            $customer = $contract->legal_name ?: trim(($contract->given_names ?? '').' '.($contract->family_name ?? ''));
            $remaining = (int) now()->startOfDay()->diffInDays($contract->end_date, false);
            $when = match (true) {
                $remaining <= 0 => 'vence hoy',
                $remaining === 1 => 'vence mañana',
                default => "vence en {$remaining} días",
            };

            Notifier::send(
                'contract.expiring',
                'Contrato por vencer',
                trim("{$contract->contract_number} · ".($customer !== '' ? "{$customer} · " : '')."{$when} ({$contract->end_date})"),
                $link,
                Notifier::withPermission('contracts.manage'),
            );
            $sent++;
        }

        return $sent;
    }

    /** Actividades con fecha, sin completar, que vencen hoy o ya vencieron. Avisa a su responsable. */
    private function activities(string $tenantId): int
    {
        $rows = DB::table('crm_activities')
            ->where('tenant_id', $tenantId)
            ->whereNull('completed_at')
            ->whereNotNull('due_at')
            ->whereNotNull('owner_user_id')
            ->where('due_at', '<=', now()->endOfDay())
            ->orderBy('due_at')
            ->get(['id', 'subject', 'activity_type', 'due_at', 'owner_user_id', 'lead_id', 'opportunity_id']);

        $sent = 0;
        foreach ($rows as $activity) {
            // La actividad se abre desde el lead o la oportunidad a la que pertenece.
            $link = $activity->lead_id
                ? "/crm/leads/{$activity->lead_id}"
                : ($activity->opportunity_id ? "/crm/opportunities/{$activity->opportunity_id}" : '/crm/activities');

            // El mismo aviso para la misma actividad no se repite: la clave es la actividad.
            if ($this->alreadySent($tenantId, 'activity.due', $link, $activity->subject)) {
                continue;
            }

            $overdue = $activity->due_at < now();

            Notifier::send(
                'activity.due',
                $overdue ? 'Actividad vencida' : 'Actividad para hoy',
                trim("{$activity->activity_type} · {$activity->subject}"),
                $link,
                [$activity->owner_user_id],
            );
            $sent++;
        }

        return $sent;
    }

    /**
     * ¿Ya salió este aviso? Se reconoce por el evento y el enlace, que apuntan al mismo registro.
     * Para las actividades el enlace es del lead, así que además se compara el asunto.
     */
    private function alreadySent(string $tenantId, string $event, string $link, ?string $subjectContains = null): bool
    {
        return DB::table('notifications')
            ->where('tenant_id', $tenantId)
            ->where('event', $event)
            ->where('link', $link)
            ->when($subjectContains !== null, fn ($q) => $q->where('body', 'like', '%'.$subjectContains.'%'))
            ->exists();
    }
}
