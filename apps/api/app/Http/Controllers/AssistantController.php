<?php

namespace App\Http\Controllers;

use App\Services\Assistant\Assistant;
use App\Services\Assistant\TenantIntents;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asistente de la empresa (botón flotante, Alt+K): preguntas con las consultas que la persona
 * puede usar; sus sinónimos y las preguntas que no entendió, para el administrador (tenant.manage).
 */
class AssistantController extends Controller
{
    /** Días que se guardan las preguntas. */
    public const KEEP_DAYS = 90;

    public function index(Request $request): JsonResponse
    {
        $intents = (new TenantIntents($request))->all();

        return response()->json([
            'suggestions' => Assistant::suggestions($intents),
            'can_teach' => in_array('tenant.manage', $request->user()->permissionCodes(), true),
        ]);
    }

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:200']]);
        $tenantId = (string) $request->attributes->get('tenant_id');
        $aliases = DB::table('assistant_aliases')->where('tenant_id', $tenantId)->pluck('meaning', 'term')->all();

        $response = Assistant::respond($data['question'], (new TenantIntents($request))->all(), $aliases);

        // Los saludos y los "¿cómo hago...?" (los responde el manual) no se registran.
        $outcome = match (true) {
            $response['kind'] === 'answer' => 'ANSWERED',
            $response['kind'] === 'denied' => 'DENIED',
            $response['kind'] === 'unknown' && empty($response['how_to']) => 'UNKNOWN',
            default => null,
        };
        $id = null;
        if ($outcome) {
            $id = (string) DB::table('assistant_questions')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $request->user()->id,
                'intent' => $response['intent'],
                'outcome' => $outcome,
                // Solo el texto de lo que no se entendió, sin números ni códigos.
                'question' => $outcome === 'UNKNOWN' ? self::mask($data['question']) : null,
                'created_at' => now(),
            ], 'id');
            if (random_int(1, 50) === 1) {
                DB::table('assistant_questions')->where('tenant_id', $tenantId)->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
            }
        }

        return response()->json(['id' => $id, ...$response]);
    }

    /** "¿Te sirvió?": solo quien preguntó, y solo esa marca. */
    public function feedback(Request $request, string $question): JsonResponse
    {
        $data = $request->validate(['helpful' => ['required', 'boolean']]);
        $updated = DB::table('assistant_questions')->where('id', $question)->where('user_id', $request->user()->id)->update(['helpful' => $data['helpful']]);
        abort_unless($updated, 404);

        return response()->json(['ok' => true]);
    }

    /** Sinónimos de la empresa y las preguntas que no entendió en los últimos 30 días. */
    public function teaching(Request $request): JsonResponse
    {
        $tenantId = (string) $request->attributes->get('tenant_id');

        return response()->json([
            'aliases' => DB::table('assistant_aliases')->where('tenant_id', $tenantId)->orderBy('term')->get(['id', 'term', 'meaning', 'created_at']),
            'unknown' => DB::table('assistant_questions')->where('tenant_id', $tenantId)->where('outcome', 'UNKNOWN')->where('created_at', '>=', now()->subDays(30))
                ->selectRaw('question, count(*) AS times, max(created_at) AS last_at')->groupBy('question')->orderByDesc('times')->orderByDesc('last_at')->limit(30)->get(),
            'stats' => DB::table('assistant_questions')->where('tenant_id', $tenantId)->where('created_at', '>=', now()->subDays(30))
                ->selectRaw("count(*) AS total, count(*) FILTER (WHERE outcome = 'ANSWERED') AS answered, count(*) FILTER (WHERE outcome = 'UNKNOWN') AS unknown,
                    count(*) FILTER (WHERE helpful) AS helpful, count(*) FILTER (WHERE helpful = false) AS not_helpful")->first(),
        ]);
    }

    public function storeAlias(Request $request): JsonResponse
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $request->validate([
            'term' => ['required', 'string', 'min:2', 'max:60'],
            'meaning' => ['required', 'string', 'min:2', 'max:80'],
        ]);
        if (DB::table('assistant_aliases')->where('tenant_id', $tenantId)->whereRaw('lower(term) = lower(?)', [trim($data['term'])])->exists()) {
            throw ValidationException::withMessages(['term' => 'Esa palabra ya tiene un significado.']);
        }

        $id = DB::table('assistant_aliases')->insertGetId([
            'tenant_id' => $tenantId, 'term' => trim($data['term']), 'meaning' => trim($data['meaning']), 'created_by' => $request->user()->id,
        ], 'id');
        AuditLogger::log($tenantId, (string) $request->user()->id, 'assistant.alias_created', 'AssistantAlias', (string) $id, null, ['term' => trim($data['term']), 'meaning' => trim($data['meaning'])]);

        return response()->json(DB::table('assistant_aliases')->where('id', $id)->first(['id', 'term', 'meaning', 'created_at']), 201);
    }

    public function destroyAlias(Request $request, string $alias): JsonResponse
    {
        $row = DB::table('assistant_aliases')->where('id', $alias)->first();
        abort_unless($row, 404);
        DB::table('assistant_aliases')->where('id', $alias)->delete();
        AuditLogger::log((string) $request->attributes->get('tenant_id'), (string) $request->user()->id, 'assistant.alias_deleted', 'AssistantAlias', $alias, ['term' => $row->term, 'meaning' => $row->meaning]);

        return response()->json(['ok' => true]);
    }

    /** Sin números ni códigos (documentos, RUC, teléfonos, montos). */
    public static function mask(string $question): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', preg_replace('/\d/', '#', $question) ?? '') ?? ''), 0, 200);
    }
}
