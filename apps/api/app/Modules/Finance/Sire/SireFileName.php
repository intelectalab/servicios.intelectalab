<?php

namespace App\Modules\Finance\Sire;

/**
 * Nombre del archivo del SIRE.
 *
 * Esto sí está comprobado posición por posición, y es lo más fácil de equivocar: la SUNAT rechaza
 * el archivo por un solo dígito mal puesto, sin decir cuál.
 *
 *   posiciones 1-2    LE          identificador fijo de libro electrónico
 *   posiciones 3-13   RUC         11 dígitos
 *   posiciones 14-17  AAAA        año del periodo
 *   posiciones 18-19  MM          mes del periodo
 *   posiciones 20-21  DD          día: siempre 00 en estos registros
 *   posiciones 22-27  LLLLLL      libro: 140400 el RVIE, 080400 el RCE
 *   posiciones 28-29  OO          oportunidad: 01 acepta, 02 reemplaza, 03 ajustes posteriores
 *   posición   30     I           indicador de operaciones: 1 con movimiento, 0 sin movimiento
 *   posición   31     C           indicador de contenido: 1 con información, 0 vacío
 *   posición   32     M           indicador de moneda: 1 soles, 2 otra
 *   posición   33     G           generado por el SIRE: 2
 *   posiciones 34-35  NN          correlativo de ajustes posteriores; vacío en un reemplazo
 */
class SireFileName
{
    public const BOOKS = ['RVIE' => '140400', 'RCE' => '080400'];

    /** Oportunidad de presentación => texto visible. */
    public const OPPORTUNITIES = [
        '01' => 'Acepta la propuesta de la SUNAT',
        '02' => 'Reemplaza la propuesta',
        '03' => 'Ajustes posteriores',
    ];

    /**
     * @param  string  $book  RVIE o RCE
     * @param  string  $period  AAAAMM
     * @param  string  $opportunity  01, 02 o 03
     * @param  bool  $hasRows  si el archivo lleva comprobantes
     */
    public static function build(string $ruc, string $book, string $period, string $opportunity, bool $hasRows): string
    {
        $code = self::BOOKS[$book] ?? self::BOOKS['RVIE'];

        return 'LE'
            .str_pad(preg_replace('/\D/', '', $ruc) ?? '', 11, '0', STR_PAD_LEFT)
            .substr($period, 0, 4)       // AAAA
            .substr($period, 4, 2)       // MM
            .'00'                        // DD: estos registros van siempre en 00
            .$code
            .$opportunity
            .($hasRows ? '1' : '0')      // operaciones
            .($hasRows ? '1' : '0')      // contenido
            .'1'                         // moneda: el archivo se arma en soles
            .'2'                         // generado por el SIRE
            // La extensión va en mayúscula, como la escriben las tablas 6 y 13, y el archivo se
            // sube dentro de un ZIP.
            .'.TXT';
    }
}
