<?php

namespace App\Services;

use App\Modules\Documents\Support\DocumentStore;
use App\Modules\Subscription\Support\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;
use ZipArchive;

/**
 * Copia completa de los datos de UNA empresa (Configuración → Respaldo y mantenimiento).
 *
 * Aislamiento: todo se lee con la conexión de la aplicación (erp_app) y `app.tenant_id` fijado en
 * la empresa de la copia, así que cada tabla pasa por su política de aislamiento (RLS): es la base
 * de datos la que impide que entre una fila de otra empresa, no un filtro de este código.
 *
 * Contenido del ZIP:
 *  - indice.xlsx: qué tabla está en qué archivo y cuántas filas tiene, más los datos de la copia.
 *  - datos/<tabla>.xlsx (o .csv si la tabla es muy grande o tiene textos que no caben en una
 *    celda de Excel, para no recortar nada).
 *  - archivos/: los adjuntos subidos (Documentos, evidencias…) y el logo de la marca.
 *  - manifiesto.json: cada archivo de la copia con su tamaño y su huella SHA-256.
 *  - LEEME.txt.
 * El ZIP completo también tiene su huella (tenant_backups.sha256), que se ve en el historial.
 * No incluye contraseñas, códigos de invitación, secretos del Credential Vault ni datos técnicos
 * internos (claves de reintento, cola de eventos).
 */
class TenantBackup
{
    /** Disco donde quedan los ZIP mientras están vigentes (storage/app/private/tenant-backups). */
    public const DISK = 'local';

    public const DIR = 'tenant-backups';

    /** Horas que la copia queda disponible para descargar. */
    public const DEFAULT_RETENTION_HOURS = 48;

    /** Días tras los que se recuerda descargar una copia nueva. */
    public const DEFAULT_REMINDER_DAYS = 7;

    /** Copias por empresa y día (las fallidas no cuentan). */
    public const DAILY_LIMIT = 1;

    /** Más celdas que esto y la tabla va en CSV (un Excel enorme agota la memoria del servidor). */
    private const XLSX_MAX_CELLS = 200_000;

    /** Límite de caracteres de una celda de Excel. */
    private const XLSX_MAX_TEXT = 32_000;

    /** Tablas técnicas que no son datos de la empresa. */
    private const SKIP_TABLES = ['idempotency_keys', 'outbox_events', 'tenant_backups'];

    /** Columnas secretas que nunca salen en la copia. */
    private const SKIP_COLUMNS = [
        'credential_versions' => ['secret_ciphertext'],
        'portal_users' => ['invite_code_hash'],
        'outgoing_messages' => ['open_token'],
    ];

    /** Columnas que se quitan en cualquier tabla. */
    private const SKIP_COLUMN_PATTERN = '/(^password|password_hash$|remember_token$|_secret$|^secret$)/';

    /** Tablas de la empresa que la aplicación puede leer, protegidas por aislamiento. */
    public static function tables(): array
    {
        return collect(DB::select(<<<'SQL'
            SELECT c.relname AS name
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relispartition
              AND c.relrowsecurity AND has_table_privilege(current_user, c.oid, 'SELECT')
            ORDER BY c.relname
        SQL))->pluck('name')->reject(fn ($name) => in_array($name, self::SKIP_TABLES, true))->values()->all();
    }

    /**
     * Cuántos registros tiene la empresa, en cuántas tablas, y sus archivos (para el encabezado de la pestaña).
     * Una sola consulta: un conteo por tabla, cada uno bajo el aislamiento de la empresa.
     *
     * @return array{tables: int, rows: int, files: int, files_bytes: int}
     */
    public static function stats(): array
    {
        $tables = self::tables();
        $rows = 0;
        $withData = 0;
        foreach (array_chunk($tables, 60) as $chunk) {
            $sql = implode(' UNION ALL ', array_map(fn ($t) => 'SELECT count(*)::bigint AS n FROM '.self::ident($t), $chunk));
            foreach (DB::select($sql) as $row) {
                $rows += (int) $row->n;
                $withData += (int) $row->n > 0 ? 1 : 0;
            }
        }
        $files = DB::table('file_objects')->selectRaw('count(*) AS n, coalesce(sum(size_bytes), 0) AS bytes')->first();

        return ['tables' => $withData, 'rows' => $rows, 'files' => (int) $files->n, 'files_bytes' => (int) $files->bytes];
    }

    /**
     * Genera la copia pedida. Se llama con `app.tenant_id` ya fijado en la empresa de la copia.
     * Si otra ejecución ya la tomó, no hace nada.
     */
    /** Archivos que van entrando a la copia, con su huella (para manifiesto.json). */
    private static array $manifest = [];

    public static function run(string $backupId): void
    {
        self::$manifest = [];
        $claimed = DB::select(
            "UPDATE tenant_backups SET status = 'RUNNING', started_at = now() WHERE id = ? AND status = 'QUEUED' RETURNING id, tenant_id, requested_by",
            [$backupId]
        )[0] ?? null;
        if (! $claimed) {
            return;
        }

        @set_time_limit(0);
        $folder = self::DIR.'/'.$claimed->tenant_id;
        $work = Storage::disk(self::DISK)->path($folder.'/tmp-'.$backupId);
        $relative = $folder.'/'.$backupId.'.zip';
        $zipPath = Storage::disk(self::DISK)->path($relative);

        try {
            if (! is_dir($work) && ! mkdir($work, 0700, true) && ! is_dir($work)) {
                throw new \RuntimeException('No se pudo preparar la carpeta temporal.');
            }

            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('No se pudo crear el archivo de la copia.');
            }

            $index = [];
            $rowsTotal = 0;
            foreach (self::tables() as $table) {
                [$count, $format] = self::exportTable($table, $work, $zip);
                $index[] = [$table, $count, $format];
                $rowsTotal += $count;
            }

            foreach (self::extraSheets() as $name => [$headers, $rows]) {
                $file = "$work/$name.xlsx";
                self::writeXlsx($file, $name, $headers, $rows, []);
                self::put($zip, $file, "datos/$name.xlsx");
                $index[] = [$name, count($rows), 'Excel'];
                $rowsTotal += count($rows);
            }

            [$filesCount, $missing] = self::addFiles($zip, $work);

            $tenant = DB::table('tenants')->where('id', $claimed->tenant_id)->first(['code', 'name']);
            $requester = $claimed->requested_by ? DB::table('users')->where('id', $claimed->requested_by)->value('name') : null;
            $generated = now(LocalTime::ZONE)->format('d/m/Y H:i').' (hora de Lima)';
            self::writeIndex("$work/indice.xlsx", $index, [
                ['Empresa', $tenant->name ?? ''],
                ['Código', $tenant->code ?? ''],
                ['Generada', $generated],
                ['Pedida por', $requester ?? ''],
                ['Tablas con datos', (string) count(array_filter($index, fn ($r) => $r[1] > 0))],
                ['Registros', (string) $rowsTotal],
                ['Archivos adjuntos', (string) $filesCount],
                ['Archivos que no se pudieron leer', (string) $missing],
            ]);
            self::put($zip, "$work/indice.xlsx", 'indice.xlsx');
            self::putString($zip, 'LEEME.txt', self::readme($tenant->name ?? '', $generated, $missing));
            $zip->addFromString('manifiesto.json', json_encode([
                'empresa' => $tenant->code ?? '',
                'generada' => $generated,
                'algoritmo' => 'SHA-256',
                'archivos' => self::$manifest,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            if (! $zip->close()) {
                throw new \RuntimeException('No se pudo cerrar el archivo de la copia.');
            }

            $hours = self::retentionHours();
            DB::table('tenant_backups')->where('id', $backupId)->update([
                'status' => 'READY',
                'file_path' => $relative,
                'sha256' => hash_file('sha256', $zipPath) ?: null,
                'size_bytes' => filesize($zipPath) ?: 0,
                'tables_count' => count(array_filter($index, fn ($r) => $r[1] > 0)),
                'rows_count' => $rowsTotal,
                'files_count' => $filesCount,
                'files_missing' => $missing,
                'finished_at' => now(),
                'expires_at' => now()->addHours($hours),
            ]);
            AuditLogger::log($claimed->tenant_id, $claimed->requested_by, 'backup.completed', 'TenantBackup', $backupId,
                afterData: ['rows' => $rowsTotal, 'files' => $filesCount, 'missing_files' => $missing, 'size_bytes' => filesize($zipPath) ?: 0]);
            self::notifyRequester($claimed, 'backup.ready', 'Tu copia de datos está lista',
                "Puedes descargarla en Configuración → Respaldo y mantenimiento durante las próximas {$hours} horas.");
        } catch (Throwable $e) {
            Log::error('Copia de datos de la empresa fallida', ['backup' => $backupId, 'error' => $e->getMessage()]);
            @unlink($zipPath);
            DB::table('tenant_backups')->where('id', $backupId)->update([
                'status' => 'FAILED',
                'error' => Str::limit('No se pudo generar la copia. Intenta de nuevo o avisa a soporte.', 500),
                'finished_at' => now(),
            ]);
            AuditLogger::log($claimed->tenant_id, $claimed->requested_by, 'backup.failed', 'TenantBackup', $backupId,
                metadata: ['error' => Str::limit($e->getMessage(), 300)]);
            self::notifyRequester($claimed, 'backup.failed', 'No se pudo generar tu copia de datos',
                'Vuelve a pedirla en Configuración → Respaldo y mantenimiento. Las copias fallidas no cuentan para el límite diario.');
        } finally {
            self::removeDir($work);
        }
    }

    /**
     * Mantenimiento de la empresa fijada en `app.tenant_id`: copias pendientes que nadie tomó,
     * copias que quedaron a medias y copias vencidas (se borra el archivo).
     *
     * @return array{run: int, stale: int, expired: int}
     */
    public static function maintain(): array
    {
        $result = ['run' => 0, 'stale' => 0, 'expired' => 0];

        // A medias por más de una hora (el proceso se cortó): fallida, para que se pueda pedir otra.
        $result['stale'] = DB::table('tenant_backups')->where('status', 'RUNNING')->where('started_at', '<', now()->subHour())
            ->update(['status' => 'FAILED', 'error' => 'La copia se interrumpió. Pídela de nuevo.', 'finished_at' => now()]);

        foreach (DB::table('tenant_backups')->where('status', 'READY')->where('expires_at', '<=', now())->get(['id', 'file_path']) as $row) {
            if ($row->file_path) {
                Storage::disk(self::DISK)->delete($row->file_path);
            }
            DB::table('tenant_backups')->where('id', $row->id)->update(['status' => 'EXPIRED']);
            $result['expired']++;
        }

        // Pedidas hace más de un minuto y aún en cola (la generación tras responder no llegó a correr).
        $queued = DB::table('tenant_backups')->where('status', 'QUEUED')->where('created_at', '<', now()->subMinute())->orderBy('created_at')->pluck('id');
        foreach ($queued as $id) {
            self::run((string) $id);
            $result['run']++;
        }

        return $result;
    }

    public static function retentionHours(): int
    {
        $value = (int) (PlatformSettings::get('maintenance')['backup_retention_hours'] ?? self::DEFAULT_RETENTION_HOURS);

        return max(1, min($value, 168));
    }

    public static function reminderDays(): int
    {
        $value = (int) (PlatformSettings::get('maintenance')['backup_reminder_days'] ?? self::DEFAULT_REMINDER_DAYS);

        return max(1, min($value, 90));
    }

    // ---------------------------------------------------------------------------------------------

    /** @return array{0: int, 1: string} filas y formato */
    private static function exportTable(string $table, string $work, ZipArchive $zip): array
    {
        $columns = collect(DB::select(
            'SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
            ['public', $table]
        ))->reject(fn ($c) => in_array($c->column_name, self::SKIP_COLUMNS[$table] ?? [], true)
            || preg_match(self::SKIP_COLUMN_PATTERN, $c->column_name))->values();
        if ($columns->isEmpty()) {
            return [0, '—'];
        }

        $names = $columns->pluck('column_name')->all();
        $types = $columns->pluck('data_type', 'column_name')->all();
        $select = implode(', ', array_map(fn ($name) => $types[$name] === 'bytea'
            ? 'octet_length('.self::ident($name).') AS '.self::ident($name)
            : self::ident($name), $names));
        $order = in_array('id', $names, true) ? 'id' : $names[0];

        // Primero un CSV (sin límite de tamaño ni de texto); si cabe bien en Excel, se pasa a .xlsx.
        $csv = "$work/$table.csv";
        $out = fopen($csv, 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $names, ',', '"', '');
        $count = 0;
        $longest = 0;
        $offset = 0;
        $chunk = 2000;
        do {
            $rows = DB::select("SELECT $select FROM ".self::ident($table).' ORDER BY '.self::ident($order)." LIMIT $chunk OFFSET $offset");
            foreach ($rows as $row) {
                $line = [];
                foreach ($names as $name) {
                    $value = self::plain($row->$name, $types[$name]);
                    $longest = max($longest, mb_strlen($value));
                    $line[] = $value;
                }
                fputcsv($out, $line, ',', '"', '');
                $count++;
            }
            $offset += $chunk;
        } while (count($rows) === $chunk);
        fclose($out);

        if ($count === 0) {
            @unlink($csv);

            return [0, '—'];
        }

        if ($count * count($names) <= self::XLSX_MAX_CELLS && $longest <= self::XLSX_MAX_TEXT) {
            $data = [];
            $in = fopen($csv, 'r');
            fgets($in); // BOM + cabecera
            while (($line = fgetcsv($in, null, ',', '"', '')) !== false) {
                $data[] = $line;
            }
            fclose($in);
            @unlink($csv);
            $numeric = array_values(array_filter($names, fn ($n) => in_array($types[$n], ['integer', 'bigint', 'smallint', 'numeric', 'real', 'double precision'], true)));
            self::writeXlsx("$work/$table.xlsx", $table, $names, $data, $numeric);
            self::put($zip, "$work/$table.xlsx", "datos/$table.xlsx");

            return [$count, 'Excel'];
        }

        self::put($zip, $csv, "datos/$table.csv");

        return [$count, 'CSV'];
    }

    /** Valor como texto: fechas tal cual, JSON y listas en JSON, binarios por su tamaño. */
    private static function plain(mixed $value, string $type): string
    {
        if ($value === null) {
            return '';
        }
        if ($type === 'bytea') {
            return "(archivo binario: {$value} bytes)";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    /** Hojas que no son tablas con aislamiento: la empresa y sus usuarios (sin contraseñas). */
    private static function extraSheets(): array
    {
        $tenantId = (string) DB::selectOne("SELECT current_setting('app.tenant_id', true) AS id")->id;
        $tenant = DB::table('tenants')->where('id', $tenantId)
            ->first(['id', 'code', 'name', 'legal_name', 'status', 'timezone', 'locale', 'currency', 'login_slug', 'created_at']);

        $users = DB::table('tenant_users')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email', 'tenant_users.status', 'users.mfa_enabled', 'users.last_login_at', 'tenant_users.created_at']);
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->get(['user_roles.user_id', 'roles.name'])->groupBy('user_id');

        return [
            'empresa' => [
                ['id', 'código', 'nombre', 'razón social', 'estado', 'zona horaria', 'idioma', 'moneda', 'enlace de ingreso', 'creada'],
                $tenant ? [array_map(fn ($v) => (string) ($v ?? ''), array_values((array) $tenant))] : [],
            ],
            'usuarios' => [
                ['id', 'nombre', 'correo', 'estado', 'verificación en dos pasos', 'último ingreso', 'alta en la empresa', 'roles'],
                $users->map(fn ($u) => [
                    $u->id, $u->name, $u->email, $u->status, $u->mfa_enabled ? 'sí' : 'no',
                    (string) ($u->last_login_at ?? ''), (string) $u->created_at,
                    $roles->get($u->id, collect())->pluck('name')->implode(', '),
                ])->all(),
            ],
        ];
    }

    /** @return array{0: int, 1: int} archivos copiados y archivos que no se pudieron leer */
    private static function addFiles(ZipArchive $zip, string $work): array
    {
        $copied = 0;
        $missing = 0;

        $logo = DB::table('company_branding')->value(DB::raw("encode(logo, 'base64')"));
        if ($logo) {
            self::putString($zip, 'archivos/marca/logo.png', base64_decode($logo));
            $copied++;
        }

        $disk = Storage::disk(DocumentStore::DISK);
        $dir = "$work/archivos";
        @mkdir($dir, 0700, true);
        foreach (DB::table('file_objects')->orderBy('created_at')->cursor() as $file) {
            try {
                $stream = $disk->readStream($file->object_key);
                if (! $stream) {
                    $missing++;

                    continue;
                }
                $name = $file->id.'_'.self::safeName((string) ($file->original_name ?: basename($file->object_key)));
                $tmp = "$dir/$name";
                $target = fopen($tmp, 'w');
                stream_copy_to_stream($stream, $target);
                fclose($target);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                self::put($zip, $tmp, "archivos/adjuntos/$name");
                $copied++;
            } catch (Throwable) {
                $missing++;
            }
        }

        return [$copied, $missing];
    }

    private static function writeXlsx(string $path, string $title, array $headers, array $rows, array $numeric): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(Str::limit(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title), 31, ''));
        $numericIdx = array_flip(array_map(fn ($n) => array_search($n, $headers, true), $numeric));

        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        foreach ($rows as $r => $row) {
            foreach ($row as $i => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                if (isset($numericIdx[$i]) && is_numeric($value)) {
                    $sheet->setCellValueExplicit([$i + 1, $r + 2], $value + 0, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit([$i + 1, $r + 2], (string) $value, DataType::TYPE_STRING);
                }
            }
        }
        self::styleHeader($sheet, count($headers), count($rows), $headers, $rows);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private static function writeIndex(string $path, array $index, array $about): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Contenido');
        $headers = ['Tabla', 'Filas', 'Formato', 'Archivo'];
        $rows = array_map(fn ($r) => [$r[0], (string) $r[1], $r[2], $r[1] > 0 ? 'datos/'.$r[0].($r[2] === 'CSV' ? '.csv' : '.xlsx') : 'sin datos'], $index);
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
        }
        foreach ($rows as $r => $row) {
            foreach ($row as $i => $v) {
                $i === 1 ? $sheet->setCellValueExplicit([2, $r + 2], (int) $v, DataType::TYPE_NUMERIC)
                    : $sheet->setCellValueExplicit([$i + 1, $r + 2], $v, DataType::TYPE_STRING);
            }
        }
        self::styleHeader($sheet, 4, count($rows), $headers, $rows);

        $info = $book->createSheet();
        $info->setTitle('Acerca de la copia');
        foreach ($about as $r => [$k, $v]) {
            $info->setCellValueExplicit([1, $r + 1], $k, DataType::TYPE_STRING);
            $info->setCellValueExplicit([2, $r + 1], $v, DataType::TYPE_STRING);
        }
        $info->getStyle('A1:A'.count($about))->getFont()->setBold(true);
        $info->getColumnDimension('A')->setWidth(34);
        $info->getColumnDimension('B')->setWidth(48);
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private static function styleHeader(Worksheet $sheet, int $cols, int $rows, array $headers, array $data): void
    {
        $last = Coordinate::stringFromColumnIndex(max(1, $cols));
        $style = $sheet->getStyle("A1:{$last}1");
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1B8FC9');
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$last}".max(1, $rows + 1));
        foreach ($headers as $i => $header) {
            $width = mb_strlen((string) $header);
            foreach (array_slice($data, 0, 200) as $row) {
                $width = max($width, mb_strlen((string) ($row[$i] ?? '')));
            }
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth(min(max($width + 2, 10), 50));
        }
    }

    /** Agrega un archivo al ZIP y anota su huella en el manifiesto. */
    private static function put(ZipArchive $zip, string $file, string $name): void
    {
        $zip->addFile($file, $name);
        self::$manifest[] = ['archivo' => $name, 'bytes' => filesize($file) ?: 0, 'sha256' => hash_file('sha256', $file) ?: ''];
    }

    private static function putString(ZipArchive $zip, string $name, string $content): void
    {
        $zip->addFromString($name, $content);
        self::$manifest[] = ['archivo' => $name, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
    }

    private static function readme(string $tenant, string $generated, int $missing): string
    {
        $lines = [
            "Copia completa de los datos de {$tenant}",
            "Generada: {$generated}",
            '',
            'Contenido:',
            '- indice.xlsx: lista de tablas, cuántas filas tiene cada una y en qué archivo están.',
            '- datos/: un archivo por tabla. Se abren con Excel. Las tablas muy grandes o con textos',
            '  muy largos van en CSV (UTF-8) para no recortar ningún dato.',
            '- archivos/: los archivos subidos al sistema y el logo de la empresa.',
            '- manifiesto.json: cada archivo con su tamaño y su huella SHA-256. Si una huella no coincide,',
            '  ese archivo se modificó después de generarse la copia.',
            '',
            'La huella del ZIP completo se ve en el historial de copias del sistema. Para comprobarla:',
            '  Windows: certutil -hashfile archivo.zip SHA256    Mac o Linux: shasum -a 256 archivo.zip',
            '',
            'No incluye contraseñas, códigos de invitación ni los secretos del Credential Vault.',
            'Guarda este archivo en un lugar seguro: contiene todos los datos de tu empresa.',
        ];
        if ($missing > 0) {
            $lines[] = '';
            $lines[] = "Atención: {$missing} archivo(s) adjunto(s) no se pudieron leer del almacenamiento y no están en la copia.";
        }

        return implode("\r\n", $lines)."\r\n";
    }

    private static function notifyRequester(object $claimed, string $event, string $title, string $body): void
    {
        if (! $claimed->requested_by) {
            return;
        }
        $inApp = DB::table('notification_preferences')->where('user_id', $claimed->requested_by)->value('in_app');
        if ($inApp === false) {
            return;
        }
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $claimed->tenant_id,
            'user_id' => $claimed->requested_by,
            'channel' => 'IN_APP',
            'event' => $event,
            'subject' => $title,
            'body' => $body,
            'link' => '/settings?tab=backup',
            'status' => 'SENT',
            'sent_at' => now(),
            'metadata' => json_encode(['email' => false]),
            'created_at' => now(),
        ]);
    }

    private static function safeName(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii($name)) ?? 'archivo';

        return Str::limit(trim($clean, '_') ?: 'archivo', 120, '');
    }

    private static function ident(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
