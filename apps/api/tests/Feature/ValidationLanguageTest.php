<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * Mensajes de validación en castellano. Sin `lang/es/validation.php` un campo que no trae su
 * propio mensaje le responde al usuario en inglés, y eso se ve en pantalla.
 *
 * Esta prueba falla si alguien cambia el idioma por omisión, borra el archivo, o agrega una regla
 * sin traducir las que el sistema usa de verdad.
 */
class ValidationLanguageTest extends TestCase
{
    /** Las reglas que el código usa con más frecuencia. Si falta una, el mensaje sale en inglés. */
    private const RULES = [
        'required', 'string', 'date', 'email', 'uuid', 'boolean', 'file', 'in', 'numeric',
        'decimal', 'array', 'integer', 'url', 'regex', 'timezone', 'present', 'distinct',
        'image', 'accepted', 'different', 'date_format', 'current_password', 'unique',
        'exists', 'digits', 'prohibited', 'confirmed', 'ip', 'after', 'before',
        'after_or_equal', 'before_or_equal', 'starts_with', 'multiple_of', 'lowercase', 'uppercase',
    ];

    /** Las que cambian según el tipo del campo. */
    private const SIZED = ['min', 'max', 'between', 'size', 'gt', 'gte', 'lt', 'lte'];

    public function test_el_idioma_por_omision_es_castellano(): void
    {
        $this->assertSame('es', config('app.locale'));
        // El respaldo se queda en inglés a propósito: mejor el texto de Laravel que la clave cruda.
        $this->assertSame('en', config('app.fallback_locale'));
    }

    public function test_las_reglas_que_se_usan_estan_traducidas(): void
    {
        foreach (self::RULES as $rule) {
            $message = Lang::get("validation.{$rule}", [], 'es');
            $this->assertIsString($message, "La regla {$rule} no tiene un mensaje de texto.");
            $this->assertNotSame("validation.{$rule}", $message, "Falta traducir la regla {$rule}: el mensaje saldría en inglés.");
        }
    }

    public function test_las_reglas_por_tipo_estan_traducidas_en_sus_cuatro_formas(): void
    {
        foreach (self::SIZED as $rule) {
            foreach (['numeric', 'string', 'file', 'array'] as $type) {
                $message = Lang::get("validation.{$rule}.{$type}", [], 'es');
                $this->assertIsString($message, "La regla {$rule}.{$type} no tiene un mensaje de texto.");
                $this->assertNotSame("validation.{$rule}.{$type}", $message, "Falta traducir {$rule}.{$type}.");
            }
        }
    }

    /** El mensaje tiene que salir armado, con el nombre del campo puesto. */
    public function test_el_mensaje_sale_en_castellano_y_con_el_nombre_del_campo(): void
    {
        $validator = validator(['amount' => 'esto no es un número'], ['amount' => ['required', 'numeric']]);

        $this->assertTrue($validator->fails());
        $message = $validator->errors()->first('amount');
        $this->assertSame('El importe tiene que ser un número.', $message);
    }

    /** Un campo obligatorio que no vino. */
    public function test_un_campo_que_falta_lo_dice_en_castellano(): void
    {
        $validator = validator([], ['tax_identifier' => ['required']]);

        $this->assertTrue($validator->fails());
        $this->assertSame('Falta el RUC.', $validator->errors()->first('tax_identifier'));
    }

    /** Ningún mensaje puede quedar con un marcador que Laravel no sabe reemplazar. */
    public function test_ningun_mensaje_tiene_marcadores_raros(): void
    {
        $known = ['attribute', 'Attribute', 'other', 'Other', 'value', 'values', 'date', 'format', 'min', 'max', 'size', 'digits', 'decimal', 'input'];
        $bad = [];

        $walk = function (array $node, string $path) use (&$walk, $known, &$bad) {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $walk($value, "{$path}.{$key}");

                    continue;
                }
                preg_match_all('/:([A-Za-z_]+)/', (string) $value, $matches);
                foreach ($matches[1] as $placeholder) {
                    if (! in_array($placeholder, $known, true)) {
                        $bad[] = "{$path}.{$key} usa :{$placeholder}";
                    }
                }
            }
        };
        $walk(require lang_path('es/validation.php'), 'validation');

        $this->assertSame([], $bad, "Hay marcadores que Laravel no reemplaza:\n".implode("\n", $bad));
    }
}
