<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * SLA por contrato y por servicio (RN-SUP-07): orden de las reglas, una activa por contrato,
 * servicio y prioridad, avisos de riesgo y vencimiento una sola vez y cumplimiento con penalidad.
 */
class SlaRulesTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const AGENT = ['tickets.view', 'tickets.create', 'tickets.manage', 'tickets.approve', 'tickets.export', 'contracts.view', 'sla.view', 'sla.manage'];

    private function ticket(string $customerId, array $data = []): string
    {
        return $this->postJson('/api/v1/tickets', [
            'customer_id' => $customerId, 'channel' => 'PHONE', 'category' => 'INCIDENT', 'subject' => 'Servidor caído', 'description' => 'No responde.', ...$data,
        ])->assertCreated()->json('id');
    }

    private function triage(string $id, string $priority = 'P2'): array
    {
        return $this->postJson("/api/v1/tickets/{$id}/triage", ['priority' => $priority, 'category' => 'INCIDENT'])->assertOk()->json();
    }

    public function test_contract_and_service_rules_win_over_the_company_policy(): void
    {
        $this->makeTenant(['SOPORTE', 'CONTRATOS']);
        $agent = $this->makeUser('Soporte', self::AGENT);
        $viewer = $this->makeUser('Gerencia', ['tickets.view', 'sla.view']);
        $this->as($agent);
        [$contractId, $customerId] = $this->makeContract();
        $serviceId = $this->makeService('Soporte de servidores');
        $otherService = $this->makeService('Redes');

        // Sin reglas: la política de la empresa.
        $first = $this->triage($this->ticket($customerId, ['contract_id' => $contractId]));
        $this->assertEquals(['TENANT', 120], [$first['policy']['source'], $first['policy']['applied_response_minutes']]);

        // Reglas: del contrato, del contrato y servicio, y solo del servicio.
        $this->postJson('/api/v1/sla-rules', ['priority' => 'P2', 'response_minutes' => 30, 'resolution_minutes' => 60, 'calendar_mode' => '24X7'])
            ->assertStatus(422)->assertJsonValidationErrors('contract_id');
        $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'priority' => 'P2', 'response_minutes' => 60, 'resolution_minutes' => 30, 'calendar_mode' => '24X7'])
            ->assertStatus(422)->assertJsonValidationErrors('resolution_minutes');
        $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'priority' => 'P2', 'response_minutes' => 30, 'resolution_minutes' => 60, 'calendar_mode' => '24X7', 'penalty_pct' => 5, 'penalty_cap_pct' => 8])
            ->assertCreated();
        $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'priority' => 'P2', 'response_minutes' => 10, 'resolution_minutes' => 20, 'calendar_mode' => '24X7'])
            ->assertStatus(422)->assertJsonValidationErrors('priority');
        $rules = $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'service_id' => $serviceId, 'priority' => 'P2', 'response_minutes' => 45, 'resolution_minutes' => 90, 'calendar_mode' => '24X7'])
            ->assertCreated()->json('rules');
        $this->postJson('/api/v1/sla-rules', ['service_id' => $otherService, 'priority' => 'P2', 'response_minutes' => 20, 'resolution_minutes' => 240, 'calendar_mode' => 'BUSINESS'])->assertCreated();
        // La base tampoco deja dos activas iguales.
        $duplicate = collect($rules)->firstWhere('service', null);
        $this->assertDatabaseRejects(fn () => DB::table('support_sla_rules')->insert([
            'tenant_id' => $this->tenantId, 'contract_id' => $contractId, 'priority' => 'P2', 'response_minutes' => 5, 'resolution_minutes' => 10,
        ]));

        $contractOnly = $this->triage($this->ticket($customerId, ['contract_id' => $contractId]));
        $this->assertEquals(['CONTRACT', 60, 1.0], [$contractOnly['policy']['source'], $contractOnly['policy']['applied_resolution_minutes'], $contractOnly['policy']['factor']]);
        $both = $this->triage($this->ticket($customerId, ['contract_id' => $contractId, 'service_id' => $serviceId]));
        $this->assertEquals(['CONTRACT_SERVICE', 90], [$both['policy']['source'], $both['policy']['applied_resolution_minutes']]);
        [, $otherCustomer] = $this->makeContract();
        $byService = $this->triage($this->ticket($otherCustomer, ['service_id' => $otherService]));
        $this->assertEquals(['SERVICE', 240], [$byService['policy']['source'], $byService['policy']['applied_resolution_minutes']]);
        // Otra prioridad, sin regla: la política.
        $this->assertEquals('TENANT', $this->triage($this->ticket($customerId, ['contract_id' => $contractId]), 'P4')['policy']['source']);
        $this->getJson("/api/v1/sla-rules/resolve?contract_id={$contractId}&service_id={$serviceId}&priority=P2")->assertOk()->assertJsonPath('source', 'CONTRACT_SERVICE');

        // Desactivar libera el lugar; quien solo ve no configura.
        $this->putJson("/api/v1/sla-rules/{$duplicate['id']}", [...array_intersect_key($duplicate, array_flip(['priority', 'response_minutes', 'resolution_minutes', 'calendar_mode'])), 'contract_id' => $contractId, 'active' => false])->assertOk();
        $this->as($viewer);
        $this->getJson('/api/v1/sla-rules')->assertOk();
        $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'priority' => 'P1', 'response_minutes' => 5, 'resolution_minutes' => 10, 'calendar_mode' => '24X7'])->assertForbidden();
    }

    public function test_risk_and_breach_are_notified_once_and_compliance_estimates_penalties(): void
    {
        $this->makeTenant(['SOPORTE', 'CONTRATOS', 'FINANZAS']);
        $agent = $this->makeUser('Soporte', self::AGENT);
        $supervisor = $this->makeUser('Jefe de soporte', ['tickets.view', 'tickets.approve']);
        $this->as($agent);
        [$contractId, $customerId] = $this->makeContract();
        $this->postJson('/api/v1/sla-rules', ['contract_id' => $contractId, 'priority' => 'P2', 'response_minutes' => 30, 'resolution_minutes' => 60, 'calendar_mode' => '24X7', 'penalty_pct' => 5, 'penalty_cap_pct' => 8])
            ->assertCreated();
        $late = $this->ticket($customerId, ['contract_id' => $contractId]);
        $risky = $this->ticket($customerId, ['contract_id' => $contractId]);
        $onTime = $this->ticket($customerId, ['contract_id' => $contractId]);
        foreach ([$late, $risky, $onTime] as $id) {
            $this->triage($id);
        }

        // 80 % del plazo consumido: en riesgo. Vencido hace 10 minutos.
        DB::table('support_tickets')->where('id', $risky)->update(['sla_started_at' => now()->subMinutes(48), 'resolution_due_at' => now()->addMinutes(12)]);
        DB::table('support_tickets')->where('id', $late)->update(['sla_started_at' => now()->subMinutes(70), 'resolution_due_at' => now()->subMinutes(10)]);
        Artisan::call('sla:watch');
        Artisan::call('sla:watch');
        DB::statement("SET app.tenant_id = '{$this->tenantId}'");
        $events = DB::table('notifications')->where('user_id', $supervisor->id)->pluck('event')->countBy()->all();
        $this->assertEquals(['ticket.sla_at_risk' => 1, 'ticket.sla_breached' => 1], $events);
        $this->assertNotNull(DB::table('support_tickets')->where('id', $late)->value('sla_breached_notified_at'));

        // Cumplimiento del mes: uno resuelto tarde, uno a tiempo; penalidad 5 % por incumplido con tope de 8 %.
        DB::table('support_tickets')->where('id', $late)->update(['resolved_at' => now(), 'status' => 'RESOLVED', 'resolution' => 'Reinicio']);
        DB::table('support_tickets')->where('id', $onTime)->update(['resolved_at' => now(), 'status' => 'RESOLVED', 'resolution' => 'Ajuste']);
        DB::table('support_tickets')->where('id', $risky)->update(['resolution_due_at' => now()->subMinute()]);
        DB::table('billable_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'source_type' => 'MANUAL', 'customer_id' => $customerId, 'contract_id' => $contractId,
            'description' => 'Soporte mensual', 'base' => 1000, 'amount' => 1180, 'currency' => 'PEN', 'status' => 'PENDING', 'idempotency_key' => 'sla-test',
        ]);
        $report = $this->getJson('/api/v1/sla-compliance')->assertOk()->json();
        $row = $report['rows'][0];
        // Incumplidos: el resuelto tarde y el vencido abierto → 10 %, con tope 8 % → S/ 80.
        $this->assertEquals([2, 1, 1, 1, 50, 8.0, true, 80.0], [$row['resolved'], $row['met'], $row['late'], $row['open_breached'], $row['compliance'], $row['penalty_pct'], $row['penalty_capped'], $row['penalty']]);
        $this->getJson('/api/v1/sla-compliance?month=2026-13')->assertStatus(422);
        $this->getJson('/api/v1/sla-compliance?export=1')->assertOk();
    }
}
