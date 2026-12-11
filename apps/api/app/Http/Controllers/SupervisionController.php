<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\Notifier;
use App\Services\PlatformAuditLogger;
use App\Services\SessionCookie;
use App\Services\Supervision;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Entrar a ver una empresa como supervisor desde la consola, y volver (ver Supervision).
 * Sin autorización de la empresa, a propósito (docs/decisiones-y-pendientes.md); con motivo, tiempo límite, rastro
 * en las dos auditorías (también de cada pantalla), aviso a quienes la administran y la opción de cortar el acceso.
 */
class SupervisionController extends Controller
{
    public function start(Request $request, string $tenant)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:300'],
            'password' => ['required', 'string'],
        ]);
        $user = $request->user();

        $company = DB::table('tenants')->where('id', $tenant)->first(['id', 'name', 'code']);
        if (! $company) {
            return response()->json(['message' => 'No encontrado.', 'code' => 'NOT_FOUND'], 404);
        }

        if (! Hash::check($data['password'], $user->password_hash)) {
            PlatformAuditLogger::log($user->id, 'platform.supervision_denied', 'Tenant', $tenant, metadata: ['reason' => 'password']);
            throw ValidationException::withMessages(['password' => ['La contraseña no es correcta.']]);
        }

        // La sesión de la consola tiene que venir en la cookie: es la que se guarda para volver.
        $console = (string) $request->cookies->get(SessionCookie::NAME, '');
        if ($console === '' || Supervision::tenantOfToken($user->currentAccessToken())) {
            return response()->json(['message' => 'Entra a la empresa desde la consola en el navegador.'], 409);
        }

        $reason = trim(preg_replace('/\s+/u', ' ', $data['reason']));
        $session = $user->createToken(Supervision::tokenName($reason), [Supervision::ABILITY_PREFIX.$tenant], now()->addMinutes(Supervision::MINUTES));
        $session->accessToken->forceFill([
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'ip_address' => $request->ip(),
            'mfa' => (bool) $user->currentAccessToken()?->mfa,
        ])->save();

        $metadata = ['reason' => $reason, 'minutes' => Supervision::MINUTES, 'token_id' => (string) $session->accessToken->getKey(), 'tenant_code' => $company->code];
        PlatformAuditLogger::log($user->id, 'platform.supervision_started', 'Tenant', $tenant, metadata: $metadata);
        // La empresa lo ve en su Auditoría: quién de la plataforma entró, cuándo y por qué.
        DB::transaction(function () use ($request, $tenant, $user, $reason) {
            DB::statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant]);
            AuditLogger::log($tenant, $user->id, 'platform.supervision_started', 'Tenant', $tenant,
                metadata: ['reason' => $reason, 'minutes' => Supervision::MINUTES, 'by' => $user->name, 'read_only' => true]);
            $this->notifyAdmins($request, $tenant, $user->name, $reason);
        });

        return response()->json([
            'message' => "Entraste a {$company->name} como supervisor: solo lectura por ".Supervision::MINUTES.' minutos.',
            'tenant' => $company,
            'expires_at' => $session->accessToken->expires_at?->toIso8601String(),
        ])
            ->withCookie(SessionCookie::make($session->plainTextToken, false, Supervision::MINUTES))
            ->withCookie($this->returnCookie($console));
    }

    /**
     * Anota la pantalla que abre el supervisor, en las dos auditorías. Va fuera de tenant.context
     * (que rechaza todo lo que no sea consultar) y solo la acepta una sesión de supervisión.
     */
    public function screen(Request $request)
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:300', 'regex:/^\//'],
            'title' => ['nullable', 'string', 'max:120'],
        ]);
        $user = $request->user();
        $token = $user->currentAccessToken();
        $tenant = Supervision::tenantOfToken($token);
        if (! $user->is_super_admin || ! $tenant) {
            return response()->json(['message' => 'No estás en modo supervisor.'], 409);
        }

        $metadata = ['path' => $data['path'], 'title' => $data['title'] ?? null, 'token_id' => (string) $token->getKey()];
        PlatformAuditLogger::log($user->id, 'platform.supervision_screen', 'Tenant', $tenant, metadata: $metadata);
        DB::transaction(function () use ($tenant, $user, $metadata) {
            DB::statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant]);
            AuditLogger::log($tenant, $user->id, 'platform.supervision_screen', 'Tenant', $tenant, metadata: $metadata + ['by' => $user->name]);
        });

        return response()->noContent();
    }

    /** Quien administra la empresa: sesiones de supervisión abiertas ahora sobre ella. */
    public function active(Request $request)
    {
        $tenant = (string) $request->attributes->get('tenant_id');

        return response()->json(['data' => Supervision::activeSessions($tenant)->map(fn ($session) => [
            'id' => (string) $session->id,
            'by' => $session->user_name,
            'reason' => preg_replace('/^Supervisión: /u', '', (string) $session->name),
            'started_at' => Carbon::parse($session->created_at)->toIso8601String(),
            'expires_at' => $session->expires_at ? Carbon::parse($session->expires_at)->toIso8601String() : null,
        ])->values()]);
    }

    /** Quien administra la empresa corta las sesiones de supervisión abiertas: el supervisor vuelve a la consola. */
    public function cut(Request $request)
    {
        $tenant = (string) $request->attributes->get('tenant_id');
        $admin = $request->user();
        $sessions = Supervision::activeSessions($tenant);
        if ($sessions->isEmpty()) {
            return response()->json(['message' => 'No hay nadie de la plataforma viendo la empresa.', 'cut' => 0]);
        }

        $company = (string) DB::table('tenants')->where('id', $tenant)->value('name');
        foreach ($sessions as $session) {
            $token = PersonalAccessToken::find($session->id);
            if (! $token) {
                continue;
            }
            $metadata = ['how' => 'cut_by_tenant', 'token_id' => (string) $token->getKey(),
                'minutes' => (int) round($token->created_at->diffInMinutes(now())), 'cut_by' => $admin->name];
            PlatformAuditLogger::log($session->tokenable_id, 'platform.supervision_ended', 'Tenant', $tenant, metadata: $metadata);
            AuditLogger::log($tenant, $admin->id, 'platform.supervision_ended', 'Tenant', $tenant, metadata: $metadata + ['by' => $session->user_name]);
            Supervision::markCut($session->tokenable_id, $company);
            $token->delete();
        }

        return response()->json(['message' => 'Acceso cortado: la plataforma ya no está viendo la empresa.', 'cut' => $sessions->count()]);
    }

    /** Sale de la supervisión y vuelve a la sesión de la consola. */
    public function exit(Request $request)
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        $tenant = Supervision::tenantOfToken($token);
        if (! $user->is_super_admin || ! $tenant) {
            return response()->json(['message' => 'No estás en modo supervisor.'], 409);
        }

        $this->logEnd($user->id, $user->name, $tenant, $token, 'exit');
        $token->delete();

        return $this->backToConsole($request, $tenant);
    }

    /**
     * Vuelve a la consola cuando la sesión de supervisión ya venció (la API ya no la acepta):
     * sin sesión, solo con la cookie de la consola, que sigue siendo la que valida.
     */
    public function resume(Request $request)
    {
        $console = (string) $request->cookies->get(Supervision::RETURN_COOKIE, '');
        $token = $console !== '' ? PersonalAccessToken::findToken($console) : null;
        $valid = $token && ! Supervision::tenantOfToken($token) && (! $token->expires_at || ! $token->expires_at->isPast())
            && $token->tokenable?->is_super_admin;

        // Si la empresa cortó el acceso, la consola lo dice en lugar de "venció".
        $cut = $valid ? Supervision::pullCut((string) $token->tokenable_id) : null;

        $response = response()->json(['restored' => (bool) $valid, 'ended' => $cut !== null ? 'cut' : 'expired', 'tenant' => $cut], $valid ? 200 : 401)
            ->withCookie(Cookie::create(Supervision::RETURN_COOKIE, '', 1, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));

        return $valid
            ? $response->withCookie(SessionCookie::make($console, false, 0))
            : $response->withCookie(SessionCookie::forget());
    }

    private function backToConsole(Request $request, string $tenant)
    {
        $console = (string) $request->cookies->get(Supervision::RETURN_COOKIE, '');
        $valid = $console !== '' && ($token = PersonalAccessToken::findToken($console))
            && ! Supervision::tenantOfToken($token) && (! $token->expires_at || ! $token->expires_at->isPast())
            && $token->tokenable_id === $request->user()->id;

        $response = response()->json(['restored' => (bool) $valid, 'tenant_id' => $tenant])
            ->withCookie(Cookie::create(Supervision::RETURN_COOKIE, '', 1, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));

        return $valid
            ? $response->withCookie(SessionCookie::make($console, false, 0))
            : $response->withCookie(SessionCookie::forget());
    }

    private function logEnd(string $userId, string $name, string $tenant, PersonalAccessToken $token, string $how): void
    {
        $metadata = ['how' => $how, 'token_id' => (string) $token->getKey(), 'minutes' => (int) round($token->created_at->diffInMinutes(now()))];
        PlatformAuditLogger::log($userId, 'platform.supervision_ended', 'Tenant', $tenant, metadata: $metadata);
        DB::transaction(function () use ($tenant, $userId, $name, $metadata) {
            DB::statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant]);
            AuditLogger::log($tenant, $userId, 'platform.supervision_ended', 'Tenant', $tenant, metadata: $metadata + ['by' => $name]);
        });
    }

    /** Aviso en la campana (y por correo, si lo pidieron) a quienes administran la empresa. */
    private function notifyAdmins(Request $request, string $tenant, string $by, string $reason): void
    {
        $previous = $request->attributes->get('tenant_id');
        $request->attributes->set('tenant_id', $tenant);
        try {
            Notifier::send('platform.supervision_started', 'Soporte de la plataforma está viendo la empresa',
                "{$by} entró en modo supervisor (solo lectura, ".Supervision::MINUTES." minutos). Motivo: {$reason}. Si no lo esperabas, puedes cortar el acceso desde el aviso en la parte superior del sistema.",
                '/dashboard', Notifier::withPermission('tenant.manage'));
        } finally {
            $request->attributes->set('tenant_id', $previous);
        }
    }

    private function returnCookie(string $console): Cookie
    {
        return Cookie::create(Supervision::RETURN_COOKIE, $console, 0, '/', null, request()->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }
}
