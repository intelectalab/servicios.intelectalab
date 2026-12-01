<?php

namespace App\Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\ComplaintsBook;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Libro de Reclamaciones: el consumidor registra su hoja y la consulta (con su código y su
 * documento) sin sesión; los superadmins la leen y la responden desde la consola.
 */
class ComplaintsBookController extends Controller
{
    /** Datos del proveedor y plazo, para la cabecera del formulario. */
    public function info(): JsonResponse
    {
        return response()->json(['provider' => ComplaintsBook::provider(), 'response_days' => (int) config('complaints.response_days', 15)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'consumer_name' => ['required', 'string', 'max:200'],
            'consumer_document' => ['required', 'string', 'max:40'],
            'consumer_email' => ['required', 'email:rfc', 'max:255'],
            'consumer_phone' => ['required', 'string', 'max:40'],
            'consumer_address' => ['nullable', 'string', 'max:300'],
            'guardian' => ['nullable', 'string', 'max:200'],
            'item_type' => ['required', 'string', 'max:120'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'item_description' => ['nullable', 'string', 'max:500'],
            'kind' => ['required', 'in:RECLAMO,QUEJA'],
            'detail' => ['required', 'string', 'max:5000'],
            'request' => ['required', 'string', 'max:3000'],
            'declared' => ['accepted'],
            'website' => ['nullable', 'max:0'],
        ], [
            'consumer_name.required' => 'Escribe tus nombres y apellidos.',
            'consumer_document.required' => 'Indica tu tipo y número de documento.',
            'consumer_email.required' => 'Escribe tu correo: ahí te llegará la respuesta.',
            'consumer_email.email' => 'Ese correo no es válido.',
            'consumer_phone.required' => 'Escribe tu teléfono.',
            'item_type.required' => 'Elige el producto o servicio.',
            'detail.required' => 'Cuéntanos el detalle.',
            'request.required' => 'Indica tu pedido.',
            'declared.accepted' => 'Marca la declaración para registrar la hoja.',
            'website.max' => 'No se pudo registrar.',
        ]);

        $provider = ComplaintsBook::provider();
        $sheet = ComplaintsBook::db()->transaction(function () use ($data, $provider, $request) {
            $number = ComplaintsBook::nextNumber();
            $id = (string) Str::uuid();
            ComplaintsBook::db()->table('complaint_sheets')->insert([
                'id' => $id, 'number' => $number, 'code' => ComplaintsBook::code($number),
                'provider_name' => $provider['name'], 'provider_ruc' => $provider['ruc'], 'provider_address' => $provider['address'],
                'consumer_name' => trim($data['consumer_name']), 'consumer_document' => trim($data['consumer_document']),
                'consumer_email' => mb_strtolower(trim($data['consumer_email'])), 'consumer_phone' => trim($data['consumer_phone']),
                'consumer_address' => trim((string) ($data['consumer_address'] ?? '')) ?: null, 'guardian' => trim((string) ($data['guardian'] ?? '')) ?: null,
                'item_type' => trim($data['item_type']), 'amount' => isset($data['amount']) && $data['amount'] !== '' ? round((float) $data['amount'], 2) : null,
                'item_description' => trim((string) ($data['item_description'] ?? '')) ?: null,
                'kind' => $data['kind'], 'detail' => trim($data['detail']), 'request' => trim($data['request']),
                'due_date' => ComplaintsBook::dueDate(now())->toDateString(),
                // Evidencia sin guardar la dirección tal cual: su huella con la clave de la app.
                'ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => now(),
            ]);

            return ComplaintsBook::db()->table('complaint_sheets')->where('id', $id)->first();
        });

        $copySent = ComplaintsBook::sendCopy($sheet);

        return response()->json([...ComplaintsBook::publicRow($sheet), 'copy_sent' => $copySent], 201);
    }

    /** El consumidor consulta su hoja (y la respuesta) con su código y su número de documento. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20'], 'document' => ['required', 'string', 'max:40']]);
        $sheet = ComplaintsBook::db()->table('complaint_sheets')->where('code', strtoupper(trim($data['code'])))->first();
        $norm = fn (?string $v) => preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $v));
        // Código o documento que no coinciden: la misma respuesta (no se revela si el código existe).
        if (! $sheet || $norm($data['document']) === '' || ! str_contains($norm($sheet->consumer_document), $norm($data['document']))) {
            return response()->json(['message' => 'No encontramos una hoja con ese código y documento.'], 404);
        }

        return response()->json(ComplaintsBook::publicRow($sheet));
    }

    // ---- Consola ----

    public function index(): JsonResponse
    {
        $rows = ComplaintsBook::db()->table('complaint_sheets')->orderByRaw("CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END")->orderBy('due_date')->orderByDesc('number')
            ->get(['id', 'code', 'number', 'consumer_name', 'consumer_email', 'item_type', 'kind', 'status', 'due_date', 'created_at', 'responded_at', 'copy_sent_at', 'response_sent_at']);
        $today = now('America/Lima')->toDateString();

        return response()->json([
            'data' => $rows->map(fn ($r) => [...(array) $r, 'overdue' => $r->status === 'PENDING' && $r->due_date < $today])->values(),
            'today' => $today,
        ]);
    }

    public function show(string $sheet): JsonResponse
    {
        abort_unless(Str::isUuid($sheet), 404);
        $row = ComplaintsBook::db()->table('complaint_sheets')->where('id', $sheet)->first();
        abort_unless($row, 404);

        return response()->json([...ComplaintsBook::publicRow($row), 'id' => $row->id, 'copy_sent_at' => $row->copy_sent_at, 'response_sent_at' => $row->response_sent_at]);
    }

    /** Responder la hoja (una sola vez): queda en la hoja y se envía al correo del consumidor. */
    public function respond(string $sheet, Request $request): JsonResponse
    {
        abort_unless(Str::isUuid($sheet), 404);
        $data = $request->validate(['response' => ['required', 'string', 'min:10', 'max:8000']], [
            'response.required' => 'Escribe la respuesta.', 'response.min' => 'La respuesta es muy corta.',
        ]);
        $row = ComplaintsBook::db()->table('complaint_sheets')->where('id', $sheet)->first();
        abort_unless($row, 404);
        if ($row->status === 'ANSWERED') {
            return response()->json(['message' => 'Esta hoja ya fue respondida.', 'code' => 'ALREADY_ANSWERED'], 409);
        }
        ComplaintsBook::db()->table('complaint_sheets')->where('id', $row->id)->where('status', 'PENDING')->update([
            'status' => 'ANSWERED', 'response' => trim($data['response']), 'responded_at' => now(), 'responded_by' => $request->user()->id,
        ]);
        $row = ComplaintsBook::db()->table('complaint_sheets')->where('id', $row->id)->first();
        $sent = ComplaintsBook::sendResponse($row);
        PlatformAuditLogger::log($request->user()->id, 'platform.complaint.respond', 'ComplaintSheet', $row->id, ['status' => 'PENDING'], ['status' => 'ANSWERED'], ['code' => $row->code, 'sent' => $sent], ComplaintsBook::CONNECTION);

        return response()->json([...ComplaintsBook::publicRow($row), 'id' => $row->id, 'response_sent' => $sent]);
    }

    /** Reenviar por correo la copia o la respuesta (cuando el correo estaba caído). */
    public function resend(string $sheet, Request $request): JsonResponse
    {
        abort_unless(Str::isUuid($sheet), 404);
        $row = ComplaintsBook::db()->table('complaint_sheets')->where('id', $sheet)->first();
        abort_unless($row, 404);
        $sent = $row->status === 'ANSWERED' ? ComplaintsBook::sendResponse($row) : ComplaintsBook::sendCopy($row);
        PlatformAuditLogger::log($request->user()->id, 'platform.complaint.resend', 'ComplaintSheet', $row->id, null, null, ['code' => $row->code, 'sent' => $sent], ComplaintsBook::CONNECTION);

        return response()->json(['sent' => $sent]);
    }
}
