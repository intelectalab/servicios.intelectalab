<?php

namespace App\Console\Commands;

use App\Services\LoginSlug;
use App\Services\TenantSite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lo usa infrastructure/deploy/subdominios.sh. Sin opciones lista, una por línea, las direcciones
 * que deben abrir: el nombre corto de cada empresa y, si lo cambió, el anterior hasta que el nuevo
 * esté listo. Con --listo anota que esa dirección ya abre con su certificado.
 */
class TenantSubdomains extends Command
{
    protected $signature = 'tenants:subdominios {--listo= : Dirección que ya abre} {--pendientes : Solo las que faltan activar}';

    protected $description = 'Subdominios de las empresas: listar y activar';

    public function handle(): int
    {
        if (! TenantSite::enabled()) {
            return self::SUCCESS;
        }

        if ($host = $this->option('listo')) {
            $slug = strtolower((string) preg_replace('/\.'.preg_quote((string) TenantSite::root(), '/').'$/i', '', (string) $host));
            $tenantId = DB::table('tenants')->where('login_slug', $slug)->where('status', '<>', 'CLOSED')
                ->where(fn ($q) => $q->whereNull('subdomain_ready')->orWhereColumn('subdomain_ready', '<>', 'login_slug'))
                ->value('id');
            // La base solo deja cambiar los datos de una empresa trabajando en su nombre (guard_tenant_tables).
            $changed = $tenantId && DB::transaction(function () use ($tenantId, $slug) {
                DB::statement("SELECT set_config('app.tenant_id', ?, true)", [(string) $tenantId]);

                return DB::table('tenants')->where('id', $tenantId)->where('login_slug', $slug)
                    ->update(['subdomain_ready' => $slug, 'updated_at' => now()]);
            });
            LoginSlug::forget($slug);
            $this->line($changed ? "{$host} activo" : "{$host} no estaba pendiente");

            return self::SUCCESS;
        }

        $rows = DB::table('tenants')->where('status', '<>', 'CLOSED')->whereNotNull('login_slug')->get(['login_slug', 'subdomain_ready']);
        $pending = $rows->filter(fn ($r) => strcasecmp((string) $r->login_slug, (string) $r->subdomain_ready) !== 0);
        $slugs = $this->option('pendientes') ? $pending->pluck('login_slug')
            : $rows->pluck('login_slug')->merge($pending->pluck('subdomain_ready')->filter());
        $slugs->unique()->sort()->each(fn ($slug) => $this->line(strtolower((string) $slug).'.'.TenantSite::root()));

        return self::SUCCESS;
    }
}
