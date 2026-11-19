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
 * Activos fijos (RN-AST-01/02, P-AST-01): depreciación lineal y de saldo decreciente, una línea por
 * activo y mes (también en la base), nunca bajo el residual, asientos de depreciación, de baja y
 * de reclasificación desde un comprobante, custodia, mantenimientos, permisos, alcance e importación.
 */
class AssetsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['ACTIVOS', 'FINANZAS', 'COMPRAS', 'CONTABILIDAD'];

    private const FINANCE = [
        'assets.view', 'assets.create', 'assets.manage', 'assets.approve', 'assets.export', 'accounting.view',
        'payables.view', 'payables.create', 'payables.manage', 'payables.approve', 'purchases.view', 'budgets.manage',
    ];

    private function asset(array $data = []): array
    {
        return $this->postJson('/api/v1/assets', [
            'name' => 'Laptop Dell Latitude', 'category' => 'COMPUTO', 'acquisition_date' => '2025-01-10', 'acquisition_cost' => 4800,
            'useful_life_months' => 48, 'method' => 'STRAIGHT_LINE', 'location' => 'Oficina de ventas', ...$data,
        ])->assertCreated()->json();
    }

    private function scope(User $user, string $scope): void
    {
        $roleId = DB::table('tenant_users')->join('user_roles', 'user_roles.user_id', '=', 'tenant_users.user_id')
            ->where('tenant_users.user_id', $user->id)->value('user_roles.role_id');
        DB::table('role_scopes')->insert(['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'resource' => 'assets', 'scope' => $scope]);
    }

    /** Líneas de un asiento: cuenta => [debe, haber]. */
    private function entryLines(string $entryId): array
    {
        return DB::table('acc_journal_lines')->where('entry_id', $entryId)->orderBy('position')->get()
            ->groupBy('account_code')->map(fn ($lines) => [round((float) $lines->sum('debit'), 2), round((float) $lines->sum('credit'), 2)])->all();
    }

    public function test_straight_line_depreciation_is_monthly_once_per_period_and_posts_its_entry(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->scope($user, 'TENANT');
        $this->as($user);

        $laptop = $this->asset();
        $this->assertEquals(['AF-'.date('Y').'-0001', 'ACTIVE', '3361', '2025-01', 100.0, 25.0], [
            $laptop['code'], $laptop['status'], $laptop['account_code'], $laptop['depreciation_from'], $laptop['next_amount'], $laptop['annual_rate'],
        ]);
        $this->assertNull($laptop['tax_warning']);
        // El cuadro proyecta los 48 meses hasta el residual.
        $schedule = $this->getJson("/api/v1/assets/{$laptop['id']}")->assertOk()->json('schedule');
        $this->assertCount(48, $schedule);
        $this->assertEquals([100.0, 0.0, true], [$schedule[0]['amount'], end($schedule)['book_value'], end($schedule)['projected']]);

        // Validaciones: residual mayor que el costo, en uso antes de comprarse, mes futuro.
        $this->postJson('/api/v1/assets', ['name' => 'X', 'category' => 'COMPUTO', 'acquisition_date' => '2025-01-10', 'acquisition_cost' => 100, 'salvage_value' => 100,
            'useful_life_months' => 12, 'method' => 'STRAIGHT_LINE'])->assertStatus(422)->assertJsonValidationErrors('salvage_value');
        $this->postJson('/api/v1/assets', ['name' => 'X', 'category' => 'COMPUTO', 'acquisition_date' => '2025-01-10', 'in_service_date' => '2025-01-01',
            'acquisition_cost' => 100, 'useful_life_months' => 12, 'method' => 'STRAIGHT_LINE'])->assertStatus(422)->assertJsonValidationErrors('in_service_date');
        $this->postJson('/api/v1/assets/depreciation/run', ['period' => now('America/Lima')->addMonth()->format('Y-m')])->assertStatus(422)->assertJsonValidationErrors('period');
        // Un tope tributario pasado se avisa.
        $fast = $this->getJson('/api/v1/assets/'.$this->asset(['name' => 'Servidor', 'useful_life_months' => 24])['id'])->json();
        $this->assertStringContainsString('25', (string) $fast['tax_warning']);

        // Depreciar marzo pone al día enero, febrero y marzo: una corrida y un asiento por mes.
        $run = $this->postJson('/api/v1/assets/depreciation/run', ['period' => '2025-03'])->assertOk()->json();
        $this->assertEquals(['2025-01', '2025-02', '2025-03'], $run['periods']);
        $laptop = $this->getJson("/api/v1/assets/{$laptop['id']}")->assertOk()->json();
        $this->assertEquals([300.0, 4500.0, '2025-03', 3], [$laptop['accumulated_depreciation'], $laptop['book_value'], $laptop['last_depreciated_period'],
            collect($laptop['journal_entries'])->where('source', 'Depreciación')->count()]);
        $runs = $this->getJson('/api/v1/assets/depreciation/runs')->assertOk()->json('data');
        $this->assertCount(3, $runs);
        $march = collect($runs)->firstWhere('period', '2025-03');
        // Laptop 100 + servidor (24 meses) 200.
        $this->assertEquals(['6814' => [300.0, 0.0], '3913' => [0.0, 300.0]], $this->entryLines($march['journal_entry']['id']));

        // Correrlo otra vez no repite nada (RN-AST-01), ni la tarea mensual.
        $this->assertSame(0, $this->postJson('/api/v1/assets/depreciation/run', ['period' => '2025-03'])->assertOk()->json('lines'));
        // La base: un mes repetido, un acumulado que no cuadra, tocar el acumulado a mano, borrar líneas.
        $runId = $march['id'];
        $this->assertDatabaseRejects(fn () => DB::table('ast_depreciation_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'asset_id' => $laptop['id'], 'run_id' => $runId, 'period' => '2025-03', 'amount' => 100, 'accumulated_after' => 400, 'book_value_after' => 4400]));
        $this->assertDatabaseRejects(fn () => DB::table('ast_depreciation_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'asset_id' => $laptop['id'], 'run_id' => $runId, 'period' => '2025-04', 'amount' => 100, 'accumulated_after' => 999, 'book_value_after' => 3801]));
        $this->assertDatabaseRejects(fn () => DB::table('ast_depreciation_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'asset_id' => $laptop['id'], 'run_id' => $runId, 'period' => '2025-04', 'amount' => 4600, 'accumulated_after' => 4900, 'book_value_after' => -100]));
        $this->assertDatabaseRejects(fn () => DB::table('ast_assets')->where('id', $laptop['id'])->update(['accumulated_depreciation' => 0]));
        $this->assertDatabaseRejects(fn () => DB::table('ast_depreciation_lines')->where('asset_id', $laptop['id'])->delete());

        // Con depreciación registrada el costo no cambia; la vida útil sí, y el cálculo se corrige desde el mes siguiente.
        $this->patchJson("/api/v1/assets/{$laptop['id']}", ['acquisition_cost' => 5000])->assertStatus(422)->assertJsonValidationErrors('acquisition_cost');
        $laptop = $this->patchJson("/api/v1/assets/{$laptop['id']}", ['useful_life_months' => 24])->assertOk()->json();
        $this->assertEquals(214.29, $laptop['next_amount']); // (4800 − 300) ÷ 21 meses que quedan

        // Reparación: sigue depreciándose y vuelve a uso.
        $this->postJson("/api/v1/assets/{$laptop['id']}/transitions", ['to' => 'IN_REPAIR'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/assets/{$laptop['id']}/transitions", ['to' => 'IN_REPAIR', 'reason' => 'Pantalla rota'])->assertOk()->assertJsonPath('status', 'IN_REPAIR');
        $this->postJson("/api/v1/assets/{$laptop['id']}/transitions", ['to' => 'ACTIVE'])->assertOk()->assertJsonPath('status', 'ACTIVE');

        // Baja por venta el 15/06: pone al día abril y mayo, y sale de los libros con su asiento.
        $this->postJson("/api/v1/assets/{$laptop['id']}/dispose", ['disposed_on' => '2025-06-15', 'disposal_type' => 'SALE', 'reason' => 'Renovación'])
            ->assertStatus(422)->assertJsonValidationErrors('disposal_amount');
        $sold = $this->postJson("/api/v1/assets/{$laptop['id']}/dispose", ['disposed_on' => '2025-06-15', 'disposal_type' => 'SALE', 'disposal_amount' => 3000, 'reason' => 'Renovación'])
            ->assertOk()->json();
        $this->assertEquals(['DISPOSED', '2025-05', 728.58], [$sold['status'], $sold['last_depreciated_period'], $sold['accumulated_depreciation']]);
        $this->assertEquals([
            '3913' => [728.58, 0.0], '6551' => [4071.42, 0.0], '3361' => [0.0, 4800.0], '1653' => [3000.0, 0.0], '7561' => [0.0, 3000.0],
        ], $this->entryLines($sold['journal_entry_id']));
        // Dado de baja: no se edita, no se deprecia, no se traslada; la base tampoco lo deja cambiar.
        $this->patchJson("/api/v1/assets/{$laptop['id']}", ['name' => 'Otra'])->assertStatus(422);
        $this->postJson("/api/v1/assets/{$laptop['id']}/moves", ['moved_on' => '2025-07-01', 'location' => 'Almacén'])->assertStatus(422);
        $this->postJson('/api/v1/assets/depreciation/run', ['period' => '2025-08'])->assertOk();
        $this->assertFalse(DB::table('ast_depreciation_lines')->where('asset_id', $laptop['id'])->where('period', '>', '2025-05')->exists());
        $this->assertDatabaseRejects(fn () => DB::table('ast_assets')->where('id', $laptop['id'])->update(['name' => 'Cambiado']));

        // Los controles diferidos de la base (el asiento cuadra) corren al confirmar: se disparan aquí.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        // Historial.
        $actions = collect($this->getJson("/api/v1/assets/{$laptop['id']}")->json('history'))->pluck('action')->all();
        foreach (['asset.create', 'asset.update', 'asset.repair', 'asset.back_in_service', 'asset.dispose'] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    public function test_declining_balance_never_goes_below_salvage_and_marks_the_asset_fully_depreciated(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->scope($user, 'TENANT');
        $this->as($user);

        $truck = $this->asset(['name' => 'Camioneta', 'category' => 'VEHICULO', 'acquisition_cost' => 10000, 'salvage_value' => 1000,
            'useful_life_months' => 60, 'method' => 'DECLINING_BALANCE', 'acquisition_date' => '2020-01-05']);
        $this->assertEquals([333.33, '3341'], [$truck['next_amount'], $truck['account_code']]);
        $tool = $this->asset(['name' => 'Taladro', 'category' => 'HERRAMIENTA', 'acquisition_cost' => 1200, 'useful_life_months' => 12, 'acquisition_date' => '2024-01-20']);

        Artisan::call('assets:depreciate', ['--period' => '2025-12']);
        DB::statement("SET app.tenant_id = '{$this->tenantId}'");
        $truck = $this->getJson("/api/v1/assets/{$truck['id']}")->assertOk()->json();
        $tool = $this->getJson("/api/v1/assets/{$tool['id']}")->assertOk()->json();
        // Llegan exactamente al residual en su último mes de vida y quedan Depreciados.
        $this->assertEquals([9000.0, 1000.0, 'FULLY_DEPRECIATED', '2024-12'], [$truck['accumulated_depreciation'], $truck['book_value'], $truck['status'], $truck['last_depreciated_period']]);
        $this->assertEquals([1200.0, 0.0, 'FULLY_DEPRECIATED', 12], [$tool['accumulated_depreciation'], $tool['book_value'], $tool['status'], count($tool['schedule'])]);
        $this->assertSame('SCHEDULE', DB::table('ast_depreciation_runs')->where('tenant_id', $this->tenantId)->value('origin'));
        // Depreciado: ni residual ni vida útil cambian; a reparación va y vuelve como Depreciado.
        $this->patchJson("/api/v1/assets/{$tool['id']}", ['useful_life_months' => 24])->assertStatus(422);
        $this->postJson("/api/v1/assets/{$tool['id']}/transitions", ['to' => 'IN_REPAIR', 'reason' => 'Motor'])->assertOk();
        $this->postJson("/api/v1/assets/{$tool['id']}/transitions", ['to' => 'ACTIVE'])->assertOk()->assertJsonPath('status', 'FULLY_DEPRECIATED');
        // Una baja por obsolescencia sin valor en libros: todo a la depreciación acumulada.
        $gone = $this->postJson("/api/v1/assets/{$tool['id']}/dispose", ['disposed_on' => '2026-01-10', 'disposal_type' => 'OBSOLESCENCE', 'disposal_amount' => 50, 'reason' => 'Sin repuestos'])->assertOk()->json();
        $this->assertEquals(['3913' => [1200.0, 0.0], '3371' => [0.0, 1200.0]], $this->entryLines($gone['journal_entry_id']));
        $this->assertEquals(0.0, $gone['disposal']['amount']);

        // Importado con depreciación acumulada: deprecia desde el mes indicado lo que falta, en los meses que quedan.
        $old = $this->asset(['name' => 'Escritorio', 'category' => 'MOBILIARIO', 'acquisition_cost' => 1200, 'useful_life_months' => 120,
            'acquisition_date' => '2021-01-15', 'opening_accumulated' => 500, 'depreciation_from' => '2025-01']);
        $this->assertEquals([500.0, 700.0, '2025-01'], [$old['accumulated_depreciation'], $old['book_value'], $old['depreciation_from']]);
        $this->assertEquals(round(700 / 72, 2), $old['next_amount']); // 120 − 48 meses ya usados
        $this->postJson('/api/v1/assets', ['name' => 'X', 'category' => 'MOBILIARIO', 'acquisition_date' => '2021-01-15', 'acquisition_cost' => 1200,
            'useful_life_months' => 120, 'method' => 'STRAIGHT_LINE', 'opening_accumulated' => 1300])->assertStatus(422)->assertJsonValidationErrors('opening_accumulated');
    }

    public function test_an_asset_from_a_supplier_invoice_avoids_double_expense_and_custody_and_maintenance_are_kept(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->scope($user, 'TENANT');
        $tech = $this->makeUser('Técnico', ['assets.view'], null);
        $this->scope($tech, 'OWN');
        $this->as($user);
        $partyId = (string) Str::uuid();
        DB::table('parties')->insert(['id' => $partyId, 'tenant_id' => $this->tenantId, 'party_type' => 'ORGANIZATION', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->insert(['party_id' => $partyId, 'legal_name' => 'Tecnología Andina SAC', 'tax_identifier' => '20123456781']);
        $supplier = (string) Str::uuid();
        DB::table('suppliers')->insert(['id' => $supplier, 'tenant_id' => $this->tenantId, 'party_id' => $partyId, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $center = (string) Str::uuid();
        DB::table('cost_centers')->insert(['id' => $center, 'tenant_id' => $this->tenantId, 'code' => 'CC-ADM', 'name' => 'Administración', 'active' => true]);
        $invoice = fn (array $data) => $this->postJson('/api/v1/supplier-invoices', [
            'supplier_id' => $supplier, 'doc_type' => 'FACTURA', 'doc_number' => 'F001-'.random_int(1, 99999999), 'issue_date' => now('America/Lima')->toDateString(),
            'subtotal' => 6000, 'currency' => 'PEN', 'cost_center_id' => $center, 'expense_account' => '6343', 'description' => 'Laptops para el equipo', ...$data,
        ])->assertCreated()->json();

        // Compras acepta la cuenta 33 (activo fijo) además de las de gasto, y no otras.
        $options = $this->getJson('/api/v1/supplier-invoices/options')->assertOk()->json('expense_accounts');
        $this->assertContains('3361', array_column($options, 'code'));
        $this->assertNotContains('1212', array_column($options, 'code'));
        $direct = $invoice(['expense_account' => '3361', 'subtotal' => 3000]);
        $this->postJson('/api/v1/supplier-invoices', ['supplier_id' => $supplier, 'doc_type' => 'FACTURA', 'doc_number' => 'F001-1', 'issue_date' => now('America/Lima')->toDateString(),
            'subtotal' => 10, 'currency' => 'PEN', 'cost_center_id' => $center, 'expense_account' => '1212'])->assertStatus(422)->assertJsonValidationErrors('expense_account');

        // Aprobado con gasto (6343): registrar dos laptops reclasifica cada una al activo; no se pasa de la base del comprobante.
        $spent = $invoice([]);
        $this->postJson("/api/v1/supplier-invoices/{$spent['id']}/approve")->assertOk();
        $proposal = $this->getJson("/api/v1/assets/from-invoice/{$spent['id']}")->assertOk()->json();
        $this->assertEquals([6000.0, 6000.0, false], [$proposal['invoice']['base_pen'], $proposal['remaining'], $proposal['invoice']['is_asset_account']]);
        $one = $this->asset(['supplier_invoice_id' => $spent['id'], 'acquisition_cost' => 3000, 'acquisition_date' => now('America/Lima')->toDateString(), 'custodian_user_id' => $tech->id]);
        $this->asset(['supplier_invoice_id' => $spent['id'], 'acquisition_cost' => 3000, 'acquisition_date' => now('America/Lima')->toDateString()]);
        $this->postJson('/api/v1/assets', ['supplier_invoice_id' => $spent['id'], 'name' => 'Tercera', 'category' => 'COMPUTO', 'acquisition_date' => now('America/Lima')->toDateString(),
            'acquisition_cost' => 100, 'useful_life_months' => 48, 'method' => 'STRAIGHT_LINE'])->assertStatus(422)->assertJsonValidationErrors('acquisition_cost');
        $this->assertEquals([$supplier, $center, $spent['doc_number']], [$one['supplier']['id'], $one['cost_center']['id'], $one['supplier_invoice']['doc_number']]);
        $reclass = DB::table('acc_journal_entries')->where('source_type', 'ASSET')->where('source_id', $one['id'])->value('id');
        $this->assertEquals(['3361' => [3000.0, 0.0], '6343' => [0.0, 3000.0]], $this->entryLines($reclass));

        // Con cuenta 33 desde el inicio no hace falta reclasificar; uno aún registrado pasa a la cuenta del activo.
        $this->postJson("/api/v1/supplier-invoices/{$direct['id']}/approve")->assertOk();
        $fromDirect = $this->asset(['supplier_invoice_id' => $direct['id'], 'acquisition_cost' => 3000, 'acquisition_date' => now('America/Lima')->toDateString()]);
        $this->assertFalse(DB::table('acc_journal_entries')->where('source_type', 'ASSET')->where('source_id', $fromDirect['id'])->exists());
        $pending = $invoice(['subtotal' => 900]);
        $this->asset(['supplier_invoice_id' => $pending['id'], 'name' => 'Silla', 'category' => 'MOBILIARIO', 'acquisition_cost' => 900, 'useful_life_months' => 120,
            'acquisition_date' => now('America/Lima')->toDateString()]);
        $this->assertSame('3351', DB::table('supplier_invoices')->where('id', $pending['id'])->value('expense_account'));

        // Custodia: el traslado queda en el historial; sin cambios no hay traslado.
        $moved = $this->postJson("/api/v1/assets/{$one['id']}/moves", ['moved_on' => now('America/Lima')->toDateString(), 'custodian_user_id' => $user->id,
            'location' => 'Gerencia', 'reason' => 'Cambio de puesto'])->assertOk()->json();
        $this->assertEquals([$user->id, 'Gerencia'], [$moved['custodian']['id'], $moved['location']]);
        $this->postJson("/api/v1/assets/{$one['id']}/moves", ['moved_on' => now('America/Lima')->toDateString(), 'custodian_user_id' => $user->id, 'location' => 'Gerencia'])
            ->assertStatus(422);
        $custody = $this->getJson("/api/v1/assets/{$one['id']}")->json('custody');
        $this->assertEquals(['Finanzas', 'Técnico'], [$custody[0]['to_user'], $custody[0]['from_user']]);
        $this->assertCount(2, $custody);
        $this->assertDatabaseRejects(fn () => DB::table('ast_custody_moves')->where('asset_id', $one['id'])->delete());

        // Mantenimiento con próxima fecha cercana: el activo pide atención.
        $this->postJson("/api/v1/assets/{$one['id']}/maintenances", ['performed_on' => now('America/Lima')->toDateString(), 'kind' => 'PREVENTIVE',
            'description' => 'Limpieza interna', 'cost' => 80, 'supplier_id' => $supplier, 'next_due_on' => now('America/Lima')->addDays(3)->toDateString()])->assertCreated();
        $list = $this->getJson('/api/v1/assets?status=MAINTENANCE')->assertOk()->json();
        $this->assertEquals([1, 1], [$list['total'], $list['kpis']['maintenance_due']]);
        $this->postJson("/api/v1/assets/{$one['id']}/maintenances", ['performed_on' => now('America/Lima')->toDateString(), 'kind' => 'CORRECTIVE',
            'description' => 'Cambio de teclado', 'next_due_on' => now('America/Lima')->subDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('next_due_on');

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        // Alcance «lo propio» del técnico: solo el activo que tiene (o tuvo) a su cargo y que hoy tiene; sin permiso de gestionar.
        $this->as($tech);
        $this->assertSame(0, $this->getJson('/api/v1/assets')->assertOk()->json('total'));
        $this->getJson("/api/v1/assets/{$one['id']}")->assertNotFound();
        $this->as($user);
        $this->postJson("/api/v1/assets/{$one['id']}/moves", ['moved_on' => now('America/Lima')->toDateString(), 'custodian_user_id' => $tech->id, 'location' => 'Campo'])->assertOk();
        $this->as($tech);
        $this->assertSame(1, $this->getJson('/api/v1/assets')->assertOk()->json('total'));
        $this->postJson("/api/v1/assets/{$one['id']}/transitions", ['to' => 'IN_REPAIR', 'reason' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/assets/{$one['id']}/dispose", ['disposed_on' => now('America/Lima')->toDateString(), 'disposal_type' => 'THEFT', 'reason' => 'x'])->assertForbidden();
        $this->getJson('/api/v1/assets?export=1')->assertForbidden();
    }

    public function test_assets_are_imported_from_the_template(): void
    {
        $this->makeTenant(self::MODULES);
        $user = $this->makeUser('Finanzas', self::FINANCE);
        $this->scope($user, 'TENANT');
        $this->as($user);

        // La propia plantilla, tal como se descarga, se importa (sus tres filas de ejemplo).
        $response = $this->get('/api/v1/assets/template')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'ast').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $file = new UploadedFile($path, 'plantilla_importacion_activos_fijos.xlsx', null, null, true);
        $result = $this->post('/api/v1/assets/import', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(3, $result['imported'], json_encode($result['warnings'] ?? []));

        $rows = collect($this->getJson('/api/v1/assets?per_page=50')->json('data'))->keyBy('name');
        $laptop = $rows['Laptop Dell Latitude 5440'];
        $this->assertEquals(['COMPUTO', 1400.0, 2800.0, now('America/Lima')->format('Y-m')], [$laptop['category'], $laptop['accumulated_depreciation'], $laptop['book_value'], $laptop['depreciation_from']]);
        $this->assertEquals(['AF-CAM-01', 'VEHICULO', '2024-02', 20000.0], [$rows['Camioneta Hilux 4x4']['code'], $rows['Camioneta Hilux 4x4']['category'],
            $rows['Camioneta Hilux 4x4']['depreciation_from'], $rows['Camioneta Hilux 4x4']['salvage_value']]);
        $this->assertSame(120, $rows['Escritorio en L']['useful_life_months']);
        // Importar no deja asientos.
        $this->assertFalse(DB::table('acc_journal_entries')->where('tenant_id', $this->tenantId)->whereIn('source_type', ['ASSET', 'DEPRECIATION'])->exists());

        // Otra vez: el código repetido se omite y las demás filas entran con el siguiente código.
        $again = $this->post('/api/v1/assets/import', ['file' => new UploadedFile($path, 'activos.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(2, $again['imported']);
        $this->assertStringContainsString('AF-CAM-01', implode(' ', $again['warnings']));
        $book = IOFactory::load($path);
        $this->assertStringContainsString('Plantilla de importación de activos fijos', (string) $book->getActiveSheet()->getCell('A1')->getValue());
        @unlink($path);
    }
}
