<?php

namespace App\Modules\Support\Support;

use App\Modules\Support\Models\SupportTicket;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * SLA vigente de un ticket por prioridad (D-34, RN-SUP-07), en este orden:
 *   1. regla del contrato y el servicio,
 *   2. regla del contrato (cualquier servicio),
 *   3. regla del servicio (cualquier contrato),
 *   4. política de la empresa, con el factor Premium si el contrato es Premium.
 * Una regla pactada ya es el tiempo del contrato: el factor Premium no se le aplica.
 */
class SlaResolver
{
    public const SOURCES = [
        'CONTRACT_SERVICE' => 'Regla del contrato y el servicio', 'CONTRACT' => 'Regla del contrato',
        'SERVICE' => 'Regla del servicio', 'TENANT' => 'Política de la empresa',
    ];

    /**
     * @return array{source: string, source_label: string, rule_id: ?string, response_minutes: int, resolution_minutes: int,
     *     calendar_mode: string, factor: float, penalty_pct: float, penalty_cap_pct: float}
     */
    public static function resolve(string $tenantId, ?string $contractId, ?string $serviceId, string $priority): array
    {
        $rules = DB::table('support_sla_rules')->where('tenant_id', $tenantId)->where('active', true)->where('priority', $priority)
            ->where(fn ($q) => $q
                ->when($contractId && $serviceId, fn ($w) => $w->orWhere(fn ($x) => $x->where('contract_id', $contractId)->where('service_id', $serviceId)))
                ->when($contractId, fn ($w) => $w->orWhere(fn ($x) => $x->where('contract_id', $contractId)->whereNull('service_id')))
                ->when($serviceId, fn ($w) => $w->orWhere(fn ($x) => $x->whereNull('contract_id')->where('service_id', $serviceId)))
                ->orWhereRaw('false'))
            ->get();
        $rule = $rules->first(fn ($r) => $r->contract_id && $r->service_id)
            ?? $rules->first(fn ($r) => $r->contract_id && ! $r->service_id)
            ?? $rules->first(fn ($r) => ! $r->contract_id && $r->service_id);

        if ($rule) {
            $source = $rule->contract_id && $rule->service_id ? 'CONTRACT_SERVICE' : ($rule->contract_id ? 'CONTRACT' : 'SERVICE');

            return [
                'source' => $source, 'source_label' => self::SOURCES[$source], 'rule_id' => $rule->id,
                'response_minutes' => (int) $rule->response_minutes, 'resolution_minutes' => (int) $rule->resolution_minutes,
                'calendar_mode' => $rule->calendar_mode, 'factor' => 1.0,
                'penalty_pct' => (float) $rule->penalty_pct, 'penalty_cap_pct' => (float) $rule->penalty_cap_pct,
            ];
        }

        $policy = SlaCalendar::policies($tenantId)[$priority];
        $level = $contractId ? DB::table('contracts')->where('id', $contractId)->value('sla_level') : null;
        $factor = SlaCalendar::for($tenantId)->factorFor($level);

        return [
            'source' => 'TENANT', 'source_label' => self::SOURCES['TENANT'], 'rule_id' => null,
            'response_minutes' => max(1, (int) round($policy->response_minutes * $factor)),
            'resolution_minutes' => max(1, (int) round($policy->resolution_minutes * $factor)),
            'calendar_mode' => $policy->calendar_mode, 'factor' => $factor, 'penalty_pct' => 0.0, 'penalty_cap_pct' => 0.0,
        ];
    }

    /**
     * Revisa los tickets abiertos de una empresa: avisa una sola vez cuando el SLA entra en riesgo
     * (75 % del plazo) y cuando vence. Una pausa (esperando al cliente) no avisa. Debe llamarse con
     * el contexto de la empresa ya fijado.
     *
     * @return array{risk: int, breached: int}
     */
    public static function watch(string $tenantId): array
    {
        $counts = ['risk' => 0, 'breached' => 0];
        $tickets = SupportTicket::ignoringAccessScope()->where('support_tickets.tenant_id', $tenantId)
            ->whereNull('support_tickets.resolved_at')->whereNotNull('support_tickets.resolution_due_at')
            ->where(fn ($q) => $q->whereNull('sla_risk_notified_at')->orWhereNull('sla_breached_notified_at'))
            ->select('support_tickets.*')->selectRaw(SupportTicket::SLA_SQL.' AS sla_state')
            ->get();

        foreach ($tickets as $ticket) {
            $state = $ticket->sla_state;
            if ($state === 'breached' && ! $ticket->sla_breached_notified_at) {
                $column = 'sla_breached_notified_at';
                [$event, $title] = ['ticket.sla_breached', 'SLA vencido'];
            } elseif ($state === 'risk' && ! $ticket->sla_risk_notified_at) {
                $column = 'sla_risk_notified_at';
                [$event, $title] = ['ticket.sla_at_risk', 'SLA en riesgo'];
            } else {
                continue;
            }
            // Se marca primero: dos revisiones a la vez no avisan dos veces.
            $marked = DB::table('support_tickets')->where('id', $ticket->id)->whereNull($column)
                ->update([$column => now(), ...($column === 'sla_breached_notified_at' && ! $ticket->sla_risk_notified_at ? ['sla_risk_notified_at' => now()] : [])]);
            if (! $marked) {
                continue;
            }
            Notifier::send($event, $title, "{$ticket->ticket_number} · {$ticket->priority} · {$ticket->subject}", "/tickets/{$ticket->id}",
                [$ticket->assigned_user_id, ...Notifier::withPermission('tickets.approve', $ticket)]);
            $counts[$state === 'breached' ? 'breached' : 'risk']++;
        }

        return $counts;
    }
}
