<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Documentos legales (términos, privacidad, cookies, nivel de servicio): versiones que no se
 * modifican una vez publicadas, revisión legal, página pública y la aceptación guardada al
 * registrar una empresa.
 */
class LegalDocumentsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function signupPayload(array $overrides = []): array
    {
        $planId = $this->asPlatform(fn () => DB::table('saas_plans')->insertGetId([
            'code' => 'TEST-'.Str::random(6), 'name' => 'Plan de prueba', 'active' => true, 'is_public' => true,
            'monthly_price' => 349, 'annual_price' => 3490, 'currency' => 'PEN', 'has_trial' => true, 'trial_days' => 15,
            'modules' => json_encode(['SERVICIOS' => true]),
        ], 'id'));

        return $overrides + [
            'plan_id' => $planId, 'billing_period' => 'MONTHLY', 'ruc' => '20'.random_int(100000000, 999999999),
            'razon_social' => 'Empresa Legal SAC', 'nombres' => 'Ana', 'apellidos' => 'Prueba',
            'email' => 'legal-'.Str::lower(Str::random(8)).'@erp-saas.test', 'password' => 'password123', 'accept_terms' => true,
        ];
    }

    public function test_the_four_documents_are_published_and_shown_with_the_review_notice(): void
    {
        foreach (['terminos' => 'TERMS', 'privacidad' => 'PRIVACY', 'cookies' => 'COOKIES', 'nivel-de-servicio' => 'SLA'] as $page => $kind) {
            $doc = $this->getJson("/api/v1/public/legal/{$page}")->assertOk()->json();
            $this->assertSame($kind, $doc['kind']);
            $this->assertFalse($doc['legal_reviewed'], 'La primera versión espera la revisión del abogado.');
            $this->assertNotSame('', trim(strip_tags($doc['body_html'])));
        }
        $this->getJson('/api/v1/public/legal/otra')->assertNotFound();
        $this->assertSame(['terminos', 'privacidad'], array_keys($this->getJson('/api/v1/public/legal-signup')->assertOk()->json()));
    }

    public function test_a_new_version_is_drafted_published_and_the_previous_one_is_kept(): void
    {
        $this->signIn($this->superAdmin());
        $before = $this->getJson('/api/v1/superadmin/legal/terminos')->assertOk()->json();
        $old = $before['current'];

        $draft = $this->postJson('/api/v1/superadmin/legal/terminos/versions')->assertCreated()->json();
        $this->assertSame($old['version'] + 1, $draft['version']);
        $this->assertSame('DRAFT', $draft['status']);
        // Un solo borrador por tipo: pedir otra versión devuelve el mismo.
        $this->assertSame($draft['id'], $this->postJson('/api/v1/superadmin/legal/terminos/versions')->assertOk()->json('id'));

        // Sin resumen de cambios no se publica.
        $this->postJson("/api/v1/superadmin/legal/versions/{$draft['id']}/publish")->assertStatus(422)->assertJsonValidationErrors('change_summary');

        $saved = $this->putJson("/api/v1/superadmin/legal/versions/{$draft['id']}", [
            'title' => 'Términos y condiciones del servicio', 'lock_version' => $draft['lock_version'],
            'body_html' => '<h2>1. Servicio</h2><p onclick="x()">Texto nuevo</p><script>alert(1)</script>',
            'change_summary' => 'Se cambia el plazo de aviso de precios.',
        ])->assertOk()->json();
        $this->assertStringNotContainsString('<script', $saved['body_html']);
        $this->assertStringNotContainsString('onclick', $saved['body_html']);
        // Una versión vieja no pisa lo guardado.
        $this->putJson("/api/v1/superadmin/legal/versions/{$draft['id']}", ['title' => 'X', 'lock_version' => 0])->assertStatus(409);

        $published = $this->postJson("/api/v1/superadmin/legal/versions/{$draft['id']}/publish", ['legal_reviewed' => true])->assertOk()->json();
        $this->assertSame('PUBLISHED', $published['status']);
        $this->assertTrue($published['legal_reviewed']);

        $list = $this->getJson('/api/v1/superadmin/legal/terminos')->assertOk()->json();
        $this->assertSame($draft['id'], $list['current']['id']);
        $this->assertSame('REPLACED', collect($list['data'])->firstWhere('id', $old['id'])['status']);
        $this->assertStringContainsString('Texto nuevo', $this->getJson('/api/v1/public/legal/terminos')->json('body_html'));

        // Lo publicado ya no se edita ni se borra desde la consola.
        $this->putJson("/api/v1/superadmin/legal/versions/{$draft['id']}", ['title' => 'Otro'])->assertStatus(422);
        $this->deleteJson("/api/v1/superadmin/legal/versions/{$draft['id']}")->assertStatus(422);

    }

    public function test_the_database_refuses_to_change_or_delete_a_published_text(): void
    {
        $id = DB::connection('pgsql_platform')->table('legal_documents')->where('kind', 'PRIVACY')->where('status', 'PUBLISHED')->value('id');
        $db = DB::connection('pgsql_platform');
        foreach ([
            fn () => $db->table('legal_documents')->where('id', $id)->update(['body_html' => '<p>otro</p>']),
            fn () => $db->table('legal_documents')->where('id', $id)->update(['status' => 'DRAFT']),
            fn () => $db->table('legal_documents')->where('id', $id)->delete(),
        ] as $attempt) {
            try {
                $db->transaction($attempt);
                $this->fail('La base dejó cambiar un documento publicado.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('P0001', $e->getMessage());
            }
        }
        // La app de las empresas solo lee: no escribe documentos ni lee aceptaciones.
        foreach ([fn () => DB::table('legal_documents')->where('id', $id)->update(['title' => 'x']), fn () => DB::table('legal_acceptances')->count()] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('La app pudo tocar los documentos legales.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_reviewing_a_draft_or_deleting_it(): void
    {
        $this->signIn($this->superAdmin());
        $draft = $this->postJson('/api/v1/superadmin/legal/cookies/versions')->assertCreated()->json();
        $this->postJson("/api/v1/superadmin/legal/versions/{$draft['id']}/reviewed")->assertStatus(422);
        $this->deleteJson("/api/v1/superadmin/legal/versions/{$draft['id']}")->assertOk();
        $this->assertNull(DB::connection('pgsql_platform')->table('legal_documents')->where('id', $draft['id'])->first());

        $current = $this->getJson('/api/v1/superadmin/legal/cookies')->json('current');
        $reviewed = $this->postJson("/api/v1/superadmin/legal/versions/{$current['id']}/reviewed")->assertOk()->json();
        $this->assertTrue($reviewed['legal_reviewed']);
        $this->assertNotNull($reviewed['reviewed_by_name']);
        $this->assertTrue($this->getJson('/api/v1/public/legal/cookies')->json('legal_reviewed'));
    }

    public function test_signing_up_requires_accepting_and_records_which_versions(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/tenants/register', $this->signupPayload(['accept_terms' => false]))
            ->assertStatus(422)->assertJsonValidationErrors('accept_terms');

        $data = $this->signupPayload();
        $code = $this->withHeader('User-Agent', 'Navegador de prueba')->postJson('/api/v1/tenants/register', $data)->assertCreated()->json('tenant_code');
        $tenantId = DB::table('tenants')->where('code', $code)->value('id');
        $this->assertNotNull($tenantId);

        $rows = DB::connection('pgsql_platform')->table('legal_acceptances')->where('registered_tenant_id', $tenantId)->orderBy('kind')->get();
        $this->assertSame(['PRIVACY', 'TERMS'], $rows->pluck('kind')->all());
        $this->assertSame(strtolower($data['email']), $rows[0]->email);
        $this->assertSame('Navegador de prueba', $rows[0]->user_agent);
        $this->assertSame($data['ruc'], $rows[0]->ruc);

        // La consola los ve y los busca.
        $this->signIn($this->superAdmin());
        $found = $this->getJson('/api/v1/superadmin/legal/terminos/acceptances?q='.urlencode($data['ruc']))->assertOk()->json();
        $this->assertSame(1, $found['meta']['total']);
        $this->assertGreaterThanOrEqual(1, $this->getJson('/api/v1/superadmin/legal/terminos')->json('current.acceptances'));
    }

    public function test_without_a_published_version_nobody_can_sign_up(): void
    {
        Mail::fake();
        $data = $this->signupPayload();
        // Sin versión vigente de los términos (la publicada pasa a reemplazada).
        DB::connection('pgsql_platform')->table('legal_documents')->where('kind', 'TERMS')->where('status', 'PUBLISHED')
            ->update(['status' => 'REPLACED', 'replaced_at' => now()]);

        $this->postJson('/api/v1/tenants/register', $data)->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->assertFalse(DB::table('users')->where('email', strtolower($data['email']))->exists(), 'No debe quedar una empresa a medias.');
    }

    public function test_only_superadmins_reach_the_console(): void
    {
        $this->makeTenant();
        $this->signIn($this->makeUser('Admin de empresa', ['users.view']));
        $this->getJson('/api/v1/superadmin/legal/terminos')->assertForbidden();
    }
}
