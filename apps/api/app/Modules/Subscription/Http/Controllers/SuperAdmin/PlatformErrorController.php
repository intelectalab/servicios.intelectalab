<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Mail\PlatformErrorMail;
use App\Modules\Subscription\Support\PlatformErrors;
use App\Modules\Subscription\Support\PlatformSettings;
use App\Services\PlatformAuditLogger;
use App\Services\TenantSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Consola → Plataforma → Errores del sistema, y el aviso (público) de las pantallas que fallan. */
class PlatformErrorController extends Controller
{
    /** Más filas que estas no se cargan: la pantalla muestra las más recientes. */
    private const LIMIT = 1000;

    /** Lo llama el navegador cuando una pantalla se rompe. La empresa la decide el servidor, no quien avisa. */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'route' => ['nullable', 'string', 'max:500'],
            'stack' => ['nullable', 'string', 'max:8000'],
            'kind' => ['nullable', 'string', 'max:80'],
        ]);
        if (! config('app.platform_errors')) {
            return response()->json(['ok' => true], 202);
        }

        $user = $request->user('sanctum');
        PlatformErrors::record([
            'source' => 'WEB',
            'message' => $data['message'],
            'exception_class' => $data['kind'] ?? null,
            'route' => $data['route'] ?? '/',
            'host' => $request->getHost(),
            'tenant_id' => $user && ! $user->is_super_admin ? DB::selectOne('SELECT resolve_active_tenant_for_user(?) AS id', [$user->id])?->id : null,
            'slug' => TenantSite::slugOf($request),
            'user_agent' => $request->userAgent(),
            'stack' => $data['stack'] ?? null,
        ]);

        return response()->json(['ok' => true], 202);
    }

    public function index(): JsonResponse
    {
        $rows = $this->table()->orderByDesc('last_seen_at')->limit(self::LIMIT)->get([
            'id', 'source', 'status', 'message', 'route', 'tenant_name', 'http_status', 'occurrences', 'first_seen_at', 'last_seen_at',
        ]);

        return response()->json(['data' => $rows, 'settings' => PlatformErrors::settings()]);
    }

    public function show(string $error): JsonResponse
    {
        $row = $this->table()->where('id', $error)->first();

        return $row ? response()->json($row) : $this->missing();
    }

    public function update(Request $request, string $error): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:OPEN,RESOLVED,IGNORED'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['status.*' => 'Elige un estado válido.', 'note.max' => 'La nota tiene un máximo de 500 caracteres.']);
        $before = $this->table()->where('id', $error)->first(['id', 'status', 'message']);
        if (! $before) {
            return $this->missing();
        }

        $open = $data['status'] === 'OPEN';
        $note = trim((string) ($data['note'] ?? ''));
        $this->table()->where('id', $error)->update([
            'status' => $data['status'],
            'resolved_at' => $open ? null : now(),
            'resolved_by_name' => $open ? null : mb_substr((string) $request->user()->name, 0, 150),
            'note' => $note !== '' ? $note : null,
        ]);
        PlatformAuditLogger::log($request->user()->id, 'platform.error.status_changed', 'PlatformError', $error,
            ['status' => $before->status], ['status' => $data['status'], 'note' => $note, 'message' => $before->message]);

        return $this->show($error);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'emails' => ['present', 'array', 'max:5'],
            'emails.*' => ['required', 'email', 'max:255', 'distinct:ignore_case'],
            'cooldown_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
        ], [
            'emails.max' => 'Puedes poner hasta 5 correos.',
            'emails.*.email' => 'Revisa los correos: hay uno mal escrito.',
            'emails.*.distinct' => 'Hay un correo repetido.',
            'cooldown_minutes.*' => 'La espera va de 5 a 1440 minutos.',
        ]);
        $before = PlatformErrors::settings();
        $after = ['emails' => array_map(fn ($email) => mb_strtolower(trim($email)), array_values($data['emails'])), 'cooldown_minutes' => (int) $data['cooldown_minutes']];
        PlatformSettings::set(PlatformErrors::SETTINGS_KEY, $after);
        PlatformAuditLogger::log($request->user()->id, 'platform.error.settings_updated', 'PlatformSettings', null, $before, $after);

        return response()->json(['settings' => $after]);
    }

    /** Correo de prueba a los destinatarios guardados. */
    public function testMail(): JsonResponse
    {
        $emails = PlatformErrors::settings()['emails'];
        if ($emails === []) {
            return response()->json(['message' => 'Primero guarda al menos un correo.'], 422);
        }
        try {
            foreach ($emails as $email) {
                Mail::to($email)->send(PlatformErrorMail::test());
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'El correo de prueba no salió. Revisa el correo de la plataforma.'], 502);
        }

        return response()->json(['sent' => count($emails)]);
    }

    private function table()
    {
        return DB::connection(PlatformDashboardController::CONNECTION)->table('platform_errors');
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Ese error ya no existe.'], 404);
    }
}
