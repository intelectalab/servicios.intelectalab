<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CheckPermission;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\Notifier;
use App\Services\TenantBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * Configuración → Respaldo y mantenimiento: copia completa de los datos de la empresa.
 *
 * Ver la pestaña pide tenant.manage (la de Configuración); pedir y descargar copias, tenant.backup.
 * Pedir una copia exige volver a escribir la contraseña, avisa a los demás administradores y queda
 * en auditoría; la copia se genera después de responder y vence a las horas que fija la plataforma.
 * Funciona también con la suscripción en solo lectura: los datos son de la empresa.
 */
class TenantBackupController extends Controller
{
    public function show(Request $request)
    {
        $rows = DB::table('tenant_backups')
            ->leftJoin('users as requester', 'requester.id', '=', 'tenant_backups.requested_by')
            ->leftJoin('users as downloader', 'downloader.id', '=', 'tenant_backups.last_downloaded_by')
            ->orderByDesc('tenant_backups.created_at')
            ->limit(50)
            ->get([
                'tenant_backups.id', 'tenant_backups.status', 'tenant_backups.created_at', 'tenant_backups.finished_at',
                'tenant_backups.expires_at', 'tenant_backups.size_bytes', 'tenant_backups.rows_count', 'tenant_backups.tables_count',
                'tenant_backups.files_count', 'tenant_backups.files_missing', 'tenant_backups.download_count',
                'tenant_backups.last_downloaded_at', 'tenant_backups.error',
                'requester.name as requested_by_name', 'downloader.name as last_downloaded_by_name',
            ]);

        $last = $rows->filter(fn ($row) => $row->last_downloaded_at)->sortByDesc('last_downloaded_at')->first();
        $reminder = TenantBackup::reminderDays();

        return response()->json([
            'stats' => TenantBackup::stats(),
            'can_backup' => CheckPermission::granted($request, 'tenant.backup'),
            'reminder_days' => $reminder,
            'retention_hours' => TenantBackup::retentionHours(),
            'daily_limit' => TenantBackup::DAILY_LIMIT,
            'used_today' => $this->usedToday(),
            'pending' => $rows->contains(fn ($row) => in_array($row->status, ['QUEUED', 'RUNNING'], true)),
            'last_download' => $last ? [
                'at' => $last->last_downloaded_at,
                'by' => $last->last_downloaded_by_name,
                'days' => (int) Carbon::parse($last->last_downloaded_at)->startOfDay()->diffInDays(now()->startOfDay()),
            ] : null,
            'backups' => $rows->map(fn ($row) => [
                ...(array) $row,
                'size_bytes' => $row->size_bytes !== null ? (int) $row->size_bytes : null,
                'rows_count' => $row->rows_count !== null ? (int) $row->rows_count : null,
                'downloadable' => $row->status === 'READY' && $row->expires_at && Carbon::parse($row->expires_at)->isFuture(),
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['password' => ['required', 'string']], ['password.required' => 'Escribe tu contraseña para confirmar.']);
        $user = $request->user();
        $tenantId = (string) $request->attributes->get('tenant_id');

        if (! Hash::check($data['password'], $user->password_hash)) {
            AuditLogger::log($tenantId, $user->id, 'backup.denied', 'TenantBackup', metadata: ['reason' => 'password']);
            throw ValidationException::withMessages(['password' => ['La contraseña no es correcta.']]);
        }

        // Una sola copia en curso por empresa y un máximo por día (las fallidas no cuentan).
        $lock = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtext(?)) AS ok', ['tenant-backup:'.$tenantId]);
        if (! $lock->ok || DB::table('tenant_backups')->whereIn('status', ['QUEUED', 'RUNNING'])->exists()) {
            return response()->json(['message' => 'Ya hay una copia en preparación. Espera a que termine.'], 409);
        }
        if ($this->usedToday() >= TenantBackup::DAILY_LIMIT) {
            return response()->json([
                'message' => 'Tu empresa ya generó su copia de hoy. Puedes descargarla del historial mientras esté vigente, o pedir otra mañana.',
                'code' => 'BACKUP_DAILY_LIMIT',
            ], 429);
        }

        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('tenant_backups')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'requested_by' => $user->id, 'status' => 'QUEUED', 'created_at' => now(),
        ]);
        AuditLogger::log($tenantId, $user->id, 'backup.requested', 'TenantBackup', $id, metadata: ['ip' => $request->ip()]);

        // Aviso a los demás que pueden sacar copias: si no la pidieron ellos, se enteran.
        Notifier::send(
            'backup.requested',
            'Se pidió una copia completa de los datos',
            "{$user->name} pidió una copia completa de los datos de la empresa.",
            '/settings?tab=backup',
            Notifier::withPermission('tenant.backup'),
        );

        // Se genera después de responder; si eso no llegara a correr, la tarea programada la toma.
        defer(function () use ($id, $tenantId) {
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);
            TenantBackup::run($id);
        });

        return response()->json(['id' => $id, 'status' => 'QUEUED', 'message' => 'Estamos preparando la copia. Te avisaremos cuando esté lista.'], 202);
    }

    public function download(Request $request, string $backup)
    {
        $row = DB::table('tenant_backups')->where('id', $backup)->first();
        if (! $row) {
            return response()->json(['message' => 'La copia no existe.'], 404);
        }
        if ($row->status !== 'READY' || ! $row->expires_at || Carbon::parse($row->expires_at)->isPast()) {
            return response()->json(['message' => 'Esta copia ya no está disponible. Pide una nueva.'], 410);
        }
        if (! Storage::disk(TenantBackup::DISK)->exists($row->file_path)) {
            return response()->json(['message' => 'No se encontró el archivo de la copia. Pide una nueva.'], 410);
        }

        DB::table('tenant_backups')->where('id', $backup)->update([
            'download_count' => DB::raw('download_count + 1'),
            'last_downloaded_at' => now(),
            'last_downloaded_by' => $request->user()->id,
        ]);
        AuditLogger::log((string) $request->attributes->get('tenant_id'), $request->user()->id, 'backup.downloaded', 'TenantBackup', $backup,
            metadata: ['ip' => $request->ip(), 'size_bytes' => (int) $row->size_bytes]);

        $code = DB::table('tenants')->where('id', $row->tenant_id)->value('code') ?? 'empresa';
        $name = 'copia-'.strtolower($code).'-'.Carbon::parse($row->created_at)->setTimezone(LocalTime::ZONE)->format('Y-m-d_Hi').'.zip';

        return Storage::disk(TenantBackup::DISK)->download($row->file_path, $name, ['Content-Type' => 'application/zip']);
    }

    private function usedToday(): int
    {
        return DB::table('tenant_backups')->where('created_at', '>=', LocalTime::startOfDay())->where('status', '<>', 'FAILED')->count();
    }
}
