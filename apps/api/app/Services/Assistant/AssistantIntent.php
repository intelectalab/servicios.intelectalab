<?php

namespace App\Services\Assistant;

use Closure;

/**
 * Una consulta de solo lectura que el asistente sabe responder.
 *
 * - keywords: palabras o frases que la reconocen; con "~" delante cuentan poco (palabras comunes).
 * - codePrefix: si la pregunta trae un código con ese prefijo (COT-2026-0005), es esta consulta.
 * - needs: "code" o "name" cuando la respuesta necesita un código o el nombre de un cliente.
 * - lock: null si la persona puede usarla; "role" sin el permiso; "plan" sin el módulo.
 * - answer: recibe ['code' => ?, 'name' => ?] y devuelve la tarjeta de respuesta.
 */
final class AssistantIntent
{
    /**
     * @param  string[]  $keywords
     * @param  string[]  $examples
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly array $keywords,
        public readonly array $examples,
        public readonly ?string $lock,
        public readonly Closure $answer,
        public readonly ?string $codePrefix = null,
        public readonly ?string $needs = null,
        public readonly ?string $href = null,
    ) {}

    public function allowed(): bool
    {
        return $this->lock === null;
    }
}
