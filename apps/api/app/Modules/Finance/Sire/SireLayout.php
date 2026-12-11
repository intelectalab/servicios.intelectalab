<?php

namespace App\Modules\Finance\Sire;

/**
 * Estructura de los archivos planos del SIRE: RVIE (ventas) y RCE (compras).
 *
 * ════════════════════════════════════════════════════════════════════════════════════════════
 * HASTA DÓNDE ESTÁ COMPROBADO ESTO
 *
 * El RVIE sale del Anexo N.º 3 de la RS 112-2021/SUNAT (modificada por la 040-2022 y la
 * 138-2023) y el RCE del Anexo N.º 11. Las dos plantillas oficiales están en
 * https://cpe.sunat.gob.pe/estructura-de-archivos, en Excel.
 *
 * De las 33 posiciones del RVIE, el orden de 19 está tomado del texto oficial de los anexos y el
 * de las otras 14 está deducido de fuentes secundarias. Cada campo lleva abajo su nivel: `OK` es
 * texto oficial, `DED` es deducido. Un campo `DED` en la posición equivocada hace que la SUNAT
 * rechace el archivo, o peor, que lo acepte con la cifra en la columna de otro tributo.
 *
 * POR ESO: antes de la primera presentación de una empresa hay que abrir la plantilla oficial,
 * comparar posición por posición y corregir acá lo que esté movido. Es una revisión de pocos
 * minutos que se hace una vez. Mientras la empresa no la confirme (ver SireSettings), el archivo
 * se entrega marcado como «por validar» y la pantalla lo dice.
 *
 * Corregir una posición es mover una línea de este arreglo. No hay lógica que dependa del orden.
 * ════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Reglas comunes a los dos archivos, estas sí del texto oficial:
 *
 *   - Campos separados por «|» (pipe). No se escapa: el contenido no puede traer pipes.
 *   - Un comprobante por línea.
 *   - Fechas en DD/MM/AAAA.
 *   - Montos negativos con el formato «-#.##» (el signo adelante, punto decimal).
 *   - Los comprobantes anulados o rechazados van con importes en 0.00.
 *   - Para los emitidos por SEE-OSE va un guion («-») en el tipo y el número de documento del
 *     cliente (RS 138-2023).
 */
class SireLayout
{
    /** Separador oficial de los archivos del SIRE. */
    public const SEPARATOR = '|';

    public const DATE_FORMAT = 'd/m/Y';

    /**
     * RVIE: posición => [clave del dato, confianza, nota].
     *
     * `OK`  el orden viene del texto oficial del anexo.
     * `DED` el orden está deducido: hay que confirmarlo con la plantilla oficial.
     */
    public const RVIE = [
        1 => ['issuer_ruc', 'OK', 'RUC del generador'],
        2 => ['issuer_name', 'OK', 'Razón social del generador'],
        3 => ['period', 'OK', 'Periodo AAAAMM'],
        4 => ['car', 'DED', 'Código de Anotación de Registro (CAR SUNAT); vacío cuando lo asigna la SUNAT'],
        5 => ['issue_date', 'DED', 'Fecha de emisión'],
        6 => ['due_date', 'DED', 'Fecha de vencimiento o de pago'],
        7 => ['document_type', 'OK', 'Tipo de comprobante (tabla 10)'],
        8 => ['serie', 'OK', 'Serie del comprobante'],
        9 => ['number', 'OK', 'Número, o número inicial de un rango'],
        10 => ['number_to', 'OK', 'Número final de un rango'],
        11 => ['customer_document_type', 'OK', 'Tipo de documento de identidad del cliente (tabla 2)'],
        12 => ['customer_document', 'OK', 'RUC o documento del cliente'],
        13 => ['customer_name', 'OK', 'Razón social o nombre del cliente'],
        14 => ['export_value', 'DED', 'Valor facturado de la exportación'],
        15 => ['taxable_base', 'OK', 'Base imponible gravada'],
        16 => ['taxable_base_discount', 'OK', 'Descuento de la base imponible'],
        17 => ['igv', 'OK', 'IGV e IPM'],
        18 => ['igv_discount', 'OK', 'Descuento del IGV e IPM'],
        19 => ['exempt', 'DED', 'Importe exonerado'],
        20 => ['unaffected', 'DED', 'Importe inafecto'],
        21 => ['isc', 'DED', 'Impuesto Selectivo al Consumo'],
        22 => ['ivap_base', 'DED', 'Base imponible del IVAP (arroz pilado)'],
        23 => ['ivap', 'DED', 'IVAP'],
        24 => ['other_charges', 'DED', 'Otros tributos y cargos'],
        25 => ['total', 'DED', 'Importe total del comprobante'],
        26 => ['currency', 'DED', 'Código de moneda (tabla 4)'],
        27 => ['exchange_rate', 'DED', 'Tipo de cambio'],
        28 => ['reserved_28', 'DED', 'Posición sin identificar: se envía vacía'],
        29 => ['ref_issue_date', 'OK', 'Fecha de emisión del comprobante que se modifica'],
        30 => ['ref_document_type', 'OK', 'Tipo del comprobante que se modifica'],
        31 => ['ref_serie', 'OK', 'Serie del comprobante que se modifica'],
        32 => ['ref_number', 'OK', 'Número del comprobante que se modifica'],
        33 => ['contract', 'OK', 'Identificación del contrato o proyecto (contratos de colaboración empresarial)'],
    ];

    /**
     * RCE (Anexo N.º 11): comparte la mayoría de los campos con el RVIE, con el proveedor en
     * lugar del cliente y sin las columnas de exportación.
     *
     * Está menos comprobado que el RVIE: su anexo no se pudo leer del texto oficial, así que
     * todas las posiciones son deducidas y hay que confirmarlas con la plantilla.
     */
    public const RCE = [
        1 => ['issuer_ruc', 'OK', 'RUC del generador'],
        2 => ['issuer_name', 'DED', 'Razón social del generador'],
        3 => ['period', 'OK', 'Periodo AAAAMM'],
        4 => ['car', 'DED', 'Código de Anotación de Registro'],
        5 => ['issue_date', 'DED', 'Fecha de emisión'],
        6 => ['due_date', 'DED', 'Fecha de vencimiento'],
        7 => ['document_type', 'DED', 'Tipo de comprobante (tabla 10)'],
        8 => ['serie', 'DED', 'Serie'],
        9 => ['number', 'DED', 'Número'],
        10 => ['supplier_document_type', 'DED', 'Tipo de documento del proveedor'],
        11 => ['supplier_document', 'DED', 'RUC del proveedor'],
        12 => ['supplier_name', 'DED', 'Razón social del proveedor'],
        13 => ['taxable_base', 'DED', 'Base imponible de adquisiciones gravadas con derecho a crédito fiscal'],
        14 => ['igv', 'DED', 'IGV e IPM de esas adquisiciones'],
        15 => ['exempt', 'DED', 'Importe exonerado'],
        16 => ['unaffected', 'DED', 'Importe inafecto'],
        17 => ['isc', 'DED', 'Impuesto Selectivo al Consumo'],
        18 => ['other_charges', 'DED', 'Otros tributos y cargos'],
        19 => ['total', 'DED', 'Importe total'],
        20 => ['currency', 'DED', 'Código de moneda'],
        21 => ['exchange_rate', 'DED', 'Tipo de cambio'],
        22 => ['detraction_code', 'DED', 'Código del bien o servicio sujeto a detracción'],
        23 => ['detraction_number', 'DED', 'Número de la constancia de detracción'],
        24 => ['detraction_date', 'DED', 'Fecha de la constancia de detracción'],
        25 => ['ref_issue_date', 'DED', 'Fecha del comprobante que se modifica'],
        26 => ['ref_document_type', 'DED', 'Tipo del comprobante que se modifica'],
        27 => ['ref_serie', 'DED', 'Serie del comprobante que se modifica'],
        28 => ['ref_number', 'DED', 'Número del comprobante que se modifica'],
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

    /** Códigos de la tabla 2 (tipo de documento de identidad). */
    public const IDENTITY_TYPES = [
        'RUC' => '6',
        'DNI' => '1',
        'CE' => '4',
        'PASAPORTE' => '7',
    ];

    /** Códigos de la tabla 4 (moneda). */
    public const CURRENCIES = ['PEN' => 'PEN', 'USD' => 'USD', 'EUR' => 'EUR'];

    /** Cuántas posiciones deducidas tiene un libro: lo que la pantalla advierte. */
    public static function deducedCount(string $book): int
    {
        $layout = $book === 'RCE' ? self::RCE : self::RVIE;

        return count(array_filter($layout, fn (array $field) => $field[1] === 'DED'));
    }

    /** El layout de un libro, para que la pantalla lo muestre y el contador lo coteje. */
    public static function describe(string $book): array
    {
        $layout = $book === 'RCE' ? self::RCE : self::RVIE;

        return collect($layout)->map(fn (array $field, int $position) => [
            'position' => $position, 'key' => $field[0], 'confidence' => $field[1], 'note' => $field[2],
        ])->values()->all();
    }
}
