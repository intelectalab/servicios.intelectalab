<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Console\Commands\SuperAdminAccess;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Controller;
use App\Mail\SuperAdminInvitationMail;
use App\Models\User;
use App\Services\PlatformAuditLogger;
use App\Services\PlatformWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gestión de cuentas Super Administrador desde la consola de plataforma.
 *
 * Mantiene las mismas reglas de seguridad que el comando `platform:super-admin`:
 * - Solo accesible con sesión activa de Super Administrador verificada en dos pasos (o sin código, si se le quitó).
 * - Un correo ya perteneciente a una empresa o al portal no puede convertirse en superadmin.
 * - Nunca se puede desactivar al último Super Administrador activo ni a la propia cuenta en sesión.
 * - Toda alta, reenvío, revocación o reactivación queda en `platform_audit_logs`.
 */
class SuperAdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentId = (string) $request->user()->id;

        $users = User::query()
            ->where('is_super_admin', true)
            ->orderByRaw("CASE WHEN status = 'ACTIVE' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'status', 'mfa_enabled', 'mfa_exempt', 'last_login_at', 'created_at']);

        $rows = $users->map(fn (User $u) => [
            'id' => (string) $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'status' => $u->status,
            'mfa_enabled' => (bool) $u->mfa_enabled,
            'mfa_exempt' => (bool) $u->mfa_exempt,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'created_at' => $u->created_at?->toIso8601String(),
            'is_current_user' => (string) $u->id === $currentId,
            'pending_activation' => $u->status === 'ACTIVE' && $u->last_login_at === null,
        ])->values();

        $active = $users->where('status', 'ACTIVE')->count();
        $pending = $users->where('status', 'ACTIVE')->whereNull('last_login_at')->count();
        $disabled = $users->where('status', '!=', 'ACTIVE')->count();

        return response()->json([
            'summary' => [
                'total' => $users->count(),
                'active' => $active,
                'pending' => $pending,
                'disabled' => $disabled,
            ],
            'data' => $rows,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $name = trim((string) ($data['name'] ?? ''));
        $by = $request->user();

        $user = User::where('email', $email)->first();

        if ($user && ! $user->is_super_admin) {
            return response()->json([
                'message' => 'Ese correo ya tiene una cuenta en una empresa o en el portal. Usa otro correo para la consola de plataforma.',
            ], 422);
        }

        if ($user && $user->last_login_at !== null) {
            return response()->json([
                'message' => 'Esa persona ya es Super Administrador y ya ingresó anteriormente. Si olvidó su contraseña, puede usar "¿Olvidó su contraseña?".',
            ], 422);
        }

        $created = ! $user;
        if ($created) {
            $user = DB::transaction(function () use ($email, $name) {
                $createdUser = User::create([
                    'email' => $email,
                    'password_hash' => Hash::make(Str::random(48)),
                    'name' => $name !== '' ? $name : Str::before($email, '@'),
                    'status' => 'ACTIVE',
                    'mfa_enabled' => true,
                ]);
                $createdUser->forceFill(['is_super_admin' => true])->save();

                return $createdUser;
            });
        } else {
            $updates = [];
            if ($user->status !== 'ACTIVE') {
                $updates['status'] = 'ACTIVE';
            }
            if ($name !== '' && $user->name !== $name) {
                $updates['name'] = $name;
            }
            if ($updates !== []) {
                $user->forceFill($updates)->save();
            }
        }

        $mailError = $this->sendInvitation($user, $by);
        if ($mailError !== null) {
            return response()->json([
                'message' => "La cuenta quedó registrada, pero no se pudo enviar el correo de invitación: {$mailError}. Puedes reenviar la invitación desde la lista.",
            ], 502);
        }

        PlatformAuditLogger::log(
            $by->id,
            $created ? 'platform.super_admin_invited' : 'platform.super_admin_reinvited',
            'User',
            $user->id,
            afterData: ['email' => $user->email, 'name' => $user->name],
            metadata: ['via' => 'ui'],
        );

        return response()->json([
            'message' => ($created ? 'Super Administrador invitado' : 'Invitación reenviada')." para {$user->email}. El código vence en ".SuperAdminAccess::INVITATION_DAYS.' días.',
            'user' => [
                'id' => (string) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status,
                'mfa_enabled' => (bool) $user->mfa_enabled,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'is_current_user' => false,
                'pending_activation' => $user->last_login_at === null,
            ],
        ], $created ? 201 : 200);
    }

    public function resendInvitation(Request $request, string $user): JsonResponse
    {
        $target = User::where('id', $user)->where('is_super_admin', true)->first();
        if (! $target) {
            return response()->json(['message' => 'Super Administrador no encontrado.'], 404);
        }

        if ($target->status !== 'ACTIVE') {
            return response()->json(['message' => 'La cuenta está desactivada. Reactívala primero para enviar una invitación.'], 422);
        }

        if ($target->last_login_at !== null) {
            return response()->json(['message' => 'Esta persona ya activó su cuenta e ingresó antes. Debe usar "¿Olvidó su contraseña?" si necesita restablecerla.'], 422);
        }

        $by = $request->user();
        $mailError = $this->sendInvitation($target, $by);
        if ($mailError !== null) {
            return response()->json([
                'message' => "No se pudo enviar el correo de invitación: {$mailError}.",
            ], 502);
        }

        PlatformAuditLogger::log(
            $by->id,
            'platform.super_admin_reinvited',
            'User',
            $target->id,
            afterData: ['email' => $target->email, 'name' => $target->name],
            metadata: ['via' => 'ui'],
        );

        return response()->json([
            'message' => "Invitación reenviada a {$target->email}. El código vence en ".SuperAdminAccess::INVITATION_DAYS.' días.',
        ]);
    }

    public function revoke(Request $request, string $user): JsonResponse
    {
        $by = $request->user();
        $target = User::where('id', $user)->where('is_super_admin', true)->first();

        if (! $target) {
            return response()->json(['message' => 'Super Administrador no encontrado.'], 404);
        }

        if ((string) $target->id === (string) $by->id) {
            return response()->json(['message' => 'No puedes quitarte el acceso a tu propia cuenta en sesión.'], 422);
        }

        if ($target->status !== 'ACTIVE') {
            return response()->json(['message' => 'Esta cuenta ya está desactivada.'], 422);
        }

        if (User::where('is_super_admin', true)->where('status', 'ACTIVE')->count() <= 1) {
            return response()->json(['message' => 'Es el único Super Administrador activo: la plataforma no puede quedarse sin ninguno.'], 422);
        }

        // Si vuelve más adelante, vuelve con código.
        $target->forceFill(['status' => 'DISABLED', 'mfa_exempt' => false])->save();
        $target->tokens()->delete();

        PlatformAuditLogger::log(
            $by->id,
            'platform.super_admin_revoked',
            'User',
            $target->id,
            beforeData: ['status' => 'ACTIVE'],
            afterData: ['status' => 'DISABLED'],
            metadata: ['email' => $target->email, 'via' => 'ui'],
        );

        return response()->json([
            'message' => "Acceso quitado a {$target->email}. Sus sesiones activas fueron cerradas.",
        ]);
    }

    public function reactivate(Request $request, string $user): JsonResponse
    {
        $by = $request->user();
        $target = User::where('id', $user)->where('is_super_admin', true)->first();

        if (! $target) {
            return response()->json(['message' => 'Super Administrador no encontrado.'], 404);
        }

        if ($target->status === 'ACTIVE') {
            return response()->json(['message' => 'Esta cuenta ya se encuentra activa.'], 422);
        }

        $target->forceFill(['status' => 'ACTIVE'])->save();

        $reinvited = false;
        if ($target->last_login_at === null) {
            $mailError = $this->sendInvitation($target, $by);
            $reinvited = $mailError === null;
        }

        PlatformAuditLogger::log(
            $by->id,
            'platform.super_admin_reactivated',
            'User',
            $target->id,
            beforeData: ['status' => 'DISABLED'],
            afterData: ['status' => 'ACTIVE'],
            metadata: ['email' => $target->email, 'reinvited' => $reinvited, 'via' => 'ui'],
        );

        return response()->json([
            'message' => $reinvited
                ? "Cuenta reactivada para {$target->email} y se envió una nueva invitación por correo."
                : "Cuenta reactivada para {$target->email}.",
        ]);
    }

    /**
     * Quita o vuelve a exigir el código de verificación a un superadmin.
     *
     * Quien lo cambia confirma con su contraseña. Para quitarlo, además, su sesión tuvo que pasar el
     * código (la base lo comprueba): quien solo consiga la contraseña de una cuenta sin código no
     * puede quitárselo a las demás. Al volver a exigirlo se cierran las sesiones que entraron sin él.
     */
    public function mfa(Request $request, string $user): JsonResponse
    {
        $data = $request->validate([
            'exempt' => ['required', 'boolean'],
            'password' => ['required', 'string'],
        ], ['password.required' => 'Escribe tu contraseña.']);
        $by = $request->user();
        $exempt = (bool) $data['exempt'];

        $target = Str::isUuid($user) ? User::where('id', $user)->where('is_super_admin', true)->first() : null;
        if (! $target) {
            return response()->json(['message' => 'Super Administrador no encontrado.'], 404);
        }

        if (! Hash::check($data['password'], $by->password_hash)) {
            PlatformAuditLogger::log($by->id, 'platform.super_admin_mfa_denied', 'User', $target->id, metadata: ['reason' => 'password']);
            throw ValidationException::withMessages(['password' => ['La contraseña no es correcta.']]);
        }

        if ($exempt && ! $by->currentAccessToken()->mfa) {
            return response()->json(['message' => 'Tu sesión entró sin código. Para quitárselo a una cuenta hace falta un Super Administrador que haya ingresado con código.'], 403);
        }
        if ($exempt && $target->status !== 'ACTIVE') {
            return response()->json(['message' => 'La cuenta está desactivada. Reactívala primero.'], 422);
        }
        if ((bool) $target->mfa_exempt === $exempt) {
            return response()->json(['message' => $exempt ? 'Esta cuenta ya ingresa sin código.' : 'Esta cuenta ya ingresa con código.'], 422);
        }

        PlatformWrites::run(function () use ($by, $target, $exempt) {
            $target->forceFill(['mfa_exempt' => $exempt])->save();
            if (! $exempt) {
                $target->tokens()->where('mfa', false)->delete();
            }
            PlatformAuditLogger::log(
                $by->id,
                $exempt ? 'platform.super_admin_mfa_removed' : 'platform.super_admin_mfa_required',
                'User',
                $target->id,
                beforeData: ['mfa_exempt' => ! $exempt],
                afterData: ['mfa_exempt' => $exempt],
                metadata: ['email' => $target->email, 'via' => 'ui'],
            );
        });

        return response()->json([
            'message' => $exempt
                ? "{$target->email} ya ingresa a la consola solo con su contraseña."
                : "{$target->email} vuelve a ingresar con código. Se cerraron sus sesiones abiertas sin él.",
        ]);
    }

    private function sendInvitation(User $user, User $by): ?string
    {
        $code = PasswordResetController::issueCode($user, SuperAdminAccess::INVITATION_DAYS * 24 * 60);
        $url = rtrim((string) config('app.frontend_url'), '/').'/reset-password?email='.rawurlencode($user->email);

        try {
            Mail::to($user->email)->send(new SuperAdminInvitationMail($by->name, $code, SuperAdminAccess::INVITATION_DAYS, $url));

            return null;
        } catch (Throwable $e) {
            report($e);

            return $e->getMessage();
        }
    }
}
