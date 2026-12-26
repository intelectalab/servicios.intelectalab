<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Dirección propia de cada empresa: {nombre-corto}.{dominio de TENANT_URL}. Sin TENANT_URL no hay
 * subdominios y todo vive en la dirección general (FRONTEND_URL).
 *
 * El subdominio es el nombre corto del ingreso (tenants.login_slug). Se usa solo cuando ya abre con
 * su certificado: infrastructure/deploy/subdominios.sh lo publica y lo anota en
 * tenants.subdomain_ready. Mientras no coincidan, la empresa entra por la dirección general.
 */
class TenantSite
{
    /** Nombres que no son de una empresa aunque estén bajo el dominio. */
    private const GENERAL = ['www', 'app'];

    public static function enabled(): bool
    {
        return self::root() !== null;
    }

    /** Dominio del que cuelgan los subdominios, sin puerto. */
    public static function root(): ?string
    {
        $host = parse_url((string) config('app.tenant_url'), PHP_URL_HOST);

        return $host ? strtolower($host) : null;
    }

    /** Dirección de un nombre corto, esté lista o no. */
    public static function address(string $slug): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        $parts = parse_url((string) config('app.tenant_url'));

        return ($parts['scheme'] ?? 'https').'://'.$slug.'.'.self::root().(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** La dirección propia si ya abre; null si no hay o todavía se está preparando. */
    public static function ready(?string $slug, ?string $readySlug): ?string
    {
        if (! $slug || ! self::enabled()) {
            return null;
        }

        return config('app.tenant_url_ready') || strcasecmp($slug, (string) $readySlug) === 0 ? self::address($slug) : null;
    }

    public static function url(string $tenantId): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        $row = DB::table('tenants')->where('id', $tenantId)->first(['login_slug', 'subdomain_ready']);

        return self::ready($row?->login_slug, $row?->subdomain_ready);
    }

    /** Base de los enlaces de una empresa (correos, avisos): la suya si ya abre; si no, la general. */
    public static function base(string $tenantId): string
    {
        return self::url($tenantId) ?? self::general();
    }

    public static function general(): string
    {
        return rtrim((string) config('app.frontend_url'), '/');
    }

    /** Página de ingreso con la marca de la empresa. */
    public static function loginUrl(string $tenantId, ?string $slug): string
    {
        $own = self::url($tenantId);

        return $own ? $own.'/ingresar' : self::general().($slug ? '/e/'.$slug : '/login');
    }

    /** Lo que muestran Marca y la consola: null si este servidor no da subdominios. */
    public static function summary(?string $slug, ?string $readySlug): ?array
    {
        return $slug && self::enabled()
            ? ['root' => (string) preg_replace('#^https?://#', '', (string) config('app.tenant_url')), 'url' => self::address($slug), 'ready' => self::ready($slug, $readySlug) !== null]
            : null;
    }

    /** Nombre corto por el que se está entrando; null en la dirección general. */
    public static function slugOf(Request $request): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        $slug = self::label($request->getHost());
        // En la PC y en las pruebas la web pasa /api a la API y la dirección real llega aparte. En el
        // servidor nginx entrega siempre la real, así que ahí no se mira lo que mande el navegador.
        if ($slug === null && ! app()->environment('production')) {
            $slug = self::label((string) $request->headers->get('X-Forwarded-Host'));
        }

        return $slug;
    }

    /** ¿Esta petición puede usar la cuenta de esa empresa? En la dirección general, sí. */
    public static function allows(Request $request, ?string $tenantId): bool
    {
        $slug = self::slugOf($request);
        if ($slug === null) {
            return true;
        }

        // Tras un cambio de nombre, el subdominio anterior sirve hasta que el nuevo esté publicado.
        return $tenantId !== null && DB::table('tenants')->where('id', $tenantId)
            ->where(fn ($query) => $query->where('login_slug', $slug)->orWhere('subdomain_ready', $slug))->exists();
    }

    private static function label(string $host): ?string
    {
        $host = strtolower((string) preg_replace('/:\d+$/', '', trim(explode(',', $host)[0])));
        $suffix = '.'.self::root();
        if (! str_ends_with($host, $suffix)) {
            return null;
        }
        $label = substr($host, 0, -strlen($suffix));

        return $label === '' || in_array($label, self::GENERAL, true) ? null : $label;
    }
}
