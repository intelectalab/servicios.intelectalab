<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\PlatformSettings;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Orden y visibilidad de los bloques de la landing. Lo cambia el superadmin desde «Modificar
 * Landing» y lo ven todos los visitantes (antes se guardaba solo en el navegador de quien editaba).
 */
class LandingBlocksController extends Controller
{
    public const KEY = 'landing_blocks';

    /** Público: lo pide la landing al cargar. Sin configuración, la landing usa su orden de siempre. */
    public function show(): JsonResponse
    {
        return response()->json(['blocks' => PlatformSettings::get(self::KEY)]);
    }

    /**
     * Público: canales de contacto de la plataforma para el chat de la landing (WhatsApp, correo y
     * horario de la consola → Configuración). Sin configurar, el chat ofrece solo el formulario de demo.
     */
    public function contact(): JsonResponse
    {
        $support = PlatformSettings::support();

        return response()->json(['contact' => $support ? [
            'whatsapp' => preg_replace('/\D/', '', (string) ($support['whatsapp'] ?? '')) ?: null,
            'email' => $support['email'] ?? null,
            'schedule' => ($support['schedule'] ?? '') ?: null,
        ] : null]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order' => ['required', 'array', 'min:1', 'max:40'],
            'order.*' => ['required', 'string', 'distinct', 'regex:/^[a-z0-9-]{1,40}$/'],
            'hidden' => ['present', 'array', 'max:40'],
            'hidden.*' => ['string', 'distinct', 'regex:/^[a-z0-9-]{1,40}$/'],
        ]);
        $after = [
            'order' => array_values($data['order']),
            // Solo se ocultan bloques que están en el orden.
            'hidden' => array_values(array_intersect($data['hidden'], $data['order'])),
        ];
        $before = PlatformSettings::get(self::KEY);
        if ($before === $after) {
            return response()->json(['blocks' => $after]);
        }

        PlatformSettings::set(self::KEY, $after);
        PlatformAuditLogger::log(
            $request->user()->id,
            'platform.settings_updated',
            'PlatformSettings',
            null,
            $before,
            $after,
            ['setting' => self::KEY],
            PlatformDashboardController::CONNECTION,
        );

        return response()->json(['blocks' => $after]);
    }
}
