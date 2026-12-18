<?php

namespace Tests\Feature;

use App\Modules\Finance\Sire\SireFileName;
use App\Modules\Finance\Sire\SireGenerator;
use App\Modules\Finance\Sire\SireLayout;
use App\Modules\Finance\Sire\SireSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * SIRE: archivo plano del RVIE (ventas) y del RCE (compras).
 *
 * Lo que importa de verdad es que el archivo cumpla las reglas del anexo que **sí** están
 * comprobadas: la cantidad de campos, el separador, que ningún valor traiga el separador adentro,
 * el formato de las fechas y de los importes, y el nombre del archivo, que la SUNAT rechaza por
 * un solo dígito mal puesto.
 *
 * El **orden** de los campos se cotejó contra dos fuentes que coinciden (ver SireLayout), pero
 * nadie de este lado abrió el Excel de la SUNAT, así que el archivo sale marcado «POR-VALIDAR»
 * hasta que alguien de la empresa lo coteje. Estas pruebas no comprueban ese orden: comprueban
 * que lo que el código escribe sea lo que el layout declara.
 */
class SireTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const PERIOD = '202611';

    private array $issuer = ['ruc' => '20607431117', 'name' => 'GRUPO DE SOLUCIONES CREATIVAS S.A.C.'];

    /** Un comprobante emitido. Devuelve su id, para enlazarle una nota de crédito. */
    private function invoice(array $overrides = []): string
    {
        $id = $overrides['id'] ?? (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId,
            'customer_id' => $overrides['customer_id'] ?? $this->makeCustomer('CLIENTE '.Str::random(5)),
            'invoice_number' => 'F001-00000123', 'invoice_type' => 'INVOICE', 'status' => 'ISSUED',
            'currency' => 'PEN', 'issue_date' => '2026-11-10', 'due_date' => '2026-12-10',
            'subtotal' => 1000, 'tax_total' => 180, 'total' => 1180, 'balance_due' => 1180,
            'series' => 'F001', 'number' => 123,
            'customer_tax_id' => '20100070970', 'customer_name' => 'CLIENTE EJEMPLO S.A.C.',
            ...array_diff_key($overrides, ['customer_id' => null, 'id' => null]),
        ]);

        return $id;
    }

    /**
     * Una nota de crédito del comprobante `$of`, como la crea InvoiceController: **importes en
     * negativo** y el enlace al comprobante que corrige, que la base exige
     * (`invoices_credit_note_check`) junto con el motivo.
     */
    private function creditNote(string $of, array $overrides = []): void
    {
        $this->invoice([
            'invoice_number' => 'FC01-00000007', 'invoice_type' => 'CREDIT_NOTE',
            'series' => 'FC01', 'number' => 7, 'issue_date' => '2026-11-20', 'due_date' => '2026-11-20',
            'subtotal' => -1000, 'tax_total' => -180, 'total' => -1180, 'balance_due' => 0,
            'related_invoice_id' => $of, 'reason' => 'Se emitio con el cliente equivocado',
            ...$overrides,
        ]);
    }

    /** Un comprobante de proveedor del periodo. El IGV va en su propia columna. */
    private function supplierInvoice(string $supplierId, array $overrides = []): void
    {
        // Toda compra lleva su centro de costo (la base lo exige).
        $center = DB::table('cost_centers')->where('tenant_id', $this->tenantId)->value('id');
        if (! $center) {
            DB::table('cost_centers')->insert(['id' => $center = (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'code' => 'CC-ADM', 'name' => 'Administración', 'active' => true]);
        }
        DB::table('supplier_invoices')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'supplier_id' => $supplierId,
            'supplier_name' => 'PROVEEDOR EJEMPLO S.A.C.', 'supplier_tax_id' => '20512333797',
            'doc_type' => 'FACTURA', 'doc_number' => 'E001-456',
            'issue_date' => '2026-11-12', 'due_date' => '2026-12-12', 'currency' => 'PEN',
            'subtotal' => 500, 'tax' => 90, 'total' => 590, 'status' => 'APPROVED',
            'cost_center_id' => $center, 'expense_account' => '6391',
            ...$overrides,
        ]);
    }

    /** Un proveedor con su actor, para las compras. */
    private function supplier(): string
    {
        $customerId = $this->makeCustomer('PROVEEDOR EJEMPLO S.A.C.');
        $partyId = DB::table('customers')->where('id', $customerId)->value('party_id');
        DB::table('suppliers')->insert([
            'id' => $id = (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'party_id' => $partyId, 'status' => 'ACTIVE',
        ]);

        return $id;
    }

    private function build(string $book = 'RVIE'): array
    {
        return SireGenerator::build($this->tenantId, $book, self::PERIOD, $this->issuer);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTenant(['FINANZAS']);
    }

    public function test_el_rvie_tiene_33_campos_por_linea(): void
    {
        $this->invoice();

        $built = $this->build();

        $this->assertCount(1, $built['rows']);
        $this->assertCount(33, $built['rows'][0], 'El archivo de reemplazo del RVIE lleva 33 campos por línea.');
    }

    public function test_ningun_valor_lleva_el_separador_adentro(): void
    {
        // El formato del SIRE no tiene escape: un pipe en una razón social correría todas las
        // columnas de esa línea y la SUNAT leería los importes en el tributo equivocado.
        $this->invoice(['customer_name' => 'CLIENTE | CON PIPE S.A.C.']);

        foreach ($this->build()['rows'][0] as $position => $value) {
            $this->assertStringNotContainsString(SireLayout::SEPARATOR, $value, "El campo {$position} lleva el separador adentro.");
        }
    }

    public function test_las_fechas_y_los_importes_siguen_las_reglas_del_anexo(): void
    {
        $this->invoice();

        $row = $this->build()['rows'][0];

        // Las barras de la fecha son parte del formato: el saneado de texto no las puede tocar.
        $this->assertSame('10/11/2026', $row[4], 'Las fechas van en DD/MM/AAAA.');
        $this->assertSame('1000.00', $row[14], 'Campo 15: base imponible, dos decimales y punto.');
        $this->assertSame('180.00', $row[16], 'Campo 17: IGV.');
        $this->assertSame('0.00', $row[23], 'Campo 24: ICBPER, el que faltaba y corría todo lo demás.');
        $this->assertSame('1180.00', $row[25], 'Campo 26: importe total.');
        $this->assertSame('PEN', $row[26], 'Campo 27: moneda.');
    }

    public function test_la_linea_termina_en_pipe(): void
    {
        // Contra un archivo que la SUNAT aceptó: 33 campos y pipe final. Sin ese pipe, o
        // mandando los campos 34 a 40 vacíos, devuelve el error 453.
        $this->invoice();

        $line = SireGenerator::line($this->build()['rows'][0]);

        $this->assertStringEndsWith('|', $line);
        $this->assertSame(33, substr_count($line, '|'), '32 separadores entre los 33 campos, más el final.');
    }

    public function test_los_importes_van_en_soles_y_la_moneda_original_en_su_columna(): void
    {
        // El registro de ventas se lleva en moneda nacional: un comprobante en dólares se
        // convierte por su tipo de cambio, y la moneda y el tipo de cambio viajan aparte.
        $this->invoice(['currency' => 'USD', 'exchange_rate' => 3.752, 'subtotal' => 1000, 'tax_total' => 180, 'total' => 1180]);

        $row = $this->build()['rows'][0];

        $this->assertSame('3752.00', $row[14], '1000 x 3.752');
        $this->assertSame('675.36', $row[16], '180 x 3.752');
        $this->assertSame('4427.36', $row[25], '1180 x 3.752');
        $this->assertSame('USD', $row[26]);
        $this->assertSame('3.752', $row[27]);
    }

    public function test_una_nota_de_credito_va_en_negativo(): void
    {
        // Se guarda en negativo desde que se crea, así que el generador **no** le aplica el signo
        // otra vez: hacerlo la dejaría en positivo y el registro sumaría la venta en lugar de
        // restarla. Esta prueba es la que fija eso.
        $this->creditNote($this->invoice());

        $rows = $this->build()['rows'];
        $note = $rows[1];

        $this->assertSame('-1000.00', $note[14]);
        $this->assertSame('-180.00', $note[16]);
        $this->assertSame('-1180.00', $note[25]);
    }

    public function test_la_nota_de_credito_lleva_el_comprobante_que_modifica(): void
    {
        // Campos 29 a 32: sin esa referencia la SUNAT rechaza la nota. Sale del enlace que la
        // base ya obliga a guardar, y el tipo y la serie del comprobante enlazado, no de un texto.
        $this->creditNote($this->invoice());

        $note = $this->build()['rows'][1];

        $this->assertSame('10/11/2026', $note[28], 'Campo 29: fecha del comprobante modificado.');
        $this->assertSame('01', $note[29], 'Campo 30: una factura es el tipo 01.');
        $this->assertSame('F001', $note[30], 'Campo 31: su serie.');
        $this->assertSame('123', $note[31], 'Campo 32: su número.');
    }

    public function test_una_factura_no_lleva_referencia(): void
    {
        $this->invoice();

        $row = $this->build()['rows'][0];

        foreach ([28, 29, 30, 31] as $position) {
            $this->assertSame('', $row[$position], 'Solo las notas de crédito llevan los campos 29 a 32.');
        }
    }

    public function test_avisa_si_el_comprobante_de_origen_todavia_no_esta_emitido(): void
    {
        // El enlace existe siempre, pero puede apuntar a un borrador sin número ni fecha: ahí la
        // referencia no se puede armar, y presentar la nota así la hace rechazar.
        $draft = $this->invoice(['status' => 'DRAFT', 'invoice_number' => null, 'issue_date' => null, 'number' => null]);
        $this->creditNote($draft);

        $built = $this->build();

        $this->assertStringContainsString('todavía no está emitido', $built['warnings'][0] ?? '');
    }

    public function test_avisa_de_una_nota_de_credito_guardada_en_positivo(): void
    {
        $this->creditNote($this->invoice(), ['subtotal' => 1000, 'tax_total' => 180, 'total' => 1180]);

        $this->assertStringContainsString('en positivo', $this->build()['warnings'][0] ?? '');
    }

    public function test_la_fecha_de_vencimiento_va_vacia_en_una_factura(): void
    {
        // Es opcional y solo la llevan unos pocos tipos: una fecha de más es una validación de más.
        $this->invoice();

        $this->assertSame('', $this->build()['rows'][0][5]);
    }

    public function test_el_texto_se_escribe_en_ascii_y_sin_las_barras_que_prohibe_la_tabla_12(): void
    {
        $this->invoice(['customer_name' => 'CONSTRUCCIÓN & DISEÑO S.A.C. / AV. ESPAÑA']);

        $row = $this->build()['rows'][0];

        $this->assertSame('CONSTRUCCION & DISENO S.A.C. - AV. ESPANA', $row[12], 'Tildes plegadas, barra a guion, y el & se conserva.');
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]*$/', $row[12]);
    }

    public function test_el_rce_lleva_41_campos_con_la_base_y_el_igv_en_la_pareja_de_gravadas(): void
    {
        $this->supplierInvoice($this->supplier());

        $built = $this->build('RCE');

        $this->assertCount(1, $built['rows']);
        $this->assertCount(41, $built['rows'][0], '37 campos informados más los 38 a 41, que el Anexo 11 pide vacíos.');
        $this->assertSame('E001', $built['rows'][0][7], 'Campo 8: serie, partida del número junto.');
        $this->assertSame('456', $built['rows'][0][9], 'Campo 10: número.');
        $this->assertSame('500.00', $built['rows'][0][14], 'Campo 15: base destinada a gravadas.');
        $this->assertSame('90.00', $built['rows'][0][15], 'Campo 16: su IGV.');
        $this->assertSame('0.00', $built['rows'][0][16], 'Campo 17: la pareja DGNG queda en cero.');
        $this->assertSame('590.00', $built['rows'][0][24], 'Campo 25: importe total.');
    }

    public function test_el_igv_de_la_compra_sale_de_su_columna_y_no_de_restar_la_base(): void
    {
        // Una compra con otros cargos: total - base los contaría como impuesto.
        $this->supplierInvoice($this->supplier(), ['subtotal' => 1000, 'tax' => 180, 'total' => 1250]);

        $row = $this->build('RCE')['rows'][0];

        $this->assertSame('180.00', $row[15], 'Campo 16: el IGV, no los 250 de diferencia.');
        $this->assertSame('1250.00', $row[24]);
    }

    public function test_el_campo_38_del_rce_marca_las_compras_con_detraccion(): void
    {
        // «D» en las filas sujetas al SPOT (Anexo 8, §8.4). La propuesta de la SUNAT también las
        // marca, así que mandarlo vacío haría que las dos no coincidan en esas filas.
        $supplierId = $this->supplier();
        $this->supplierInvoice($supplierId, ['doc_number' => 'F002-789', 'detraction_code' => '037', 'detraction_pct' => 12, 'detraction_amount' => 142]);
        $this->supplierInvoice($supplierId, ['doc_number' => 'F002-790']);

        $rows = collect($this->build('RCE')['rows'])->keyBy(fn (array $row) => $row[7].'-'.$row[9]);

        $this->assertSame('D', $rows['F002-789'][37], 'Campo 38: la compra con detracción se marca.');
        $this->assertSame('', $rows['F002-790'][37], 'La que no tiene detracción va vacía.');
    }

    public function test_el_rvie_no_tiene_columna_de_detraccion(): void
    {
        // La detracción es solo de compras: el RVIE no la lleva en ninguno de sus campos, y
        // agregarla rompería la estructura.
        $this->assertCount(33, SireLayout::RVIE);
        $this->assertSame([], array_filter(SireLayout::RVIE, fn (array $f) => str_contains($f[0], 'detraction')));
    }

    public function test_un_comprobante_anulado_va_con_los_importes_en_cero_y_no_se_omite(): void
    {
        // La propuesta de la SUNAT también lo trae, así que omitirlo haría que no coincidan.
        $this->invoice(['status' => 'VOID']);

        $built = $this->build();

        $this->assertCount(1, $built['rows']);
        $this->assertSame('0.00', $built['rows'][0][14]);
        $this->assertSame('0.00', $built['rows'][0][24]);
        $this->assertSame(0.0, $built['totals']['total']);
    }

    public function test_un_borrador_no_entra_en_el_registro(): void
    {
        $this->invoice(['status' => 'DRAFT']);

        $this->assertCount(0, $this->build()['rows']);
    }

    public function test_el_ruc_y_el_dni_del_cliente_salen_con_su_codigo_de_tabla(): void
    {
        $this->invoice(['customer_tax_id' => '12345678', 'customer_name' => 'JUAN PEREZ']);

        $row = $this->build()['rows'][0];

        $this->assertSame('1', $row[10], 'Un DNI es el tipo 1 de la tabla 2.');
        $this->assertSame('12345678', $row[11]);
    }

    public function test_sin_documento_del_cliente_van_guiones(): void
    {
        // La RS 138-2023 manda un guion en los dos campos para los emitidos por SEE-OSE.
        $this->invoice(['customer_tax_id' => null]);

        $row = $this->build()['rows'][0];

        $this->assertSame('-', $row[10]);
        $this->assertSame('-', $row[11]);
    }

    public function test_avisa_de_un_comprobante_en_dolares_sin_tipo_de_cambio(): void
    {
        $this->invoice(['currency' => 'USD', 'exchange_rate' => null]);

        $this->assertStringContainsString('tipo de cambio', $this->build()['warnings'][0] ?? '');
    }

    public function test_un_comprobante_de_otro_periodo_no_entra(): void
    {
        $this->invoice(['issue_date' => '2026-10-31', 'invoice_number' => 'F001-00000121', 'number' => 121]);
        $this->invoice(['issue_date' => '2026-12-01', 'invoice_number' => 'F001-00000122', 'number' => 122]);

        $this->assertCount(0, $this->build()['rows']);
    }

    public function test_el_nombre_del_archivo_tiene_33_posiciones_y_sus_codigos(): void
    {
        $name = SireFileName::build('20604209987', 'RVIE', '202607', '02', true);

        $this->assertSame('LE2060420998720260700140400021112.TXT', $name);
        $base = basename($name, '.TXT');
        $this->assertSame(33, strlen($base));
        $this->assertSame('LE', substr($base, 0, 2));
        $this->assertSame('20604209987', substr($base, 2, 11));
        $this->assertSame('202607', substr($base, 13, 6));
        $this->assertSame('00', substr($base, 19, 2), 'El día va siempre en 00 en estos registros.');
        $this->assertSame('140400', substr($base, 21, 6), 'Identificador del Registro de Ventas e Ingresos.');
        $this->assertSame('02', substr($base, 27, 2), 'Oportunidad: reemplaza la propuesta.');
    }

    public function test_sin_movimiento_los_indicadores_del_nombre_van_en_cero(): void
    {
        $name = basename(SireFileName::build('20604209987', 'RVIE', '202607', '01', false), '.TXT');

        $this->assertSame('00', substr($name, 29, 2), 'Sin operaciones y sin contenido.');
    }

    public function test_el_rce_usa_su_propio_identificador_de_libro(): void
    {
        $name = basename(SireFileName::build('20604209987', 'RCE', '202607', '02', true), '.TXT');

        $this->assertSame('080400', substr($name, 21, 6));
    }

    public function test_el_archivo_sale_marcado_hasta_que_el_contador_coteje_el_layout(): void
    {
        $user = $this->makeUser('Contador', ['fiscal.view', 'fiscal.manage']);
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20607431117']);
        $this->invoice();

        $before = $this->actingAs($user)->get('/api/v1/sire/download?book=RVIE&period='.self::PERIOD);
        $before->assertOk();
        $this->assertStringContainsString('POR-VALIDAR', $before->headers->get('content-disposition'));

        $this->actingAs($user)->postJson('/api/v1/sire/confirm/RVIE', ['confirmed' => true])->assertOk();
        $this->assertTrue(SireSettings::confirmed($this->tenantId, 'RVIE'));

        $after = $this->actingAs($user)->get('/api/v1/sire/download?book=RVIE&period='.self::PERIOD);
        $this->assertStringNotContainsString('POR-VALIDAR', $after->headers->get('content-disposition'));
    }

    public function test_se_descarga_un_zip_con_el_txt_adentro_y_el_mismo_nombre(): void
    {
        // La SUNAT recibe el TXT comprimido en un ZIP que se llama igual: así sale, listo para subir.
        $user = $this->makeUser('Contador', ['fiscal.view', 'fiscal.manage']);
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20607431117']);
        $this->invoice();
        $this->actingAs($user)->postJson('/api/v1/sire/confirm/RVIE', ['confirmed' => true])->assertOk();

        $response = $this->actingAs($user)->get('/api/v1/sire/download?book=RVIE&period='.self::PERIOD);
        $response->assertOk();
        $this->assertSame('application/zip', $response->headers->get('content-type'));

        $txt = SireFileName::build('20607431117', 'RVIE', self::PERIOD, '02', true);
        $zipName = basename($txt, '.TXT').'.zip';
        $this->assertStringContainsString($zipName, $response->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'sire');
        file_put_contents($path, $response->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $this->assertSame(1, $zip->numFiles, 'Un solo archivo adentro.');
        $this->assertSame($txt, $zip->getNameIndex(0));
        $content = $zip->getFromIndex(0);
        $zip->close();
        unlink($path);

        $this->assertStringStartsWith('20607431117|', $content);
        $this->assertStringEndsWith("|\r\n", $content, 'Pipe final y CRLF, como antes.');
    }

    public function test_sin_el_ruc_de_la_empresa_no_se_genera_nada(): void
    {
        $user = $this->makeUser('Contador', ['fiscal.view']);
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => null]);

        // Sin RUC el nombre del archivo sale mal y la SUNAT lo rechaza: mejor avisar antes.
        $this->actingAs($user)->getJson('/api/v1/sire/preview?book=RVIE&period='.self::PERIOD)
            ->assertStatus(422)->assertJsonValidationErrors('ruc');
    }

    public function test_un_ruc_incompleto_se_avisa_como_incompleto_y_no_como_faltante(): void
    {
        $user = $this->makeUser('Contador', ['fiscal.view']);
        // Un RUC de 10 dígitos, como el que dejaba pasar el registro de empresas.
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '2015203487']);

        $response = $this->actingAs($user)->getJson('/api/v1/sire/preview?book=RVIE&period='.self::PERIOD)
            ->assertStatus(422)->assertJsonValidationErrors('ruc');
        $message = $response->json('errors.ruc.0');
        $this->assertStringContainsString('2015203487', $message);
        $this->assertStringContainsString('10 dígitos', $message);
        $this->assertStringNotContainsString('Falta', $message);
    }

    public function test_cotejar_el_layout_exige_el_permiso_de_configurar(): void
    {
        $viewer = $this->makeUser('Solo ve', ['fiscal.view']);

        $this->actingAs($viewer)->postJson('/api/v1/sire/confirm/RVIE', ['confirmed' => true])->assertForbidden();
    }

    public function test_el_periodo_tiene_que_ser_un_mes_valido(): void
    {
        $user = $this->makeUser('Contador', ['fiscal.view']);

        $this->actingAs($user)->getJson('/api/v1/sire/preview?book=RVIE&period=202613')
            ->assertStatus(422)->assertJsonValidationErrors('period');
    }
}
