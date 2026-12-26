<?php

namespace Tests\Feature;

use App\Mail\PlatformErrorMail;
use App\Modules\Subscription\Support\PlatformErrors;
use App\Modules\Subscription\Support\PlatformSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** Consola → Plataforma → Errores del sistema. */
class PlatformErrorsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.platform_errors' => true]);
        RateLimiter::clear('platform-errors:web-new');
        RateLimiter::clear('platform-errors:mails');
        // La configuración se guarda en caché: cada prueba empieza sin correos.
        Cache::forget('platform-settings:errors');
        $this->errors()->delete();
        DB::connection('pgsql_platform')->table('platform_settings')->where('key', 'errors')->delete();
    }

    protected function tearDown(): void
    {
        Cache::forget('platform-settings:errors');
        parent::tearDown();
    }

    private function errors()
    {
        return DB::connection('pgsql_platform')->table('platform_errors');
    }

    private function failingRoute(string $message): string
    {
        $path = 'api/v1/prueba-'.Str::random(6).'/{id}';
        Route::get($path, fn () => throw new \RuntimeException($message))->middleware('api');

        return '/'.$path;
    }

    public function test_an_api_failure_is_stored_once_and_repeats_add_up_without_private_data(): void
    {
        $route = $this->failingRoute('Falló el pedido 15 de ana@correo.pe con token=abc123 y RUC 20123456789');
        $this->getJson(str_replace('{id}', '10', $route).'?clave=secreta')->assertStatus(500);
        $this->getJson(str_replace('{id}', '20', $route))->assertStatus(500);

        $row = $this->errors()->sole();
        $this->assertSame(2, $row->occurrences);
        $this->assertSame('API', $row->source);
        $this->assertSame(500, $row->http_status);
        $this->assertSame('GET '.$route, $row->route);
        $all = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (['ana@correo.pe', 'abc123', '20123456789', 'secreta'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
    }

    public function test_a_database_failure_does_not_store_the_values_of_the_query(): void
    {
        $path = '/api/v1/prueba-'.Str::random(6);
        Route::get($path, fn () => DB::transaction(fn () => DB::select('SELECT ?::text FROM tabla_que_no_existe', ['Dato Reservado SAC'])));
        $this->getJson($path)->assertStatus(500);

        $row = $this->errors()->sole();
        $this->assertStringContainsString('tabla_que_no_existe', $row->message);
        $this->assertStringNotContainsString('Dato Reservado', json_encode($row));
    }

    public function test_expected_answers_are_not_errors(): void
    {
        $this->getJson('/api/v1/no-existe')->assertNotFound();
        $this->getJson('/api/v1/superadmin/errors')->assertUnauthorized();
        $this->postJson('/api/v1/public/client-errors', [])->assertStatus(422);
        $this->assertSame(0, $this->errors()->count());
    }

    public function test_a_screen_reports_its_failure_and_the_server_decides_the_company(): void
    {
        $this->makeTenant();
        $other = (string) Str::uuid();
        $this->postJson('/api/v1/public/client-errors', [
            'message' => 'Cannot read properties of undefined', 'route' => '/finance/invoices/'.$other.'?token=x', 'stack' => "a\nb",
            'tenant_id' => $this->tenantId,
        ])->assertStatus(202);

        $row = $this->errors()->sole();
        $this->assertSame('WEB', $row->source);
        $this->assertSame('/finance/invoices/{id}', $row->route);
        $this->assertNull($row->target_tenant_id, 'La empresa que manda el navegador no se usa.');
        $this->assertSame("a\nb", $row->stack);
    }

    public function test_the_console_resolves_with_a_note_and_a_repeat_reopens_but_an_ignored_one_stays(): void
    {
        $id = PlatformErrors::record(['source' => 'TASK', 'message' => 'No abrió el archivo 1', 'route' => 'sla:watch']);
        $sa = $this->superAdmin();
        $this->signIn($sa);

        $this->getJson('/api/v1/superadmin/errors')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('settings.emails', []);
        $this->getJson("/api/v1/superadmin/errors/{$id}")->assertOk()->assertJsonPath('occurrences', 1);
        $this->getJson('/api/v1/superadmin/errors/'.Str::uuid())->assertNotFound();
        $this->putJson("/api/v1/superadmin/errors/{$id}", ['status' => 'OTRO'])->assertStatus(422);
        $this->putJson("/api/v1/superadmin/errors/{$id}", ['status' => 'RESOLVED', 'note' => 'Corregido'])
            ->assertOk()->assertJsonPath('status', 'RESOLVED')->assertJsonPath('note', 'Corregido')->assertJsonPath('resolved_by_name', $sa->name);
        $this->assertTrue(DB::table('platform_audit_logs')->where('action', 'platform.error.status_changed')->where('entity_id', $id)->exists());

        $this->assertSame($id, PlatformErrors::record(['source' => 'TASK', 'message' => 'No abrió el archivo 2', 'route' => 'sla:watch']));
        $row = $this->errors()->sole();
        $this->assertSame(['OPEN', 2, null], [$row->status, $row->occurrences, $row->resolved_at]);

        $this->putJson("/api/v1/superadmin/errors/{$id}", ['status' => 'IGNORED'])->assertOk();
        PlatformErrors::record(['source' => 'TASK', 'message' => 'No abrió el archivo 3', 'route' => 'sla:watch']);
        $this->assertSame('IGNORED', $this->errors()->sole()->status);
    }

    public function test_alerts_are_off_until_an_address_is_saved_and_do_not_flood(): void
    {
        Mail::fake();
        $fail = fn (string $message) => PlatformErrors::record(['source' => 'TASK', 'message' => $message, 'route' => 'tarea']);
        $id = $fail('Falla uno');
        Mail::assertNothingSent();

        $this->signIn($this->superAdmin());
        $this->postJson('/api/v1/superadmin/errors/test-mail')->assertStatus(422);
        $this->putJson('/api/v1/superadmin/errors/settings', ['emails' => ['mal'], 'cooldown_minutes' => 60])->assertStatus(422);
        $this->putJson('/api/v1/superadmin/errors/settings', ['emails' => ['Soporte@Empresa.pe'], 'cooldown_minutes' => 60])
            ->assertOk()->assertJsonPath('settings.emails', ['soporte@empresa.pe']);
        $this->postJson('/api/v1/superadmin/errors/test-mail')->assertOk()->assertJsonPath('sent', 1);
        Mail::assertSent(PlatformErrorMail::class, 1);

        $fail('Falla uno');
        $fail('Falla uno');
        Mail::assertSent(PlatformErrorMail::class, 2); // la prueba y un solo aviso: la repetición espera
        $this->assertStringContainsString('/superadmin/errores?error='.$id, (string) Mail::sent(PlatformErrorMail::class)->last()->url);

        // Una resuelta que vuelve avisa aunque no haya pasado la espera.
        $this->putJson("/api/v1/superadmin/errors/{$id}", ['status' => 'RESOLVED'])->assertOk();
        $fail('Falla uno');
        Mail::assertSent(PlatformErrorMail::class, 3);
        Mail::assertSent(PlatformErrorMail::class, fn ($mail) => str_starts_with($mail->subjectLine, 'Volvió'));

        // Quitar los correos apaga los avisos.
        $this->putJson('/api/v1/superadmin/errors/settings', ['emails' => [], 'cooldown_minutes' => 60])->assertOk();
        $fail('Falla dos');
        Mail::assertSent(PlatformErrorMail::class, 3);
    }

    public function test_only_the_platform_reaches_the_errors(): void
    {
        $this->makeTenant();
        $user = $this->makeUser('Administración', ['tenant.manage']);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/superadmin/errors')->assertForbidden();

        $this->assertFalse(DB::selectOne("SELECT has_table_privilege(current_user, 'platform_errors', 'SELECT, INSERT, UPDATE, DELETE') AS ok")->ok);
        $this->assertFalse(DB::selectOne("SELECT has_function_privilege(current_user, 'platform_error_tenant(uuid, text)', 'EXECUTE') AS ok")->ok);
    }

    public function test_old_errors_are_removed(): void
    {
        foreach (['uno', 'dos', 'tres'] as $name) {
            PlatformErrors::record(['source' => 'TASK', 'message' => $name, 'route' => 'tarea']);
        }
        $this->errors()->where('message', 'uno')->update(['status' => 'RESOLVED', 'last_seen_at' => now()->subDays(91)]);
        $this->errors()->where('message', 'dos')->update(['last_seen_at' => now()->subDays(91)]);
        $this->assertSame(1, PlatformErrors::prune());
        $this->assertSame(0, $this->errors()->where('message', 'uno')->count());
        $this->assertSame(['emails' => [], 'cooldown_minutes' => 60], PlatformErrors::settings());
        $this->assertNull(PlatformSettings::get(PlatformErrors::SETTINGS_KEY));
    }
}
