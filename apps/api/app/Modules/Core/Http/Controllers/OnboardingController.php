<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Services\Models\Service;
use App\Modules\Services\Models\ServiceCategory;
use App\Modules\Services\Models\ServicePrice;
use App\Modules\Services\Models\ServiceRecurringConfig;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Asistente de puesta en marcha (/bienvenida) y plantillas de catálogo por rubro.
 * HU-P-SEC-11 / HU-ONB-TEMPLATES
 */
class OnboardingController extends Controller
{
    /** Catálogo maestro de plantillas por rubro sugeridas por el sistema. */
    public const INDUSTRY_TEMPLATES = [
        'mantenimiento' => [
            'id' => 'mantenimiento',
            'name' => 'Mantenimiento y soporte técnico',
            'icon' => 'Wrench',
            'description' => 'Servicios técnicos preventivos, correctivos, guardias operativas y calibraciones.',
            'category' => 'Mantenimiento y Soporte',
            'services' => [
                [
                    'code' => 'MAN-PREV',
                    'name' => 'Mantenimiento preventivo mensual',
                    'description' => 'Inspección periódica integral, limpieza de componentes y ajuste operativo.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 450.00,
                ],
                [
                    'code' => 'MAN-CORR',
                    'name' => 'Servicio de mantenimiento correctivo',
                    'description' => 'Diagnóstico, sustitución y reparación de fallas reportadas por el cliente.',
                    'unit' => 'visita',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 180.00,
                ],
                [
                    'code' => 'MAN-DIAG',
                    'name' => 'Diagnóstico y evaluación técnica inicial',
                    'description' => 'Evaluación in situ del estado de equipos y emisión de informe técnico.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 120.00,
                ],
                [
                    'code' => 'MAN-EMER',
                    'name' => 'Atención de emergencias 24/7',
                    'description' => 'Despliegue prioritario ante caída crítica de operaciones fuera de horario.',
                    'unit' => 'evento',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 350.00,
                ],
                [
                    'code' => 'MAN-CALI',
                    'name' => 'Calibración y puesta a punto de equipos',
                    'description' => 'Ajuste de parámetros y verificación de estándares de funcionamiento.',
                    'unit' => 'unidad',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 220.00,
                ],
            ],
        ],
        'desarrollo' => [
            'id' => 'desarrollo',
            'name' => 'Desarrollo de software y TI',
            'icon' => 'Code2',
            'description' => 'Ingeniería de software, consultoría cloud, soporte especializado y bolsas de horas.',
            'category' => 'Desarrollo y TI',
            'services' => [
                [
                    'code' => 'DEV-HORA',
                    'name' => 'Bolsa de horas de desarrollo / programación',
                    'description' => 'Horas de ingeniería de software para desarrollo de funcionalidades a medida.',
                    'unit' => 'hora',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 120.00,
                ],
                [
                    'code' => 'DEV-ARCH',
                    'name' => 'Consultoría de arquitectura cloud e infraestructura',
                    'description' => 'Diseño de arquitectura escalable, auditoría de seguridad y estimación de costos.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 1800.00,
                ],
                [
                    'code' => 'DEV-BOLSA',
                    'name' => 'Bolsa mensual de soporte y mantenimiento TI (20h)',
                    'description' => 'Paquete recurrente mensual con hasta 20 horas de atención y mejoras continuas.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 1900.00,
                ],
                [
                    'code' => 'DEV-QA',
                    'name' => 'Pruebas de calidad y aseguramiento (QA)',
                    'description' => 'Pruebas funcionales, automatización de tests y reporte de regresiones.',
                    'unit' => 'hora',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 85.00,
                ],
                [
                    'code' => 'DEV-DEVOPS',
                    'name' => 'Implementación de pipelines CI/CD y despliegue',
                    'description' => 'Configuración de integración continua, repositorios y automatización de despliegue.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 2400.00,
                ],
            ],
        ],
        'consultoria' => [
            'id' => 'consultoria',
            'name' => 'Consultoría y servicios profesionales',
            'icon' => 'Briefcase',
            'description' => 'Asesoría jurídica, contable, tributaria, auditoría operativa y capacitación.',
            'category' => 'Consultoría y Asesoría',
            'services' => [
                [
                    'code' => 'CON-DIAG',
                    'name' => 'Diagnóstico organizacional y auditoría de procesos',
                    'description' => 'Levantamiento de procesos internos, detección de cuellos de botella e informe.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 2500.00,
                ],
                [
                    'code' => 'CON-ASES',
                    'name' => 'Asesoría profesional continua (Iguala mensual)',
                    'description' => 'Acompañamiento especializado, absolución de consultas y soporte mensual.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 1200.00,
                ],
                [
                    'code' => 'CON-CAPA',
                    'name' => 'Taller de capacitación corporativa in-house (4h)',
                    'description' => 'Sesión presencial o remota con material formativo y evaluación de participantes.',
                    'unit' => 'taller',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 800.00,
                ],
                [
                    'code' => 'CON-IMPL',
                    'name' => 'Implementación de sistema de gestión de calidad',
                    'description' => 'Documentación, políticas internas y preparación para auditorías de certificación.',
                    'unit' => 'proyecto',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 6500.00,
                ],
                [
                    'code' => 'CON-HORA',
                    'name' => 'Hora de consultoría senior especializada',
                    'description' => 'Sesión de trabajo técnico o estratégico con consultor principal.',
                    'unit' => 'hora',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 250.00,
                ],
            ],
        ],
        'seguridad' => [
            'id' => 'seguridad',
            'name' => 'Seguridad física y electrónica',
            'icon' => 'ShieldCheck',
            'description' => 'CCTV, control de accesos, monitoreo 24/7 y auditoría de riesgos.',
            'category' => 'Seguridad Electrónica',
            'services' => [
                [
                    'code' => 'SEG-CCTV',
                    'name' => 'Instalación y configuración de kit CCTV (4 cámaras)',
                    'description' => 'Cableado estructurado, fijación, canalización y configuración de NVR/DVR.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 1450.00,
                ],
                [
                    'code' => 'SEG-MONI',
                    'name' => 'Servicio de monitoreo de alarmas y videovigilancia 24/7',
                    'description' => 'Central de monitoreo activo con respuesta inmediata ante incidentes.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 280.00,
                ],
                [
                    'code' => 'SEG-MANT',
                    'name' => 'Mantenimiento preventivo de sistemas de seguridad',
                    'description' => 'Limpieza de ópticas, pruebas de respaldo UPS y verificación de enlaces.',
                    'unit' => 'trimestre',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'QUARTERLY',
                    'price' => 380.00,
                ],
                [
                    'code' => 'SEG-ACCES',
                    'name' => 'Mantenimiento de control de acceso biométrico / RFID',
                    'description' => 'Revisión de cerraduras electromagnéticas, calibración de sensores y lectores.',
                    'unit' => 'visita',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 190.00,
                ],
                [
                    'code' => 'SEG-AUDIT',
                    'name' => 'Auditoría integral de vulnerabilidades e informe de riesgos',
                    'description' => 'Inspección de perímetros, accesos no autorizados y recomendaciones de seguridad.',
                    'unit' => 'servicio',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 1200.00,
                ],
            ],
        ],
        'limpieza' => [
            'id' => 'limpieza',
            'name' => 'Limpieza y servicios generales',
            'icon' => 'Sparkles',
            'description' => 'Limpieza integral de oficinas, sanitización ambiental, vidrios y jardinería.',
            'category' => 'Servicios Generales',
            'services' => [
                [
                    'code' => 'LIM-INTE',
                    'name' => 'Limpieza integral mensual de oficinas (hasta 150 m²)',
                    'description' => 'Servicio continuo con insumos incluidos, limpieza de superficies y desechos.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 1100.00,
                ],
                [
                    'code' => 'LIM-DESI',
                    'name' => 'Desinfección y sanitización ambiental profunda',
                    'description' => 'Nebulización en frío para eliminación de patógenos con certificado de servicio.',
                    'unit' => 'servicio',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 320.00,
                ],
                [
                    'code' => 'LIM-VIDR',
                    'name' => 'Limpieza especializada de vidrios y mamparas en altura',
                    'description' => 'Personal con EPP y certificación para trabajos en altura por m².',
                    'unit' => 'm2',
                    'billing_mode' => 'PER_EVENT',
                    'frequency' => null,
                    'price' => 15.00,
                ],
                [
                    'code' => 'LIM-POST',
                    'name' => 'Limpieza profunda de fin de obra / post-construcción',
                    'description' => 'Remoción de residuos de obra, restos de pintura y decapado de pisos.',
                    'unit' => 'm2',
                    'billing_mode' => 'ONE_TIME',
                    'frequency' => null,
                    'price' => 22.00,
                ],
                [
                    'code' => 'LIM-JARD',
                    'name' => 'Mantenimiento mensual de áreas verdes y jardines',
                    'description' => 'Poda, fertilización, riego y control de plagas en áreas exteriores.',
                    'unit' => 'mes',
                    'billing_mode' => 'RECURRING',
                    'frequency' => 'MONTHLY',
                    'price' => 650.00,
                ],
            ],
        ],
    ];

    /** Consulta el estado del asistente de puesta en marcha. */
    public function status(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        abort_unless($tenant, 404, 'Empresa no encontrada.');

        $company = DB::table('companies')->where('tenant_id', $tenantId)->orderBy('created_at')->first();
        $configuration = json_decode($tenant->configuration ?: '{}', true) ?: [];
        $onboarding = $configuration['onboarding'] ?? [];

        $branchesCount = DB::table('branches')->where('tenant_id', $tenantId)->count();
        $usersCount = DB::table('tenant_users')->where('tenant_id', $tenantId)->count();
        $servicesCount = DB::table('services')->where('tenant_id', $tenantId)->count();
        $bankAccountsCount = DB::table('financial_accounts')->where('tenant_id', $tenantId)->count();

        // Verificamos si ya tiene series de comprobantes configuradas
        $fiscalConfig = $configuration['fiscal'] ?? [];
        $hasSeries = ! empty($fiscalConfig['series']) || DB::table('fiscal_series')->where('tenant_id', $tenantId)->exists();

        return response()->json([
            'completed' => (bool) ($onboarding['completed'] ?? false),
            'current_step' => max(1, min(7, (int) ($onboarding['current_step'] ?? 1))),
            'completed_steps' => array_values(array_unique(array_map('intval', (array) ($onboarding['completed_steps'] ?? [])))),
            'industry' => $onboarding['industry'] ?? null,
            'completed_at' => $onboarding['completed_at'] ?? null,
            'dismissed' => (bool) ($onboarding['dismissed'] ?? false),
            'tenant_info' => [
                'name' => $tenant->name,
                'trade_name' => $company->trade_name ?? $tenant->name,
                'legal_name' => $company->legal_name ?? null,
                'ruc' => $company->tax_identifier ?? null,
                'currency' => $tenant->currency ?: 'PEN',
                'timezone' => $tenant->timezone ?: 'America/Lima',
            ],
            'stats' => [
                'branches_count' => $branchesCount,
                'users_count' => $usersCount,
                'services_count' => $servicesCount,
                'bank_accounts_count' => $bankAccountsCount,
                'has_series' => $hasSeries,
            ],
        ]);
    }

    /**
     * Cambia solo la clave «onboarding» de tenants.configuration, con la fila bloqueada: lo que
     * otras pantallas guardan en la misma columna (seguridad, mensajería…) no se pierde.
     */
    private static function saveOnboarding(string $tenantId, callable $change): array
    {
        return DB::transaction(function () use ($tenantId, $change) {
            $raw = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->value('configuration');
            $current = json_decode($raw ?: '{}', true) ?: [];
            $onboarding = $change((array) ($current['onboarding'] ?? []));
            DB::update(
                "UPDATE tenants SET configuration = jsonb_set(CASE WHEN jsonb_typeof(configuration) = 'object' THEN configuration ELSE '{}'::jsonb END, '{onboarding}', ?::jsonb, true), updated_at = now() WHERE id = ?",
                [json_encode($onboarding), $tenantId],
            );

            return $onboarding;
        });
    }

    /** Actualiza el avance del asistente de puesta en marcha. */
    public function updateProgress(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        abort_unless($tenant, 404, 'Empresa no encontrada.');

        $data = $request->validate([
            'current_step' => ['nullable', 'integer', 'min:1', 'max:7'],
            'completed_steps' => ['nullable', 'array'],
            'completed_steps.*' => ['integer', 'min:1', 'max:7'],
            'industry' => ['nullable', 'string', 'max:50'],
            'completed' => ['nullable', 'boolean'],
            'dismissed' => ['nullable', 'boolean'],
        ]);

        $onboarding = self::saveOnboarding($tenantId, function (array $onboarding) use ($data) {
            if (isset($data['current_step'])) {
                $onboarding['current_step'] = (int) $data['current_step'];
            }
            if (isset($data['completed_steps'])) {
                $existing = (array) ($onboarding['completed_steps'] ?? []);
                $merged = array_unique(array_merge($existing, $data['completed_steps']));
                $onboarding['completed_steps'] = array_values(array_map('intval', $merged));
            }
            if (isset($data['industry'])) {
                $onboarding['industry'] = $data['industry'];
            }
            if (isset($data['dismissed'])) {
                $onboarding['dismissed'] = (bool) $data['dismissed'];
            }
            if (! empty($data['completed'])) {
                $onboarding['completed'] = true;
                $onboarding['completed_at'] = now()->toIso8601String();
                $onboarding['completed_steps'] = array_values(array_unique(array_merge((array) ($onboarding['completed_steps'] ?? []), [1, 2, 3, 4, 5, 6, 7])));
            }

            return $onboarding;
        });

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $request->user()?->id,
            action: 'tenant.onboarding.progress',
            entityType: 'Tenant',
            entityId: $tenantId,
            beforeData: null,
            afterData: $onboarding,
            metadata: ['step' => $onboarding['current_step'] ?? 1, 'completed' => $onboarding['completed'] ?? false]
        );

        return $this->status($request);
    }

    /** Lista las plantillas de catálogo por rubro disponibles. */
    public function templates(Request $request)
    {
        return response()->json(array_values(self::INDUSTRY_TEMPLATES));
    }

    /** Importa los servicios de una plantilla al catálogo de la empresa. */
    public function applyTemplates(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $request->validate([
            'industry' => ['required', 'string', 'max:50'],
            'services' => ['required', 'array', 'min:1', 'max:100'],
            'services.*.code' => ['required', 'string', 'max:30'],
            'services.*.name' => ['required', 'string', 'max:255'],
            'services.*.category' => ['required', 'string', 'max:100'],
            'services.*.unit' => ['required', 'string', 'max:50'],
            'services.*.billing_mode' => ['required', 'in:ONE_TIME,RECURRING,PER_EVENT'],
            'services.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'services.*.description' => ['nullable', 'string', 'max:1000'],
            // Las frecuencias que acepta la base (service_recurring_configs).
            'services.*.frequency' => ['nullable', 'string', 'in:DAILY,WEEKLY,MONTHLY,QUARTERLY,YEARLY'],
        ]);

        $created = [];
        $skipped = [];

        DB::transaction(function () use ($tenantId, $data, &$created, &$skipped) {
            foreach ($data['services'] as $item) {
                // Categoría: si no existe para la empresa, se crea automáticamente
                $categoryName = trim($item['category']);
                $category = ServiceCategory::where('tenant_id', $tenantId)
                    ->whereRaw('lower(name) = ?', [mb_strtolower($categoryName)])
                    ->first()
                    ?? ServiceCategory::create([
                        'tenant_id' => $tenantId,
                        'name' => $categoryName,
                        'active' => true,
                    ]);

                // Aplicar la plantilla otra vez (recargar, volver al paso, reintento) no duplica el
                // catálogo: el servicio con ese código ya existe y se deja como está.
                $finalCode = strtoupper(trim($item['code']));
                if (Service::where('tenant_id', $tenantId)->where('code', $finalCode)->exists()) {
                    $skipped[] = $finalCode;

                    continue;
                }

                // Crear el servicio
                $service = Service::create([
                    'tenant_id' => $tenantId,
                    'category_id' => $category->id,
                    'code' => $finalCode,
                    'name' => trim($item['name']),
                    'description' => trim($item['description'] ?? '') ?: null,
                    'unit' => trim($item['unit']),
                    'billing_mode' => $item['billing_mode'],
                    'status' => 'ACTIVE',
                    'warranty_months' => 0,
                ]);

                // Crear el precio vigente del servicio
                ServicePrice::create([
                    'tenant_id' => $tenantId,
                    'service_id' => $service->id,
                    'currency' => 'PEN',
                    'amount' => (float) $item['price'],
                    'valid_from' => LocalTime::today()->toDateString(),
                    'active' => true,
                ]);

                // Si es recurrente, guardar configuración de frecuencia
                if ($item['billing_mode'] === 'RECURRING' && ! empty($item['frequency'])) {
                    ServiceRecurringConfig::create([
                        'tenant_id' => $tenantId,
                        'service_id' => $service->id,
                        'frequency' => $item['frequency'],
                        'active' => true,
                    ]);
                }

                $created[] = [
                    'id' => $service->id,
                    'code' => $service->code,
                    'name' => $service->name,
                    'category' => $category->name,
                    'price' => (float) $item['price'],
                ];
            }

            // Registrar avance en la configuración del tenant
            self::saveOnboarding($tenantId, function (array $onboarding) use ($data) {
                $onboarding['industry'] = $data['industry'];
                $steps = array_map('intval', (array) ($onboarding['completed_steps'] ?? []));
                $onboarding['completed_steps'] = array_values(array_unique([...$steps, 4]));

                return $onboarding;
            });
        });

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $request->user()?->id,
            action: 'service.templates_applied',
            entityType: 'Tenant',
            entityId: $tenantId,
            beforeData: null,
            afterData: ['industry' => $data['industry'], 'count' => count($created)],
            metadata: ['services' => array_column($created, 'code')]
        );

        return response()->json([
            'message' => $created ? 'Servicios importados con éxito.' : 'Esos servicios ya estaban en tu catálogo.',
            'imported_count' => count($created),
            'skipped' => $skipped,
            'services' => $created,
        ], 201);
    }
}
