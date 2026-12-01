<?php

namespace App\Modules\Subscription\Support;

use App\Mail\ComplaintSheetMail;
use App\Models\User;
use App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController;
use App\Modules\Support\Support\SlaCalendar;
use App\Services\LocalTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Libro de Reclamaciones de la plataforma: número correlativo sin saltos, plazo en días hábiles
 * (sin sábados, domingos ni feriados nacionales), y los correos con la copia de la hoja y con la
 * respuesta. Un correo que no sale no impide registrar ni responder: queda la constancia en PDF.
 */
class ComplaintsBook
{
    public const CONNECTION = PlatformDashboardController::CONNECTION;

    public const KINDS = ['RECLAMO' => 'Reclamo', 'QUEJA' => 'Queja'];

    public static function db()
    {
        return DB::connection(self::CONNECTION);
    }

    public static function provider(): array
    {
        return [
            'name' => (string) config('complaints.provider_name'),
            'ruc' => (string) config('complaints.provider_ruc'),
            'address' => (string) config('complaints.provider_address'),
        ];
    }

    /** Fecha límite: N días hábiles después de la fecha de registro (en Lima). */
    public static function dueDate(Carbon $from, ?int $days = null): Carbon
    {
        $days ??= (int) config('complaints.response_days', 15);
        $holidays = array_flip(array_keys(SlaCalendar::DEFAULT_HOLIDAYS));
        $day = $from->copy()->setTimezone('America/Lima')->startOfDay();
        for ($n = 0; $n < $days;) {
            $day->addDay();
            if ($day->isWeekend() || isset($holidays[$day->toDateString()])) {
                continue;
            }
            $n++;
        }

        return $day;
    }

    /** Siguiente número (dentro de la transacción y con el libro bloqueado: dos hojas a la vez no comparten número). */
    public static function nextNumber(): int
    {
        self::db()->statement("SELECT pg_advisory_xact_lock(hashtext('complaint_sheets'))");

        return (int) self::db()->table('complaint_sheets')->max('number') + 1;
    }

    public static function code(int $number): string
    {
        return 'LR-'.LocalTime::today()->format('Y').'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /** Lo que ve el consumidor (y la constancia en PDF): la hoja completa y, si ya hay, la respuesta. */
    public static function publicRow(object $s): array
    {
        return [
            'code' => $s->code, 'number' => (int) $s->number, 'created_at' => $s->created_at, 'due_date' => $s->due_date,
            'provider' => ['name' => $s->provider_name, 'ruc' => $s->provider_ruc, 'address' => $s->provider_address],
            'consumer' => [
                'name' => $s->consumer_name, 'document' => $s->consumer_document, 'email' => $s->consumer_email, 'phone' => $s->consumer_phone,
                'address' => $s->consumer_address, 'guardian' => $s->guardian,
            ],
            'item' => ['type' => $s->item_type, 'amount' => $s->amount !== null ? (float) $s->amount : null, 'description' => $s->item_description],
            'kind' => $s->kind, 'kind_label' => self::KINDS[$s->kind] ?? $s->kind, 'detail' => $s->detail, 'request' => $s->request,
            'status' => $s->status, 'response' => $s->response, 'responded_at' => $s->responded_at,
        ];
    }

    /** Copia de la hoja al consumidor y aviso a la plataforma. Devuelve si la copia salió. */
    public static function sendCopy(object $sheet): bool
    {
        $sent = self::send($sheet->consumer_email, new ComplaintSheetMail($sheet, 'COPY'));
        if ($sent) {
            self::db()->table('complaint_sheets')->where('id', $sheet->id)->update(['copy_sent_at' => now()]);
        }
        $team = User::where('is_super_admin', true)->where('status', 'ACTIVE')->pluck('email')->all();
        if ($extra = config('complaints.notify_email')) {
            $team[] = $extra;
        }
        foreach (array_unique($team) as $email) {
            self::send($email, new ComplaintSheetMail($sheet, 'NOTICE'));
        }

        return $sent;
    }

    public static function sendResponse(object $sheet): bool
    {
        $sent = self::send($sheet->consumer_email, new ComplaintSheetMail($sheet, 'RESPONSE'));
        if ($sent) {
            self::db()->table('complaint_sheets')->where('id', $sheet->id)->update(['response_sent_at' => now()]);
        }

        return $sent;
    }

    private static function send(string $to, ComplaintSheetMail $mail): bool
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
