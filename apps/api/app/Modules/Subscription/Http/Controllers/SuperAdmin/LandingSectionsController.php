<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\Blog;
use App\Modules\Subscription\Support\LandingContent;
use App\Modules\Subscription\Support\PlatformSettings;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Consola → Landing → Secciones: las secciones nuevas (por modelo), los textos fijos editables y
 * lo que ve la landing. Cada sección y los textos tienen borrador y publicado: se edita el borrador,
 * la vista previa lo muestra solo al superadmin y «Publicar» lo pasa a los visitantes. El orden y
 * los ocultos (LandingBlocksController) también tienen borrador; «Publicar cambios» publica todo junto.
 */
class LandingSectionsController extends Controller
{
    private const CONNECTION = PlatformDashboardController::CONNECTION;

    public const TEXTS_DRAFT = 'landing_texts_draft';

    public const TEXTS = 'landing_texts';

    private function db()
    {
        return DB::connection(self::CONNECTION);
    }

    private static function decode(mixed $json): ?array
    {
        if ($json === null) {
            return null;
        }

        return is_array($json) ? $json : json_decode((string) $json, true);
    }

    private function row(object $r): array
    {
        $draft = self::decode($r->draft);
        $published = self::decode($r->published);

        return [
            'id' => $r->id, 'key' => $r->key, 'type' => $r->type, 'name' => $r->name,
            'status' => $published === null ? 'DRAFT' : ($published == $draft ? 'PUBLISHED' : 'CHANGED'),
            'draft' => $draft, 'published' => $published, 'missing_en' => self::missingEnglish($draft),
            'published_at' => $r->published_at, 'updated_at' => $r->updated_at, 'lock_version' => (int) $r->lock_version,
        ];
    }

    /** ¿Algún texto escrito en castellano no tiene su inglés? (la landing mostrará el castellano). */
    private static function missingEnglish(mixed $node): bool
    {
        if (! is_array($node)) {
            return false;
        }
        if (array_key_exists('es', $node) && array_key_exists('en', $node) && is_string($node['es'])) {
            return trim(strip_tags($node['es'])) !== '' && trim(strip_tags((string) $node['en'])) === '';
        }
        foreach ($node as $child) {
            if (self::missingEnglish($child)) {
                return true;
            }
        }

        return false;
    }

    /** Un diccionario vacío viaja como {} (no como []), para que la web lo trate igual que uno lleno. */
    private static function dict(?array $value): array|\stdClass
    {
        return $value ?: new \stdClass();
    }

    private function find(string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $row = $this->db()->table('landing_sections')->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function audit(Request $request, string $action, ?string $id, ?array $before, ?array $after, array $meta = []): void
    {
        PlatformAuditLogger::log($request->user()->id, $action, 'LandingSection', $id, $before, $after, $meta, self::CONNECTION);
    }

    /** Orden en borrador (o el publicado, si no hay borrador), con las claves de las secciones. */
    private function blocks(): ?array
    {
        return PlatformSettings::get(LandingBlocksController::DRAFT) ?? PlatformSettings::get(LandingBlocksController::KEY);
    }

    private function saveBlocks(array $after, Request $request, string $key = LandingBlocksController::DRAFT): void
    {
        $before = $key === LandingBlocksController::DRAFT ? $this->blocks() : PlatformSettings::get($key);
        if ($before === $after) {
            return;
        }
        PlatformSettings::set($key, $after);
        PlatformAuditLogger::log($request->user()->id, 'platform.settings_updated', 'PlatformSettings', null, $before, $after, ['setting' => $key], self::CONNECTION);
    }

    /** Quita una clave del orden y de los ocultos. */
    private static function without(array $blocks, string $key): array
    {
        return ['order' => array_values(array_diff($blocks['order'], [$key])), 'hidden' => array_values(array_diff($blocks['hidden'], [$key]))];
    }

    // ---- Consola ----

    public function index(): JsonResponse
    {
        $rows = $this->db()->table('landing_sections')->orderBy('created_at')->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->row($r))->values(),
            'blocks' => $this->blocks(),
            'blocks_published' => PlatformSettings::get(LandingBlocksController::KEY),
            'texts' => ['draft' => self::dict(PlatformSettings::get(self::TEXTS_DRAFT) ?? PlatformSettings::get(self::TEXTS)), 'published' => self::dict(PlatformSettings::get(self::TEXTS))],
            'icons' => LandingContent::ICONS,
            'max' => LandingContent::MAX_SECTIONS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', LandingContent::TYPES)],
            'name' => ['required', 'string', 'max:80'],
            'after' => ['nullable', 'string', 'regex:/^[a-z0-9-]{1,40}$/'],
        ], ['name.required' => 'Ponle un nombre a la sección (solo se ve en la consola).']);
        if ($this->db()->table('landing_sections')->count() >= LandingContent::MAX_SECTIONS) {
            throw ValidationException::withMessages(['type' => ['La landing ya tiene '.LandingContent::MAX_SECTIONS.' secciones nuevas: borra una antes de crear otra.']]);
        }
        $name = LandingContent::plain($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Ponle un nombre a la sección (solo se ve en la consola).']]);
        }

        do {
            $key = 's-'.bin2hex(random_bytes(4));
        } while ($this->db()->table('landing_sections')->where('key', $key)->exists());
        $id = (string) Str::uuid();
        $draft = LandingContent::blank($data['type']);
        $this->db()->table('landing_sections')->insert([
            'id' => $id, 'key' => $key, 'type' => $data['type'], 'name' => $name,
            'draft' => json_encode($draft, JSON_UNESCAPED_UNICODE), 'updated_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.landing_section.create', $id, null, ['type' => $data['type'], 'name' => $name], ['key' => $key]);

        // Se ubica después del bloque elegido (por omisión, antes del llamado final). Sin publicar no se ve.
        $blocks = $this->blocks();
        if ($blocks) {
            $order = $blocks['order'];
            $at = isset($data['after']) ? array_search($data['after'], $order, true) : false;
            $cta = array_search('cta', $order, true);
            $pos = $at !== false ? $at + 1 : ($cta !== false ? $cta : count($order));
            array_splice($order, $pos, 0, [$key]);
            $this->saveBlocks(['order' => array_values($order), 'hidden' => $blocks['hidden']], $request);
        }

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $id)->first()), 201);
    }

    public function update(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'draft' => ['required', 'array'],
            'lock_version' => ['required', 'integer'],
        ]);
        if ((int) $data['lock_version'] !== (int) $row->lock_version) {
            return response()->json(['message' => 'Otra persona guardó esta sección mientras la editabas. Vuelve a abrirla para ver sus cambios.', 'code' => 'STALE'], 409);
        }
        $name = LandingContent::plain($data['name']) ?: $row->name;
        $draft = LandingContent::clean($row->type, $data['draft'], false);
        $before = self::decode($row->draft);
        $this->db()->table('landing_sections')->where('id', $row->id)->update([
            'name' => $name, 'draft' => json_encode($draft, JSON_UNESCAPED_UNICODE),
            'lock_version' => $row->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.landing_section.update', $row->id, ['name' => $row->name, 'draft' => $before], ['name' => $name, 'draft' => $draft], ['key' => $row->key]);

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $row->id)->first()));
    }

    public function publish(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        $content = LandingContent::clean($row->type, self::decode($row->draft) ?? [], true);
        $before = self::decode($row->published);
        $this->db()->table('landing_sections')->where('id', $row->id)->update([
            'draft' => json_encode($content, JSON_UNESCAPED_UNICODE), 'published' => json_encode($content, JSON_UNESCAPED_UNICODE),
            'published_at' => now(), 'lock_version' => $row->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.landing_section.publish', $row->id, ['published' => $before], ['published' => $content], ['key' => $row->key, 'name' => $row->name]);

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $row->id)->first()));
    }

    public function unpublish(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        $this->db()->table('landing_sections')->where('id', $row->id)->update([
            'published' => null, 'published_at' => null, 'lock_version' => $row->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.landing_section.unpublish', $row->id, ['published' => self::decode($row->published)], ['published' => null], ['key' => $row->key, 'name' => $row->name]);

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $row->id)->first()));
    }

    /** Vuelve el borrador a lo publicado. */
    public function discard(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        if ($row->published === null) {
            throw ValidationException::withMessages(['status' => ['La sección nunca se publicó: no hay una versión a la que volver.']]);
        }
        $this->db()->table('landing_sections')->where('id', $row->id)->update([
            'draft' => $row->published, 'lock_version' => $row->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.landing_section.discard', $row->id, ['draft' => self::decode($row->draft)], ['draft' => self::decode($row->published)], ['key' => $row->key, 'name' => $row->name]);

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $row->id)->first()));
    }

    public function duplicate(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        $request->merge(['type' => $row->type, 'name' => Str::limit($row->name, 70, '').' (copia)', 'after' => $row->key]);
        $created = $this->store($request);
        $copy = $created->getData(true);
        $this->db()->table('landing_sections')->where('id', $copy['id'])->update(['draft' => $row->draft]);

        return response()->json($this->row($this->db()->table('landing_sections')->where('id', $copy['id'])->first()), 201);
    }

    public function destroy(string $section, Request $request): JsonResponse
    {
        $row = $this->find($section);
        if ($row->published !== null) {
            throw ValidationException::withMessages(['status' => ['Despublica la sección antes de borrarla.']]);
        }
        $this->db()->table('landing_sections')->where('id', $row->id)->delete();
        $this->audit($request, 'platform.landing_section.delete', $row->id, ['type' => $row->type, 'name' => $row->name, 'draft' => self::decode($row->draft)], null, ['key' => $row->key]);

        // Sale del orden en borrador y del publicado (una sección borrada nunca estuvo publicada).
        $draft = PlatformSettings::get(LandingBlocksController::DRAFT);
        if ($draft && in_array($row->key, $draft['order'], true)) {
            $this->saveBlocks(self::without($draft, $row->key), $request);
        }
        $published = PlatformSettings::get(LandingBlocksController::KEY);
        if ($published && in_array($row->key, $published['order'], true)) {
            $this->saveBlocks(self::without($published, $row->key), $request, LandingBlocksController::KEY);
        }

        return response()->json(['deleted' => true]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:8192']], [
            'image.required' => 'Elige la imagen.', 'image.max' => 'La imagen supera los 8 MB.',
        ]);
        $name = Blog::storeImage($request->file('image'), LandingContent::IMAGE_DIR);
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_section.image', 'LandingSection', null, null, ['file' => $name], [], self::CONNECTION);

        return response()->json(['name' => $name, 'url' => self::imageUrl($name)], 201);
    }

    public static function imageUrl(string $name): string
    {
        return '/api/v1/public/landing/images/'.$name;
    }

    // ---- Textos fijos ----

    public function saveTexts(Request $request): JsonResponse
    {
        $data = $request->validate(['texts' => ['present', 'array']]);
        $after = LandingContent::cleanTexts($data['texts']);
        $before = PlatformSettings::get(self::TEXTS_DRAFT) ?? PlatformSettings::get(self::TEXTS) ?? [];
        if ($before != $after) {
            PlatformSettings::set(self::TEXTS_DRAFT, $after);
            PlatformAuditLogger::log($request->user()->id, 'platform.landing_texts.update', 'PlatformSettings', null, $before, $after, ['setting' => self::TEXTS_DRAFT], self::CONNECTION);
        }

        return response()->json(['draft' => self::dict($after), 'published' => self::dict(PlatformSettings::get(self::TEXTS))]);
    }

    public function publishTexts(Request $request): JsonResponse
    {
        $draft = PlatformSettings::get(self::TEXTS_DRAFT) ?? PlatformSettings::get(self::TEXTS) ?? [];
        $before = PlatformSettings::get(self::TEXTS) ?? [];
        PlatformSettings::set(self::TEXTS, $draft);
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_texts.publish', 'PlatformSettings', null, $before, $draft, ['setting' => self::TEXTS], self::CONNECTION);

        return response()->json(['draft' => self::dict($draft), 'published' => self::dict($draft)]);
    }

    public function discardTexts(Request $request): JsonResponse
    {
        $published = PlatformSettings::get(self::TEXTS) ?? [];
        $before = PlatformSettings::get(self::TEXTS_DRAFT) ?? [];
        PlatformSettings::set(self::TEXTS_DRAFT, $published);
        PlatformAuditLogger::log($request->user()->id, 'platform.landing_texts.discard', 'PlatformSettings', null, $before, $published, ['setting' => self::TEXTS_DRAFT], self::CONNECTION);

        return response()->json(['draft' => self::dict($published), 'published' => self::dict($published)]);
    }

    // ---- Publicar o descartar todo (editor en vivo) ----

    /**
     * «Publicar cambios»: el orden y los ocultos, los textos fijos y cada sección con cambios o sin
     * publicar. Una sección a la que le falta algo obligatorio no se publica y vuelve en «skipped».
     */
    public function publishAll(Request $request): JsonResponse
    {
        $published = 0;
        $skipped = [];

        $draftBlocks = PlatformSettings::get(LandingBlocksController::DRAFT);
        if ($draftBlocks !== null && $draftBlocks !== PlatformSettings::get(LandingBlocksController::KEY)) {
            $this->saveBlocks($draftBlocks, $request, LandingBlocksController::KEY);
            $published++;
        }

        $texts = PlatformSettings::get(self::TEXTS_DRAFT);
        if ($texts !== null && $texts != (PlatformSettings::get(self::TEXTS) ?? [])) {
            $this->publishTexts($request);
            $published++;
        }

        foreach ($this->db()->table('landing_sections')->orderBy('created_at')->get() as $row) {
            $draft = self::decode($row->draft);
            if ($row->published !== null && $draft == self::decode($row->published)) {
                continue;
            }
            try {
                $this->publish($row->id, $request);
                $published++;
            } catch (ValidationException $e) {
                $skipped[] = ['id' => $row->id, 'key' => $row->key, 'name' => $row->name, 'errors' => $e->errors()];
            }
        }

        return response()->json(['published' => $published, 'skipped' => $skipped]);
    }

    /** «Descartar cambios»: todo vuelve a lo publicado (las secciones nunca publicadas siguen como borrador). */
    public function discardAll(Request $request): JsonResponse
    {
        $published = PlatformSettings::get(LandingBlocksController::KEY);
        $draft = PlatformSettings::get(LandingBlocksController::DRAFT);
        if ($draft !== null && $draft !== $published) {
            // Las secciones que siguen existiendo y no estaban en el orden publicado vuelven a su lugar por omisión.
            $this->saveBlocks($published ?? ['order' => [], 'hidden' => []], $request);
        }
        $texts = PlatformSettings::get(self::TEXTS_DRAFT);
        if ($texts !== null && $texts != (PlatformSettings::get(self::TEXTS) ?? [])) {
            $this->discardTexts($request);
        }
        foreach ($this->db()->table('landing_sections')->whereNotNull('published')->get() as $row) {
            if (self::decode($row->draft) != self::decode($row->published)) {
                $this->discard($row->id, $request);
            }
        }

        return $this->index();
    }

    // ---- Lo que ve la landing ----

    /** Vista previa: borradores de secciones y textos. Solo con sesión de superadmin. */
    public function preview(): JsonResponse
    {
        $rows = $this->db()->table('landing_sections')->get();

        return response()->json([
            'preview' => true,
            'blocks' => $this->blocks(),
            'sections' => $rows->map(fn ($r) => ['key' => $r->key, 'type' => $r->type, 'content' => self::publicContent(self::decode($r->draft) ?? [])])->values(),
            'texts' => self::dict(PlatformSettings::get(self::TEXTS_DRAFT) ?? PlatformSettings::get(self::TEXTS)),
        ]);
    }

    /** Público: orden, secciones publicadas y textos publicados. */
    public function published(): JsonResponse
    {
        $rows = $this->db()->table('landing_sections')->whereNotNull('published')->get();

        return response()->json([
            'blocks' => PlatformSettings::get(LandingBlocksController::KEY),
            'sections' => $rows->map(fn ($r) => ['key' => $r->key, 'type' => $r->type, 'content' => self::publicContent(self::decode($r->published) ?? [])])->values(),
            'texts' => self::dict(PlatformSettings::get(self::TEXTS)),
        ]);
    }

    /** Lo que sale a la landing: la imagen como dirección y sin la marca interna de autorización. */
    private static function publicContent(array $content): array
    {
        unset($content['consent']);
        array_walk_recursive($content, function (&$value, $key) {
            if ($key === 'image' && is_string($value) && $value !== '') {
                $value = self::imageUrl($value);
            }
        });

        return $content;
    }

    public function image(string $name)
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}\.webp$/', $name), 404);
        $path = LandingContent::IMAGE_DIR.'/'.$name;
        abort_unless(Storage::disk(Blog::DISK)->exists($path), 404);

        return response(Storage::disk(Blog::DISK)->get($path), 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
