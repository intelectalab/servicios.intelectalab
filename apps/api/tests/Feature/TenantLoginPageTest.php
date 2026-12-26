<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Pantalla de ingreso con la marca de cada empresa (/e/{nombre-corto}): la consulta pública solo
 * entrega nombre, logo, color y bienvenida; un enlace inexistente o de una empresa inactiva no se
 * distingue; el Administrador y la plataforma cambian el enlace con sus reglas.
 */
class TenantLoginPageTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function slug(string $base): string
    {
        return $base.'-'.Str::lower(Str::random(5));
    }

    public function test_the_public_brand_shows_only_the_login_data_of_an_active_company(): void
    {
        Cache::flush();
        $this->makeTenant(['SERVICIOS']);
        $slug = $this->slug('minera');
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $slug]);
        DB::table('company_branding')->insert([
            'tenant_id' => $this->tenantId, 'primary_color' => '#C2410C', 'address' => 'Av. Secreta 123', 'email' => 'interno@minera.test',
            'login_welcome' => 'Bienvenido al sistema de Minera', 'updated_at' => now(),
        ]);
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['trade_name' => 'Minera Prueba']);

        $brand = $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->json();
        $this->assertEqualsCanonicalizing([
            'slug', 'url', 'name', 'logo', 'logo_width', 'logo_height', 'logo_dark', 'favicon', 'primary_color', 'accent_color', 'font', 'default_theme',
            'welcome', 'title', 'highlight', 'background', 'background_image', 'panel_side', 'cards', 'notice', 'notice_until',
        ], array_keys($brand));
        $this->assertSame([$slug, 'Minera Prueba', '#C2410C', 'Bienvenido al sistema de Minera'], [$brand['slug'], $brand['name'], $brand['primary_color'], $brand['welcome']]);
        // Mayúsculas en el enlace: la misma empresa.
        $this->getJson('/api/v1/public/login-brand/'.strtoupper($slug))->assertOk()->assertJsonPath('slug', $slug);

        // Inexistente, mal formado o de una empresa suspendida: igual, 404 (sin decir por qué).
        $this->getJson('/api/v1/public/login-brand/no-existe-'.Str::lower(Str::random(6)))->assertNotFound();
        $this->getJson('/api/v1/public/login-brand/%20--x')->assertNotFound();
        $this->asPlatformFixture(fn () => DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'SUSPENDED']));
        Cache::flush();
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertNotFound();
    }

    public function test_the_admin_changes_the_link_and_the_welcome_with_rules(): void
    {
        Cache::flush();
        $this->makeTenant(['SERVICIOS']);
        $own = $this->tenantId;
        $mine = $this->slug('propia');
        DB::table('tenants')->where('id', $own)->update(['login_slug' => $mine]);
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $reader = $this->makeUser('Ventas', ['core.view']);
        $other = $this->slug('otra');
        $otherTenant = $this->makeTenant(['SERVICIOS']);
        DB::table('tenants')->where('id', $otherTenant)->update(['login_slug' => $other]);
        $this->tenantId = $own;
        DB::statement("SET app.tenant_id = '{$own}'");

        $this->getJson("/api/v1/public/login-brand/{$mine}")->assertOk();

        // Sin permiso, no.
        $this->as($reader);
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => 'nuevo-enlace'])->assertForbidden();

        $this->as($admin);
        foreach (['ab', '-mala', 'mala-', 'dos--guiones', 'con espacio', 'superadmin', 'login', $other] as $bad) {
            $this->putJson('/api/v1/branding/login-page', ['login_slug' => $bad])->assertStatus(422)->assertJsonValidationErrors('login_slug');
        }

        $new = $this->slug('nueva');
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => strtoupper($new), 'login_welcome' => '  Hola equipo  '])
            ->assertOk()->assertJsonPath('login_slug', $new)->assertJsonPath('login_welcome', 'Hola equipo');
        // El anterior deja de funcionar enseguida; el nuevo responde con la bienvenida.
        $this->getJson("/api/v1/public/login-brand/{$mine}")->assertNotFound();
        $this->getJson("/api/v1/public/login-brand/{$new}")->assertOk()->assertJsonPath('welcome', 'Hola equipo');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $own, 'action' => 'branding.login_page']);

        // Cambiar el color se ve enseguida en la pantalla de ingreso.
        $this->putJson('/api/v1/branding', ['primary_color' => '#15803D'])->assertOk();
        $this->getJson("/api/v1/public/login-brand/{$new}")->assertOk()->assertJsonPath('primary_color', '#15803D');
    }

    public function test_a_saved_welcome_is_shown_at_once_on_the_public_brand(): void
    {
        Cache::flush();
        $this->makeTenant(['SERVICIOS']);
        $slug = $this->slug('bienvenida');
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $slug]);
        $this->as($this->makeUser('Administración', ['tenant.manage']));

        // La consulta pública ya quedó guardada en caché sin bienvenida (empresa sin marca todavía).
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('welcome', null);

        // Guardar con el mismo enlace y la bienvenida nueva: la consulta pública la entrega enseguida.
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_welcome' => 'Hola'])
            ->assertOk()->assertJsonPath('login_welcome', 'Hola');
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('welcome', 'Hola');

        // Y al cambiarla otra vez, la nueva; vaciarla la quita.
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_welcome' => 'Bienvenidos al equipo'])->assertOk();
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('welcome', 'Bienvenidos al equipo');
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_welcome' => '   '])->assertOk()->assertJsonPath('login_welcome', null);
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('welcome', null);
    }

    public function test_the_login_panel_takes_up_to_three_info_cards(): void
    {
        Cache::flush();
        $this->makeTenant(['SERVICIOS']);
        $slug = $this->slug('tarjetas');
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $slug]);
        $this->as($this->makeUser('Administración', ['tenant.manage']));

        // Reglas: hasta 3, ícono de la lista, título obligatorio y corto, texto corto; nada de claves de más.
        $card = ['icon' => 'layers', 'title' => 'Fases', 'text' => 'Seguimiento por fases'];
        foreach ([
            'login_cards' => [$card, $card, $card, $card],
            'login_cards.0.icon' => [['icon' => 'bomba', 'title' => 'Fases']],
            'login_cards.0.title' => [['icon' => 'layers', 'title' => str_repeat('a', 41)]],
            'login_cards.0.text' => [['icon' => 'layers', 'title' => 'Fases', 'text' => str_repeat('a', 121)]],
            'login_cards.0' => [['icon' => 'layers', 'title' => 'Fases', 'html' => '<b>x</b>']],
        ] as $field => $cards) {
            $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_cards' => $cards])
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }

        // Guarda limpias (sin espacios, texto vacío = null) y la consulta pública las entrega enseguida.
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('cards', []);
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_cards' => [
            ['icon' => 'layers', 'title' => '  Fases ', 'text' => 'Seguimiento por fases'],
            ['icon' => 'award', 'title' => 'Constancias', 'text' => '  '],
        ]])->assertOk()->assertJsonPath('login_cards.0.title', 'Fases')->assertJsonPath('login_cards.1.text', null);
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()
            ->assertJsonCount(2, 'cards')->assertJsonPath('cards.1.icon', 'award');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenantId, 'action' => 'branding.login_page']);

        // Sin tarjetas: se quitan; si no llegan, quedan como están.
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_welcome' => 'Hola'])->assertOk()->assertJsonCount(2, 'login_cards');
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_cards' => []])->assertOk()->assertJsonPath('login_cards', []);
        $this->assertNull(DB::table('company_branding')->where('tenant_id', $this->tenantId)->value('login_cards'));
    }

    public function test_logout_returns_the_current_link_of_the_session_company(): void
    {
        $this->makeTenant(['SERVICIOS']);
        $slug = $this->slug('salir');
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $slug]);
        $user = $this->makeUser('Ventas', ['core.view']);

        // El enlace sale de la configuración de su empresa; lo que mande el navegador no cuenta.
        $token = $user->createToken('api-token')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/logout', ['login_slug' => 'otra-empresa'])
            ->assertOk()->assertJsonPath('login_slug', $slug);
        $this->assertSame(0, $user->tokens()->count());

        // Empresa sin enlace propio: null (al ingreso general).
        $this->app['auth']->forgetGuards();
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => null]);
        $token = $user->createToken('api-token')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/logout')->assertOk()->assertJsonPath('login_slug', null);

        // Empresa no activa: su enlace mostraría el ingreso general, así que tampoco.
        $this->app['auth']->forgetGuards();
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $slug]);
        $this->asPlatformFixture(fn () => DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'SUSPENDED']));
        $token = $user->createToken('api-token')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/logout')->assertOk()->assertJsonPath('login_slug', null);
    }

    public function test_logout_of_the_platform_account_has_no_company_link(): void
    {
        $admin = $this->superAdmin();
        $token = $admin->createToken('api-token')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/logout')->assertOk()->assertJsonPath('login_slug', null);
    }

    public function test_the_platform_changes_the_link_from_the_console(): void
    {
        Cache::flush();
        $tenantId = $this->makeTenant(['SERVICIOS']);
        $taken = $this->slug('ocupado');
        $this->makeTenant(['SERVICIOS']);
        DB::table('tenants')->where('id', $this->tenantId)->update(['login_slug' => $taken]);
        $this->signIn($this->superAdmin());

        $this->putJson("/api/v1/superadmin/tenants/{$tenantId}/login-slug", ['login_slug' => $taken])->assertStatus(422)->assertJsonValidationErrors('login_slug');
        $new = $this->slug('consola');
        $this->putJson("/api/v1/superadmin/tenants/{$tenantId}/login-slug", ['login_slug' => $new])->assertOk()->assertJsonPath('login_slug', $new);
        // (La ficha de la consola lee con su propio usuario y no ve la empresa creada en esta prueba: se mira la base.)
        $this->assertSame($new, (string) DB::table('tenants')->where('id', $tenantId)->value('login_slug'));
        $this->assertDatabaseHas('platform_audit_logs', ['entity_id' => $tenantId, 'action' => 'tenant.login_slug_changed']);
    }

    public function test_the_platform_sends_the_link_to_the_active_admins(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $tenantId = $this->makeTenant(['SERVICIOS']);
        $slug = $this->slug('enviar');
        DB::table('tenants')->where('id', $tenantId)->update(['login_slug' => $slug]);
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $roleId = DB::table('user_roles')->where('user_id', $admin->id)->value('role_id');
        DB::table('roles')->where('id', $roleId)->update(['code' => 'ADMIN']);
        // Otra persona sin rol de administrador no lo recibe.
        $this->makeUser('Ventas', ['core.view']);
        $this->signIn($this->superAdmin());

        $res = $this->postJson("/api/v1/superadmin/tenants/{$tenantId}/login-link")->assertOk()->json();
        $this->assertSame([$admin->email], $res['sent']);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\TenantLoginLinkMail::class, 1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\TenantLoginLinkMail::class, fn ($mail) => $mail->hasTo($admin->email) && str_ends_with($mail->loginUrl, "/e/{$slug}"));
        $this->assertDatabaseHas('platform_audit_logs', ['entity_id' => $tenantId, 'action' => 'tenant.login_link_sent']);

        // Empresa suspendida: no se envía (su enlace no funciona).
        $this->asPlatformFixture(fn () => DB::table('tenants')->where('id', $tenantId)->update(['status' => 'SUSPENDED']));
        $this->postJson("/api/v1/superadmin/tenants/{$tenantId}/login-link")->assertStatus(422);
    }
}
