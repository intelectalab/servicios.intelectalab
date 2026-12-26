<?php

namespace App\Modules\Subscription\Support;

use App\Mail\PlatformErrorMail;
use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use App\Services\TenantSite;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;

/**
 * Errores del sistema (consola → Plataforma): guarda las fallas de la API (respuestas 500), de las
 * pantallas y de las tareas automáticas, y avisa por correo si la plataforma lo configuró.
 *
 * - La misma falla (origen + ruta + mensaje sin números) es una sola fila que suma veces.
 * - Una falla resuelta que vuelve se reabre; una ignorada sigue ignorada y no avisa.
 * - No se guardan datos de las empresas: ni lo enviado, ni los valores de las consultas, ni correos,
 *   documentos o claves que aparezcan en el mensaje.
 * - Registrar nunca lanza otra excepción: la respuesta al usuario no depende de esto.
 */
class PlatformErrors
{
    public const SETTINGS_KEY = 'errors';

    public const DEFAULT_COOLDOWN = 60;

    /** El aviso de las pantallas es público: errores distintos que se aceptan por hora. */
    private const WEB_NEW_PER_HOUR = 100;

    /** Correos de aviso por hora, sumando todas las fallas. */
    private const MAILS_PER_HOUR = 20;

    private const CONNECTION = PlatformDashboardController::CONNECTION;

    /** Una petición de la API que terminó en error interno. */
    public static function fromRequest(\Throwable $e, Request $request, int $status): void
    {
        if (! config('app.platform_errors')) {
            return;
        }
        self::record([
            'source' => 'API',
            'message' => self::describe($e),
            'exception_class' => get_class($e),
            'route' => $request->method().' /'.ltrim($request->route()?->uri() ?? $request->path(), '/'),
            'host' => $request->getHost(),
            'tenant_id' => $request->attributes->get('tenant_id'),
            'slug' => TenantSite::slugOf($request),
            'http_status' => $status,
            'user_agent' => $request->userAgent(),
            'stack' => self::trace($e),
        ]);
    }

    /** Una tarea programada, un trabajo en cola o un comando que falló. */
    public static function fromConsole(\Throwable $e): void
    {
        // Un comando mal escrito o una consulta a mano en la terminal no son fallas del sistema.
        if (! config('app.platform_errors') || ! app()->runningInConsole() || app()->runningUnitTests() || $e instanceof ConsoleException || ($_SERVER['argv'][1] ?? '') === 'tinker') {
            return;
        }
        self::record([
            'source' => 'TASK',
            'message' => self::describe($e),
            'exception_class' => get_class($e),
            'route' => (string) ($_SERVER['argv'][1] ?? 'tarea'),
            'stack' => self::trace($e),
        ]);
    }

    /** @return string|null El identificador de la falla, o null si no se pudo (o no se debía) guardar. */
    public static function record(array $data): ?string
    {
        try {
            return self::store($data);
        } catch (\Throwable $inner) {
            Log::warning('No se pudo guardar un error del sistema: '.$inner->getMessage());

            return null;
        }
    }

    private static function store(array $data): ?string
    {
        $db = DB::connection(self::CONNECTION);
        $source = $data['source'];
        $message = self::clean((string) $data['message'], 500) ?: 'Error sin mensaje';
        $route = self::cleanRoute((string) ($data['route'] ?? '/'));
        $fingerprint = hash('sha256', $source.'|'.$route.'|'.self::normalize($message));

        $known = $db->table('platform_errors')->where('fingerprint', $fingerprint)->first(['id', 'status']);
        if (! $known && $source === 'WEB' && ! RateLimiter::attempt('platform-errors:web-new', self::WEB_NEW_PER_HOUR, fn () => true, 3600)) {
            return null;
        }

        $id = $data['tenant_id'] ?? null;
        $id = is_string($id) && Str::isUuid($id) ? $id : null;
        $slug = $data['slug'] ?? null;
        $tenant = $id || $slug ? $db->selectOne('SELECT * FROM platform_error_tenant(?::uuid, ?)', [$id, $slug]) : null;

        // Atómico: dos peticiones con la misma falla a la vez suman en la misma fila.
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO platform_errors AS e
                (fingerprint, source, message, exception_class, route, host, target_tenant_id, tenant_name, http_status, user_agent, stack, version)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (fingerprint) DO UPDATE SET
                message = EXCLUDED.message,
                exception_class = COALESCE(EXCLUDED.exception_class, e.exception_class),
                host = COALESCE(EXCLUDED.host, e.host),
                target_tenant_id = COALESCE(EXCLUDED.target_tenant_id, e.target_tenant_id),
                tenant_name = COALESCE(EXCLUDED.tenant_name, e.tenant_name),
                http_status = COALESCE(EXCLUDED.http_status, e.http_status),
                user_agent = COALESCE(EXCLUDED.user_agent, e.user_agent),
                stack = COALESCE(EXCLUDED.stack, e.stack),
                version = COALESCE(EXCLUDED.version, e.version),
                occurrences = e.occurrences + 1,
                last_seen_at = now(),
                status = CASE WHEN e.status = 'RESOLVED' THEN 'OPEN' ELSE e.status END,
                resolved_at = CASE WHEN e.status = 'RESOLVED' THEN NULL ELSE e.resolved_at END,
                resolved_by_name = CASE WHEN e.status = 'RESOLVED' THEN NULL ELSE e.resolved_by_name END
            RETURNING *
        SQL, [
            $fingerprint, $source, $message, isset($data['exception_class']) ? mb_substr((string) $data['exception_class'], 0, 160) : null,
            $route, isset($data['host']) ? mb_substr((string) $data['host'], 0, 160) : null,
            $tenant?->id, $tenant ? mb_substr($tenant->name, 0, 200) : null, $data['http_status'] ?? null,
            isset($data['user_agent']) ? self::clean((string) $data['user_agent'], 300) : null,
            isset($data['stack']) ? self::clean((string) $data['stack'], 8000, true) : null, self::version(),
        ]);

        self::notify($row, $known?->status === 'RESOLVED');

        return $row->id;
    }

    /** @return array{emails: list<string>, cooldown_minutes: int} */
    public static function settings(): array
    {
        $saved = PlatformSettings::get(self::SETTINGS_KEY) ?? [];

        return [
            'emails' => array_values(array_filter((array) ($saved['emails'] ?? []), 'is_string')),
            'cooldown_minutes' => (int) ($saved['cooldown_minutes'] ?? self::DEFAULT_COOLDOWN),
        ];
    }

    /** Borra lo antiguo: cerradas hace 90 días, o abiertas que no se repiten desde hace 180. */
    public static function prune(): int
    {
        return DB::connection(self::CONNECTION)->table('platform_errors')
            ->where(fn ($q) => $q->where('status', '<>', 'OPEN')->where('last_seen_at', '<', now()->subDays(90)))
            ->orWhere('last_seen_at', '<', now()->subDays(180))
            ->delete();
    }

    private static function notify(object $row, bool $reopened): void
    {
        $settings = self::settings();
        if ($row->status !== 'OPEN' || $settings['emails'] === []) {
            return;
        }
        $limit = now()->subMinutes($settings['cooldown_minutes']);
        if (! $reopened && $row->last_notified_at !== null && Carbon::parse($row->last_notified_at)->gt($limit)) {
            return;
        }
        if (! RateLimiter::attempt('platform-errors:mails', self::MAILS_PER_HOUR, fn () => true, 3600)) {
            return;
        }
        // Solo avisa quien logra poner el sello: dos fallas a la vez no mandan dos correos.
        $claimed = DB::connection(self::CONNECTION)->table('platform_errors')->where('id', $row->id)
            ->where(fn ($q) => $row->last_notified_at === null ? $q->whereNull('last_notified_at') : $q->where('last_notified_at', $row->last_notified_at))
            ->update(['last_notified_at' => now()]);
        if ($claimed === 0) {
            return;
        }

        $send = function () use ($row, $settings, $reopened) {
            foreach ($settings['emails'] as $email) {
                try {
                    Mail::to($email)->send(PlatformErrorMail::for($row, $reopened));
                } catch (\Throwable $e) {
                    Log::warning('No salió el aviso de un error del sistema: '.$e->getMessage());
                }
            }
        };
        // En la web se envía después de responder, para que quien tuvo la falla no espere al correo.
        app()->runningInConsole() ? $send() : app()->terminating($send);
    }

    /** El mensaje sin los valores de la consulta: Laravel los pega al texto y son datos de una empresa. */
    private static function describe(\Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $text = (string) $e->getPrevious()?->getMessage();

            return trim((string) preg_replace('/\s*(DETAIL|CONTEXT|LINE \d+):.*$/s', '', $text)) ?: 'Error de la base de datos '.$e->getCode();
        }

        return $e->getMessage() !== '' ? $e->getMessage() : class_basename($e);
    }

    /** Dónde falló, sin los argumentos de cada función y con rutas cortas. */
    private static function trace(\Throwable $e): string
    {
        $lines = [$e->getFile().':'.$e->getLine()];
        foreach (array_slice($e->getTrace(), 0, 40) as $frame) {
            $lines[] = ($frame['file'] ?? '[interno]').':'.($frame['line'] ?? '').'  '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
        }

        return str_replace(base_path().DIRECTORY_SEPARATOR, '', implode("\n", $lines));
    }

    private static function clean(string $text, int $max, bool $multiline = false): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace([
            '/\b(Bearer\s+)\S+/i',
            '/\b\d+\|[A-Za-z0-9]{30,}\b/',
            '/\beyJ[\w-]+\.[\w-]+(\.[\w-]+)?/',
            '/((?:password|contraseña|token|secret|api[_-]?key|clave)["\']?\s*[:=]\s*)["\']?[^\s"\',;&]+/iu',
            '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u',
            '/(https?:\/\/[^\s?#"\')]+)[?#][^\s"\')]*/i',
            '/(?<![\w-])\d{8,}(?![\w-])/',
        ], ['$1[clave]', '[clave]', '[clave]', '$1[clave]', '[correo]', '$1', '[número]'], $text);
        $text = (string) preg_replace($multiline ? '/[^\P{C}\n]/u' : '/[\p{C}\s]+/u', $multiline ? '' : ' ', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /** Sin parámetros, y con los identificadores agrupados: /quotations/123 y /quotations/456 son la misma pantalla. */
    private static function cleanRoute(string $route): string
    {
        $route = (string) preg_replace('/[?#].*$/s', '', $route);
        $route = (string) preg_replace(['/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '#/\d+(?=/|$)#'], ['{id}', '/{id}'], $route);

        return self::clean($route, 300) ?: '/';
    }

    private static function normalize(string $message): string
    {
        $message = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '#', $message);

        return mb_strtolower((string) preg_replace('/\d+/', '#', $message));
    }

    /** Versión desplegada (los primeros caracteres del commit), para saber si la falla es de antes de un arreglo. */
    private static function version(): ?string
    {
        return cache()->remember('platform-errors:version', 300, function () {
            $git = base_path('../../.git');
            $head = is_file($git.'/HEAD') ? trim((string) @file_get_contents($git.'/HEAD')) : '';
            if (str_starts_with($head, 'ref: ')) {
                $head = trim((string) @file_get_contents($git.'/'.substr($head, 5)));
            }

            return preg_match('/^[0-9a-f]{40}$/', $head) ? substr($head, 0, 7) : '';
        }) ?: null;
    }
}
