<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Avisos por fecha (`reminders:run`): contratos por vencer y actividades del CRM pendientes.
 *
 * Lo que importa de verdad: que avise a tiempo, que avise a quien corresponde, y que **no repita**
 * el aviso cuando la tarea corre otra vez (corre todos los días y los contratos siguen venciendo
 * durante semanas).
 */
class DateRemindersTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private const MODULES = ['CONTRATOS', 'CRM', 'FINANZAS'];

    private const PERMISSIONS = ['contracts.view', 'contracts.manage', 'activities.view', 'activities.manage'];

    /** Un contrato activo que termina en `$days` días. */
    private function contract(string $customerId, int $days, string $status = 'ACTIVE'): string
    {
        $id = (string) Str::uuid();
        DB::table('contracts')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'customer_id' => $customerId,
            'contract_number' => 'CTR-'.strtoupper(Str::random(6)),
            'status' => $status,
            'start_date' => now()->subMonths(6)->toDateString(),
            'end_date' => now()->addDays($days)->toDateString(),
        ]);

        return $id;
    }

    private function activity(?string $ownerId, int $daysFromNow, ?string $completedAt = null): string
    {
        $id = (string) Str::uuid();
        DB::table('crm_activities')->insert([
            'id' => $id, 'tenant_id' => $this->tenantId, 'activity_type' => 'CALL',
            'subject' => 'Llamar para confirmar la propuesta',
            'due_at' => now()->addDays($daysFromNow), 'completed_at' => $completedAt,
            'owner_user_id' => $ownerId,
        ]);

        return $id;
    }

    /**
     * Corre la tarea como la corre el programador: sin nadie conectado. Notifier no avisa a quien
     * hizo la acción, y en la prueba el usuario conectado es justamente el que debe recibir el aviso.
     */
    private function runReminders(array $options = []): \Illuminate\Testing\PendingCommand
    {
        $this->app['auth']->forgetGuards();

        return $this->artisan('reminders:run', $options);
    }

    private function notifications(string $event): \Illuminate\Support\Collection
    {
        // La tarea deja la empresa activa en blanco al terminar; sin volver a ponerla, RLS no deja ver nada.
        DB::statement("SELECT set_config('app.tenant_id', ?, false)", [$this->tenantId]);

        return DB::table('notifications')->where('tenant_id', $this->tenantId)->where('event', $event)->get();
    }

    public function test_avisa_un_contrato_por_vencer_y_no_repite_el_aviso(): void
    {
        $this->makeTenant(self::MODULES);
        $manager = $this->makeUser('Comercial', self::PERMISSIONS);
        $this->as($manager);
        $customer = $this->makeCustomer('Minera Los Andes SAC');
        $contract = $this->contract($customer, 10);

        $this->runReminders([])->assertSuccessful();

        $sent = $this->notifications('contract.expiring');
        $this->assertCount(1, $sent, 'Tenía que salir un aviso para quien gestiona contratos.');
        $this->assertSame($manager->id, $sent->first()->user_id);
        $this->assertSame("/contracts/{$contract}", $sent->first()->link);
        $this->assertStringContainsString('Minera Los Andes SAC', $sent->first()->body);
        $this->assertStringContainsString('vence en 10 días', $sent->first()->body);

        // Al día siguiente el contrato sigue por vencer, pero el aviso ya salió: no se repite.
        $this->runReminders([])->assertSuccessful();
        $this->assertCount(1, $this->notifications('contract.expiring'));
    }

    public function test_no_avisa_contratos_fuera_de_la_ventana_ni_los_que_no_estan_activos(): void
    {
        $this->makeTenant(self::MODULES);
        $manager = $this->makeUser('Comercial', self::PERMISSIONS);
        $this->as($manager);
        $customer = $this->makeCustomer();

        $this->contract($customer, 90);                  // demasiado lejos
        $this->contract($customer, -5);                  // ya terminó
        $this->contract($customer, 10, 'DRAFT');         // borrador
        $this->contract($customer, 10, 'TERMINATED');    // terminado

        $this->runReminders([])->assertSuccessful();

        $this->assertCount(0, $this->notifications('contract.expiring'));

        // Con una ventana más amplia, el de 90 días sí entra.
        $this->runReminders(['--days' => 120])->assertSuccessful();
        $this->assertCount(1, $this->notifications('contract.expiring'));
    }

    public function test_avisa_la_actividad_vencida_solo_a_su_responsable(): void
    {
        $this->makeTenant(self::MODULES);
        $owner = $this->makeUser('Vendedor', self::PERMISSIONS);
        $other = $this->makeUser('Otro vendedor', self::PERMISSIONS);
        $this->as($owner);

        $this->activity($owner->id, -2);

        $this->runReminders([])->assertSuccessful();

        $sent = $this->notifications('activity.due');
        $this->assertCount(1, $sent, 'El aviso es solo para quien la tiene a su cargo.');
        $this->assertSame($owner->id, $sent->first()->user_id);
        $this->assertSame('Actividad vencida', $sent->first()->subject);
        $this->assertNotSame($other->id, $sent->first()->user_id);
    }

    public function test_no_avisa_actividades_completadas_ni_futuras_ni_sin_responsable(): void
    {
        $this->makeTenant(self::MODULES);
        $owner = $this->makeUser('Vendedor', self::PERMISSIONS);
        $this->as($owner);

        $this->activity($owner->id, -3, now()->toDateTimeString()); // ya completada
        $this->activity($owner->id, 5);                             // vence en 5 días
        $this->activity(null, -1);                                  // sin responsable a quien avisar

        $this->runReminders([])->assertSuccessful();

        $this->assertCount(0, $this->notifications('activity.due'));
    }

    /** La que vence hoy avisa, con otro título que la que ya venció. */
    public function test_la_actividad_de_hoy_avisa_con_su_propio_titulo(): void
    {
        $this->makeTenant(self::MODULES);
        $owner = $this->makeUser('Vendedor', self::PERMISSIONS);
        $this->as($owner);

        // Dentro de hoy, pero más tarde.
        DB::table('crm_activities')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'activity_type' => 'MEETING',
            'subject' => 'Reunión de cierre', 'due_at' => now()->endOfDay()->subMinute(),
            'owner_user_id' => $owner->id,
        ]);

        $this->runReminders([])->assertSuccessful();

        $sent = $this->notifications('activity.due');
        $this->assertCount(1, $sent);
        $this->assertSame('Actividad para hoy', $sent->first()->subject);
    }

    /** Una empresa no ve los avisos de otra. */
    public function test_cada_empresa_recibe_solo_sus_avisos(): void
    {
        $this->makeTenant(self::MODULES);
        $first = $this->makeUser('Comercial', self::PERMISSIONS);
        $this->as($first);
        $this->contract($this->makeCustomer('Cliente de la primera'), 7);
        $firstTenant = $this->tenantId;

        $this->makeTenant(self::MODULES);
        $second = $this->makeUser('Comercial', self::PERMISSIONS);
        $this->as($second);
        $this->contract($this->makeCustomer('Cliente de la segunda'), 7);

        $this->runReminders([])->assertSuccessful();

        foreach ([[$firstTenant, $first->id], [$this->tenantId, $second->id]] as [$tenantId, $userId]) {
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);
            $rows = DB::table('notifications')->where('tenant_id', $tenantId)->where('event', 'contract.expiring')->get();
            $this->assertCount(1, $rows);
            $this->assertSame($userId, $rows->first()->user_id);
        }
    }
}
