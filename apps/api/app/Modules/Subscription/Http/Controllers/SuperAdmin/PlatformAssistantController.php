<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Assistant;
use App\Services\Assistant\PlatformIntents;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDOException;

/**
 * Asistente de la consola: preguntas sobre la plataforma (pruebas, suscripciones, demos, reclamos,
 * salud, copias, empresas), con el usuario de base de la consola. No guarda las preguntas.
 */
class PlatformAssistantController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['suggestions' => Assistant::suggestions((new PlatformIntents)->all()), 'can_teach' => false]);
    }

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:200']]);

        try {
            return response()->json(['id' => null, ...Assistant::respond($data['question'], (new PlatformIntents)->all())]);
        } catch (QueryException|PDOException $e) {
            report($e);

            return response()->json(['code' => 'PLATFORM_DB_UNAVAILABLE', 'message' => 'La consola no pudo conectarse con su usuario de base de datos.'], 503);
        }
    }
}
