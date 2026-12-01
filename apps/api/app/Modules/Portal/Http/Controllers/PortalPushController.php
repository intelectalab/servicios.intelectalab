<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portal\Support\PortalPush;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Activar y desactivar los avisos en el celular de la persona del portal. */
class PortalPushController extends Controller
{
    /** Clave pública VAPID (null si la plataforma no configuró los avisos) y si este celular está suscrito. */
    public function show(Request $request)
    {
        $endpoint = (string) $request->query('endpoint', '');

        return response()->json([
            'public_key' => PortalPush::configured() ? config('services.webpush.public_key') : null,
            'subscribed' => $endpoint !== '' && DB::table('portal_push_subscriptions')
                ->where('portal_user_id', $request->attributes->get('portal_user')->id)->where('endpoint', $endpoint)->exists(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless(PortalPush::configured(), 409, 'Los avisos al celular no están disponibles.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', 'starts_with:https://'],
            'keys.p256dh' => ['required', 'string', 'min:40', 'max:200'],
            'keys.auth' => ['required', 'string', 'min:10', 'max:100'],
        ]);
        $portalUser = $request->attributes->get('portal_user');
        $tenantId = $request->attributes->get('tenant_id');

        // El mismo celular solo queda con la cuenta que lo activó por última vez.
        DB::table('portal_push_subscriptions')->updateOrInsert(
            ['tenant_id' => $tenantId, 'endpoint' => $data['endpoint']],
            [
                'portal_user_id' => $portalUser->id, 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'],
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => now(),
            ],
        );
        AuditLogger::log(
            tenantId: $tenantId, userId: $request->user()->id, action: 'portal.push.enable', entityType: 'PortalUser', entityId: $portalUser->id,
            metadata: ['note' => 'Activó los avisos en un celular o navegador'],
        );

        return response()->json(['subscribed' => true], 201);
    }

    public function destroy(Request $request)
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        $portalUser = $request->attributes->get('portal_user');
        $deleted = DB::table('portal_push_subscriptions')->where('portal_user_id', $portalUser->id)->where('endpoint', $data['endpoint'])->delete();
        if ($deleted) {
            AuditLogger::log(
                tenantId: $request->attributes->get('tenant_id'), userId: $request->user()->id, action: 'portal.push.disable',
                entityType: 'PortalUser', entityId: $portalUser->id, metadata: ['note' => 'Desactivó los avisos en un celular o navegador'],
            );
        }

        return response()->json(['subscribed' => false]);
    }
}
