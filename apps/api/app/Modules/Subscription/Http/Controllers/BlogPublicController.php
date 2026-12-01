<?php

namespace App\Modules\Subscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\Blog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Blog público (landing, /blog y cada artículo) y el boletín. Sin sesión. */
class BlogPublicController extends Controller
{
    /** Consentimiento que acepta quien se suscribe (Ley 29733); se guarda tal cual con la fecha. */
    public const CONSENT = 'Acepto recibir el boletín mensual de IntelectaERP y que mi correo se use solo para eso. Puedo darme de baja cuando quiera.';

    private function visible()
    {
        return Blog::db()->table('blog_posts')->where('status', 'PUBLISHED')->where('published_at', '<=', now());
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['tag' => ['nullable', 'string', 'max:40'], 'limit' => ['nullable', 'integer', 'min:1', 'max:24'], 'page' => ['nullable', 'integer', 'min:1']]);
        $limit = $data['limit'] ?? 12;
        $query = $this->visible()->when($data['tag'] ?? null, fn ($q, $tag) => $q->where('tag', $tag))->orderByDesc('published_at');
        $page = $query->paginate($limit, ['slug', 'title', 'excerpt', 'tag', 'cover_image', 'author_name', 'reading_minutes', 'published_at'], 'page', $data['page'] ?? 1);

        return response()->json([
            'data' => collect($page->items())->map(fn ($p) => Blog::publicRow($p))->values(),
            'tags' => $this->visible()->whereNotNull('tag')->distinct()->orderBy('tag')->pluck('tag'),
            'total' => $page->total(), 'last_page' => $page->lastPage(), 'page' => $page->currentPage(),
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        abort_unless(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug), 404);
        $post = $this->visible()->where('slug', $slug)->first();
        abort_unless($post, 404);
        $related = $this->visible()->where('slug', '!=', $slug)
            ->orderByRaw('CASE WHEN tag = ? THEN 0 ELSE 1 END', [$post->tag])->orderByDesc('published_at')->limit(3)
            ->get(['slug', 'title', 'excerpt', 'tag', 'cover_image', 'author_name', 'reading_minutes', 'published_at']);

        return response()->json([...Blog::publicRow($post, true), 'related' => $related->map(fn ($p) => Blog::publicRow($p))->values()]);
    }

    public function image(string $name)
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}\.(webp|jpg|png)$/', $name), 404);
        $path = Blog::DIR.'/'.$name;
        abort_unless(Storage::disk(Blog::DISK)->exists($path), 404);
        $mime = str_ends_with($name, '.png') ? 'image/png' : (str_ends_with($name, '.jpg') ? 'image/jpeg' : 'image/webp');

        return response(Storage::disk(Blog::DISK)->get($path), 200, [
            'Content-Type' => $mime,
            // El nombre es único por imagen: el navegador la guarda un año.
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'consent' => ['accepted'],
            // Campo oculto: si viene lleno, es un robot.
            'website' => ['nullable', 'max:0'],
        ], [
            'email.required' => 'Escribe tu correo.', 'email.email' => 'Ese correo no es válido.',
            'consent.accepted' => 'Marca la casilla para aceptar recibir el boletín.', 'website.max' => 'No se pudo registrar.',
        ]);
        $email = mb_strtolower(trim($data['email']));
        $row = Blog::db()->table('newsletter_subscribers')->where('email', $email)->first();
        if (! $row) {
            Blog::db()->table('newsletter_subscribers')->insert([
                'id' => (string) Str::uuid(), 'email' => $email, 'consent_text' => self::CONSENT, 'consent_at' => now(),
                'unsubscribe_token' => Str::random(48), 'source' => 'landing', 'created_at' => now(),
            ]);
        } elseif ($row->unsubscribed_at) {
            Blog::db()->table('newsletter_subscribers')->where('id', $row->id)->update([
                'unsubscribed_at' => null, 'consent_text' => self::CONSENT, 'consent_at' => now(), 'unsubscribe_token' => Str::random(48),
            ]);
        }

        // La misma respuesta exista o no el correo: no se revela quién está suscrito.
        return response()->json(['message' => 'Listo: recibirás el boletín una vez al mes.'], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:48']]);
        $updated = Blog::db()->table('newsletter_subscribers')->where('unsubscribe_token', $data['token'])->whereNull('unsubscribed_at')
            ->update(['unsubscribed_at' => now()]);

        return response()->json(['message' => $updated ? 'Te diste de baja del boletín.' : 'Este enlace ya no está activo: no recibirás más el boletín.']);
    }
}
