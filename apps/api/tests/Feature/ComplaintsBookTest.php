<?php

namespace Tests\Feature;

use App\Mail\ComplaintSheetMail;
use App\Modules\Subscription\Support\ComplaintsBook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Libro de Reclamaciones (Ley 29571): número correlativo, plazo de 15 días hábiles sin feriados,
 * copia al consumidor, consulta con código y documento, respuesta única desde la consola y una
 * hoja que la base no deja modificar ni borrar.
 */
class ComplaintsBookTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function sheet(array $data = []): array
    {
        return [
            'consumer_name' => 'María Quispe Rojas', 'consumer_document' => 'DNI 45678912', 'consumer_email' => 'Maria@Correo.pe',
            'consumer_phone' => '987654321', 'consumer_address' => 'Av. Arequipa 123, Lima', 'item_type' => 'Suscripción plan Empresa',
            'amount' => 499, 'item_description' => 'Factura F001-120', 'kind' => 'RECLAMO',
            'detail' => 'Se me cobró dos veces la suscripción de noviembre.', 'request' => 'Que se devuelva el cobro duplicado.', 'declared' => true,
            ...$data,
        ];
    }

    public function test_the_due_date_counts_fifteen_business_days_without_weekends_or_national_holidays(): void
    {
        // Lunes 30/11/2026 → 15 días hábiles, saltando el 8 y 9 de diciembre (feriados) y el 25 (Navidad).
        $this->assertSame('2026-12-23', ComplaintsBook::dueDate(Carbon::parse('2026-11-30 15:00', 'America/Lima'))->toDateString());
    }

    public function test_a_consumer_registers_a_sheet_gets_a_copy_and_looks_it_up_and_the_console_answers_once(): void
    {
        Mail::fake();
        $sa = $this->superAdmin();

        $this->postJson('/api/v1/public/complaints', $this->sheet(['declared' => false]))->assertStatus(422)->assertJsonValidationErrors('declared');
        $this->postJson('/api/v1/public/complaints', $this->sheet(['website' => 'http://spam']))->assertStatus(422);

        $first = $this->postJson('/api/v1/public/complaints', $this->sheet())->assertCreated()->json();
        $second = $this->postJson('/api/v1/public/complaints', $this->sheet(['kind' => 'QUEJA', 'consumer_email' => 'otro@correo.pe']))->assertCreated()->json();
        $this->assertSame($first['number'] + 1, $second['number'], 'El número es correlativo.');
        $this->assertMatchesRegularExpression('/^LR-\d{4}-\d{6}$/', $first['code']);
        $this->assertSame('maria@correo.pe', $first['consumer']['email']);
        $this->assertSame('GRUPO DE SOLUCIONES CREATIVAS', $first['provider']['name']);
        $this->assertTrue($first['copy_sent']);
        Mail::assertSent(ComplaintSheetMail::class, fn ($m) => $m->type === 'COPY' && $m->hasTo('maria@correo.pe'));
        Mail::assertSent(ComplaintSheetMail::class, fn ($m) => $m->type === 'NOTICE' && $m->hasTo($sa->email));

        // Consulta: con el documento (aunque se escriba distinto) sí; con otro, la misma respuesta que si no existiera.
        $this->postJson('/api/v1/public/complaints/lookup', ['code' => strtolower($first['code']), 'document' => '45678912'])->assertOk()->assertJsonPath('status', 'PENDING');
        $this->postJson('/api/v1/public/complaints/lookup', ['code' => $first['code'], 'document' => '11111111'])->assertNotFound();
        $this->postJson('/api/v1/public/complaints/lookup', ['code' => 'LR-2026-999999', 'document' => '45678912'])->assertNotFound();

        // Consola: bandeja, respuesta (una vez) que llega al consumidor y a su consulta.
        $this->signIn($sa);
        $list = $this->getJson('/api/v1/superadmin/complaints')->assertOk()->json('data');
        $row = collect($list)->firstWhere('code', $first['code']);
        $this->assertSame('PENDING', $row['status']);
        $this->postJson("/api/v1/superadmin/complaints/{$row['id']}/respond", ['response' => 'corto'])->assertStatus(422);
        $this->postJson("/api/v1/superadmin/complaints/{$row['id']}/respond", ['response' => 'Revisamos el cobro y devolvimos S/ 499.00 a su tarjeta el 02/12.'])
            ->assertOk()->assertJsonPath('status', 'ANSWERED')->assertJsonPath('response_sent', true);
        Mail::assertSent(ComplaintSheetMail::class, fn ($m) => $m->type === 'RESPONSE' && $m->hasTo('maria@correo.pe'));
        $this->postJson("/api/v1/superadmin/complaints/{$row['id']}/respond", ['response' => 'Otra respuesta distinta y larga.'])->assertStatus(409);
        $this->getJson('/api/v1/superadmin/audit?action=platform.complaint.respond')->assertOk()->assertJsonPath('data.0.action', 'platform.complaint.respond');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/public/complaints/lookup', ['code' => $first['code'], 'document' => 'DNI 45678912'])
            ->assertOk()->assertJsonPath('status', 'ANSWERED')->assertJsonPath('response', 'Revisamos el cobro y devolvimos S/ 499.00 a su tarjeta el 02/12.');

        // La base protege la hoja: no se cambia lo registrado, no se cambia la respuesta y no se borra.
        $db = DB::connection('pgsql_platform');
        $this->assertDatabaseRejectsOn($db, fn () => $db->table('complaint_sheets')->where('id', $row['id'])->update(['detail' => 'otro']));
        $this->assertDatabaseRejectsOn($db, fn () => $db->table('complaint_sheets')->where('id', $row['id'])->update(['response' => 'otra']));
        $this->assertDatabaseRejectsOn($db, fn () => $db->table('complaint_sheets')->where('id', $row['id'])->delete());
        // Y la app de las empresas no la lee.
        $this->assertDatabaseRejects(fn () => DB::table('complaint_sheets')->count());
    }

    public function test_if_the_mail_is_down_the_sheet_is_still_registered(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP caído'));
        $res = $this->postJson('/api/v1/public/complaints', $this->sheet())->assertCreated()->json();
        $this->assertFalse($res['copy_sent']);
        $this->assertNull(DB::connection('pgsql_platform')->table('complaint_sheets')->where('code', $res['code'])->value('copy_sent_at'));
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
