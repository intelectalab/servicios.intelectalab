<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Pedido de restauración de datos: el aviso a los superadministradores cuando una empresa lo pide,
 * y la respuesta de soporte a quien lo pidió.
 */
class RestoreRequestMail extends Mailable
{
    /** @param array<string, string> $rows */
    public function __construct(
        public string $subjectLine,
        public string $heading,
        public string $intro,
        public array $rows,
        public string $buttonLabel,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.details',
            text: 'mail.details-text',
            with: [
                'heading' => $this->heading,
                'intro' => $this->intro,
                'preview' => $this->intro,
                'rows' => $this->rows,
                'button' => ['label' => $this->buttonLabel, 'url' => $this->url],
            ],
        );
    }
}
