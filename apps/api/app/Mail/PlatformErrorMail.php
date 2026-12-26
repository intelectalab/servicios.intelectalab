<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso de una falla del sistema a los correos que eligió la plataforma (consola → Errores del sistema). */
class PlatformErrorMail extends Mailable
{
    private const SOURCES = ['API' => 'Servidor', 'WEB' => 'Pantalla', 'TASK' => 'Tarea automática'];

    /** @param array<string, string> $rows */
    public function __construct(public string $subjectLine, public string $heading, public string $intro, public array $rows, public string $url) {}

    public static function for(object $row, bool $reopened): self
    {
        $rows = array_filter([
            'Qué pasó' => $row->message,
            'Dónde' => $row->route,
            'Origen' => self::SOURCES[$row->source] ?? $row->source,
            'Empresa' => (string) $row->tenant_name,
            'Veces' => (string) $row->occurrences,
            'Versión' => (string) $row->version,
        ], fn ($value) => $value !== '');

        return new self(
            ($reopened ? 'Volvió un error del sistema: ' : 'Error del sistema: ').mb_strimwidth($row->message, 0, 80, '…'),
            $reopened ? 'Volvió un error que estaba resuelto' : 'Hay un error en el sistema',
            'El sistema registró una falla. Ábrela en la consola para ver el detalle y marcarla como resuelta o ignorada.',
            $rows,
            self::link($row->id),
        );
    }

    public static function test(): self
    {
        return new self('Prueba: avisos de errores del sistema', 'Los avisos funcionan',
            'Este es un correo de prueba. Cuando el sistema registre una falla, el aviso llegará a esta dirección.',
            ['Enviado desde' => 'Consola → Errores del sistema'], self::link());
    }

    private static function link(?string $id = null): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/superadmin/errores'.($id ? '?error='.$id : '');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.details', text: 'mail.details-text', with: [
            'heading' => $this->heading, 'intro' => $this->intro, 'preview' => $this->intro, 'rows' => $this->rows,
            'button' => ['label' => 'Abrir en la consola', 'url' => $this->url],
        ]);
    }
}
