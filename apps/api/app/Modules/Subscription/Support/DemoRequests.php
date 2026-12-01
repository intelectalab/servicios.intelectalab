<?php

namespace App\Modules\Subscription\Support;

use App\Mail\DemoRequestMail;
use App\Models\User;
use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Solicitudes de demo de la landing: textos, filas para la consola y correos (que pueden fallar sin perder la solicitud). */
class DemoRequests
{
    public const CONNECTION = PlatformDashboardController::CONNECTION;

    public const MODALITIES = ['VIDEO' => 'Videollamada', 'PHONE' => 'Llamada telefónica', 'ONSITE' => 'Presencial (Lima)'];

    public const SLOTS = ['MORNING' => 'Mañana (9:00 a 13:00)', 'AFTERNOON' => 'Tarde (14:00 a 18:00)', 'ANY' => 'Cualquier hora'];

    public const STATUSES = ['NEW' => 'Nueva', 'CONTACTED' => 'Contactada', 'SCHEDULED' => 'Demo agendada', 'DONE' => 'Demo realizada', 'DISCARDED' => 'Descartada'];

    public static function db()
    {
        return DB::connection(self::CONNECTION);
    }

    public static function row(object $r): array
    {
        return [
            'id' => $r->id, 'contact_name' => $r->contact_name, 'company' => $r->company, 'email' => $r->email, 'phone' => $r->phone,
            'team_size' => $r->team_size, 'interest' => $r->interest,
            'modality' => $r->modality, 'modality_label' => self::MODALITIES[$r->modality] ?? $r->modality,
            'preferred_date' => $r->preferred_date, 'preferred_slot' => $r->preferred_slot,
            'preferred_slot_label' => $r->preferred_slot ? (self::SLOTS[$r->preferred_slot] ?? $r->preferred_slot) : null,
            'message' => $r->message, 'status' => $r->status, 'status_label' => self::STATUSES[$r->status] ?? $r->status,
            'scheduled_at' => $r->scheduled_at, 'meeting_link' => $r->meeting_link, 'notes' => $r->notes,
            'notice_sent_at' => $r->notice_sent_at, 'confirmation_sent_at' => $r->confirmation_sent_at,
            'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
        ];
    }

    /** Acuse al interesado y aviso a los superadmins. Devuelve si salió el aviso a la plataforma. */
    public static function sendReceived(object $r): bool
    {
        self::send($r->email, new DemoRequestMail($r, 'RECEIVED'));
        $team = User::where('is_super_admin', true)->where('status', 'ACTIVE')->pluck('email')->all();
        if ($extra = config('complaints.notify_email')) {
            $team[] = $extra;
        }
        $sent = false;
        foreach (array_unique($team) as $email) {
            $sent = self::send($email, new DemoRequestMail($r, 'NOTICE')) || $sent;
        }
        if ($sent) {
            self::db()->table('demo_requests')->where('id', $r->id)->update(['notice_sent_at' => now()]);
        }

        return $sent;
    }

    /** Confirmación de la demo agendada (fecha, modalidad y enlace) al interesado. */
    public static function sendConfirmation(object $r): bool
    {
        $sent = self::send($r->email, new DemoRequestMail($r, 'CONFIRMED'));
        if ($sent) {
            self::db()->table('demo_requests')->where('id', $r->id)->update(['confirmation_sent_at' => now()]);
        }

        return $sent;
    }

    private static function send(string $to, DemoRequestMail $mail): bool
    {
        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
