<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Quién entiende las preguntas del asistente
    |--------------------------------------------------------------------------
    | rules: palabras clave y sinónimos de la empresa (sin costo y sin enviar datos a terceros).
    | Otra pieza (por ejemplo una IA) solo tiene que cumplir App\Services\Assistant\AssistantEngine:
    | recibe la pregunta y las consultas posibles, y elige una. Nunca toca la base de datos: la
    | consulta la ejecuta el ERP con la sesión de la persona, sus permisos y su alcance.
    */
    'engine' => env('ASSISTANT_ENGINE', 'rules'),
];
