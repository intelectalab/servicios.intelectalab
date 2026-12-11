<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\PlatformSettings;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Orden y visibilidad de los bloques de la landing. El superadmin lo cambia en «Modificar Landing»
 * como borrador (DRAFT) y lo ven los visitantes al publicar (KEY), junto con textos y secciones.
 */
class LandingBlocksController extends Controller
{
    public const KEY = 'landing_blocks';

    /** Borrador del orden y los ocultos: lo ve la vista previa; «Publicar cambios» lo pasa a KEY. */
    public const DRAFT = 'landing_blocks_draft';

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
            'order' => ['required', 'array', 'min:1', 'max:60'],
            'order.*' => ['required', 'string', 'distinct', 'regex:/^[a-z0-9-]{1,40}$/'],
            'hidden' => ['present', 'array', 'max:60'],
            'hidden.*' => ['string', 'distinct', 'regex:/^[a-z0-9-]{1,40}$/'],
        ]);
        $after = [
            'order' => array_values($data['order']),
            // Solo se ocultan bloques que están en el orden.
            'hidden' => array_values(array_intersect($data['hidden'], $data['order'])),
        ];
        // Se guarda como borrador: los visitantes siguen viendo el orden publicado.
        $before = PlatformSettings::get(self::DRAFT) ?? PlatformSettings::get(self::KEY);
        if ($before === $after) {
            return response()->json(['blocks' => $after]);
        }

        PlatformSettings::set(self::DRAFT, $after);
        PlatformAuditLogger::log(
            $request->user()->id,
            'platform.settings_updated',
            'PlatformSettings',
            null,
            $before,
            $after,
            ['setting' => self::DRAFT],
            PlatformDashboardController::CONNECTION,
        );

        return response()->json(['blocks' => $after]);
    }
}
