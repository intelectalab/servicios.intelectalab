<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantIntent;
use App\Services\Assistant\PlatformIntents;
use App\Services\Assistant\RuleEngine;
use App\Services\Assistant\TenantIntents;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** Asistente (Alt+K): responde con lo que la persona puede ver, aprende palabras y nunca cruza empresas. */
class AssistantTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private const MODULES = ['ORDENES_TRABAJO', 'PROYECTOS', 'CONTRATOS', 'FINANZAS', 'SERVICIOS', 'COTIZACIONES', 'SOPORTE', 'CLIENTES'];

    private function workOrder(string $code, ?string $assignee, string $status = 'ASSIGNED', array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('work_orders')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'customer_id' => $this->makeCustomer("Cliente de {$code}"), 'code' => $code, 'title' => "Trabajo {$code}",
            'status' => $status, 'priority' => 'NORMAL', 'assigned_user_id' => $assignee, 'scheduled_start' => now(), 'scheduled_end' => now()->addHour(), ...$extra,
        ]);

        return $id;
    }

    private function receivable(string $customerId, float $amount, int $daysOverdue): void
    {
        $invoice = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $invoice, 'tenant_id' => $this->tenantId, 'customer_id' => $customerId, 'invoice_type' => 'INVOICE', 'status' => 'ISSUED',
            'invoice_number' => 'F001-'.random_int(1000, 9999), 'total' => $amount, 'balance_due' => $amount, 'issue_date' => now('America/Lima')->subDays($daysOverdue + 30)->toDateString(),
        ]);
        DB::table('receivables')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'customer_id' => $customerId, 'invoice_id' => $invoice, 'original_amount' => $amount, 'balance_amount' => $amount,
            'currency' => 'PEN', 'due_date' => now('America/Lima')->subDays($daysOverdue)->toDateString(), 'status' => 'OPEN',
        ]);
    }

    private function ask(string $question): TestResponse
    {
        return $this->postJson('/api/v1/assistant/ask', ['question' => $question])->assertOk();
    }

    public function test_the_rule_engine_reads_codes_keywords_synonyms_and_names(): void
    {
        $noop = fn () => [];
        $intents = [
            new AssistantIntent('wo', 'Órdenes', ['ordenes bloqueadas', 'bloqueadas', 'ordenes'], [], null, $noop),
            new AssistantIntent('wo_status', 'Orden', ['estado de la orden'], [], null, $noop, codePrefix: 'OT', needs: 'code'),
            new AssistantIntent('balance', 'Saldo', ['cuanto me debe', 'saldo de'], [], null, $noop, needs: 'name'),
        ];
        $engine = new RuleEngine;

        $this->assertSame('wo', $engine->interpret('¿Hay órdenes bloqueadas?', $intents)['intent']);
        $this->assertSame(['intent' => 'wo_status', 'code' => 'OT-2026-0004', 'name' => null, 'score' => 10], $engine->interpret('como va la ot-2026-4', $intents));
        $match = $engine->interpret('¿Cuánto me debe Minera Los Andes?', $intents);
        $this->assertSame('balance', $match['intent']);
        $this->assertSame('minera los andes', $match['name']);
        $this->assertNull($engine->interpret('¿Qué hora es en Tokio?', $intents));
        // Sin el sinónimo no entiende "guías"; con él, sí.
        $this->assertNull($engine->interpret('guías trabadas', $intents));
        $this->assertSame('wo', $engine->interpret('guías trabadas', $intents, ['guías' => 'órdenes', 'trabadas' => 'bloqueadas'])['intent']);
    }

    public function test_each_person_gets_only_what_their_role_scope_and_plan_allow(): void
    {
        // Otra empresa: su cliente y su orden nunca aparecen.
        $this->makeTenant(self::MODULES);
        $this->makeCustomer('Cliente Ajeno Secreto SAC');
        $alien = $this->makeUser('Técnico ajeno', ['work_orders.view']);
        $this->workOrder('OT-2026-9999', $alien->id);

        $this->makeTenant(self::MODULES);
        $tech = $this->makeUser('Técnico', ['work_orders.view', 'work_orders.manage'], 'OWN');
        $other = $this->makeUser('Otro técnico', ['work_orders.view', 'work_orders.manage'], 'OWN');
        $this->workOrder('OT-2026-0001', $tech->id);
        $this->workOrder('OT-2026-0002', $other->id);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        $this->receivable($customer, 1500, 20);

        $this->as($tech);
        $mine = $this->ask('¿Qué órdenes tengo hoy?')->assertJsonPath('kind', 'answer')->assertJsonPath('intent', 'my_work_orders')->json('card.items');
        $this->assertCount(1, $mine);
        $this->assertStringContainsString('OT-2026-0001', $mine[0]['label']);

        // La orden de otro técnico (alcance Propios) y la de otra empresa no se encuentran.
        $this->ask('¿Cómo va la OT-2026-0002?')->assertJsonPath('intent', 'work_order_status')->assertJsonPath('card.title', 'No encontrado');
        $this->ask('¿Cómo va la OT-2026-9999?')->assertJsonPath('card.title', 'No encontrado');
        $this->ask('¿Cómo va la OT-2026-0001?')->assertJsonPath('card.title', 'Orden OT-2026-0001');

        // Sin permiso de cobranza: se reconoce, pero no hay cifras.
        $denied = $this->ask('¿Cuánto tenemos vencido por cobrar?')->assertJsonPath('kind', 'denied')->assertJsonPath('lock', 'role')->json();
        $this->assertStringNotContainsString('1,500', json_encode($denied));
        $this->assertSame([], $denied['card']['items']);
        // Las sugerencias solo traen lo que puede usar.
        $this->assertNotContains('¿Cuánto tenemos vencido por cobrar?', $this->getJson('/api/v1/assistant')->assertOk()->json('suggestions'));

        // Finanzas ve las cuentas y el saldo del cliente, nunca el de otra empresa.
        $finance = $this->makeUser('Finanzas', ['receivables.view', 'core.view']);
        $this->as($finance);
        $card = $this->ask('¿Cuánto tenemos vencido por cobrar?')->assertJsonPath('intent', 'receivables_overdue')->json('card');
        $this->assertStringContainsString('S/ 1,500.00', $card['text']);
        $this->ask('¿Cuánto me debe Minera Los Andes?')->assertJsonPath('intent', 'customer_balance')->assertJsonPath('card.items.0.value', 'S/ 1,500.00');
        $this->ask('¿Cuánto me debe Cliente Ajeno Secreto?')->assertJsonPath('card.items', []);
        $this->ask('Datos de Cliente Ajeno Secreto')->assertJsonPath('intent', 'party_lookup')->assertJsonPath('card.items', []);
        $this->ask('¿Cuánto me debe?')->assertJsonPath('card.needs_input', true);

        // Con el permiso pero sin el módulo en el plan: candado de plan.
        $this->makeTenant(['ORDENES_TRABAJO']);
        $noPlan = $this->makeUser('Finanzas sin plan', ['receivables.view']);
        $this->as($noPlan);
        $this->ask('cuentas por cobrar vencidas')->assertJsonPath('kind', 'denied')->assertJsonPath('lock', 'plan');
    }

    public function test_the_admin_teaches_words_and_sees_what_was_not_understood(): void
    {
        $this->makeTenant(self::MODULES);
        $admin = $this->makeUser('Administración', ['tenant.manage', 'work_orders.view']);
        $tech = $this->makeUser('Técnico', ['work_orders.view']);
        $this->workOrder('OT-2026-0003', null, 'BLOCKED', ['blocked_reason' => 'Falta repuesto']);

        // Lo que no entiende queda sin números; "¿te sirvió?" solo lo marca quien preguntó.
        $this->as($tech);
        $unknown = $this->ask('¿Qué guías están trabadas desde el 12/11?')->assertJsonPath('kind', 'unknown')->json('id');
        $this->assertSame('¿Qué guías están trabadas desde el ##/##?', DB::table('assistant_questions')->where('id', $unknown)->value('question'));
        $this->postJson('/api/v1/assistant/aliases', ['term' => 'guías', 'meaning' => 'órdenes'])->assertForbidden();
        $this->getJson('/api/v1/assistant/teaching')->assertForbidden();

        $this->as($admin);
        $this->postJson("/api/v1/assistant/questions/{$unknown}/feedback", ['helpful' => false])->assertNotFound();
        $teaching = $this->getJson('/api/v1/assistant/teaching')->assertOk()->json();
        $this->assertSame('¿Qué guías están trabadas desde el ##/##?', $teaching['unknown'][0]['question']);
        $this->postJson('/api/v1/assistant/aliases', ['term' => 'guías', 'meaning' => 'órdenes'])->assertCreated();
        $this->postJson('/api/v1/assistant/aliases', ['term' => 'trabadas', 'meaning' => 'bloqueadas'])->assertCreated();
        $this->postJson('/api/v1/assistant/aliases', ['term' => 'GUÍAS', 'meaning' => 'otra cosa'])->assertStatus(422)->assertJsonValidationErrors('term');
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'assistant.alias_created')->where('entity_id', DB::table('assistant_aliases')->where('term', 'guías')->value('id'))->count());

        $this->as($tech);
        $answer = $this->ask('¿Qué guías están trabadas?')->assertJsonPath('intent', 'work_orders_attention')->json();
        $this->assertStringContainsString('Falta repuesto', $answer['card']['items'][0]['sub']);
        $this->postJson("/api/v1/assistant/questions/{$answer['id']}/feedback", ['helpful' => true])->assertOk();
        $this->assertTrue((bool) DB::table('assistant_questions')->where('id', $answer['id'])->value('helpful'));
        $this->assertNull(DB::table('assistant_questions')->where('id', $answer['id'])->value('question'));

        // Saludos y "qué puedes hacer" no se registran.
        $before = DB::table('assistant_questions')->count();
        $this->ask('hola')->assertJsonPath('kind', 'greeting');
        $this->ask('¿Qué puedes hacer?')->assertJsonPath('kind', 'capabilities');
        $this->assertSame($before, DB::table('assistant_questions')->count());

        // La app no puede reescribir una pregunta, solo marcar si sirvió.
        $this->assertDatabaseRejects(fn () => DB::table('assistant_questions')->where('id', $unknown)->update(['question' => 'otra']));
    }

    public function test_every_query_runs_for_someone_with_every_permission(): void
    {
        $this->makeTenant([...self::MODULES, 'COMPRAS', 'INVENTARIO', 'CRM', 'PORTAL', 'ACTIVOS']);
        $all = DB::table('permissions')->pluck('code')->all();
        $admin = $this->makeUser('Todo', $all);
        $this->workOrder('OT-2026-0005', $admin->id, 'BLOCKED', ['blocked_reason' => 'Lluvia']);
        $this->receivable($this->makeCustomer('Minera Prueba SAC'), 300, 5);
        $this->as($admin);

        $request = request();
        $request->setUserResolver(fn () => $admin);
        $request->attributes->set('tenant_id', $this->tenantId);
        foreach ((new TenantIntents($request))->all() as $intent) {
            $this->assertNull($intent->lock, "{$intent->key} debería estar disponible");
            $card = ($intent->answer)(['code' => $intent->codePrefix ? "{$intent->codePrefix}-2026-0005" : null, 'name' => $intent->needs === 'name' ? 'Minera Prueba' : null]);
            $this->assertNotEmpty($card['title'], $intent->key);
            $this->assertIsArray($card['items'], $intent->key);
        }

        $this->signIn($this->superAdmin());
        foreach ((new PlatformIntents)->all() as $intent) {
            $card = ($intent->answer)(['code' => null, 'name' => $intent->needs === 'name' ? 'prueba' : null]);
            $this->assertNotEmpty($card['title'], $intent->key);
        }
    }

    public function test_the_console_assistant_answers_about_the_platform_only_for_super_admins(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Administración', ['tenant.manage']);
        $this->as($user);
        $this->postJson('/api/v1/superadmin/assistant/ask', ['question' => '¿Hay reclamos por responder?'])->assertForbidden();

        $this->signIn($this->superAdmin());
        $this->getJson('/api/v1/superadmin/assistant')->assertOk()->assertJsonPath('can_teach', false);
        $this->postJson('/api/v1/superadmin/assistant/ask', ['question' => '¿Hay reclamos por responder?'])->assertOk()
            ->assertJsonPath('kind', 'answer')->assertJsonPath('intent', 'platform_complaints');
        $this->postJson('/api/v1/superadmin/assistant/ask', ['question' => '¿Cómo está la plataforma?'])->assertOk()
            ->assertJsonPath('intent', 'platform_health')->assertJsonPath('card.title', 'Salud de la plataforma');
        $this->postJson('/api/v1/superadmin/assistant/ask', ['question' => '¿Qué hay pendiente?'])->assertOk()->assertJsonPath('intent', 'platform_pending');
        $this->postJson('/api/v1/superadmin/assistant/ask', ['question' => 'datos de la empresa de prueba'])->assertOk()->assertJsonPath('intent', 'platform_tenant');
    }
}
