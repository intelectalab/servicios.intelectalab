<?php

namespace App\Services\Assistant;

use Throwable;

/**
 * Responde una pregunta: el motor elige la consulta, aquí se comprueba que la persona pueda usarla
 * y se ejecuta. Tipos de respuesta:
 * - answer: la tarjeta con los datos; denied: la consulta existe, pero no está en su rol o plan;
 * - unknown: no se entendió (la web busca entonces en el manual); greeting y capabilities.
 */
final class Assistant
{
    private const GREETING = '/^(hola|holi|hey|buenas|buenos dias|buenas tardes|buenas noches|saludos|que tal|gracias|ok|listo)( [a-z]+)?$/';

    /** "¿Cómo creo...?", "¿Dónde veo...?": se responde con el manual, no con datos ("¿cómo va...?" sí son datos). */
    private const HOW_TO = '/^(como|donde|que pasos|pasos para|puedo)\b(?! (va|van|vamos|esta|estan|anda|andan)\b)/';

    private const CAPABILITIES = '/\b(ayuda|ayudame|que puedes hacer|que sabes hacer|que haces|como funcionas|que te puedo preguntar|opciones)\b/';

    public static function engine(): AssistantEngine
    {
        $engine = (string) config('assistant.engine', 'rules');

        return $engine !== 'rules' && class_exists($engine) && is_subclass_of($engine, AssistantEngine::class) ? app($engine) : new RuleEngine;
    }

    /**
     * @param  AssistantIntent[]  $intents
     * @param  array<string, string>  $aliases
     * @return array{kind: string, intent: ?string, card?: array, lock?: string, suggestions?: string[]}
     */
    public static function respond(string $question, array $intents, array $aliases = []): array
    {
        $text = RuleEngine::normalize($question);
        if ($text === '' || preg_match(self::GREETING, $text)) {
            return ['kind' => 'greeting', 'intent' => null, 'suggestions' => self::suggestions($intents)];
        }
        if (preg_match(self::CAPABILITIES, $text)) {
            return ['kind' => 'capabilities', 'intent' => null, 'card' => self::capabilities($intents)];
        }

        if (preg_match(self::HOW_TO, $text) && ! RuleEngine::code($question)) {
            return ['kind' => 'unknown', 'intent' => null, 'how_to' => true, 'suggestions' => self::suggestions($intents)];
        }

        try {
            $match = self::engine()->interpret($question, $intents, $aliases);
        } catch (Throwable $e) {
            report($e);
            $match = null;
        }
        $intent = $match ? collect($intents)->firstWhere('key', $match['intent']) : null;
        if (! $intent) {
            return ['kind' => 'unknown', 'intent' => null, 'suggestions' => self::suggestions($intents)];
        }
        if (! $intent->allowed()) {
            return ['kind' => 'denied', 'intent' => $intent->key, 'lock' => $intent->lock, 'card' => TenantIntents::card($intent->title,
                $intent->lock === 'plan' ? 'Ese módulo no está en el plan de tu empresa.' : 'Eso no está en tu rol. Si lo necesitas, pídeselo al administrador de tu empresa.')];
        }

        return ['kind' => 'answer', 'intent' => $intent->key, 'card' => ($intent->answer)(['code' => $match['code'], 'name' => $match['name']])];
    }

    /** Preguntas de ejemplo de las consultas que la persona puede usar, en el orden del catálogo. */
    public static function suggestions(array $intents, int $limit = 4): array
    {
        return collect($intents)->filter(fn (AssistantIntent $i) => $i->allowed() && ! $i->codePrefix)
            ->flatMap(fn (AssistantIntent $i) => $i->examples)->take($limit)->values()->all();
    }

    private static function capabilities(array $intents): array
    {
        $allowed = collect($intents)->filter(fn (AssistantIntent $i) => $i->allowed());

        return TenantIntents::card('Lo que puedo responderte', 'Pregúntame con tus palabras. También busco en el manual cómo hacer algo en el sistema.',
            $allowed->map(fn (AssistantIntent $i) => TenantIntents::item($i->title, 'Ej.: '.($i->examples[0] ?? ''), null, null, null))->values()->all());
    }
}
