<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentVersion;
use App\Modules\Documents\Support\DocumentStore;
use App\Modules\Operations\Http\Controllers\ProjectController;
use App\Modules\Operations\Models\Project;
use App\Modules\Operations\Support\ServiceManagement;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Portal del cliente → Mis proyectos (P-POR-10): avance, hitos, horas consumidas frente a las
 * contratadas, entregables e informes. Nunca costos internos, notas internas ni la bitácora.
 * El Portal Admin aprueba u observa los hitos que piden su aprobación (RN-OPS-11).
 */
class PortalProjectController extends Controller
{
    /** El cliente ve sus proyectos desde que se planifican; ni borradores ni cancelados. */
    private const VISIBLE = ['PLANNED', 'IN_PROGRESS', 'ON_HOLD', 'COMPLETED'];

    public function index(Request $request)
    {
        $projects = $this->query($request)->orderByDesc('projects.created_at')->get();

        return response()->json(['data' => $projects->map(fn (Project $project) => $this->summary($project))->values()]);
    }

    public function show(string $project, Request $request)
    {
        return response()->json($this->detail($this->find($project, $request)));
    }

    /**
     * Guarda la foto del cliente como documento del proyecto (con antivirus y su huella), para que
     * el equipo la vea en sus Documentos. Antes solo se anotaba que se había adjuntado.
     */
    private function storeEvidence(Project $project, object $milestone, string $dataUrl, Request $request): DocumentVersion
    {
        [$head, $body] = explode(',', $dataUrl, 2);
        $extension = str_contains($head, 'png') ? 'png' : (str_contains($head, 'webp') ? 'webp' : 'jpg');
        $bytes = base64_decode($body, true);
        if ($bytes === false || @getimagesizefromstring($bytes) === false) {
            throw ValidationException::withMessages(['evidence_image' => ['La foto no se pudo leer: adjunta una imagen JPG o PNG.']]);
        }
        $path = tempnam(sys_get_temp_dir(), 'hito');
        file_put_contents($path, $bytes);
        try {
            $name = 'evidencia-hito-'.LocalTime::today()->format('Ymd').'.'.$extension;
            $version = DocumentStore::store($project->tenant_id, $request->user()->id, new UploadedFile($path, $name, null, null, true), [
                'title' => Str::limit("Evidencia del cliente · {$milestone->name}", 250, ''),
                'category' => 'Evidencia', 'visibility' => 'INTERNAL',
            ]);
        } finally {
            @unlink($path);
        }
        DocumentStore::link($version->document, 'Project', $project->id);

        return $version;
    }

    /** Aprobar u observar (con motivo) un hito que espera al cliente. */
    public function decide(string $milestone, Request $request)
    {
        abort_unless(Str::isUuid($milestone), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'note' => ['nullable', 'string', 'max:2000'],
            // Foto tomada en el celular: imagen JPEG/PNG/WebP en data URL, ya reducida por el portal (≈ 4 MB como tope).
            'evidence_image' => ['nullable', 'string', 'max:5600000', 'regex:/^data:image\/(jpeg|png|webp);base64,[A-Za-z0-9+\/=]+$/'],
        ], ['evidence_image.max' => 'La foto es demasiado grande.', 'evidence_image.regex' => 'La foto no se pudo leer: adjunta una imagen JPG o PNG.']);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $evidenceImage = ! empty($data['evidence_image']) && is_string($data['evidence_image']) ? $data['evidence_image'] : null;
        if ($data['decision'] === 'REJECTED' && ! $note && ! $evidenceImage) {
            throw ValidationException::withMessages(['note' => ['Cuéntanos qué hay que corregir.']]);
        }

        $portalUser = $request->attributes->get('portal_user');
        $approved = $data['decision'] === 'APPROVED';
        $finalNote = $note;
        if ($evidenceImage) {
            // Antes de guardar la foto: el hito tiene que ser de un proyecto que el cliente ve y esperar su decisión.
            $pending = DB::table('project_milestones')->where('id', $milestone)->first();
            $owner = $pending ? $this->find($pending->project_id, $request) : abort(404);
            if ($pending->status !== 'AWAITING_CLIENT') {
                throw ValidationException::withMessages(['status' => ['Este hito ya no espera tu decisión.']]);
            }
            $photo = $this->storeEvidence($owner, $pending, $evidenceImage, $request);
            $finalNote = trim(($note ? "{$note} " : '')."[Foto de evidencia: {$photo->document->title}]");
        }

        // Se bloquea el hito: dos decisiones a la vez no pasan las dos.
        $project = DB::transaction(function () use ($request, $milestone, $portalUser, $approved, $finalNote, $evidenceImage) {
            $row = DB::table('project_milestones')->where('id', $milestone)->lockForUpdate()->first();
            $project = $row ? $this->find($row->project_id, $request) : abort(404);
            if ($row->status !== 'AWAITING_CLIENT') {
                throw ValidationException::withMessages(['status' => ['Este hito ya no espera tu decisión.']]);
            }
            DB::table('project_milestones')->where('id', $row->id)->update([
                'status' => $approved ? 'COMPLETED' : 'REJECTED',
                'decided_by_portal_user_id' => $portalUser->id, 'decided_at' => now(), 'decision_note' => $finalNote,
                ...($approved ? ['completed_on' => LocalTime::today()->toDateString()] : []),
            ]);
            $event = $approved ? ServiceManagement::billMilestone($row, $project, $request->user()->id) : null;
            if ($event) {
                DB::table('project_milestones')->where('id', $row->id)->update(['billable_event_id' => $event]);
            }
            AuditLogger::log(
                tenantId: $project->tenant_id, userId: $request->user()->id,
                action: $approved ? 'project.milestone.approve' : 'project.milestone.reject',
                entityType: 'Project', entityId: $project->id,
                metadata: array_filter([
                    'milestone_id' => $row->id, 'item_from' => 'AWAITING_CLIENT', 'item_to' => $approved ? 'COMPLETED' : 'REJECTED', 'channel' => 'PORTAL',
                    'has_evidence' => (bool) $evidenceImage,
                    'note' => $row->name.': '.($finalNote ? "Desde el portal: {$finalNote}" : 'Desde el portal').($event ? ' · evento por facturar' : ''),
                ]),
            );
            Notifier::send('project.milestone_decided', $approved ? 'El cliente aprobó un hito' : 'El cliente observó un hito',
                "{$project->code} · {$row->name}".($finalNote ? ": {$finalNote}" : ''), "/projects/{$project->id}",
                [$project->manager_user_id, $row->created_by]);

            return $project;
        });

        return response()->json($this->detail($project));
    }

    /** Enlace temporal a un informe enviado o a un entregable aprobado del proyecto. */
    public function documentUrl(string $project, string $document, Request $request)
    {
        $project = $this->find($project, $request);
        abort_unless(Str::isUuid($document), 404);
        $visible = DB::table('project_reports')->where('project_id', $project->id)->where('status', 'SENT')->where('document_id', $document)->exists()
            || DB::table('deliverables')->where('project_id', $project->id)->whereIn('status', ['APPROVED', 'DELIVERED'])->where('document_id', $document)->exists();
        $model = $visible ? Document::query()->with('latestVersion.fileObject')->find($document) : null;
        $url = $model && $model->status === 'ACTIVE' ? DocumentStore::downloadUrl($model, 5) : null;
        abort_unless($url, 404);

        AuditLogger::log(tenantId: $model->tenant_id, userId: $request->user()->id, action: 'document.portal_download', entityType: 'Document',
            entityId: $model->id, metadata: ['version' => $model->latestVersion->version, 'title' => $model->title]);

        return response()->json(['url' => $url, 'expires_at' => now()->addMinutes(5)->toIso8601String(), 'name' => $model->latestVersion->fileObject->original_name]);
    }

    // ------------------------------------------------------------------ Apoyo

    /** El cliente sale de la cuenta, nunca de lo que envía el navegador. */
    private function query(Request $request)
    {
        $query = Project::ignoringAccessScope()->select('projects.*')
            ->where('projects.tenant_id', $request->attributes->get('tenant_id'))
            ->where('projects.customer_id', $request->attributes->get('portal_customer_id'))
            ->whereIn('projects.status', self::VISIBLE);
        foreach (ProjectController::totals() as $alias => $sql) {
            $query->selectSub($sql, $alias);
        }

        return $query;
    }

    private function find(string $project, Request $request): Project
    {
        abort_unless(Str::isUuid($project), 404);

        return $this->query($request)->where('projects.id', $project)->firstOrFail();
    }

    private function summary(Project $project): array
    {
        $estimate = (float) $project->estimate_total;
        $tasks = (int) $project->tasks_total;
        $progress = $estimate > 0 ? (float) $project->estimate_done / $estimate : ($tasks > 0 ? (int) $project->tasks_done / $tasks : 0);
        $milestones = DB::table('project_milestones')->where('project_id', $project->id)->where('status', '<>', 'CANCELLED')
            ->selectRaw("count(*) AS total, count(*) FILTER (WHERE status = 'COMPLETED') AS done, count(*) FILTER (WHERE status = 'AWAITING_CLIENT') AS awaiting")
            ->first();

        return [
            'id' => $project->id, 'code' => $project->code, 'name' => $project->name,
            'status' => $project->status, 'status_label' => Project::STATES[$project->status],
            'start_date' => $project->start_date?->toDateString(), 'end_date' => $project->end_date?->toDateString(),
            'progress' => (int) round($progress * 100),
            'hours' => round((float) $project->hours_approved, 1),
            'budget_hours' => (float) $project->budget_hours,
            'milestones' => ['total' => (int) $milestones->total, 'done' => (int) $milestones->done, 'awaiting' => (int) $milestones->awaiting],
        ];
    }

    private function detail(Project $project): array
    {
        $project = $this->query(request())->where('projects.id', $project->id)->firstOrFail();
        $milestones = ServiceManagement::milestones($project->id, true);

        return [
            ...$this->summary($project),
            'manager' => DB::table('users')->where('id', $project->manager_user_id)->value('name'),
            'currency' => ServiceManagement::currency($project),
            'phases' => ServiceManagement::phases($project->id, $milestones),
            'milestones' => $milestones,
            'deliverables' => DB::table('deliverables')->where('project_id', $project->id)->whereIn('status', ['APPROVED', 'DELIVERED'])
                ->orderBy('created_at')->get(['id', 'name', 'status', 'due_date', 'delivered_at', 'document_id'])
                ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'status' => $d->status, 'status_label' => $d->status === 'DELIVERED' ? 'Entregado' : 'Aprobado',
                    'due_date' => $d->due_date, 'delivered_at' => $d->delivered_at, 'document_id' => $d->document_id])->values(),
            'reports' => DB::table('project_reports')->where('project_id', $project->id)->where('status', 'SENT')
                ->orderByDesc('period_end')->get()->map(fn ($r) => ServiceManagement::reportRow($r, true))->values(),
        ];
    }
}
