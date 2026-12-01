<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Portal\Support\PortalPush;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Avisos al celular del portal (HU-POR-PWA): activar y desactivar en el celular, a quién llega
 * cada aviso (cliente, sección del rol), limpieza de suscripciones vencidas y el aviso real al
 * completar una orden de trabajo. El envío se simula: no sale a internet.
 */
class PortalPushTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    /** @var array<int, array{endpoints: string[], payload: array}> */
    private array $sent = [];

    private array $gone = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.webpush.public_key' => 'BKUMskP5PGM0YxVh7m9VfodRf42EFhWr1bRQ7oLcnJGlM6FcpJLInL82Gn6lMhUNYTPB44maxLW8UioHNzHfHDI', 'services.webpush.private_key' => 'clave-de-prueba']);
        PortalPush::$sender = function (array $subscriptions, array $payload) {
            $this->sent[] = ['endpoints' => array_map(fn ($s) => $s->endpoint, $subscriptions), 'payload' => $payload];
            $out = [];
            foreach ($subscriptions as $s) {
                $out[$s->id] = in_array($s->endpoint, $this->gone, true) ? 'gone' : 'sent';
            }

            return $out;
        };
    }

    protected function tearDown(): void
    {
        PortalPush::$sender = null;
        parent::tearDown();
    }

    private function portalUser(string $customerId, string $role): User
    {
        $user = User::create([
            'email' => 'cliente-'.Str::random(8).'@cliente.test', 'password_hash' => bcrypt('Cliente123'), 'name' => 'Ana Cliente '.Str::random(4),
            'status' => 'ACTIVE', 'mfa_enabled' => true,
        ]);
        DB::table('portal_users')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'user_id' => $user->id, 'customer_id' => $customerId,
            'role' => $role, 'status' => 'ACTIVE', 'created_at' => now(),
        ]);

        return $user;
    }

    private function subscribe(User $user, string $endpoint): void
    {
        $this->as($user);
        $this->postJson('/api/v1/portal/push', [
            'endpoint' => $endpoint, 'keys' => ['p256dh' => str_repeat('B', 87), 'auth' => str_repeat('a', 22)],
        ])->assertCreated();
    }

    public function test_each_person_turns_on_alerts_in_their_phone_and_only_their_sections_are_notified(): void
    {
        $this->makeTenant(['PORTAL', 'CONTRATOS', 'FINANZAS', 'ORDENES_TRABAJO']);
        $customerId = $this->makeCustomer();
        $admin = $this->portalUser($customerId, 'PORTAL_ADMIN');
        $finance = $this->portalUser($customerId, 'PORTAL_FINANCE');
        $other = $this->portalUser($this->makeCustomer('Otra Empresa SAC'), 'PORTAL_ADMIN');

        $this->as($admin);
        $this->getJson('/api/v1/portal/push?endpoint=https://push.example/a')->assertOk()
            ->assertJsonPath('public_key', config('services.webpush.public_key'))->assertJsonPath('subscribed', false);
        $this->postJson('/api/v1/portal/push', ['endpoint' => 'http://push.example/x', 'keys' => ['p256dh' => str_repeat('B', 87), 'auth' => str_repeat('a', 22)]])
            ->assertStatus(422)->assertJsonValidationErrors('endpoint');

        $this->subscribe($admin, 'https://push.example/a');
        $this->getJson('/api/v1/portal/push?endpoint=https://push.example/a')->assertJsonPath('subscribed', true);
        $this->subscribe($finance, 'https://push.example/f');
        $this->subscribe($other, 'https://push.example/o');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'portal.push.enable')->where('user_id', $admin->id)->count());

        // Comprobante: lo ven Portal Admin y Portal Finanzas de ese cliente; no el otro cliente.
        PortalPush::notify($this->tenantId, $customerId, 'invoices', 'Nueva factura', 'F001-00000012 · S/ 1,180.00', '/portal/invoices', 'invoice-1');
        $this->assertEqualsCanonicalizing(['https://push.example/a', 'https://push.example/f'], $this->sent[0]['endpoints']);
        $this->assertSame(['title' => 'Nueva factura', 'body' => 'F001-00000012 · S/ 1,180.00', 'url' => '/portal/invoices', 'tag' => 'invoice-1'], $this->sent[0]['payload']);

        // Trabajo terminado: Mis servicios no es de Portal Finanzas.
        PortalPush::notify($this->tenantId, $customerId, 'services', 'Trabajo terminado', 'OT-2026-0001', '/portal/services', 'ot-1');
        $this->assertSame(['https://push.example/a'], $this->sent[1]['endpoints']);

        // Una suscripción que el navegador ya no reconoce se borra.
        $this->gone = ['https://push.example/f'];
        PortalPush::notify($this->tenantId, $customerId, 'invoices', 'Nueva factura', 'F001-13', '/portal/invoices', 'invoice-2');
        $this->assertFalse(DB::table('portal_push_subscriptions')->where('endpoint', 'https://push.example/f')->exists());
        $this->assertNotNull(DB::table('portal_push_subscriptions')->where('endpoint', 'https://push.example/a')->value('last_sent_at'));

        // Desactivar en el celular.
        $this->as($admin);
        $this->deleteJson('/api/v1/portal/push', ['endpoint' => 'https://push.example/a'])->assertOk()->assertJsonPath('subscribed', false);
        $this->assertFalse(DB::table('portal_push_subscriptions')->where('endpoint', 'https://push.example/a')->exists());

        // Sin claves VAPID no se ofrece ni se envía nada.
        config(['services.webpush.public_key' => null]);
        $count = count($this->sent);
        PortalPush::notify($this->tenantId, $customerId, 'invoices', 'Nueva factura', 'F001-14', '/portal/invoices', 'invoice-3');
        $this->assertCount($count, $this->sent);
        $this->getJson('/api/v1/portal/push')->assertJsonPath('public_key', null);
    }

    public function test_completing_a_work_order_alerts_the_customer_and_it_appears_in_my_services(): void
    {
        $this->makeTenant(['PORTAL', 'CONTRATOS', 'ORDENES_TRABAJO', 'PROYECTOS', 'TIMESHEETS']);
        $staff = $this->makeUser('Coordinación', ['contracted_services.view', 'work_orders.view', 'work_orders.create', 'work_orders.manage', 'work_orders.approve', 'contracts.view', 'core.view']);
        $contracted = $this->makeContracted();
        $customerId = DB::table('contracted_services')->where('id', $contracted)->value('customer_id');
        $client = $this->portalUser($customerId, 'PORTAL_ADMIN');
        $this->subscribe($client, 'https://push.example/cliente');

        $tech = $this->makeUser('Tito Técnico', ['work_orders.view', 'work_orders.manage'], 'OWN');
        $order = $this->order($staff, $contracted, ['title' => 'Mantenimiento de aire acondicionado', 'assigned_user_id' => $tech->id, 'scheduled_start' => $this->at(1, 9)]);
        $this->as($tech);
        $this->postJson("/api/v1/work-orders/{$order['id']}/start")->assertOk();
        $this->postJson("/api/v1/work-orders/{$order['id']}/complete")->assertOk();

        $last = end($this->sent);
        $this->assertSame(['https://push.example/cliente'], $last['endpoints']);
        $this->assertSame('Trabajo terminado', $last['payload']['title']);
        $this->assertSame('/portal/services#ot-'.$order['id'], $last['payload']['url']);

        // Mis servicios del portal muestra la orden terminada (adonde lleva el aviso).
        $this->as($client);
        $services = $this->getJson('/api/v1/portal/services')->assertOk()->json('work_orders');
        $this->assertSame('COMPLETED', collect($services)->firstWhere('id', $order['id'])['status']);
    }
}
