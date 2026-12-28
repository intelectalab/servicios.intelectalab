<?php

namespace App\Modules\Subscription\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Contenido editable de la landing: los modelos de sección y los textos fijos.
 *
 * Cada modelo es una lista cerrada de campos. Lo que llega de la consola se recorre con esa lista:
 * lo que no está en ella se descarta, cada texto se recorta y se limita, y no se acepta HTML salvo
 * en el texto libre, que pasa por el mismo saneado del blog. Los enlaces solo pueden ser https,
 * mailto, una ruta del sitio o un ancla; las imágenes, solo las subidas a la landing; el video,
 * solo un identificador de YouTube o Vimeo (la landing arma la dirección del reproductor).
 *
 * Un borrador se guarda aunque falten datos; para publicar se exige lo marcado como obligatorio
 * (en castellano: el inglés es opcional y, si falta, se muestra el castellano).
 */
class LandingContent
{
    public const IMAGE_DIR = 'landing';

    /** Tope de secciones nuevas (más los 15 bloques fijos, el orden admite 60 claves). */
    public const MAX_SECTIONS = 30;

    public const TYPES = ['text_image', 'cards', 'testimonials', 'faq', 'cta', 'logos', 'video', 'rich'];

    public const BACKGROUNDS = ['white', 'sand', 'blue', 'navy'];

    public const BUTTON_ACTIONS = ['none', 'demo', 'register', 'link'];

    /** Íconos que se pueden elegir para las tarjetas (Material Symbols). Al agregar uno: node scripts/iconos-landing.mjs en apps/web. */
    public const ICONS = [
        'bolt', 'verified', 'shield', 'lock', 'savings', 'payments', 'receipt', 'account_balance', 'monitoring', 'trending_up',
        'schedule', 'timer', 'engineering', 'build', 'inventory_2', 'local_shipping', 'support_agent', 'groups', 'handshake',
        'workspace_premium', 'rocket_launch', 'cloud_done', 'sync_alt', 'description', 'fact_check', 'insights', 'speed',
        'task_alt', 'school', 'lan', 'devices', 'star', 'thumb_up', 'eco', 'public', 'calendar_month',
    ];

    /**
     * Campos de cada modelo. Tipos: text (castellano e inglés, sin HTML), rich (HTML saneado),
     * image, enum, icon, bool, button, video y list (elementos con sus propios campos).
     * 'req' = obligatorio para publicar.
     */
    public static function schema(string $type): array
    {
        $kicker = ['text', 60];
        $title = ['text', 160, 'req'];

        return match ($type) {
            'text_image' => [
                'kicker' => $kicker, 'title' => $title, 'body' => ['text', 2000], 'button' => ['button'],
                'image' => ['image', 'req'], 'image_alt' => ['text', 160], 'side' => ['enum', ['left', 'right']],
            ],
            'cards' => [
                'kicker' => $kicker, 'title' => $title, 'subtitle' => ['text', 400],
                'items' => ['list', 2, 6, ['icon' => ['icon'], 'title' => ['text', 80, 'req'], 'text' => ['text', 300]]],
            ],
            'testimonials' => [
                'kicker' => $kicker, 'title' => $title,
                'items' => ['list', 1, 6, ['quote' => ['text', 600, 'req'], 'name' => ['text', 120, 'req'], 'detail' => ['text', 160]]],
                'consent' => ['bool', 'req'],
            ],
            'faq' => [
                'kicker' => $kicker, 'title' => $title,
                'items' => ['list', 1, 12, ['q' => ['text', 200, 'req'], 'a' => ['text', 1200, 'req']]],
            ],
            'cta' => [
                'title' => $title, 'text' => ['text', 400], 'button' => ['button', 'req'], 'button2' => ['button'],
            ],
            'logos' => [
                'kicker' => $kicker, 'title' => ['text', 160],
                'items' => ['list', 1, 16, ['image' => ['image', 'req'], 'name' => ['text', 80, 'req']]],
                'consent' => ['bool', 'req'],
            ],
            'video' => [
                'kicker' => $kicker, 'title' => $title, 'text' => ['text', 400], 'video' => ['video', 'req'],
            ],
            'rich' => [
                'kicker' => $kicker, 'title' => ['text', 160], 'html' => ['rich', 20000, 'req'],
            ],
            default => throw ValidationException::withMessages(['type' => ['Ese modelo de sección no existe.']]),
        };
    }

    /** Contenido vacío de un modelo nuevo (con un ejemplo de elementos para que la vista previa no quede en blanco). */
    public static function blank(string $type): array
    {
        $content = self::clean($type, ['background' => $type === 'cta' ? 'navy' : 'white'], false);
        if (isset(self::schema($type)['items'])) {
            [, $min] = self::schema($type)['items'];
            $content['items'] = array_map(fn () => self::cleanFields(self::schema($type)['items'][3], [], false, 'items'), range(1, $min));
        }

        return $content;
    }

    /**
     * Contenido limpio de un modelo. $strict exige lo obligatorio (al publicar).
     *
     * @throws ValidationException
     */
    public static function clean(string $type, array $input, bool $strict): array
    {
        $out = ['background' => in_array($input['background'] ?? null, self::BACKGROUNDS, true) ? $input['background'] : 'white'];

        return $out + self::cleanFields(self::schema($type), $input, $strict, '');
    }

    private static function cleanFields(array $fields, array $input, bool $strict, string $path): array
    {
        $out = [];
        $errors = [];
        foreach ($fields as $name => $spec) {
            $at = ltrim("{$path}.{$name}", '.');
            try {
                $out[$name] = self::cleanField($spec, $input[$name] ?? null, $strict, $at);
            } catch (ValidationException $e) {
                $errors += $e->errors();
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private static function cleanField(array $spec, mixed $value, bool $strict, string $at): mixed
    {
        $kind = $spec[0];
        $required = in_array('req', $spec, true);

        switch ($kind) {
            case 'text':
            case 'rich':
                $pair = is_array($value) ? $value : [];
                $result = [];
                foreach (['es', 'en'] as $lang) {
                    $text = is_string($pair[$lang] ?? null) ? $pair[$lang] : '';
                    $text = $kind === 'rich' ? Blog::clean($text) : self::plain($text);
                    if (mb_strlen($text) > $spec[1]) {
                        throw ValidationException::withMessages([$at => ["Este texto no debe pasar de {$spec[1]} caracteres."]]);
                    }
                    $result[$lang] = $text;
                }
                if ($strict && $required && self::isBlank($result['es'], $kind)) {
                    throw ValidationException::withMessages([$at => ['Escribe este texto en castellano para publicar.']]);
                }

                return $result;

            case 'image':
                $name = is_string($value) ? trim($value) : '';
                if ($name === '') {
                    if ($strict && $required) {
                        throw ValidationException::withMessages([$at => ['Sube la imagen para publicar.']]);
                    }

                    return null;
                }
                if (! preg_match('/^[0-9a-f-]{36}\.webp$/', $name) || ! Storage::disk(Blog::DISK)->exists(self::IMAGE_DIR.'/'.$name)) {
                    throw ValidationException::withMessages([$at => ['La imagen no es una de las subidas a la landing.']]);
                }

                return $name;

            case 'enum':
                return in_array($value, $spec[1], true) ? $value : $spec[1][0];

            case 'icon':
                return in_array($value, self::ICONS, true) ? $value : self::ICONS[0];

            case 'bool':
                $on = $value === true;
                if ($strict && $required && ! $on) {
                    throw ValidationException::withMessages([$at => ['Confirma la autorización del cliente para publicar.']]);
                }

                return $on;

            case 'button':
                $button = is_array($value) ? $value : [];
                $action = in_array($button['action'] ?? null, self::BUTTON_ACTIONS, true) ? $button['action'] : 'none';
                $label = self::cleanField(['text', 40], $button['label'] ?? null, false, "{$at}.label");
                $url = self::plain(is_string($button['url'] ?? null) ? $button['url'] : '');
                if ($action === 'link') {
                    if (! self::safeUrl($url)) {
                        throw ValidationException::withMessages(["{$at}.url" => ['El enlace debe empezar con https://, mailto:, / (una página del sitio) o # (una sección).']]);
                    }
                } else {
                    $url = '';
                }
                if ($strict && ($required || $action !== 'none')) {
                    if ($action === 'none') {
                        throw ValidationException::withMessages(["{$at}.action" => ['Elige qué hace el botón para publicar.']]);
                    }
                    if ($label['es'] === '') {
                        throw ValidationException::withMessages(["{$at}.label" => ['Escribe el texto del botón en castellano para publicar.']]);
                    }
                }

                return ['action' => $action, 'label' => $label, 'url' => $url];

            case 'video':
                $video = self::video($value);
                if ($video === false) {
                    throw ValidationException::withMessages([$at => ['Pega un enlace de YouTube o de Vimeo.']]);
                }
                if ($video === null && $strict && $required) {
                    throw ValidationException::withMessages([$at => ['Elige el video para publicar.']]);
                }

                return $video;

            case 'list':
                [, $min, $max, $fields] = $spec;
                $items = is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
                if (count($items) > $max) {
                    throw ValidationException::withMessages([$at => ["Como máximo {$max} elementos."]]);
                }
                if ($strict && count($items) < $min) {
                    throw ValidationException::withMessages([$at => [$min === 1 ? 'Agrega al menos un elemento para publicar.' : "Agrega al menos {$min} elementos para publicar."]]);
                }

                return array_map(fn ($item, $i) => self::cleanFields($fields, $item, $strict, "{$at}.{$i}"), $items, array_keys($items));
        }

        return null;
    }

    /** Texto sin HTML ni caracteres de control (se conservan los saltos de línea), sin espacios sobrantes. */
    public static function plain(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text) ?? '';

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
    }

    private static function isBlank(string $text, string $kind): bool
    {
        return trim($kind === 'rich' ? html_entity_decode(strip_tags($text)) : $text) === '';
    }

    public static function safeUrl(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > 300 || preg_match('/[\s"\'<>`\\\\]/', $url)) {
            return false;
        }

        return (bool) preg_match('#^(https://[a-z0-9.-]+(:\d+)?(/.*)?|mailto:[^@]+@[^@]+|/(?!/).*|\#[a-z0-9-]{1,60})$#i', $url);
    }

    /**
     * Video de YouTube o Vimeo a partir de un enlace (o de lo ya guardado). null = sin video;
     * false = el enlace no es de YouTube ni de Vimeo.
     */
    public static function video(mixed $value): array|null|false
    {
        if (is_array($value) && isset($value['provider'], $value['id']) && ! isset($value['url'])) {
            $value = $value['provider'] === 'youtube' ? "https://youtu.be/{$value['id']}" : ($value['provider'] === 'vimeo' ? "https://vimeo.com/{$value['id']}" : '');
        } elseif (is_array($value)) {
            $value = $value['url'] ?? '';
        }
        $url = is_string($value) ? trim($value) : '';
        if ($url === '') {
            return null;
        }
        if (preg_match('#^https://(www\.|m\.)?(youtube\.com/(watch\?(.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})([?&\#].*)?$#', $url, $m)) {
            return ['provider' => 'youtube', 'id' => $m[5]];
        }
        if (preg_match('#^https://(www\.|player\.)?vimeo\.com/(video/)?(\d{6,12})([/?\#].*)?$#', $url, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[3]];
        }

        return false;
    }

    /**
     * Textos fijos editables: {clave: {es, en}}. Se quitan los vacíos; la landing ignora las claves
     * que no conoce (y la consola solo ofrece las suyas).
     *
     * @throws ValidationException
     */
    public static function cleanTexts(array $input): array
    {
        if (count($input) > 200) {
            throw ValidationException::withMessages(['texts' => ['Demasiados textos.']]);
        }
        $out = [];
        foreach ($input as $key => $pair) {
            if (! is_string($key) || ! preg_match('/^[a-z0-9]+(\.[a-z0-9-]+){1,2}$/', $key) || strlen($key) > 60) {
                throw ValidationException::withMessages(['texts' => ["La clave «{$key}» no es válida."]]);
            }
            $clean = self::cleanField(['text', 600], $pair, false, "texts.{$key}");
            if ($clean['es'] !== '' || $clean['en'] !== '') {
                $out[$key] = $clean;
            }
        }
        ksort($out);

        return $out;
    }
}
