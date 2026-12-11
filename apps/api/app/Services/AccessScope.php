<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de los permisos: qué registros alcanza un rol, además de qué puede hacer.
 *
 *   OWN     lo propio: lo que la persona creó (o tomó, en las solicitudes)
 *   TEAM    lo propio y lo de su equipo
 *   BRANCH  lo propio y lo de sus sedes (la principal y las adicionales)
 *   TENANT  toda la empresa
 *
 * Se guarda por rol y recurso en `role_scopes` y lo aplican solos los modelos que usan
 * `ScopedByAccess`: listados, fichas, conteos y relaciones. Un registro fuera de alcance
 * "no existe" (404), igual que uno de otra empresa.
 *
 * Un contrato o una orden también es "propio" de quien hizo la cotización de origen: quien
 * vendió sigue viendo en qué terminó su venta aunque otra persona haya generado el documento.
 */
class AccessScope
{
    /** Recurso (prefijo de sus permisos) => nombre visible. */
    public const RESOURCES = [
        'quotations' => 'Cotizaciones',
        'contracts' => 'Contratos',
        'orders' => 'Órdenes',
        'portal' => 'Solicitudes del portal',
        'leads' => 'Leads',
        'opportunities' => 'Oportunidades',
        'activities' => 'Actividades',
        'contracted_services' => 'Servicios contratados',
        'work_orders' => 'Órdenes de trabajo',
        'projects' => 'Proyectos',
        'time_entries' => 'Horas',
        'cost_entries' => 'Costos',
        'agenda' => 'Agenda',
        'billing' => 'Facturación',
        'receivables' => 'Cuentas por cobrar',
        'payments' => 'Cobros',
        'recurring' => 'Servicios recurrentes',
        'purchases' => 'Órdenes de compra',
        'payables' => 'Cuentas por pagar',
        'budgets' => 'Centros de costo y presupuestos',
        'tickets' => 'Tickets',
        'warranty' => 'Garantías',
        'documents' => 'Documentos',
        'imports' => 'Importaciones',
        'employees' => 'Trabajadores',
        'leaves' => 'Ausencias',
        'hour_banks' => 'Bolsas de horas',
        'assets' => 'Activos fijos',
        'inventory' => 'Inventario',
    ];

    /** De menor a mayor alcance. */
    public const SCOPES = ['OWN', 'TEAM', 'BRANCH', 'TENANT'];

    /** Un rol sin alcance definido alcanza solo lo propio. */
    public const DEFAULT = 'OWN';

    private const ATTRIBUTE = 'access_scope';

    /**
     * Alcance de la persona de la petición sobre un recurso. null = no se restringe: no hay
     * una petición de empresa en curso (consola, tareas) o es el portal del cliente, que ya
     * filtra por su propio cliente.
     */
    public static function current(string $resource): ?string
    {
        $context = self::context();

        return $context ? ($context['scopes'][$resource] ?? self::DEFAULT) : null;
    }

    /** Alcance por recurso de la persona de la petición, para que la web lo muestre. */
    public static function all(): array
    {
        return self::context()['scopes'] ?? [];
    }

    /** Sede de la persona de la petición: la que reciben los documentos que crea. */
    public static function branchId(): ?string
    {
        return self::context()['branch_id'] ?? null;
    }

    /** Restringe la consulta a lo que la persona alcanza de ese recurso. */
    public static function apply(Builder $query, string $resource): void
    {
        $context = self::context();
        if ($context) {
            self::restrict($query, $resource, $context);
        }
    }

    /**
     * Lo mismo, con el alcance de otra persona de la empresa: para decidir a quién le llega un
     * aviso sobre un registro (solo a quien lo vería en su pantalla).
     */
    public static function applyFor(Builder $query, string $resource, string $tenantId, string $userId): void
    {
        self::restrict($query, $resource, self::resolve($tenantId, $userId));
    }

    /**
     * Restringe una consulta por una columna de persona, con el alcance que quien pide tiene
     * sobre otro recurso.
     *
     * Es para los listados que agrupan por persona en lugar de por registro: el reporte de
     * utilización lista personas pero muestra sus horas, así que tiene que dejar ver a las
     * mismas personas que el listado de horas, y no a todas las de la empresa.
     *
     * No toca nada con alcance TENANT ni fuera de una petición de empresa (consola, tareas).
     *
     * @param  string  $resource  recurso cuyo alcance manda (p. ej. `time_entries`)
     * @param  string  $column  columna con el id de la persona (p. ej. `employees.user_id`)
     * @param  string|null  $branchColumn  columna de sede, para el alcance por sede
     */
    public static function applyByUserColumn(Builder $query, string $resource, string $column, ?string $branchColumn = null): void
    {
        $context = self::context();
        if (! $context) {
            return;
        }
        $scope = $context['scopes'][$resource] ?? self::DEFAULT;
        if ($scope === 'TENANT') {
            return;
        }
        $owners = $scope === 'TEAM' ? $context['team_user_ids'] : [$context['user_id']];

        $query->where(function (Builder $visible) use ($owners, $column, $branchColumn, $scope, $context) {
            $visible->whereIn($column, $owners);
            // Una persona sin sede no es de ninguna: no se abre a todas las sedes.
            if ($scope === 'BRANCH' && $branchColumn && $context['branch_ids']) {
                $visible->orWhereIn($branchColumn, $context['branch_ids']);
            }
        });
    }

    private static function restrict(Builder $query, string $resource, array $context): void
    {
        $scope = $context['scopes'][$resource] ?? self::DEFAULT;
        if ($scope === 'TENANT') {
            return;
        }

        $table = $query->getModel()->getTable();
        $owners = $scope === 'TEAM' ? $context['team_user_ids'] : [$context['user_id']];

        $query->where(function (Builder $visible) use ($resource, $table, $owners, $scope, $context) {
            self::owned($visible, $resource, $table, $owners);

            // Un documento sin sede no es de ninguna: no se abre a todas las sedes.
            if ($scope === 'BRANCH' && $context['branch_ids']) {
                $visible->orWhereIn("{$table}.branch_id", $context['branch_ids']);
            }

            // La mesa de ayuda: el equipo ve los tickets de su equipo y la bandeja que nadie tomó.
            if ($resource === 'tickets' && $scope === 'TEAM') {
                $visible->orWhere(fn (Builder $pool) => $pool->whereNull("{$table}.assigned_user_id")->whereNull("{$table}.team_id"));
                if ($context['team_id']) {
                    $visible->orWhere("{$table}.team_id", $context['team_id']);
                }
            }
        });
    }

    /** Lo "propio" de cada recurso para un conjunto de personas. */
    private static function owned(Builder $query, string $resource, string $table, array $owners): void
    {
        $fromQuotation = fn ($sub) => $sub->select('id')->from('quotations')->whereIn('created_by', $owners);

        match ($resource) {
            'quotations' => $query->whereIn("{$table}.created_by", $owners),
            'contracts' => $query->whereIn("{$table}.created_by", $owners)
                ->orWhereIn("{$table}.quotation_id", $fromQuotation),
            'orders' => $query->whereIn("{$table}.created_by", $owners)
                ->orWhereIn("{$table}.quotation_id", $fromQuotation)
                ->orWhereIn("{$table}.contract_id", fn ($sub) => $sub->select('id')->from('contracts')->whereIn('created_by', $owners)),
            // Una solicitud que nadie tomó todavía la ve quien pueda atenderla.
            'portal' => $query->whereNull("{$table}.taken_by")->orWhereIn("{$table}.taken_by", $owners),
            // En el CRM lo propio es lo que la persona lleva como responsable.
            'leads', 'opportunities' => $query->whereIn("{$table}.owner_user_id", $owners),
            // Una actividad es propia de quien la registró y de quien lleva el lead o la oportunidad a la que pertenece.
            'activities' => $query->whereIn("{$table}.owner_user_id", $owners)
                ->orWhereIn("{$table}.lead_id", fn ($sub) => $sub->select('id')->from('crm_leads')->whereIn('owner_user_id', $owners))
                ->orWhereIn("{$table}.opportunity_id", fn ($sub) => $sub->select('id')->from('crm_opportunities')->whereIn('owner_user_id', $owners)),
            // Un servicio contratado es propio de su responsable y de quien vendió su contrato.
            'contracted_services' => $query->whereIn("{$table}.owner_user_id", $owners)
                ->orWhereIn("{$table}.contract_id", fn ($sub) => $sub->select('id')->from('contracts')
                    ->where(fn ($own) => $own->whereIn('created_by', $owners)->orWhereIn('quotation_id', $fromQuotation))),
            // Una orden de trabajo es propia del técnico que la tiene asignada y de quien la creó.
            'work_orders' => $query->whereIn("{$table}.assigned_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un proyecto es propio de quien lo lleva, de quien lo creó, de quien tiene una tarea suya
            // asignada y de quien está en su equipo (RN-SEC-04).
            'projects' => $query->whereIn("{$table}.manager_user_id", $owners)->orWhereIn("{$table}.created_by", $owners)
                ->orWhereIn("{$table}.id", fn ($sub) => $sub->select('project_id')->from('tasks')->whereNotNull('project_id')->whereIn('assigned_user_id', $owners))
                ->orWhereIn("{$table}.id", fn ($sub) => $sub->select('project_id')->from('project_members')->whereIn('user_id', $owners)),
            // Las horas son de quien las trabajó; un costo, de quien lo registró.
            'time_entries' => $query->whereIn("{$table}.user_id", $owners),
            'cost_entries' => $query->whereIn("{$table}.created_by", $owners),
            // Un evento de agenda es propio de su responsable y de quien lo agendó.
            'agenda' => $query->whereIn("{$table}.assigned_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un evento facturable o un comprobante es propio de quien vendió lo que se factura y de quien lo preparó.
            'billing' => $query->whereIn("{$table}.owner_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Una cuenta por cobrar es propia de quien vendió lo facturado.
            'receivables' => $query->whereIn("{$table}.owner_user_id", $owners),
            // Un cobro, de quien lo registró.
            'payments' => $query->whereIn("{$table}.created_by", $owners),
            // Una instancia recurrente es propia de quien lleva su servicio contratado y de quien vendió su contrato.
            'recurring' => $query->whereIn("{$table}.owner_user_id", $owners)
                ->orWhereIn("{$table}.contracted_service_id", fn ($sub) => $sub->select('id')->from('contracted_services')
                    ->where(fn ($own) => $own->whereIn('owner_user_id', $owners)
                        ->orWhereIn('contract_id', fn ($contracts) => $contracts->select('id')->from('contracts')->whereIn('created_by', $owners)))),
            // Una orden de compra es propia de quien la pidió.
            'purchases' => $query->whereIn("{$table}.owner_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un comprobante de proveedor, su cuenta por pagar y un pago, de quien los registró.
            'payables' => $query->whereIn("{$table}.owner_user_id", $owners),
            // Un centro de costo (y su presupuesto) es de su responsable y de quien lo creó.
            'budgets' => $query->whereIn("{$table}.manager_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un ticket es propio de quien lo atiende, de quien lo registró y de quien vendió el contrato del cliente.
            'tickets' => $query->whereIn("{$table}.assigned_user_id", $owners)->orWhereIn("{$table}.created_by", $owners)
                ->orWhereIn("{$table}.contract_id", fn ($sub) => $sub->select('id')->from('contracts')
                    ->where(fn ($own) => $own->whereIn('created_by', $owners)->orWhereIn('quotation_id', $fromQuotation))),
            // Un reclamo de garantía, de quien lo registró y de quien atiende su ticket.
            'warranty' => $query->whereIn("{$table}.created_by", $owners)
                ->orWhereIn("{$table}.ticket_id", fn ($sub) => $sub->select('id')->from('support_tickets')->whereIn('assigned_user_id', $owners)),
            // Un documento, de quien lo subió.
            'documents' => $query->whereIn("{$table}.created_by", $owners),
            // Una importación es de quien la hizo.
            'imports' => $query->whereIn("{$table}.created_by", $owners),
            // El trabajador es "propio" de su usuario; una ausencia, de quien la tiene o la pidió.
            'employees' => $query->whereIn("{$table}.user_id", $owners),
            'leaves' => $query->whereIn("{$table}.user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Una bolsa es de quien vendió el contrato (o de quien la creó).
            'hour_banks' => $query->whereIn("{$table}.owner_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un activo fijo es propio de quien lo tiene a su cargo (custodio) y de quien lo registró.
            'assets' => $query->whereIn("{$table}.custodian_user_id", $owners)->orWhereIn("{$table}.created_by", $owners),
            // Un almacén es propio de quien lo custodia (el móvil del técnico) y de quien lo creó.
            'inventory' => $query->whereIn("{$table}.custodian_id", $owners)->orWhereIn("{$table}.created_by", $owners),
        };
    }

    /** @return array{user_id: string, branch_id: ?string, team_id: ?string, branch_ids: string[], team_user_ids: string[], scopes: array<string, string>}|null */
    private static function context(): ?array
    {
        $request = request();
        $tenantId = $request->attributes->get('tenant_id');
        $user = $request->user();

        if (! $tenantId || ! $user || $request->attributes->has('portal_customer_id')) {
            return null;
        }

        $cached = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($cached) && $cached['user_id'] === $user->id) {
            return $cached;
        }

        // El supervisor de la plataforma ve toda la empresa, como su administrador.
        $context = Supervision::active($request)
            ? ['user_id' => (string) $user->id, 'branch_id' => null, 'team_id' => null, 'branch_ids' => [], 'team_user_ids' => [(string) $user->id],
                'scopes' => array_fill_keys(array_keys(self::RESOURCES), 'TENANT')]
            : self::resolve((string) $tenantId, (string) $user->id);
        $request->attributes->set(self::ATTRIBUTE, $context);

        return $context;
    }

    private static function resolve(string $tenantId, string $userId): array
    {
        $roles = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.tenant_id', $tenantId)
            ->where('user_roles.user_id', $userId)
            ->get(['roles.id', 'roles.code', 'roles.is_system']);

        $member = DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $userId)->first(['team_id', 'default_branch_id']);
        $teamUserIds = $member?->team_id
            ? DB::table('tenant_users')->where('tenant_id', $tenantId)->where('team_id', $member->team_id)->pluck('user_id')->all()
            : [];

        // Las sedes adicionales amplían lo que se ve; lo que la persona crea nace en la principal.
        $extraBranchIds = DB::table('tenant_user_branches')->where('tenant_id', $tenantId)->where('user_id', $userId)->pluck('branch_id')->all();

        return [
            'user_id' => $userId,
            'branch_id' => $member?->default_branch_id,
            'team_id' => $member?->team_id,
            'branch_ids' => array_values(array_unique(array_filter([$member?->default_branch_id, ...$extraBranchIds]))),
            'team_user_ids' => array_values(array_unique([$userId, ...$teamUserIds])),
            'scopes' => self::scopesFor($roles),
        ];
    }

    /** El alcance más amplio entre los roles que dan permiso de ver cada recurso. */
    private static function scopesFor($roles): array
    {
        if ($roles->contains(fn ($role) => self::isAdmin($role))) {
            return array_fill_keys(array_keys(self::RESOURCES), 'TENANT');
        }

        $roleIds = $roles->pluck('id');
        $viewers = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('role_permissions.role_id', $roleIds)
            ->whereIn('permissions.code', array_map(fn (string $resource) => "{$resource}.view", array_keys(self::RESOURCES)))
            ->get(['role_permissions.role_id', 'permissions.code']);
        $defined = DB::table('role_scopes')->whereIn('role_id', $roleIds)->get(['role_id', 'resource', 'scope']);

        $scopes = [];
        foreach (array_keys(self::RESOURCES) as $resource) {
            $rank = 0;
            foreach ($viewers->where('code', "{$resource}.view") as $viewer) {
                $scope = $defined->first(fn ($row) => $row->role_id === $viewer->role_id && $row->resource === $resource)?->scope ?? self::DEFAULT;
                $rank = max($rank, (int) array_search($scope, self::SCOPES, true));
            }
            $scopes[$resource] = self::SCOPES[$rank];
        }

        return $scopes;
    }

    /** El rol Administrador siempre alcanza toda la empresa: no se recorta. */
    public static function isAdmin(object $role): bool
    {
        return (bool) $role->is_system || strtoupper((string) $role->code) === 'ADMIN';
    }

    /** Olvida lo resuelto en esta petición (tras cambiar el rol, el equipo o la sede de alguien). */
    public static function forget(?Request $request = null): void
    {
        ($request ?? request())->attributes->remove(self::ATTRIBUTE);
    }
}
