<?php

namespace Tests\Feature;

use App\Modules\Accounting\Export\AccountingExportSettings;
use App\Modules\Accounting\Export\LedgerExporter;
use App\Modules\Accounting\Export\LedgerExportFormats;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Exportación de asientos al sistema contable del estudio del cliente.
 *
 * Lo que importa de verdad:
 *
 *   1. Que el archivo **cuadre**. Un archivo donde el debe no iguala al haber no entra en ningún
 *      sistema contable, y el error más fácil de cometer es filtrar por estado `POSTED` y dejar
 *      fuera los asientos extornados, con lo que su extorno queda huérfano.
 *   2. Que el comprobante viaje con la línea: sin tipo, serie, número y RUC, el contador no puede
 *      armar el registro de compras ni el de ventas.
 *   3. Que el formato propio de la empresa mande sobre el preset, porque los layouts de CONCAR,
 *      CONTASIS y SISCONT cambian entre estudios y no se puede desplegar por cada cliente.
 */
class LedgerExportTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const FROM = '2026-11-01';

    private const TO = '2026-11-30';

    private function entry(string $number, string $date, string $description, string $sourceType, ?string $sourceId, array $lines, string $status = 'POSTED', ?string $reversedBy = null, ?string $sourceNumber = null): string
    {
        $id = (string) Str::uuid();
        DB::table('acc_journal_entries')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'entry_number' => $number,
            'entry_date' => $date, 'period' => substr($date, 0, 7), 'description' => $description,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'source_number' => $sourceNumber,
            'status' => $status, 'reversed_by' => $reversedBy,
            'reason' => $status === 'REVERSED' ? 'Se emitió con el cliente equivocado' : null,
        ]);
        foreach ($lines as $position => $line) {
            DB::table('acc_journal_lines')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'entry_id' => $id,
                'position' => $position + 1, 'account_code' => $line[0],
                'debit' => $line[1], 'credit' => $line[2],
                'party_id' => $line[3] ?? null, 'note' => $line[4] ?? null,
            ]);
        }

        return $id;
    }

    /** Una factura de venta emitida, con su asiento. */
    private function sale(string $customerId, string $partyId): void
    {
        // El cliente de prueba nace con un RUC al azar; en la vida real el comprobante lleva el de su ficha.
        DB::table('organizations')->where('party_id', $partyId)->update(['tax_identifier' => '20100070970']);
        $invoiceId = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $invoiceId, 'tenant_id' => $this->tenantId, 'customer_id' => $customerId,
            'invoice_number' => 'F001-00000123', 'invoice_type' => 'INVOICE', 'status' => 'ISSUED',
            'currency' => 'PEN', 'issue_date' => '2026-11-10', 'due_date' => '2026-12-10',
            'subtotal' => 1000, 'tax_total' => 180, 'total' => 1180, 'balance_due' => 1180,
            'series' => 'F001', 'number' => 123, 'customer_tax_id' => '20100070970', 'customer_name' => 'CLIENTE EJEMPLO S.A.C.',
        ]);
        $this->entry('A-000001', '2026-11-10', 'Venta F001-00000123', 'INVOICE', $invoiceId, [
            ['1212', 1180, 0, $partyId, 'Cuenta por cobrar'],
            ['7041', 0, 1000, null, 'Ingreso'],
            ['40111', 0, 180, null, 'IGV'],
        ], sourceNumber: 'F001-00000123');
    }

    private function build(string $preset = 'generico'): array
    {
        return LedgerExporter::build($this->tenantId, self::FROM, self::TO, LedgerExportFormats::get($preset));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTenant(['CONTABILIDAD', 'FINANZAS']);
        // Sin el plan de cuentas, `check_acc_journal_line()` rechaza cada línea: las cuentas
        // tienen que existir, estar activas y ser imputables.
        \App\Modules\Accounting\Support\Chart::ensure($this->tenantId);
    }

    public function test_el_archivo_incluye_el_asiento_extornado_y_su_extorno_y_cuadra(): void
    {
        // El extorno invierte las líneas y el original queda como REVERSED. Si la exportación
        // filtrara por POSTED entregaría el extorno sin su original, y no cuadraría.
        $reversalId = (string) Str::uuid();
        $original = $this->entry('A-000003', '2026-11-15', 'Venta mal emitida', 'INVOICE', null, [
            ['1212', 118, 0], ['7041', 0, 118],
        ]);
        DB::table('acc_journal_entries')->insert([
            'id' => $reversalId, 'tenant_id' => $this->tenantId, 'entry_number' => 'A-000004',
            'entry_date' => '2026-11-16', 'period' => '2026-11', 'description' => 'Extorno de A-000003',
            'source_type' => 'REVERSAL', 'reversal_of' => $original, 'status' => 'POSTED',
        ]);
        foreach ([['7041', 118, 0], ['1212', 0, 118]] as $position => $line) {
            DB::table('acc_journal_lines')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'entry_id' => $reversalId,
                'position' => $position + 1, 'account_code' => $line[0], 'debit' => $line[1], 'credit' => $line[2],
            ]);
        }
        // Como lo hace el sistema: el original pasa a extornado cuando su extorno ya existe.
        DB::table('acc_journal_entries')->where('id', $original)->update([
            'status' => 'REVERSED', 'reversed_by' => $reversalId, 'reason' => 'Se emitió con el cliente equivocado',
        ]);

        $built = $this->build();

        $this->assertSame(4, $built['totals']['lines'], 'Las cuatro líneas: las del asiento extornado y las del extorno.');
        $this->assertSame(2, $built['totals']['entries']);
        $this->assertSame($built['totals']['debit'], $built['totals']['credit'], 'El archivo tiene que cuadrar.');
    }

    public function test_cada_linea_lleva_el_comprobante_y_el_ruc_de_su_origen(): void
    {
        $customerId = $this->makeCustomer('CLIENTE EJEMPLO S.A.C.');
        $partyId = DB::table('customers')->where('id', $customerId)->value('party_id');
        $this->sale($customerId, $partyId);

        $built = $this->build();
        $index = array_flip($built['columns']);

        foreach ($built['rows'] as $row) {
            $this->assertSame('01', $row[$index['document_type']], 'Una factura es el tipo 01 de la tabla 10 de SUNAT.');
            $this->assertSame('F001', $row[$index['document_serie']]);
            $this->assertSame('123', $row[$index['document_number']]);
            $this->assertSame('10/12/2026', $row[$index['document_due_date']]);
            // El RUC llega incluso en la línea del IGV, que no apunta a ningún tercero: sale del
            // comprobante. Sin eso el contador no puede armar el registro de ventas.
            $this->assertSame('20100070970', $row[$index['party_document']]);
        }
    }

    public function test_concar_escribe_el_importe_en_una_columna_con_su_marca(): void
    {
        $this->entry('A-000001', '2026-11-10', 'Venta', 'INVOICE', null, [['1212', 1180, 0], ['7041', 0, 1180]]);

        $built = $this->build('concar');
        $index = array_flip($built['columns']);

        $this->assertSame('D', $built['rows'][0][$index['debit_credit_flag']]);
        $this->assertSame('1180.00', $built['rows'][0][$index['amount']]);
        $this->assertSame('H', $built['rows'][1][$index['debit_credit_flag']]);
        $this->assertSame('1180.00', $built['rows'][1][$index['amount']]);
        // CONCAR nombra la moneda nacional MN.
        $this->assertSame('MN', $built['rows'][0][$index['currency_code']]);
        // El subdiario sale del tipo de origen.
        $this->assertSame('01', $built['rows'][0][$index['subdiary']]);
    }

    public function test_sin_tipo_de_cambio_la_celda_queda_vacia_y_no_en_uno(): void
    {
        $this->entry('A-000001', '2026-11-10', 'Venta en soles', 'INVOICE', null, [['1212', 100, 0], ['7041', 0, 100]]);

        $built = $this->build();
        $index = array_flip($built['columns']);

        // Poner 1 taparía la diferencia entre «es en soles» y «falta el tipo de cambio».
        $this->assertSame('', $built['rows'][0][$index['exchange_rate']]);
    }

    public function test_los_asientos_de_otro_periodo_no_salen(): void
    {
        $this->entry('A-000001', '2026-10-31', 'Octubre', 'INVOICE', null, [['1212', 100, 0], ['7041', 0, 100]]);
        $this->entry('A-000002', '2026-12-01', 'Diciembre', 'INVOICE', null, [['1212', 100, 0], ['7041', 0, 100]]);

        $this->assertSame(0, $this->build()['totals']['lines']);
    }

    public function test_el_formato_propio_de_la_empresa_manda_sobre_el_preset(): void
    {
        AccountingExportSettings::save($this->tenantId, 'concar', [
            'columns' => ['account_code', 'debit', 'credit'],
            'delimiter' => ';',
            'decimal_separator' => ',',
            'decimals' => 2,
        ]);

        $format = AccountingExportSettings::resolve($this->tenantId, 'concar');

        $this->assertSame(['account_code', 'debit', 'credit'], $format['columns']);
        $this->assertSame(';', $format['delimiter']);
        $this->assertTrue($format['customized']);
        // Lo que la empresa no cambió se mantiene del preset.
        $this->assertSame('CONCAR', $format['label']);
        $this->assertSame('concar', $format['currency']);
    }

    public function test_el_formato_propio_no_acepta_columnas_inventadas_ni_separadores_raros(): void
    {
        AccountingExportSettings::save($this->tenantId, 'concar', [
            'columns' => ['account_code', 'columna_que_no_existe', 'debit'],
            'delimiter' => 'x',
            'date' => 'cualquier cosa',
        ]);

        $stored = AccountingExportSettings::stored($this->tenantId, 'concar');

        $this->assertSame(['account_code', 'debit'], $stored['columns'], 'La columna inventada se descarta.');
        $this->assertArrayNotHasKey('delimiter', $stored);
        $this->assertArrayNotHasKey('date', $stored);
    }

    public function test_devolver_a_fabrica_borra_el_formato_propio(): void
    {
        AccountingExportSettings::save($this->tenantId, 'concar', ['delimiter' => ';']);
        AccountingExportSettings::save($this->tenantId, 'concar', []);

        $this->assertSame([], AccountingExportSettings::stored($this->tenantId, 'concar'));
        $this->assertFalse(AccountingExportSettings::resolve($this->tenantId, 'concar')['customized']);
    }

    public function test_la_descarga_exige_su_propio_permiso(): void
    {
        $viewer = $this->makeUser('Solo ve', ['accounting.view']);

        $this->actingAs($viewer)->getJson('/api/v1/ledger-export/preview?format=generico')->assertOk();
        $this->actingAs($viewer)->get('/api/v1/ledger-export/download?format=generico')->assertForbidden();
    }

    public function test_la_vista_previa_entrega_los_totales_para_que_el_contador_los_cruce(): void
    {
        $user = $this->makeUser('Contador', ['accounting.view', 'accounting.export']);
        $this->entry('A-000001', '2026-11-10', 'Venta', 'INVOICE', null, [['1212', 1180, 0], ['7041', 0, 1180]]);

        $response = $this->actingAs($user)->getJson('/api/v1/ledger-export/preview?format=generico&from='.self::FROM.'&to='.self::TO);

        $response->assertOk();
        $this->assertEquals(1180, $response->json('totals.debit'));
        $this->assertEquals(1180, $response->json('totals.credit'));
        $this->assertSame(1, $response->json('totals.entries'));
        $this->assertTrue($response->json('balanced'));
    }

    public function test_la_base_impide_que_exista_un_asiento_descuadrado(): void
    {
        // Es por esto que la exportación cuadra siempre: hay un disparador diferido
        // (`trg_acc_journal_lines_balanced`) que no deja confirmar un asiento que no cuadre, y la
        // exportación siempre trae asientos completos. La bandera `balanced` de la pantalla es
        // una red, no algo de lo que dependa el resultado.
        // La prueba corre dentro de una transacción que nunca se confirma, así que el disparador
        // diferido no llegaría a correr: SET CONSTRAINTS ALL IMMEDIATE lo hace revisar en ese momento.
        // Primero un asiento que cuadra, para mostrar que no es el SET lo que falla.
        $this->entry('A-000008', '2026-11-10', 'Cuadrado', 'INVOICE', null, [['1212', 100, 0], ['7041', 0, 100]]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->entry('A-000009', '2026-11-10', 'Descuadrado', 'INVOICE', null, [
            ['1212', 100, 0], ['7041', 0, 90],
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }
}
