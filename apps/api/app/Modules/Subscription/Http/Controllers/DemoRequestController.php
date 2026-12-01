<?php

namespace App\Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\DemoRequests;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * «Solicitar demo» de la landing: el interesado la envía sin sesión y los superadmins la
 * atienden desde la consola (estado, fecha acordada, enlace, notas y confirmación por correo).
 */
class DemoRequestController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_name' => ['required', 'string', 'max:200'],
            'company' => ['required', 'string', 'max:250'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'team_size' => ['nullable', 'string', 'max:40'],
            'interest' => ['nullable', 'string', 'max:120'],
            'modality' => ['required', 'in:VIDEO,PHONE,ONSITE'],
            'preferred_date' => ['nullable', 'date_format:Y-m-d', 'after:today', 'before:+3 months'],
            'preferred_slot' => ['nullable', 'in:MORNING,AFTERNOON,ANY'],
            'message' => ['nullable', 'string', 'max:2000'],
            'consent' => ['accepted'],
            'website' => ['nullable', 'max:0'],
        ], [
            'contact_name.required' => 'Escriba su nombre y cargo.',
            'company.required' => 'Escriba el RUC y la razón social de su empresa.',
            'email.required' => 'Escriba su correo: ahí le escribirá el consultor.',
            'email.email' => 'Ese correo no es válido.',
            'modality.required' => 'Elija cómo prefiere la reunión.',
            'modality.in' => 'Elija cómo prefiere la reunión.',
            'preferred_date.after' => 'Elija una fecha a partir de mañana.',
            'preferred_date.before' => 'Elija una fecha dentro de los próximos 3 meses.',
            'preferred_date.date_format' => 'La fecha no es válida.',
            'consent.accepted' => 'Acepte la política de privacidad para enviar la solicitud.',
            'website.max' => 'No se pudo enviar la solicitud.',
        ]);
        $email = mb_strtolower(trim($data['email']));

        // La misma persona que envía dos veces seguidas (doble clic o reintento): una sola solicitud.
        $recent = DemoRequests::db()->table('demo_requests')->where('email', $email)->where('status', 'NEW')
            ->where('created_at', '>', now()->subMinutes(10))->exists();
        if ($recent) {
            return response()->json(['received' => true, 'email' => $email], 201);
        }

        $id = (string) Str::uuid();
        $text = fn (?string $v) => ($v = trim((string) $v)) === '' ? null : $v;
        DemoRequests::db()->table('demo_requests')->insert([
            'id' => $id, 'contact_name' => trim($data['contact_name']), 'company' => trim($data['company']), 'email' => $email,
            'phone' => $text($data['phone'] ?? null), 'team_size' => $text($data['team_size'] ?? null), 'interest' => $text($data['interest'] ?? null),
            'modality' => $data['modality'], 'preferred_date' => $data['preferred_date'] ?? null, 'preferred_slot' => $data['preferred_slot'] ?? null,
            'message' => $text($data['message'] ?? null),
            'ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DemoRequests::sendReceived(DemoRequests::db()->table('demo_requests')->where('id', $id)->first());

        return response()->json(['received' => true, 'email' => $email], 201);
    }

    // ---- Consola ----

    public function index(): JsonResponse
    {
        $rows = DemoRequests::db()->table('demo_requests')
            ->orderByRaw("CASE status WHEN 'NEW' THEN 0 WHEN 'CONTACTED' THEN 1 WHEN 'SCHEDULED' THEN 2 ELSE 3 END")
            ->orderByDesc('created_at')->get();

        return response()->json(['data' => $rows->map(fn ($r) => DemoRequests::row($r))->values()]);
    }

    public function update(string $demo, Request $request): JsonResponse
    {
        abort_unless(Str::isUuid($demo), 404);
        $data = $request->validate([
            'status' => ['required', 'in:NEW,CONTACTED,SCHEDULED,DONE,DISCARDED'],
            'scheduled_at' => ['nullable', 'required_if:status,SCHEDULED', 'date_format:Y-m-d\TH:i'],
            'meeting_link' => ['nullable', 'url:http,https', 'max:500'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'send_confirmation' => ['boolean'],
            'updated_at' => ['nullable', 'string'],
        ], [
            'scheduled_at.required_if' => 'Indica la fecha y la hora de la demo agendada.',
            'scheduled_at.date_format' => 'La fecha y la hora no son válidas.',
            'meeting_link.url' => 'El enlace debe empezar con https://.',
        ]);
        $row = DemoRequests::db()->table('demo_requests')->where('id', $demo)->first();
        abort_unless($row, 404);
        // Dos superadmins con la misma solicitud abierta: no se pisa lo que guardó el otro.
        if (! empty($data['updated_at']) && Carbon::parse($data['updated_at'])->notEqualTo(Carbon::parse($row->updated_at))) {
            return response()->json(['message' => 'Otra persona actualizó esta solicitud. Vuelve a abrirla para ver sus cambios.', 'code' => 'STALE'], 409);
        }

        $scheduled = ! empty($data['scheduled_at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['scheduled_at'], 'America/Lima')->utc() : null;
        $text = fn (?string $v) => ($v = trim((string) $v)) === '' ? null : $v;
        DemoRequests::db()->table('demo_requests')->where('id', $row->id)->update([
            'status' => $data['status'], 'scheduled_at' => $scheduled, 'meeting_link' => $text($data['meeting_link'] ?? null),
            'notes' => $text($data['notes'] ?? null), 'updated_by' => $request->user()->id,
        ]);
        $fresh = DemoRequests::db()->table('demo_requests')->where('id', $row->id)->first();
        $sent = null;
        if ($fresh->status === 'SCHEDULED' && $request->boolean('send_confirmation')) {
            $sent = DemoRequests::sendConfirmation($fresh);
            $fresh = DemoRequests::db()->table('demo_requests')->where('id', $row->id)->first();
        }
        PlatformAuditLogger::log($request->user()->id, 'platform.demo_request.update', 'DemoRequest', $row->id,
            ['status' => $row->status, 'scheduled_at' => $row->scheduled_at], ['status' => $fresh->status, 'scheduled_at' => $fresh->scheduled_at],
            ['company' => $row->company, 'confirmation_sent' => $sent], DemoRequests::CONNECTION);

        return response()->json([...DemoRequests::row($fresh), 'confirmation_sent' => $sent]);
    }
}
