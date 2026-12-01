<?php

namespace App\Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bloque «Casos» de la landing: la landing lee los publicados (los 3 primeros por orden) y el
 * superadmin los crea, edita, publica y borra desde la consola.
 */
class LandingCaseController extends Controller
{
    private const CONNECTION = PlatformDashboardController::CONNECTION;

    /** Cuántos casos muestra la landing: uno destacado y dos al lado. */
    public const SHOWN = 3;

    private function db()
    {
        return DB::connection(self::CONNECTION);
    }

    private function row(object $r, bool $admin = false): array
    {
        $base = [
            'id' => $r->id, 'author_name' => $r->author_name, 'author_detail' => $r->author_detail, 'quote' => $r->quote,
            'metrics' => json_decode((string) $r->metrics, true) ?: [],
            'initials' => mb_strtoupper(collect(preg_split('/\s+/', trim($r->author_name)))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('')),
        ];

        return $admin ? [...$base, 'position' => $r->position, 'published' => (bool) $r->published, 'consent_confirmed' => (bool) $r->consent_confirmed, 'updated_at' => $r->updated_at] : $base;
    }

    public function published(): JsonResponse
    {
        $rows = $this->db()->table('landing_cases')->where('published', true)->orderBy('position')->orderBy('created_at')->limit(self::SHOWN)->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->row($r))->values()]);
    }

    // ---- Consola ----

    public function index(): JsonResponse
    {
        $rows = $this->db()->table('landing_cases')->orderByDesc('published')->orderBy('position')->orderBy('created_at')->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->row($r, true))->values(), 'shown' => self::SHOWN]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'author_name' => ['required', 'string', 'max:120'],
            'author_detail' => ['required', 'string', 'max:160'],
            'quote' => ['required', 'string', 'max:600'],
            'metrics' => ['present', 'array', 'max:2'],
            'metrics.*.value' => ['required', 'string', 'max:20'],
            'metrics.*.label' => ['required', 'string', 'max:40'],
            'position' => ['required', 'integer', 'min:0', 'max:999'],
            'published' => ['boolean'],
            'consent_confirmed' => ['boolean'],
        ], [
            'author_name.required' => 'Escribe quién da el testimonio (nombre o cargo).',
            'author_detail.required' => 'Escribe el rubro y la ciudad o la empresa.',
            'quote.required' => 'Escribe el testimonio.',
            'quote.max' => 'El testimonio no debe pasar de 600 caracteres.',
            'metrics.max' => 'Como máximo dos cifras por caso.',
            'metrics.*.value.required' => 'Cada cifra necesita su valor.',
            'metrics.*.label.required' => 'Cada cifra necesita su descripción.',
        ]);
    }

    private function payload(array $data, Request $request): array|JsonResponse
    {
        $published = (bool) ($data['published'] ?? false);
        $consent = (bool) ($data['consent_confirmed'] ?? false);
        if ($published && ! $consent) {
            return response()->json(['message' => 'Para publicar un caso, confirma que el cliente autorizó publicar su testimonio.', 'errors' => ['consent_confirmed' => ['Confirma la autorización del cliente para publicarlo.']]], 422);
        }

        return [
            'author_name' => trim($data['author_name']), 'author_detail' => trim($data['author_detail']), 'quote' => trim($data['quote']),
            'metrics' => json_encode(array_values(array_map(fn ($m) => ['value' => trim($m['value']), 'label' => trim($m['label'])], $data['metrics'])), JSON_UNESCAPED_UNICODE),
            'position' => $data['position'], 'published' => $published, 'consent_confirmed' => $consent,
            'updated_by' => $request->user()->id, 'updated_at' => now(),
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $values = $this->payload($this->validated($request), $request);
        if ($values instanceof JsonResponse) {
            return $values;
        }
        $id = (string) Str::uuid();
        $this->db()->table('landing_cases')->insert([...$values, 'id' => $id, 'created_at' => now()]);
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_case.create', 'LandingCase', $id, null, ['published' => $values['published']], ['author' => $values['author_name']], self::CONNECTION);

        return response()->json($this->row($this->db()->table('landing_cases')->where('id', $id)->first(), true), 201);
    }

    public function update(string $case, Request $request): JsonResponse
    {
        abort_unless(Str::isUuid($case), 404);
        $row = $this->db()->table('landing_cases')->where('id', $case)->first();
        abort_unless($row, 404);
        $values = $this->payload($this->validated($request), $request);
        if ($values instanceof JsonResponse) {
            return $values;
        }
        $this->db()->table('landing_cases')->where('id', $row->id)->update($values);
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_case.update', 'LandingCase', $row->id, ['published' => (bool) $row->published], ['published' => $values['published']], ['author' => $values['author_name']], self::CONNECTION);

        return response()->json($this->row($this->db()->table('landing_cases')->where('id', $row->id)->first(), true));
    }

    public function destroy(string $case, Request $request): JsonResponse
    {
        abort_unless(Str::isUuid($case), 404);
        $row = $this->db()->table('landing_cases')->where('id', $case)->first();
        abort_unless($row, 404);
        $this->db()->table('landing_cases')->where('id', $row->id)->delete();
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_case.delete', 'LandingCase', $row->id, ['published' => (bool) $row->published], null, ['author' => $row->author_name], self::CONNECTION);

        return response()->json(['deleted' => true]);
    }
}
