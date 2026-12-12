<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\Branding;
use App\Services\LoginSlug;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Configuración → Marca de la empresa. Leerla puede cualquiera de la empresa (sus documentos la
 * usan); cambiarla pide `tenant.manage`.
 */
class BrandingController extends Controller
{
    /** Imágenes de la apariencia: su columna, su huella y el peso máximo del archivo recibido. */
    private const IMAGES = [
        'logo-dark' => ['column' => 'logo_dark', 'hash' => 'logo_dark_sha256', 'kb' => 2048],
        'favicon' => ['column' => 'favicon', 'hash' => 'favicon_sha256', 'kb' => 512],
        'login-background' => ['column' => 'login_bg_image', 'hash' => 'login_bg_sha256', 'kb' => 4096],
    ];

    public function show(Request $request)
    {
        return response()->json(Branding::of($this->tenant($request), true, $request->boolean('with_login_image')));
    }

    /**
     * Sube (o cambia) el logo: se limpia y se guarda con su paleta. No cambia los colores guardados:
     * la paleta se ofrece en Apariencia («Tomar colores del logo») y la empresa decide si la usa.
     */
    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo' => ['required', 'file', 'max:'.Branding::MAX_UPLOAD_KB, 'mimes:png,jpg,jpeg,webp'],
        ], [
            'logo.required' => 'Elige la imagen del logo.',
            'logo.max' => 'El logo no puede pesar más de 2 MB.',
            'logo.mimes' => 'El logo debe ser una imagen PNG, JPG o WEBP.',
        ]);
        $tenantId = $this->tenant($request);
        [$png, $width, $height, $palette] = Branding::cleanLogo((string) file_get_contents($request->file('logo')->getRealPath()));
        $hash = hash('sha256', $png);

        DB::transaction(function () use ($request, $tenantId, $png, $width, $height, $palette, $hash) {
            $before = DB::table('company_branding')->where('tenant_id', $tenantId)->first(['logo_sha256', 'primary_color', 'secondary_color']);
            // Logo y huella en la misma escritura (la base exige los dos juntos). Base64 solo tiene [A-Za-z0-9+/=].
            $values = [
                'logo' => DB::raw("decode('".base64_encode($png)."', 'base64')"),
                'logo_width' => $width, 'logo_height' => $height, 'logo_sha256' => $hash,
                'palette' => json_encode($palette),
                'updated_by' => $request->user()->id, 'updated_at' => now(),
            ];
            if ($before) {
                DB::table('company_branding')->where('tenant_id', $tenantId)->update($values);
            } else {
                DB::table('company_branding')->insert(['tenant_id' => $tenantId, ...$values]);
            }

            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'branding.logo', entityType: 'CompanyBranding', entityId: $tenantId,
                beforeData: $before ? (array) $before : null,
                afterData: ['logo_sha256' => $hash, 'palette' => $palette, 'size' => "{$width}x{$height}"],
            );
        });
        LoginSlug::forget(LoginSlug::of($tenantId));

        return response()->json(Branding::of($tenantId, true, true));
    }

    /** Quita el logo y su paleta. Los colores guardados no cambian (se eligen en Apariencia). */
    public function removeLogo(Request $request)
    {
        $tenantId = $this->tenant($request);
        $updated = DB::table('company_branding')->where('tenant_id', $tenantId)->whereNotNull('logo_sha256')
            ->update([
                'logo' => null, 'logo_sha256' => null, 'logo_width' => null, 'logo_height' => null,
                'palette' => '[]',
                'updated_by' => $request->user()->id, 'updated_at' => now(),
            ]);
        if ($updated) {
            AuditLogger::log(tenantId: $tenantId, userId: $request->user()->id, action: 'branding.logo_removed', entityType: 'CompanyBranding', entityId: $tenantId);
            LoginSlug::forget(LoginSlug::of($tenantId));
        }

        return response()->json(Branding::of($tenantId, true, true));
    }

    /**
     * Apariencia del sistema: color principal, de acento, tipografía y modo con el que abre.
     * Los colores se guardan tal cual; quien los usa (web, correos, PDF) los ajusta para que se lean.
     */
    public function updateAppearance(Request $request)
    {
        $data = $request->validate([
            'primary_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font' => ['required', 'string', Rule::in(Branding::FONTS)],
            'default_theme' => ['required', 'string', Rule::in(['system', 'light', 'dark'])],
        ], [
            'primary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'secondary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'font.in' => 'Elige una de las tipografías de la lista.',
            'default_theme.in' => 'Elige claro, oscuro o según el equipo.',
        ]);
        $tenantId = $this->tenant($request);
        $values = [
            'primary_color' => Branding::normalizeColor($data['primary_color']),
            'secondary_color' => Branding::normalizeColor($data['secondary_color'] ?? null),
            'font' => $data['font'],
            'default_theme' => $data['default_theme'],
        ];
        $this->save($request, $tenantId, $values, 'branding.appearance');

        return response()->json(Branding::of($tenantId, true, true));
    }

    /** Sube el logo para fondo oscuro, el ícono de la pestaña o la imagen de fondo del ingreso, ya limpios. */
    public function uploadImage(Request $request, string $kind)
    {
        abort_unless(isset(self::IMAGES[$kind]), 404);
        $request->validate([
            'image' => ['required', 'file', 'max:'.self::IMAGES[$kind]['kb'], 'mimes:png,jpg,jpeg,webp'],
        ], [
            'image.required' => 'Elige la imagen.',
            'image.max' => 'La imagen no puede pesar más de '.(self::IMAGES[$kind]['kb'] >= 1024 ? (self::IMAGES[$kind]['kb'] / 1024).' MB' : self::IMAGES[$kind]['kb'].' KB').'.',
            'image.mimes' => 'La imagen debe ser PNG, JPG o WEBP.',
        ]);
        $raw = (string) file_get_contents($request->file('image')->getRealPath());
        try {
            $values = match ($kind) {
                'logo-dark' => (function () use ($raw) {
                    [$png, $width, $height] = Branding::cleanDarkLogo($raw);

                    return ['logo_dark' => $png, 'logo_dark_width' => $width, 'logo_dark_height' => $height, 'logo_dark_sha256' => hash('sha256', $png)];
                })(),
                'favicon' => (function () use ($raw) {
                    $png = Branding::cleanFavicon($raw);

                    return ['favicon' => $png, 'favicon_sha256' => hash('sha256', $png)];
                })(),
                'login-background' => (function () use ($raw) {
                    $jpeg = Branding::cleanBackground($raw);

                    // Al subir la imagen, el fondo pasa a ser esa imagen.
                    return ['login_bg_image' => $jpeg, 'login_bg_sha256' => hash('sha256', $jpeg), 'login_background' => 'image'];
                })(),
            };
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['image' => collect($e->errors())->flatten()->all()]);
        }
        $tenantId = $this->tenant($request);
        $column = self::IMAGES[$kind]['column'];
        // Los bytes van como base64 decodificado en la base (solo [A-Za-z0-9+/=]), como el logo.
        $values[$column] = DB::raw("decode('".base64_encode($values[$column])."', 'base64')");
        $this->save($request, $tenantId, $values, 'branding.image', ['image' => $kind, 'sha256' => $values[self::IMAGES[$kind]['hash']]]);

        return response()->json(Branding::of($tenantId, true, true));
    }

    /** Quita una de esas imágenes. Sin imagen de fondo, el ingreso vuelve al fondo de siempre. */
    public function removeImage(Request $request, string $kind)
    {
        abort_unless(isset(self::IMAGES[$kind]), 404);
        $tenantId = $this->tenant($request);
        $meta = self::IMAGES[$kind];
        $values = [$meta['column'] => null, $meta['hash'] => null];
        if ($kind === 'logo-dark') {
            $values += ['logo_dark_width' => null, 'logo_dark_height' => null];
        }
        if ($kind === 'login-background') {
            $values['login_background'] = DB::raw("CASE WHEN login_background = 'image' THEN 'lines' ELSE login_background END");
        }
        if (DB::table('company_branding')->where('tenant_id', $tenantId)->whereNotNull($meta['hash'])->exists()) {
            $this->save($request, $tenantId, $values, 'branding.image_removed', ['image' => $kind]);
        }

        return response()->json(Branding::of($tenantId, true, true));
    }

    /**
     * Pestaña Marca: datos de contacto del pie y, si llegan, los colores propios de los documentos
     * (doc_primary_color null = usan los de la apariencia). Los colores del sistema (primary/secondary)
     * siguen aceptándose por compatibilidad, pero la web los guarda en Apariencia.
     */
    public function update(Request $request)
    {
        $data = $request->validate([
            'primary_color' => ['sometimes', 'required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'doc_primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'doc_secondary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'address' => ['nullable', 'string', 'max:300'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\s.\-]*$/'],
            'email' => ['nullable', 'email:rfc', 'max:160'],
            'website' => ['nullable', 'string', 'max:160', 'regex:/^(https?:\/\/)?[A-Za-z0-9.\-]+\.[A-Za-z]{2,}(\/[^\s]*)?$/'],
        ], [
            'primary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'secondary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'doc_primary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'doc_secondary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'phone.regex' => 'El teléfono solo admite números, espacios, +, -, paréntesis y puntos.',
            'email.email' => 'Escribe un correo válido.',
            'website.regex' => 'Escribe una dirección web válida (por ejemplo, www.miempresa.pe).',
        ]);
        $tenantId = $this->tenant($request);
        $colors = array_key_exists('primary_color', $data) ? [
            'primary_color' => Branding::normalizeColor($data['primary_color']),
            'secondary_color' => Branding::normalizeColor($data['secondary_color'] ?? null),
        ] : [];
        if (array_key_exists('doc_primary_color', $data)) {
            $docPrimary = Branding::normalizeColor($data['doc_primary_color']);
            $colors['doc_primary_color'] = $docPrimary;
            // Sin principal propio, el acento propio no se guarda: los documentos siguen la apariencia.
            $colors['doc_secondary_color'] = $docPrimary ? Branding::normalizeColor($data['doc_secondary_color'] ?? null) : null;
        }
        $values = [
            ...$colors,
            'address' => $this->text($data['address'] ?? null),
            'phone' => $this->text($data['phone'] ?? null),
            'email' => $this->text($data['email'] ?? null),
            'website' => $this->text($data['website'] ?? null),
            'updated_by' => $request->user()->id,
            'updated_at' => now(),
        ];

        DB::transaction(function () use ($request, $tenantId, $values) {
            $before = DB::table('company_branding')->where('tenant_id', $tenantId)
                ->first(['primary_color', 'secondary_color', 'doc_primary_color', 'doc_secondary_color', 'address', 'phone', 'email', 'website']);
            if ($before) {
                DB::table('company_branding')->where('tenant_id', $tenantId)->update($values);
            } else {
                DB::table('company_branding')->insert(['tenant_id' => $tenantId, ...$values]);
            }
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'branding.update', entityType: 'CompanyBranding', entityId: $tenantId,
                beforeData: $before ? (array) $before : null,
                afterData: collect($values)->except(['updated_by', 'updated_at'])->all(),
            );
        });
        LoginSlug::forget(LoginSlug::of($tenantId));

        return response()->json(Branding::of($tenantId, true, true));
    }

    /** Página de ingreso: enlace propio (/e/{nombre-corto}) y texto de bienvenida. */
    public function updateLoginPage(Request $request)
    {
        $data = $request->validate([
            'login_slug' => ['required', 'string', 'max:40'],
            'login_welcome' => ['nullable', 'string', 'max:240'],
            // La apariencia del panel es opcional: si no llega, se deja como está.
            'login_title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'login_highlight' => ['sometimes', 'nullable', 'string', 'max:80'],
            'login_background' => ['sometimes', 'required', 'string', Rule::in(Branding::LOGIN_BACKGROUNDS)],
            'login_panel_side' => ['sometimes', 'required', 'string', Rule::in(['left', 'right'])],
            'login_notice' => ['sometimes', 'nullable', 'string', 'max:240'],
            'login_notice_until' => ['sometimes', 'nullable', 'date', 'after:now', 'before:+1 year'],
            // Tarjetas informativas del panel: hasta 3, con un ícono de la lista, título y texto corto.
            'login_cards' => ['sometimes', 'nullable', 'array', 'max:3'],
            'login_cards.*' => ['array:icon,title,text'],
            'login_cards.*.icon' => ['required', 'string', Rule::in(Branding::LOGIN_CARD_ICONS)],
            'login_cards.*.title' => ['required', 'string', 'max:40'],
            'login_cards.*.text' => ['nullable', 'string', 'max:120'],
        ], [
            'login_slug.required' => 'Escribe el nombre corto del enlace.',
            'login_welcome.max' => 'La bienvenida admite hasta 240 caracteres.',
            'login_title.max' => 'El título admite hasta 80 caracteres.',
            'login_highlight.max' => 'El texto resaltado admite hasta 80 caracteres.',
            'login_background.in' => 'Elige uno de los fondos de la lista.',
            'login_panel_side.in' => 'Elige izquierda o derecha.',
            'login_notice.max' => 'El aviso admite hasta 240 caracteres.',
            'login_notice_until.date' => 'Escribe una fecha y hora válidas.',
            'login_notice_until.after' => 'La fecha de fin del aviso debe ser posterior a este momento.',
            'login_notice_until.before' => 'El aviso puede durar como mucho un año.',
            'login_cards.max' => 'Puedes poner hasta 3 tarjetas.',
            'login_cards.*.array' => 'Cada tarjeta lleva ícono, título y texto.',
            'login_cards.*.icon.required' => 'Elige el ícono de la tarjeta.',
            'login_cards.*.icon.in' => 'Elige uno de los íconos de la lista.',
            'login_cards.*.title.required' => 'Escribe el título de la tarjeta.',
            'login_cards.*.title.max' => 'El título de la tarjeta admite hasta 40 caracteres.',
            'login_cards.*.text.max' => 'El texto de la tarjeta admite hasta 120 caracteres.',
        ]);
        $tenantId = $this->tenant($request);
        $slug = LoginSlug::validate($data['login_slug'], $tenantId);
        $welcome = $this->text($data['login_welcome'] ?? null);
        $panel = [];
        foreach (['login_title', 'login_highlight', 'login_notice'] as $field) {
            if (array_key_exists($field, $data)) {
                $panel[$field] = $this->text($data[$field]);
            }
        }
        foreach (['login_background', 'login_panel_side'] as $field) {
            if (array_key_exists($field, $data)) {
                $panel[$field] = $data[$field];
            }
        }
        if (array_key_exists('login_cards', $data)) {
            $cards = collect($data['login_cards'] ?? [])->map(fn (array $card) => [
                'icon' => $card['icon'],
                'title' => $this->text($card['title']),
                'text' => $this->text($card['text'] ?? null),
            ])->filter(fn (array $card) => $card['title'] !== null)->values()->all();
            $panel['login_cards'] = $cards ? json_encode($cards, JSON_UNESCAPED_UNICODE) : null;
        }
        if (array_key_exists('login_notice_until', $data)) {
            $panel['login_notice_until'] = $data['login_notice_until'] ? \Illuminate\Support\Carbon::parse($data['login_notice_until']) : null;
        }
        if (($panel['login_background'] ?? null) === 'image'
            && ! DB::table('company_branding')->where('tenant_id', $tenantId)->whereNotNull('login_bg_sha256')->exists()) {
            throw ValidationException::withMessages(['login_background' => ['Primero sube la imagen de fondo.']]);
        }
        if (array_key_exists('login_notice', $panel) && $panel['login_notice'] === null) {
            $panel['login_notice_until'] = null;
        }

        $previous = DB::transaction(function () use ($request, $tenantId, $slug, $welcome, $panel) {
            $columns = ['login_welcome', ...array_keys($panel)];
            $row = DB::table('company_branding')->where('tenant_id', $tenantId)->first($columns);
            $before = ['login_slug' => LoginSlug::of($tenantId), ...($row ? (array) $row : ['login_welcome' => null])];
            if (isset($before['login_cards']) && is_string($before['login_cards'])) {
                $before['login_cards'] = json_decode($before['login_cards'], true);
            }
            DB::table('tenants')->where('id', $tenantId)->update(['login_slug' => $slug, 'updated_at' => now()]);
            $values = ['login_welcome' => $welcome, ...$panel, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($row) {
                DB::table('company_branding')->where('tenant_id', $tenantId)->update($values);
            } else {
                DB::table('company_branding')->insert(['tenant_id' => $tenantId, ...$values]);
            }
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'branding.login_page', entityType: 'CompanyBranding', entityId: $tenantId,
                beforeData: $before, afterData: ['login_slug' => $slug, 'login_welcome' => $welcome, ...collect($panel)->map(fn ($v, $k) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : ($k === 'login_cards' && $v ? json_decode($v, true) : $v))->all()],
            );

            return $before['login_slug'];
        });
        // Después de confirmar: si se olvidara antes, una visita en ese instante volvería a guardar la marca anterior.
        LoginSlug::forget($previous, $slug);

        return response()->json(Branding::of($tenantId, true, true));
    }

    /** Lo público de la marca para la pantalla de ingreso; 404 si el enlace no existe o la empresa no está activa. */
    public function publicLogin(string $slug)
    {
        $brand = LoginSlug::brand($slug);
        abort_if(! $brand, 404);

        return response()->json($brand);
    }

    /**
     * Guarda en la fila de la empresa (la crea si falta), deja la auditoría con lo de antes y lo
     * nuevo (sin bytes de imágenes) y renueva la página de ingreso.
     */
    private function save(Request $request, string $tenantId, array $values, string $action, ?array $after = null): void
    {
        $values += ['updated_by' => $request->user()->id, 'updated_at' => now()];
        $plain = collect($values)->except(['updated_by', 'updated_at'])
            ->filter(fn ($value) => ! $value instanceof \Illuminate\Contracts\Database\Query\Expression)
            ->reject(fn ($value, $key) => in_array($key, ['logo_dark', 'favicon', 'login_bg_image'], true));

        DB::transaction(function () use ($request, $tenantId, $values, $action, $after, $plain) {
            $before = DB::table('company_branding')->where('tenant_id', $tenantId)->first($plain->keys()->all() ?: ['tenant_id']);
            if ($before) {
                DB::table('company_branding')->where('tenant_id', $tenantId)->update($values);
            } else {
                // Quitar una imagen (con su CASE) solo llega aquí si la fila existe; lo demás se inserta igual.
                DB::table('company_branding')->insert(['tenant_id' => $tenantId, ...$values]);
            }
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: $action, entityType: 'CompanyBranding', entityId: $tenantId,
                beforeData: $before ? (array) $before : null,
                afterData: $after ?? $plain->all(),
            );
        });
        LoginSlug::forget(LoginSlug::of($tenantId));
    }

    private function tenant(Request $request): string
    {
        return (string) $request->attributes->get('tenant_id');
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
