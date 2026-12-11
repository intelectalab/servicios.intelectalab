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
 * El **orden** de varias posiciones está deducido (ver SireLayout) y por eso el archivo sale
 * marcado «POR-VALIDAR» hasta que el contador de la empresa lo coteje con la plantilla oficial.
 * Estas pruebas no pueden comprobar ese orden: lo comprueba una persona con el Excel de la SUNAT
 * al lado, una vez por empresa.
 */
class SireTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const PERIOD = '202611';

    private array $issuer = ['ruc' => '20607431117', 'name' => 'GRUPO DE SOLUCIONES CREATIVAS S.A.C.'];

    private function invoice(array $overrides = []): void
    {
        DB::table('invoices')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'customer_id' => $overrides['customer_id'] ?? $this->makeCustomer('CLIENTE '.Str::random(5)),
            'invoice_number' => 'F001-00000123', 'invoice_type' => 'INVOICE', 'status' => 'ISSUED',
            'currency' => 'PEN', 'issue_date' => '2026-11-10', 'due_date' => '2026-12-10',
            'subtotal' => 1000, 'tax_total' => 180, 'total' => 1180, 'balance_due' => 1180,
            'series' => 'F001', 'number' => 123,
            'customer_tax_id' => '20100070970', 'customer_name' => 'CLIENTE EJEMPLO S.A.C.',
            ...array_diff_key($overrides, ['customer_id' => null]),
        ]);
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

        $this->assertSame('10/11/2026', $row[4], 'Las fechas van en DD/MM/AAAA.');
        $this->assertSame('1000.00', $row[14], 'Los importes van con dos decimales y punto.');
        $this->assertSame('180.00', $row[16]);
        $this->assertSame('1180.00', $row[24]);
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

    public function test_avisa_de_una_nota_de_credito_sin_el_comprobante_que_modifica(): void
    {
        $this->invoice(['invoice_type' => 'CREDIT_NOTE', 'series' => 'FC01', 'number' => 7]);

        $warnings = $this->build()['warnings'];

        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('notas de crédito', $warnings[0]);
    }

    public function test_avisa_de_un_comprobante_en_dolares_sin_tipo_de_cambio(): void
    {
        $this->invoice(['currency' => 'USD', 'exchange_rate' => null]);

        $this->assertStringContainsString('tipo de cambio', $this->build()['warnings'][0] ?? '');
    }

    public function test_un_comprobante_de_otro_periodo_no_entra(): void
    {
        $this->invoice(['issue_date' => '2026-10-31']);
        $this->invoice(['issue_date' => '2026-12-01']);

        $this->assertCount(0, $this->build()['rows']);
    }

    public function test_el_nombre_del_archivo_tiene_33_posiciones_y_sus_codigos(): void
    {
        $name = SireFileName::build('20604209987', 'RVIE', '202607', '02', true);

        $this->assertSame('LE2060420998720260700140400021112.txt', $name);
        $base = basename($name, '.txt');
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
        $name = basename(SireFileName::build('20604209987', 'RVIE', '202607', '01', false), '.txt');

        $this->assertSame('00', substr($name, 29, 2), 'Sin operaciones y sin contenido.');
    }

    public function test_el_rce_usa_su_propio_identificador_de_libro(): void
    {
        $name = basename(SireFileName::build('20604209987', 'RCE', '202607', '02', true), '.txt');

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

    public function test_sin_el_ruc_de_la_empresa_no_se_genera_nada(): void
    {
        $user = $this->makeUser('Contador', ['fiscal.view']);
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => null]);

        // Sin RUC el nombre del archivo sale mal y la SUNAT lo rechaza: mejor avisar antes.
        $this->actingAs($user)->getJson('/api/v1/sire/preview?book=RVIE&period='.self::PERIOD)
            ->assertStatus(422)->assertJsonValidationErrors('ruc');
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
