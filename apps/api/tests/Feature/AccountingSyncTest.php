<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Accounting\Sync\AccountingSaasGateway;
use App\Modules\Accounting\Sync\AccountingSync;
use App\Modules\Accounting\Sync\FakeAccountingSaasGateway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Integración contable (D-43), en la mitad que no destruye nada: el ERP sigue llevando su libro
 * diario **y además** publica cada asiento como hecho contable al SaaS contable.
 *
 * Lo que se verifica: sin conexión activa no se publica nada (las empresas de hoy no cambian);
 * con conexión, cada asiento deja su hecho cuadrado y con su documento; un asiento no se publica
 * dos veces; la entrega reintenta y acaba en fallidos; y el reenvío a mano funciona.
 */
class AccountingSyncTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['ORDENES_TRABAJO', 'CONTRATOS', 'FINANZAS', 'CONTABILIDAD'];

    private const FINANCE = [
        'billing.view', 'billing.create', 'billing.manage', 'billing.approve',
        'receivables.view', 'payments.view', 'contracts.view',
        'accounting.view', 'accounting_sync.view', 'accounting_sync.manage',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // El SaaS contable no existe: se usa el simulador del contrato.
        config(['services.accounting_saas.driver' => 'fake']);
        $this->app->singleton(AccountingSaasGateway::class, fn () => new FakeAccountingSaasGateway);
        FakeAccountingSaasGateway::$sent = [];
        FakeAccountingSaasGateway::$answer = 'ok';
    }

    private function connect(User $user, string $status = 'ACTIVE'): string
    {
        $id = (string) Str::uuid();
        DB::table('accounting_connections')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'base_url' => 'https://contable.intelectalab.com',
            'status' => $status, 'created_by' => $user->id,
        ]);

        return $id;
    }

    private function issue(string $customerId, float $base = 1000): array
    {
        $event = $this->postJson('/api/v1/billable-events', [
            'customer_id' => $customerId, 'description' => 'Servicio de consultoría', 'base' => $base, 'currency' => 'PEN',
        ])->assertCreated()->json();
        $draft = $this->postJson('/api/v1/invoices/from-events', ['event_ids' => [$event['id']], 'type' => 'INVOICE'])->assertCreated()->json();

        return $this->postJson("/api/v1/invoices/{$draft['id']}/issue")->assertOk()->json();
    }

    public function test_sin_conexion_activa_no_se_publica_nada(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();

        // Sin conexión: el ERP asienta como siempre y no hay hechos contables.
        $invoice = $this->issue($customer, 1000);
        $this->assertSame(1, DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_id', $invoice['id'])->count());
        $this->assertSame(0, DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->count());

        // Conexión configurada pero inactiva: tampoco.
        $this->connect($user, 'INACTIVE');
        $this->issue($customer, 500);
        $this->assertSame(0, DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->count());
    }

    public function test_con_conexion_activa_cada_asiento_deja_su_hecho_cuadrado(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        $this->connect($user);

        $invoice = $this->issue($customer, 1000);

        // La contabilidad interna sigue igual: el asiento está.
        $entry = DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_id', $invoice['id'])->first();
        $this->assertNotNull($entry);

        // Y además hay un hecho contable, en cola, atado a ese asiento.
        $fact = DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->where('entry_id', $entry->id)->first();
        $this->assertNotNull($fact, 'El asiento no dejó su hecho contable.');
        $this->assertSame(['PENDING', 'INVOICE'], [$fact->status, $fact->source_type]);
        $this->assertSame($invoice['invoice_number'], $fact->source_number);

        $payload = json_decode((string) $fact->payload, true);
        $this->assertSame('journal_entry.posted', $payload['event_type']);
        $this->assertSame($entry->entry_number, $payload['entry']['number']);
        $this->assertNull($payload['entry']['reverses']);

        // El hecho va cuadrado: debe = haber, que es lo único que el SaaS contable no puede arreglar.
        $this->assertEquals($payload['totals']['debit'], $payload['totals']['credit']);
        $this->assertEquals(1180, $payload['totals']['debit']);
        $this->assertSame('PEN', $payload['totals']['currency']);

        // Y lleva las cuentas del plan con su importe.
        $accounts = array_column($payload['lines'], 'erp_account');
        $this->assertContains('1212', $accounts);
        $this->assertContains('40111', $accounts);
        $this->assertContains('7041', $accounts);
    }

    public function test_un_asiento_no_se_publica_dos_veces(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        $this->connect($user);

        $invoice = $this->issue($customer, 100);
        $entry = DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_id', $invoice['id'])->first();

        // Publicar otra vez el mismo asiento no agrega una fila.
        \App\Modules\Accounting\Sync\AccountingGateway::publish($this->tenantId, $entry->id);
        \App\Modules\Accounting\Sync\AccountingGateway::publish($this->tenantId, $entry->id);

        $this->assertSame(1, DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->where('entry_id', $entry->id)->count());
    }

    public function test_la_entrega_reintenta_y_acaba_en_fallidos_y_se_puede_reenviar(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        $this->connect($user);

        $this->issue($customer, 100);
        $factId = DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->value('id');

        // No se puede comunicar: reintenta hasta quedar en fallidos.
        FakeAccountingSaasGateway::$answer = 'fail';
        foreach (range(1, AccountingSync::MAX_ATTEMPTS - 1) as $attempt) {
            $this->assertSame('RETRY', AccountingSync::deliver($this->tenantId, $factId));
            // La espera crece, así que se adelanta el reloj para el siguiente intento.
            DB::table('accounting_facts')->where('id', $factId)->update(['next_attempt_at' => now()->subMinute()]);
        }
        $this->assertSame('DEAD', AccountingSync::deliver($this->tenantId, $factId));
        $this->assertSame(AccountingSync::MAX_ATTEMPTS, (int) DB::table('accounting_facts')->where('id', $factId)->value('attempts'));

        // Se ve en la pantalla como fallido.
        $this->getJson('/api/v1/accounting-sync/connection')->assertOk()->assertJsonPath('counts.dead', 1);

        // Reenvío a mano con el SaaS contable ya respondiendo: queda entregado.
        FakeAccountingSaasGateway::$answer = 'ok';
        $this->postJson("/api/v1/accounting-sync/events/{$factId}/resend")->assertOk()->assertJsonPath('status', 'SENT');
        $row = DB::table('accounting_facts')->where('id', $factId)->first();
        $this->assertSame('SENT', $row->status);
        $this->assertNotNull($row->sent_at);
        $this->assertNull($row->last_error);
        // El falso anota cada intento: los fallidos más el reenvío, y todos son el mismo hecho.
        $this->assertCount(AccountingSync::MAX_ATTEMPTS + 1, FakeAccountingSaasGateway::$sent, 'El reenvío debe volver a entregar el mismo hecho.');
        // Y el sobre lleva el event_id que hace idempotente al otro lado.
        $this->assertSame([$row->event_id], array_values(array_unique(array_column(FakeAccountingSaasGateway::$sent, 'event_id'))));
    }

    public function test_el_mapeo_de_cuentas_traduce_lo_que_se_envia(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        $this->connect($user);

        $this->putJson('/api/v1/accounting-sync/mapping', ['mapping' => [
            ['erp_account' => '1212', 'account' => 'CLI-001'],
        ]])->assertOk();

        $this->issue($customer, 100);
        $payload = json_decode((string) DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->value('payload'), true);

        $mapped = collect($payload['lines'])->firstWhere('erp_account', '1212');
        $this->assertSame('CLI-001', $mapped['account'], 'La cuenta mapeada debe viajar traducida.');
        $this->assertSame('1212', $mapped['erp_account'], 'Y la del ERP se conserva para poder cuadrar.');

        // Una cuenta que no está en el mapeo viaja tal cual.
        $plain = collect($payload['lines'])->firstWhere('erp_account', '40111');
        $this->assertSame('40111', $plain['account']);
    }

    public function test_desactivar_la_conexion_deja_de_publicar_y_no_borra_lo_pendiente(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        $this->connect($user);

        $this->issue($customer, 100);
        $this->assertSame(1, DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->count());

        $this->postJson('/api/v1/accounting-sync/connection/deactivate')->assertOk()->assertJsonPath('status', 'INACTIVE');

        // Deja de publicar…
        $this->issue($customer, 200);
        $this->assertSame(1, DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->count());
        // …pero lo que había espera, no se pierde.
        $factId = DB::table('accounting_facts')->where('tenant_id', $this->tenantId)->value('id');
        $this->assertSame('WAITING', AccountingSync::deliver($this->tenantId, $factId));
        $this->assertSame('PENDING', DB::table('accounting_facts')->where('id', $factId)->value('status'));
    }
}
