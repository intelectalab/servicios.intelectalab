<?php

namespace App\Console\Commands;

use App\Modules\Documents\Antivirus\AntivirusScanner;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\FileObject;
use App\Modules\Documents\Support\DocumentStore;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Vuelve a analizar archivos ya guardados con el motor antivirus que esté conectado ahora. Es el
 * paso 5 de `docs/propuesta-antivirus.md`: los archivos que entraron con el motor simulado nunca
 * se revisaron de verdad, así que al instalar ClamAV hay que pasarlos por él.
 *
 *   php artisan documents:rescan                 solo los analizados por SIMULATED
 *   php artisan documents:rescan --engine=all    todos
 *   php artisan documents:rescan --tenant=EMP-1  una sola empresa
 *
 * Un archivo que ahora da amenaza deja su documento en cuarentena y fuera del portal. Uno que no
 * se pudo analizar se deja como estaba: no se toca nada hasta que el motor responda.
 */
class RescanDocuments extends Command
{
    protected $signature = 'documents:rescan {--engine=SIMULATED : Motor con el que se analizaron (o "all")} {--tenant= : Código de una empresa} {--limit=0 : Tope de archivos}';

    protected $description = 'Vuelve a analizar con el antivirus actual los archivos ya guardados (por defecto, los que quedaron marcados como SIMULATED)';

    public function handle(): int
    {
        $scanner = app(AntivirusScanner::class);
        $engine = (string) $this->option('engine');
        $limit = (int) $this->option('limit');

        $tenants = DB::table('tenants')
            ->when($this->option('tenant'), fn ($q) => $q->where('code', $this->option('tenant')))
            ->orderBy('created_at')->get(['id', 'code']);
        if ($tenants->isEmpty()) {
            $this->error('No hay empresas que coincidan.');

            return self::FAILURE;
        }

        $disk = Storage::disk(DocumentStore::DISK);
        $totals = ['limpios' => 0, 'amenazas' => 0, 'sin_analizar' => 0];

        foreach ($tenants as $tenant) {
            // Los archivos están bajo RLS: hay que entrar al contexto de la empresa.
            DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);

            $files = FileObject::query()->where('tenant_id', $tenant->id)
                ->when($engine !== 'all', fn ($q) => $q->where('antivirus_engine', $engine))
                ->when($limit > 0, fn ($q) => $q->limit($limit))
                ->orderBy('created_at')->get();
            if ($files->isEmpty()) {
                continue;
            }

            $perTenant = ['limpios' => 0, 'amenazas' => 0, 'sin_analizar' => 0];

            foreach ($files as $file) {
                $temporary = tempnam(sys_get_temp_dir(), 'rescan_');
                if ($temporary === false) {
                    $this->error('No se pudo crear un archivo temporal; se detiene aquí.');

                    return self::FAILURE;
                }

                try {
                    $stream = $disk->readStream($file->object_key);
                    if (! is_resource($stream)) {
                        $this->warn("{$tenant->code}: {$file->object_key} no está en el almacén; se omite.");
                        $perTenant['sin_analizar']++;

                        continue;
                    }
                    $local = fopen($temporary, 'wb');
                    stream_copy_to_stream($stream, $local);
                    fclose($local);
                    fclose($stream);

                    $scan = $scanner->scan($temporary);
                } finally {
                    @unlink($temporary);
                }

                // Sin análisis no se cambia nada: el archivo queda como estaba para el próximo intento.
                if ($scan->failed()) {
                    $perTenant['sin_analizar']++;

                    continue;
                }

                DB::transaction(function () use ($file, $scan, $tenant) {
                    $file->update([
                        'antivirus_status' => $scan->status,
                        'antivirus_engine' => $scan->engine,
                        'scanned_at' => now(),
                    ]);

                    if (! $scan->infected()) {
                        return;
                    }

                    // Amenaza encontrada ahora: sus documentos salen del portal y quedan en cuarentena.
                    $documentIds = DB::table('document_versions')->where('file_object_id', $file->id)->pluck('document_id')->unique();
                    foreach ($documentIds as $documentId) {
                        $document = Document::query()->where('tenant_id', $tenant->id)->find($documentId);
                        if (! $document || $document->status === 'QUARANTINED') {
                            continue;
                        }
                        $document->update(['status' => 'QUARANTINED', 'visibility' => 'INTERNAL']);
                        AuditLogger::log(
                            tenantId: $tenant->id,
                            userId: null,
                            action: 'document.quarantine',
                            entityType: 'Document',
                            entityId: $document->id,
                            metadata: ['note' => 'Cuarentena al volver a analizar con '.$scan->engine.': '.$scan->threat],
                        );
                    }
                });

                $perTenant[$scan->infected() ? 'amenazas' : 'limpios']++;
            }

            foreach ($perTenant as $key => $value) {
                $totals[$key] += $value;
            }
            $this->line("{$tenant->code}: {$perTenant['limpios']} limpios · {$perTenant['amenazas']} amenazas · {$perTenant['sin_analizar']} sin analizar");
        }

        $this->info("Total: {$totals['limpios']} limpios · {$totals['amenazas']} amenazas · {$totals['sin_analizar']} sin analizar");

        return $totals['sin_analizar'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
