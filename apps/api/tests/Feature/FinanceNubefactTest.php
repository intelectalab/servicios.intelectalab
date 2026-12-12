<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Credentials\Models\CredentialRecord;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Proveedor real de facturación electrónica (Nubefact): comprueba que el comprobante sale con los
 * nombres y los valores que pide su API, que sus respuestas se traducen bien (aceptado, rechazado
 * y pendiente), que un reintento de algo ya presentado no lo duplica, y que `fiscal:poll` cierra
 * lo que quedó pendiente.
 *
 * No habla con Nubefact: se le finge la respuesta. Lo que se verifica es el contrato — que es lo
 * que se rompería al cambiar el armado del comprobante.
 */
class FinanceNubefactTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['ORDENES_TRABAJO', 'CONTRATOS', 'FINANZAS'];

    private const FINANCE = [
        'billing.view', 'billing.create', 'billing.manage', 'billing.approve',
        'receivables.view', 'payments.view', 'contracts.view',
    ];

    private const URL = 'https://api.nubefact.com/api/v1/03989d1a-6c8c-4b71-b1cd-7d37001deaa0';

    protected function setUp(): void
    {
        parent::setUp();

        // La RUTA pasa por las comprobaciones de los webhooks salientes: se le da una IP pública.
        Webhooks::$resolver = fn () => ['200.48.225.130'];
    }

    protected function tearDown(): void
    {
        Webhooks::$resolver = null;

        parent::tearDown();
    }

    /** Conecta Nubefact a la empresa, con su RUTA y su token en el Credential Vault. */
    private function connectNubefact(User $user): void
    {
        $credential = CredentialRecord::create([
            'tenant_id' => $this->tenantId, 'name' => 'Facturación electrónica · nubefact',
            'credential_type' => 'API_KEY', 'status' => 'ACTIVE', 'created_by' => $user->id,
        ]);
        VaultCrypto::storeVersion($this->tenantId, $credential->id, 'token-de-prueba-0123456789', $user->id, 1, 'Alta');

        DB::table('fiscal_configurations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'country_code' => 'PE',
            'provider_code' => 'nubefact', 'tax_identifier' => '20123456789', 'environment' => 'BETA',
            'configuration' => json_encode(['nubefact' => ['url' => self::URL, 'token_credential_id' => $credential->id]]),
        ]);
    }

    private function event(string $customerId, float $base = 1000): array
    {
        return $this->postJson('/api/v1/billable-events', [
            'customer_id' => $customerId, 'description' => 'Servicio de consultoría', 'base' => $base, 'currency' => 'PEN',
        ])->assertCreated()->json();
    }

    private function issue(string $customerId, float $base = 1000): array
    {
        $draft = $this->postJson('/api/v1/invoices/from-events', ['event_ids' => [$this->event($customerId, $base)['id']], 'type' => 'INVOICE'])->assertCreated()->json();

        return $this->postJson("/api/v1/invoices/{$draft['id']}/issue")->assertOk()->json();
    }

    /** Respuesta de Nubefact cuando SUNAT aceptó. */
    private function accepted(string $fullNumber): array
    {
        return [
            'success' => true, 'aceptada_por_sunat' => true, 'sunat_responsecode' => '0',
            'sunat_description' => "La Factura numero {$fullNumber}, ha sido aceptada",
            'sunat_status' => 'ACEPTADO', 'codigo_hash' => str_repeat('b', 64),
            'enlace_del_cdr' => 'https://api.nubefact.com/cpe/abc.cdr', 'sunat_soap_error' => '[]',
        ];
    }

    public function test_el_comprobante_sale_con_los_campos_que_pide_nubefact(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $this->connectNubefact($user);

        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = json_decode($request->body(), true);

            return Http::response($this->accepted('F001-00000001'));
        });

        $invoice = $this->issue($customer, 1000);

        $this->assertCount(1, $requests, 'No salió exactamente un comprobante.');
        $sent = $requests[0];

        // Cabecera: nombres y códigos del catálogo de Nubefact.
        $this->assertSame('generar_comprobante', $sent['operacion']);
        $this->assertSame(1, $sent['tipo_de_comprobante'], '1 = factura');
        $this->assertSame('F001', $sent['serie']);
        $this->assertSame(1, $sent['numero']);
        $this->assertSame(1, $sent['sunat_transaction'], '1 = venta interna');
        $this->assertSame(6, $sent['cliente_tipo_de_documento'], '6 = RUC');
        $ruc = DB::table('organizations')->join('customers', 'customers.party_id', '=', 'organizations.party_id')
            ->where('customers.id', $customer)->value('organizations.tax_identifier');
        $this->assertSame($ruc, $sent['cliente_numero_de_documento']);
        $this->assertSame('Minera Los Andes SAC', $sent['cliente_denominacion']);
        $this->assertSame(1, $sent['moneda'], '1 = soles');
        $this->assertSame('', $sent['tipo_de_cambio'], 'En soles no viaja tipo de cambio');
        $this->assertFalse($sent['enviar_automaticamente_al_cliente'], 'Los correos los manda el ERP');
        $this->assertFalse($sent['generado_por_contingencia']);

        // Fecha en el formato del manual (d-m-Y).
        $this->assertMatchesRegularExpression('/^\d{2}-\d{2}-\d{4}$/', $sent['fecha_de_emision']);

        // Importes: 2 decimales, punto, sin separador de miles.
        $this->assertSame(['1000.00', '180.00', '1180.00', '18.00'], [
            $sent['total_gravada'], $sent['total_igv'], $sent['total'], $sent['porcentaje_de_igv'],
        ]);

        // Líneas: valor unitario sin IGV, precio unitario con IGV, y los dos cuadran con el total.
        $this->assertCount(1, $sent['items']);
        $line = $sent['items'][0];
        $this->assertSame('ZZ', $line['unidad_de_medida'], 'ZZ = servicio');
        $this->assertSame(1, $line['tipo_de_igv'], '1 = gravado, operación onerosa');
        $this->assertSame(['1.00', '1000.00', '1180.00', '1000.00', '180.00', '1180.00'], [
            $line['cantidad'], $line['valor_unitario'], $line['precio_unitario'],
            $line['subtotal'], $line['igv'], $line['total'],
        ]);

        // Y la respuesta queda guardada.
        $detail = $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->json();
        $this->assertSame('ACCEPTED', $detail['fiscal_status']);
        $document = DB::table('fiscal_documents')->where('invoice_id', $invoice['id'])->first();
        $this->assertSame(['ACCEPTED', '0', str_repeat('b', 64)], [$document->status, $document->sunat_status, $document->xml_hash]);
        $this->assertNotNull($document->accepted_at);
    }

    public function test_el_token_viaja_en_la_cabecera_y_nunca_se_guarda(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $this->connectNubefact($user);

        $headers = [];
        Http::fake(function ($request) use (&$headers) {
            $headers = $request->headers();

            return Http::response($this->accepted('F001-00000001'));
        });

        $invoice = $this->issue($customer, 100);

        $this->assertSame('Token token=token-de-prueba-0123456789', $headers['Authorization'][0] ?? null);

        // Lo guardado de la respuesta no lleva el token por ningún lado.
        $stored = (string) DB::table('fiscal_documents')->where('invoice_id', $invoice['id'])->value('provider_response');
        $this->assertStringNotContainsString('token-de-prueba', $stored);
    }

    public function test_un_rechazo_de_sunat_queda_con_su_motivo_y_se_reintenta(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $this->connectNubefact($user);

        Http::fake(fn () => Http::response(['errors' => 'El RUC del receptor no es válido']));
        $invoice = $this->issue($customer, 100);

        $detail = $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->json();
        $this->assertSame('REJECTED', $detail['fiscal_status']);
        $this->assertStringContainsString('RUC del receptor no es válido', $detail['fiscal_response']);
        // El comprobante sigue emitido: el rechazo es del envío, no de la emisión.
        $this->assertSame('ISSUED', $detail['status']);

        // Reintento con respuesta buena: queda aceptado y sin duplicar su fila.
        // Http::fake acumula: la primera respuesta simulada gana. Se empieza de cero para que la nueva valga.
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(fn () => Http::response($this->accepted('F001-00000001')));
        $this->postJson("/api/v1/invoices/{$invoice['id']}/fiscal-retry")->assertOk();
        $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('fiscal_status', 'ACCEPTED');
        $this->assertSame(1, DB::table('fiscal_documents')->where('invoice_id', $invoice['id'])->count());
    }

    public function test_reenviar_algo_ya_presentado_consulta_en_vez_de_duplicar(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $this->connectNubefact($user);

        // Nubefact dice "ya existe"; el ERP pregunta en qué quedó y se queda con eso.
        $operations = [];
        Http::fake(function ($request) use (&$operations) {
            $payload = json_decode($request->body(), true);
            $operations[] = $payload['operacion'];

            return $payload['operacion'] === 'generar_comprobante'
                ? Http::response(['errors' => 'El comprobante ya existe'])
                : Http::response($this->accepted('F001-00000001'));
        });

        $invoice = $this->issue($customer, 100);

        $this->assertSame(['generar_comprobante', 'consultar_comprobante'], $operations);
        $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('fiscal_status', 'ACCEPTED');
    }

    public function test_fiscal_poll_cierra_un_comprobante_que_quedo_pendiente(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $this->connectNubefact($user);

        // Nubefact lo recibió, SUNAT aún no contesta.
        Http::fake(fn () => Http::response(['success' => true, 'sunat_status' => 'NO CONSULTADO']));
        $invoice = $this->issue($customer, 100);
        $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('fiscal_status', 'PENDING');
        $sentAt = DB::table('fiscal_documents')->where('invoice_id', $invoice['id'])->value('sent_at');
        $this->assertNotNull($sentAt, 'Un pendiente del proveedor sí deja su fila, con la hora de envío.');

        // Ahora SUNAT ya resolvió: la tarea lo cierra.
        // Http::fake acumula: la primera respuesta simulada gana. Se empieza de cero para que la nueva valga.
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        $operations = [];
        Http::fake(function ($request) use (&$operations) {
            $operations[] = json_decode($request->body(), true)['operacion'];

            return Http::response($this->accepted('F001-00000001'));
        });

        // --minutes=0 se normaliza a 1; se viaja en el tiempo para no esperar.
        $this->travel(10)->minutes();
        $this->artisan('fiscal:poll')->assertSuccessful();

        $this->assertSame(['consultar_comprobante'], $operations, 'Una consulta no debe volver a emitir.');
        $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('fiscal_status', 'ACCEPTED');
        // La hora de envío es la del envío, no la de la consulta.
        $this->assertEquals($sentAt, DB::table('fiscal_documents')->where('invoice_id', $invoice['id'])->value('sent_at'));
    }

    public function test_sin_ruta_ni_token_el_comprobante_queda_rechazado_con_su_motivo(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer();
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        // Proveedor elegido pero sin credenciales: es el estado en el que queda una empresa a medio configurar.
        DB::table('fiscal_configurations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'country_code' => 'PE',
            'provider_code' => 'nubefact', 'tax_identifier' => '20123456789', 'environment' => 'BETA',
        ]);

        Http::fake(fn () => Http::response($this->accepted('F001-00000001')));
        $invoice = $this->issue($customer, 100);

        $detail = $this->getJson("/api/v1/invoices/{$invoice['id']}")->assertOk()->json();
        $this->assertSame('REJECTED', $detail['fiscal_status']);
        $this->assertStringContainsString('No se pudo comunicar', $detail['fiscal_response']);
        Http::assertNothingSent();
    }
}
