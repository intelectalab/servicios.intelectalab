<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Credentials\Models\CredentialRecord;
use App\Modules\Finance\Gateways\PaymentGateway;
use App\Modules\Finance\Gateways\PaymentOutcome;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Pasarelas de pago del portal. Lo que se comprueba es lo que toca dinero:
 *
 * - un aviso con firma mala no mueve nada;
 * - un aviso bueno deja el cobro, con su movimiento y aplicado a la cuenta por cobrar;
 * - el mismo aviso dos veces cobra una sola vez (las pasarelas reintentan);
 * - si el importe del proveedor no cuadra con el intento, no se registra cobro;
 * - un comprobante no se paga dos veces;
 * - la firma de Izipay y el manifest de Mercado Pago se validan como ellos los definen.
 */
class PaymentGatewayTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['ORDENES_TRABAJO', 'CONTRATOS', 'FINANZAS', 'CONTABILIDAD', 'PORTAL'];

    private const FINANCE = [
        'billing.view', 'billing.create', 'billing.manage', 'billing.approve',
        'receivables.view', 'payments.view', 'contracts.view',
        'payment_gateways.view', 'payment_gateways.manage',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Webhooks::$resolver = fn () => ['200.48.225.130'];
        // La pasarela de prueba se registra bajo un código real: la base y la ruta solo aceptan
        // izipay, mercadopago y paypal, y esa restricción no se relaja para probar.
        config(['payments.providers' => ['izipay' => FakePaymentGateway::class]]);
        FakePaymentGateway::reset();
    }

    protected function tearDown(): void
    {
        Webhooks::$resolver = null;

        parent::tearDown();
    }

    /** Conecta la pasarela de prueba y devuelve su id de conexión. */
    private function connect(User $user, string $provider = 'izipay'): string
    {
        $secret = CredentialRecord::create([
            'tenant_id' => $this->tenantId, 'name' => 'Clave de prueba', 'credential_type' => 'API_KEY',
            'status' => 'ACTIVE', 'created_by' => $user->id,
        ]);
        VaultCrypto::storeVersion($this->tenantId, $secret->id, 'clave-secreta-de-prueba', $user->id, 1, 'Alta');

        $id = (string) Str::uuid();
        DB::table('payment_gateway_connections')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'provider' => $provider, 'status' => 'ACTIVE',
            'environment' => 'TEST', 'merchant_id' => 'TIENDA-1', 'public_key' => 'pk_test',
            'secret_credential_id' => $secret->id, 'webhook_credential_id' => $secret->id,
            'configuration' => json_encode(['webhook_id' => 'WH-1']), 'created_by' => $user->id,
        ]);

        return $id;
    }

    private function issue(string $customerId, float $base = 1000, string $currency = 'PEN'): array
    {
        $event = $this->postJson('/api/v1/billable-events', [
            'customer_id' => $customerId, 'description' => 'Servicio de consultoría', 'base' => $base, 'currency' => $currency,
        ])->assertCreated()->json();
        $draft = $this->postJson('/api/v1/invoices/from-events', ['event_ids' => [$event['id']], 'type' => 'INVOICE'])->assertCreated()->json();

        return $this->postJson("/api/v1/invoices/{$draft['id']}/issue")->assertOk()->json();
    }

    /** Prepara empresa, usuario de backoffice, cliente, comprobante emitido y pasarela activa. */
    private function scenario(): array
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        DB::table('companies')->where('tenant_id', $this->tenantId)->update(['tax_identifier' => '20123456789']);
        $invoice = $this->issue($customer, 1000);
        $connectionId = $this->connect($user);

        return [$user, $customer, $invoice, $connectionId];
    }

    /** Abre el intento llamando al servicio (el portal usa la misma ruta). */
    private function startIntent(array $invoice): object
    {
        $row = \App\Modules\Finance\Models\Invoice::ignoringAccessScope()->where('tenant_id', $this->tenantId)->find($invoice['id']);
        \App\Modules\Finance\Gateways\PaymentIntents::start($this->tenantId, $row, 'izipay', null, [
            'name' => 'Cliente Prueba', 'email' => 'cliente@example.com', 'document' => '20123456789',
            'return_url' => 'https://portal.example.com/ok', 'cancel_url' => 'https://portal.example.com/no',
        ]);

        return DB::table('payment_intents')->where('tenant_id', $this->tenantId)->where('invoice_id', $invoice['id'])->first();
    }

    private function webhook(string $connectionId, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/webhooks/payments/izipay/{$connectionId}", $payload);
    }

    public function test_un_aviso_con_firma_mala_no_mueve_nada(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);

        FakePaymentGateway::$signatureOk = false;
        $this->webhook($connectionId, ['reference' => $intent->reference, 'status' => 'PAID', 'amount' => 1180])->assertStatus(202);

        $this->assertSame('PENDING', DB::table('payment_intents')->where('id', $intent->id)->value('status'));
        $this->assertSame(0, DB::table('payments')->where('tenant_id', $this->tenantId)->count());
        // Un aviso descartado no se guarda: si luego llega bien, tiene que poder procesarse.
        $this->assertSame(0, DB::table('payment_webhook_events')->where('provider', 'izipay')->count());
    }

    public function test_un_aviso_bueno_deja_el_cobro_aplicado_a_su_cuenta(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);

        $this->webhook($connectionId, [
            'event_id' => 'evt-1', 'reference' => $intent->reference, 'status' => 'PAID',
            'amount' => 1180, 'currency' => 'PEN', 'provider_reference' => 'TX-9',
        ])->assertStatus(202);

        $intentRow = DB::table('payment_intents')->where('id', $intent->id)->first();
        $this->assertSame('PAID', $intentRow->status);
        $this->assertNotNull($intentRow->payment_id);
        $this->assertNotNull($intentRow->paid_at);

        // El cobro es uno normal, de pasarela y del portal.
        $payment = DB::table('payments')->where('id', $intentRow->payment_id)->first();
        $this->assertSame(['PASARELA', 'GATEWAY', 'TX-9'], [$payment->payment_method, $payment->source, $payment->provider_reference]);
        $this->assertEquals(1180, $payment->amount);
        $this->assertStringStartsWith('PAG-', $payment->payment_number);

        // Y quedó aplicado: la cuenta por cobrar del comprobante no tiene saldo.
        $receivable = DB::table('receivables')->where('tenant_id', $this->tenantId)->where('invoice_id', $invoice['id'])->first();
        $this->assertEquals(0, round((float) $receivable->balance_amount, 2));
        $this->assertSame('ALLOCATED', DB::table('payments')->where('id', $payment->id)->value('status'));

        // Y dejó su asiento, como cualquier cobro.
        $this->assertTrue(DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_id', $payment->id)->exists());
    }

    public function test_el_mismo_aviso_dos_veces_cobra_una_sola_vez(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);

        $aviso = [
            'event_id' => 'evt-repetido', 'reference' => $intent->reference, 'status' => 'PAID',
            'amount' => 1180, 'currency' => 'PEN', 'provider_reference' => 'TX-9',
        ];
        $this->webhook($connectionId, $aviso)->assertStatus(202);
        $this->webhook($connectionId, $aviso)->assertStatus(202)->assertJsonPath('duplicate', true);

        $this->assertSame(1, DB::table('payments')->where('tenant_id', $this->tenantId)->count());
        $this->assertSame(1, DB::table('payment_webhook_events')->where('provider', 'izipay')->count());
    }

    /** Aunque el aviso llegue con otro identificador, el intento ya pagado no vuelve a cobrar. */
    public function test_dos_avisos_distintos_del_mismo_pago_tampoco_cobran_dos_veces(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);

        foreach (['evt-a', 'evt-b'] as $eventId) {
            $this->webhook($connectionId, [
                'event_id' => $eventId, 'reference' => $intent->reference, 'status' => 'PAID',
                'amount' => 1180, 'currency' => 'PEN', 'provider_reference' => 'TX-9',
            ])->assertStatus(202);
        }

        $this->assertSame(2, DB::table('payment_webhook_events')->where('provider', 'izipay')->count());
        $this->assertSame(1, DB::table('payments')->where('tenant_id', $this->tenantId)->count());
    }

    public function test_si_el_importe_no_cuadra_no_se_registra_cobro(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);

        // El proveedor dice haber cobrado menos de lo que pedía el intento.
        $this->webhook($connectionId, [
            'event_id' => 'evt-raro', 'reference' => $intent->reference, 'status' => 'PAID',
            'amount' => 900, 'currency' => 'PEN', 'provider_reference' => 'TX-raro',
        ])->assertStatus(202);

        $row = DB::table('payment_intents')->where('id', $intent->id)->first();
        $this->assertSame('FAILED', $row->status);
        $this->assertNull($row->payment_id);
        $this->assertStringContainsString('900', (string) $row->failure_reason);
        $this->assertSame(0, DB::table('payments')->where('tenant_id', $this->tenantId)->count());

        // Y la cuenta por cobrar sigue abierta: nadie cobró.
        $receivable = DB::table('receivables')->where('tenant_id', $this->tenantId)->where('invoice_id', $invoice['id'])->first();
        $this->assertEquals(1180, round((float) $receivable->balance_amount, 2));
    }

    public function test_un_comprobante_no_se_paga_dos_veces(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);
        $this->webhook($connectionId, [
            'event_id' => 'evt-1', 'reference' => $intent->reference, 'status' => 'PAID',
            'amount' => 1180, 'currency' => 'PEN', 'provider_reference' => 'TX-9',
        ])->assertStatus(202);

        // Abrir otro intento del mismo comprobante ya no se puede.
        $row = \App\Modules\Finance\Models\Invoice::ignoringAccessScope()->where('tenant_id', $this->tenantId)->find($invoice['id']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Modules\Finance\Gateways\PaymentIntents::start($this->tenantId, $row, 'izipay', null, [
            'name' => null, 'email' => null, 'document' => null,
            'return_url' => 'https://portal.example.com/ok', 'cancel_url' => 'https://portal.example.com/no',
        ]);
    }

    public function test_un_aviso_de_una_conexion_inactiva_se_descarta(): void
    {
        [, , $invoice, $connectionId] = $this->scenario();
        $intent = $this->startIntent($invoice);
        DB::table('payment_gateway_connections')->where('id', $connectionId)->update(['status' => 'INACTIVE']);

        $this->webhook($connectionId, [
            'event_id' => 'evt-1', 'reference' => $intent->reference, 'status' => 'PAID',
            'amount' => 1180, 'currency' => 'PEN',
        ])->assertStatus(202);

        $this->assertSame(0, DB::table('payments')->where('tenant_id', $this->tenantId)->count());
    }

    public function test_payments_poll_cierra_un_pago_cuyo_aviso_se_perdio(): void
    {
        [, , $invoice, ] = $this->scenario();
        $intent = $this->startIntent($invoice);

        // Nunca llegó el aviso, pero la pasarela dice que sí se pagó.
        FakePaymentGateway::$fetch = PaymentOutcome::paid(1180, 'PEN', 'TX-rescatado', 'Pagado.', []);
        $this->travel(10)->minutes();
        $this->artisan('payments:poll')->assertSuccessful();

        $row = DB::table('payment_intents')->where('id', $intent->id)->first();
        $this->assertSame('PAID', $row->status);
        $this->assertSame(1, DB::table('payments')->where('tenant_id', $this->tenantId)->count());
        $this->assertSame('TX-rescatado', DB::table('payments')->where('id', $row->payment_id)->value('provider_reference'));
    }

    // ------------------------------------------------------------------ firmas reales

    /** Izipay firma `kr-answer` con HMAC-SHA256; con la clave equivocada no se acepta. */
    public function test_izipay_valida_su_firma(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);

        $key = 'clave-hmac-de-izipay';
        $credential = CredentialRecord::create([
            'tenant_id' => $this->tenantId, 'name' => 'HMAC Izipay', 'credential_type' => 'WEBHOOK',
            'status' => 'ACTIVE', 'created_by' => $user->id,
        ]);
        VaultCrypto::storeVersion($this->tenantId, $credential->id, $key, $user->id, 1, 'Alta');

        $connection = (object) [
            'merchant_id' => 'TIENDA', 'public_key' => 'pk', 'environment' => 'TEST',
            'secret_credential_id' => $credential->id, 'webhook_credential_id' => $credential->id,
            'configuration' => '{}',
        ];

        $answer = json_encode([
            'orderStatus' => 'PAID',
            'orderDetails' => ['orderId' => 'PAG-F00100000001-ABCDEF', 'orderCurrency' => 'PEN'],
            'transactions' => [['uuid' => 'tx-1', 'amount' => 118000, 'currency' => 'PEN']],
        ]);
        $gateway = new \App\Modules\Finance\Gateways\Providers\IzipayGateway;

        $body = http_build_query([
            'kr-answer' => $answer,
            'kr-hash' => hash_hmac('sha256', $answer, $key),
            'kr-hash-key' => 'sha256_hmac',
        ]);
        $event = $gateway->verify($connection, $body, [], []);
        $this->assertIsArray($event, 'Una firma buena tiene que aceptarse.');
        $this->assertSame('PAG-F00100000001-ABCDEF', $event['reference']);
        $this->assertTrue($event['outcome']->paidOk());
        // Izipay informa céntimos: 118000 son 1180.00.
        $this->assertEquals(1180.0, $event['outcome']->amount);
        $this->assertSame('PEN', $event['outcome']->currency);

        $malo = http_build_query([
            'kr-answer' => $answer,
            'kr-hash' => hash_hmac('sha256', $answer, 'otra-clave'),
            'kr-hash-key' => 'sha256_hmac',
        ]);
        $this->assertNull($gateway->verify($connection, $malo, [], []), 'Una firma mala tiene que rechazarse.');
    }

    /** Mercado Pago firma `id:<data.id>;request-id:<x-request-id>;ts:<ts>;` con su clave de webhooks. */
    public function test_mercadopago_valida_su_manifest(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->as($user);

        $secret = 'clave-webhooks-mp';
        $credential = CredentialRecord::create([
            'tenant_id' => $this->tenantId, 'name' => 'Webhooks MP', 'credential_type' => 'WEBHOOK',
            'status' => 'ACTIVE', 'created_by' => $user->id,
        ]);
        VaultCrypto::storeVersion($this->tenantId, $credential->id, $secret, $user->id, 1, 'Alta');
        $token = CredentialRecord::create([
            'tenant_id' => $this->tenantId, 'name' => 'Token MP', 'credential_type' => 'API_KEY',
            'status' => 'ACTIVE', 'created_by' => $user->id,
        ]);
        VaultCrypto::storeVersion($this->tenantId, $token->id, 'APP_USR-token', $user->id, 1, 'Alta');

        $connection = (object) [
            'merchant_id' => 'MP', 'public_key' => null, 'environment' => 'TEST',
            'secret_credential_id' => $token->id, 'webhook_credential_id' => $credential->id,
            'configuration' => '{}',
        ];

        Http::fake(fn () => Http::response([
            'id' => 123456, 'status' => 'approved', 'currency_id' => 'PEN',
            'transaction_amount' => 1180, 'transaction_details' => ['total_paid_amount' => 1180],
            'external_reference' => 'PAG-F00100000001-ABCDEF',
        ]));

        $gateway = new \App\Modules\Finance\Gateways\Providers\MercadoPagoGateway;
        $ts = (string) (time() * 1000);
        $manifest = "id:123456;request-id:req-1;ts:{$ts};";
        $headers = ['x-signature' => "ts={$ts},v1=".hash_hmac('sha256', $manifest, $secret), 'x-request-id' => 'req-1'];

        $event = $gateway->verify($connection, '{}', $headers, ['data.id' => '123456', 'type' => 'payment']);
        $this->assertIsArray($event);
        $this->assertSame('PAG-F00100000001-ABCDEF', $event['reference']);
        $this->assertTrue($event['outcome']->paidOk());
        $this->assertEquals(1180.0, $event['outcome']->amount);

        // Firma con otra clave: se rechaza.
        $headersMalos = ['x-signature' => "ts={$ts},v1=".hash_hmac('sha256', $manifest, 'otra'), 'x-request-id' => 'req-1'];
        $this->assertNull($gateway->verify($connection, '{}', $headersMalos, ['data.id' => '123456']));

        // Aviso viejo: se rechaza aunque la firma sea buena (anti-replay).
        $viejo = (string) ((time() - 3600) * 1000);
        $manifestViejo = "id:123456;request-id:req-1;ts:{$viejo};";
        $headersViejos = ['x-signature' => "ts={$viejo},v1=".hash_hmac('sha256', $manifestViejo, $secret), 'x-request-id' => 'req-1'];
        $this->assertNull($gateway->verify($connection, '{}', $headersViejos, ['data.id' => '123456']));
    }
}

/**
 * Pasarela de prueba: no habla con nadie. El aviso que recibe ya trae el resultado, y se puede
 * decir que su firma no cuadra para comprobar que entonces no se mueve nada.
 */
class FakePaymentGateway implements PaymentGateway
{
    public static bool $signatureOk = true;

    public static ?PaymentOutcome $fetch = null;

    public static array $started = [];

    public static function reset(): void
    {
        self::$signatureOk = true;
        self::$fetch = null;
        self::$started = [];
    }

    public function name(): string
    {
        return 'Pasarela de prueba';
    }

    public function start(object $connection, object $intent, array $context): array
    {
        self::$started[] = $intent->reference;

        return ['kind' => 'redirect', 'provider_reference' => 'ORD-'.$intent->reference, 'url' => 'https://pasarela.example.com/pagar'];
    }

    public function verify(object $connection, string $body, array $headers, array $query): ?array
    {
        if (! self::$signatureOk) {
            return null;
        }
        $data = json_decode($body, true) ?: [];

        return [
            'event_id' => (string) ($data['event_id'] ?? 'evt'),
            'provider_reference' => $data['provider_reference'] ?? null,
            'reference' => $data['reference'] ?? null,
            'outcome' => match ($data['status'] ?? '') {
                'PAID' => PaymentOutcome::paid((float) $data['amount'], (string) ($data['currency'] ?? 'PEN'), $data['provider_reference'] ?? null, 'Pagado.', []),
                'FAILED' => PaymentOutcome::failed('Rechazado por la pasarela.', null, []),
                default => PaymentOutcome::pending('En proceso.', null, []),
            },
        ];
    }

    public function fetch(object $connection, string $providerReference): PaymentOutcome
    {
        return self::$fetch ?? PaymentOutcome::pending('Sin novedad.', $providerReference, []);
    }
}
