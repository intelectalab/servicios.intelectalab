<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.context' => \App\Http\Middleware\SetTenantContext::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'module' => \App\Http\Middleware\CheckModuleEnabled::class,
            'portal.user' => \App\Http\Middleware\EnsurePortalUser::class,
            'portal.section' => \App\Http\Middleware\EnsurePortalSection::class,
            'super.admin' => \App\Http\Middleware\EnsureIsSuperAdmin::class,
            'idempotency' => \App\Http\Middleware\Idempotency::class,
            'record.version' => \App\Http\Middleware\CheckRecordVersion::class,
            'list.export' => \App\Http\Middleware\ListExport::class,
            'subscription.writable' => \App\Http\Middleware\EnsureSubscriptionWritable::class,
        ]);
        // La sesión de la web llega en la cookie HttpOnly: se pasa al encabezado antes que todo lo demás.
        $middleware->api(prepend: [\App\Http\Middleware\TokenFromCookie::class]);
        // Esta API no tiene página de login propia (la web vive aparte): sin sesión no se redirige a
        // ninguna parte. Sin esto, una petición sin "Accept: application/json" buscaba la ruta "login"
        // y respondía 500 en vez de 401.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Consola → Errores del sistema. En la API cuenta la respuesta final: lo que abajo se convierte en
        // un 404, 409 o 422 es una regla que se explicó al usuario, no una falla.
        $exceptions->respond(function ($response, \Throwable $e, \Illuminate\Http\Request $request) {
            if ($response->getStatusCode() >= 500 && $response->getStatusCode() !== 503 && $request->is('api/*')) {
                \App\Modules\Subscription\Support\PlatformErrors::fromRequest($e, $request, $response->getStatusCode());
            }

            return $response;
        });
        $exceptions->report(function (\Throwable $e): void {
            \App\Modules\Subscription\Support\PlatformErrors::fromConsole($e);
        });

        // Todo lo de /api responde en JSON, aunque el cliente no mande "Accept: application/json".
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request) => $request->is('api/*') || $request->expectsJson());

        // Un identificador que no tiene forma de UUID no existe: se responde "no encontrado"
        // en vez de dejar que el error de la base llegue como fallo interno.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($e->getCode() === '22P02' && $request->is('api/*')) {
                return response()->json(['message' => 'No encontrado.', 'code' => 'NOT_FOUND'], 404);
            }
        });

        // Modo supervisor: una consulta que por dentro intentó guardar algo (la base está en solo lectura).
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($e->getCode() === '25006' && $request->is('api/*') && \App\Services\Supervision::active($request)) {
                return response()->json([
                    'message' => 'Modo supervisor: solo puedes ver. Esta parte necesita guardar algo y no se abrió.',
                    'code' => \App\Services\Supervision::READ_ONLY_CODE,
                ], 403);
            }
        });

        // Alta que el plan ya no permite (la base cuenta y bloquea): 422 con el límite y cómo subirlo.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') && ($limit = \App\Modules\Subscription\Support\PlanLimits::fromDatabaseError($e->getMessage()))) {
                return response()->json([
                    'message' => \App\Modules\Subscription\Support\PlanLimits::message($limit[0], $limit[1]),
                    'code' => 'PLAN_LIMIT_REACHED',
                    'limit' => ['key' => $limit[0], 'value' => $limit[1]],
                ], 422);
            }
        });

        // Dos ausencias aprobadas del mismo trabajador que se cruzan (la base lo impide).
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') && str_contains($e->getMessage(), 'HR_LEAVE_OVERLAP')) {
                return response()->json([
                    'message' => 'Esta persona ya tiene una ausencia aprobada en esas fechas.',
                    'code' => 'HR_LEAVE_OVERLAP',
                    'errors' => ['date_from' => ['Esta persona ya tiene una ausencia aprobada en esas fechas.']],
                ], 422);
            }
        });

        // Inventario (RN-INV-01): una salida mayor al disponible. La base la rechaza aunque dos
        // personas descuenten a la vez; el mensaje dice cuánto queda.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') && preg_match('/INSUFFICIENT_STOCK: ([^\n]+?)(\s*\(SQL|\s*CONTEXT|$)/', $e->getMessage(), $m)) {
                $message = 'Stock insuficiente: '.trim($m[1]);

                return response()->json(['message' => $message, 'code' => 'INSUFFICIENT_STOCK', 'errors' => ['quantity' => [$message]]], 422);
            }
        });

        // Dos peticiones a la vez sobre lo mismo (p. ej. convertir dos veces una cotización):
        // la base deja pasar solo una; la otra recibe un aviso claro, no un fallo interno.
        $exceptions->render(function (\Illuminate\Database\UniqueConstraintViolationException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Esta operación ya se había registrado. Actualiza la página.',
                    'code' => 'DUPLICATE_RESOURCE',
                ], 409);
            }
        });
    })->create();
