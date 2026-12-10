<?php

namespace Tests\Feature;

use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController;
use App\Services\TenantBackup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/** Consola → Plataforma → Respaldo y mantenimiento. */
class PlatformMaintenanceTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    public function test_the_console_sees_the_server_and_the_company_copies_without_their_content(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $id = (string) Str::uuid();
        DB::table('tenant_backups')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'requested_by' => $admin->id, 'status' => 'READY',
            'file_path' => 'tenant-backups/secreto.zip', 'size_bytes' => 2048, 'rows_count' => 15, 'files_count' => 1,
            'expires_at' => now()->addDay(), 'created_at' => now(),
        ]);

        $file = storage_path('app/'.PlatformMaintenanceController::STATUS_FILE);
        $previous = is_file($file) ? file_get_contents($file) : null;
        file_put_contents($file, json_encode(['generated_at' => '2026-12-10T03:15:00Z', 'keep' => 14, 'items' => [
            ['name' => '20261209_120000_manual', 'label' => 'manual', 'created_at' => '2026-12-09T12:00:00Z', 'size_bytes' => 10, 'database_bytes' => 5, 'commit' => ''],
            ['name' => '20261210_031500_antes_deploy_abc', 'label' => 'antes_deploy_abc', 'created_at' => '2026-12-10T03:15:00Z', 'size_bytes' => 900, 'database_bytes' => 600, 'commit' => '63e8006deadbeefcafe'],
        ]]));

        try {
            $this->signIn($this->superAdmin());
            $data = $this->getJson('/api/v1/superadmin/maintenance')->assertOk()->json();
        } finally {
            $previous === null ? @unlink($file) : file_put_contents($file, $previous);
        }

        $this->assertGreaterThan(0, $data['server']['database_size']);
        $this->assertGreaterThan(100, $data['server']['database_tables']);
        $this->assertSame(PHP_VERSION, $data['server']['php']);
        $this->assertSame(14, $data['server_backups']['keep']);
        $this->assertSame('antes_deploy_abc', $data['server_backups']['items'][0]['label']); // lo más reciente primero
        $this->assertSame('63e8006deadb', $data['server_backups']['items'][0]['commit']);

        // La consola lee las copias con su propio usuario de base (aquí no ve la fila sin confirmar de esta
        // prueba): se comprueba que nunca reciba la ruta del archivo, ni en la respuesta ni en la función.
        $this->assertIsArray($data['tenant_backups']);
        foreach ($data['tenant_backups'] as $row) {
            $this->assertArrayNotHasKey('file_path', $row);
        }
        $result = DB::selectOne("SELECT pg_get_function_result('platform_tenant_backups(integer)'::regprocedure) AS r")->r;
        $this->assertStringNotContainsString('file_path', $result);
        $this->assertStringContainsString('tenant_name', $result);
        $this->assertFalse((bool) DB::selectOne("SELECT has_function_privilege('erp_app', 'platform_tenant_backups(integer)', 'EXECUTE') AS ok")->ok);
        $this->assertSame(TenantBackup::DEFAULT_RETENTION_HOURS, $data['settings']['backup_retention_hours']);
    }

    public function test_settings_and_cache_are_validated_and_audited_and_only_for_the_console(): void
    {
        $this->makeTenant();
        $tenantAdmin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $super = $this->superAdmin();
        $this->signIn($super);

        $this->putJson('/api/v1/superadmin/maintenance/settings', ['backup_reminder_days' => 0, 'backup_retention_hours' => 500])
            ->assertStatus(422)->assertJsonValidationErrors(['backup_reminder_days', 'backup_retention_hours']);
        $this->putJson('/api/v1/superadmin/maintenance/settings', ['backup_reminder_days' => 10, 'backup_retention_hours' => 24])->assertOk();
        $this->assertSame([10, 24], [TenantBackup::reminderDays(), TenantBackup::retentionHours()]);

        $this->postJson('/api/v1/superadmin/maintenance/clear-cache')->assertOk();
        $actions = DB::table('platform_audit_logs')->where('user_id', $super->id)->pluck('action')->all();
        $this->assertContains('platform.maintenance_settings_updated', $actions);
        $this->assertContains('platform.cache_cleared', $actions);
        // Tras limpiar, los ajustes siguen (se guardan en la base, no en la caché).
        $this->assertSame(24, TenantBackup::retentionHours());

        // Pedidos de restauración: estado válido, respuesta al cerrarlo y que exista.
        $missing = (string) Str::uuid();
        $this->putJson("/api/v1/superadmin/maintenance/restore-requests/{$missing}", ['status' => 'OPEN'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("/api/v1/superadmin/maintenance/restore-requests/{$missing}", ['status' => 'DONE'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->putJson("/api/v1/superadmin/maintenance/restore-requests/{$missing}", ['status' => 'IN_PROGRESS'])->assertNotFound();
        $this->assertIsArray($this->getJson('/api/v1/superadmin/maintenance')->assertOk()->json('restore_requests'));

        // Un administrador de empresa no entra a la consola.
        $this->as($tenantAdmin);
        $this->putJson("/api/v1/superadmin/maintenance/restore-requests/{$missing}", ['status' => 'IN_PROGRESS'])->assertForbidden();
        $this->getJson('/api/v1/superadmin/maintenance')->assertForbidden();
        $this->postJson('/api/v1/superadmin/maintenance/clear-cache')->assertForbidden();
    }
}
