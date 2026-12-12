<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Reporte de utilización del equipo (Control → Reportes → Utilización del equipo).
 *
 * Lo que importa de verdad es la aritmética, porque de ella sale el número con el que se dirige
 * la empresa. Los casos que se comprueban son los que una hoja de cálculo hecha a mano suele
 * equivocar: una ausencia a caballo entre dos meses, alguien que entró a mitad del periodo,
 * horas de otro mes, horas rechazadas y horas cargadas sin ficha de empleado.
 */
class UtilizationReportTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const FROM = '2026-11-01';

    private const TO = '2026-11-30';

    private string $projectId;

    /** Una persona con su jornada semanal y, si se indica, su fecha de ingreso. */
    private function employee(string $given, string $family, float $weeklyHours, ?string $userId = null, ?string $hireDate = null, ?string $terminationDate = null): string
    {
        $partyId = (string) Str::uuid();
        DB::table('parties')->insert(['id' => $partyId, 'tenant_id' => $this->tenantId, 'party_type' => 'PERSON', 'status' => 'ACTIVE']);
        DB::table('persons')->insert(['party_id' => $partyId, 'given_names' => $given, 'family_name' => $family]);

        $id = (string) Str::uuid();
        DB::table('employees')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'person_party_id' => $partyId, 'user_id' => $userId,
            'status' => $terminationDate ? 'TERMINATED' : 'ACTIVE', 'weekly_hours' => $weeklyHours,
            'hire_date' => $hireDate ?? '2024-01-01', 'termination_date' => $terminationDate,
        ]);

        return $id;
    }

    private function leave(string $employeeId, string $from, string $to, string $status = 'APPROVED'): void
    {
        $typeId = DB::table('hr_leave_types')->where('tenant_id', $this->tenantId)->value('id');
        if (! $typeId) {
            $typeId = (string) Str::uuid();
            DB::table('hr_leave_types')->insert(['id' => $typeId, 'tenant_id' => $this->tenantId, 'code' => 'VAC', 'name' => 'Vacaciones']);
        }
        DB::table('hr_leave_requests')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'employee_id' => $employeeId,
            'leave_type_id' => $typeId, 'date_from' => $from, 'date_to' => $to,
            'days' => (int) (strtotime($to) - strtotime($from)) / 86400 + 1, 'status' => $status,
        ]);
    }

    private function entry(?string $employeeId, ?string $userId, string $day, float $hours, bool $billable, string $status): void
    {
        DB::table('time_entries')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId,
            'employee_id' => $employeeId, 'user_id' => $userId, 'project_id' => $this->projectId,
            'started_at' => $day.' 09:00:00-05', 'ended_at' => $day.' 17:00:00-05',
            'hours' => $hours, 'billable' => $billable, 'status' => $status,
            'reject_reason' => $status === 'REJECTED' ? 'Horas duplicadas' : null,
        ]);
    }

    private function report(): array
    {
        $response = $this->getJson('/api/v1/reports/utilizacion?from='.self::FROM.'&to='.self::TO.'&per_page=50');
        $response->assertOk();

        return collect($response->json('data'))->keyBy('person')->all();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTenant(['PROYECTOS', 'TIMESHEETS']);
        $customerId = $this->makeCustomer();
        $this->projectId = (string) Str::uuid();
        DB::table('projects')->insert([
            'id' => $this->projectId, 'tenant_id' => $this->tenantId, 'customer_id' => $customerId,
            'code' => 'P-1', 'name' => 'Proyecto', 'status' => 'IN_PROGRESS',
        ]);
    }

    public function test_descuenta_solo_los_dias_de_ausencia_que_caen_en_el_periodo(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $ana = $this->employee('Ana', 'Quispe', 48);
        // Del 29 de octubre al 3 de noviembre: solo los 3 días de noviembre bajan las disponibles.
        $this->leave($ana, '2026-10-29', '2026-11-03');

        $rows = $this->actingAs($manager)->report();

        // (48 / 7) x (30 días - 3 de ausencia) = 185.14
        $this->assertSame(185.14, $rows['Ana Quispe']['available_hours']);
    }

    public function test_prorratea_a_quien_entro_a_mitad_del_periodo(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $this->employee('Luis', 'Torres', 24, null, '2026-11-16');

        $rows = $this->actingAs($manager)->report();

        // (24 / 7) x 15 días contratados = 51.43
        $this->assertSame(51.43, $rows['Luis Torres']['available_hours']);
    }

    public function test_solo_cuentan_las_horas_aprobadas_del_periodo_y_las_pendientes_van_aparte(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $ana = $this->employee('Ana', 'Quispe', 48);
        $this->entry($ana, null, '2026-11-05', 100, true, 'APPROVED');
        $this->entry($ana, null, '2026-11-06', 20, false, 'APPROVED');
        $this->entry($ana, null, '2026-11-07', 8, true, 'SUBMITTED');
        $this->entry($ana, null, '2026-10-20', 10, true, 'APPROVED');   // otro mes
        $this->entry($ana, null, '2026-11-08', 10, true, 'REJECTED');   // rechazada

        $row = $this->actingAs($manager)->report()['Ana Quispe'];

        $this->assertEquals(100.0, $row['billable_hours'], 'Ni el otro mes ni las rechazadas entran.');
        $this->assertEquals(20.0, $row['non_billable_hours']);
        $this->assertEquals(8.0, $row['pending_hours'], 'Las que faltan aprobar se muestran, pero no suman.');
    }

    public function test_cuenta_las_horas_cargadas_por_usuario_sin_ficha_de_empleado(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $worker = $this->makeUser('Técnico', ['time_entries.view']);
        $this->employee('Luis', 'Torres', 48, $worker->id);
        // Registro sin employee_id: se enlaza por el usuario, o las horas se perderían.
        $this->entry(null, $worker->id, '2026-11-20', 40, true, 'APPROVED');

        $this->assertEquals(40.0, $this->actingAs($manager)->report()['Luis Torres']['billable_hours']);
    }

    public function test_quien_no_cargo_nada_aparece_con_utilizacion_cero(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $this->employee('Ana', 'Quispe', 48);

        $row = $this->actingAs($manager)->report()['Ana Quispe'];

        // El equipo desocupado es justo lo que el reporte tiene que mostrar: no se oculta la fila.
        $this->assertEquals(0.0, $row['billable_hours']);
        $this->assertEquals(0.0, $row['utilization']);
    }

    public function test_quien_ceso_antes_del_periodo_no_aparece(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $this->employee('Ana', 'Quispe', 48, null, '2024-01-01', '2026-09-30');
        $this->employee('Luis', 'Torres', 48, null, '2024-01-01', '2026-11-20');

        $rows = $this->actingAs($manager)->report();

        $this->assertArrayNotHasKey('Ana Quispe', $rows);
        $this->assertArrayHasKey('Luis Torres', $rows, 'Quien cesó dentro del periodo sí trabajó parte de él.');
    }

    public function test_la_utilizacion_sale_de_las_horas_facturables_sobre_las_disponibles(): void
    {
        $manager = $this->makeUser('Gerente', ['reports.view', 'time_entries.view']);
        $ana = $this->employee('Ana', 'Quispe', 48);
        $this->leave($ana, '2026-10-29', '2026-11-03');
        $this->entry($ana, null, '2026-11-05', 100, true, 'APPROVED');

        $row = $this->actingAs($manager)->report()['Ana Quispe'];

        // 100 / 185.14 = 54.0 %
        $this->assertEquals(54.0, $row['utilization']);
    }

    public function test_con_alcance_propio_cada_persona_solo_se_ve_a_si_misma(): void
    {
        $worker = $this->makeUser('Técnico', ['reports.view', 'time_entries.view'], 'OWN');
        $this->employee('Luis', 'Torres', 48, $worker->id);
        $this->employee('Ana', 'Quispe', 48);

        $rows = $this->actingAs($worker)->report();

        $this->assertArrayHasKey('Luis Torres', $rows);
        $this->assertArrayNotHasKey('Ana Quispe', $rows, 'Con alcance propio no se ve la carga de los demás.');
    }

    public function test_el_reporte_exige_el_permiso_de_horas(): void
    {
        $user = $this->makeUser('Sin horas', ['reports.view']);

        $this->actingAs($user)->getJson('/api/v1/reports/utilizacion')->assertForbidden();
    }
}
