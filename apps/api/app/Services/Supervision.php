<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Acceso de supervisor: un superadmin entra a ver una empresa tal como la ve su administrador,
 * sin poder cambiar nada.
 *
 * - Es una sesión propia (un token aparte del de la consola) que solo vale para esa empresa y
 *   vence a los MINUTES minutos. La de la consola queda guardada en otra cookie para volver.
 * - Solo lectura en dos capas: la API rechaza todo lo que no sea consultar (SetTenantContext) y
 *   la base corre la petición en modo de solo lectura (default_transaction_read_only), así que
 *   tampoco escribe una consulta que por dentro guarde algo.
 * - No da los permisos de ver contraseñas del Credential Vault, de descargar copias completas ni
 *   de exportar (ningún `*.export`); y la API no le entrega archivos (SetTenantContext, DocumentStore).
 * - Entrar, cada pantalla que abre y salir quedan en la auditoría de la plataforma y en la de la
 *   empresa; a quienes la administran les llega un aviso y pueden cortar el acceso.
 * - No pide autorización a la empresa: es a propósito (docs/decisiones-y-pendientes.md, Acceso).
 */
class Supervision
{
    public const MINUTES = 30;

    public const READ_ONLY_CODE = 'SUPERVISOR_READ_ONLY';

    public const ABILITY_PREFIX = 'supervise:';

    /** Cookie con la sesión de la consola mientras dura la supervisión. */
    public const RETURN_COOKIE = 'auth_console';

    /** Permisos que el supervisor nunca recibe. */
    public const DENIED_PERMISSIONS = ['credentials.reveal', 'tenant.backup'];

    private const ATTRIBUTE = 'supervision';

    /** Empresa que supervisa el token, o null si no es un token de supervisión. */
    public static function tenantOfToken(mixed $token): ?string
    {
        if (! $token instanceof PersonalAccessToken) {
            return null;
        }
        foreach ((array) $token->abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::ABILITY_PREFIX)) {
                return substr($ability, strlen(self::ABILITY_PREFIX));
            }
        }

        return null;
    }

    public static function begin(Request $request, string $tenantId, PersonalAccessToken $token): void
    {
        $request->attributes->set(self::ATTRIBUTE, [
            'tenant_id' => $tenantId,
            'started_at' => $token->created_at?->toIso8601String(),
            'expires_at' => $token->expires_at?->toIso8601String(),
        ]);
    }

    /** @return array{tenant_id: string, started_at: ?string, expires_at: ?string}|null */
    public static function current(?Request $request = null): ?array
    {
        $request ??= app()->bound('request') ? request() : null;
        $value = $request?->attributes->get(self::ATTRIBUTE);

        return is_array($value) ? $value : null;
    }

    public static function active(?Request $request = null): bool
    {
        return self::current($request) !== null;
    }

    /** Code de la respuesta cuando se intenta llevar un archivo. */
    public const NO_DOWNLOAD_CODE = 'SUPERVISOR_NO_DOWNLOAD';

    /** Lo que el supervisor puede consultar: todos los permisos, menos los reservados y los de exportar. */
    public static function permissionCodes(): array
    {
        return DB::table('permissions')->whereNotIn('code', self::DENIED_PERMISSIONS)
            ->where('code', 'not like', '%.export')->orderBy('code')->pluck('code')->all();
    }

    public static function allows(string $permissionCode): bool
    {
        return ! in_array($permissionCode, self::DENIED_PERMISSIONS, true)
            && ! str_ends_with($permissionCode, '.export')
            && DB::table('permissions')->where('code', $permissionCode)->exists();
    }

    /** Respuesta y rastro cuando el supervisor intenta llevarse un archivo. */
    public static function downloadBlocked(Request $request, string $tenantId, string $what): JsonResponse
    {
        PlatformAuditLogger::log($request->user()->id, 'platform.supervision_download_blocked', 'Tenant', $tenantId,
            metadata: ['what' => $what, 'path' => '/'.ltrim($request->path(), '/')]);

        return response()->json([
            'message' => 'Modo supervisor: puedes ver, pero no descargar ni exportar.',
            'code' => self::NO_DOWNLOAD_CODE,
        ], 403);
    }

    /**
     * Sesiones de supervisión vigentes sobre una empresa, para el aviso a su administrador.
     *
     * @return Collection<int, object>
     */
    public static function activeSessions(string $tenantId)
    {
        return DB::table('personal_access_tokens as t')
            ->join('users as u', 'u.id', '=', 't.tokenable_id')
            ->where('u.is_super_admin', true)
            ->whereRaw('t.abilities::jsonb @> ?::jsonb', [json_encode([self::ABILITY_PREFIX.$tenantId])])
            ->where(fn ($q) => $q->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now()))
            ->orderBy('t.created_at')
            ->get(['t.id', 't.name', 't.created_at', 't.expires_at', 't.tokenable_id', 'u.name as user_name']);
    }

    /** Marca que la empresa cortó el acceso: al volver, la consola lo dice en lugar de "venció". */
    public static function markCut(string $userId, string $tenantName): void
    {
        Cache::put('supervision_cut:'.$userId, $tenantName, now()->addMinutes(self::MINUTES));
    }

    public static function pullCut(string $userId): ?string
    {
        return Cache::pull('supervision_cut:'.$userId);
    }

    /** Nombre del token: lleva el motivo, para mostrarlo en la franja y en las sesiones de Mi perfil. */
    public static function tokenName(string $reason): string
    {
        return mb_substr('Supervisión: '.$reason, 0, 250);
    }

    public static function reasonOf(PersonalAccessToken $token): string
    {
        return (string) preg_replace('/^Supervisión: /u', '', (string) $token->name);
    }
}
