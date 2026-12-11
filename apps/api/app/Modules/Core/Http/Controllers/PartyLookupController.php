<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\PartyLookup\PartyLookupProvider;
use App\Modules\Core\PartyLookup\PartyLookupUnavailable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Consulta de RUC y DNI para rellenar el alta de un cliente o un proveedor.
 *
 * Devuelve datos públicos del padrón, nunca los guarda: quien da de alta sigue decidiendo qué
 * se registra. La respuesta se guarda en caché común a todas las empresas, porque un RUC es
 * público y no pertenece a ninguna.
 */
class PartyLookupController extends Controller
{
    public function __invoke(Request $request, PartyLookupProvider $provider)
    {
        $data = $request->validate([
            'document_type' => ['required', 'in:RUC,DNI'],
            'document_number' => ['required', 'string', 'max:15'],
        ]);

        $number = preg_replace('/\D/', '', $data['document_number']);
        $type = $data['document_type'];

        // Las longitudes son fijas: avisar aquí ahorra una consulta que el padrón iba a rechazar.
        $expected = $type === 'RUC' ? 11 : 8;
        if (strlen((string) $number) !== $expected) {
            throw ValidationException::withMessages([
                'document_number' => [$type === 'RUC'
                    ? 'El RUC tiene 11 dígitos.'
                    : 'El DNI tiene 8 dígitos.'],
            ]);
        }

        $hours = (int) config('party_lookup.cache_hours');
        $key = "party-lookup:{$type}:{$number}";

        try {
            // El «no encontrado» también se guarda, como false, para no volver a preguntar por un
            // número mal escrito en cada tecleo. Cache::has distingue false de ausente.
            $cached = Cache::get($key);
            if ($cached === null) {
                $identity = $provider->lookup($type, (string) $number);
                $cached = $identity?->toArray() ?? false;
                Cache::put($key, $cached, now()->addHours(max(1, $hours)));
            }
        } catch (PartyLookupUnavailable $e) {
            // El servicio no respondió: no es lo mismo que «no existe». La pantalla deja escribir
            // los datos a mano en lugar de bloquear el alta.
            return response()->json([
                'found' => null,
                'message' => $e->getMessage().' Puedes escribir los datos a mano.',
            ], 503);
        }

        if ($cached === false) {
            return response()->json([
                'found' => false,
                'message' => $type === 'RUC'
                    ? 'El padrón no reconoce ese RUC.'
                    : 'El padrón no reconoce ese DNI.',
            ], 404);
        }

        $warning = null;
        $status = strtoupper((string) ($cached['status'] ?? ''));
        $condition = strtoupper((string) ($cached['condition'] ?? ''));
        if ($status !== '' && ! str_contains($status, 'ACTIVO')) {
            $warning = "El padrón lo muestra como «{$cached['status']}».";
        } elseif (str_contains($condition, 'NO HABIDO')) {
            $warning = 'El padrón lo muestra con domicilio no habido.';
        }

        return response()->json(['found' => true, 'identity' => $cached, 'warning' => $warning]);
    }
}
