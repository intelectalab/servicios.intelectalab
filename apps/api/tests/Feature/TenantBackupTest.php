<?php

namespace Tests\Feature;

use App\Mail\RestoreRequestMail;
use App\Models\User;
use App\Modules\Documents\Support\DocumentStore;
use App\Services\TenantBackup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;
use ZipArchive;

/** Configuración → Respaldo y mantenimiento: copia completa de los datos de una empresa. */
class TenantBackupTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TenantBackup::DISK);
        Storage::fake(DocumentStore::DISK);
    }

    /** Abre una hoja de la copia y devuelve sus filas (cabecera incluida). */
    private function sheet(string $zipPath, string $entry): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $content = $zip->getFromName($entry);
        $zip->close();
        $this->assertNotFalse($content, "Falta $entry en la copia");
        $tmp = tempnam(sys_get_temp_dir(), 'bk').'.xlsx';
        file_put_contents($tmp, $content);
        $rows = IOFactory::load($tmp)->getActiveSheet()->toArray(null, false, false, false);
        @unlink($tmp);

        return $rows;
    }

    private function entries(string $zipPath): array
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    public function test_the_admin_gets_a_complete_copy_of_only_its_company(): void
    {
        // Otra empresa con un cliente que nunca debe aparecer en la copia.
        $this->makeTenant();
        $other = $this->tenantId;
        $this->makeCustomer('Empresa Ajena Secreta SAC');
        $this->makeUser('Admin ajeno', ['tenant.manage', 'tenant.backup']);

        $this->makeTenant();
        $this->makeCustomer('Minera Los Andes SAC');
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $peer = $this->makeUser('Otro administrador', ['tenant.manage', 'tenant.backup']);
        Storage::disk(DocumentStore::DISK)->put('t/contrato.pdf', '%PDF-1.4 contrato de prueba');
        DB::table('file_objects')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'storage_provider' => 'local', 'bucket' => 'documents',
            'object_key' => 't/contrato.pdf', 'original_name' => 'Contrato firmado.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 27, 'sha256' => str_repeat('a', 64), 'created_at' => now(),
        ]);
        $this->as($admin);

        $state = $this->getJson('/api/v1/tenant/maintenance')->assertOk()
            ->assertJsonPath('can_backup', true)->assertJsonPath('used_today', 0)->assertJsonPath('last_download', null)->json();
        $this->assertGreaterThan(0, $state['stats']['rows']);
        $this->assertSame(1, $state['stats']['files']);

        // Sin la contraseña correcta no hay copia (y queda constancia).
        $this->postJson('/api/v1/tenant/backups', ['password' => 'otra'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'backup.denied')->count());
        $this->assertSame(0, DB::table('tenant_backups')->count());

        // Con la contraseña: se responde al instante y la copia se genera después de responder.
        $id = $this->postJson('/api/v1/tenant/backups', ['password' => 'Actual123'])->assertStatus(202)->json('id');
        $row = DB::table('tenant_backups')->where('id', $id)->first();
        $this->assertSame('READY', $row->status);
        $this->assertSame(1, (int) $row->files_count);
        $this->assertSame(0, (int) $row->files_missing);
        $this->assertTrue(now()->addHours(TenantBackup::DEFAULT_RETENTION_HOURS)->diffInMinutes($row->expires_at, true) < 5);

        // El otro administrador recibe aviso; quien la pidió, el de "lista".
        $this->assertSame(1, DB::table('notifications')->where('user_id', $peer->id)->where('event', 'backup.requested')->count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', $admin->id)->where('event', 'backup.ready')->count());
        $this->assertEqualsCanonicalizing(['backup.denied', 'backup.requested', 'backup.completed'],
            DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'like', 'backup.%')->pluck('action')->all());

        // Contenido: índice, LEEME, una hoja por tabla con datos, usuarios sin contraseñas, el adjunto.
        $zipPath = Storage::disk(TenantBackup::DISK)->path($row->file_path);
        $entries = $this->entries($zipPath);
        foreach (['indice.xlsx', 'LEEME.txt', 'datos/customers.xlsx', 'datos/organizations.xlsx', 'datos/usuarios.xlsx', 'datos/empresa.xlsx'] as $expected) {
            $this->assertContains($expected, $entries);
        }
        $this->assertNotEmpty(array_filter($entries, fn ($e) => str_starts_with($e, 'archivos/adjuntos/') && str_ends_with($e, 'Contrato_firmado.pdf')));

        // Manifiesto: cada archivo de la copia con su huella, y el ZIP con la suya en el historial.
        $this->assertContains('manifiesto.json', $entries);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $manifest = json_decode((string) $zip->getFromName('manifiesto.json'), true);
        $this->assertSame('SHA-256', $manifest['algoritmo']);
        $this->assertEqualsCanonicalizing(array_values(array_diff($entries, ['manifiesto.json'])), array_column($manifest['archivos'], 'archivo'));
        foreach ($manifest['archivos'] as $item) {
            $this->assertSame(hash('sha256', (string) $zip->getFromName($item['archivo'])), $item['sha256'], $item['archivo']);
        }
        $zip->close();
        $this->assertSame(hash_file('sha256', $zipPath), $row->sha256);

        $organizations = $this->sheet($zipPath, 'datos/organizations.xlsx');
        $names = array_column(array_slice($organizations, 1), array_search('legal_name', $organizations[0], true));
        $this->assertSame(['Minera Los Andes SAC'], $names);

        $users = $this->sheet($zipPath, 'datos/usuarios.xlsx');
        $this->assertNotContains('password_hash', $users[0]);
        $this->assertCount(3, $users); // cabecera + los dos administradores de esta empresa
        $this->assertEqualsCanonicalizing(['Administración', 'Otro administrador'], array_column(array_slice($users, 1), 1));

        // Ningún archivo de la copia menciona a la otra empresa.
        $zip = new ZipArchive;
        $zip->open($zipPath);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xlsx')) {
                $tmp = tempnam(sys_get_temp_dir(), 'bk').'.xlsx';
                file_put_contents($tmp, $zip->getFromIndex($i));
                $inner = new ZipArchive;
                $inner->open($tmp);
                $text = (string) $inner->getFromName('xl/sharedStrings.xml');
                $inner->close();
                @unlink($tmp);
            } else {
                $text = (string) $zip->getFromIndex($i);
            }
            $this->assertStringNotContainsString('Empresa Ajena Secreta', $text, $name);
            $this->assertStringNotContainsString($other, $text, $name);
        }
        $zip->close();

        // Descargar: el ZIP, con su nombre, y queda la última descarga.
        $response = $this->get("/api/v1/tenant/backups/{$id}/download");
        $response->assertOk()->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString('copia-test-', (string) $response->headers->get('content-disposition'));
        $this->getJson('/api/v1/tenant/maintenance')->assertOk()
            ->assertJsonPath('last_download.by', 'Administración')->assertJsonPath('last_download.days', 0)
            ->assertJsonPath('backups.0.download_count', 1)->assertJsonPath('backups.0.downloadable', true);
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'backup.downloaded')->count());

        // Una por día: la segunda se rechaza.
        $this->postJson('/api/v1/tenant/backups', ['password' => 'Actual123'])->assertStatus(429)->assertJsonPath('code', 'BACKUP_DAILY_LIMIT');

        // Vencida: ya no se descarga y la tarea borra el archivo.
        DB::table('tenant_backups')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        $this->get("/api/v1/tenant/backups/{$id}/download")->assertStatus(410);
        TenantBackup::maintain();
        $this->assertSame('EXPIRED', DB::table('tenant_backups')->where('id', $id)->value('status'));
        $this->assertFalse(Storage::disk(TenantBackup::DISK)->exists($row->file_path));

        // La otra empresa no ve esta copia ni puede descargarla.
        DB::statement("SET app.tenant_id = '{$other}'");
        $this->assertSame(0, DB::table('tenant_backups')->count());
    }

    public function test_only_who_has_the_permission_asks_for_copies_and_one_at_a_time(): void
    {
        $this->makeTenant();
        $manager = $this->makeUser('Configura, sin copias', ['tenant.manage']);
        $seller = $this->makeUser('Ventas', ['quotations.view']);
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);

        $this->as($manager);
        $this->getJson('/api/v1/tenant/maintenance')->assertOk()->assertJsonPath('can_backup', false);
        $this->postJson('/api/v1/tenant/backups', ['password' => 'Actual123'])->assertForbidden();

        $this->as($seller);
        $this->getJson('/api/v1/tenant/maintenance')->assertForbidden();

        // Con una copia en preparación no se pide otra.
        DB::table('tenant_backups')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'requested_by' => $admin->id, 'status' => 'QUEUED', 'created_at' => now()]);
        $this->as($admin);
        $this->getJson('/api/v1/tenant/maintenance')->assertOk()->assertJsonPath('pending', true);
        $this->postJson('/api/v1/tenant/backups', ['password' => 'Actual123'])->assertStatus(409);
    }

    public function test_a_restore_is_requested_to_support_and_never_done_by_the_company(): void
    {
        Mail::fake();
        $this->makeTenant();
        $other = $this->tenantId;
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $peer = $this->makeUser('Otro administrador', ['tenant.manage', 'tenant.backup']);
        $manager = $this->makeUser('Configura, sin copias', ['tenant.manage']);
        $super = new User;
        $super->forceFill(['email' => 'sa-'.Str::random(8).'@erp-saas.test', 'password_hash' => bcrypt('password123'), 'name' => 'Soporte', 'status' => 'ACTIVE', 'is_super_admin' => true])->save();

        $this->as($manager);
        $this->postJson('/api/v1/tenant/restore-requests', [])->assertForbidden();

        $this->as($admin);
        $valid = ['target_at' => now('America/Lima')->subDay()->format('Y-m-d H:i'), 'scope' => 'Las cotizaciones borradas ayer', 'reason' => 'Se eliminaron por error varias cotizaciones del mes.', 'password' => 'Actual123'];
        $this->postJson('/api/v1/tenant/restore-requests', ['target_at' => now()->addDay()->format('Y-m-d H:i'), 'scope' => 'x', 'reason' => 'corto', 'password' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['target_at', 'scope', 'reason', 'password']);
        $this->postJson('/api/v1/tenant/restore-requests', [...$valid, 'target_at' => now()->subDays(40)->format('Y-m-d H:i')])->assertStatus(422)->assertJsonValidationErrors('target_at');
        $this->postJson('/api/v1/tenant/restore-requests', [...$valid, 'password' => 'otra'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertSame(0, DB::table('tenant_restore_requests')->count());

        $id = $this->postJson('/api/v1/tenant/restore-requests', $valid)->assertCreated()->json('id');
        $row = DB::table('tenant_restore_requests')->where('id', $id)->first();
        $this->assertSame(['OPEN', 'Administración', $admin->email], [$row->status, $row->requested_by_name, $row->requested_by_email]);
        $this->getJson('/api/v1/tenant/maintenance')->assertOk()->assertJsonPath('restore_open', true)
            ->assertJsonPath('restore_requests.0.scope', 'Las cotizaciones borradas ayer');

        // Uno abierto a la vez; aviso al otro administrador, correo a soporte y constancia en auditoría.
        $this->postJson('/api/v1/tenant/restore-requests', $valid)->assertStatus(409);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $peer->id)->where('event', 'restore.requested')->count());
        Mail::assertSent(RestoreRequestMail::class, fn ($mail) => $mail->hasTo($super->email) && $mail->rows['Qué recuperar'] === 'Las cotizaciones borradas ayer');
        $this->assertEqualsCanonicalizing(['restore.denied', 'restore.requested'],
            DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'like', 'restore.%')->pluck('action')->all());

        // La empresa no cambia ni borra su pedido (lo atiende soporte), y otra empresa no lo ve.
        $this->assertDatabaseRejects(fn () => DB::table('tenant_restore_requests')->where('id', $id)->update(['status' => 'DONE']));
        $this->assertDatabaseRejects(fn () => DB::table('tenant_restore_requests')->where('id', $id)->delete());
        DB::statement("SET app.tenant_id = '{$other}'");
        $this->assertSame(0, DB::table('tenant_restore_requests')->count());

        // La consola solo puede cambiar el estado y su respuesta, nunca lo que escribió la empresa.
        $can = fn (string $column) => (bool) DB::selectOne("SELECT has_column_privilege('erp_platform', 'tenant_restore_requests', ?, 'UPDATE') AS ok", [$column])->ok;
        $this->assertTrue($can('status'));
        $this->assertTrue($can('platform_note'));
        $this->assertFalse($can('scope'));
        $this->assertFalse($can('reason'));
        $this->assertFalse($can('target_at'));
        $this->assertFalse((bool) DB::selectOne("SELECT has_function_privilege('erp_app', 'platform_restore_requests(integer)', 'EXECUTE') AS ok")->ok);
    }

    public function test_the_history_cannot_be_erased_or_moved_to_another_company(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $id = (string) Str::uuid();
        DB::table('tenant_backups')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'requested_by' => $admin->id, 'status' => 'FAILED', 'created_at' => now()]);

        $this->assertDatabaseRejects(fn () => DB::table('tenant_backups')->where('id', $id)->delete());
        $this->assertDatabaseRejects(fn () => DB::table('tenant_backups')->where('id', $id)->update(['status' => 'READY', 'file_path' => 'x', 'expires_at' => now()]));
        $this->assertDatabaseRejects(fn () => DB::table('tenant_backups')->insert(['id' => (string) Str::uuid(), 'tenant_id' => (string) Str::uuid(), 'status' => 'QUEUED', 'created_at' => now()]));
    }

    public function test_an_interrupted_copy_is_closed_and_a_queued_one_is_picked_up(): void
    {
        $this->makeTenant();
        $admin = $this->makeUser('Administración', ['tenant.manage', 'tenant.backup']);
        $stale = (string) Str::uuid();
        $queued = (string) Str::uuid();
        DB::table('tenant_backups')->insert([
            ['id' => $stale, 'tenant_id' => $this->tenantId, 'requested_by' => $admin->id, 'status' => 'RUNNING', 'created_at' => now()->subHours(2)],
            ['id' => $queued, 'tenant_id' => $this->tenantId, 'requested_by' => $admin->id, 'status' => 'QUEUED', 'created_at' => now()->subMinutes(5)],
        ]);
        DB::table('tenant_backups')->where('id', $stale)->update(['started_at' => now()->subHours(2)]);

        $result = TenantBackup::maintain();
        $this->assertSame(['run' => 1, 'stale' => 1, 'expired' => 0], $result);
        $this->assertSame('FAILED', DB::table('tenant_backups')->where('id', $stale)->value('status'));
        $this->assertSame('READY', DB::table('tenant_backups')->where('id', $queued)->value('status'));
    }
}
