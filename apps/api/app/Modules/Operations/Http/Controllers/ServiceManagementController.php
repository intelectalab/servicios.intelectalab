<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Support\DocumentStore;
use App\Modules\Operations\Models\Project;
use App\Modules\Operations\Support\ServiceManagement;
use App\Modules\Operations\Support\Technicians;
use App\Modules\Purchasing\Support\Purchasing;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\MessageCenter;
use App\Services\Notifier;
use App\Services\SequentialNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestión de servicios dentro del proyecto: fases e hitos, equipo interno, especialistas
 * externos, bitácora técnica, solicitudes de cambio e informes al cliente. Todas las rutas
 * cuelgan de /projects/{project}: el control de ediciones simultáneas es el del proyecto y cada
 * respuesta devuelve la ficha completa. Las reglas compartidas están en ServiceManagement.
 */
class ServiceManagementController extends Controller
{
    /** Nombre del proveedor de una fila de `suppliers`. */
    private const SUPPLIER = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name))
        FROM parties pa LEFT JOIN organizations o ON o.party_id = pa.id LEFT JOIN persons p ON p.party_id = pa.id
        WHERE pa.id = suppliers.party_id)";

    public function __construct(private ProjectController $projects) {}

    // ------------------------------------------------------------------ Listas del formulario

    /** Proveedores que pueden ser especialistas y personas que pueden entrar al equipo. */
    public function options(string $project, Request $request)
    {
        $project = $this->projects->find($project);
        $tenantId = $request->attributes->get('tenant_id');

        return response()->json([
            'suppliers' => DB::table('suppliers')->where('status', 'ACTIVE')
                ->orderByRaw(self::SUPPLIER.' NULLS LAST')
                ->limit(500)->get(['suppliers.id', DB::raw(self::SUPPLIER.' as name')])
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'people' => Technicians::list($tenantId, 'projects.view'),
            'currency' => ServiceManagement::currency($project),
        ]);
    }

    /** Órdenes de compra que pueden pagar a un especialista: del mismo proveedor y moneda, aprobadas y sin otro proyecto. */
    public function purchaseOrders(string $project, string $assignment, Request $request)
    {
        $project = $this->projects->find($project);
        $assignment = $this->assignment($project, $assignment);

        return response()->json(['data' => $this->payableOrders($project, $assignment)->get()
            ->map(fn ($po) => [
                'id' => $po->id, 'number' => $po->order_number, 'status' => $po->status, 'subtotal' => (float) $po->subtotal,
                'currency' => $po->currency, 'created_at' => $po->created_at,
            ])->values()]);
    }

    // ------------------------------------------------------------------ Fases

    public function storePhase(string $project, Request $request)
    {
        $project = $this->open($project, 'agregar fases a');
        $data = $this->phaseData($request);

        $this->write($request, $project, function () use ($request, $project, $data) {
            $id = (string) Str::uuid();
            DB::table('project_phases')->insert([
                ...$data, 'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'position' => (int) DB::table('project_phases')->where('project_id', $project->id)->max('position') + 1,
                'created_by' => $request->user()->id,
            ]);

            return ['project.phase.create', ['phase_id' => $id, 'note' => $data['name']]];
        });

        return $this->detail($project, $request, 201);
    }

    public function updatePhase(string $project, string $phase, Request $request)
    {
        $project = $this->open($project, 'cambiar las fases de');
        $phase = $this->phase($project, $phase);
        $data = $this->phaseData($request);

        $this->write($request, $project, function () use ($phase, $data) {
            DB::table('project_phases')->where('id', $phase->id)->update($data);

            return ['project.phase.update', ['phase_id' => $phase->id, 'note' => $data['name']]];
        });

        return $this->detail($project, $request);
    }

    // ------------------------------------------------------------------ Hitos

    public function storeMilestone(string $project, Request $request)
    {
        $project = $this->open($project, 'agregar hitos a');
        $data = $this->milestoneData($request, $project);

        $this->write($request, $project, function () use ($request, $project, $data) {
            $id = (string) Str::uuid();
            DB::table('project_milestones')->insert([
                ...$data, 'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'status' => 'PENDING',
                'position' => (int) DB::table('project_milestones')->where('project_id', $project->id)->max('position') + 1,
                'created_by' => $request->user()->id,
            ]);

            return ['project.milestone.create', ['milestone_id' => $id, 'note' => $data['name']]];
        });

        return $this->detail($project, $request, 201);
    }

    /** Datos del hito: mientras no espera al cliente ni está cerrado. */
    public function updateMilestone(string $project, string $milestone, Request $request)
    {
        $project = $this->open($project, 'cambiar los hitos de');
        $milestone = $this->milestone($project, $milestone);
        $this->assertMilestone($milestone, ['PENDING', 'IN_PROGRESS', 'REJECTED'], 'editar');
        $data = $this->milestoneData($request, $project);

        $this->write($request, $project, function () use ($milestone, $data) {
            DB::table('project_milestones')->where('id', $milestone->id)->update($data);

            return ['project.milestone.update', ['milestone_id' => $milestone->id, 'note' => $data['name']]];
        });

        return $this->detail($project, $request);
    }

    public function startMilestone(string $project, string $milestone, Request $request)
    {
        $project = $this->running($project);
        $milestone = $this->milestone($project, $milestone);
        $this->assertMilestone($milestone, ['PENDING'], 'iniciar');

        return $this->moveMilestone($request, $project, $milestone, 'IN_PROGRESS', 'project.milestone.start');
    }

    /** RN-OPS-11: un hito con aprobación del cliente se envía a su portal; no se completa aquí. */
    public function submitMilestone(string $project, string $milestone, Request $request)
    {
        $project = $this->running($project);
        $milestone = $this->milestone($project, $milestone);
        $this->assertMilestone($milestone, ['IN_PROGRESS', 'REJECTED'], 'enviar al cliente');
        if (! $milestone->client_approval_required) {
            throw ValidationException::withMessages(['status' => ['Este hito no necesita la aprobación del cliente: complétalo directamente.']]);
        }

        $response = $this->moveMilestone($request, $project, $milestone, 'AWAITING_CLIENT', 'project.milestone.submit', [
            'submitted_at' => now(), 'decided_at' => null, 'decided_by_portal_user_id' => null,
        ]);
        MessageCenter::customer($project->tenant_id, 'customer.milestone_awaiting', $project->customer_id, [
            'proyecto' => "{$project->code} · {$project->name}", 'hito' => $milestone->name,
        ], "/portal/projects/{$project->id}");
        \App\Modules\Portal\Support\PortalPush::notify(
            (string) $project->tenant_id, $project->customer_id, 'milestones', 'Hito por aprobar',
            "{$project->name}: {$milestone->name}", "/portal/projects/{$project->id}", 'milestone-'.$milestone->id,
        );

        return $response;
    }

    /** Sin aprobación del cliente, lo completa el responsable. Con monto a facturar deja su evento. */
    public function completeMilestone(string $project, string $milestone, Request $request)
    {
        $project = $this->running($project);
        $milestone = $this->milestone($project, $milestone);
        $this->assertMilestone($milestone, ['IN_PROGRESS'], 'completar');
        if ($milestone->client_approval_required) {
            throw ValidationException::withMessages(['status' => ['Este hito lo aprueba el cliente desde su portal: envíaselo para su aprobación.']]);
        }

        return $this->moveMilestone($request, $project, $milestone, 'COMPLETED', 'project.milestone.complete', [
            'completed_on' => LocalTime::today()->toDateString(), 'completed_by' => $request->user()->id,
        ], bill: true);
    }

    public function cancelMilestone(string $project, string $milestone, Request $request)
    {
        $project = $this->open($project, 'cambiar los hitos de');
        $milestone = $this->milestone($project, $milestone);
        $this->assertMilestone($milestone, ['PENDING', 'IN_PROGRESS', 'REJECTED'], 'cancelar');
        $reason = $this->reason($request);

        return $this->moveMilestone($request, $project, $milestone, 'CANCELLED', 'project.milestone.cancel', ['cancel_reason' => $reason], note: $reason);
    }

    // ------------------------------------------------------------------ Equipo interno

    public function saveMember(string $project, Request $request)
    {
        $project = $this->open($project, 'cambiar el equipo de');
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'role' => ['nullable', 'string', 'max:100'],
            'hours_allocated' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ], ['user_id.required' => 'Elige a la persona.']);
        if (! Technicians::includes($project->tenant_id, $data['user_id'], 'projects.view')) {
            throw ValidationException::withMessages(['user_id' => ['La persona indicada no puede ver proyectos en esta empresa.']]);
        }
        $fields = ['role' => trim((string) ($data['role'] ?? '')) ?: null, 'hours_allocated' => $data['hours_allocated'] ?? null];

        $this->write($request, $project, function () use ($request, $project, $data, $fields) {
            $existing = DB::table('project_members')->where('project_id', $project->id)->where('user_id', $data['user_id'])->first();
            $name = DB::table('users')->where('id', $data['user_id'])->value('name');
            if ($existing) {
                DB::table('project_members')->where('id', $existing->id)->update($fields);

                return ['project.member.update', ['user_id' => $data['user_id'], 'note' => $name]];
            }
            DB::table('project_members')->insert([
                ...$fields, 'id' => (string) Str::uuid(), 'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'user_id' => $data['user_id'], 'created_by' => $request->user()->id,
            ]);

            return ['project.member.add', ['user_id' => $data['user_id'], 'note' => $name]];
        });

        return $this->detail($project, $request);
    }

    public function removeMember(string $project, string $member, Request $request)
    {
        $project = $this->open($project, 'cambiar el equipo de');
        abort_unless(Str::isUuid($member), 404);
        $row = DB::table('project_members')->where('project_id', $project->id)->where('id', $member)->first();
        abort_unless($row, 404);

        $this->write($request, $project, function () use ($row) {
            DB::table('project_members')->where('id', $row->id)->delete();

            return ['project.member.remove', ['user_id' => $row->user_id, 'note' => DB::table('users')->where('id', $row->user_id)->value('name')]];
        });

        return $this->detail($project, $request);
    }

    // ------------------------------------------------------------------ Especialistas externos

    public function storeAssignment(string $project, Request $request)
    {
        $project = $this->open($project, 'agregar especialistas a');
        $data = $this->assignmentData($request, $project);

        $this->write($request, $project, function () use ($request, $project, $data) {
            $id = (string) Str::uuid();
            DB::table('project_external_assignments')->insert([
                ...$data, 'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'currency' => ServiceManagement::currency($project), 'status' => 'PROPOSED', 'created_by' => $request->user()->id,
            ]);

            return ['project.external.create', ['assignment_id' => $id, 'note' => $this->supplierName($data['supplier_id'])]];
        });

        return $this->detail($project, $request, 201);
    }

    /** Solo la propuesta se edita; activa, el especialista, la tarifa y la orden ya no cambian. */
    public function updateAssignment(string $project, string $assignment, Request $request)
    {
        $project = $this->open($project, 'cambiar los especialistas de');
        $assignment = $this->assignment($project, $assignment);
        $this->assertAssignment($assignment, ['PROPOSED'], 'editar');
        $data = $this->assignmentData($request, $project);

        $this->write($request, $project, function () use ($assignment, $data) {
            DB::table('project_external_assignments')->where('id', $assignment->id)->update($data);

            return ['project.external.update', ['assignment_id' => $assignment->id, 'note' => $this->supplierName($data['supplier_id'])]];
        });

        return $this->detail($project, $request);
    }

    /** RN-OPS-12: activar exige una orden de compra aprobada del mismo proveedor y moneda. */
    public function activateAssignment(string $project, string $assignment, Request $request)
    {
        $project = $this->open($project, 'activar especialistas en');
        $assignment = $this->assignment($project, $assignment);
        $this->assertAssignment($assignment, ['PROPOSED'], 'activar');
        $orderId = $request->validate(
            ['purchase_order_id' => ['required', 'uuid']],
            ['purchase_order_id.required' => 'Elige la orden de compra aprobada que paga al especialista.'],
        )['purchase_order_id'];
        $order = $this->payableOrders($project, $assignment)->where('purchase_orders.id', $orderId)->lockForUpdate()->first();
        if (! $order) {
            throw ValidationException::withMessages(['purchase_order_id' => [
                'La orden de compra debe estar aprobada, ser del mismo proveedor y moneda, y no pagar a otro especialista ni a otro proyecto.',
            ]]);
        }

        $this->write($request, $project, function () use ($request, $project, $assignment, $order) {
            DB::table('purchase_orders')->where('id', $order->id)->whereNull('project_id')->update(['project_id' => $project->id]);
            DB::table('project_external_assignments')->where('id', $assignment->id)->update([
                'status' => 'ACTIVE', 'purchase_order_id' => $order->id, 'activated_by' => $request->user()->id, 'activated_at' => now(),
            ]);

            return ['project.external.activate', ['assignment_id' => $assignment->id, 'item_to' => 'ACTIVE',
                'note' => $this->supplierName($assignment->supplier_id)." · {$order->order_number}"]];
        });
        ServiceManagement::checkAlerts($project->id);

        return $this->detail($project, $request);
    }

    public function completeAssignment(string $project, string $assignment, Request $request)
    {
        $project = $this->find($project);
        $assignment = $this->assignment($project, $assignment);
        $this->assertAssignment($assignment, ['ACTIVE'], 'completar');
        $hours = $request->validate(['hours_actual' => ['nullable', 'numeric', 'min:0', 'max:99999']])['hours_actual'] ?? null;

        $this->write($request, $project, function () use ($assignment, $hours) {
            DB::table('project_external_assignments')->where('id', $assignment->id)->update([
                'status' => 'COMPLETED', 'completed_at' => now(), ...($hours !== null ? ['hours_actual' => $hours] : []),
            ]);

            return ['project.external.complete', ['assignment_id' => $assignment->id, 'item_to' => 'COMPLETED', 'note' => $this->supplierName($assignment->supplier_id)]];
        });

        return $this->detail($project, $request);
    }

    public function cancelAssignment(string $project, string $assignment, Request $request)
    {
        $project = $this->find($project);
        $assignment = $this->assignment($project, $assignment);
        $this->assertAssignment($assignment, ['PROPOSED', 'ACTIVE'], 'cancelar');
        $reason = $this->reason($request);

        $this->write($request, $project, function () use ($assignment, $reason) {
            DB::table('project_external_assignments')->where('id', $assignment->id)->update(['status' => 'CANCELLED', 'cancel_reason' => $reason]);
            // La orden de compra deja de contarse para el proyecto si solo pagaba a este especialista.
            if ($assignment->purchase_order_id) {
                DB::table('purchase_orders')->where('id', $assignment->purchase_order_id)->where('project_id', $assignment->project_id)->update(['project_id' => null]);
            }

            return ['project.external.cancel', ['assignment_id' => $assignment->id, 'item_to' => 'CANCELLED',
                'note' => $this->supplierName($assignment->supplier_id).": {$reason}"]];
        });
        ServiceManagement::checkAlerts($project->id);

        return $this->detail($project, $request);
    }

    // ------------------------------------------------------------------ Bitácora técnica

    /** Solo alta: un registro de la bitácora no se edita ni se borra (también lo garantiza la base). */
    public function storeLog(string $project, Request $request)
    {
        $project = $this->open($project, 'registrar en la bitácora de');
        if (! CheckPermission::granted($request, 'projects.manage') && ! CheckPermission::granted($request, 'tasks.manage')) {
            return response()->json(['message' => 'No tienes el permiso requerido: tasks.manage', 'code' => 'PERMISSION_DENIED'], 403);
        }
        $data = $request->validate([
            'log_date' => ['required', 'date', 'before_or_equal:'.LocalTime::today()->toDateString()],
            'category' => ['required', Rule::in(array_keys(ServiceManagement::LOG_CATEGORIES))],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'root_cause' => ['nullable', 'string', 'max:5000'],
            'solution' => ['nullable', 'string', 'max:5000'],
            'minutes' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'budget_impact' => ['nullable', 'numeric', 'min:-9999999', 'max:9999999'],
            'schedule_impact_days' => ['nullable', 'integer', 'min:-3650', 'max:3650'],
            'milestone_id' => ['nullable', 'uuid'],
            'supplier_id' => ['nullable', 'uuid'],
        ], [
            'log_date.required' => 'Indica la fecha.', 'log_date.before_or_equal' => 'La fecha no puede ser futura.',
            'category.required' => 'Elige la categoría.', 'title.required' => 'El título es obligatorio.',
            'description.required' => 'Describe lo que se hizo.',
        ]);
        if (! empty($data['milestone_id']) && ! DB::table('project_milestones')->where('project_id', $project->id)->where('id', $data['milestone_id'])->exists()) {
            throw ValidationException::withMessages(['milestone_id' => ['El hito no es de este proyecto.']]);
        }
        // El especialista, si se indica, debe estar asignado a este proyecto.
        if (! empty($data['supplier_id']) && ! DB::table('project_external_assignments')->where('project_id', $project->id)
            ->where('supplier_id', $data['supplier_id'])->where('status', '<>', 'CANCELLED')->exists()) {
            throw ValidationException::withMessages(['supplier_id' => ['El especialista no está asignado a este proyecto.']]);
        }

        $this->write($request, $project, function () use ($request, $project, $data) {
            $id = (string) Str::uuid();
            DB::table('project_technical_logs')->insert([
                'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'author_user_id' => $request->user()->id,
                'milestone_id' => $data['milestone_id'] ?? null, 'supplier_id' => $data['supplier_id'] ?? null,
                'log_date' => $data['log_date'], 'category' => $data['category'], 'title' => trim($data['title']),
                'description' => trim($data['description']), 'root_cause' => trim((string) ($data['root_cause'] ?? '')) ?: null,
                'solution' => trim((string) ($data['solution'] ?? '')) ?: null, 'minutes' => $data['minutes'] ?? null,
                'budget_impact' => $data['budget_impact'] ?? null, 'schedule_impact_days' => $data['schedule_impact_days'] ?? null,
            ]);

            return ['project.log.create', ['log_id' => $id, 'note' => ServiceManagement::LOG_CATEGORIES[$data['category']].': '.trim($data['title'])]];
        });

        return $this->detail($project, $request, 201);
    }

    // ------------------------------------------------------------------ Solicitudes de cambio

    public function storeChange(string $project, Request $request)
    {
        $project = $this->open($project, 'registrar cambios en');
        $data = $this->changeData($request);

        $this->write($request, $project, function () use ($request, $project, $data) {
            $id = (string) Str::uuid();
            $code = SequentialNumberGenerator::next($project->tenant_id, 'project_change_requests', 'code', 'SC');
            DB::table('project_change_requests')->insert([
                ...$data, 'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'code' => $code,
                'currency' => ServiceManagement::currency($project), 'status' => 'DRAFT', 'created_by' => $request->user()->id,
            ]);

            return ['project.change.create', ['change_id' => $id, 'note' => "{$code} · {$data['title']}"]];
        });

        return $this->detail($project, $request, 201);
    }

    public function updateChange(string $project, string $change, Request $request)
    {
        $project = $this->open($project, 'registrar cambios en');
        $change = $this->change($project, $change);
        $this->assertChange($change, ['DRAFT'], 'editar');
        $data = $this->changeData($request);

        $this->write($request, $project, function () use ($change, $data) {
            DB::table('project_change_requests')->where('id', $change->id)->update($data);

            return ['project.change.update', ['change_id' => $change->id, 'note' => "{$change->code} · {$data['title']}"]];
        });

        return $this->detail($project, $request);
    }

    public function submitChange(string $project, string $change, Request $request)
    {
        $project = $this->open($project, 'registrar cambios en');
        $change = $this->change($project, $change);
        $this->assertChange($change, ['DRAFT'], 'enviar a evaluación');

        $response = $this->moveChange($request, $project, $change, 'SUBMITTED', 'project.change.submit', ['submitted_at' => now()]);
        Notifier::send('project.change_submitted', 'Solicitud de cambio por evaluar',
            "{$project->code} · {$change->code} · {$change->title}", "/projects/{$project->id}",
            array_diff(Notifier::withPermission('projects.approve', $project), [$change->created_by]));

        return $response;
    }

    /** RN-OPS-13: la aprueba alguien distinto de quien la creó (también lo exige la base). */
    public function approveChange(string $project, string $change, Request $request)
    {
        $project = $this->open($project, 'aprobar cambios en');
        $change = $this->change($project, $change);
        $this->assertChange($change, ['SUBMITTED'], 'aprobar');
        if ($change->created_by === $request->user()->id) {
            throw ValidationException::withMessages(['status' => ['No puedes aprobar una solicitud de cambio que tú registraste: la aprueba otra persona.']]);
        }
        $note = trim((string) $request->input('note', '')) ?: null;

        return $this->moveChange($request, $project, $change, 'APPROVED', 'project.change.approve', [
            'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $note,
        ], $note);
    }

    public function rejectChange(string $project, string $change, Request $request)
    {
        $project = $this->find($project);
        $change = $this->change($project, $change);
        $this->assertChange($change, ['SUBMITTED'], 'rechazar');
        $reason = $this->reason($request);

        return $this->moveChange($request, $project, $change, 'REJECTED', 'project.change.reject', [
            'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $reason,
        ], $reason);
    }

    /** Aplicarla suma sus horas al presupuesto de horas y su monto al ingreso del proyecto, una sola vez. */
    public function applyChange(string $project, string $change, Request $request)
    {
        $project = $this->open($project, 'aplicar cambios en');
        $change = $this->change($project, $change);
        $this->assertChange($change, ['APPROVED'], 'aplicar');

        $response = $this->moveChange($request, $project, $change, 'APPLIED', 'project.change.apply', [
            'applied_by' => $request->user()->id, 'applied_at' => now(),
        ], 'Presupuesto: +'.$this->number((float) $change->impact_hours).' h, +'.Notifier::money((float) $change->impact_amount, $change->currency), function () use ($project, $change) {
            DB::table('projects')->where('id', $project->id)->update([
                'budget_hours' => DB::raw('budget_hours + '.(float) $change->impact_hours),
                'budget_revenue' => DB::raw('budget_revenue + '.(float) $change->impact_amount),
            ]);
        });
        ServiceManagement::checkAlerts($project->id);

        return $response;
    }

    /** Adenda o sustento de la solicitud: un archivo con versiones (DocumentStore). */
    public function attachChangeDocument(string $project, string $change, Request $request)
    {
        $project = $this->find($project);
        $change = $this->change($project, $change);
        $this->assertChange($change, ['DRAFT', 'SUBMITTED', 'APPROVED'], 'adjuntar la adenda de');
        $data = $request->validate(['sha256' => ['nullable', 'regex:/^[0-9a-fA-F]{64}$/'], 'file' => DocumentStore::fileRules()], DocumentStore::fileMessages());

        $existing = $change->document_id ? Document::find($change->document_id) : null;
        $version = DocumentStore::store($project->tenant_id, $request->user()->id, $request->file('file'),
            ['title' => "Adenda {$change->code} · {$project->code}", 'category' => 'Proyecto', 'visibility' => 'INTERNAL'], $existing, $data['sha256'] ?? null);

        $this->write($request, $project, function () use ($project, $change, $version) {
            DocumentStore::link($version->document, 'Project', $project->id);
            DB::table('project_change_requests')->where('id', $change->id)->update(['document_id' => $version->document_id]);

            return ['project.change.attach', ['change_id' => $change->id, 'note' => "{$change->code}: {$version->fileObject->original_name} (v{$version->version})"]];
        });

        return $this->detail($project, $request, 201);
    }

    // ------------------------------------------------------------------ Informes al cliente

    public function storeReport(string $project, Request $request)
    {
        $project = $this->find($project);
        $data = $this->reportData($request);
        $detail = $this->projects->detail($project, $request);

        $this->write($request, $project, function () use ($request, $project, $data, $detail) {
            $id = (string) Str::uuid();
            $code = SequentialNumberGenerator::next($project->tenant_id, 'project_reports', 'code', 'INF');
            DB::table('project_reports')->insert([
                ...$data, 'id' => $id, 'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'code' => $code, 'status' => 'DRAFT',
                'snapshot' => json_encode(ServiceManagement::snapshot($project, $data['period_start'], $data['period_end'], $detail['metrics'])),
                'created_by' => $request->user()->id,
            ]);

            return ['project.report.create', ['report_id' => $id, 'note' => "{$code} · ".$this->period($data['period_start'], $data['period_end'])]];
        });

        return $this->detail($project, $request, 201);
    }

    /** Editar el borrador vuelve a tomar la foto del periodo. */
    public function updateReport(string $project, string $report, Request $request)
    {
        $project = $this->find($project);
        $report = $this->report($project, $report);
        $this->assertReportDraft($report);
        $data = $this->reportData($request);
        $detail = $this->projects->detail($project, $request);

        $this->write($request, $project, function () use ($project, $report, $data, $detail) {
            DB::table('project_reports')->where('id', $report->id)->update([
                ...$data, 'snapshot' => json_encode(ServiceManagement::snapshot($project, $data['period_start'], $data['period_end'], $detail['metrics'])),
            ]);

            return ['project.report.update', ['report_id' => $report->id, 'note' => $report->code]];
        });

        return $this->detail($project, $request);
    }

    /**
     * Envía el informe: el PDF (lo arma la pantalla con la marca de la empresa) queda como
     * documento del proyecto visible en el portal y el cliente recibe el aviso por correo.
     * Enviado, el informe ya no cambia.
     */
    public function sendReport(string $project, string $report, Request $request)
    {
        $project = $this->find($project);
        $report = $this->report($project, $report);
        $this->assertReportDraft($report);
        $data = $request->validate(['sha256' => ['nullable', 'regex:/^[0-9a-fA-F]{64}$/'], 'file' => DocumentStore::fileRules()], DocumentStore::fileMessages());
        if (strtolower($request->file('file')->getClientOriginalExtension()) !== 'pdf') {
            throw ValidationException::withMessages(['file' => ['El informe se envía en PDF.']]);
        }

        $version = DocumentStore::store($project->tenant_id, $request->user()->id, $request->file('file'),
            ['title' => "Informe {$report->code} · {$project->code}", 'category' => 'Proyecto', 'visibility' => 'PORTAL'], null, $data['sha256'] ?? null);
        $recipients = DB::table('portal_users')->join('users', 'users.id', '=', 'portal_users.user_id')
            ->where('portal_users.customer_id', $project->customer_id)->where('portal_users.status', 'ACTIVE')->pluck('users.email')->implode(', ');

        $this->write($request, $project, function () use ($request, $project, $report, $version, $recipients) {
            DocumentStore::link($version->document, 'Project', $project->id);
            DB::table('project_reports')->where('id', $report->id)->update([
                'status' => 'SENT', 'document_id' => $version->document_id, 'sent_at' => now(), 'sent_by' => $request->user()->id,
                'sent_to' => $recipients ?: null,
            ]);

            return ['project.report.send', ['report_id' => $report->id, 'document_id' => $version->document_id, 'note' => $report->code]];
        });
        MessageCenter::customer($project->tenant_id, 'customer.project_report', $project->customer_id, [
            'proyecto' => "{$project->code} · {$project->name}", 'periodo' => $this->period($report->period_start, $report->period_end),
        ], "/portal/projects/{$project->id}");

        return $this->detail($project, $request);
    }

    /** Enlace temporal al PDF de un informe enviado o a la adenda de una solicitud. */
    public function documentUrl(string $project, string $document, Request $request)
    {
        $project = $this->find($project);
        abort_unless(Str::isUuid($document), 404);
        $belongs = DB::table('project_reports')->where('project_id', $project->id)->where('document_id', $document)->exists()
            || DB::table('project_change_requests')->where('project_id', $project->id)->where('document_id', $document)->exists();
        $model = $belongs ? Document::find($document) : null;
        $url = $model ? DocumentStore::downloadUrl($model) : null;
        abort_unless($url, 404);

        AuditLogger::log(tenantId: $project->tenant_id, userId: $request->user()->id, action: 'project.document.download',
            entityType: 'Project', entityId: $project->id, metadata: ['document_id' => $document, 'note' => $model->title]);

        return response()->json(['url' => $url, 'expires_in_minutes' => 5]);
    }

    // ------------------------------------------------------------------ Apoyo

    private function find(string $project): Project
    {
        return $this->projects->find($project);
    }

    private function open(string $project, string $verb): Project
    {
        $project = $this->find($project);
        if (! in_array($project->status, Project::OPEN, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$verb} un proyecto ".mb_strtolower(Project::STATES[$project->status] ?? $project->status).'.'],
            ]);
        }

        return $project;
    }

    /** Los hitos avanzan con el proyecto en ejecución, como las tareas. */
    private function running(string $project): Project
    {
        $project = $this->find($project);
        if ($project->status !== 'IN_PROGRESS') {
            throw ValidationException::withMessages(['status' => ['Los hitos avanzan con el proyecto en ejecución.']]);
        }

        return $project;
    }

    private function detail(Project $project, Request $request, int $status = 200)
    {
        return response()->json($this->projects->detail($project->refresh(), $request), $status);
    }

    /** Escribe y deja el movimiento en el historial del proyecto, en la misma transacción. */
    private function write(Request $request, Project $project, callable $change): void
    {
        DB::transaction(function () use ($request, $project, $change) {
            [$action, $metadata] = $change();
            AuditLogger::log(
                tenantId: $project->tenant_id, userId: $request->user()->id, action: $action,
                entityType: 'Project', entityId: $project->id, metadata: array_filter($metadata, fn ($v) => $v !== null),
            );
        });
    }

    private function reason(Request $request): string
    {
        return trim($request->validate(
            ['reason' => ['required', 'string', 'max:1000']],
            ['reason.required' => 'Debes indicar un motivo.'],
        )['reason']);
    }

    private function phase(Project $project, string $phase): object
    {
        abort_unless(Str::isUuid($phase), 404);

        return DB::table('project_phases')->where('project_id', $project->id)->where('id', $phase)->first() ?? abort(404);
    }

    private function milestone(Project $project, string $milestone): object
    {
        abort_unless(Str::isUuid($milestone), 404);

        return DB::table('project_milestones')->where('project_id', $project->id)->where('id', $milestone)->lockForUpdate()->first() ?? abort(404);
    }

    private function assignment(Project $project, string $assignment): object
    {
        abort_unless(Str::isUuid($assignment), 404);

        return DB::table('project_external_assignments')->where('project_id', $project->id)->where('id', $assignment)->lockForUpdate()->first() ?? abort(404);
    }

    private function change(Project $project, string $change): object
    {
        abort_unless(Str::isUuid($change), 404);

        return DB::table('project_change_requests')->where('project_id', $project->id)->where('id', $change)->lockForUpdate()->first() ?? abort(404);
    }

    private function report(Project $project, string $report): object
    {
        abort_unless(Str::isUuid($report), 404);

        return DB::table('project_reports')->where('project_id', $project->id)->where('id', $report)->lockForUpdate()->first() ?? abort(404);
    }

    private function assertMilestone(object $milestone, array $from, string $verb): void
    {
        if (! in_array($milestone->status, $from, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$verb} un hito ".mb_strtolower(ServiceManagement::MILESTONE_STATES[$milestone->status]).'.'],
            ]);
        }
    }

    private function assertAssignment(object $assignment, array $from, string $verb): void
    {
        if (! in_array($assignment->status, $from, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$verb} una asignación ".mb_strtolower(ServiceManagement::ASSIGNMENT_STATES[$assignment->status]).'.'],
            ]);
        }
    }

    private function assertChange(object $change, array $from, string $verb): void
    {
        if (! in_array($change->status, $from, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$verb} una solicitud ".mb_strtolower(ServiceManagement::CHANGE_STATES[$change->status]).'.'],
            ]);
        }
    }

    private function assertReportDraft(object $report): void
    {
        if ($report->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => ['Un informe enviado ya no cambia.']]);
        }
    }

    private function moveMilestone(Request $request, Project $project, object $milestone, string $to, string $action, array $extra = [], ?string $note = null, bool $bill = false)
    {
        $this->write($request, $project, function () use ($request, $project, $milestone, $to, $action, $extra, $note, $bill) {
            DB::table('project_milestones')->where('id', $milestone->id)->update(['status' => $to, ...$extra]);
            $event = $bill ? ServiceManagement::billMilestone($milestone, $project, $request->user()->id) : null;
            if ($event) {
                DB::table('project_milestones')->where('id', $milestone->id)->update(['billable_event_id' => $event]);
            }

            return [$action, ['milestone_id' => $milestone->id, 'item_from' => $milestone->status, 'item_to' => $to,
                'note' => $milestone->name.($note ? ": {$note}" : '').($event ? ' · evento por facturar' : '')]];
        });

        return $this->detail($project, $request);
    }

    private function moveChange(Request $request, Project $project, object $change, string $to, string $action, array $extra = [], ?string $note = null, ?callable $also = null)
    {
        $this->write($request, $project, function () use ($change, $to, $action, $extra, $note, $also) {
            DB::table('project_change_requests')->where('id', $change->id)->update(['status' => $to, ...$extra]);
            if ($also) {
                $also();
            }

            return [$action, ['change_id' => $change->id, 'item_from' => $change->status, 'item_to' => $to, 'note' => "{$change->code}".($note ? ": {$note}" : '')]];
        });

        return $this->detail($project, $request);
    }

    private function payableOrders(Project $project, object $assignment)
    {
        return DB::table('purchase_orders')
            ->where('supplier_id', $assignment->supplier_id)
            ->where('currency', $assignment->currency)
            ->whereIn('status', ServiceManagement::PAYABLE_PO_STATES)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $project->id))
            ->whereNotIn('id', fn ($q) => $q->select('purchase_order_id')->from('project_external_assignments')
                ->whereNotNull('purchase_order_id')->where('status', '<>', 'CANCELLED')->where('id', '<>', $assignment->id))
            ->orderByDesc('created_at');
    }

    private function phaseData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ], ['name.required' => 'El nombre es obligatorio.', 'ends_on.after_or_equal' => 'El fin no puede ser anterior al inicio.']);

        return ['name' => trim($data['name']), 'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null];
    }

    private function milestoneData(Request $request, Project $project): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'phase_id' => ['nullable', 'uuid'],
            'due_date' => ['nullable', 'date'],
            'hours_estimated' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'client_approval_required' => ['boolean'],
            'billing_amount' => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
        ], ['name.required' => 'El nombre es obligatorio.', 'billing_amount.gt' => 'El monto a facturar debe ser mayor que cero.']);
        if (! empty($data['phase_id']) && ! DB::table('project_phases')->where('project_id', $project->id)->where('id', $data['phase_id'])->exists()) {
            throw ValidationException::withMessages(['phase_id' => ['La fase no es de este proyecto.']]);
        }

        return [
            'name' => trim($data['name']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'phase_id' => $data['phase_id'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'hours_estimated' => $data['hours_estimated'] ?? null,
            'client_approval_required' => (bool) ($data['client_approval_required'] ?? false),
            'billing_amount' => isset($data['billing_amount']) ? round((float) $data['billing_amount'], 2) : null,
        ];
    }

    private function assignmentData(Request $request, Project $project): array
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'uuid'],
            'phase_id' => ['nullable', 'uuid'],
            'scope' => ['required', 'string', 'max:5000'],
            'rate_type' => ['required', 'in:HOURLY,FIXED'],
            'rate_amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'hours_estimated' => ['nullable', 'required_if:rate_type,HOURLY', 'numeric', 'gt:0', 'max:99999'],
        ], [
            'supplier_id.required' => 'Elige el proveedor especialista.', 'scope.required' => 'Describe el alcance del trabajo.',
            'rate_amount.required' => 'Indica la tarifa.', 'rate_amount.gt' => 'La tarifa debe ser mayor que cero.',
            'hours_estimated.required_if' => 'Con tarifa por hora, indica las horas estimadas.', 'hours_estimated.gt' => 'Las horas estimadas deben ser mayores que cero.',
        ]);
        if (! DB::table('suppliers')->where('id', $data['supplier_id'])->where('status', 'ACTIVE')->exists()) {
            throw ValidationException::withMessages(['supplier_id' => ['El proveedor no existe o no está activo.']]);
        }
        if (! empty($data['phase_id']) && ! DB::table('project_phases')->where('project_id', $project->id)->where('id', $data['phase_id'])->exists()) {
            throw ValidationException::withMessages(['phase_id' => ['La fase no es de este proyecto.']]);
        }

        return [
            'supplier_id' => $data['supplier_id'], 'phase_id' => $data['phase_id'] ?? null, 'scope' => trim($data['scope']),
            'rate_type' => $data['rate_type'], 'rate_amount' => round((float) $data['rate_amount'], 2),
            'hours_estimated' => $data['rate_type'] === 'HOURLY' ? $data['hours_estimated'] : ($data['hours_estimated'] ?? null),
        ];
    }

    private function changeData(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'origin' => ['required', 'in:CLIENT,INTERNAL'],
            'requested_by_name' => ['nullable', 'string', 'max:150'],
            'impact_hours' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'impact_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], ['title.required' => 'El título es obligatorio.', 'description.required' => 'Describe el cambio.']);

        return [
            'title' => trim($data['title']), 'description' => trim($data['description']), 'origin' => $data['origin'],
            'requested_by_name' => trim((string) ($data['requested_by_name'] ?? '')) ?: null,
            'impact_hours' => round((float) ($data['impact_hours'] ?? 0), 2), 'impact_amount' => round((float) ($data['impact_amount'] ?? 0), 2),
        ];
    }

    private function reportData(Request $request): array
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'summary' => ['required', 'string', 'max:10000'],
        ], [
            'period_start.required' => 'Indica el inicio del periodo.', 'period_end.required' => 'Indica el fin del periodo.',
            'period_end.after_or_equal' => 'El fin no puede ser anterior al inicio.', 'summary.required' => 'Escribe el resumen para el cliente.',
        ]);

        return ['period_start' => $data['period_start'], 'period_end' => $data['period_end'], 'summary' => trim($data['summary'])];
    }

    private function supplierName(string $supplierId): ?string
    {
        return DB::table('suppliers')->where('id', $supplierId)->value(DB::raw(self::SUPPLIER));
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }

    private function period(string $from, string $to): string
    {
        return date('d/m/Y', strtotime($from)).' al '.date('d/m/Y', strtotime($to));
    }
}
