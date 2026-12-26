<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Mail\RestoreRequestMail;
use App\Modules\Subscription\Support\PlatformSettings;
use App\Services\PlatformAuditLogger;
use App\Services\TenantBackup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Consola → Plataforma → Respaldo y mantenimiento.
 *
 * - Estado del servidor: base de datos, versiones, disco, cola y tareas programadas.
 * - Respaldos del servidor: los que deja infrastructure/deploy/backup.sh (lee su archivo de estado;
 *   desde la web no se descargan ni se restauran: traen los .env y los datos de todas las empresas).
 * - Copias de las empresas: solo quién, cuándo y cuánto, nunca el contenido.
 * - Limpiar caché de configuración, rutas, vistas y eventos (no borra códigos de verificación
 *   pendientes ni los contadores de intentos de ingreso).
 */
class PlatformMaintenanceController extends Controller
{
    public const SETTINGS_KEY = 'maintenance';

    /** Archivo de estado que escribe backup.sh (dentro de storage/app, fuera de lo público). */
    public const STATUS_FILE = 'backup-status.json';

    /** Clave de caché que la tarea programada renueva cada minuto. */
    public const SCHEDULER_KEY = 'platform:scheduler-last-run';

    public function show(): JsonResponse
    {
        $platform = DB::connection(PlatformDashboardController::CONNECTION);

        $database = DB::selectOne(<<<'SQL'
            SELECT pg_database_size(current_database()) AS size,
                   (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relispartition) AS tables,
                   current_setting('server_version') AS version
        SQL);

        $storage = storage_path();
        $free = @disk_free_space($storage);
        $total = @disk_total_space($storage);

        return response()->json([
            'server' => [
                'database_size' => (int) $database->size,
                'database_tables' => (int) $database->tables,
                'postgres' => (string) $database->version,
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'commit' => $this->commit(),
                'disk_free' => $free !== false ? (int) $free : null,
                'disk_total' => $total !== false ? (int) $total : null,
                'queue_pending' => DB::table('jobs')->count(),
                'queue_failed' => DB::table('failed_jobs')->count(),
                'scheduler_last_run' => Cache::get(self::SCHEDULER_KEY),
            ],
            'server_backups' => $this->serverBackups(),
            'tenant_backups' => collect($platform->select('SELECT * FROM platform_tenant_backups(200)'))->map(fn ($row) => [
                ...(array) $row,
                'size_bytes' => $row->size_bytes !== null ? (int) $row->size_bytes : null,
                'rows_count' => $row->rows_count !== null ? (int) $row->rows_count : null,
            ])->values(),
            'restore_requests' => $platform->select('SELECT * FROM platform_restore_requests(200)'),
            'settings' => [
                'backup_reminder_days' => TenantBackup::reminderDays(),
                'backup_retention_hours' => TenantBackup::retentionHours(),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'backup_reminder_days' => ['required', 'integer', 'min:1', 'max:90'],
            'backup_retention_hours' => ['required', 'integer', 'min:1', 'max:168'],
        ], [
            'backup_reminder_days.*' => 'El recordatorio va de 1 a 90 días.',
            'backup_retention_hours.*' => 'La copia se guarda de 1 a 168 horas (7 días).',
        ]);

        $before = ['backup_reminder_days' => TenantBackup::reminderDays(), 'backup_retention_hours' => TenantBackup::retentionHours()];
        $after = ['backup_reminder_days' => (int) $data['backup_reminder_days'], 'backup_retention_hours' => (int) $data['backup_retention_hours']];
        PlatformSettings::set(self::SETTINGS_KEY, $after);

        PlatformAuditLogger::log($request->user()->id, 'platform.maintenance_settings_updated', 'PlatformSettings', null, $before, $after);

        return response()->json(['settings' => $after, 'message' => 'Ajustes guardados.']);
    }

    /**
     * Atender un pedido de restauración: en curso, hecho o rechazado, con una respuesta para la
     * empresa (obligatoria al cerrarlo). La restauración misma se hace por ssh con el LEEME de los
     * respaldos; aquí solo queda el estado, y a quien lo pidió le llega la respuesta por correo.
     */
    public function updateRestore(Request $request, string $restore): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:IN_PROGRESS,DONE,REJECTED'],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:status,DONE,REJECTED'],
        ], [
            'status.*' => 'Elige un estado válido.',
            'note.required_if' => 'Escribe la respuesta para la empresa.',
            'note.max' => 'La respuesta tiene un máximo de 1000 caracteres.',
        ]);
        $platform = DB::connection(PlatformDashboardController::CONNECTION);
        $row = collect($platform->select('SELECT * FROM platform_restore_requests(1000)'))->firstWhere('id', $restore);
        if (! $row) {
            return response()->json(['message' => 'El pedido no existe.'], 404);
        }
        if (in_array($row->status, ['DONE', 'REJECTED'], true)) {
            return response()->json(['message' => 'Ese pedido ya está cerrado.'], 409);
        }

        $note = isset($data['note']) ? trim((string) $data['note']) : null;
        $by = mb_substr((string) $request->user()->name, 0, 150);
        $platform->table('tenant_restore_requests')->where('id', $restore)->update([
            'status' => $data['status'],
            'platform_note' => $note ?: $row->platform_note,
            'handled_by' => $by,
            'handled_at' => now(),
        ]);
        PlatformAuditLogger::log($request->user()->id, 'platform.restore_request_updated', 'TenantRestoreRequest', $restore,
            ['status' => $row->status], ['status' => $data['status'], 'note' => $note], ['tenant' => $row->tenant_code], PlatformDashboardController::CONNECTION);

        $labels = ['IN_PROGRESS' => 'En curso', 'DONE' => 'Restauración hecha', 'REJECTED' => 'No se pudo restaurar'];
        $when = Carbon::parse($row->target_at)->setTimezone('America/Lima')->format('d/m/Y H:i');
        try {
            Mail::to($row->requested_by_email)->send(new RestoreRequestMail(
                "Tu pedido de restauración: {$labels[$data['status']]}",
                $labels[$data['status']],
                "Soporte actualizó el pedido de restauración de {$row->tenant_name}.",
                array_filter([
                    'Volver al' => "{$when} (hora de Lima)",
                    'Qué recuperar' => $row->scope,
                    'Estado' => $labels[$data['status']],
                    'Respuesta de soporte' => $note,
                ], fn ($value) => filled($value)),
                'Abrir el sistema',
                \App\Services\TenantSite::base((string) $row->tenant_id).'/settings?tab=backup',
            ));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'Pedido actualizado. Se avisó por correo a quien lo pidió.']);
    }

    public function clearCache(Request $request): JsonResponse
    {
        foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
            Artisan::call($command);
        }
        // Lo que la plataforma guarda en caché para las empresas (canales de soporte, ajustes).
        foreach ([PlatformSettings::SUPPORT_KEY, self::SETTINGS_KEY] as $key) {
            Cache::forget('platform-settings:'.$key);
        }

        PlatformAuditLogger::log($request->user()->id, 'platform.cache_cleared', 'Platform', null,
            metadata: ['commands' => ['config', 'route', 'view', 'event', 'platform-settings']]);

        return response()->json(['message' => 'Caché del sistema limpiada: configuración, rutas, vistas y eventos.']);
    }

    /** Versión publicada: la del despliegue (deploy.sh) o la del repositorio. */
    private function commit(): ?string
    {
        $root = dirname(base_path(), 2);
        $deployed = "$root/.git/erp-deploy-ok";
        if (is_readable($deployed)) {
            return substr(trim((string) file_get_contents($deployed)), 0, 12) ?: null;
        }
        $head = "$root/.git/HEAD";
        if (! is_readable($head)) {
            return null;
        }
        $ref = trim((string) file_get_contents($head));
        if (str_starts_with($ref, 'ref: ')) {
            $file = "$root/.git/".substr($ref, 5);
            $ref = is_readable($file) ? trim((string) file_get_contents($file)) : '';
        }

        return $ref !== '' ? substr($ref, 0, 12) : null;
    }

    /** @return array{generated_at: ?string, keep: ?int, items: array<int, array<string, mixed>>}|null */
    private function serverBackups(): ?array
    {
        $file = storage_path('app/'.self::STATUS_FILE);
        if (! is_readable($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            return null;
        }

        return [
            'generated_at' => $data['generated_at'] ?? null,
            'keep' => isset($data['keep']) ? (int) $data['keep'] : null,
            'items' => collect($data['items'] ?? [])->map(fn ($item) => [
                'name' => (string) ($item['name'] ?? ''),
                'label' => (string) ($item['label'] ?? ''),
                'created_at' => (string) ($item['created_at'] ?? ''),
                'size_bytes' => (int) ($item['size_bytes'] ?? 0),
                'database_bytes' => (int) ($item['database_bytes'] ?? 0),
                'commit' => substr((string) ($item['commit'] ?? ''), 0, 12),
            ])->sortByDesc('created_at')->values()->all(),
        ];
    }
}
