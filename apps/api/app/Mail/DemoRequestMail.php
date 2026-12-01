<?php

namespace App\Mail;

use App\Modules\Subscription\Support\DemoRequests;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;

/**
 * Solicitud de demo: acuse al interesado (RECEIVED), aviso a la plataforma (NOTICE) y
 * confirmación de la demo agendada (CONFIRMED).
 */
class DemoRequestMail extends Mailable
{
    public function __construct(public object $demo, public string $type) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->type) {
            'NOTICE' => "Nueva solicitud de demo: {$this->demo->company}",
            'CONFIRMED' => 'Su demo de '.config('app.name').' quedó agendada',
            default => 'Recibimos su solicitud de demo',
        });
    }

    public function content(): Content
    {
        $d = $this->demo;
        $app = config('app.name');
        $modality = DemoRequests::MODALITIES[$d->modality] ?? $d->modality;
        $preferred = $d->preferred_date
            ? Carbon::parse($d->preferred_date)->locale('es')->isoFormat('dddd D [de] MMMM').($d->preferred_slot ? ' · '.(DemoRequests::SLOTS[$d->preferred_slot] ?? '') : '')
            : 'Sin preferencia';
        $when = $d->scheduled_at ? Carbon::parse($d->scheduled_at)->setTimezone('America/Lima')->locale('es')->isoFormat('dddd D [de] MMMM, HH:mm').' (hora de Lima)' : '';

        $rows = match ($this->type) {
            'CONFIRMED' => array_filter(['Fecha y hora' => $when, 'Modalidad' => $modality, 'Enlace' => (string) $d->meeting_link]),
            'NOTICE' => array_filter([
                'Contacto' => $d->contact_name, 'Empresa' => $d->company, 'Correo' => $d->email, 'Teléfono' => (string) $d->phone,
                'Colaboradores' => (string) $d->team_size, 'Interés' => (string) $d->interest, 'Modalidad' => $modality,
                'Preferencia' => $preferred, 'Comentarios' => (string) $d->message,
            ]),
            default => ['Modalidad' => $modality, 'Preferencia' => $preferred],
        };
        [$heading, $paragraphs] = match ($this->type) {
            'NOTICE' => ["Nueva solicitud de demo de {$d->company}", ['Llegó una solicitud de demo desde la web.', 'Atiéndela desde la consola → Solicitudes de demo.']],
            'CONFIRMED' => ['Su demo quedó agendada', ["Hola, {$d->contact_name}: confirmamos su demostración de {$app}.", 'Si necesita cambiar la fecha, responda este correo.']],
            default => ['Recibimos su solicitud', ["Hola, {$d->contact_name}: gracias por su interés en {$app}.", 'Un consultor le escribirá en las próximas horas hábiles para confirmar la fecha y la hora.']],
        };

        return new Content(
            view: 'mail.details',
            text: 'mail.details-text',
            with: ['heading' => $heading, 'intro' => '', 'paragraphs' => $paragraphs, 'preview' => $paragraphs[0], 'rows' => $rows, 'notice' => "Solicitud de demo de {$app}."],
        );
    }
}
