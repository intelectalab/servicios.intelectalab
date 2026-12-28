<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** «Quitar código» a un superadmin: entra a la consola solo con su contraseña. */
class SuperAdminMfaExemptTest extends TestCase
{
    use DatabaseTransactions;
    use PlatformSession;

    private function change(User $target, bool $exempt, string $password = 'password123')
    {
        return $this->postJson("/api/v1/superadmin/users/{$target->id}/mfa", ['exempt' => $exempt, 'password' => $password]);
    }

    private function login(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken('')->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password123']);
    }

    public function test_the_code_is_required_until_someone_removes_it(): void
    {
        Mail::fake();
        [$admin, $boss] = [$this->superAdmin(), $this->superAdmin()];
        $this->login($boss)->assertOk()->assertJsonPath('mfa_required', true)->assertJsonMissingPath('token');

        $this->signIn($admin);
        $this->change($boss, true)->assertOk();
        $this->assertDatabaseHas('platform_audit_logs', ['user_id' => $admin->id, 'action' => 'platform.super_admin_mfa_removed', 'entity_id' => $boss->id]);

        $token = $this->login($boss)->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/superadmin/users')->assertOk();

        // Los demás siguen con código, y una sesión sin él no entra.
        $this->login($admin)->assertJsonPath('mfa_required', true);
        $this->signIn($admin, mfa: false);
        $this->getJson('/api/v1/superadmin/users')->assertForbidden()->assertJsonPath('code', 'MFA_REQUIRED');
    }

    public function test_an_exempt_account_can_change_platform_tables(): void
    {
        [$admin, $boss] = [$this->superAdmin(), $this->superAdmin()];
        $this->signIn($admin);
        $this->change($boss, true)->assertOk();

        // La base acepta el cambio de un plan con la sesión sin código de la cuenta eximida, y de nadie más.
        $touch = function (User $user): void {
            $token = $user->createToken('t', ['*'], now()->addHour())->accessToken;
            DB::transaction(function () use ($token) {
                DB::statement("SELECT set_config('app.platform_token', ?, true)", [(string) $token->getKey()]);
                DB::table('saas_plans')->limit(1)->update(['updated_at' => now()]);
            });
        };
        $touch($boss);
        $this->expectException(QueryException::class);
        $touch($admin);
    }

    public function test_every_console_screen_opens_the_same_without_code(): void
    {
        [$admin, $boss] = [$this->superAdmin(), $this->superAdmin()];
        $this->signIn($admin);
        $this->change($boss, true)->assertOk();

        $paths = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/v1/superadmin/'))
            ->map(fn ($r) => '/'.str_replace(['{page}', '{tenant}'], ['terminos', (string) DB::table('tenants')->value('id')], $r->uri()))
            ->reject(fn ($path) => str_contains($path, '{'))->values();
        $this->assertGreaterThan(20, $paths->count());

        foreach ($paths as $path) {
            $this->signIn($admin);
            $withCode = $this->getJson($path)->status();
            $this->signIn($boss, mfa: false);
            $this->assertSame($withCode, $this->getJson($path)->status(), $path);
            $this->assertSame(200, $withCode, $path);
        }
    }

    public function test_requiring_it_again_closes_the_sessions_opened_without_code(): void
    {
        [$admin, $boss] = [$this->superAdmin(), $this->superAdmin()];
        $this->signIn($admin);
        $this->change($boss, true)->assertOk();
        $token = $this->login($boss)->json('token');

        $this->signIn($admin);
        $this->change($boss, false)->assertOk();
        $this->assertFalse($boss->fresh()->mfa_exempt);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/superadmin/users')->assertUnauthorized();
    }

    public function test_it_asks_for_the_password_and_a_session_with_code(): void
    {
        [$admin, $boss, $other] = [$this->superAdmin(), $this->superAdmin(), $this->superAdmin()];
        $this->signIn($admin);
        $this->change($boss, true, 'incorrecta')->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertFalse($boss->fresh()->mfa_exempt);
        $this->assertDatabaseHas('platform_audit_logs', ['user_id' => $admin->id, 'action' => 'platform.super_admin_mfa_denied']);

        $this->change($boss, true)->assertOk();
        $this->signIn($boss, mfa: false);
        $this->change($other, true)->assertForbidden();
        $this->assertFalse($other->fresh()->mfa_exempt);
    }

    public function test_removing_the_access_brings_the_code_back(): void
    {
        [$admin, $boss] = [$this->superAdmin(), $this->superAdmin()];
        $this->signIn($admin);
        $this->change($boss, true)->assertOk();
        $this->postJson("/api/v1/superadmin/users/{$boss->id}/revoke")->assertOk();
        $this->assertFalse($boss->fresh()->mfa_exempt);
        $this->change($boss, true)->assertUnprocessable();
    }

    public function test_the_database_rejects_it_without_a_verified_session(): void
    {
        $boss = $this->superAdmin();
        DB::statement("SELECT set_config('app.platform_token', '', true)");
        $this->expectException(QueryException::class);
        $boss->forceFill(['mfa_exempt' => true])->save();
    }
}
