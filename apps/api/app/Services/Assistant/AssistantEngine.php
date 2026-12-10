<?php

namespace App\Services\Assistant;

/**
 * Quien entiende la pregunta. Recibe el texto y las consultas posibles (solo su descripción, sin
 * datos de la empresa) y devuelve cuál corresponde y con qué parámetros, o null si no entendió.
 *
 * No consulta la base ni ejecuta nada: la consulta elegida la corre el ERP con la sesión de la
 * persona, así que una pieza nueva (por ejemplo una IA) nunca ve más de lo que esa persona ve.
 */
interface AssistantEngine
{
    /**
     * @param  AssistantIntent[]  $intents  Todas las consultas, con o sin permiso (la elección se valida después).
     * @param  array<string, string>  $aliases  Palabras propias de la empresa: término => significado.
     * @return array{intent: string, code: ?string, name: ?string, score: int}|null
     */
    public function interpret(string $question, array $intents, array $aliases = []): ?array;
}
