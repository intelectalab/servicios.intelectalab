<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

class PaymentBatchTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['FINANZAS', 'COMPRAS', 'CONTABILIDAD'];

    private function makeSupplierWithBank(string $name, string $bank = 'BCP', string $account = '191-12345678-0-12', string $cci = '00219100123456780012'): string
    {
        $partyId = (string) Str::uuid();
        DB::table('parties')->insert([
            'id' => $partyId, 'tenant_id' => $this->tenantId, 'party_type' => 'ORGANIZATION',
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('organizations')->insert([
            'party_id' => $partyId,
            'legal_name' => $name,
            'tax_identifier' => (string) random_int(20100000000, 20999999999),
        ]);
        $id = (string) Str::uuid();
        DB::table('suppliers')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'party_id' => $partyId,
            'bank_name' => $bank, 'bank_account' => preg_replace('/[^0-9-]/', '', $account), 'bank_cci' => $cci,
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function makeCostCenter(string $code = 'CC-OPS'): string
    {
        $id = (string) Str::uuid();
        DB::table('cost_centers')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'code' => $code, 'name' => 'Operaciones', 'active' => true]);

        return $id;
    }

    private function createApprovedPayable(string $supplierId, float $amount, string $currency = 'PEN', float $detraction = 0): array
    {
        $costCenterId = $this->makeCostCenter('CC-'.random_int(100, 999));
        $invoiceId = (string) Str::uuid();
        $subtotal = round($amount / 1.18, 2);
        $tax = round($amount - $subtotal, 2);

        DB::table('supplier_invoices')->insert([
            'id' => $invoiceId, 'tenant_id' => $this->tenantId, 'supplier_id' => $supplierId,
            'cost_center_id' => $costCenterId,
            'supplier_name' => 'Proveedor de Prueba SAC',
            'doc_type' => 'FACTURA', 'doc_number' => 'F001-'.random_int(10000, 99999),
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(15)->toDateString(),
            'currency' => $currency, 'subtotal' => $subtotal, 'tax' => $tax, 'total' => $amount,
            'expense_account' => '6343', 'description' => 'Servicio de mantenimiento',
            'status' => 'APPROVED', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $payableId = (string) Str::uuid();
        DB::table('payables')->insert([
            'id' => $payableId, 'tenant_id' => $this->tenantId, 'supplier_invoice_id' => $invoiceId,
            'supplier_id' => $supplierId, 'currency' => $currency, 'due_date' => now()->addDays(15)->toDateString(),
            'original_amount' => $amount, 'balance_amount' => $amount, 'detraction_amount' => $detraction,
            'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['invoice_id' => $invoiceId, 'payable_id' => $payableId, 'amount' => $amount];
    }

    private function createBankAccount(float $initialBalance = 50000.0, string $currency = 'PEN'): string
    {
        $id = (string) Str::uuid();
        DB::table('financial_accounts')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'code' => 'CTA-'.random_int(100, 999),
            'name' => 'Cuenta BCP Operativa', 'bank_name' => 'BCP', 'account_type' => 'BANK', 'currency' => $currency,
            'account_number' => '191-99887766-0-55', 'cci' => '00219100998877660055',
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($initialBalance > 0) {
            DB::table('bank_movements')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'account_id' => $id,
                'movement_date' => now()->toDateString(), 'description' => 'Saldo inicial',
                'amount' => $initialBalance, 'ref_type' => 'OPENING', 'created_at' => now(),
            ]);
        }

        return $id;
    }

    public function test_can_create_payment_batch_with_multiple_payables(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Tesorero', [
            'payment_batches.view', 'payment_batches.create', 'payables.view', 'treasury.view',
        ]);
        $this->as($user);

        $supp1 = $this->makeSupplierWithBank('Proveedor Uno SAC', 'BCP', '191-11111111-0-11');
        $supp2 = $this->makeSupplierWithBank('Proveedor Dos EIRL', 'BBVA', '0011-22222222-0-22');

        $p1 = $this->createApprovedPayable($supp1, 1500.0);
        $p2 = $this->createApprovedPayable($supp2, 2300.0);
        $bankAcc = $this->createBankAccount(60000.0);

        $res = $this->postJson('/api/v1/payment-batches', [
            'payable_ids' => [$p1['payable_id'], $p2['payable_id']],
            'financial_account_id' => $bankAcc,
            'file_format' => 'BCP',
            'payment_date' => now()->toDateString(),
            'note' => 'Pago de quincena proveedores',
        ])->assertCreated()->json();

        $this->assertEquals('DRAFT', $res['status']);
        $this->assertEquals(2, $res['item_count']);
        $this->assertEquals(3800.0, (float) $res['total_amount']);
        $this->assertNotEmpty($res['number']);

        // No permite agregar una cuenta que ya está en lote activo
        $this->postJson('/api/v1/payment-batches', [
            'payable_ids' => [$p1['payable_id']],
            'financial_account_id' => $bankAcc,
            'file_format' => 'BCP',
        ])->assertStatus(422)->assertJsonValidationErrors('payable_ids');
    }

    public function test_batch_submission_and_segregation_of_functions(): void
    {
        $this->makeTenant(self::MODULES);
        $creator = $this->makeUser('Asistente Pagos', [
            'payment_batches.view', 'payment_batches.create', 'payment_batches.approve', 'payables.view',
        ]);
        $approver = $this->makeUser('Gerente Finanzas', [
            'payment_batches.view', 'payment_batches.approve',
        ]);

        $supp = $this->makeSupplierWithBank('Logística Norte SAC');
        $p = $this->createApprovedPayable($supp, 1200.0);
        $bankAcc = $this->createBankAccount(20000.0);

        // Creador arma el lote y lo envía
        $this->as($creator);
        $batch = $this->postJson('/api/v1/payment-batches', [
            'payable_ids' => [$p['payable_id']],
            'financial_account_id' => $bankAcc,
            'file_format' => 'BCP',
        ])->assertCreated()->json();

        $this->postJson("/api/v1/payment-batches/{$batch['id']}/submit")->assertOk()->assertJsonPath('status', 'SUBMITTED');

        // Segregación: Creador NO puede aprobar su propio lote
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/approve")->assertStatus(422)->assertJsonValidationErrors('approved_by');

        // Otro usuario autorizado sí puede aprobar
        $this->as($approver);
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/approve")->assertOk()->assertJsonPath('status', 'APPROVED');
    }

    public function test_download_bank_files_and_confirm_payment_batch(): void
    {
        $this->makeTenant(self::MODULES);
        $creator = $this->makeUser('Asistente Pagos', [
            'payment_batches.view', 'payment_batches.create', 'payables.view',
        ]);
        $approver = $this->makeUser('Gerente Finanzas', [
            'payment_batches.view', 'payment_batches.approve', 'payment_batches.confirm', 'payables.view',
        ]);

        $supp = $this->makeSupplierWithBank('Soluciones Digitales SAC');
        $p = $this->createApprovedPayable($supp, 3000.0);
        $bankAcc = $this->createBankAccount(50000.0);

        $this->as($creator);
        $batch = $this->postJson('/api/v1/payment-batches', [
            'payable_ids' => [$p['payable_id']],
            'financial_account_id' => $bankAcc,
            'file_format' => 'BCP',
        ])->assertCreated()->json();

        $this->postJson("/api/v1/payment-batches/{$batch['id']}/submit")->assertOk();

        $this->as($approver);
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/approve")->assertOk();

        // Descarga de archivo BCP
        $fileRes = $this->get("/api/v1/payment-batches/{$batch['id']}/file")->assertOk();
        $this->assertStringContainsString('C000001', $fileRes->getContent());

        // El lote pasa a SENT
        $this->getJson("/api/v1/payment-batches/{$batch['id']}")->assertOk()->assertJsonPath('batch.status', 'SENT');

        // Confirmar pago masivo
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/confirm")->assertOk()->assertJsonPath('status', 'CONFIRMED');

        // Verificar que la cuenta por pagar quedó PAGADA (balance = 0)
        $payableRow = DB::table('payables')->where('id', $p['payable_id'])->first();
        $this->assertEquals('PAID', $payableRow->status);
        $this->assertEquals(0.0, (float) $payableRow->balance_amount);

        // Verificar descuento en la cuenta bancaria: 50000 - 3000 = 47000
        $movementsTotal = (float) DB::table('bank_movements')->where('account_id', $bankAcc)->sum('amount');
        $this->assertEquals(47000.0, $movementsTotal);

        // Verificar movimiento bancario registrado
        $movement = DB::table('bank_movements')->where('ref_id', $batch['id'])->first();
        $this->assertNotNull($movement);
        $this->assertEquals(-3000.0, (float) $movement->amount);
    }

    public function test_batch_pays_the_net_with_the_supplier_document_and_guards_its_data(): void
    {
        $tenantId = $this->makeTenant(self::MODULES);
        $creator = $this->makeUser('Asistente Pagos', ['payment_batches.view', 'payment_batches.create', 'payables.view']);
        $approver = $this->makeUser('Gerente Finanzas', ['payment_batches.view', 'payment_batches.approve', 'payment_batches.confirm', 'payables.view']);

        $supp = $this->makeSupplierWithBank('Seguridad Integral SAC');
        $ruc = DB::table('organizations')->where('party_id', DB::table('suppliers')->where('id', $supp)->value('party_id'))->value('tax_identifier');
        // Factura de S/ 1,180 con detracción de S/ 118 sin depositar: al proveedor se le transfieren S/ 1,062.
        $p = $this->createApprovedPayable($supp, 1180.0, 'PEN', 118.0);
        $bankAcc = $this->createBankAccount(1000.0);

        $this->as($creator);
        $batch = $this->postJson('/api/v1/payment-batches', [
            'payable_ids' => [$p['payable_id']], 'financial_account_id' => $bankAcc, 'file_format' => 'BCP',
        ])->assertCreated()->json();
        $this->assertEquals(1062.0, (float) $batch['total_amount']);
        $this->assertEquals(1062.0, (float) $batch['items'][0]['amount']);
        $this->assertSame($ruc, $batch['items'][0]['beneficiary_document']);

        // Un proveedor sin cuenta bancaria no entra al lote (ni con su cuenta de detracciones ni con una inventada).
        $noBank = $this->makeSupplierWithBank('Sin Cuenta EIRL');
        DB::table('suppliers')->where('id', $noBank)->update(['bank_name' => null, 'bank_account' => null, 'bank_cci' => null, 'detraction_account' => '00-000-123456']);
        $q = $this->createApprovedPayable($noBank, 500.0);
        $this->postJson('/api/v1/payment-batches', ['payable_ids' => [$q['payable_id']], 'financial_account_id' => $bankAcc, 'file_format' => 'BCP'])
            ->assertStatus(422)->assertJsonValidationErrors('payable_ids')
            ->assertJsonFragment(['Sin cuenta bancaria registrada (Sin Cuenta EIRL): regístrala en la ficha del proveedor (Clientes y actores), quita esas cuentas del lote o págalas desde Cuentas por pagar.']);

        $this->postJson("/api/v1/payment-batches/{$batch['id']}/submit")->assertOk();
        $this->as($approver);
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/approve")->assertOk();

        // El archivo del banco lleva el RUC real, no ceros.
        $file = $this->get("/api/v1/payment-batches/{$batch['id']}/file")->assertOk()->getContent();
        $this->assertStringContainsString('6'.$ruc, $file);
        $this->assertStringNotContainsString('00000000000000000000', $file);

        // Sin saldo suficiente en la cuenta (S/ 1,000 para S/ 1,062) no se confirma.
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/confirm")->assertStatus(422)->assertJsonValidationErrors('account');
        DB::table('bank_movements')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'account_id' => $bankAcc, 'movement_date' => now()->toDateString(),
            'description' => 'Depósito', 'amount' => 500, 'ref_type' => 'OPENING', 'created_at' => now(),
        ]);
        $this->postJson("/api/v1/payment-batches/{$batch['id']}/confirm")->assertOk()->assertJsonPath('status', 'CONFIRMED');

        // Queda pendiente solo la detracción, como en el pago manual.
        $payable = DB::table('payables')->where('id', $p['payable_id'])->first();
        $this->assertEquals(118.0, (float) $payable->balance_amount);
        $this->assertEquals(-1062.0, (float) DB::table('bank_movements')->where('ref_id', $batch['id'])->value('amount'));

        // Aislamiento por empresa en la base: no se escribe un lote a nombre de otra empresa.
        $this->assertDatabaseRejects(fn () => DB::table('payment_batches')->where('id', $batch['id'])->update(['tenant_id' => (string) Str::uuid()]));
    }

    public function test_the_supplier_bank_account_is_registered_in_its_card_and_used_by_the_batch(): void
    {
        $this->makeTenant([...self::MODULES, 'CLIENTES']);
        $user = $this->makeUser('Tesorero', ['payment_batches.view', 'payment_batches.create', 'payables.view', 'core.view', 'core.manage']);
        $this->as($user);

        $supp = $this->makeSupplierWithBank('Transportes Sur SAC');
        DB::table('suppliers')->where('id', $supp)->update(['bank_name' => null, 'bank_account' => null, 'bank_cci' => null]);
        $partyId = DB::table('suppliers')->where('id', $supp)->value('party_id');
        $p = $this->createApprovedPayable($supp, 800.0);
        $bankAcc = $this->createBankAccount(5000.0);
        $create = fn () => $this->postJson('/api/v1/payment-batches', ['payable_ids' => [$p['payable_id']], 'financial_account_id' => $bankAcc, 'file_format' => 'BCP']);
        $create()->assertStatus(422);

        // Validaciones de la ficha: CCI de 20 dígitos y banco obligatorio con cuenta.
        $this->putJson("/api/v1/parties/{$partyId}/supplier", ['detraction_account' => null, 'bank_name' => 'BCP', 'bank_cci' => '123'])
            ->assertStatus(422)->assertJsonValidationErrors('bank_cci');
        $this->putJson("/api/v1/parties/{$partyId}/supplier", ['detraction_account' => null, 'bank_name' => null, 'bank_account' => '191-12345678-0-12'])
            ->assertStatus(422)->assertJsonValidationErrors('bank_name');

        $this->putJson("/api/v1/parties/{$partyId}/supplier", [
            'detraction_account' => '00-123-456789', 'bank_name' => 'Interbank', 'bank_account' => '200-3001234567', 'bank_cci' => '00320000300123456789',
        ])->assertOk()->assertJsonPath('supplier.bank_cci', '00320000300123456789');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'party.supplier.update')->where('entity_id', $partyId)->count());

        // Una pantalla que solo envía la cuenta de detracciones no borra la bancaria.
        $this->putJson("/api/v1/parties/{$partyId}/supplier", ['detraction_account' => '00-123-456789'])->assertOk()->assertJsonPath('supplier.bank_name', 'Interbank');

        $batch = $create()->assertCreated()->json();
        $this->assertSame(['Interbank', '200-3001234567', '00320000300123456789'], [$batch['items'][0]['beneficiary_bank'], $batch['items'][0]['beneficiary_account'], $batch['items'][0]['beneficiary_cci']]);
    }

    public function test_who_builds_batches_sees_the_bank_accounts_without_the_manual_payment_permission(): void
    {
        $this->makeTenant(self::MODULES);
        $bank = $this->createBankAccount(12000.0);
        // Finanzas arma lotes (los aprueba otra persona) pero no paga a mano.
        $this->as($this->makeUser('Finanzas', ['payment_batches.view', 'payment_batches.create', 'payables.view']));
        $this->getJson('/api/v1/supplier-payments/options')->assertForbidden();
        $accounts = $this->getJson('/api/v1/payment-batches/options')->assertOk()->json('accounts');
        $this->assertSame([$bank], array_column($accounts, 'id'));
        $this->assertEquals(12000.0, $accounts[0]['balance']);

        // Sin permiso de crear lotes, no ve las cuentas.
        $this->as($this->makeUser('Lectura', ['payment_batches.view']));
        $this->getJson('/api/v1/payment-batches/options')->assertForbidden();
    }

    public function test_batches_need_the_purchasing_module(): void
    {
        $this->makeTenant(['FINANZAS', 'CONTABILIDAD']);
        $this->as($this->makeUser('Tesorero', ['payment_batches.view', 'payment_batches.create']));

        $this->getJson('/api/v1/payment-batches')->assertForbidden()->assertJsonPath('code', 'MODULE_DISABLED');
    }
}
