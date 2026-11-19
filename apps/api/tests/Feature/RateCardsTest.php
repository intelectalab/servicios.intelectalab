<?php

namespace Tests\Feature;

use App\Services\AuditCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Tarifarios (D-34, RN-COM-16): estados, líneas solo en borrador, sin vigencias cruzadas, versión
 * nueva, orden de resolución (contrato > cliente > general > catálogo) y origen del precio en la
 * línea de la cotización.
 */
class RateCardsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['SERVICIOS', 'COTIZACIONES', 'CONTRATOS'];

    private const COMMERCIAL = [
        'rate_cards.view', 'rate_cards.create', 'rate_cards.manage', 'rate_cards.export',
        'services.view', 'quotations.view', 'quotations.manage', 'contracts.view', 'contracts.manage', 'core.view',
    ];

    private function pricedService(string $name, float $price): string
    {
        $id = $this->makeService($name);
        DB::table('service_prices')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'service_id' => $id, 'currency' => 'PEN', 'amount' => $price,
            'valid_from' => now()->subYear()->toDateString(), 'active' => true, 'created_at' => now()->subYear(),
        ]);

        return $id;
    }

    private function card(array $data, array $lines): array
    {
        $card = $this->postJson('/api/v1/rate-cards', ['currency' => 'PEN', 'valid_from' => now('America/Lima')->subMonth()->toDateString(), ...$data])
            ->assertCreated()->json();
        foreach ($lines as $serviceId => $price) {
            $card = $this->putJson("/api/v1/rate-cards/{$card['id']}/lines", ['service_id' => $serviceId, 'unit_price' => $price])->assertOk()->json();
        }

        return $card;
    }

    public function test_rate_cards_resolve_prices_in_order_and_never_overlap(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Gerencia comercial', self::COMMERCIAL);
        $viewer = $this->makeUser('Ventas', ['rate_cards.view', 'quotations.view']);
        $this->as($user);
        $support = $this->pricedService('Soporte mensual', 380);
        $audit = $this->pricedService('Auditoría', 1000);
        $minera = $this->makeCustomer('Minera Los Andes SAC');
        $clinica = $this->makeCustomer('Clínica Santa Lucía SAC');

        // Sin tarifarios: el catálogo.
        $this->getJson("/api/v1/rate-cards/resolve?service_id={$support}&customer_id={$minera}")->assertOk()
            ->assertJsonPath('source', 'CATALOG')->assertJsonPath('unit_price', 380);

        // General y del cliente; las líneas exigen precio y no se activa vacío.
        $general = $this->card(['name' => 'Tarifario 2026'], [$support => 350, $audit => 900]);
        $this->assertEquals(['TAR-'.date('Y').'-0001', 'DRAFT', 2], [$general['code'], $general['status'], count($general['lines'])]);
        $this->putJson("/api/v1/rate-cards/{$general['id']}/lines", ['service_id' => $support, 'unit_price' => 0])->assertStatus(422);
        $empty = $this->postJson('/api/v1/rate-cards', ['name' => 'Vacío', 'currency' => 'PEN', 'valid_from' => '2027-01-01'])->assertCreated()->json('id');
        $this->postJson("/api/v1/rate-cards/{$empty}/activate")->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->postJson("/api/v1/rate-cards/{$general['id']}/activate")->assertOk()->assertJsonPath('status', 'ACTIVE');
        $mine = $this->card(['name' => 'Minera 2026', 'customer_id' => $minera], [$support => 320]);
        $this->postJson("/api/v1/rate-cards/{$mine['id']}/activate")->assertOk();

        // Otro general vigente en las mismas fechas: no (también la base).
        $other = $this->card(['name' => 'Otro general'], [$support => 300]);
        $this->postJson("/api/v1/rate-cards/{$other['id']}/activate")->assertStatus(422)->assertJsonValidationErrors('valid_from');
        $this->assertDatabaseRejects(fn () => DB::table('rate_cards')->where('id', $other['id'])->update(['status' => 'ACTIVE', 'activated_at' => now()]));

        // Vigente: sus líneas no cambian (la base) y su cliente tampoco.
        $this->putJson("/api/v1/rate-cards/{$general['id']}/lines", ['service_id' => $support, 'unit_price' => 1])->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('rate_card_lines')->where('rate_card_id', $general['id'])->update(['unit_price' => 1]));
        $this->assertDatabaseRejects(fn () => DB::table('rate_card_lines')->where('rate_card_id', $general['id'])->delete());
        $this->assertDatabaseRejects(fn () => DB::table('rate_cards')->where('id', $general['id'])->update(['customer_id' => $minera]));

        // Orden: cliente > general > catálogo.
        $resolve = fn (string $service, string $customer) => $this->getJson("/api/v1/rate-cards/resolve?service_id={$service}&customer_id={$customer}")->assertOk()->json();
        $this->assertEquals(['CUSTOMER', 320.0], [$resolve($support, $minera)['source'], $resolve($support, $minera)['unit_price']]);
        $this->assertEquals(['GENERAL', 900.0], [$resolve($audit, $minera)['source'], $resolve($audit, $minera)['unit_price']]);
        $this->assertEquals(['GENERAL', 350.0], [$resolve($support, $clinica)['source'], $resolve($support, $clinica)['unit_price']]);

        // Contrato con tarifario: manda sobre el del cliente.
        [$contractId] = $this->makeContract(customerId: $minera, status: 'DRAFT');
        // Un segundo tarifario de la minera en fechas que se cruzan: la base no lo deja.
        $special = $this->card(['name' => 'Contrato especial', 'customer_id' => $minera, 'valid_from' => '2030-01-01'], [$support => 300]);
        $this->postJson("/api/v1/rate-cards/{$special['id']}/activate")->assertStatus(422);
        $this->putJson("/api/v1/contracts/{$contractId}", ['start_date' => '2026-01-01', 'end_date' => '2027-01-01', 'sla_level' => 'ESTANDAR', 'rate_card_id' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonValidationErrors('rate_card_id');
        $this->putJson("/api/v1/contracts/{$contractId}", ['start_date' => '2026-01-01', 'end_date' => '2027-01-01', 'sla_level' => 'ESTANDAR', 'rate_card_id' => $general['id']])
            ->assertOk()->assertJsonPath('rate_card.code', $general['code']);
        // Editarlo sin el campo no le quita el tarifario.
        $this->putJson("/api/v1/contracts/{$contractId}", ['start_date' => '2026-01-01', 'end_date' => '2027-02-01', 'sla_level' => 'ESTANDAR'])
            ->assertOk()->assertJsonPath('rate_card.code', $general['code']);
        DB::table('contracts')->where('id', $contractId)->update(['status' => 'ACTIVE']);
        // El del contrato (el general, 350) manda sobre el del cliente (320).
        $this->assertEquals(['CONTRACT', 350.0], [$resolve($support, $minera)['source'], $resolve($support, $minera)['unit_price']]);

        // La cotización guarda de dónde salió cada precio.
        $quotation = $this->postJson('/api/v1/quotations', ['customer_id' => $clinica, 'items' => [
            ['service_id' => $support, 'description' => 'Soporte', 'quantity' => 1, 'unit_price' => 350, 'tax_rate' => 18],
            ['service_id' => $audit, 'description' => 'Auditoría', 'quantity' => 1, 'unit_price' => 850, 'tax_rate' => 18],
        ]])->assertCreated()->json('id');
        $this->assertEquals(['GENERAL', 'MANUAL'], DB::table('quotation_items')->where('quotation_id', $quotation)->orderBy('unit_price')->pluck('price_source')->all());
        $this->assertEquals($general['id'], DB::table('quotation_items')->where('quotation_id', $quotation)->where('price_source', 'GENERAL')->value('rate_card_id'));

        // Versión nueva: copia las líneas en borrador; al activarla, la vigente vence el día anterior.
        $version = $this->postJson("/api/v1/rate-cards/{$general['id']}/version")->assertCreated()->json();
        $this->postJson("/api/v1/rate-cards/{$general['id']}/version")->assertStatus(422);
        $this->assertEquals(['DRAFT', 2, $general['id']], [$version['status'], count($version['lines']), $version['previous']['id']]);
        $this->putJson("/api/v1/rate-cards/{$version['id']}/lines", ['service_id' => $support, 'unit_price' => 360])->assertOk();
        $this->postJson("/api/v1/rate-cards/{$version['id']}/activate")->assertOk();
        $old = $this->getJson("/api/v1/rate-cards/{$general['id']}")->assertOk()->json();
        $this->assertEquals(['EXPIRED', now('America/Lima')->toDateString()], [$old['status'], $old['valid_to']]);
        $this->assertDatabaseRejects(fn () => DB::table('rate_cards')->where('id', $general['id'])->update(['status' => 'ACTIVE']));

        // Dar de baja pide motivo; vencido, deja de aplicarse.
        $this->postJson("/api/v1/rate-cards/{$version['id']}/expire")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->getJson('/api/v1/rate-cards?status=ACTIVE')->assertOk()->assertJsonPath('kpis.active', 2);

        // Ventas ve, no crea; exportar pide su permiso.
        $this->as($viewer);
        $this->getJson('/api/v1/rate-cards')->assertOk();
        $this->postJson('/api/v1/rate-cards', ['name' => 'X', 'currency' => 'PEN', 'valid_from' => '2027-01-01'])->assertForbidden();
        $this->getJson('/api/v1/rate-cards?export=1')->assertForbidden();
        $this->getJson("/api/v1/price-resolve?service_id={$support}&customer_id={$clinica}")->assertOk();

        foreach (DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'like', 'rate_card%')->pluck('action')->unique() as $action) {
            $this->assertNotEquals($action, AuditCatalog::actionLabel($action));
        }
    }
}
