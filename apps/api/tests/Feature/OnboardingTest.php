<?php

namespace Tests\Feature;

use App\Modules\Services\Models\Service;
use App\Modules\Services\Models\ServiceCategory;
use App\Modules\Services\Models\ServicePrice;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Asistente de puesta en marcha (/bienvenida) y plantillas por rubro.
 * HU-P-SEC-11 / HU-ONB-TEMPLATES
 */
class OnboardingTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    public function test_requires_tenant_manage_permission_to_access_onboarding(): void
    {
        $this->makeTenant();
        $operator = $this->makeUser('Operaciones', ['services.view']);
        $this->as($operator);

        $this->getJson('/api/v1/onboarding/status')->assertForbidden();
        $this->putJson('/api/v1/onboarding/progress', ['current_step' => 2])->assertForbidden();
        $this->getJson('/api/v1/onboarding/templates')->assertForbidden();
        $this->postJson('/api/v1/onboarding/templates/apply', [
            'industry' => 'mantenimiento',
            'services' => [],
        ])->assertForbidden();
    }

    public function test_admin_can_get_onboarding_status_and_defaults(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $this->as($admin);

        $res = $this->getJson('/api/v1/onboarding/status')->assertOk()->json();

        $this->assertFalse($res['completed']);
        $this->assertSame(1, $res['current_step']);
        $this->assertIsArray($res['completed_steps']);
        $this->assertArrayHasKey('tenant_info', $res);
        $this->assertArrayHasKey('stats', $res);
        $this->assertArrayHasKey('branches_count', $res['stats']);
        $this->assertArrayHasKey('users_count', $res['stats']);
        $this->assertArrayHasKey('services_count', $res['stats']);
    }

    public function test_admin_can_update_onboarding_progress_and_complete(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $this->as($admin);

        // Actualizar paso 2 y registrar paso 1 como completado
        $res = $this->putJson('/api/v1/onboarding/progress', [
            'current_step' => 2,
            'completed_steps' => [1],
            'industry' => 'desarrollo',
        ])->assertOk()->json();

        $this->assertSame(2, $res['current_step']);
        $this->assertContains(1, $res['completed_steps']);
        $this->assertSame('desarrollo', $res['industry']);
        $this->assertFalse($res['completed']);

        // Marcar onboarding como completado
        $completedRes = $this->putJson('/api/v1/onboarding/progress', [
            'completed' => true,
        ])->assertOk()->json();

        $this->assertTrue($completedRes['completed']);
        $this->assertNotNull($completedRes['completed_at']);
        $this->assertContains(7, $completedRes['completed_steps']);
    }

    public function test_admin_can_fetch_industry_templates(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $this->as($admin);

        $templates = $this->getJson('/api/v1/onboarding/templates')->assertOk()->json();

        $this->assertCount(5, $templates);
        $ids = array_column($templates, 'id');
        $this->assertContains('mantenimiento', $ids);
        $this->assertContains('desarrollo', $ids);
        $this->assertContains('consultoria', $ids);
        $this->assertContains('seguridad', $ids);
        $this->assertContains('limpieza', $ids);

        foreach ($templates as $t) {
            $this->assertNotEmpty($t['name']);
            $this->assertNotEmpty($t['icon']);
            $this->assertNotEmpty($t['description']);
            $this->assertNotEmpty($t['category']);
            $this->assertNotEmpty($t['services']);
            $this->assertGreaterThanOrEqual(3, count($t['services']));
        }
    }

    public function test_admin_can_apply_industry_templates_to_service_catalog(): void
    {
        $tenantId = $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage']);
        $this->as($admin);

        $templates = $this->getJson('/api/v1/onboarding/templates')->json();
        $mantenimiento = collect($templates)->firstWhere('id', 'mantenimiento');

        $payload = [
            'industry' => 'mantenimiento',
            'services' => array_slice(array_map(fn ($s) => [
                'code' => $s['code'],
                'name' => $s['name'],
                'category' => $mantenimiento['category'],
                'unit' => $s['unit'],
                'billing_mode' => $s['billing_mode'],
                'price' => $s['price'],
                'description' => $s['description'],
                'frequency' => $s['frequency'] ?? null,
            ], $mantenimiento['services']), 0, 3),
        ];

        $res = $this->postJson('/api/v1/onboarding/templates/apply', $payload)->assertCreated()->json();

        $this->assertSame(3, $res['imported_count']);
        $this->assertCount(3, $res['services']);

        // Verificar que los servicios se insertaron en la base de datos
        foreach ($payload['services'] as $expected) {
            $service = Service::where('tenant_id', $tenantId)->where('code', $expected['code'])->first();
            $this->assertNotNull($service, "El servicio {$expected['code']} debió crearse.");
            $this->assertSame('ACTIVE', $service->status);
            $this->assertSame($expected['name'], $service->name);

            // Verificar precio activo
            $price = ServicePrice::where('service_id', $service->id)->where('active', true)->first();
            $this->assertNotNull($price);
            $this->assertEquals($expected['price'], (float) $price->amount);
        }

        // Aplicar la plantilla otra vez (recargar el asistente, reintento) no duplica el catálogo.
        $again = $this->postJson('/api/v1/onboarding/templates/apply', $payload)->assertCreated()->json();
        $this->assertSame(0, $again['imported_count']);
        $this->assertCount(3, $again['skipped']);
        $this->assertSame(3, Service::where('tenant_id', $tenantId)->count());

        // Solo frecuencias que la base acepta: una anual mal escrita es un 422, no un error del servidor.
        $this->postJson('/api/v1/onboarding/templates/apply', [
            'industry' => 'mantenimiento',
            'services' => [[
                'code' => 'MAN-ANUAL', 'name' => 'Revisión anual', 'category' => 'Mantenimiento y Soporte',
                'unit' => 'año', 'billing_mode' => 'RECURRING', 'frequency' => 'ANNUAL', 'price' => 900,
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors('services.0.frequency');
        $this->postJson('/api/v1/onboarding/templates/apply', [
            'industry' => 'mantenimiento',
            'services' => [[
                'code' => 'MAN-ANUAL', 'name' => 'Revisión anual', 'category' => 'Mantenimiento y Soporte',
                'unit' => 'año', 'billing_mode' => 'RECURRING', 'frequency' => 'YEARLY', 'price' => 900,
            ]],
        ])->assertCreated()->assertJsonPath('imported_count', 1);

        // Una empresa creada con la configuración como arreglo vacío ([]) también guarda su avance.
        DB::table('tenants')->where('id', $tenantId)->update(['configuration' => DB::raw("'[]'::jsonb")]);
        $this->putJson('/api/v1/onboarding/progress', ['current_step' => 2])->assertOk();
        $this->assertSame(2, json_decode(DB::table('tenants')->where('id', $tenantId)->value('configuration'), true)['onboarding']['current_step']);

        // El avance del asistente solo toca su propia clave: lo demás de la configuración se conserva.
        DB::table('tenants')->where('id', $tenantId)->update(['configuration' => DB::raw("COALESCE(configuration, '{}'::jsonb) || '{\"otra\": 1}'::jsonb")]);
        $this->putJson('/api/v1/onboarding/progress', ['current_step' => 5])->assertOk();
        $configuration = json_decode(DB::table('tenants')->where('id', $tenantId)->value('configuration'), true);
        $this->assertSame(1, $configuration['otra']);
        $this->assertSame(5, $configuration['onboarding']['current_step']);
    }
}
