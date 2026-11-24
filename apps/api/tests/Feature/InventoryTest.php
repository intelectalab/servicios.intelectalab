<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Inventario y almacén (kit v1.5 D-42, RN-INV-01…08): promedio ponderado, kárdex solo alta, stock
 * nunca negativo (también en la base), consumo en un proyecto con su costo y su asiento, devolución,
 * traslados con diferencia, tomas con segregación, ingreso desde la orden de compra, alcance del
 * técnico en su almacén móvil, reposición e importación.
 */
class InventoryTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['INVENTARIO', 'PROYECTOS', 'COMPRAS', 'CONTABILIDAD', 'FINANZAS'];

    private const ALL = ['inventory.view', 'inventory.create', 'inventory.manage', 'inventory.approve', 'inventory.export', 'projects.view', 'cost_entries.view'];

    private function scope(User $user, string $scope): void
    {
        $roleId = DB::table('user_roles')->where('user_id', $user->id)->value('role_id');
        DB::table('role_scopes')->insert(['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'resource' => 'inventory', 'scope' => $scope]);
    }

    private function warehouse(array $data = []): array
    {
        return $this->postJson('/api/v1/inventory/warehouses', ['name' => 'Almacén principal', 'kind' => 'MAIN', ...$data])->assertCreated()->json();
    }

    private function item(array $data = []): array
    {
        return $this->postJson('/api/v1/inventory/items', ['name' => 'Cable THW 14 AWG', 'kind' => 'MATERIAL', 'unit' => 'MTR', 'default_cost' => 5, ...$data])->assertCreated()->json();
    }

    private function move(array $data)
    {
        return $this->postJson('/api/v1/inventory/movements', $data);
    }

    private function project(): string
    {
        $customer = $this->makeCustomer();
        $id = (string) Str::uuid();
        DB::table('projects')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'customer_id' => $customer, 'code' => 'PRY-T-'.Str::random(4), 'name' => 'Instalación eléctrica',
            'status' => 'IN_PROGRESS', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function entryLines(string $sourceId): array
    {
        $entry = DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_type', 'INVENTORY')->where('source_id', $sourceId)->value('id');
        $this->assertNotNull($entry, 'Falta el asiento.');

        return DB::table('acc_journal_lines')->where('entry_id', $entry)->get()->groupBy('account_code')
            ->map(fn ($l) => [round((float) $l->sum('debit'), 2), round((float) $l->sum('credit'), 2)])->all();
    }

    public function test_weighted_average_kardex_insufficient_stock_and_consumption_with_cost_and_entry(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Almacén', self::ALL);
        $this->scope($user, 'TENANT');
        $this->as($user);

        $main = $this->warehouse();
        $cable = $this->item();
        $this->assertEquals(['ALM-'.date('Y').'-0001', 'ART-'.date('Y').'-0001', '2511'], [$main['code'], $cable['code'], $cable['account_code']]);
        $this->postJson('/api/v1/inventory/warehouses', ['name' => 'Camioneta', 'kind' => 'MOBILE'])->assertStatus(422)->assertJsonValidationErrors('custodian_id');

        // RN-INV-02: entrada 10 a 5 + entrada 10 a 7 → promedio 6.
        $this->move(['type' => 'INITIAL', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 10, 'unit_cost' => 5])->assertCreated();
        $this->move(['type' => 'INITIAL', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 1])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->move(['type' => 'ADJUSTMENT_IN', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 10, 'unit_cost' => 7])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $in = $this->move(['type' => 'ADJUSTMENT_IN', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 10, 'unit_cost' => 7, 'reason' => 'Sobrante encontrado'])
            ->assertCreated()->json();
        $this->assertEquals([20.0, 6.0], [$in['balance_after'], $in['avg_cost_after']]);
        $this->assertEquals(['2511' => [70.0, 0.0], '6563' => [0.0, 70.0]], $this->entryLines($in['id']));

        // RN-INV-01: una salida mayor al saldo se rechaza con INSUFFICIENT_STOCK.
        $this->move(['type' => 'ADJUSTMENT_OUT', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 25, 'reason' => 'Merma'])
            ->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // RN-INV-05: consumo en un proyecto → costo directo aprobado al promedio y asiento D 6563 · H 2511.
        $project = $this->project();
        $this->move(['type' => 'CONSUMPTION', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 4])->assertStatus(422)->assertJsonValidationErrors('work_order_id');
        $used = $this->move(['type' => 'CONSUMPTION', 'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'quantity' => 4, 'project_id' => $project])->assertCreated()->json();
        $this->assertEquals([6.0, 24.0, 16.0], [$used['unit_cost'], $used['total_cost'], $used['balance_after']]);
        $cost = DB::table('cost_entries')->where('inventory_movement_id', $used['id'])->first();
        $this->assertEquals(['APPROVED', 'Materiales', 24.0, $project], [$cost->status, $cost->category, (float) $cost->amount, $cost->project_id]);
        $this->assertEquals(['6563' => [24.0, 0.0], '2511' => [0.0, 24.0]], $this->entryLines($used['id']));

        // Devolución parcial: vuelve al costo con que salió, baja el costo y deja el asiento inverso.
        $back = $this->move(['type' => 'RETURN', 'reverses_id' => $used['id'], 'quantity' => 1.5])->assertCreated()->json();
        $this->assertEquals([6.0, 9.0, 17.5], [$back['unit_cost'], $back['total_cost'], $back['balance_after']]);
        $this->assertEquals([2.5, 15.0], [(float) DB::table('cost_entries')->where('id', $cost->id)->value('quantity'), (float) DB::table('cost_entries')->where('id', $cost->id)->value('amount')]);
        $this->move(['type' => 'RETURN', 'reverses_id' => $used['id'], 'quantity' => 3])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->move(['type' => 'RETURN', 'reverses_id' => $used['id'], 'quantity' => 2.5])->assertCreated();
        $this->assertSame('REJECTED', DB::table('cost_entries')->where('id', $cost->id)->value('status'));
        $materials = $this->getJson("/api/v1/inventory/materials?project_id={$project}")->assertOk()->json();
        $this->assertEquals([0.0, false, 0.0], [$materials['data'][0]['pending'], $materials['data'][0]['can_return'], $materials['total']]);

        // Kárdex, stock y valorización.
        $kardex = $this->getJson("/api/v1/inventory/movements?item_id={$cable['id']}")->assertOk()->json('data');
        $this->assertCount(5, $kardex);
        $stock = $this->getJson('/api/v1/inventory/stock')->assertOk()->json();
        $this->assertEquals([20.0, 6.0, 120.0], [$stock['data'][0]['quantity'], $stock['data'][0]['avg_cost'], $stock['kpis']['value']]);
        $this->assertEquals(120.0, $this->getJson('/api/v1/inventory/valuation')->assertOk()->json('total'));
        $detail = $this->getJson("/api/v1/inventory/items/{$cable['id']}")->assertOk()->json();
        $this->assertEquals([20.0, 6.0, 1], [$detail['stock_qty'], $detail['avg_cost'], count($detail['stock'])]);

        // La base: el saldo no se toca a mano, el kárdex no se edita ni se borra, el stock nunca es negativo.
        $this->assertDatabaseRejects(fn () => DB::table('inv_stock')->update(['quantity' => 999]));
        $this->assertDatabaseRejects(fn () => DB::table('inv_movements')->where('id', $used['id'])->update(['quantity' => 1]));
        $this->assertDatabaseRejects(fn () => DB::table('inv_movements')->where('id', $used['id'])->delete());
        $this->assertDatabaseRejects(fn () => DB::table('inv_movements')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'number' => 'X-1',
            'item_id' => $cable['id'], 'warehouse_id' => $main['id'], 'type' => 'ADJUSTMENT_OUT', 'direction' => 'OUT', 'quantity' => 50, 'reason' => 'x', 'user_id' => $user->id]));

        // Con movimientos, la unidad del artículo ya no cambia; con stock, no se desactiva.
        $this->patchJson("/api/v1/inventory/items/{$cable['id']}", ['unit' => 'NIU'])->assertStatus(422)->assertJsonValidationErrors('unit');
        $this->patchJson("/api/v1/inventory/items/{$cable['id']}", ['active' => false])->assertStatus(422)->assertJsonValidationErrors('active');
    }

    public function test_transfer_ships_and_receives_with_difference_and_count_needs_another_approver(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Almacén', self::ALL);
        $this->scope($user, 'TENANT');
        $boss = $this->makeUser('Jefe', self::ALL);
        $this->scope($boss, 'TENANT');
        $this->as($user);
        $main = $this->warehouse();
        $van = $this->warehouse(['name' => 'Camioneta de Luis', 'kind' => 'MOBILE', 'custodian_id' => $boss->id]);
        $filter = $this->item(['name' => 'Filtro de aire', 'kind' => 'REPUESTO', 'unit' => 'NIU']);
        $this->move(['type' => 'INITIAL', 'item_id' => $filter['id'], 'warehouse_id' => $main['id'], 'quantity' => 10, 'unit_cost' => 40])->assertCreated();

        // Traslado: borrador → en tránsito (sale del origen) → recibido con faltante (motivo y ajuste en el destino).
        $transfer = $this->postJson('/api/v1/inventory/transfers', ['from_warehouse_id' => $main['id'], 'to_warehouse_id' => $main['id'], 'lines' => [['item_id' => $filter['id'], 'quantity' => 4]]])
            ->assertStatus(422)->assertJsonValidationErrors('to_warehouse_id');
        $transfer = $this->postJson('/api/v1/inventory/transfers', ['from_warehouse_id' => $main['id'], 'to_warehouse_id' => $van['id'], 'lines' => [['item_id' => $filter['id'], 'quantity' => 4]]])
            ->assertCreated()->json();
        $this->assertEquals(['TRA-'.date('Y').'-0001', 'DRAFT', true, false], [$transfer['number'], $transfer['status'], $transfer['can_ship'], $transfer['can_receive']]);
        $transfer = $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/transitions", ['to' => 'IN_TRANSIT'])->assertOk()->json();
        $this->assertEquals(['IN_TRANSIT', 160.0, true], [$transfer['status'], $transfer['shipped_value'], $transfer['can_receive']]);
        $this->assertEquals(6.0, (float) DB::table('inv_stock')->where('warehouse_id', $main['id'])->value('quantity'));
        $this->assertDatabaseRejects(fn () => DB::table('inv_transfer_lines')->where('transfer_id', $transfer['id'])->update(['quantity' => 1]));
        $line = $transfer['lines'][0]['id'];
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/receive", ['lines' => [['id' => $line, 'received_quantity' => 3]]])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/receive", ['lines' => [['id' => $line, 'received_quantity' => 5]]])->assertStatus(422)->assertJsonValidationErrors('lines');
        $done = $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/receive", ['lines' => [['id' => $line, 'received_quantity' => 3]], 'reason' => 'Una caja dañada'])->assertOk()->json();
        $this->assertEquals(['RECEIVED', 3.0], [$done['status'], $done['lines'][0]['received_quantity']]);
        $this->assertEquals(3.0, (float) DB::table('inv_stock')->where('warehouse_id', $van['id'])->value('quantity'));
        $adjust = DB::table('inv_movements')->where('transfer_id', $transfer['id'])->where('type', 'ADJUSTMENT_OUT')->first();
        $this->assertEquals(['6563' => [40.0, 0.0], '2531' => [0.0, 40.0]], $this->entryLines($adjust->id));
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/transitions", ['to' => 'CANCELLED', 'reason' => 'x'])->assertStatus(422);

        // Toma: se congela lo del sistema; lo contado solo en conteo; aprueba otra persona y ajusta.
        $count = $this->postJson('/api/v1/inventory/counts', ['warehouse_id' => $main['id']])->assertCreated()->json();
        $this->postJson('/api/v1/inventory/counts', ['warehouse_id' => $main['id']])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
        $count = $this->postJson("/api/v1/inventory/counts/{$count['id']}/transitions", ['to' => 'COUNTING'])->assertOk()->json();
        $this->assertEquals([1, 6.0], [count($count['lines']), $count['lines'][0]['system_qty']]);
        $this->postJson("/api/v1/inventory/counts/{$count['id']}/transitions", ['to' => 'SUBMITTED'])->assertStatus(422);
        $count = $this->putJson("/api/v1/inventory/counts/{$count['id']}/lines", ['lines' => [['id' => $count['lines'][0]['id'], 'counted_qty' => 5]]])->assertOk()->json();
        $this->assertEquals([-1.0, -40.0], [$count['lines'][0]['difference'], $count['lines'][0]['difference_value']]);
        $this->postJson("/api/v1/inventory/counts/{$count['id']}/transitions", ['to' => 'SUBMITTED'])->assertOk();
        $this->assertDatabaseRejects(fn () => DB::table('inv_count_lines')->where('count_id', $count['id'])->update(['counted_qty' => 9]));
        // RN-INV-07: quien la creó no la aprueba (ni la API ni la base).
        $this->postJson("/api/v1/inventory/counts/{$count['id']}/transitions", ['to' => 'APPROVED'])->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('inv_counts')->where('id', $count['id'])->update(['status' => 'APPROVED', 'approved_by' => $user->id, 'approved_at' => now()]));
        $this->as($boss);
        $approved = $this->postJson("/api/v1/inventory/counts/{$count['id']}/transitions", ['to' => 'APPROVED'])->assertOk()->json();
        $this->assertEquals(['APPROVED', true], [$approved['status'], $approved['journal_entry'] !== null]);
        $this->assertEquals(5.0, (float) DB::table('inv_stock')->where('warehouse_id', $main['id'])->value('quantity'));
        $this->assertEquals(['6563' => [40.0, 0.0], '2531' => [0.0, 40.0]], $this->entryLines($count['id']));
        $this->assertDatabaseRejects(fn () => DB::table('inv_counts')->where('id', $count['id'])->update(['note' => 'cambio']));
    }

    public function test_purchase_order_lines_enter_the_warehouse_and_technician_only_sees_his_mobile_warehouse(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Compras', [...self::ALL, 'purchases.view', 'purchases.create', 'purchases.manage', 'purchases.approve']);
        $this->scope($user, 'TENANT');
        $tech = $this->makeUser('Técnico', ['inventory.view', 'inventory.create', 'projects.view']);
        $this->scope($tech, 'OWN');
        $this->as($user);
        $main = $this->warehouse();
        $van = $this->warehouse(['name' => 'Camioneta', 'kind' => 'MOBILE', 'custodian_id' => $tech->id]);
        $tape = $this->item(['name' => 'Cinta aislante', 'kind' => 'CONSUMIBLE', 'unit' => 'NIU', 'min_stock' => 5, 'reorder_qty' => 20]);

        $partyId = (string) Str::uuid();
        DB::table('parties')->insert(['id' => $partyId, 'tenant_id' => $this->tenantId, 'party_type' => 'ORGANIZATION', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->insert(['party_id' => $partyId, 'legal_name' => 'Ferretería Andina SAC', 'tax_identifier' => '20123456781']);
        $supplier = (string) Str::uuid();
        DB::table('suppliers')->insert(['id' => $supplier, 'tenant_id' => $this->tenantId, 'party_id' => $partyId, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $center = (string) Str::uuid();
        DB::table('cost_centers')->insert(['id' => $center, 'tenant_id' => $this->tenantId, 'code' => 'CC-OPS', 'name' => 'Operaciones', 'active' => true]);

        // Una línea con artículo entra al almacén: exige su almacén y su cuenta 25.
        $base = ['supplier_id' => $supplier, 'cost_center_id' => $center, 'currency' => 'PEN'];
        $this->postJson('/api/v1/purchase-orders', [...$base, 'items' => [['description' => 'Cinta', 'quantity' => 10, 'unit_cost' => 3, 'account_code' => '6563', 'item_id' => $tape['id'], 'warehouse_id' => $main['id']]]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $order = $this->postJson('/api/v1/purchase-orders', [...$base, 'submit' => true, 'items' => [['description' => 'Cinta', 'quantity' => 10, 'unit_cost' => 3, 'account_code' => '2521', 'item_id' => $tape['id'], 'warehouse_id' => $main['id']]]])
            ->assertCreated()->json();
        $approve = $this->postJson("/api/v1/purchase-orders/{$order['id']}/approve");
        if ($approve->status() !== 200) {
            $boss = $this->makeUser('Gerencia', ['purchases.view', 'purchases.approve']);
            $this->as($boss);
            $this->postJson("/api/v1/purchase-orders/{$order['id']}/approve")->assertOk();
            $this->as($user);
        }
        $line = $this->getJson("/api/v1/purchase-orders/{$order['id']}")->assertOk()->json('items.0.id');
        $this->postJson("/api/v1/purchase-orders/{$order['id']}/receipts", ['pct' => 50])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->postJson("/api/v1/purchase-orders/{$order['id']}/receipts", ['lines' => [['id' => $line, 'quantity' => 4]]])->assertOk()->assertJsonPath('status', 'PARTIALLY_RECEIVED');
        $this->postJson("/api/v1/purchase-orders/{$order['id']}/receipts", ['lines' => [['id' => $line, 'quantity' => 7]]])->assertStatus(422);
        $this->postJson("/api/v1/purchase-orders/{$order['id']}/receipts", ['lines' => [['id' => $line, 'quantity' => 6]]])->assertOk()->assertJsonPath('status', 'RECEIVED');
        $this->assertEquals([10.0, 3.0], [(float) DB::table('inv_stock')->where('warehouse_id', $main['id'])->value('quantity'), (float) DB::table('inv_stock')->where('warehouse_id', $main['id'])->value('avg_cost')]);
        $this->assertEquals(100.0, (float) DB::table('purchase_receipts')->where('purchase_order_id', $order['id'])->sum('received_pct'));
        $this->assertSame(2, DB::table('inv_movements')->where('type', 'PURCHASE_RECEIPT')->where('tenant_id', $this->tenantId)->count());

        // Al almacén móvil del técnico van 3; consume 2 en un proyecto. Solo ve su almacén.
        $transfer = $this->postJson('/api/v1/inventory/transfers', ['from_warehouse_id' => $main['id'], 'to_warehouse_id' => $van['id'], 'lines' => [['item_id' => $tape['id'], 'quantity' => 6]]])->assertCreated()->json();
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/transitions", ['to' => 'IN_TRANSIT'])->assertOk();
        $this->as($tech);
        $this->assertSame([$van['id']], array_column($this->getJson('/api/v1/inventory/warehouses')->assertOk()->json('data'), 'id'));
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/receive", ['lines' => [['id' => $transfer['lines'][0]['id'], 'received_quantity' => 6]]])->assertForbidden();
        $this->as($user);
        $this->postJson("/api/v1/inventory/transfers/{$transfer['id']}/receive", ['lines' => [['id' => $transfer['lines'][0]['id'], 'received_quantity' => 6]]])->assertOk();
        $this->as($tech);
        $project = $this->project();
        $this->move(['type' => 'CONSUMPTION', 'item_id' => $tape['id'], 'warehouse_id' => $main['id'], 'quantity' => 1, 'project_id' => $project])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
        $this->move(['type' => 'CONSUMPTION', 'item_id' => $tape['id'], 'warehouse_id' => $van['id'], 'quantity' => 2, 'project_id' => $project])->assertCreated();
        $this->postJson('/api/v1/inventory/items', ['name' => 'X', 'kind' => 'MATERIAL'])->assertForbidden();
        $this->assertCount(1, $this->getJson('/api/v1/inventory/stock')->assertOk()->json('data'));

        // Reposición: el principal quedó con 4 (mínimo 5) → un aviso por día; el móvil no avisa.
        $this->as($user);
        $this->assertTrue($this->getJson("/api/v1/inventory/items/{$tape['id']}")->json('low_stock'));
        Artisan::call('inventory:reorder');
        DB::statement("SET app.tenant_id = '{$this->tenantId}'");
        Artisan::call('inventory:reorder');
        DB::statement("SET app.tenant_id = '{$this->tenantId}'");
        $this->assertSame(1, DB::table('inv_reorder_notices')->where('tenant_id', $this->tenantId)->count());
        $this->assertSame($main['id'], DB::table('inv_reorder_notices')->where('tenant_id', $this->tenantId)->value('warehouse_id'));
    }

    public function test_items_import_with_initial_stock_from_the_template(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Almacén', self::ALL);
        $this->scope($user, 'TENANT');
        $this->as($user);
        $main = $this->warehouse(['code' => 'ALM-01']);

        // La propia plantilla se puede subir tal cual.
        $template = $this->get('/api/v1/inventory/items/template')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        file_put_contents($path, $template->streamedContent());
        $this->assertNotNull(IOFactory::load($path));
        $file = new UploadedFile($path, 'plantilla.xlsx', null, null, true);
        $dry = $this->post('/api/v1/inventory/items/import', ['file' => $file, 'dry_run' => 1])->assertOk()->json();
        $this->assertSame(3, $dry['imported']);
        $file = new UploadedFile($path, 'plantilla.xlsx', null, null, true);
        $this->post('/api/v1/inventory/items/import', ['file' => $file])->assertOk();
        $cable = DB::table('inv_items')->where('tenant_id', $this->tenantId)->where('code', 'MAT-001')->first();
        $this->assertEquals(['MTR', 100.0], [$cable->unit, (float) $cable->min_stock]);
        $stock = DB::table('inv_stock')->where('item_id', $cable->id)->where('warehouse_id', $main['id'])->first();
        $this->assertEquals([350.0, 1.15], [(float) $stock->quantity, (float) $stock->avg_cost]);
        $this->assertSame(0, DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->where('source_type', 'INVENTORY')->count());
    }
}
