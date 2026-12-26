<?php

namespace Tests\Feature;

use App\Mail\TenantLoginLinkMail;
use App\Models\User;
use App\Services\TenantSite;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** Un subdominio por empresa: a dónde lleva el ingreso, quién entra por cada uno y cuándo se usa. */
class TenantSubdomainTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private const ROOT = 'https://erp.test';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.tenant_url' => self::ROOT, 'app.frontend_url' => self::ROOT]);
    }

    /** Empresa con un usuario que ingresa con contraseña. */
    private function company(bool $ready = true, array $permissions = ['core.view']): array
    {
        $tenant = $this->makeTenant(['SERVICIOS']);
        $slug = 'emp-'.Str::lower(Str::random(8));
        DB::table('tenants')->where('id', $tenant)->update(['login_slug' => $slug, 'subdomain_ready' => $ready ? $slug : null]);
        $user = $this->makeUser('Ventas', $permissions);
        $user->forceFill(['password_hash' => Hash::make('clave-de-prueba-1')])->save();

        return [$tenant, $slug, $user];
    }

    private function login(string $host, User $user, string $password = 'clave-de-prueba-1')
    {
        return $this->postJson("https://{$host}/api/v1/login", ['email' => $user->email, 'password' => $password]);
    }

    public function test_the_general_login_sends_each_account_to_its_own_address(): void
    {
        [, $slug, $user] = $this->company();

        $res = $this->login('erp.test', $user)->assertOk()->assertJsonMissingPath('token');
        $this->assertSame("https://{$slug}.erp.test/ingresar#correo=".rawurlencode($user->email), $res->json('redirect'));
        $this->assertSame(0, $user->tokens()->count());
        // Con la contraseña equivocada no se dice de qué empresa es.
        $this->login('erp.test', $user, 'otra')->assertStatus(422)->assertJsonMissingPath('redirect');
        // «www» también es la dirección general.
        $this->login('www.erp.test', $user)->assertOk()->assertJsonStructure(['redirect']);
        // En su subdominio, entra.
        $this->login("{$slug}.erp.test", $user)->assertOk()->assertJsonStructure(['token'])->assertJsonMissingPath('redirect');
    }

    public function test_while_the_address_is_not_ready_the_general_one_works(): void
    {
        [$tenant, $slug, $user] = $this->company(ready: false);

        $this->login('erp.test', $user)->assertOk()->assertJsonStructure(['token']);
        $this->assertSame(self::ROOT, TenantSite::base($tenant));
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('url', null);
    }

    public function test_a_subdomain_only_admits_accounts_and_sessions_of_its_company(): void
    {
        [, $slug, $user] = $this->company();
        [, $otherSlug, $other] = $this->company();

        $this->login("{$slug}.erp.test", $other)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->login('no-existe.erp.test', $other)->assertStatus(422);
        $this->assertSame(0, $other->tokens()->count());

        $token = $other->createToken('api-token')->plainTextToken;
        $this->withToken($token)->getJson("https://{$slug}.erp.test/api/v1/me")->assertStatus(401)->assertJsonPath('code', 'TENANT_MISMATCH');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("https://{$otherSlug}.erp.test/api/v1/me")->assertOk();
        // Una sesión que ya estaba abierta en la dirección general sigue.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('https://erp.test/api/v1/me')->assertOk();
    }

    public function test_the_platform_does_not_enter_through_a_company_address(): void
    {
        [, $slug] = $this->company();
        $admin = $this->superAdmin();
        $this->login("{$slug}.erp.test", $admin, 'password123')->assertStatus(422);
        $this->signIn($admin);
        $this->getJson("https://{$slug}.erp.test/api/v1/me")->assertStatus(401);
    }

    public function test_a_code_asked_on_the_general_address_is_not_used_on_another_company(): void
    {
        [, $slug] = $this->company();
        [, , $other] = $this->company();
        Cache::put('mfa:abc', ['user_id' => $other->id, 'code_hash' => Hash::make('123456'), 'attempts' => 0, 'remember' => false, 'expires_at' => now()->addMinutes(5)], 300);
        $this->postJson("https://{$slug}.erp.test/api/v1/login/mfa", ['mfa_token' => 'abc', 'code' => '123456'])->assertStatus(422);
        $this->assertSame(0, $other->tokens()->count());
    }

    public function test_changing_the_name_keeps_the_old_address_until_the_new_one_opens(): void
    {
        [$tenant, $old, $user] = $this->company();
        $new = 'nueva-'.Str::lower(Str::random(6));
        DB::table('tenants')->where('id', $tenant)->update(['login_slug' => $new]);

        $token = $user->createToken('api-token')->plainTextToken;
        $this->withToken($token)->getJson("https://{$old}.erp.test/api/v1/me")->assertOk();
        $this->assertNull(TenantSite::url($tenant));
        $this->assertSame([true, true], [$this->listed("{$old}.erp.test"), $this->listed("{$new}.erp.test")]);
        $this->assertTrue($this->listed("{$new}.erp.test", true));
        // Nadie más puede tomar el nombre que todavía abre.
        $this->assertNotSame($old, \App\Services\LoginSlug::forName($old));

        // Como en el servidor: la tarea corre sin ninguna empresa elegida (la base no deja tocar otra).
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        Artisan::call('tenants:subdominios', ['--listo' => "{$new}.erp.test"]);
        $this->assertSame("https://{$new}.erp.test", TenantSite::url($tenant));
        $this->assertSame([false, true], [$this->listed("{$old}.erp.test"), $this->listed("{$new}.erp.test")]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("https://{$old}.erp.test/api/v1/me")->assertStatus(401);
    }

    private function listed(string $host, bool $pending = false): bool
    {
        Artisan::call('tenants:subdominios', $pending ? ['--pendientes' => true] : []);

        return in_array($host, preg_split('/\s+/', trim(Artisan::output())), true);
    }

    public function test_links_and_brand_use_the_company_address_when_ready(): void
    {
        Mail::fake();
        [$tenant, $slug, $user] = $this->company(permissions: ['tenant.manage']);
        DB::table('roles')->where('id', DB::table('user_roles')->where('user_id', $user->id)->value('role_id'))->update(['code' => 'ADMIN']);
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('url', "https://{$slug}.erp.test");

        $this->signIn($user);
        $this->getJson("https://{$slug}.erp.test/api/v1/branding")->assertOk()
            ->assertJsonPath('subdomain', ['root' => 'erp.test', 'url' => "https://{$slug}.erp.test", 'ready' => true]);

        $this->signIn($this->superAdmin());
        $this->postJson("/api/v1/superadmin/tenants/{$tenant}/login-link")->assertOk();
        Mail::assertSent(TenantLoginLinkMail::class, fn ($mail) => $mail->loginUrl === "https://{$slug}.erp.test/ingresar");
    }

    public function test_the_customer_portal_also_belongs_to_its_company_address(): void
    {
        [, $otherSlug] = $this->company();
        $tenant = $this->makeTenant(['PORTAL', 'FINANZAS']);
        $slug = 'emp-'.Str::lower(Str::random(8));
        DB::table('tenants')->where('id', $tenant)->update(['login_slug' => $slug, 'subdomain_ready' => $slug]);
        $client = User::create(['email' => 'cli-'.Str::random(8).'@erp-saas.test', 'password_hash' => Hash::make('clave-de-prueba-1'), 'name' => 'Cliente', 'status' => 'ACTIVE']);
        DB::table('portal_users')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'customer_id' => $this->makeCustomer(), 'user_id' => $client->id,
            'role' => 'PORTAL_ADMIN', 'status' => 'ACTIVE', 'mfa_exempt' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertStringStartsWith("https://{$slug}.erp.test/ingresar#", $this->login('erp.test', $client)->assertOk()->json('redirect'));
        $this->login("{$otherSlug}.erp.test", $client)->assertStatus(422);
        $token = $this->login("{$slug}.erp.test", $client)->assertOk()->assertJsonPath('user.portal', true)->json('token');
        $this->withToken($token)->getJson("https://{$slug}.erp.test/api/v1/portal/me")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("https://{$otherSlug}.erp.test/api/v1/portal/me")->assertStatus(401)->assertJsonPath('code', 'TENANT_MISMATCH');
    }

    public function test_without_the_setting_nothing_changes(): void
    {
        [$tenant, $slug, $user] = $this->company();
        config(['app.tenant_url' => null]);

        $this->login('erp.test', $user)->assertOk()->assertJsonStructure(['token']);
        $this->login("{$slug}.erp.test", $user)->assertOk()->assertJsonStructure(['token']);
        $this->assertNull(TenantSite::url($tenant));
        $this->assertNull(TenantSite::summary($slug, $slug));
        Artisan::call('tenants:subdominios');
        $this->assertSame('', trim(Artisan::output()));
    }

    public function test_the_forwarded_address_is_ignored_in_production(): void
    {
        [, $slug, $user] = $this->company();
        $headers = ['X-Forwarded-Host' => "{$slug}.erp.test"];
        $body = ['email' => $user->email, 'password' => 'clave-de-prueba-1'];
        $this->postJson('http://127.0.0.1/api/v1/login', $body, $headers)->assertOk()->assertJsonStructure(['token']);
        $this->app['env'] = 'production';
        $this->postJson('http://127.0.0.1/api/v1/login', $body, $headers)->assertOk()->assertJsonStructure(['redirect']);
    }
}
