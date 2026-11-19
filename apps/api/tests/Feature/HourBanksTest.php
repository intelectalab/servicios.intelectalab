<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Bolsas de horas (kit v1.5, D-39): RN-COM-19 (las horas aprobadas descuentan el periodo y el
 * umbral avisa una sola vez) y RN-COM-20 (cerrar el periodo factura el exceso una sola vez y
 * arrastra el saldo hasta el tope).
 */
class HourBanksTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['CONTRATOS', 'ORDENES_TRABAJO', 'TIMESHEETS', 'FINANZAS', 'PORTAL'];

    private const ADMIN = [
        'hour_banks.view', 'hour_banks.create', 'hour_banks.manage', 'hour_banks.approve', 'hour_banks.export',
        'time_entries.view', 'time_entries.approve', 'contracted_services.view', 'work_orders.view', 'work_orders.create', 'billing.view',
    ];

    private function scoped(User $user, string $scope): User
    {
        DB::table('role_scopes')->updateOrInsert(
            ['role_id' => DB::table('user_roles')->where('user_id', $user->id)->value('role_id'), 'resource' => 'hour_banks'],
            ['tenant_id' => $this->tenantId, 'scope' => $scope],
        );

        return $user;
    }

    /** Horas enviadas de la persona en una OT, el día indicado (hora de Lima), aprobadas por el administrador. */
    private function approvedHours(User $admin, User $technician, string $workOrderId, float $hours, Carbon $day, int $hour = 9): string
    {
        $id = (string) Str::uuid();
        $start = $day->copy()->setTimezone('America/Lima')->setTime($hour, 0)->utc();
        DB::table('time_entries')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'user_id' => $technician->id, 'work_order_id' => $workOrderId,
            'started_at' => $start, 'ended_at' => $start->copy()->addMinutes((int) round($hours * 60)), 'hours' => $hours, 'hourly_cost' => 20,
            'billable' => true, 'status' => 'SUBMITTED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as($admin);
        $this->postJson("/api/v1/time-entries/{$id}/approve")->assertOk();

        return $id;
    }

    public function test_approved_hours_consume_the_period_alert_once_and_closing_bills_the_overage_once(): void
    {
        $this->makeTenant(self::MODULES);
        $admin = $this->scoped($this->makeUser('Ana Admin', self::ADMIN), 'TENANT');
        $technician = $this->makeUser('Tito Técnico', ['time_entries.view', 'time_entries.create']);
        $contracted = $this->makeContracted();
        $order = $this->order($this->makeUser('Ops', ['work_orders.view', 'work_orders.create', 'contracted_services.view']), $contracted);
        $lastMonth = now('America/Lima')->subMonthNoOverflow()->startOfMonth();
        $this->as($admin);

        // Reglas de la bolsa: horas y tarifa positivas, umbral de 1 a 100 %.
        $this->postJson('/api/v1/hour-banks', ['contracted_service_id' => $contracted, 'hours_per_period' => 0, 'frequency' => 'MONTHLY',
            'rollover' => 'NONE', 'overage_rate' => 0, 'alert_pct' => 150, 'starts_on' => $lastMonth->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['hours_per_period', 'overage_rate', 'alert_pct']);

        $bank = $this->postJson('/api/v1/hour-banks', [
            'contracted_service_id' => $contracted, 'hours_per_period' => 10, 'frequency' => 'MONTHLY', 'rollover' => 'NEXT_PERIOD',
            'max_rollover_hours' => 3, 'overage_rate' => 50, 'alert_pct' => 80, 'starts_on' => $lastMonth->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('VIGENTE', mb_strtoupper($bank['status_label']));
        // Una sola bolsa abierta por servicio contratado.
        $this->postJson('/api/v1/hour-banks', ['contracted_service_id' => $contracted, 'hours_per_period' => 5, 'frequency' => 'MONTHLY',
            'rollover' => 'NONE', 'overage_rate' => 50, 'alert_pct' => 80, 'starts_on' => $lastMonth->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('contracted_service_id');

        // El mes pasado: 7 h (sin aviso) y luego 2 h (llega al 90 %: un aviso) y 3 h más (exceso de 2 h; sin otro aviso).
        $this->approvedHours($admin, $technician, $order['id'], 7, $lastMonth->copy()->addDays(2));
        $period = DB::table('hour_bank_periods')->where('hour_bank_id', $bank['id'])->where('period_start', $lastMonth->toDateString())->first();
        $this->assertEquals([7, null], [(float) $period->hours_used, $period->alert_sent_at]);
        $this->approvedHours($admin, $technician, $order['id'], 2, $lastMonth->copy()->addDays(3));
        $this->approvedHours($admin, $technician, $order['id'], 3, $lastMonth->copy()->addDays(4));
        $period = DB::table('hour_bank_periods')->where('id', $period->id)->first();
        $this->assertEquals(12, (float) $period->hours_used);
        $this->assertNotNull($period->alert_sent_at);
        $this->assertSame(1, DB::table('portal_notices')->where('tenant_id', $this->tenantId)->where('link', '/portal/hour-banks')->count());

        // Cerrar el periodo: 2 h de exceso × 50 = un evento facturable; cerrarlo otra vez no crea otro.
        $closed = $this->postJson("/api/v1/hour-banks/{$bank['id']}/periods/{$period->id}/close")->assertOk()->json();
        $this->assertEquals([2, 100, 0], [$closed['overage_hours'], $closed['overage_amount'], $closed['hours_rolled_out']]);
        $events = DB::table('billable_events')->where('source_type', 'HOUR_BANK_OVERAGE')->where('source_id', $period->id)->get();
        $this->assertCount(1, $events);
        $this->assertEquals([100, 118], [(float) $events[0]->base, (float) $events[0]->amount]);
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/periods/{$period->id}/close")->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('hour_bank_periods')->where('id', $period->id)->update(['status' => 'OPEN']));

        // Este mes: 4 h; la ficha muestra el consumo y el periodo pasado cerrado.
        $this->approvedHours($admin, $technician, $order['id'], 4, now('America/Lima'));
        $show = $this->getJson("/api/v1/hour-banks/{$bank['id']}")->assertOk();
        $this->assertEquals([4, 10, 40.0], [$show->json('current.hours_used'), $show->json('current.available'), $show->json('current.pct')]);
        $this->assertSame(['OPEN', 'CLOSED'], array_column($show->json('periods'), 'status'));
        $this->assertCount(1, $show->json('entries'));

        // Lista con indicadores.
        $list = $this->getJson('/api/v1/hour-banks')->assertOk();
        $this->assertSame([1, 0], [$list->json('kpis.active'), $list->json('kpis.over')]);
    }

    public function test_unused_hours_roll_over_up_to_the_cap_and_the_daily_job_closes_expired_periods(): void
    {
        $this->makeTenant(self::MODULES);
        $admin = $this->scoped($this->makeUser('Ana Admin', self::ADMIN), 'TENANT');
        $technician = $this->makeUser('Tito Técnico', ['time_entries.view']);
        $contracted = $this->makeContracted();
        $order = $this->order($this->makeUser('Ops', ['work_orders.view', 'work_orders.create', 'contracted_services.view']), $contracted);
        $lastMonth = now('America/Lima')->subMonthNoOverflow()->startOfMonth();
        $this->as($admin);
        $bank = $this->postJson('/api/v1/hour-banks', [
            'contracted_service_id' => $contracted, 'hours_per_period' => 10, 'frequency' => 'MONTHLY', 'rollover' => 'NEXT_PERIOD',
            'max_rollover_hours' => 3, 'overage_rate' => 40, 'alert_pct' => 90, 'starts_on' => $lastMonth->toDateString(),
        ])->assertCreated()->json();
        $this->approvedHours($admin, $technician, $order['id'], 4, $lastMonth->copy()->addDays(5));

        // La tarea diaria cierra el mes pasado: sobran 6 h, se arrastran 3 (el tope) al mes actual, sin exceso.
        $this->as($admin);
        $this->postJson('/api/v1/hour-banks/run')->assertOk()->assertJsonPath('closed_periods', 1);
        $periods = DB::table('hour_bank_periods')->where('hour_bank_id', $bank['id'])->orderBy('period_start')->get();
        $this->assertEquals(['CLOSED', 3, 0], [$periods[0]->status, (float) $periods[0]->hours_rolled_out, (float) $periods[0]->overage_hours]);
        $this->assertEquals(['OPEN', 3], [$periods[1]->status, (float) $periods[1]->hours_rolled_in]);
        $this->assertSame(0, DB::table('billable_events')->where('source_type', 'HOUR_BANK_OVERAGE')->count());
        $this->getJson("/api/v1/hour-banks/{$bank['id']}")->assertJsonPath('current.available', 13);

        // Suspendida no descuenta; cerrarla factura el exceso del periodo abierto y no vuelve.
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/transitions", ['to' => 'SUSPENDED'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/transitions", ['to' => 'SUSPENDED', 'reason' => 'Cliente en pausa'])->assertOk()->assertJsonPath('status', 'SUSPENDED');
        $loose = $this->approvedHours($admin, $technician, $order['id'], 2, now('America/Lima'));
        $this->assertNull(DB::table('time_entries')->where('id', $loose)->value('hour_bank_period_id'));
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/transitions", ['to' => 'ACTIVE'])->assertOk();
        $this->approvedHours($admin, $technician, $order['id'], 8, now('America/Lima'), 0);
        $this->approvedHours($admin, $technician, $order['id'], 7, now('America/Lima'), 12);
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/transitions", ['to' => 'CLOSED', 'reason' => 'Fin del contrato'])->assertOk()->assertJsonPath('status', 'CLOSED');
        $event = DB::table('billable_events')->where('source_type', 'HOUR_BANK_OVERAGE')->first();
        $this->assertEquals(80, (float) $event->base); // 15 − 13 = 2 h × 40
        $this->postJson("/api/v1/hour-banks/{$bank['id']}/transitions", ['to' => 'ACTIVE'])->assertStatus(422);
        $this->assertDatabaseRejects(fn () => DB::table('hour_banks')->where('id', $bank['id'])->update(['status' => 'ACTIVE']));
    }

    public function test_permissions_scope_and_module(): void
    {
        $this->makeTenant(['ORDENES_TRABAJO']);
        $this->as($this->makeUser('Admin', self::ADMIN));
        $this->getJson('/api/v1/hour-banks')->assertStatus(403);

        $this->makeTenant(self::MODULES);
        $seller = $this->scoped($this->makeUser('Vendedora', ['hour_banks.view', 'hour_banks.create']), 'OWN');
        $admin = $this->scoped($this->makeUser('Admin', self::ADMIN), 'TENANT');
        $mine = $this->makeContracted([], null, $seller);
        $other = $this->makeContracted();
        $this->as($admin);
        foreach ([$mine, $other] as $contracted) {
            $this->postJson('/api/v1/hour-banks', ['contracted_service_id' => $contracted, 'hours_per_period' => 8, 'frequency' => 'MONTHLY',
                'rollover' => 'NONE', 'overage_rate' => 30, 'alert_pct' => 80, 'starts_on' => now('America/Lima')->toDateString()])->assertCreated();
        }
        // La vendedora solo ve la bolsa de su contrato y no puede cerrar periodos.
        $this->as($seller);
        $this->assertSame(1, $this->getJson('/api/v1/hour-banks')->assertOk()->json('total'));
        $bank = DB::table('hour_banks')->where('contracted_service_id', $mine)->first();
        $period = DB::table('hour_bank_periods')->where('hour_bank_id', $bank->id)->first();
        $this->postJson("/api/v1/hour-banks/{$bank->id}/periods/{$period->id}/close")->assertStatus(403);
        $this->as($this->makeUser('Sin permisos', ['contracts.view']));
        $this->getJson('/api/v1/hour-banks')->assertStatus(403);
    }
}
