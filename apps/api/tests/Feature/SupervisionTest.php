<?php

namespace Tests\Feature;

use App\Services\Supervision;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** Consola → Empresas → «Entrar como supervisor»: ver una empresa sin poder cambiar nada. */
class SupervisionTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    /** Sesión de la consola tal como la tiene el navegador: en la cookie. */
    private function consoleCookie(): array
    {
        $super = $this->superAdmin();
        $token = $super->createToken('api-token', ['*'], now()->addHour());
        $token->accessToken->forceFill(['mfa' => true])->save();

        return [$super, $token->plainTextToken];
    }

    private function browser(string $cookie, array $extra = []): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withCredentials()->withUnencryptedCookies(['auth_token' => $cookie] + $extra)->withHeader('X-Requested-With', 'XMLHttpRequest');
    }

    public function test_the_console_enters_a_company_read_only_and_leaves_a_trail_on_both_sides(): void
    {
        $this->makeTenant(['CRM', 'CONTRATOS']);
        $admin = $this->makeUser('Administración', ['tenant.manage', 'users.view']);
        [$super, $console] = $this->consoleCookie();

        // Pide motivo y la contraseña del superadmin.
        $this->browser($console)->postJson("/api/v1/superadmin/tenants/{$this->tenantId}/supervise", ['reason' => 'corto', 'password' => 'password123'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->browser($console)->postJson("/api/v1/superadmin/tenants/{$this->tenantId}/supervise", ['reason' => 'Revisar el pedido de restauración', 'password' => 'mala'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->browser($console)->postJson('/api/v1/superadmin/tenants/'.Str::uuid().'/supervise', ['reason' => 'Revisar el pedido de restauración', 'password' => 'password123'])
            ->assertNotFound();

        $start = $this->browser($console)->postJson("/api/v1/superadmin/tenants/{$this->tenantId}/supervise", ['reason' => 'Revisar el pedido de restauración', 'password' => 'password123'])
            ->assertOk();
        $supervisor = $start->getCookie('auth_token', false)->getValue();
        $this->assertNotSame($console, $supervisor);
        $this->assertSame($console, $start->getCookie(Supervision::RETURN_COOKIE, false)->getValue());
        $token = DB::table('personal_access_tokens')->where('tokenable_id', $super->id)->where('name', 'like', 'Supervisión:%')->first();
        $this->assertSame('["supervise:'.$this->tenantId.'"]', $token->abilities);
        $this->assertEqualsWithDelta(now()->addMinutes(Supervision::MINUTES)->timestamp, strtotime($token->expires_at), 5);

        // Ve la empresa como su administrador: menú completo, alcance de toda la empresa, sus usuarios.
        $access = $this->browser($supervisor)->getJson('/api/v1/me/access')->assertOk()->json();
        $this->assertSame($this->tenantId, $access['supervision']['tenant_id']);
        $this->assertSame('Revisar el pedido de restauración', $access['supervision']['reason']);
        $this->assertSame(['Supervisor de plataforma (solo lectura)'], $access['roles']);
        $this->assertContains('tenant.manage', $access['permissions']);
        $this->assertNotContains('tenant.backup', $access['permissions']);
        $this->assertNotContains('credentials.reveal', $access['permissions']);
        $this->assertSame('TENANT', $access['scopes']['quotations']);
        $emails = collect($this->browser($supervisor)->getJson('/api/v1/users')->assertOk()->json('users'))->pluck('email');
        $this->assertContains($admin->email, $emails);

        // No cambia nada: ni altas, ni ediciones, ni la copia completa; cada intento queda anotado.
        $this->browser($supervisor)->postJson('/api/v1/parties', ['party_type' => 'ORGANIZATION', 'legal_name' => 'No debe existir SAC'])
            ->assertForbidden()->assertJsonPath('code', Supervision::READ_ONLY_CODE);
        $this->browser($supervisor)->putJson('/api/v1/tenant/settings', ['name' => 'Otro nombre'])
            ->assertForbidden()->assertJsonPath('code', Supervision::READ_ONLY_CODE);
        $this->browser($supervisor)->getJson('/api/v1/tenant/backups/'.Str::uuid().'/download')->assertForbidden()->assertJsonPath('code', 'PERMISSION_DENIED');
        $this->assertFalse(DB::table('organizations')->where('legal_name', 'No debe existir SAC')->exists());
        $this->assertSame(2, DB::table('platform_audit_logs')->where('user_id', $super->id)->where('action', 'platform.supervision_write_blocked')->count());

        // La sesión de supervisión no abre la consola.
        $this->browser($supervisor)->getJson('/api/v1/superadmin/tenants')->assertForbidden()->assertJsonPath('code', 'SUPERVISION_ACTIVE');

        // La empresa lo ve en su auditoría, con quién, por qué y que fue solo lectura.
        $trail = DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'platform.supervision_started')->first();
        $this->assertSame($super->id, $trail->user_id);
        $this->assertSame('Revisar el pedido de restauración', json_decode($trail->metadata, true)['reason']);
        $this->assertTrue(json_decode($trail->metadata, true)['read_only']);
        $this->assertTrue(DB::table('platform_audit_logs')->where('user_id', $super->id)->where('action', 'platform.supervision_started')->where('entity_id', $this->tenantId)->exists());

        // Salir: borra la sesión de supervisión y devuelve la de la consola.
        $exit = $this->browser($supervisor, [Supervision::RETURN_COOKIE => $console])->postJson('/api/v1/supervision/exit')
            ->assertOk()->assertJsonPath('restored', true);
        $this->assertSame($console, $exit->getCookie('auth_token', false)->getValue());
        $this->assertFalse(DB::table('personal_access_tokens')->where('id', $token->id)->exists());
        $this->assertTrue(DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'platform.supervision_ended')->exists());
        $this->browser($supervisor)->getJson('/api/v1/me/access')->assertUnauthorized();
        $this->browser($console)->getJson('/api/v1/superadmin/tenants')->assertOk();
    }

    public function test_only_the_console_can_supervise_and_the_session_expires(): void
    {
        $this->makeTenant(['CRM']);
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $tenantToken = $admin->createToken('api-token', ['*'], now()->addHour())->plainTextToken;

        // Una cuenta de empresa no puede.
        $this->browser($tenantToken)->postJson("/api/v1/superadmin/tenants/{$this->tenantId}/supervise", ['reason' => 'Quiero ver otra empresa', 'password' => 'Actual123'])
            ->assertForbidden();

        // Vencida, la API ya no la acepta; «resume» devuelve la consola con la cookie guardada.
        [$super, $console] = $this->consoleCookie();
        $expired = $super->createToken(Supervision::tokenName('Revisar un reporte del cliente'), [Supervision::ABILITY_PREFIX.$this->tenantId], now()->subMinute());
        $this->browser($expired->plainTextToken)->getJson('/api/v1/me/access')->assertUnauthorized();
        $resume = $this->browser('', [Supervision::RETURN_COOKIE => $console])->postJson('/api/v1/supervision/resume')->assertOk();
        $this->assertSame($console, $resume->getCookie('auth_token', false)->getValue());

        // «resume» nunca convierte en consola una sesión que no es de superadmin.
        $this->browser('', [Supervision::RETURN_COOKIE => $tenantToken])->postJson('/api/v1/supervision/resume')->assertUnauthorized();
    }

    public function test_the_supervisor_cannot_take_files_each_screen_is_logged_and_the_company_can_cut_access(): void
    {
        $this->makeTenant(['CRM']);
        $admin = $this->makeUser('Administración', ['tenant.manage', 'core.view', 'leads.view', 'leads.export']);
        $adminToken = $admin->createToken('api-token', ['*'], now()->addHour())->plainTextToken;
        [$super, $console] = $this->consoleCookie();

        $supervisor = $this->browser($console)->postJson("/api/v1/superadmin/tenants/{$this->tenantId}/supervise", ['reason' => 'Revisar un reclamo del cliente', 'password' => 'password123'])
            ->assertOk()->getCookie('auth_token', false)->getValue();

        // Quien administra la empresa recibe el aviso en la campana (y el correo queda en cola).
        $notice = DB::table('notifications')->where('tenant_id', $this->tenantId)->where('user_id', $admin->id)->where('event', 'platform.supervision_started')->first();
        $this->assertNotNull($notice);
        $this->assertStringContainsString('Revisar un reclamo del cliente', $notice->body);
        $this->assertTrue(DB::table('outgoing_messages')->where('tenant_id', $this->tenantId)->where('event', 'platform.supervision_started')->where('to_address', $admin->email)->exists());

        // Ni exportar ni descargar: sin permisos de exportar, y la API no entrega archivos.
        $access = $this->browser($supervisor)->getJson('/api/v1/me/access')->assertOk()->json();
        $this->assertEmpty(array_filter($access['permissions'], fn ($code) => str_ends_with($code, '.export')));
        $this->assertContains('leads.view', $access['permissions']);
        $this->browser($supervisor)->getJson('/api/v1/crm/leads')->assertOk();
        $this->browser($supervisor)->getJson('/api/v1/crm/leads?export=1')->assertForbidden();
        $this->browser($supervisor)->postJson('/api/v1/exports', ['resource' => 'leads', 'format' => 'xlsx', 'rows' => 1])->assertForbidden();
        $this->browser($supervisor)->get('/api/v1/customers/template', ['Accept' => 'application/json'])
            ->assertForbidden()->assertJsonPath('code', Supervision::NO_DOWNLOAD_CODE);
        $this->assertTrue(DB::table('platform_audit_logs')->where('user_id', $super->id)->where('action', 'platform.supervision_download_blocked')->exists());
        // La empresa sí la descarga.
        $this->browser($adminToken)->get('/api/v1/customers/template')->assertOk();

        // Cada pantalla que abre queda en las dos auditorías; solo la acepta una sesión de supervisión.
        $this->browser($supervisor)->postJson('/api/v1/supervision/screen', ['path' => '/crm/leads?estado=nuevo', 'title' => 'Leads'])->assertNoContent();
        $this->browser($supervisor)->postJson('/api/v1/supervision/screen', ['path' => 'sin-barra'])->assertStatus(422);
        $this->browser($console)->postJson('/api/v1/supervision/screen', ['path' => '/dashboard'])->assertStatus(409);
        $screen = DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'platform.supervision_screen')->first();
        $this->assertSame('/crm/leads?estado=nuevo', json_decode($screen->metadata, true)['path']);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('user_id', $super->id)->where('action', 'platform.supervision_screen')->count());

        // El administrador ve quién está mirando y corta el acceso; el supervisor vuelve a la consola.
        $active = $this->browser($adminToken)->getJson('/api/v1/tenant/supervision')->assertOk()->json('data');
        $this->assertCount(1, $active);
        $this->assertSame('Revisar un reclamo del cliente', $active[0]['reason']);
        $this->browser($supervisor)->deleteJson('/api/v1/tenant/supervision')->assertForbidden()->assertJsonPath('code', Supervision::READ_ONLY_CODE);
        // Aunque la suscripción haya vencido (sistema en solo lectura), cortar el acceso se puede.
        $this->asPlatform(function () {
            $plan = (string) Str::uuid();
            DB::table('saas_plans')->insert(['id' => $plan, 'code' => 'SUP-'.Str::random(6), 'name' => 'Plan vencido', 'active' => true,
                'modules' => json_encode(['CRM' => true]), 'limits' => '{}', 'monthly_price' => 10, 'currency' => 'PEN']);
            DB::table('tenant_subscriptions')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'plan_id' => $plan, 'status' => 'ACTIVE',
                'starts_at' => now()->subMonths(3), 'ends_at' => now()->subMonths(2), 'configuration' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->browser($adminToken)->putJson('/api/v1/tenant/settings', ['name' => 'Otro nombre'])->assertForbidden()->assertJsonPath('code', 'SUBSCRIPTION_READ_ONLY');
        $this->browser($adminToken)->deleteJson('/api/v1/tenant/supervision')->assertOk()->assertJsonPath('cut', 1);
        $this->assertSame([], $this->browser($adminToken)->getJson('/api/v1/tenant/supervision')->json('data'));
        $this->browser($supervisor)->getJson('/api/v1/me/access')->assertUnauthorized();
        $ended = DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'platform.supervision_ended')->first();
        $this->assertSame('cut_by_tenant', json_decode($ended->metadata, true)['how']);
        $this->assertSame($admin->id, $ended->user_id);
        $this->browser('', [Supervision::RETURN_COOKIE => $console])->postJson('/api/v1/supervision/resume')
            ->assertOk()->assertJsonPath('ended', 'cut');

        // Sin el permiso de administrar, no ve ni corta.
        $seller = $this->makeUser('Ventas', ['leads.view']);
        $this->browser($seller->createToken('api-token', ['*'], now()->addHour())->plainTextToken)->getJson('/api/v1/tenant/supervision')->assertForbidden();
    }
}
