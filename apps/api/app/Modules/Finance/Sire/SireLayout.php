<?php

namespace App\Modules\Finance\Sire;

/**
 * Estructura de los archivos planos del SIRE: RVIE (ventas) y RCE (compras).
 *
 * ════════════════════════════════════════════════════════════════════════════════════════════
 * DE DÓNDE SALE ESTE LAYOUT
 *
 * El RVIE es el Anexo N.º 3 de la RS 112-2021/SUNAT (modificada por la 040-2022 y la 138-2023) y
 * el RCE el Anexo N.º 11 de la RS 040-2022. Las plantillas oficiales están en
 * https://cpe.sunat.gob.pe/estructura-de-archivos, en Excel.
 *
 * El orden de cada campo se cotejó contra dos fuentes independientes:
 *
 *   `anexo`      el texto oficial del anexo **y** la segunda fuente coinciden.
 *   `contraste`  solo la segunda fuente: `contaperu` 16.2.1 (PyPI), cuyo layout dice estar
 *                contrastado columna a columna contra una exportación real del SIRE
 *                (26-ago-2026) y contra un RVIE y un RCE realmente presentados y aceptados
 *                (25 y 27-ago-2026).
 *
 * Las dos fuentes coinciden en las 33 posiciones del RVIE y en las 41 del RCE. El cotejo
 * **corrigió dos errores** de la primera versión de este archivo:
 *
 *   1. Faltaba el ICBPER en la posición 24 del RVIE, y eso corría «otros tributos», «total»,
 *      «moneda» y «tipo de cambio» un lugar antes. El importe total habría caído en la columna
 *      de la moneda.
 *   2. El RCE tenía 28 campos y tiene 41 (37 informados y 4 vacíos), con tres parejas de base e
 *      IGV según el destino de la adquisición, el año de la DUA y la dependencia aduanera.
 *
 * Aun así el archivo sale marcado «por validar» hasta que alguien de la empresa lo coteje con la
 * plantilla oficial (ver SireSettings): nadie de este lado abrió el Excel de la SUNAT. Corregir
 * una posición es mover una línea de estos arreglos; no hay lógica que dependa del orden.
 * ════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Reglas de contenido, del texto oficial salvo donde se indica:
 *
 *   - Campos separados por «|» (pipe), y **la línea termina también en pipe**. Esto último es de
 *     la segunda fuente, contra un archivo que la SUNAT aceptó: mandar 33 campos sin el pipe
 *     final, o mandar los campos 34 a 40 vacíos, devuelve el error 453 «la fila no cumple con la
 *     estructura».
 *   - Fin de línea CRLF.
 *   - Un comprobante por línea.
 *   - Fechas en DD/MM/AAAA.
 *   - Importes con dos decimales y punto; el cero se escribe «0.00». Un negativo lleva el signo
 *     adelante.
 *   - **Los importes van en soles.** Un comprobante en dólares se convierte por su tipo de cambio,
 *     y la moneda y el tipo de cambio originales viajan en sus propias columnas. El registro de
 *     ventas y el de compras se llevan en moneda nacional.
 *   - Una nota de crédito va en negativo.
 *   - Los comprobantes anulados o rechazados van con importes en 0.00, no se omiten.
 *   - Para los emitidos por SEE-OSE va un guion («-») en el tipo y el número de documento del
 *     cliente (RS 138-2023).
 *   - El texto no lleva «|», ni saltos de línea, ni «/» ni «\» (los prohíbe la tabla 12), y se
 *     escribe sin tildes ni Ñ, porque el archivo va en ASCII. El «&» se conserva: las razones
 *     sociales lo llevan.
 */
class SireLayout
{
    /** Separador oficial de los archivos del SIRE. */
    public const SEPARATOR = '|';

    /** La línea termina también en el separador (ver la cabecera de esta clase). */
    public const TRAILING_SEPARATOR = true;

    public const DATE_FORMAT = 'd/m/Y';

    /** Tipos de comprobante que llevan la fecha de vencimiento en el campo 6 del RVIE. */
    public const DUE_DATE_TYPES = ['14', '18'];

    /**
     * Campos de texto libre, los únicos que se sanean del todo.
     *
     * La tabla 12 prohíbe «/» y «\» **en el texto**, y el archivo va en ASCII, así que en estos
     * campos las tildes se pliegan y esas dos barras pasan a «-». En los demás no: una fecha es
     * DD/MM/AAAA y sus barras son parte del formato. Aplicar la regla a todo convertía
     * «10/11/2026» en «10-11-2026», que es justo lo que la SUNAT rechaza.
     */
    public const TEXT_FIELDS = [
        'issuer_name', 'customer_name', 'supplier_name', 'serie', 'ref_serie',
        'contract', 'goods_class', 'customs_office',
    ];

    /**
     * RVIE: posición => [clave del dato, de dónde sale el orden, nota].
     *
     * 33 campos informados. Los campos 34 a 40 los completa la Administración y **no se mandan**.
     */
    public const RVIE = [
        1 => ['issuer_ruc', 'anexo', 'RUC del generador'],
        2 => ['issuer_name', 'anexo', 'Razón social del generador'],
        3 => ['period', 'anexo', 'Periodo AAAAMM'],
        4 => ['car', 'contraste', 'CAR SUNAT: vacío en el reemplazo'],
        5 => ['issue_date', 'contraste', 'Fecha de emisión'],
        6 => ['due_date', 'contraste', 'Fecha de vencimiento o de pago: vacía salvo en los tipos que la exigen'],
        7 => ['document_type', 'anexo', 'Tipo de comprobante (tabla 10)'],
        8 => ['serie', 'anexo', 'Serie del comprobante'],
        9 => ['number', 'anexo', 'Número, o número inicial de un rango'],
        10 => ['number_to', 'anexo', 'Número final de un rango'],
        11 => ['customer_document_type', 'anexo', 'Tipo de documento de identidad del cliente (tabla 2)'],
        12 => ['customer_document', 'anexo', 'RUC o documento del cliente'],
        13 => ['customer_name', 'anexo', 'Razón social o nombre del cliente'],
        14 => ['export_value', 'contraste', 'Valor facturado de la exportación'],
        15 => ['taxable_base', 'anexo', 'Base imponible gravada'],
        16 => ['taxable_base_discount', 'anexo', 'Descuento de la base imponible (negativo)'],
        17 => ['igv', 'anexo', 'IGV e IPM'],
        18 => ['igv_discount', 'anexo', 'Descuento del IGV e IPM (negativo)'],
        19 => ['exempt', 'contraste', 'Importe exonerado'],
        20 => ['unaffected', 'contraste', 'Importe inafecto'],
        21 => ['isc', 'contraste', 'Impuesto Selectivo al Consumo'],
        22 => ['ivap_base', 'contraste', 'Base imponible del IVAP (arroz pilado)'],
        23 => ['ivap', 'contraste', 'IVAP'],
        24 => ['icbper', 'contraste', 'ICBPER (bolsas plásticas)'],
        25 => ['other_charges', 'contraste', 'Otros conceptos, tributos y cargos'],
        26 => ['total', 'contraste', 'Importe total del comprobante'],
        27 => ['currency', 'contraste', 'Moneda original del comprobante (tabla 4)'],
        28 => ['exchange_rate', 'contraste', 'Tipo de cambio'],
        29 => ['ref_issue_date', 'anexo', 'Fecha de emisión del comprobante que se modifica'],
        30 => ['ref_document_type', 'anexo', 'Tipo del comprobante que se modifica'],
        31 => ['ref_serie', 'anexo', 'Serie del comprobante que se modifica'],
        32 => ['ref_number', 'anexo', 'Número del comprobante que se modifica'],
        33 => ['contract', 'anexo', 'Identificación del contrato o proyecto'],
    ];

    /**
     * RCE: 37 campos informados **más** los campos 38 a 41, que sí se mandan porque la nota del
     * Anexo 11 pide que «deberán mostrarse vacíos» — al revés que la del Anexo 3. De esos cuatro,
     * el 38 lleva dato: una «D» en las filas sujetas a detracción (Anexo 8, §8.4). El RVIE no
     * tiene esa columna en ninguno de sus 40 campos: la detracción es solo de compras.
     *
     * Las posiciones 15 a 20 son tres parejas de base e IGV según a qué se destina la
     * adquisición: gravadas (DG), gravadas y no gravadas a la vez (DGNG), y no gravadas (DNG).
     * Una empresa de servicios compra casi siempre para operaciones gravadas, así que llena la
     * primera pareja y deja las otras en 0.00. Clasificar mal una compra cambia el crédito
     * fiscal, así que cuando no se sabe se usa DG, que es lo que el sistema ya asume al imputar.
     */
    public const RCE = [
        1 => ['issuer_ruc', 'contraste', 'RUC del generador'],
        2 => ['issuer_name', 'contraste', 'Razón social del generador'],
        3 => ['period', 'contraste', 'Periodo AAAAMM'],
        4 => ['car', 'contraste', 'CAR SUNAT: vacío en el reemplazo'],
        5 => ['issue_date', 'contraste', 'Fecha de emisión'],
        6 => ['due_date', 'contraste', 'Fecha de vencimiento'],
        7 => ['document_type', 'contraste', 'Tipo de comprobante (tabla 10)'],
        8 => ['serie', 'contraste', 'Serie'],
        9 => ['dua_year', 'contraste', 'Año de emisión de la DUA o DSI'],
        10 => ['number', 'contraste', 'Número, o número inicial de un rango'],
        11 => ['number_to', 'contraste', 'Número final de un rango'],
        12 => ['supplier_document_type', 'contraste', 'Tipo de documento del proveedor (tabla 2)'],
        13 => ['supplier_document', 'contraste', 'RUC o documento del proveedor'],
        14 => ['supplier_name', 'contraste', 'Razón social o nombre del proveedor'],
        15 => ['base_dg', 'contraste', 'Base imponible destinada a operaciones gravadas (DG)'],
        16 => ['igv_dg', 'contraste', 'IGV e IPM de las adquisiciones DG'],
        17 => ['base_dgng', 'contraste', 'Base imponible destinada a gravadas y no gravadas (DGNG)'],
        18 => ['igv_dgng', 'contraste', 'IGV e IPM de las adquisiciones DGNG'],
        19 => ['base_dng', 'contraste', 'Base imponible destinada a no gravadas (DNG)'],
        20 => ['igv_dng', 'contraste', 'IGV e IPM de las adquisiciones DNG'],
        21 => ['non_taxable', 'contraste', 'Valor de las adquisiciones no gravadas'],
        22 => ['isc', 'contraste', 'Impuesto Selectivo al Consumo'],
        23 => ['icbper', 'contraste', 'ICBPER (bolsas plásticas)'],
        24 => ['other_charges', 'contraste', 'Otros conceptos, tributos y cargos'],
        25 => ['total', 'contraste', 'Importe total'],
        26 => ['currency', 'contraste', 'Moneda original del comprobante (tabla 4)'],
        27 => ['exchange_rate', 'contraste', 'Tipo de cambio'],
        28 => ['ref_issue_date', 'contraste', 'Fecha del comprobante que se modifica'],
        29 => ['ref_document_type', 'contraste', 'Tipo del comprobante que se modifica'],
        30 => ['ref_serie', 'contraste', 'Serie del comprobante que se modifica'],
        31 => ['customs_office', 'contraste', 'Código de la dependencia aduanera'],
        32 => ['ref_number', 'contraste', 'Número del comprobante que se modifica'],
        33 => ['goods_class', 'contraste', 'Clasificación de bienes y servicios'],
        34 => ['contract', 'contraste', 'Identificación del contrato o proyecto'],
        35 => ['participation', 'contraste', 'Porcentaje de participación: vacío'],
        36 => ['imb', 'contraste', 'IMB de la Ley 31053: vacío'],
        37 => ['original_car', 'contraste', 'CAR original: solo en ajustes posteriores, vacío aquí'],
        38 => ['detraction_mark', 'contraste', 'Detracción: «D» en las filas sujetas al SPOT (Anexo 8 §8.4)'],
        39 => ['note_type', 'contraste', 'Tipo de nota: se manda vacío'],
        40 => ['document_state', 'contraste', 'Estado del comprobante: se manda vacío'],
        41 => ['inconsistencies', 'contraste', 'Inconsistencias: se manda vacío'],
    ];

    /** Códigos de la tabla 10 de SUNAT (tipo de comprobante). */
    public const DOCUMENT_TYPES = [
        'INVOICE' => '01',
        'RECEIPT' => '03',
        'CREDIT_NOTE' => '07',
        'DEBIT_NOTE' => '08',
        'FACTURA' => '01',
        'RECIBO_HONORARIOS' => '02',
    ];

    /** Comprobantes que el registro anota en negativo. */
    public const NEGATIVE_TYPES = ['CREDIT_NOTE'];

    /** Códigos de la tabla 2 (tipo de documento de identidad). */
    public const IDENTITY_TYPES = [
        'RUC' => '6',
        'DNI' => '1',
        'CE' => '4',
        'PASAPORTE' => '7',
    ];

    /** Códigos de la tabla 4 (moneda). */
    public const CURRENCIES = ['PEN' => 'PEN', 'USD' => 'USD', 'EUR' => 'EUR'];

    public static function of(string $book): array
    {
        return $book === 'RCE' ? self::RCE : self::RVIE;
    }

    /** Cuántas posiciones dependen solo de la segunda fuente: lo que la pantalla advierte. */
    public static function contrastedCount(string $book): int
    {
        return count(array_filter(self::of($book), fn (array $field) => $field[1] === 'contraste'));
    }

    /** El layout de un libro, para que la pantalla lo muestre y el contador lo coteje. */
    public static function describe(string $book): array
    {
        return collect(self::of($book))->map(fn (array $field, int $position) => [
            'position' => $position, 'key' => $field[0], 'confidence' => $field[1], 'note' => $field[2],
        ])->values()->all();
    }
}
