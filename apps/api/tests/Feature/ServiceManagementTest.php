<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuditCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Gestión de servicios sobre el proyecto (D-30 a D-33, RN-OPS-11 a 14): fases e hitos con
 * aprobación del cliente en el portal y facturación por hito, solicitudes de cambio con
 * segregación, especialistas externos con orden de compra, bitácora de solo alta, informes al
 * cliente y aviso de consumo.
 */
class ServiceManagementTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['ORDENES_TRABAJO', 'PROYECTOS', 'TIMESHEETS', 'CONTRATOS', 'PORTAL', 'FINANZAS', 'COMPRAS'];

    private const OPERATIONS = [
        'contracted_services.view', 'projects.view', 'projects.create', 'projects.manage', 'projects.approve', 'tasks.manage',
        'time_entries.view', 'time_entries.create', 'time_entries.approve', 'cost_entries.view', 'cost_entries.create', 'cost_entries.approve',
        'deliverables.view', 'deliverables.manage', 'deliverables.approve', 'billing.view',
    ];

    private const MANAGEMENT = ['projects.view', 'projects.approve', 'time_entries.view', 'time_entries.approve', 'deliverables.view'];

    private const TECHNICIAN = ['projects.view', 'tasks.manage', 'time_entries.view', 'time_entries.create'];

    private function running(User $as, array $data = []): array
    {
        $this->as($as);
        $project = $this->postJson('/api/v1/projects', ['contracted_service_id' => $this->makeContracted(), 'name' => 'Implementación ERP', ...$data])
            ->assertCreated()->json();
        $this->postJson("/api/v1/projects/{$project['id']}/plan")->assertOk();

        return $this->postJson("/api/v1/projects/{$project['id']}/start")->assertOk()->json();
    }

    private function portalUser(string $customerId, string $role = 'PORTAL_ADMIN'): User
    {
        $user = User::create([
            'email' => 'cliente-'.Str::random(8).'@cliente.test', 'password_hash' => bcrypt('Cliente123'), 'name' => 'Ana Cliente',
            'status' => 'ACTIVE', 'mfa_enabled' => true,
        ]);
        DB::table('portal_users')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'user_id' => $user->id, 'customer_id' => $customerId,
            'role' => $role, 'status' => 'ACTIVE', 'created_at' => now(),
        ]);

        return $user;
    }

    private function supplier(string $name): string
    {
        $partyId = (string) Str::uuid();
        DB::table('parties')->insert(['id' => $partyId, 'tenant_id' => $this->tenantId, 'party_type' => 'ORGANIZATION', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->insert(['party_id' => $partyId, 'legal_name' => $name, 'tax_identifier' => (string) random_int(20100000000, 20999999999)]);
        $id = (string) Str::uuid();
        DB::table('suppliers')->insert(['id' => $id, 'tenant_id' => $this->tenantId, 'party_id' => $partyId, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function purchaseOrder(string $supplierId, User $buyer, User $approver, string $status = 'APPROVED', float $subtotal = 1000): string
    {
        $costCenter = (string) Str::uuid();
        DB::table('cost_centers')->insert(['id' => $costCenter, 'tenant_id' => $this->tenantId, 'code' => 'CC-'.Str::random(4), 'name' => 'Operaciones', 'active' => true]);
        $id = (string) Str::uuid();
        DB::table('purchase_orders')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'order_number' => 'OC-'.Str::upper(Str::random(6)), 'supplier_id' => $supplierId,
            'cost_center_id' => $costCenter, 'currency' => 'PEN', 'subtotal' => $subtotal, 'tax' => round($subtotal * 0.18, 2), 'total' => round($subtotal * 1.18, 2),
            'status' => $status, 'approved_by' => $approver->id, 'approved_at' => $status === 'DRAFT' ? null : now(), 'created_by' => $buyer->id, 'owner_user_id' => $buyer->id,
        ]);

        return $id;
    }

    // ------------------------------------------------------------------ Hitos

    public function test_milestones_with_client_approval_are_decided_only_from_the_portal_and_bill_once(): void
    {
        $this->makeTenant(self::MODULES);
        $lead = $this->makeUser('Jefa de proyecto', self::OPERATIONS);
        $this->as($lead);
        $draft = $this->postJson('/api/v1/projects', ['contracted_service_id' => $this->makeContracted(), 'name' => 'Borrador'])->json();
        $pid = $this->running($lead)['id'];
        $customerId = DB::table('projects')->where('id', $pid)->value('customer_id');

        $phase = $this->postJson("/api/v1/projects/{$pid}/phases", ['name' => 'Implementación', 'starts_on' => '2027-01-01', 'ends_on' => '2027-02-01'])
            ->assertCreated()->json('service.phases.0');
        $this->postJson("/api/v1/projects/{$pid}/phases", ['name' => 'X', 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01'])->assertStatus(422)->assertJsonValidationErrors('ends_on');
        $this->postJson("/api/v1/projects/{$pid}/milestones", ['name' => 'Y', 'billing_amount' => 0])->assertStatus(422)->assertJsonValidationErrors('billing_amount');
        $client = $this->postJson("/api/v1/projects/{$pid}/milestones", [
            'name' => 'Aceptación del módulo de ventas', 'phase_id' => $phase['id'], 'client_approval_required' => true, 'billing_amount' => 1000,
        ])->assertCreated()->json('service.milestones.0');
        $internal = $this->postJson("/api/v1/projects/{$pid}/milestones", ['name' => 'Configuración inicial', 'phase_id' => $phase['id'], 'billing_amount' => 500])
            ->assertCreated()->json('service.milestones.1');

        // Los hitos avanzan con el proyecto en ejecución.
        $this->postJson("/api/v1/projects/{$draft['id']}/milestones", ['name' => 'Z'])->assertCreated();
        $z = DB::table('project_milestones')->where('project_id', $draft['id'])->value('id');
        $this->postJson("/api/v1/projects/{$draft['id']}/milestones/{$z}/start")->assertStatus(422);

        // Sin aprobación del cliente: lo completa el responsable y deja un evento por facturar (500 + IGV).
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$internal['id']}/complete")->assertStatus(422);
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$internal['id']}/start")->assertOk();
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$internal['id']}/submit")->assertStatus(422);
        $done = $this->postJson("/api/v1/projects/{$pid}/milestones/{$internal['id']}/complete")->assertOk()->json('service.milestones.1');
        $this->assertEquals(['COMPLETED', 'PENDING'], [$done['status'], $done['event_status']]);
        $this->assertEquals(590.0, (float) DB::table('billable_events')->where('id', $done['billable_event_id'])->value('amount'));

        // Con aprobación del cliente: no se completa aquí (RN-OPS-11), ni siquiera por la base.
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$client['id']}/start")->assertOk();
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$client['id']}/complete")->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertDatabaseRejects(fn () => DB::table('project_milestones')->where('id', $client['id'])->update(['status' => 'COMPLETED', 'completed_on' => now()]));
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$client['id']}/submit")->assertOk()->assertJsonPath('service.milestones.0.status', 'AWAITING_CLIENT');
        $this->assertTrue(DB::table('outgoing_messages')->where('event', 'customer.milestone_awaiting')->where('customer_id', $customerId)->exists());
        $this->putJson("/api/v1/projects/{$pid}/milestones/{$client['id']}", ['name' => 'Otro'])->assertStatus(422);

        // El portal: solo lectura ve, no decide; el Portal Admin observa (con motivo) y luego aprueba.
        $viewer = $this->portalUser($customerId, 'PORTAL_VIEWER');
        $admin = $this->portalUser($customerId);
        $this->as($viewer);
        $list = $this->getJson('/api/v1/portal/projects')->assertOk()->json('data');
        $this->assertEquals([$pid], array_column($list, 'id'));
        $this->assertEquals(['total' => 2, 'done' => 1, 'awaiting' => 1], $list[0]['milestones']);
        $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", ['decision' => 'APPROVED'])->assertForbidden();
        $this->getJson("/api/v1/portal/projects/{$draft['id']}")->assertNotFound();

        $this->as($admin);
        $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", ['decision' => 'REJECTED'])->assertStatus(422)->assertJsonValidationErrors('note');
        // Lo que no es una imagen no se acepta como foto.
        $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", [
            'decision' => 'REJECTED', 'note' => 'Falta el reporte', 'evidence_image' => 'data:image/jpeg;base64,ZmFrZQ==',
        ])->assertStatus(422)->assertJsonValidationErrors('evidence_image');
        // La foto del celular se guarda como documento del proyecto (antes solo se anotaba).
        Storage::fake('documents');
        $png = 'data:image/png;base64,'.base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", [
            'decision' => 'REJECTED',
            'note' => 'Falta el reporte de ventas por sede',
            'evidence_image' => $png,
        ])->assertOk()->assertJsonPath('milestones.0.status', 'REJECTED');
        $this->assertStringContainsString('[Foto de evidencia: Evidencia del cliente', (string) DB::table('project_milestones')->where('id', $client['id'])->value('decision_note'));
        $photo = DB::table('documents')->join('document_links', 'document_links.document_id', '=', 'documents.id')
            ->where('document_links.entity_type', 'Project')->where('document_links.entity_id', $pid)->where('documents.document_type', 'Evidencia')->first();
        $this->assertNotNull($photo);
        $this->assertSame('INTERNAL', $photo->visibility);
        $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", ['decision' => 'APPROVED'])->assertStatus(422);
        $this->as($lead);
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$client['id']}/submit")->assertOk();
        $this->as($admin);
        $detail = $this->postJson("/api/v1/portal/milestones/{$client['id']}/decision", ['decision' => 'APPROVED'])->assertOk()->json();
        $this->assertEquals(['COMPLETED', 'Ana Cliente'], [$detail['milestones'][0]['status'], $detail['milestones'][0]['decided_by']]);
        $this->assertEquals('DONE', $detail['phases'][0]['status']);
        // Sin costos internos en el portal.
        $this->assertArrayNotHasKey('billable_event_id', $detail['milestones'][0]);
        $this->assertArrayNotHasKey('budget_revenue', $detail);

        // Un evento por hito (RN-FIN-01): 1000 + IGV; la ficha suma lo facturado.
        $this->assertEquals(1, DB::table('billable_events')->where('source_type', 'CONTRACT_MILESTONE')->where('source_id', $client['id'])->count());
        $this->as($lead);
        $profit = $this->getJson("/api/v1/projects/{$pid}")->assertOk()->json('service.profitability');
        $this->assertEquals([1500.0, 0.0, 1500.0, 2], [$profit['billed'], $profit['invoiced'], $profit['pending_billing'], $profit['billing_milestones']]);
        $this->assertTrue(DB::table('notifications')->where('user_id', $lead->id)->where('event', 'project.milestone_decided')->exists());

        // Completado, no vuelve atrás.
        $this->assertDatabaseRejects(fn () => DB::table('project_milestones')->where('id', $client['id'])->update(['status' => 'IN_PROGRESS']));
        $this->postJson("/api/v1/projects/{$pid}/milestones/{$client['id']}/cancel", ['reason' => 'x'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ Solicitudes de cambio

    public function test_change_requests_are_approved_by_someone_else_and_raise_the_budget(): void
    {
        $this->makeTenant(self::MODULES);
        $lead = $this->makeUser('Jefa de proyecto', self::OPERATIONS);
        $manager = $this->makeUser('Gerencia', self::MANAGEMENT);
        $pid = $this->running($lead, ['budget_hours' => 40])['id'];

        $this->postJson("/api/v1/projects/{$pid}/changes", ['title' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['description', 'origin']);
        $change = $this->postJson("/api/v1/projects/{$pid}/changes", [
            'title' => 'Reporte por sede', 'description' => 'El cliente pide un reporte de ventas por sede.', 'origin' => 'CLIENT',
            'requested_by_name' => 'Rosa Pérez', 'impact_hours' => 12, 'impact_amount' => 1800,
        ])->assertCreated()->json('service.change_requests.0');
        $this->assertEquals(['SC-'.date('Y').'-0001', 'DRAFT'], [$change['code'], $change['status']]);
        $cid = $change['id'];

        $this->postJson("/api/v1/projects/{$pid}/changes/{$cid}/submit")->assertOk();
        $this->assertTrue(DB::table('notifications')->where('user_id', $manager->id)->where('event', 'project.change_submitted')->exists());
        $this->putJson("/api/v1/projects/{$pid}/changes/{$cid}", ['title' => 'Y', 'description' => 'Y', 'origin' => 'CLIENT'])->assertStatus(422);
        // Enviada, su impacto ya no cambia (la base).
        $this->assertDatabaseRejects(fn () => DB::table('project_change_requests')->where('id', $cid)->update(['impact_hours' => 99]));
        // Quien la registró no la aprueba (la API y la base).
        $this->postJson("/api/v1/projects/{$pid}/changes/{$cid}/approve")->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertDatabaseRejects(fn () => DB::table('project_change_requests')->where('id', $cid)->update(['status' => 'APPROVED', 'decided_by' => $lead->id]));
        // Gerencia aprueba pero no gestiona: no registra cambios.
        $this->as($manager);
        $this->postJson("/api/v1/projects/{$pid}/changes", ['title' => 'Z', 'description' => 'Z', 'origin' => 'INTERNAL'])->assertForbidden();
        $this->postJson("/api/v1/projects/{$pid}/changes/{$cid}/approve")->assertOk()->assertJsonPath('service.change_requests.0.status', 'APPROVED');
        $applied = $this->postJson("/api/v1/projects/{$pid}/changes/{$cid}/apply")->assertOk()->json();
        $this->assertEquals(['APPLIED', 52.0, 2560.0], [$applied['service']['change_requests'][0]['status'], $applied['budget_hours'], $applied['budget_revenue']]);
        $this->postJson("/api/v1/projects/{$pid}/changes/{$cid}/apply")->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('project_change_requests')->where('id', $cid)->update(['status' => 'APPROVED']));

        // Rechazar pide motivo y es definitivo.
        $this->as($lead);
        $other = $this->postJson("/api/v1/projects/{$pid}/changes", ['title' => 'App móvil', 'description' => 'Agregar app.', 'origin' => 'INTERNAL'])->json('service.change_requests.0.id');
        $this->postJson("/api/v1/projects/{$pid}/changes/{$other}/submit")->assertOk();
        $this->as($manager);
        $this->postJson("/api/v1/projects/{$pid}/changes/{$other}/reject")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/projects/{$pid}/changes/{$other}/reject", ['reason' => 'Fuera del alcance del contrato'])->assertOk();
        $this->postJson("/api/v1/projects/{$pid}/changes/{$other}/approve")->assertStatus(422);
    }

    // ------------------------------------------------------------------ Especialistas externos

    public function test_external_specialists_activate_only_with_an_approved_purchase_order_and_count_in_the_margin(): void
    {
        $this->makeTenant(self::MODULES);
        $lead = $this->makeUser('Jefa de proyecto', self::OPERATIONS);
        $manager = $this->makeUser('Gerencia', self::MANAGEMENT);
        $buyer = $this->makeUser('Compras', ['purchases.view']);
        $pid = $this->running($lead)['id'];
        $expert = $this->supplier('Consultores Andinos SAC');
        $other = $this->supplier('Otro Proveedor SAC');

        $this->postJson("/api/v1/projects/{$pid}/external", ['supplier_id' => $expert, 'scope' => 'Integración SUNAT', 'rate_type' => 'HOURLY', 'rate_amount' => 60])
            ->assertStatus(422)->assertJsonValidationErrors('hours_estimated');
        $assignment = $this->postJson("/api/v1/projects/{$pid}/external", [
            'supplier_id' => $expert, 'scope' => 'Integración con facturación electrónica', 'rate_type' => 'HOURLY', 'rate_amount' => 60, 'hours_estimated' => 20,
        ])->assertCreated()->json('service.external.0');
        $this->assertEquals([1200.0, 'PROPOSED', 'Consultores Andinos SAC'], [$assignment['estimated_amount'], $assignment['status'], $assignment['supplier']['name']]);
        $aid = $assignment['id'];

        $draftPo = $this->purchaseOrder($expert, $buyer, $manager, 'DRAFT');
        $otherPo = $this->purchaseOrder($other, $buyer, $manager);
        $goodPo = $this->purchaseOrder($expert, $buyer, $manager, 'APPROVED', 1150);
        $this->assertEquals([$goodPo], array_column($this->getJson("/api/v1/projects/{$pid}/external/{$aid}/purchase-orders")->assertOk()->json('data'), 'id'));

        // Activar es de quien supervisa y exige la orden aprobada del mismo proveedor (RN-OPS-12).
        $this->as($manager);
        $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/activate")->assertStatus(422)->assertJsonValidationErrors('purchase_order_id');
        $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/activate", ['purchase_order_id' => $draftPo])->assertStatus(422);
        $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/activate", ['purchase_order_id' => $otherPo])->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('project_external_assignments')->where('id', $aid)->update(['status' => 'ACTIVE']));
        $project = $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/activate", ['purchase_order_id' => $goodPo])->assertOk()->json();
        $this->assertEquals(['ACTIVE', 1150.0], [$project['service']['external'][0]['status'], $project['service']['external'][0]['actual_amount']]);
        $this->assertEquals($pid, DB::table('purchase_orders')->where('id', $goodPo)->value('project_id'));
        // RN-OPS-14: el especialista entra al costo y al margen (760 − 1150).
        $this->assertEquals([1150.0, 1150.0, -390.0], [$project['metrics']['external_cost'], $project['metrics']['cost'], $project['metrics']['margin']]);
        // Activa: el especialista, la tarifa y la orden ya no cambian.
        $this->assertDatabaseRejects(fn () => DB::table('project_external_assignments')->where('id', $aid)->update(['rate_amount' => 10]));

        $this->as($lead);
        $this->putJson("/api/v1/projects/{$pid}/external/{$aid}", ['supplier_id' => $expert, 'scope' => 'X', 'rate_type' => 'FIXED', 'rate_amount' => 1])->assertStatus(422);
        $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/complete", ['hours_actual' => 18.5])->assertOk()
            ->assertJsonPath('service.external.0.status', 'COMPLETED')->assertJsonPath('service.external.0.hours_actual', 18.5);
        $this->postJson("/api/v1/projects/{$pid}/external/{$aid}/cancel", ['reason' => 'x'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ Bitácora, equipo e informes

    public function test_team_log_reports_and_consumption_alert(): void
    {
        Storage::fake('documents');
        $this->makeTenant(self::MODULES);
        $lead = $this->makeUser('Jefa de proyecto', self::OPERATIONS);
        $tito = $this->makeUser('Tito', self::TECHNICIAN, 'OWN');
        $viewer = $this->makeUser('Solo ve', ['projects.view']);
        $pid = $this->running($lead, ['budget_hours' => 4, 'budget_cost' => 1000])['id'];
        $customerId = DB::table('projects')->where('id', $pid)->value('customer_id');
        $this->portalUser($customerId);

        // Fuera del equipo, el técnico (alcance propio) no ve el proyecto; en el equipo, sí.
        $this->as($tito);
        $this->getJson("/api/v1/projects/{$pid}")->assertNotFound();
        $this->as($lead);
        $this->putJson("/api/v1/projects/{$pid}/members", ['user_id' => $tito->id, 'role' => 'Consultor', 'hours_allocated' => 30])->assertOk()
            ->assertJsonPath('service.members.0.name', 'Tito')->assertJsonPath('service.members.0.hourly_cost', 50);

        // Bitácora: la escribe quien trabaja tareas; nunca se edita.
        $this->as($tito);
        $this->getJson("/api/v1/projects/{$pid}")->assertOk();
        $this->postJson("/api/v1/projects/{$pid}/logs", ['log_date' => now('America/Lima')->addDay()->toDateString(), 'category' => 'BUG_FIX', 'title' => 'X', 'description' => 'X'])
            ->assertStatus(422)->assertJsonValidationErrors('log_date');
        $log = $this->postJson("/api/v1/projects/{$pid}/logs", [
            'log_date' => now('America/Lima')->toDateString(), 'category' => 'BUG_FIX', 'title' => 'Error al timbrar facturas',
            'description' => 'Se corrigió el envío del XML.', 'root_cause' => 'Certificado vencido', 'minutes' => 90, 'schedule_impact_days' => 1,
        ])->assertCreated()->json('service.logs.0');
        $this->assertEquals(['Corrección de error', 'Tito', 90], [$log['category_label'], $log['author'], $log['minutes']]);
        $this->assertDatabaseRejects(fn () => DB::table('project_technical_logs')->where('id', $log['id'])->update(['title' => 'Otro']));
        $this->assertDatabaseRejects(fn () => DB::table('project_technical_logs')->where('id', $log['id'])->delete());
        $this->as($viewer);
        $this->postJson("/api/v1/projects/{$pid}/logs", ['log_date' => now('America/Lima')->toDateString(), 'category' => 'OTHER', 'title' => 'X', 'description' => 'X'])->assertForbidden();

        // Aviso al llegar al 80 % de las horas (4 h de 4), una sola vez.
        $this->as($tito);
        $entry = $this->postJson('/api/v1/time-entries', [
            'project_id' => $pid, 'started_at' => now()->subDay()->setTime(9, 0)->toIso8601String(), 'ended_at' => now()->subDay()->setTime(13, 0)->toIso8601String(),
        ])->assertCreated()->json();
        $this->as($lead);
        $this->postJson("/api/v1/time-entries/{$entry['id']}/approve")->assertOk();
        // Lo aprueba la jefa de proyecto, que es quien lleva el proyecto: el aviso va a quienes supervisan (no a quien aprobó).
        $this->assertEquals(0, DB::table('notifications')->where('event', 'project.consumption_alert')->where('user_id', $lead->id)->count());
        $this->assertNotNull(DB::table('projects')->where('id', $pid)->value('alert_hours_at'));
        $profit = $this->getJson("/api/v1/projects/{$pid}")->assertOk()->json('service.profitability');
        $this->assertEquals([100, true, 20, false], [$profit['hours_pct'], $profit['hours_alert'], $profit['budget_pct'], $profit['budget_alert']]);
        $this->assertNotNull(DB::table('projects')->where('id', $pid)->value('alert_hours_at'));

        // Informe: borrador con la foto del periodo; al enviarse queda en el portal y no cambia.
        $report = $this->postJson("/api/v1/projects/{$pid}/reports", [
            'period_start' => now('America/Lima')->subDays(7)->toDateString(), 'period_end' => now('America/Lima')->toDateString(), 'summary' => 'Avance de la semana.',
        ])->assertCreated()->json('service.reports.0');
        $this->assertEquals(['DRAFT', 4.0], [$report['status'], $report['snapshot']['hours']['period']]);
        $this->assertEquals([['category' => 'Corrección de error', 'total' => 1]], $report['snapshot']['technical_work']);
        $send = "/api/v1/projects/{$pid}/reports/{$report['id']}/send";
        $this->post($send, ['file' => UploadedFile::fake()->createWithContent('informe.docx', 'PK')], ['Accept' => 'application/json'])->assertStatus(422);
        $sent = $this->post($send, ['file' => UploadedFile::fake()->createWithContent('informe.pdf', '%PDF-1.4 informe')], ['Accept' => 'application/json'])
            ->assertOk()->json('service.reports.0');
        $this->assertEquals('SENT', $sent['status']);
        $this->assertTrue(DB::table('outgoing_messages')->where('event', 'customer.project_report')->exists());
        $this->assertEquals('PORTAL', DB::table('documents')->where('id', $sent['document_id'])->value('visibility'));
        $this->putJson("/api/v1/projects/{$pid}/reports/{$report['id']}", ['period_start' => '2027-01-01', 'period_end' => '2027-01-02', 'summary' => 'X'])->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('project_reports')->where('id', $report['id'])->update(['summary' => 'Otro']));

        // El cliente ve el informe enviado y lo descarga; la bitácora y los costos no.
        $client = DB::table('portal_users')->where('customer_id', $customerId)->value('user_id');
        $this->as(User::find($client));
        $portal = $this->getJson("/api/v1/portal/projects/{$pid}")->assertOk()->json();
        $this->assertEquals([$report['id']], array_column($portal['reports'], 'id'));
        $this->assertArrayNotHasKey('logs', $portal);
        $this->postJson("/api/v1/portal/projects/{$pid}/documents/{$sent['document_id']}/url")->assertOk()->assertJsonStructure(['url']);

        // Todo queda en el historial del proyecto, con su texto.
        $actions = DB::table('audit_logs')->where('entity_type', 'Project')->where('entity_id', $pid)->pluck('action')->unique();
        foreach ($actions as $action) {
            $this->assertNotEquals($action, AuditCatalog::actionLabel($action), "Falta el texto de {$action}");
        }
    }
}
