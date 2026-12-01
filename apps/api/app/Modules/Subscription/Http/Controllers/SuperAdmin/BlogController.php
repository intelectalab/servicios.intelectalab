<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\Blog;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Consola → Blog: los superadmins escriben, publican (o programan) y despublican los artículos de la landing. */
class BlogController extends Controller
{
    private const FIELDS = ['id', 'slug', 'title', 'excerpt', 'tag', 'cover_image', 'body_html', 'author_name', 'reading_minutes', 'status', 'published_at', 'lock_version', 'created_at', 'updated_at'];

    public function index(): JsonResponse
    {
        $posts = Blog::db()->table('blog_posts')
            ->orderByRaw("CASE WHEN status = 'DRAFT' THEN 0 ELSE 1 END")
            ->orderByDesc('published_at')->orderByDesc('updated_at')
            ->get(['id', 'slug', 'title', 'excerpt', 'tag', 'cover_image', 'author_name', 'reading_minutes', 'status', 'published_at', 'updated_at']);

        return response()->json([
            'data' => $posts->map(fn ($p) => $this->row($p))->values(),
            'tags' => $posts->pluck('tag')->filter()->unique()->sort()->values(),
        ]);
    }

    public function show(string $post): JsonResponse
    {
        return response()->json($this->row($this->find($post), true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $id = (string) Str::uuid();
        $userId = $request->user()->id;
        Blog::db()->table('blog_posts')->insert([
            'id' => $id, 'slug' => $data['slug'] ?? Blog::slug($data['title']), ...$this->payload($data),
            'status' => 'DRAFT', 'created_by' => $userId, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.blog.create', $id, null, ['title' => $data['title']]);

        return response()->json($this->row($this->find($id), true), 201);
    }

    public function update(string $post, Request $request): JsonResponse
    {
        $current = $this->find($post);
        $data = $this->validated($request, $current->id);
        // Otra persona lo guardó mientras se editaba: no se pisan sus cambios.
        if (isset($data['lock_version']) && (int) $data['lock_version'] !== (int) $current->lock_version) {
            return response()->json(['message' => 'Otra persona guardó este artículo mientras lo editabas. Recarga para ver su versión.', 'code' => 'STALE_VERSION'], 409);
        }
        Blog::db()->table('blog_posts')->where('id', $current->id)->update([
            'slug' => $data['slug'] ?? $current->slug, ...$this->payload($data),
            'lock_version' => $current->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.blog.update', $current->id, ['title' => $current->title], ['title' => $data['title']]);

        return response()->json($this->row($this->find($current->id), true));
    }

    /** Publicar ahora o programar para una fecha (el artículo aparece en la landing desde esa fecha). */
    public function publish(string $post, Request $request): JsonResponse
    {
        $current = $this->find($post);
        $data = $request->validate(['published_at' => ['nullable', 'date']]);
        $missing = array_keys(array_filter([
            'excerpt' => trim((string) $current->excerpt) === '',
            'body_html' => trim(strip_tags((string) $current->body_html)) === '',
        ]));
        if ($missing) {
            throw ValidationException::withMessages(array_fill_keys($missing, ['Completa el resumen y el texto antes de publicar.']));
        }
        $at = isset($data['published_at']) ? \Illuminate\Support\Carbon::parse($data['published_at']) : now();
        Blog::db()->table('blog_posts')->where('id', $current->id)->update([
            'status' => 'PUBLISHED', 'published_at' => $at, 'lock_version' => $current->lock_version + 1,
            'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.blog.publish', $current->id, ['status' => $current->status], ['status' => 'PUBLISHED', 'published_at' => $at->toIso8601String()]);

        return response()->json($this->row($this->find($current->id), true));
    }

    public function unpublish(string $post, Request $request): JsonResponse
    {
        $current = $this->find($post);
        Blog::db()->table('blog_posts')->where('id', $current->id)->update([
            'status' => 'DRAFT', 'lock_version' => $current->lock_version + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
        ]);
        $this->audit($request, 'platform.blog.unpublish', $current->id, ['status' => $current->status], ['status' => 'DRAFT']);

        return response()->json($this->row($this->find($current->id), true));
    }

    /** Solo se borran borradores: un artículo publicado se despublica primero. */
    public function destroy(string $post, Request $request): JsonResponse
    {
        $current = $this->find($post);
        if ($current->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => ['Despublica el artículo antes de borrarlo.']]);
        }
        Blog::db()->table('blog_posts')->where('id', $current->id)->delete();
        $this->audit($request, 'platform.blog.delete', $current->id, ['title' => $current->title], null);

        return response()->json(['deleted' => true]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:8192']], [
            'image.required' => 'Elige la imagen.', 'image.max' => 'La imagen supera los 8 MB.',
        ]);
        $name = Blog::storeImage($request->file('image'));
        $this->audit($request, 'platform.blog.image', null, null, ['file' => $name]);

        return response()->json(['name' => $name, 'url' => Blog::imageUrl($name)], 201);
    }

    /** Suscriptores del boletín (para exportar y, cuando vuelva el correo, enviar). */
    public function subscribers(): JsonResponse
    {
        $rows = Blog::db()->table('newsletter_subscribers')->orderByDesc('created_at')
            ->get(['email', 'consent_at', 'unsubscribed_at', 'source', 'created_at']);

        return response()->json([
            'data' => $rows,
            'active' => $rows->whereNull('unsubscribed_at')->count(),
        ]);
    }

    private function validated(Request $request, ?string $exceptId = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'excerpt' => ['nullable', 'string', 'max:300'],
            'tag' => ['nullable', 'string', 'max:40'],
            'cover_image' => ['nullable', 'string', 'regex:/^[0-9a-f-]{36}\.(webp|jpg|png)$/'],
            'body_html' => ['nullable', 'string', 'max:300000'],
            'author_name' => ['nullable', 'string', 'max:120'],
            'lock_version' => ['nullable', 'integer'],
        ], [
            'title.required' => 'El título es obligatorio.',
            'slug.regex' => 'El enlace lleva solo minúsculas, números y guiones (p. ej. conciliacion-bancaria).',
            'excerpt.max' => 'El resumen tiene como máximo 300 caracteres.',
        ]);
        if (! empty($data['slug']) && Blog::db()->table('blog_posts')->where('slug', $data['slug'])->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists()) {
            throw ValidationException::withMessages(['slug' => ['Ya hay un artículo con ese enlace.']]);
        }

        return $data;
    }

    private function payload(array $data): array
    {
        $body = Blog::clean((string) ($data['body_html'] ?? ''));

        return [
            'title' => trim($data['title']),
            'excerpt' => trim((string) ($data['excerpt'] ?? '')),
            'tag' => trim((string) ($data['tag'] ?? '')) ?: null,
            'cover_image' => $data['cover_image'] ?? null,
            'body_html' => $body,
            'author_name' => trim((string) ($data['author_name'] ?? '')) ?: null,
            'reading_minutes' => Blog::readingMinutes($body),
        ];
    }

    private function find(string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $post = Blog::db()->table('blog_posts')->where('id', $id)->first(self::FIELDS);
        abort_unless($post, 404);

        return $post;
    }

    private function row(object $post, bool $full = false): array
    {
        $scheduled = $post->status === 'PUBLISHED' && $post->published_at && now()->lt($post->published_at);

        return [
            'id' => $post->id, 'slug' => $post->slug, 'title' => $post->title, 'excerpt' => $post->excerpt, 'tag' => $post->tag,
            'cover_image' => $post->cover_image, 'cover' => Blog::imageUrl($post->cover_image), 'author_name' => $post->author_name,
            'reading_minutes' => (int) $post->reading_minutes, 'status' => $scheduled ? 'SCHEDULED' : $post->status,
            'published_at' => $post->published_at, 'updated_at' => $post->updated_at,
            ...($full ? ['body_html' => $post->body_html, 'lock_version' => (int) $post->lock_version] : []),
        ];
    }

    private function audit(Request $request, string $action, ?string $id, ?array $before, ?array $after): void
    {
        PlatformAuditLogger::log($request->user()->id, $action, 'BlogPost', $id, $before, $after, [], Blog::CONNECTION);
    }
}
