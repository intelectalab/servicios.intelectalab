<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Bloque «Casos» de la landing: el superadmin los escribe en la consola; solo se publican con la
 * autorización del cliente y la landing muestra los 3 primeros por orden.
 */
class LandingCaseTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function case(array $data = []): array
    {
        return [
            'author_name' => 'Gerente general', 'author_detail' => 'Integrador de TI · Lima',
            'quote' => 'Cada acta firmada en campo genera la pre-factura en minutos.',
            'metrics' => [['value' => '48→26', 'label' => 'días de cobro']], 'position' => 1, 'published' => true, 'consent_confirmed' => true,
            ...$data,
        ];
    }

    public function test_the_console_manages_cases_and_the_landing_shows_only_the_first_three_published(): void
    {
        DB::connection('pgsql_platform')->table('landing_cases')->delete();
        $this->postJson('/api/v1/superadmin/landing-cases', $this->case())->assertUnauthorized();
        $this->signIn($this->superAdmin());

        // Publicar exige la autorización del cliente; como máximo dos cifras.
        $this->postJson('/api/v1/superadmin/landing-cases', $this->case(['consent_confirmed' => false]))->assertStatus(422)->assertJsonValidationErrors('consent_confirmed');
        $this->postJson('/api/v1/superadmin/landing-cases', $this->case(['metrics' => [['value' => '1', 'label' => 'a'], ['value' => '2', 'label' => 'b'], ['value' => '3', 'label' => 'c']]]))->assertStatus(422);
        $draft = $this->postJson('/api/v1/superadmin/landing-cases', $this->case(['published' => false, 'consent_confirmed' => false, 'author_name' => 'Borrador']))->assertCreated()->json();

        $first = $this->postJson('/api/v1/superadmin/landing-cases', $this->case(['position' => 2, 'author_name' => 'Contadora principal']))->assertCreated()->json();
        $this->assertSame('CP', $first['initials']);
        foreach ([1, 3, 4] as $pos) {
            $this->postJson('/api/v1/superadmin/landing-cases', $this->case(['position' => $pos, 'author_name' => "Caso {$pos}"]))->assertCreated();
        }

        $this->app['auth']->forgetGuards();
        $shown = $this->getJson('/api/v1/public/landing-cases')->assertOk()->json('data');
        $this->assertSame(['Caso 1', 'Contadora principal', 'Caso 3'], array_column($shown, 'author_name'), 'Los 3 primeros publicados, por orden; el borrador no.');
        $this->assertArrayNotHasKey('consent_confirmed', $shown[0]);
        $this->assertEquals([['value' => '48→26', 'label' => 'días de cobro']], $shown[0]['metrics']);

        // Despublicar y borrar.
        $this->signIn($this->superAdmin());
        $this->putJson("/api/v1/superadmin/landing-cases/{$first['id']}", $this->case(['position' => 2, 'author_name' => 'Contadora principal', 'published' => false]))->assertOk()->assertJsonPath('published', false);
        $this->deleteJson("/api/v1/superadmin/landing-cases/{$draft['id']}")->assertOk();
        $this->assertCount(4, $this->getJson('/api/v1/superadmin/landing-cases')->assertOk()->json('data'));
        $this->getJson('/api/v1/superadmin/audit?action=platform.landing_case.delete')->assertOk()->assertJsonPath('data.0.action', 'platform.landing_case.delete');
        $this->postJson('/api/v1/superadmin/dashboard/exports', ['table' => 'landing_cases', 'format' => 'xlsx', 'rows' => 4])->assertSuccessful();

        // La base no deja publicar sin autorización, y las empresas no leen la tabla.
        $this->assertDatabaseRejects(fn () => DB::table('landing_cases')->count());
        try {
            DB::connection('pgsql_platform')->transaction(fn () => DB::connection('pgsql_platform')->table('landing_cases')->where('id', $first['id'])->update(['published' => true, 'consent_confirmed' => false]));
            $this->fail('La base publicó un caso sin autorización.');
        } catch (\Illuminate\Database\QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
