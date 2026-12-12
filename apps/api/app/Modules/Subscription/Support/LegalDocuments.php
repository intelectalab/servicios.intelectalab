<?php

namespace App\Modules\Subscription\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Términos, privacidad, cookies y nivel de servicio de IntelectaERP (de la plataforma). Cada cambio
 * es una versión nueva: la consola prepara un borrador (copia de la publicada), lo publica y la
 * anterior queda reemplazada. Lo publicado no se modifica (lo cuida la base); solo se marca como
 * revisado por el abogado. La página muestra la versión publicada, y el registro de empresas guarda
 * qué versión de términos y privacidad aceptó cada una, con fecha, IP y navegador.
 *
 * Todo va por la conexión de la consola (erp_platform), como el blog: la app de las empresas no
 * tiene acceso a estas tablas.
 */
final class LegalDocuments
{
    /** Dirección de la página → tipo. */
    public const PAGES = ['terminos' => 'TERMS', 'privacidad' => 'PRIVACY', 'cookies' => 'COOKIES', 'nivel-de-servicio' => 'SLA'];

    public const NAMES = ['TERMS' => 'Términos y condiciones', 'PRIVACY' => 'Política de privacidad', 'COOKIES' => 'Política de cookies', 'SLA' => 'Nivel de servicio'];

    public const STATES = ['DRAFT' => 'Borrador', 'PUBLISHED' => 'Publicada', 'REPLACED' => 'Reemplazada'];

    /** Lo que acepta una empresa al registrarse. */
    public const ACCEPTED_ON_SIGNUP = ['TERMS', 'PRIVACY'];

    private static function console()
    {
        return DB::connection(Blog::CONNECTION);
    }

    /* ------------------------------------------------------------------ página pública y registro */

    /** La versión publicada de una página, o null si no hay. */
    public static function published(string $page): ?array
    {
        $kind = self::PAGES[$page] ?? null;
        $doc = $kind ? self::current($kind) : null;

        return $doc ? [
            'page' => $page, 'kind' => $doc->kind, 'title' => $doc->title, 'version' => (int) $doc->version,
            'body_html' => $doc->body_html, 'published_at' => $doc->published_at, 'legal_reviewed' => (bool) $doc->legal_reviewed,
        ] : null;
    }

    /** Versiones vigentes de lo que se acepta al registrarse (para el formulario). */
    public static function signupVersions(): array
    {
        return collect(self::ACCEPTED_ON_SIGNUP)->mapWithKeys(function (string $kind) {
            $doc = self::current($kind);

            return [array_search($kind, self::PAGES, true) => $doc ? (int) $doc->version : null];
        })->all();
    }

    /**
     * Registro de una empresa: guarda que aceptó los términos y la privacidad publicados en este
     * momento. Se llama dentro de inTransaction(): si falta alguno publicado, no se registra.
     */
    public static function acceptOnSignup(string $tenantId, string $companyName, string $ruc, string $email, ?string $ip, ?string $agent): void
    {
        $now = now();
        foreach (self::ACCEPTED_ON_SIGNUP as $kind) {
            $doc = self::current($kind);
            if (! $doc) {
                throw ValidationException::withMessages(['accept_terms' => ['El registro no está disponible en este momento. Escríbenos y te ayudamos.']]);
            }
            self::console()->table('legal_acceptances')->insert([
                'document_id' => $doc->id, 'kind' => $kind, 'version' => $doc->version,
                'registered_tenant_id' => $tenantId, 'company_name' => mb_substr($companyName, 0, 255), 'ruc' => mb_substr($ruc, 0, 50),
                'email' => mb_strtolower($email), 'ip' => $ip ? mb_substr($ip, 0, 45) : null, 'user_agent' => $agent ? mb_substr($agent, 0, 200) : null,
                'context' => 'SIGNUP', 'accepted_at' => $now,
            ]);
        }
    }

    /**
     * El registro corre en la conexión de la app y la aceptación en la de la consola: la transacción
     * de la consola envuelve la del registro, así un fallo en cualquiera deshace las dos.
     */
    public static function inTransaction(callable $callback): mixed
    {
        return self::console()->transaction(fn () => DB::transaction($callback));
    }

    /* ------------------------------------------------------------------ consola */

    /** Las versiones de un tipo, con cuántas aceptaciones tuvo cada una. */
    public static function list(string $page): array
    {
        $kind = self::kind($page);
        $accepted = self::console()->table('legal_acceptances')->where('kind', $kind)
            ->selectRaw('document_id, count(*) AS n')->groupBy('document_id')->pluck('n', 'document_id');
        $rows = self::console()->table('legal_documents')->where('kind', $kind)->orderByDesc('version')
            ->get(['id', 'version', 'title', 'change_summary', 'status', 'legal_reviewed', 'reviewed_at', 'reviewed_by_name',
                'published_at', 'published_by_name', 'replaced_at', 'updated_at'])
            ->map(fn ($d) => [...(array) $d, 'version' => (int) $d->version, 'legal_reviewed' => (bool) $d->legal_reviewed,
                'state' => self::STATES[$d->status], 'acceptances' => (int) ($accepted[$d->id] ?? 0)])
            ->values();
        $current = $rows->firstWhere('status', 'PUBLISHED');

        return [
            'kind' => $kind, 'name' => self::NAMES[$kind], 'page' => $page,
            'accepted_on_signup' => in_array($kind, self::ACCEPTED_ON_SIGNUP, true),
            'data' => $rows, 'current' => $current, 'draft' => $rows->firstWhere('status', 'DRAFT'),
            'totals' => [
                'versions' => $rows->where('status', '<>', 'DRAFT')->count(),
                'acceptances' => (int) $accepted->sum(),
                'acceptances_current' => $current['acceptances'] ?? 0,
            ],
        ];
    }

    public static function show(string $id): array
    {
        $doc = self::find($id);

        return [
            'id' => $doc->id, 'kind' => $doc->kind, 'name' => self::NAMES[$doc->kind], 'page' => array_search($doc->kind, self::PAGES, true),
            'version' => (int) $doc->version, 'title' => $doc->title, 'body_html' => $doc->body_html, 'change_summary' => $doc->change_summary,
            'status' => $doc->status, 'state' => self::STATES[$doc->status], 'legal_reviewed' => (bool) $doc->legal_reviewed,
            'reviewed_at' => $doc->reviewed_at, 'reviewed_by_name' => $doc->reviewed_by_name,
            'published_at' => $doc->published_at, 'published_by_name' => $doc->published_by_name, 'replaced_at' => $doc->replaced_at,
            'updated_at' => $doc->updated_at, 'lock_version' => (int) $doc->lock_version,
        ];
    }

    /** Nueva versión: un borrador con el texto de la publicada, para cambiarlo. Uno solo por tipo. */
    public static function newVersion(string $page, string $userId): array
    {
        $kind = self::kind($page);

        return self::console()->transaction(function () use ($kind, $userId) {
            // Una a la vez por tipo: el número de versión sale del último.
            self::console()->select('SELECT pg_advisory_xact_lock(hashtext(?))', ["legal:{$kind}"]);
            $existing = self::console()->table('legal_documents')->where('kind', $kind)->where('status', 'DRAFT')->value('id');
            if ($existing) {
                return [self::show($existing), false];
            }
            $base = self::console()->table('legal_documents')->where('kind', $kind)->where('status', 'PUBLISHED')->first(['title', 'body_html']);
            $id = self::console()->table('legal_documents')->insertGetId([
                'kind' => $kind, 'version' => (int) self::console()->table('legal_documents')->where('kind', $kind)->max('version') + 1,
                'title' => $base->title ?? self::NAMES[$kind], 'body_html' => $base->body_html ?? '', 'status' => 'DRAFT',
                'created_by' => $userId, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ], 'id');

            return [self::show($id), true];
        });
    }

    public static function update(string $id, array $data, string $userId): array
    {
        $doc = self::draft($id);
        if (isset($data['lock_version']) && (int) $data['lock_version'] !== (int) $doc->lock_version) {
            abort(response()->json(['message' => 'Otra persona guardó este borrador mientras lo editabas. Recarga para ver su versión.', 'code' => 'STALE_VERSION'], 409));
        }
        self::console()->table('legal_documents')->where('id', $doc->id)->update([
            'title' => trim($data['title']), 'body_html' => Blog::clean((string) ($data['body_html'] ?? '')),
            'change_summary' => filled($data['change_summary'] ?? null) ? trim($data['change_summary']) : null,
            'lock_version' => $doc->lock_version + 1, 'updated_by' => $userId, 'updated_at' => now(),
        ]);

        return self::show($doc->id);
    }

    /** Publica el borrador: pasa a ser la vigente y la anterior queda reemplazada. Su texto ya no cambia. */
    public static function publish(string $id, bool $reviewed, string $userId, string $userName): array
    {
        return self::console()->transaction(function () use ($id, $reviewed, $userId, $userName) {
            $doc = self::draft($id, true);
            self::console()->select('SELECT pg_advisory_xact_lock(hashtext(?))', ["legal:{$doc->kind}"]);
            $missing = array_filter([
                'body_html' => trim(strip_tags((string) $doc->body_html)) === '' ? 'Escribe el texto antes de publicar.' : null,
                'change_summary' => mb_strlen(trim((string) $doc->change_summary)) < 5 ? 'Escribe qué cambió en esta versión (al menos 5 caracteres) y guarda.' : null,
            ]);
            if ($missing) {
                throw ValidationException::withMessages(array_map(fn ($m) => [$m], $missing));
            }
            $now = now();
            $previous = self::console()->table('legal_documents')->where('kind', $doc->kind)->where('status', 'PUBLISHED')->lockForUpdate()->first(['id', 'version']);
            if ($previous) {
                self::console()->table('legal_documents')->where('id', $previous->id)->update(['status' => 'REPLACED', 'replaced_at' => $now, 'updated_at' => $now]);
            }
            self::console()->table('legal_documents')->where('id', $doc->id)->update([
                'status' => 'PUBLISHED', 'published_at' => $now, 'published_by' => $userId, 'published_by_name' => $userName,
                'legal_reviewed' => $reviewed, 'reviewed_at' => $reviewed ? $now : null,
                'reviewed_by' => $reviewed ? $userId : null, 'reviewed_by_name' => $reviewed ? $userName : null,
                'lock_version' => $doc->lock_version + 1, 'updated_by' => $userId, 'updated_at' => $now,
            ]);

            return [self::show($doc->id), $previous ? (int) $previous->version : null];
        });
    }

    /** El abogado ya revisó la versión publicada: la página deja de mostrar el aviso. No se deshace. */
    public static function markReviewed(string $id, string $userId, string $userName): array
    {
        $doc = self::find($id);
        if ($doc->status !== 'PUBLISHED') {
            throw ValidationException::withMessages(['status' => ['Solo se marca como revisada la versión publicada.']]);
        }
        if (! $doc->legal_reviewed) {
            self::console()->table('legal_documents')->where('id', $doc->id)->update([
                'legal_reviewed' => true, 'reviewed_at' => now(), 'reviewed_by' => $userId, 'reviewed_by_name' => $userName, 'updated_at' => now(),
            ]);
        }

        return self::show($doc->id);
    }

    public static function deleteDraft(string $id): array
    {
        $doc = self::draft($id);
        self::console()->table('legal_documents')->where('id', $doc->id)->delete();

        return ['kind' => $doc->kind, 'version' => (int) $doc->version];
    }

    /** Quién aceptó qué versión (datos personales: solo en la consola). Con buscador y por páginas. */
    public static function acceptances(string $page, array $filters): array
    {
        $kind = self::kind($page);
        $q = trim((string) ($filters['q'] ?? ''));
        $result = self::console()->table('legal_acceptances')->where('kind', $kind)
            ->when(isset($filters['version']) && $filters['version'] !== '', fn ($w) => $w->where('version', (int) $filters['version']))
            ->when(mb_strlen($q) >= 2, function ($w) use ($q) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($q)).'%';
                $w->where(fn ($x) => $x->whereRaw('lower(email) LIKE ?', [$like])->orWhereRaw('lower(company_name) LIKE ?', [$like])->orWhereRaw('ruc LIKE ?', [$like]));
            })
            ->orderByDesc('accepted_at')
            ->select(['id', 'version', 'email', 'company_name', 'ruc', 'ip', 'user_agent', 'accepted_at'])
            ->paginate(min(5000, max(10, (int) ($filters['per_page'] ?? 15))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        return [
            'data' => collect($result->items())->map(fn ($a) => [...(array) $a, 'version' => (int) $a->version])->values(),
            'meta' => ['current_page' => $result->currentPage(), 'last_page' => $result->lastPage(), 'total' => $result->total(), 'per_page' => $result->perPage()],
        ];
    }

    /* ------------------------------------------------------------------ ayudas */

    public static function kind(string $page): string
    {
        $kind = self::PAGES[$page] ?? (isset(self::NAMES[$page]) ? $page : null);

        return $kind ?? abort(404);
    }

    private static function current(string $kind): ?object
    {
        return self::console()->table('legal_documents')->where('kind', $kind)->where('status', 'PUBLISHED')
            ->first(['id', 'kind', 'version', 'title', 'body_html', 'published_at', 'legal_reviewed']);
    }

    private static function find(string $id, bool $lock = false): object
    {
        abort_unless(Str::isUuid($id), 404);
        $q = self::console()->table('legal_documents')->where('id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first() ?? abort(404);
    }

    private static function draft(string $id, bool $lock = false): object
    {
        $doc = self::find($id, $lock);
        if ($doc->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => ['Esta versión ya está publicada: su texto no se cambia. Crea una versión nueva.']]);
        }

        return $doc;
    }
}
