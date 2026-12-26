<?php

namespace App\Services\Assistant;

use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use App\Modules\Subscription\Support\DemoRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las consultas del asistente en la consola de la plataforma. Leen con el usuario de base de la
 * consola (funciones platform_*), que solo ve datos de control: nunca los datos de una empresa.
 */
final class PlatformIntents
{
    private ?array $dashboard = null;

    /** @return AssistantIntent[] */
    public function all(): array
    {
        return [
            new AssistantIntent('platform_pending', 'Pendientes de la plataforma', ['pendiente', 'pendientes', 'por hacer', 'requiere atencion', 'resumen', 'novedades'],
                ['¿Qué hay pendiente?'], null, fn () => $this->pending(), href: '/superadmin/dashboard'),
            new AssistantIntent('platform_trials', 'Pruebas gratuitas por vencer', ['pruebas', 'prueba gratuita', 'trial', 'trials', 'en prueba', 'pruebas por vencer', 'pruebas vencidas'],
                ['¿Qué pruebas gratuitas vencen?'], null, fn () => $this->trials(), href: '/superadmin/subscriptions'),
            new AssistantIntent('platform_renewals', 'Suscripciones por vencer', ['suscripciones', 'suscripcion', 'por vencer', 'vencen', 'renovar', 'renovaciones', 'vencidas'],
                ['¿Qué suscripciones vencen este mes?'], null, fn () => $this->renewals(), href: '/superadmin/subscriptions'),
            new AssistantIntent('platform_revenue', 'Ingresos recurrentes', ['ingresos', 'ingreso', 'ingreso mensual', 'mrr', 'cuanto ganamos', 'facturacion', 'ventas', 'por plan', 'planes'],
                ['¿Cuánto es el ingreso mensual?'], null, fn () => $this->revenue(), href: '/superadmin/plans'),
            new AssistantIntent('platform_signups', 'Empresas nuevas', ['empresas nuevas', 'nuevas empresas', 'altas', 'registros', 'cuantas empresas', 'empresas'],
                ['¿Cuántas empresas nuevas hay este mes?'], null, fn () => $this->signups(), href: '/superadmin/tenants'),
            new AssistantIntent('platform_health', 'Salud de la plataforma', ['salud', 'errores', 'fallos', 'colas', 'cola', 'trabajos fallidos', 'cuarentena', 'estado del sistema', 'servidor', 'como esta la plataforma', 'plataforma', 'sistema'],
                ['¿Cómo está la plataforma?'], null, fn () => $this->health(), href: '/superadmin/maintenance'),
            new AssistantIntent('platform_demos', 'Solicitudes de demo', ['demo', 'demos', 'solicitudes de demo', 'interesados', 'prospectos'],
                ['¿Hay solicitudes de demo nuevas?'], null, fn () => $this->demos(), href: '/superadmin/demos'),
            new AssistantIntent('platform_complaints', 'Reclamos por responder', ['reclamos', 'reclamo', 'quejas', 'libro de reclamaciones', 'reclamaciones'],
                ['¿Hay reclamos por responder?'], null, fn () => $this->complaints(), href: '/superadmin/reclamaciones'),
            new AssistantIntent('platform_backups', 'Copias de las empresas', ['copias', 'copia', 'respaldos', 'respaldo', 'backups', 'copias fallidas'],
                ['¿Falló alguna copia de las empresas?'], null, fn () => $this->backups(), href: '/superadmin/maintenance'),
            new AssistantIntent('platform_tenant', 'Datos de una empresa', ['datos de', 'empresa', 'busca', 'buscar', 'ruc', 'como esta la empresa', 'quien es'],
                ['Datos de la empresa Servicios Andinos'], null, fn (array $p) => $this->tenant($p['name']), needs: 'name', href: '/superadmin/tenants'),
        ];
    }

    // ------------------------------------------------------------------ Respuestas

    private function pending(): array
    {
        $d = $this->dashboard();
        $items = [];
        $soon = collect($d['trials'] ?? [])->where('days_left', '>=', 0)->count();
        $expired = (int) ($d['subscriptions']['paid_expired'] ?? 0);
        $demos = $this->db()->table('demo_requests')->where('status', 'NEW')->count();
        $complaints = $this->db()->table('complaint_sheets')->where('status', 'PENDING')->count();
        $failed = collect(DB::connection(PlatformDashboardController::CONNECTION)->select('SELECT * FROM platform_tenant_backups(50)'))
            ->where('status', 'FAILED')->where('created_at', '>=', now()->subDays(7)->toIso8601String())->count();
        $health = $d['health'] ?? [];

        foreach ([
            [$complaints, 'reclamos por responder (plazo legal)', 'danger', '/superadmin/reclamaciones'],
            [$expired, 'suscripciones pagadas vencidas', 'danger', '/superadmin/subscriptions'],
            [$soon, 'pruebas gratuitas por vencer', 'warning', '/superadmin/subscriptions'],
            [$demos, 'solicitudes de demo nuevas', 'info', '/superadmin/demos'],
            [$failed, 'copias de empresas fallidas (7 días)', 'danger', '/superadmin/maintenance'],
            [(int) ($health['failed_last_24h'] ?? 0), 'trabajos fallidos en 24 h', 'danger', '/superadmin/maintenance'],
            [$this->openErrors(), 'errores del sistema abiertos', 'danger', '/superadmin/errores'],
            [(int) ($health['files_quarantined'] ?? 0), 'archivos en cuarentena', 'warning', null],
        ] as [$n, $text, $tone, $href]) {
            if ($n > 0) {
                $items[] = TenantIntents::item("{$n} {$text}", null, null, $tone, $href);
            }
        }

        return TenantIntents::card('Pendientes de la plataforma', $items ? null : 'No hay pendientes en la plataforma.', $items, '/superadmin/dashboard', 'Ir al panel');
    }

    private function trials(): array
    {
        $trials = collect($this->dashboard()['trials'] ?? [])->sortBy('days_left')->values();
        $soon = $trials->where('days_left', '>=', 0);

        return TenantIntents::card('Pruebas gratuitas', $trials->isEmpty() ? 'No hay empresas en prueba.'
            : TenantIntents::count($soon->count(), 'prueba vence pronto', 'pruebas vencen pronto').' y '.TenantIntents::count($trials->count() - $soon->count(), 'ya venció', 'ya vencieron').'.',
            $trials->take(TenantIntents::LIMIT)->map(fn ($t) => TenantIntents::item($t['name'], "{$t['code']} · {$t['plan']}",
                $t['days_left'] >= 0 ? 'vence en '.TenantIntents::count((int) $t['days_left'], 'día', 'días') : 'venció hace '.TenantIntents::count((int) abs($t['days_left']), 'día', 'días'),
                $t['days_left'] < 0 ? 'danger' : 'warning', "/superadmin/tenants/{$t['tenant_id']}"))->all(),
            '/superadmin/subscriptions', 'Ver suscripciones');
    }

    private function renewals(): array
    {
        $limit = now()->addDays(30);
        $rows = collect($this->tenants())->filter(fn ($t) => ! empty($t['subscription']['ends_at']) && empty($t['subscription']['trial'])
            && Carbon::parse($t['subscription']['ends_at'])->lte($limit))->sortBy(fn ($t) => $t['subscription']['ends_at'])->values();

        return TenantIntents::card('Suscripciones pagadas por vencer (30 días) o vencidas', $rows->isEmpty() ? 'Ninguna suscripción pagada vence en los próximos 30 días.'
            : TenantIntents::count($rows->count(), 'suscripción', 'suscripciones').'.',
            $rows->take(TenantIntents::LIMIT)->map(function ($t) {
                $ends = Carbon::parse($t['subscription']['ends_at']);
                $past = $ends->isPast();

                return TenantIntents::item($t['name'], "{$t['code']} · ".($t['subscription']['plan'] ?? '—'), ($past ? 'venció el ' : 'vence el ').$ends->setTimezone('America/Lima')->format('d/m/Y'),
                    $past ? 'danger' : 'warning', "/superadmin/tenants/{$t['id']}");
            })->all(), '/superadmin/subscriptions', 'Ver suscripciones');
    }

    private function revenue(): array
    {
        $d = $this->dashboard();
        $items = collect($d['revenue'] ?? [])->map(fn ($r) => TenantIntents::item('Ingreso mensual recurrente', null, TenantIntents::money((float) $r['mrr'], $r['currency']), 'info'))->all();
        foreach (collect($d['plans'] ?? [])->where('tenants', '>', 0)->sortByDesc('mrr')->take(6) as $plan) {
            $items[] = TenantIntents::item($plan['name'], TenantIntents::count((int) $plan['tenants'], 'empresa', 'empresas').' · '.TenantIntents::count((int) $plan['paid'], 'pagada', 'pagadas'),
                TenantIntents::money((float) $plan['mrr'], $plan['currency']));
        }

        return TenantIntents::card('Ingresos recurrentes', 'Suscripciones pagadas vigentes, llevadas a un mes.', $items, '/superadmin/plans', 'Ver planes');
    }

    private function signups(): array
    {
        $t = $this->dashboard()['tenants'] ?? [];

        return TenantIntents::card('Empresas', null, [
            TenantIntents::item('Nuevas este mes', null, (string) ($t['new_this_month'] ?? 0), 'info'),
            TenantIntents::item('Nuevas el mes pasado', null, (string) ($t['new_last_month'] ?? 0)),
            TenantIntents::item('Total', null, (string) ($t['total'] ?? 0)),
            ...(($t['without_subscription'] ?? 0) > 0 ? [TenantIntents::item('Sin suscripción', null, (string) $t['without_subscription'], 'warning')] : []),
        ], '/superadmin/tenants', 'Ver empresas');
    }

    private function health(): array
    {
        $h = $this->dashboard()['health'] ?? [];
        $row = fn (string $key, string $label, string $tone) => TenantIntents::item($label, null, (string) ($h[$key] ?? 0), ($h[$key] ?? 0) > 0 ? $tone : 'success');
        $errors = $this->openErrors();
        $bad = $errors + ($h['failed_last_24h'] ?? 0) + ($h['dead_letters'] ?? 0) + ($h['outbox_failed'] ?? 0);

        return TenantIntents::card('Salud de la plataforma', $bad ? 'Hay fallos que revisar.' : 'Sin fallos en el sistema, las colas ni las integraciones.', [
            TenantIntents::item('Errores del sistema abiertos', null, (string) $errors, $errors > 0 ? 'danger' : 'success', '/superadmin/errores'),
            $row('failed_last_24h', 'Trabajos fallidos (24 h)', 'danger'),
            $row('jobs_pending', 'Trabajos en cola', 'info'),
            $row('outbox_failed', 'Eventos salientes fallidos', 'danger'),
            $row('dead_letters', 'Eventos sin entregar (DLQ)', 'danger'),
            $row('files_quarantined', 'Archivos en cuarentena', 'warning'),
        ], '/superadmin/maintenance', 'Ver mantenimiento');
    }

    private function openErrors(): int
    {
        return $this->db()->table('platform_errors')->where('status', 'OPEN')->count();
    }

    private function demos(): array
    {
        $rows = $this->db()->table('demo_requests')->whereIn('status', ['NEW', 'CONTACTED', 'SCHEDULED'])
            ->orderByRaw("CASE status WHEN 'NEW' THEN 0 WHEN 'SCHEDULED' THEN 1 ELSE 2 END")->orderByDesc('created_at')->limit(TenantIntents::LIMIT)
            ->get(['company', 'contact_name', 'status', 'modality', 'preferred_date', 'scheduled_at', 'created_at']);
        $new = $this->db()->table('demo_requests')->where('status', 'NEW')->count();

        return TenantIntents::card('Solicitudes de demo', $rows->isEmpty() ? 'No hay solicitudes de demo abiertas.' : TenantIntents::count($new, 'solicitud nueva', 'solicitudes nuevas').' sin contactar.',
            $rows->map(fn ($r) => TenantIntents::item($r->company ?: $r->contact_name, trim(($r->company ? "{$r->contact_name} · " : '').(DemoRequests::MODALITIES[$r->modality] ?? $r->modality)
                .($r->scheduled_at ? ' · '.Carbon::parse($r->scheduled_at)->setTimezone('America/Lima')->format('d/m/Y H:i') : ($r->preferred_date ? ' · prefiere el '.TenantIntents::date($r->preferred_date) : ''))),
                DemoRequests::STATUSES[$r->status] ?? $r->status, $r->status === 'NEW' ? 'info' : null, '/superadmin/demos'))->all(),
            '/superadmin/demos', 'Ver solicitudes');
    }

    private function complaints(): array
    {
        $rows = $this->db()->table('complaint_sheets')->where('status', 'PENDING')->orderBy('due_date')->limit(TenantIntents::LIMIT)
            ->get(['code', 'kind', 'consumer_name', 'due_date']);
        $today = now('America/Lima')->toDateString();

        return TenantIntents::card('Reclamos por responder', $rows->isEmpty() ? 'No hay reclamos por responder.' : 'El plazo legal para responder es de 15 días hábiles.',
            $rows->map(fn ($r) => TenantIntents::item($r->code, ($r->kind === 'QUEJA' ? 'Queja' : 'Reclamo').' · '.$r->consumer_name,
                ($r->due_date < $today ? 'venció el ' : 'vence el ').TenantIntents::date($r->due_date), $r->due_date < $today ? 'danger' : 'warning', '/superadmin/reclamaciones'))->all(),
            '/superadmin/reclamaciones', 'Ver el libro');
    }

    private function backups(): array
    {
        $rows = collect(DB::connection(PlatformDashboardController::CONNECTION)->select('SELECT * FROM platform_tenant_backups(50)'))
            ->where('created_at', '>=', now()->subDays(7)->toIso8601String());
        $failed = $rows->where('status', 'FAILED');
        $states = ['QUEUED' => 'En cola', 'RUNNING' => 'Generando', 'READY' => 'Lista', 'FAILED' => 'Fallida', 'EXPIRED' => 'Vencida'];

        return TenantIntents::card('Copias de las empresas (7 días)', $rows->isEmpty() ? 'Ninguna empresa pidió copias en los últimos 7 días.'
            : TenantIntents::count($rows->count(), 'copia', 'copias').', '.TenantIntents::count($failed->count(), 'fallida', 'fallidas').'.',
            $rows->sortBy(fn ($r) => $r->status === 'FAILED' ? 0 : 1)->take(TenantIntents::LIMIT)->map(fn ($r) => TenantIntents::item($r->tenant_name,
                ($r->requested_by_name ?: '—').' · '.Carbon::parse($r->created_at)->setTimezone('America/Lima')->format('d/m/Y H:i'),
                $states[$r->status] ?? $r->status, $r->status === 'FAILED' ? 'danger' : ($r->status === 'READY' ? 'success' : null), '/superadmin/maintenance'))->values()->all(),
            '/superadmin/maintenance', 'Ver mantenimiento');
    }

    private function tenant(?string $name): array
    {
        if (! $name) {
            return TenantIntents::ask('¿Qué empresa?', 'Escribe su nombre, código o RUC, por ejemplo: «datos de la empresa Servicios Andinos».');
        }
        $words = array_filter(explode(' ', RuleEngine::normalize($name)));
        $rows = collect($this->tenants())->filter(function ($t) use ($words) {
            $text = RuleEngine::normalize(implode(' ', [$t['name'] ?? '', $t['legal_name'] ?? '', $t['trade_name'] ?? '', $t['code'] ?? '', $t['ruc'] ?? '']));
            foreach ($words as $word) {
                if (! str_contains($text, $word)) {
                    return false;
                }
            }

            return true;
        })->take(5)->values();
        if ($rows->isEmpty()) {
            return TenantIntents::card('Empresas', "No encontré una empresa que coincida con «{$name}».");
        }
        $states = ['ACTIVE' => 'Activa', 'SUSPENDED' => 'Suspendida', 'BLOCKED' => 'Bloqueada', 'PROVISIONING' => 'Preparándose', 'CANCELLED' => 'Cancelada'];

        return TenantIntents::card('Empresas', null, $rows->map(function ($t) use ($states) {
            $sub = $t['subscription'] ?? null;
            $plan = $sub ? (($sub['plan'] ?? '—').(! empty($sub['trial']) ? ' (prueba)' : '').(! empty($sub['ends_at']) ? ' hasta '.Carbon::parse($sub['ends_at'])->setTimezone('America/Lima')->format('d/m/Y') : '')) : 'Sin suscripción';

            return TenantIntents::item($t['name'], implode(' · ', array_filter([$t['code'] ?? null, ! empty($t['ruc']) ? "RUC {$t['ruc']}" : null, $plan,
                ($t['users'] ?? 0).' de '.($t['users_limit'] ?? '∞').' usuarios'])), $states[$t['status']] ?? $t['status'],
                ($t['status'] ?? '') === 'ACTIVE' ? 'success' : 'warning', "/superadmin/tenants/{$t['id']}");
        })->all(), '/superadmin/tenants', 'Ver empresas');
    }

    // ------------------------------------------------------------------ Apoyo

    private function db()
    {
        return DB::connection(PlatformDashboardController::CONNECTION);
    }

    private function dashboard(): array
    {
        return $this->dashboard ??= json_decode($this->db()->selectOne('SELECT platform_dashboard(?) AS data', [7])->data, true);
    }

    private function tenants(): array
    {
        return json_decode($this->db()->selectOne('SELECT platform_tenants() AS data')->data, true) ?? [];
    }
}
