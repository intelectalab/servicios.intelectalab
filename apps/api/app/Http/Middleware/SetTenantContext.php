<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Services\PlatformAuditLogger;
use App\Services\SecurityPolicy;
use App\Services\Supervision;
use App\Services\TenantAccess;
use App\Services\TenantSite;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // La cuenta de plataforma nunca toma contexto de un tenant, aunque tenga
        // una membresía antigua: pasa sin app.tenant_id ni permisos de tenant
        // (le alcanza para /me) y no ve datos de negocio de ninguna empresa.
        if ($user->is_super_admin) {
            if (! TenantSite::allows($request, null)) {
                return response()->json(['message' => 'La plataforma no entra por la dirección de una empresa.', 'code' => 'TENANT_MISMATCH'], 401);
            }
            $supervised = Supervision::tenantOfToken($user->currentAccessToken());

            return $supervised ? $this->supervise($request, $next, $supervised) : $next($request);
        }

        // Buscamos a qué tenant(s) pertenece este usuario.
        // Por ahora tomamos el primero (más adelante se puede
        // permitir elegir tenant si el usuario pertenece a varios).
        $tenantId = DB::selectOne(
            'SELECT resolve_active_tenant_for_user(?) AS tenant_id',
            [$user->id]
        )?->tenant_id;

        if (! $tenantId) {
            return response()->json(['message' => 'El usuario no pertenece a ningún tenant activo.'], 403);
        }

        $tenantId = (string) $tenantId;

        // En el subdominio de una empresa solo sirve una sesión de esa empresa.
        if (! TenantSite::allows($request, $tenantId)) {
            return response()->json(['message' => 'Esta sesión es de otra empresa. Ingresa con una cuenta de esta.', 'code' => 'TENANT_MISMATCH'], 401);
        }

        // Una empresa que no está activa tampoco puede seguir usando sesiones ya
        // abiertas; el código le indica al frontend que muestre la pantalla de bloqueo.
        if ($blocked = TenantAccess::blocked($tenantId)) {
            return response()->json([
                'message' => $blocked['message'],
                'code' => TenantAccess::BLOCKED_CODE,
                'tenant_status' => $blocked['status'],
            ], 403);
        }

        DB::statement("SET app.tenant_id = '{$tenantId}'");
        $request->attributes->set('tenant_id', $tenantId);

        // Política de la empresa: la sesión sin uso por más del tiempo elegido se cierra.
        $token = $user->currentAccessToken();
        // Solo sesiones reales (las de prueba de Sanctum no tienen identificador).
        if ($token instanceof PersonalAccessToken && is_numeric($token->getKey())) {
            $idle = SecurityPolicy::for($tenantId)['idle_minutes'];
            $last = $token->last_activity_at ?? $token->created_at;
            if ($idle > 0 && $last && Carbon::parse($last)->lt(now()->subMinutes($idle))) {
                AuditLogger::log($tenantId, $user->id, 'auth.session_idle', 'User', $user->id, metadata: ['minutes' => $idle]);
                $token->delete();

                return response()->json([
                    'message' => "Tu sesión se cerró tras {$idle} minutos sin uso. Vuelve a ingresar.",
                    'code' => 'SESSION_IDLE',
                ], 401);
            }
            // Se anota como mucho una vez por minuto.
            if (! $token->last_activity_at || Carbon::parse($token->last_activity_at)->lt(now()->subMinute())) {
                $token->forceFill(['last_activity_at' => now()])->saveQuietly();
            }
        }

        return $next($request);
    }

    /**
     * Supervisor de la plataforma (Supervision): ve la empresa del token y no puede cambiar nada.
     * Lo que no sea consultar se rechaza aquí, y la consulta corre con la base en solo lectura.
     */
    private function supervise(Request $request, Closure $next, string $tenantId): Response
    {
        if (! DB::table('tenants')->where('id', $tenantId)->exists()) {
            return response()->json(['message' => 'La empresa supervisada ya no existe.', 'code' => 'SUPERVISION_ENDED'], 401);
        }

        if (! $request->isMethodSafe()) {
            PlatformAuditLogger::log($request->user()->id, 'platform.supervision_write_blocked', 'Tenant', $tenantId,
                metadata: ['method' => $request->method(), 'path' => '/'.ltrim($request->path(), '/')]);

            return response()->json([
                'message' => 'Modo supervisor: solo puedes ver. No se guardó ningún cambio.',
                'code' => Supervision::READ_ONLY_CODE,
            ], 403);
        }

        DB::statement("SET app.tenant_id = '{$tenantId}'");
        $request->attributes->set('tenant_id', $tenantId);
        Supervision::begin($request, $tenantId, $request->user()->currentAccessToken());

        // Nada de lo que haga la consulta queda: corre en una transacción que siempre se deshace.
        // Hay pantallas que la primera vez crean sus datos iniciales (plan contable, embudos del CRM,
        // calendario de SLA): así se ven igual, sin guardar nada. Tampoco salen correos ni tareas.
        config(['mail.default' => 'array', 'queue.connections.supervision' => ['driver' => 'null'], 'queue.default' => 'supervision']);
        $outer = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $response = $next($request);
        } finally {
            while (DB::transactionLevel() > $outer) {
                DB::rollBack();
            }
        }

        // Ver sí; llevarse un archivo (exportaciones, planillas, lotes de pago, plantillas) no.
        if (str_starts_with(strtolower((string) $response->headers->get('Content-Disposition')), 'attachment')) {
            return Supervision::downloadBlocked($request, $tenantId, 'file');
        }

        // Lo que corra después de responder (una descarga que se envía por partes), con la base en
        // solo lectura. Fuera de las pruebas, que ya traen su propia transacción abierta.
        if ($outer === 0) {
            DB::statement('SET default_transaction_read_only = on');
        }

        return $response;
    }
}
