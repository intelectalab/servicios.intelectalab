<?php

namespace Tests\Feature;

use App\Mail\DemoRequestMail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * «Solicitar demo» de la landing: se guarda (con aceptación y campo trampa), avisa a la
 * plataforma y al interesado, y la consola le da seguimiento hasta agendarla y confirmarla.
 */
class DemoRequestTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function demo(array $data = []): array
    {
        return [
            'contact_name' => 'Ana Torres · Gerente de finanzas', 'company' => '20601234567 · Servicios Andinos S.A.C.', 'email' => 'Ana@Andinos.pe',
            'phone' => '987654321', 'team_size' => '16 a 50', 'interest' => 'Facturación y SUNAT', 'modality' => 'VIDEO',
            'preferred_date' => now('America/Lima')->addDays(3)->toDateString(), 'preferred_slot' => 'MORNING',
            'message' => 'Usamos Excel para las órdenes.', 'consent' => true,
            ...$data,
        ];
    }

    public function test_a_visitor_requests_a_demo_and_the_console_schedules_and_confirms_it(): void
    {
        Mail::fake();
        $sa = $this->superAdmin();

        $this->postJson('/api/v1/public/demo-requests', $this->demo(['consent' => false]))->assertStatus(422)->assertJsonValidationErrors('consent');
        $this->postJson('/api/v1/public/demo-requests', $this->demo(['website' => 'http://spam']))->assertStatus(422);
        $this->postJson('/api/v1/public/demo-requests', $this->demo(['preferred_date' => now()->subDay()->toDateString()]))->assertStatus(422)->assertJsonValidationErrors('preferred_date');
        $this->postJson('/api/v1/public/demo-requests', $this->demo(['modality' => 'CHAT']))->assertStatus(422);

        // Máximo 5 envíos cada 10 minutos por dirección: los 4 rechazos de arriba ya cuentan.
        $this->postJson('/api/v1/public/demo-requests', $this->demo())->assertCreated()->assertJsonPath('email', 'ana@andinos.pe');
        $this->postJson('/api/v1/public/demo-requests', $this->demo())->assertStatus(429);
        \Illuminate\Support\Facades\Cache::flush();
        // Doble envío seguido: una sola solicitud.
        $this->postJson('/api/v1/public/demo-requests', $this->demo())->assertCreated();
        $db = DB::connection('pgsql_platform');
        $this->assertSame(1, $db->table('demo_requests')->where('email', 'ana@andinos.pe')->count());
        Mail::assertSent(DemoRequestMail::class, fn ($m) => $m->type === 'RECEIVED' && $m->hasTo('ana@andinos.pe'));
        Mail::assertSent(DemoRequestMail::class, fn ($m) => $m->type === 'NOTICE' && $m->hasTo($sa->email));

        // La consola exige sesión de superadmin.
        $this->getJson('/api/v1/superadmin/demo-requests')->assertUnauthorized();
        $this->signIn($sa);
        $row = collect($this->getJson('/api/v1/superadmin/demo-requests')->assertOk()->json('data'))->firstWhere('email', 'ana@andinos.pe');
        $this->assertSame('NEW', $row['status']);
        $this->assertSame('Videollamada', $row['modality_label']);
        $this->assertNotNull($row['notice_sent_at']);
        // Las bandejas de la landing se exportan como las demás pantallas de la consola (queda en la auditoría).
        foreach (['demo_requests', 'complaint_sheets', 'blog_posts', 'newsletter_subscribers'] as $table) {
            $this->postJson('/api/v1/superadmin/dashboard/exports', ['table' => $table, 'format' => 'xlsx', 'rows' => 1])->assertSuccessful();
        }

        // Agendar exige fecha y hora; con fecha, se guarda en hora de Lima y sale la confirmación.
        $this->putJson("/api/v1/superadmin/demo-requests/{$row['id']}", ['status' => 'SCHEDULED'])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->putJson("/api/v1/superadmin/demo-requests/{$row['id']}", ['status' => 'SCHEDULED', 'scheduled_at' => '2026-12-10T10:00', 'meeting_link' => 'ftp://x'])->assertStatus(422);
        $saved = $this->putJson("/api/v1/superadmin/demo-requests/{$row['id']}", [
            'status' => 'SCHEDULED', 'scheduled_at' => '2026-12-10T10:00', 'meeting_link' => 'https://meet.google.com/abc-defg-hij',
            'notes' => 'Le interesa la integración contable.', 'send_confirmation' => true, 'updated_at' => $row['updated_at'],
        ])->assertOk()->assertJsonPath('status', 'SCHEDULED')->assertJsonPath('confirmation_sent', true)->json();
        $this->assertSame('2026-12-10 15:00:00', $db->table('demo_requests')->where('id', $row['id'])->value(DB::raw("to_char(scheduled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')")));
        Mail::assertSent(DemoRequestMail::class, fn ($m) => $m->type === 'CONFIRMED' && $m->hasTo('ana@andinos.pe'));
        $this->assertNotNull($saved['confirmation_sent_at']);

        // Con la versión vieja, no se pisa lo que guardó otro.
        $this->putJson("/api/v1/superadmin/demo-requests/{$row['id']}", ['status' => 'DISCARDED', 'updated_at' => $row['updated_at']])->assertStatus(409);
        $this->getJson('/api/v1/superadmin/audit?action=platform.demo_request.update')->assertOk()->assertJsonPath('data.0.action', 'platform.demo_request.update');

        // La base protege lo que escribió el interesado y no deja borrar; las empresas no la ven.
        $this->assertDatabaseRejectsOn($db, fn () => $db->table('demo_requests')->where('id', $row['id'])->update(['email' => 'otro@x.pe']));
        $this->assertDatabaseRejectsOn($db, fn () => $db->table('demo_requests')->where('id', $row['id'])->delete());
        $this->assertDatabaseRejects(fn () => DB::table('demo_requests')->count());
    }

    public function test_if_the_mail_is_down_the_request_is_still_saved(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP caído'));
        $this->postJson('/api/v1/public/demo-requests', $this->demo(['email' => 'sin.correo@andinos.pe']))->assertCreated();
        $row = DB::connection('pgsql_platform')->table('demo_requests')->where('email', 'sin.correo@andinos.pe')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->notice_sent_at);
    }

    private function assertDatabaseRejectsOn($connection, callable $attempt): void
    {
        try {
            $connection->transaction($attempt);
            $this->fail('La base aceptó un cambio que debía rechazar.');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }
    }
}
