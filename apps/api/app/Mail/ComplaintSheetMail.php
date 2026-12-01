<?php

namespace App\Mail;

use App\Modules\Subscription\Support\ComplaintsBook;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Libro de Reclamaciones: copia de la hoja al consumidor (COPY), aviso a la plataforma (NOTICE)
 * y respuesta al consumidor (RESPONSE).
 */
class ComplaintSheetMail extends Mailable
{
    public function __construct(public object $sheet, public string $type) {}

    public function envelope(): Envelope
    {
        $code = $this->sheet->code;

        return new Envelope(subject: match ($this->type) {
            'NOTICE' => "Nueva hoja del Libro de Reclamaciones {$code}",
            'RESPONSE' => "Respuesta a su hoja de reclamación {$code}",
            default => "Copia de su hoja de reclamación {$code}",
        });
    }

    public function content(): Content
    {
        $s = $this->sheet;
        $kind = ComplaintsBook::KINDS[$s->kind] ?? $s->kind;
        $due = \Illuminate\Support\Carbon::parse($s->due_date)->format('d/m/Y');
        $rows = [
            'Hoja N°' => $s->code,
            'Fecha' => \Illuminate\Support\Carbon::parse($s->created_at)->setTimezone('America/Lima')->format('d/m/Y H:i'),
            'Proveedor' => "{$s->provider_name} · RUC {$s->provider_ruc}",
            'Consumidor' => "{$s->consumer_name} ({$s->consumer_document})",
            'Bien contratado' => $s->item_type.($s->amount !== null ? ' · S/ '.number_format((float) $s->amount, 2) : ''),
            'Tipo' => $kind,
            'Detalle' => $s->detail,
            'Pedido' => $s->request,
        ];
        [$heading, $paragraphs] = match ($this->type) {
            'NOTICE' => ["Nueva {$kind} {$s->code}", ["Se registró una hoja en el Libro de Reclamaciones. Hay que responderla hasta el {$due} (15 días hábiles).", 'Respóndela desde la consola → Libro de Reclamaciones.']],
            'RESPONSE' => ["Respuesta a su hoja {$s->code}", ['Esta es la respuesta del proveedor a su hoja de reclamación:', (string) $s->response]],
            default => ["Su hoja {$s->code} quedó registrada", ["Recibimos su {$kind}. Le enviaremos la respuesta a esta dirección a más tardar el {$due} (15 días hábiles).", 'Presentar esta hoja no impide acudir a otras vías de solución ni es requisito previo para denunciar ante el Indecopi.']],
        };

        return new Content(
            view: 'mail.details',
            text: 'mail.details-text',
            with: [
                'heading' => $heading, 'intro' => '', 'paragraphs' => $paragraphs, 'preview' => $paragraphs[0], 'rows' => $rows,
                'notice' => "Libro de Reclamaciones de {$s->provider_name} (Ley N° 29571).",
            ],
        );
    }
}
