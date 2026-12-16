<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Con el mailing (Elastic Email) cada correo del sistema lleva `IsTransactional: True`, para que no
 * se trate como marketing (sin enlace de baja). Sin la opción, el correo sale como siempre.
 */
class TransactionalMailHeaderTest extends TestCase
{
    private function sendAndGetHeader(): ?string
    {
        config(['mail.default' => 'array']);
        Mail::raw('Su código es 123456', fn ($m) => $m->to('cliente@example.com')->subject('Código'));

        $sent = app('mailer')->getSymfonyTransport()->messages()->last();
        $header = $sent->getOriginalMessage()->getHeaders()->get('IsTransactional');

        return $header?->getBodyAsString();
    }

    public function test_mail_is_marked_transactional_when_enabled(): void
    {
        config(['mail.transactional_header' => true]);

        $this->assertSame('True', $this->sendAndGetHeader());
    }

    public function test_mail_has_no_header_when_disabled(): void
    {
        config(['mail.transactional_header' => false]);

        $this->assertNull($this->sendAndGetHeader());
    }
}
