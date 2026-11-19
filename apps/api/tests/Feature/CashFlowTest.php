<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Flujo de caja proyectado (P-TRE-02): saldo inicial sin la cuenta de detracciones, cobros por
 * vencer por semana, lo vencido aparte y el saldo de cierre acumulado.
 */
class CashFlowTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private function account(string $type, float $opening): void
    {
        $id = (string) Str::uuid();
        DB::table('financial_accounts')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'code' => Str::upper(Str::random(5)), 'name' => "Cuenta {$type}", 'account_type' => $type]);
        DB::table('bank_movements')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'account_id' => $id, 'movement_date' => now()->toDateString(),
            'description' => 'Apertura', 'amount' => $opening, 'ref_type' => 'OPENING', 'reconciled' => true,
        ]);
    }

    private function receivable(string $customerId, int $dueInDays, float $base): void
    {
        $event = $this->postJson('/api/v1/billable-events', ['customer_id' => $customerId, 'description' => 'Servicio', 'base' => $base, 'currency' => 'PEN'])->assertCreated()->json('id');
        $draft = $this->postJson('/api/v1/invoices/from-events', ['event_ids' => [$event], 'type' => 'INVOICE'])->assertCreated()->json('id');
        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertOk();
        DB::table('receivables')->where('invoice_id', $draft)->update(['due_date' => now('America/Lima')->addDays($dueInDays)->toDateString()]);
    }

    public function test_the_projection_starts_from_cash_and_adds_receivables_by_week(): void
    {
        $this->makeTenant(['FINANZAS', 'CONTRATOS']);
        $finance = $this->makeUser('Finanzas', ['treasury.view', 'billing.view', 'billing.create', 'billing.manage', 'billing.approve']);
        $sales = $this->makeUser('Ventas', ['billing.view']);
        $this->as($finance);
        $this->account('BANK', 5000);
        $this->account('DETRACTION', 800);
        $customer = $this->makeCustomer();
        $this->receivable($customer, 9, 1000);   // semana 2: 1180
        $this->receivable($customer, -5, 500);   // vencida: 590

        // Un servicio recurrente trimestral que factura en 2 días; el cliente paga a 30 días: semana 5 (100 + IGV).
        DB::table('customers')->where('id', $customer)->update(['payment_terms_days' => 30]);
        $contracted = $this->makeContracted();
        DB::table('recurring_service_instances')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'contracted_service_id' => $contracted, 'customer_id' => $customer,
            'status' => 'ACTIVE', 'frequency' => 'QUARTERLY', 'interval_value' => 1, 'next_cycle_date' => now('America/Lima')->addDays(2)->toDateString(),
            'unit_price' => 100, 'quantity' => 1, 'currency' => 'PEN', 'start_date' => now('America/Lima')->toDateString(),
        ]);

        $flow = $this->getJson('/api/v1/cash-flow')->assertOk()->json();
        $this->assertEquals(118.0, $flow['weeks'][4]['recurring']);
        $this->assertEquals([5000.0, 800.0, 13, 590.0], [$flow['opening'], $flow['detraction'], count($flow['weeks']), $flow['overdue']['receivables']]);
        $this->assertEquals([0.0, 1180.0], [$flow['weeks'][0]['receivables'], $flow['weeks'][1]['receivables']]);
        $this->assertEquals([5000.0, 6180.0, 6298.0], [$flow['weeks'][0]['closing'], $flow['weeks'][1]['closing'], $flow['weeks'][12]['closing']]);
        $this->assertCount(3, $flow['items']);

        $this->as($sales);
        $this->getJson('/api/v1/cash-flow')->assertForbidden();
    }
}
