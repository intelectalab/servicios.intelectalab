<?php

namespace App\Modules\Subscription\Support;

use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Blog de la landing: limpieza del HTML que manda el editor, enlace (slug), tiempo de lectura e
 * imágenes. Las tablas son de la plataforma y se usan con la conexión de la consola.
 */
class Blog
{
    public const CONNECTION = PlatformDashboardController::CONNECTION;

    /** Las imágenes del blog: en el disco del servidor (entran en el respaldo), servidas por la API. */
    public const DISK = 'local';

    public const DIR = 'blog';

    /** Etiquetas y atributos que se conservan del editor; todo lo demás se quita (también estilos pegados). */
    private const TAGS = [
        'p' => [], 'h2' => [], 'h3' => [], 'strong' => [], 'em' => [], 'u' => [], 's' => [], 'code' => [], 'pre' => [],
        'blockquote' => [], 'ul' => [], 'ol' => [], 'li' => [], 'br' => [], 'hr' => [],
        'a' => ['href'], 'img' => ['src', 'alt'],
    ];

    public static function db()
    {
        return DB::connection(self::CONNECTION);
    }

    /** HTML seguro: solo las etiquetas del editor, enlaces http(s)/mailto e imágenes del propio blog. */
    public static function clean(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="blog-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        $root = $doc->getElementById('blog-root');
        if (! $root) {
            return '';
        }
        self::walk($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'svg', 'math', 'template'], true)) {
                $node->removeChild($child);

                continue;
            }
            // h1 del editor baja a h2 (el título del artículo es el h1 de la página); div y span se desarman.
            if ($tag === 'h1' || $tag === 'h4' || $tag === 'h5' || $tag === 'h6') {
                $child = self::rename($child, $tag === 'h1' ? 'h2' : 'h3');
                $tag = $child->tagName;
            }
            if (! isset(self::TAGS[$tag])) {
                self::walk($child);
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                if (! in_array($attr->name, self::TAGS[$tag], true)) {
                    $child->removeAttribute($attr->name);
                }
            }
            if ($tag === 'a') {
                $href = trim($child->getAttribute('href'));
                if (! preg_match('#^(https?://|mailto:|/)#i', $href) || str_starts_with($href, '//')) {
                    $child->removeAttribute('href');
                } else {
                    $child->setAttribute('href', $href);
                    if (preg_match('#^https?://#i', $href)) {
                        $child->setAttribute('target', '_blank');
                        $child->setAttribute('rel', 'noopener noreferrer nofollow');
                    }
                }
            }
            if ($tag === 'img') {
                $src = trim($child->getAttribute('src'));
                // Solo imágenes subidas al blog (no se cargan imágenes de otros sitios).
                if (! preg_match('#^/api/v1/public/blog/images/[0-9a-f-]{36}\.(webp|jpg|png)$#', $src)) {
                    $node->removeChild($child);

                    continue;
                }
                $child->setAttribute('alt', Str::limit(trim($child->getAttribute('alt')), 200, ''));
                $child->setAttribute('loading', 'lazy');
            }
            self::walk($child);
        }
    }

    private static function rename(\DOMElement $el, string $tag): \DOMElement
    {
        $new = $el->ownerDocument->createElement($tag);
        while ($el->firstChild) {
            $new->appendChild($el->firstChild);
        }
        $el->parentNode->replaceChild($new, $el);

        return $new;
    }

    /** Minutos de lectura: unas 200 palabras por minuto, al menos 1. */
    public static function readingMinutes(string $html): int
    {
        $words = str_word_count(strip_tags(str_replace('<', ' <', $html)), 0, 'áéíóúÁÉÍÓÚñÑüÜ0123456789');

        return max(1, min(240, (int) ceil($words / 200)));
    }

    /** Enlace del artículo a partir del título, único (agrega -2, -3… si ya existe). */
    public static function slug(string $title, ?string $exceptId = null): string
    {
        $base = Str::limit(Str::slug($title), 100, '') ?: 'articulo';
        $base = trim($base, '-');
        $slug = $base;
        for ($n = 2; self::db()->table('blog_posts')->where('slug', $slug)->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /** Guarda una imagen reducida a tamaño web (máx. 1600 px de ancho) en WebP. Devuelve el nombre del archivo. */
    public static function storeImage(UploadedFile $file, string $dir = self::DIR): string
    {
        $info = @getimagesize($file->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['image' => ['Sube una imagen JPG, PNG o WebP.']]);
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file->getRealPath()),
            IMAGETYPE_PNG => @imagecreatefrompng($file->getRealPath()),
            default => @imagecreatefromwebp($file->getRealPath()),
        };
        if (! $src) {
            throw ValidationException::withMessages(['image' => ['La imagen no se pudo leer.']]);
        }
        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1, 1600 / max(1, $w));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagewebp($dst, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        $name = Str::uuid().'.webp';
        Storage::disk(self::DISK)->put($dir.'/'.$name, $bytes);

        return $name;
    }

    public static function imageUrl(?string $name): ?string
    {
        return $name ? '/api/v1/public/blog/images/'.$name : null;
    }

    /** Lo que se publica de un artículo (sin datos internos). */
    public static function publicRow(object $post, bool $withBody = false): array
    {
        return [
            'slug' => $post->slug, 'title' => $post->title, 'excerpt' => $post->excerpt, 'tag' => $post->tag,
            'cover' => self::imageUrl($post->cover_image), 'author' => $post->author_name,
            'reading_minutes' => (int) $post->reading_minutes, 'published_at' => $post->published_at,
            ...($withBody ? ['body_html' => $post->body_html] : []),
        ];
    }
}
