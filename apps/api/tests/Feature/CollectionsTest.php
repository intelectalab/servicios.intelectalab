<?php

namespace Tests\Feature;

use App\Services\AuditCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Cobranza automática (P-FIN-08, RN-FIN-16/17): escalera de reglas, una vez por cuenta y regla,
 * pasos superados, promesa de pago, permisos y estado de cuenta.
 */
class CollectionsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['CONTRATOS', 'FINANZAS', 'PORTAL'];

    private const FINANCE = [
        'billing.view', 'billing.create', 'billing.manage', 'billing.approve',
        'receivables.view', 'receivables.manage', 'receivables.export', 'payments.view', 'payments.create',
    ];

    /** Cuenta por cobrar emitida por ese importe sin IGV y vencida hace `$days` días (negativo: aún no vence). */
    private function receivable(string $customerId, int $days, float $base = 1000): string
    {
        $event = $this->postJson('/api/v1/billable-events', ['customer_id' => $customerId, 'description' => 'Consultoría', 'base' => $base, 'currency' => 'PEN'])
            ->assertCreated()->json('id');
        $draft = $this->postJson('/api/v1/invoices/from-events', ['event_ids' => [$event], 'type' => 'INVOICE'])->assertCreated()->json('id');
        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertOk();
        $id = DB::table('receivables')->where('invoice_id', $draft)->value('id');
        DB::table('receivables')->where('id', $id)->update(['due_date' => now('America/Lima')->subDays($days)->toDateString()]);

        return $id;
    }

    public function test_the_ladder_runs_once_per_receivable_and_rule_and_skips_superseded_steps(): void
    {
        $this->makeTenant(self::MODULES);
        $finance = $this->makeUser('Finanzas', self::FINANCE);
        $viewer = $this->makeUser('Solo ve', ['receivables.view']);
        $this->as($finance);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        $notYet = $this->receivable($customer, -2);      // vence en 2 días
        $late = $this->receivable($customer, 20);         // 20 días de atraso
        $small = $this->receivable($customer, 20, 10);    // 11.80 de saldo

        // Sin reglas no pasa nada; la escalera sugerida solo se crea una vez.
        $this->postJson('/api/v1/collection-rules/run')->assertOk()->assertJsonPath('sent', 0);
        $this->postJson('/api/v1/collection-rules/suggested')->assertCreated();
        $this->postJson('/api/v1/collection-rules/suggested')->assertStatus(422);
        $rules = $this->getJson('/api/v1/collection-rules')->assertOk()->json('rules');
        $this->assertCount(6, $rules);

        // Una regla activa por día y acción; el monto mínimo deja fuera la cuenta chica.
        $this->postJson('/api/v1/collection-rules', ['name' => 'Otro', 'days_offset' => 1, 'action' => 'EMAIL'])->assertStatus(422)->assertJsonValidationErrors('days_offset');
        $this->postJson('/api/v1/collection-rules', ['name' => 'X', 'days_offset' => 400, 'action' => 'EMAIL'])->assertStatus(422);
        $whatsapp = collect($this->postJson('/api/v1/collection-rules', ['name' => 'WhatsApp a 10 días', 'days_offset' => 10, 'action' => 'WHATSAPP', 'min_amount' => 100])
            ->assertCreated()->json('rules'))->firstWhere('action', 'WHATSAPP');

        // Quien solo ve no corre ni configura.
        $this->as($viewer);
        $this->postJson('/api/v1/collection-rules/run')->assertForbidden();
        $this->postJson('/api/v1/collection-rules', ['name' => 'X', 'days_offset' => 5, 'action' => 'EMAIL'])->assertForbidden();
        $this->getJson('/api/v1/collection-rules')->assertOk();

        $this->as($finance);
        $result = $this->postJson('/api/v1/collection-rules/run')->assertOk()->json();
        // Por vencer: el correo de −3 días. A 20 días: el correo de 15 (el de 1 queda superado), el aviso del portal de 1,
        // el aviso interno de 15 y el WhatsApp de 10 (omitido: sin proveedor). La chica (11.80): igual, sin WhatsApp (bajo el mínimo).
        $runs = DB::table('collection_runs')->join('collection_rules', 'collection_rules.id', '=', 'collection_runs.rule_id')
            ->get(['collection_runs.receivable_id', 'collection_rules.days_offset', 'collection_runs.action', 'collection_runs.status']);
        $of = fn (string $id) => $runs->where('receivable_id', $id)->map(fn ($r) => "{$r->action}{$r->days_offset}:{$r->status}")->sort(SORT_STRING)->values()->all();
        $this->assertEquals(['EMAIL-3:SENT'], $of($notYet));
        $this->assertEquals(['EMAIL15:SENT', 'EMAIL1:SKIPPED', 'INTERNAL15:SENT', 'PORTAL_NOTICE1:SENT', 'WHATSAPP10:SKIPPED'], $of($late));
        $this->assertEquals(['EMAIL15:SENT', 'EMAIL1:SKIPPED', 'INTERNAL15:SENT', 'PORTAL_NOTICE1:SENT'], $of($small));
        $this->assertEquals([3, 7, 3], [$result['receivables'], $result['sent'], $result['skipped']]);
        $this->assertEquals(1, DB::table('outgoing_messages')->where('event', 'customer.receivable_due')->count());
        $this->assertEquals(2, DB::table('outgoing_messages')->where('event', 'customer.receivable_overdue')->count());
        $this->assertEquals(2, DB::table('portal_notices')->where('customer_id', $customer)->count());

        // Correrla otra vez (a mano o la tarea diaria) no repite nada: RN-FIN-17, también en la base.
        $this->postJson('/api/v1/collection-rules/run')->assertOk()->assertJsonPath('sent', 0);
        Artisan::call('collections:run');
        DB::statement("SET app.tenant_id = '{$this->tenantId}'");
        $this->assertEquals(10, DB::table('collection_runs')->count());
        $this->assertDatabaseRejects(fn () => DB::table('collection_runs')->insert([
            'tenant_id' => $this->tenantId, 'rule_id' => $whatsapp['id'], 'receivable_id' => $late, 'run_date' => now()->toDateString(), 'action' => 'WHATSAPP', 'status' => 'SENT',
        ]));
        // La bitácora es de solo alta.
        $this->assertDatabaseRejects(fn () => DB::table('collection_runs')->where('receivable_id', $late)->update(['status' => 'FAILED']));
        $this->assertDatabaseRejects(fn () => DB::table('collection_rules')->where('id', $whatsapp['id'])->delete());

        // Bitácora con filtros y exportar con su permiso.
        $this->getJson('/api/v1/collection-runs?status=SKIPPED')->assertOk()->assertJsonPath('total', 3);
        $this->getJson('/api/v1/collection-runs?export=1')->assertOk();
        $this->as($viewer);
        $this->getJson('/api/v1/collection-runs?export=1')->assertForbidden();

        // Desactivar libera el día: se puede crear otra regla igual.
        $this->as($finance);
        $this->putJson("/api/v1/collection-rules/{$whatsapp['id']}", ['name' => 'WhatsApp a 10 días', 'days_offset' => 10, 'action' => 'WHATSAPP', 'active' => false])->assertOk();
        $this->postJson('/api/v1/collection-rules', ['name' => 'WhatsApp nuevo', 'days_offset' => 10, 'action' => 'WHATSAPP'])->assertCreated();

        foreach (DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'like', 'collection%')->pluck('action')->unique() as $action) {
            $this->assertNotEquals($action, AuditCatalog::actionLabel($action));
        }
    }

    public function test_a_payment_promise_pauses_collection_until_its_date(): void
    {
        $this->makeTenant(self::MODULES);
        $finance = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($finance);
        $customer = $this->makeCustomer('Clínica Santa Lucía SAC');
        $id = $this->receivable($customer, 5);
        $this->postJson('/api/v1/collection-rules', ['name' => 'Vencido', 'days_offset' => 1, 'action' => 'INTERNAL'])->assertCreated();

        $this->postJson("/api/v1/receivables/{$id}/promise", ['promise_date' => now('America/Lima')->subDay()->toDateString(), 'note' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('promise_date');
        $this->postJson("/api/v1/receivables/{$id}/promise", ['promise_date' => now('America/Lima')->addDays(3)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('note');
        $detail = $this->postJson("/api/v1/receivables/{$id}/promise", ['promise_date' => now('America/Lima')->addDays(3)->toDateString(), 'note' => 'Llamó Rosa: paga el viernes'])
            ->assertOk()->json();
        $this->assertEquals([false, 'Llamó Rosa: paga el viernes'], [$detail['promise']['broken'], $detail['promise']['note']]);
        $this->getJson('/api/v1/receivables?status=PROMISE')->assertOk()->assertJsonPath('total', 1);
        $this->assertDatabaseRejects(fn () => DB::table('receivables')->where('id', $id)->update(['promise_note' => ' ']));

        // Con promesa vigente no se cobra.
        $this->postJson('/api/v1/collection-rules/run')->assertOk()->assertJsonPath('sent', 0);
        // Pasada la fecha, queda incumplida y la cobranza sigue.
        DB::table('receivables')->where('id', $id)->update(['promise_date' => now('America/Lima')->subDay()->toDateString()]);
        $this->getJson("/api/v1/receivables/{$id}")->assertOk()->assertJsonPath('promise.broken', true);
        $this->getJson('/api/v1/receivables?status=BROKEN_PROMISE')->assertOk()->assertJsonPath('total', 1);
        $this->postJson('/api/v1/collection-rules/run')->assertOk()->assertJsonPath('sent', 1);
        $this->getJson("/api/v1/receivables/{$id}")->assertOk()->assertJsonPath('collection.0.status', 'SENT');

        $this->deleteJson("/api/v1/receivables/{$id}/promise")->assertOk()->assertJsonPath('promise', null);
        $this->deleteJson("/api/v1/receivables/{$id}/promise")->assertStatus(422);

        // Estado de cuenta del cliente desde el sistema.
        $statement = $this->getJson("/api/v1/receivables/statement?customer_id={$customer}")->assertOk()->json();
        $this->assertEquals([1, true, 1180.0], [count($statement['rows']), $statement['rows'][0]['overdue'], $statement['totals'][0]['balance']]);
    }
}
