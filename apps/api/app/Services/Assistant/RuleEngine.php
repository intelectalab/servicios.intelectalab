<?php

namespace App\Services\Assistant;

/**
 * El asistente sin IA: reconoce la pregunta por palabras clave, códigos y los sinónimos que la
 * empresa le enseñó. Cada consulta suma puntos por sus palabras: una frase completa 4, una palabra
 * completa 3, una palabra parecida (sin la última letra, "vencid" en "vencidas") 1. Gana la que más
 * suma, con un mínimo de 3 (al menos una palabra completa).
 */
final class RuleEngine implements AssistantEngine
{
    private const MIN_SCORE = 3;

    /** Palabras que no ayudan a reconocer la consulta ni forman parte de un nombre. */
    private const STOPWORDS = [
        'a', 'al', 'algo', 'cual', 'cuales', 'cuanto', 'cuanta', 'cuantos', 'cuantas', 'como', 'con', 'de', 'del', 'dame', 'dime', 'el', 'en',
        'es', 'esta', 'este', 'estan', 'hay', 'la', 'las', 'lo', 'los', 'me', 'mi', 'mis', 'muestrame', 'muestra', 'nos', 'para', 'por',
        'que', 'quiero', 'saber', 'se', 'su', 'sus', 'tengo', 'tiene', 'tienen', 'un', 'una', 'unos', 'va', 'van', 'ver', 'y', 'cliente',
        'clientes', 'empresa', 'proveedor', 'proveedores', 'datos', 'del', 'debe', 'deben', 'nos', 'adeuda', 'busca', 'buscar', 'favor', 'porfa',
    ];

    public function interpret(string $question, array $intents, array $aliases = []): ?array
    {
        $code = self::code($question);
        $text = self::applyAliases(self::normalize($question), $aliases);

        // Un código conocido decide la consulta (COT-, OT-, TKT-...).
        if ($code) {
            foreach ($intents as $intent) {
                if ($intent->codePrefix && str_starts_with($code, $intent->codePrefix.'-')) {
                    return ['intent' => $intent->key, 'code' => $code, 'name' => null, 'score' => 10];
                }
            }
        }

        $best = null;
        $bestScore = 0;
        $bestWords = [];
        foreach ($intents as $intent) {
            [$score, $words] = self::score($text, $intent->keywords);
            if ($score > $bestScore) {
                [$best, $bestScore, $bestWords] = [$intent, $score, $words];
            }
        }
        if (! $best || $bestScore < self::MIN_SCORE) {
            return null;
        }

        return [
            'intent' => $best->key,
            'code' => $best->needs === 'code' ? $code : null,
            'name' => $best->needs === 'name' ? self::remainder($text, $bestWords) : null,
            'score' => $bestScore,
        ];
    }

    /** Minúsculas, sin tildes ni signos. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $text = preg_replace('/[^a-z0-9\- ]+/', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /** El primer código de documento de la pregunta, en mayúsculas: "cot-2026-5" → "COT-2026-0005". */
    public static function code(string $text): ?string
    {
        if (! preg_match('/\b([A-Za-z]{2,4})[\s-]?(\d{4})-(\d{1,6})\b/', $text, $m)) {
            return null;
        }

        return strtoupper($m[1]).'-'.$m[2].'-'.str_pad($m[3], 4, '0', STR_PAD_LEFT);
    }

    /** Cambia los términos propios de la empresa por lo que significan (palabra completa). */
    private static function applyAliases(string $text, array $aliases): string
    {
        foreach ($aliases as $term => $meaning) {
            $term = self::normalize((string) $term);
            if ($term === '') {
                continue;
            }
            $text = preg_replace('/(?<![a-z0-9])'.preg_quote($term, '/').'(?![a-z0-9])/', self::normalize((string) $meaning), $text) ?? $text;
        }

        return $text;
    }

    /** @return array{0: int, 1: string[]} Puntaje y palabras de la pregunta que reconoció. */
    private static function score(string $text, array $keywords): array
    {
        $padded = " {$text} ";
        $words = explode(' ', $text);
        $score = 0;
        $used = [];
        foreach ($keywords as $keyword) {
            $weak = str_starts_with($keyword, '~');
            $keyword = self::normalize($weak ? substr($keyword, 1) : $keyword);
            if ($keyword === '') {
                continue;
            }
            if (str_contains($padded, " {$keyword} ")) {
                $score += $weak ? 1 : (str_contains($keyword, ' ') ? 4 : 3);
                $used[] = $keyword;

                continue;
            }
            if ($weak || str_contains($keyword, ' ') || strlen($keyword) < 5) {
                continue;
            }
            $stem = substr($keyword, 0, -1);
            foreach ($words as $word) {
                if (str_starts_with($word, $stem)) {
                    $score += 1;
                    $used[] = $word;
                    break;
                }
            }
        }

        return [$score, $used];
    }

    /**
     * El nombre buscado: la pregunta sin las frases de la consulta y sin palabras comunes al principio
     * ni al final ("Minera Los Andes" conserva su "Los"; "de Minera Prueba" pierde el "de").
     */
    private static function remainder(string $text, array $used): ?string
    {
        $padded = " {$text} ";
        usort($used, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($used as $phrase) {
            $padded = str_replace(" {$phrase} ", ' | ', $padded);
        }
        // Lo que sigue a la última frase reconocida suele ser el nombre; si no hay nada, lo que la precede.
        $parts = array_values(array_filter(array_map('trim', explode('|', $padded)), fn (string $part) => $part !== ''));
        $stop = array_flip(self::STOPWORDS);
        foreach (array_reverse($parts) as $part) {
            $words = explode(' ', $part);
            while ($words && isset($stop[$words[0]])) {
                array_shift($words);
            }
            while ($words && isset($stop[end($words)])) {
                array_pop($words);
            }
            $name = trim(implode(' ', $words));
            if (mb_strlen($name) >= 2) {
                return $name;
            }
        }

        return null;
    }
}
