<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\IntegrationController;
use Illuminate\Support\Facades\Route;
use App\Modules\Subscription\Http\Controllers\SaasPlanController;
use App\Modules\Subscription\Http\Controllers\TenantRegisterController;
use App\Modules\Core\Http\Controllers\CustomerController;
use App\Modules\Core\Http\Controllers\SupplierController;
use App\Modules\Core\Http\Controllers\ContactController;
use App\Modules\Core\Http\Controllers\CustomFieldController;
use App\Modules\Services\Http\Controllers\ServiceController;
use App\Modules\Services\Http\Controllers\ServiceCategoryController;
use App\Modules\Services\Http\Controllers\QuotationController;
use App\Modules\Services\Http\Controllers\ContractController;
use App\Modules\Services\Http\Controllers\OrderController;
use App\Modules\Operations\Http\Controllers\ContractedServiceController;
use App\Modules\Operations\Http\Controllers\CostEntryController;
use App\Modules\Operations\Http\Controllers\AgendaController;
use App\Modules\Operations\Http\Controllers\FieldController;
use App\Modules\Operations\Http\Controllers\ProjectController;
use App\Modules\Operations\Http\Controllers\WorkOrderController;
use App\Modules\Operations\Http\Controllers\ChecklistController;
use App\Modules\Operations\Http\Controllers\TimeEntryController;
use App\Modules\Operations\Http\Controllers\ResourceController;
use App\Modules\Documents\Http\Controllers\DocumentController;
use App\Modules\Finance\Http\Controllers\BillableEventController;
use App\Modules\Finance\Http\Controllers\ExchangeRateController;
use App\Modules\Finance\Http\Controllers\FiscalController;
use App\Modules\Finance\Http\Controllers\InvoiceController;
use App\Modules\Finance\Http\Controllers\PaymentController;
use App\Modules\Finance\Http\Controllers\ReceivableController;
use App\Modules\Finance\Http\Controllers\RecurringController;
use App\Modules\Finance\Http\Controllers\TreasuryController;
use App\Modules\Purchasing\Http\Controllers\CostCenterController;
use App\Modules\Purchasing\Http\Controllers\PayableController;
use App\Modules\Purchasing\Http\Controllers\PaymentBatchController;
use App\Modules\Purchasing\Http\Controllers\PurchaseOrderController;
use App\Modules\Purchasing\Http\Controllers\SupplierInvoiceController;
use App\Modules\Support\Http\Controllers\SlaSettingsController;
use App\Modules\Support\Http\Controllers\SupportTicketController;
use App\Modules\Support\Http\Controllers\WarrantyClaimController;
use App\Modules\Credentials\Http\Controllers\CredentialController;
use App\Modules\Crm\Http\Controllers\CrmActivityController;
use App\Modules\Crm\Http\Controllers\CrmCampaignController;
use App\Modules\Crm\Http\Controllers\CrmLeadController;
use App\Modules\Crm\Http\Controllers\CrmScoringController;
use App\Modules\Crm\Http\Controllers\CrmOpportunityController;
use App\Modules\Core\Http\Controllers\PartyController;
use App\Modules\Portal\Http\Controllers\PortalController;
use App\Modules\Services\Http\Controllers\ContractSignatureController;
use App\Modules\Portal\Http\Controllers\PortalRequestController;
use App\Modules\Portal\Http\Controllers\PortalCommercialController;
use App\Modules\Portal\Http\Controllers\PortalFinanceController;
use App\Modules\Portal\Http\Controllers\PortalNoticeController;
use App\Modules\Portal\Http\Controllers\PortalSupportController;
use App\Modules\Portal\Http\Controllers\PortalTeamController;
use App\Modules\Portal\Http\Controllers\PortalUserController;
use App\Modules\Core\Http\Controllers\EmployeeController;
use App\Modules\Core\Http\Controllers\SearchController;
use App\Modules\Core\Http\Controllers\AuditController;
use App\Modules\Core\Http\Controllers\OrgUnitController;
use App\Modules\Core\Http\Controllers\RoleController;
use App\Modules\Core\Http\Controllers\UserController;
use App\Modules\Core\Http\Controllers\TenantSettingsController;
use App\Modules\Core\Http\Controllers\OnboardingController;
use App\Modules\Accounting\Http\Controllers\BudgetController;
use App\Modules\Accounting\Http\Controllers\ChartController;
use App\Modules\Accounting\Http\Controllers\FiscalYearController;
use App\Modules\Accounting\Http\Controllers\JournalController;
use App\Modules\Accounting\Http\Controllers\LedgerController;

// Imagen de apertura de los correos (Notificaciones): pública, sin sesión; solo marca la apertura.
Route::get('/m/{token}.gif', [\App\Http\Controllers\MessagingController::class, 'opened'])->middleware('throttle:120,1,mail-open');

Route::prefix('v1')->group(function () {
    Route::get('/saas-plans', [SaasPlanController::class, 'index']);
    // Registro público: pocas altas por dirección, para que no se pueda automatizar.
    Route::post('/tenants/register', [TenantRegisterController::class, 'register'])->middleware('throttle:5,10,register');

    // Además del bloqueo por cuenta (LoginThrottle), un tope por dirección frena probar muchos correos.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1,login');
    Route::post('/login/mfa', [AuthController::class, 'verifyMfa'])->middleware('throttle:10,1,mfa');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:5,1,forgot');
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:10,1,reset');
    // Pantalla de ingreso con la marca de una empresa (/e/{nombre-corto}): solo nombre, logo, color y bienvenida.
    Route::get('/public/login-brand/{slug}', [\App\Http\Controllers\BrandingController::class, 'publicLogin'])->middleware('throttle:30,1,login-brand');
    // Orden y bloques visibles de la landing (los define el superadmin).
    Route::get('/public/landing-blocks', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingBlocksController::class, 'show'])->middleware('throttle:60,1,landing-blocks');
    // Landing: orden, secciones y textos publicados; imágenes de las secciones.
    Route::get('/public/landing', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingSectionsController::class, 'published'])->middleware('throttle:60,1,landing-content');
    Route::get('/public/landing/images/{name}', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingSectionsController::class, 'image'])->middleware('throttle:600,1,landing-images');
    Route::get('/public/contact', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingBlocksController::class, 'contact'])->middleware('throttle:60,1,landing-contact');
    // Libro de Reclamaciones (Ley 29571): registrar y consultar la hoja, sin sesión.
    // Una pantalla que falló en el navegador avisa aquí (consola → Errores del sistema).
    Route::post('/public/client-errors', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'report'])->middleware('throttle:20,1,client-errors');
    Route::prefix('public/complaints')->group(function () {
        $book = \App\Modules\Subscription\Http\Controllers\ComplaintsBookController::class;
        Route::get('/info', [$book, 'info'])->middleware('throttle:60,1,complaints-info');
        Route::post('/', [$book, 'store'])->middleware('throttle:5,10,complaints');
        Route::post('/lookup', [$book, 'lookup'])->middleware('throttle:10,10,complaints-lookup');
    });
    // Casos de clientes publicados en la landing.
    Route::get('/public/landing-cases', [\App\Modules\Subscription\Http\Controllers\LandingCaseController::class, 'published'])->middleware('throttle:60,1,landing-cases');
    // «Solicitar demo» de la landing, sin sesión.
    Route::post('/public/demo-requests', [\App\Modules\Subscription\Http\Controllers\DemoRequestController::class, 'store'])->middleware('throttle:5,10,demo-requests');
    // Documentos legales publicados (/terminos, /privacidad, /cookies, /nivel-de-servicio), sin sesión.
    Route::get('/public/legal/{page}', function (string $page) {
        $doc = \App\Modules\Subscription\Support\LegalDocuments::published($page);

        return $doc ? response()->json($doc) : response()->json(['message' => 'Documento no encontrado.'], 404);
    })->where('page', 'terminos|privacidad|cookies|nivel-de-servicio')->middleware('throttle:120,1,legal-read');
    Route::get('/public/legal-signup', fn () => response()->json(\App\Modules\Subscription\Support\LegalDocuments::signupVersions()))
        ->middleware('throttle:60,1,legal-read');

    // Blog de la landing (/blog y cada artículo) y boletín, sin sesión.
    Route::prefix('public/blog')->group(function () {
        $blog = \App\Modules\Subscription\Http\Controllers\BlogPublicController::class;
        Route::get('/', [$blog, 'index'])->middleware('throttle:120,1,blog-read');
        Route::get('/posts/{slug}', [$blog, 'show'])->middleware('throttle:120,1,blog-read');
        Route::get('/images/{name}', [$blog, 'image'])->middleware('throttle:600,1,blog-images');
        Route::post('/newsletter', [$blog, 'subscribe'])->middleware('throttle:5,10,newsletter');
        Route::post('/newsletter/unsubscribe', [$blog, 'unsubscribe'])->middleware('throttle:20,10,newsletter-off');
    });

    Route::middleware('auth:sanctum')->post('/logout', [AuthController::class, 'logout']);

    // Modo supervisor (entrar a ver una empresa desde la consola): salir y volver a la consola.
    // resume no lleva sesión: sirve cuando la de supervisión ya venció y la API no la acepta.
    Route::middleware('auth:sanctum')->post('/supervision/exit', [\App\Http\Controllers\SupervisionController::class, 'exit']);
    // Cada pantalla que abre el supervisor queda anotada (fuera de tenant.context, que solo deja consultar).
    Route::middleware(['auth:sanctum', 'throttle:120,1,supervision-screen'])->post('/supervision/screen', [\App\Http\Controllers\SupervisionController::class, 'screen']);
    Route::post('/supervision/resume', [\App\Http\Controllers\SupervisionController::class, 'resume'])->middleware('throttle:20,1,supervision-resume');

    // Cambios del SaaS de RRHH (contrato docs/14-INTEGRACION-RRHH.md): sin sesión, con firma HMAC de la conexión.
    Route::post('/webhooks/hr-saas', \App\Modules\Personal\Http\Controllers\HrWebhookController::class)->middleware('throttle:120,1,hr-webhook');

    // Avisos de las pasarelas de pago (Izipay, Mercado Pago, PayPal): sin sesión. La empresa sale
    // del id de conexión de la URL y cada proveedor comprueba su propia firma antes de tocar nada.
    Route::post('/webhooks/payments/{provider}/{connection}', \App\Modules\Finance\Http\Controllers\PaymentWebhookController::class)
        ->whereIn('provider', ['izipay', 'mercadopago', 'paypal'])->whereUuid('connection')
        ->middleware('throttle:240,1,payment-webhook');

    // Descarga de un adjunto guardado en el disco del servidor: sin sesión, solo con el enlace firmado que vence.
    Route::get('/files/{path}', \App\Modules\Documents\Http\Controllers\DocumentFileController::class)
        ->where('path', '.*')->middleware(['signed', 'throttle:60,1,files'])->name('documents.file');

    // idempotency: un alta enviada dos veces se registra una vez. record.version: nadie pisa la edición de otro.
    Route::middleware(['auth:sanctum', 'tenant.context', 'subscription.writable', 'idempotency', 'record.version', 'list.export'])->group(function () {
        // Registro de una exportación: exige el permiso de exportar del listado y queda en auditoría.
        Route::post('/exports', [\App\Http\Middleware\ListExport::class, 'record']);

        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/me/permissions', [AuthController::class, 'permissions']);
        Route::get('/me/access', [AuthController::class, 'access']);
        Route::post('/me/password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1,password');
        // Mi perfil: cuenta, sesiones abiertas y preferencias de notificación (siempre las propias).
        Route::get('/me/profile', [AuthController::class, 'profile']);
        Route::put('/me/name', [AuthController::class, 'updateName'])->middleware('throttle:10,1,profile-name');
        Route::post('/me/sessions/revoke-others', [AuthController::class, 'revokeOtherSessions']);
        Route::put('/me/notification-preferences', [AuthController::class, 'updateNotificationPreferences']);
        // Notificaciones (campana y centro de notificaciones): siempre las propias.
        Route::get('/me/notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
        Route::get('/me/notifications/summary', [\App\Http\Controllers\NotificationController::class, 'summary']);
        Route::post('/me/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'readAll']);
        Route::post('/me/notifications/{notification}/read', [\App\Http\Controllers\NotificationController::class, 'read']);
        // Panel de control: cada bloque según los permisos, el alcance y el plan de la persona.
        Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'show']);

        // Roles y permisos de la empresa (Administración). Como en el prototipo, dependen del recurso "usuarios".
        Route::middleware('permission:users.view')->get('/roles', [RoleController::class, 'index']);
        Route::middleware('permission:users.manage')->group(function () {
            Route::post('/roles', [RoleController::class, 'store']);
            Route::put('/roles/{role}/permissions', [RoleController::class, 'updatePermissions']);
        });

        // Usuarios de la empresa (Administración)
        Route::middleware('permission:users.view')->get('/users', [UserController::class, 'index']);
        Route::middleware('permission:users.manage')->group(function () {
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{user}', [UserController::class, 'update']);
            Route::post('/users/{user}/status', [UserController::class, 'setStatus']);
            Route::post('/users/{user}/invitation', [UserController::class, 'resendInvitation']);
        });

        // Sedes y equipos: de ellos depende el alcance "Sede" y "Equipo" de los roles.
        Route::middleware('permission:users.view')->get('/org-units', [OrgUnitController::class, 'index']);
        Route::middleware('permission:users.manage')->group(function () {
            Route::post('/org-units/{kind}', [OrgUnitController::class, 'store']);
            Route::put('/org-units/{kind}/{unit}', [OrgUnitController::class, 'update']);
        });

        // Auditoría de la empresa (Control): solo lectura
        Route::middleware('permission:audit.view')->group(function () {
            Route::get('/audit', [AuditController::class, 'index']);
            Route::get('/audit/options', [AuditController::class, 'options']);
        });

        // Ajustes de la empresa (segregación de funciones)
        Route::get('/tenant/settings', [TenantSettingsController::class, 'show']);
        Route::middleware('permission:tenant.manage')->put('/tenant/settings', [TenantSettingsController::class, 'update']);
        // Quien administra la empresa ve si la plataforma está en modo supervisor y puede cortar el acceso.
        Route::middleware('permission:tenant.manage')->group(function () {
            Route::get('/tenant/supervision', [\App\Http\Controllers\SupervisionController::class, 'active']);
            Route::delete('/tenant/supervision', [\App\Http\Controllers\SupervisionController::class, 'cut']);
        });
        // Configuración → Identidad y región.
        Route::middleware('permission:tenant.manage')->group(function () {
            Route::get('/tenant/identity', [TenantSettingsController::class, 'identity']);
            Route::put('/tenant/identity', [TenantSettingsController::class, 'updateIdentity']);
            // Asistente de puesta en marcha (/bienvenida) y plantillas por rubro (HU-P-SEC-11 / HU-ONB-TEMPLATES)
            Route::get('/onboarding/status', [OnboardingController::class, 'status']);
            Route::put('/onboarding/progress', [OnboardingController::class, 'updateProgress']);
            Route::get('/onboarding/templates', [OnboardingController::class, 'templates']);
            Route::post('/onboarding/templates/apply', [OnboardingController::class, 'applyTemplates']);
        });

        // Administración → Módulos y plan (el administrador de la empresa).
        Route::middleware('permission:tenant.manage')->group(function () {
            Route::get('/tenant/plan', [\App\Modules\Subscription\Http\Controllers\TenantPlanController::class, 'show']);
            Route::post('/tenant/plan/request', [\App\Modules\Subscription\Http\Controllers\TenantPlanController::class, 'requestChange'])->middleware('throttle:10,1,plan-request');
            Route::put('/tenant/modules/{module}', [\App\Modules\Subscription\Http\Controllers\TenantPlanController::class, 'toggle']);
        });

        // Marca de la empresa (Configuración): logo, colores y contacto de sus documentos. Leerla, cualquiera de la empresa.
        Route::get('/branding', [\App\Http\Controllers\BrandingController::class, 'show']);
        Route::middleware('permission:tenant.manage')->group(function () {
            Route::put('/branding', [\App\Http\Controllers\BrandingController::class, 'update']);
            Route::post('/branding/logo', [\App\Http\Controllers\BrandingController::class, 'uploadLogo'])->middleware('throttle:20,1,branding');
            Route::delete('/branding/logo', [\App\Http\Controllers\BrandingController::class, 'removeLogo']);
            Route::put('/branding/login-page', [\App\Http\Controllers\BrandingController::class, 'updateLoginPage']);
            Route::put('/branding/appearance', [\App\Http\Controllers\BrandingController::class, 'updateAppearance']);
            Route::post('/branding/images/{kind}', [\App\Http\Controllers\BrandingController::class, 'uploadImage'])
                ->whereIn('kind', ['logo-dark', 'favicon', 'login-background'])->middleware('throttle:20,1,branding');
            Route::delete('/branding/images/{kind}', [\App\Http\Controllers\BrandingController::class, 'removeImage'])
                ->whereIn('kind', ['logo-dark', 'favicon', 'login-background']);
        });

        // Configuración → Respaldo y mantenimiento: la pestaña con tenant.manage; las copias, con tenant.backup.
        Route::middleware('permission:tenant.manage')->get('/tenant/maintenance', [\App\Http\Controllers\TenantBackupController::class, 'show']);
        Route::middleware('permission:tenant.backup')->group(function () {
            Route::post('/tenant/backups', [\App\Http\Controllers\TenantBackupController::class, 'store'])->middleware('throttle:5,10,tenant-backup');
            Route::get('/tenant/backups/{backup}/download', [\App\Http\Controllers\TenantBackupController::class, 'download'])
                ->whereUuid('backup')->middleware('throttle:20,10,tenant-backup-download');
            Route::post('/tenant/restore-requests', [\App\Http\Controllers\TenantBackupController::class, 'storeRestore'])->middleware('throttle:5,60,tenant-restore');
        });

        // Buscador global de la cabecera
        Route::middleware('permission:core.view')->get('/search', [SearchController::class, 'index']);

        // Asistente (Alt+K): cada consulta exige su permiso y módulo; enseñarle palabras, tenant.manage.
        Route::get('/assistant', [\App\Http\Controllers\AssistantController::class, 'index']);
        Route::post('/assistant/ask', [\App\Http\Controllers\AssistantController::class, 'ask'])->middleware('throttle:30,1,assistant');
        Route::post('/assistant/questions/{question}/feedback', [\App\Http\Controllers\AssistantController::class, 'feedback'])->whereUuid('question')->middleware('throttle:60,1,assistant-feedback');
        Route::middleware('permission:tenant.manage')->group(function () {
            Route::get('/assistant/teaching', [\App\Http\Controllers\AssistantController::class, 'teaching']);
            Route::post('/assistant/aliases', [\App\Http\Controllers\AssistantController::class, 'storeAlias'])->middleware('throttle:30,1,assistant-alias');
            Route::delete('/assistant/aliases/{alias}', [\App\Http\Controllers\AssistantController::class, 'destroyAlias'])->whereUuid('alias');
        });

        // Clientes
        Route::middleware('permission:core.view')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::get('/customers/template', [CustomerController::class, 'downloadTemplate']);
            Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        });

        Route::middleware('permission:core.view')->get('/customers/{customer}/overview', [CustomerController::class, 'overview']);

        Route::middleware('permission:core.manage')->group(function () {
            // Acciones masivas primero
            Route::post('/customers/bulk-deactivate', [CustomerController::class, 'bulkDeactivate']);
            Route::post('/customers/bulk-activate', [CustomerController::class, 'bulkActivate']);
            // Desconectado (2026-10-08): el alta y la importación van por /parties (Clientes y actores),
            // que no duplica identidades. Para reconectar este módulo, quitar el comentario.
            // Route::post('/customers/import', [CustomerController::class, 'import']);
            
            // Acciones individuales
            // Route::post('/customers', [CustomerController::class, 'store']);
            Route::put('/customers/{customer}', [CustomerController::class, 'update']);
            Route::post('/customers/{customer}/deactivate', [CustomerController::class, 'deactivate']);
            Route::post('/customers/{customer}/activate', [CustomerController::class, 'activate']);
        });

        // Campos personalizados
        Route::middleware('permission:core.view')->group(function () {
            Route::get('/custom-fields/definitions', [CustomFieldController::class, 'definitions']);
            Route::get('/custom-fields/values', [CustomFieldController::class, 'values']);
        });
        Route::middleware('permission:core.manage')->group(function () {
            Route::post('/custom-fields/definitions', [CustomFieldController::class, 'storeDefinition']);
            Route::post('/custom-fields/values', [CustomFieldController::class, 'storeValue']);
        });
        // Eliminar es un permiso aparte de gestionar: quitar una columna borra sus valores en todas las filas.
        Route::middleware('permission:core.delete')->delete('/custom-fields/definitions/{id}', [CustomFieldController::class, 'destroyDefinition']);
        
        // Consulta del padrón de RUC y DNI para rellenar un alta. El tope por minuto es bajo a
        // propósito: cada consulta al servicio contratado se paga, y la respuesta queda en caché.
        Route::middleware(['permission:core.view', 'throttle:30,1,party-lookup'])
            ->get('/party-lookup', \App\Modules\Core\Http\Controllers\PartyLookupController::class);

        // Proveedores
        Route::middleware('permission:core.view')->group(function () {
            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::get('/suppliers/template', [SupplierController::class, 'downloadTemplate']);
            Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
        });

        Route::middleware('permission:core.view')->get('/suppliers/{supplier}/overview', [SupplierController::class, 'overview']);

        Route::middleware('permission:core.manage')->group(function () {
            // Acciones masivas primero
            Route::post('/suppliers/bulk-deactivate', [SupplierController::class, 'bulkDeactivate']);
            Route::post('/suppliers/bulk-activate', [SupplierController::class, 'bulkActivate']);
            // Desconectado (2026-10-08): el alta y la importación van por /parties (Clientes y actores),
            // que no duplica identidades. Para reconectar este módulo, quitar el comentario.
            // Route::post('/suppliers/import', [SupplierController::class, 'import']);

            // Acciones individuales
            // Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
            Route::post('/suppliers/{supplier}/deactivate', [SupplierController::class, 'deactivate']);
            Route::post('/suppliers/{supplier}/activate', [SupplierController::class, 'activate']);
        });

        // Contactos
        Route::middleware('permission:core.view')->get('/contacts', [ContactController::class, 'index']);
        Route::middleware('permission:core.manage')->group(function () {
            Route::post('/contacts', [ContactController::class, 'store']);
            Route::put('/contacts/{contact}', [ContactController::class, 'update']);
        });
        Route::middleware('permission:core.delete')->delete('/contacts/{contact}', [ContactController::class, 'destroy']);

        // Empleados
        Route::middleware('permission:core.view')->group(function () {
            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::get('/employees/template', [EmployeeController::class, 'downloadTemplate']);
            Route::get('/employees/{employee}', [EmployeeController::class, 'show']);
        });

        Route::middleware('permission:core.view')->get('/employees/{employee}/overview', [EmployeeController::class, 'overview']);

        Route::middleware('permission:core.manage')->group(function () {
            // Acciones masivas primero
            Route::post('/employees/bulk-deactivate', [EmployeeController::class, 'bulkDeactivate']);
            Route::post('/employees/bulk-activate', [EmployeeController::class, 'bulkActivate']);
            // Desconectado (2026-10-08): el alta y la importación van por /parties (Clientes y actores),
            // que no duplica identidades. Para reconectar este módulo, quitar el comentario.
            // Route::post('/employees/import', [EmployeeController::class, 'import']);

            // Acciones individuales
            // Route::post('/employees', [EmployeeController::class, 'store']);
            Route::put('/employees/{employee}', [EmployeeController::class, 'update']);
            Route::post('/employees/{employee}/deactivate', [EmployeeController::class, 'deactivate']);
            Route::post('/employees/{employee}/activate', [EmployeeController::class, 'activate']);
        });

        // Servicios
        Route::middleware('permission:services.view')->group(function () {
            Route::get('/service-categories', [ServiceCategoryController::class, 'index']);
            Route::get('/services', [ServiceController::class, 'index']);
            Route::get('/services/template', [ServiceController::class, 'downloadTemplate']);
            Route::get('/services/{service}', [ServiceController::class, 'show']);
        });
        Route::middleware('permission:services.manage')->group(function () {
            Route::post('/services/import', [ServiceController::class, 'import'])->middleware('permission:imports.create');
            Route::post('/services', [ServiceController::class, 'store']);
            Route::put('/services/{service}', [ServiceController::class, 'update']);
            Route::post('/services/{service}/activate', [ServiceController::class, 'activate']);
            Route::post('/services/{service}/deactivate', [ServiceController::class, 'deactivate']);
            Route::post('/services/{service}/archive', [ServiceController::class, 'archive']);
            Route::post('/services/{service}/prices', [ServiceController::class, 'storePrice']);
            Route::post('/service-categories', [ServiceCategoryController::class, 'store']);
        });

        // Cotizaciones
        Route::middleware('permission:quotations.view')->group(function () {
            Route::get('/quotations', [QuotationController::class, 'index']);
            Route::get('/quotations/summary', [QuotationController::class, 'summary']);
            Route::get('/quotations/{quotation}', [QuotationController::class, 'show']);
        });
        Route::middleware('permission:quotations.manage')->group(function () {
            Route::post('/quotations', [QuotationController::class, 'store']);
            Route::post('/quotations/{quotation}/submit', [QuotationController::class, 'submit']);
            Route::put('/quotations/{quotation}', [QuotationController::class, 'update']);
            Route::post('/quotations/{quotation}/cancel', [QuotationController::class, 'cancel']);
            Route::post('/quotations/{quotation}/versions', [QuotationController::class, 'newVersion']);
        });

        // Autorización interna por niveles (Reglas de aprobación): pedirla es de quien gestiona la
        // cotización; decidir cada nivel, de los roles que la empresa eligió (se comprueba dentro).
        Route::middleware('permission:quotations.manage')->post('/quotations/{quotation}/authorization', [\App\Modules\Services\Http\Controllers\QuotationAuthorizationController::class, 'request']);
        Route::middleware('permission:quotations.view')->group(function () {
            Route::post('/quotations/{quotation}/authorization/approve', [\App\Modules\Services\Http\Controllers\QuotationAuthorizationController::class, 'approve']);
            Route::post('/quotations/{quotation}/authorization/reject', [\App\Modules\Services\Http\Controllers\QuotationAuthorizationController::class, 'reject']);
        });
        Route::middleware(['module:COTIZACIONES', 'permission:approvals.view'])->get('/approval-rules', [\App\Modules\Services\Http\Controllers\QuotationAuthorizationController::class, 'show']);
        Route::middleware(['module:COTIZACIONES', 'permission:approvals.manage'])->put('/approval-rules', [\App\Modules\Services\Http\Controllers\QuotationAuthorizationController::class, 'update']);

        // Aprobar es un permiso aparte: quien cotiza no necesariamente aprueba.
        Route::middleware('permission:quotations.approve')->group(function () {
            Route::post('/quotations/{quotation}/approve', [QuotationController::class, 'approve']);
            Route::post('/quotations/{quotation}/reject', [QuotationController::class, 'reject']);
            // Marcar vencida también es una decisión sobre la cotización enviada.
            Route::post('/quotations/{quotation}/expire', [QuotationController::class, 'expire']);
        });

        // Contratos
        // Bolsas de horas (kit v1.5, D-39): horas prepagadas por contrato y servicio (módulo Contratos).
        Route::middleware('module:CONTRATOS')->group(function () {
            $banks = \App\Modules\Services\Http\Controllers\HourBankController::class;
            Route::middleware('permission:hour_banks.view')->group(function () use ($banks) {
                Route::get('/hour-banks', [$banks, 'index']);
                Route::get('/hour-banks/options', [$banks, 'options']);
                Route::get('/hour-banks/{hourBank}', [$banks, 'show']);
                Route::get('/hour-banks/{hourBank}/periods/{period}/entries', [$banks, 'periodEntries']);
            });
            Route::middleware('permission:hour_banks.create')->post('/hour-banks', [$banks, 'store']);
            Route::middleware('permission:hour_banks.manage')->group(function () use ($banks) {
                Route::patch('/hour-banks/{hourBank}', [$banks, 'update']);
                Route::post('/hour-banks/{hourBank}/transitions', [$banks, 'transition']);
                Route::post('/hour-banks/run', [$banks, 'run'])->middleware('throttle:10,1,hour-banks-run');
            });
            Route::middleware('permission:hour_banks.approve')->post('/hour-banks/{hourBank}/periods/{period}/close', [$banks, 'closePeriod']);
        });

        // Activos fijos (kit v1.4 D-22/D-36, P-AST-01): custodia, mantenimientos, depreciación y baja.
        Route::middleware('module:ACTIVOS')->group(function () {
            $assets = \App\Modules\Assets\Http\Controllers\AssetController::class;
            Route::middleware('permission:assets.view')->group(function () use ($assets) {
                Route::get('/assets', [$assets, 'index']);
                Route::get('/assets/options', [$assets, 'options']);
                Route::get('/assets/depreciation/runs', [$assets, 'runs']);
                Route::get('/assets/{asset}', [$assets, 'show'])->whereUuid('asset');
            });
            Route::middleware('permission:assets.create')->group(function () use ($assets) {
                Route::post('/assets', [$assets, 'store']);
                Route::get('/assets/from-invoice/{supplierInvoice}', [$assets, 'fromInvoice']);
                Route::get('/assets/template', [$assets, 'template']);
                Route::post('/assets/import', [$assets, 'import'])->middleware('throttle:10,1,assets-import');
            });
            Route::middleware('permission:assets.manage')->group(function () use ($assets) {
                Route::patch('/assets/{asset}', [$assets, 'update'])->whereUuid('asset');
                Route::post('/assets/{asset}/transitions', [$assets, 'transition'])->whereUuid('asset');
                Route::post('/assets/{asset}/moves', [$assets, 'move'])->whereUuid('asset');
                Route::post('/assets/{asset}/maintenances', [$assets, 'storeMaintenance'])->whereUuid('asset');
                Route::patch('/assets/{asset}/maintenances/{maintenance}', [$assets, 'updateMaintenance'])->whereUuid('asset');
                Route::post('/assets/depreciation/run', [$assets, 'depreciate'])->middleware('throttle:10,1,assets-depreciation');
            });
            Route::middleware('permission:assets.approve')->post('/assets/{asset}/dispose', [$assets, 'dispose'])->whereUuid('asset');
        });


        // Inventario y almacén (kit v1.5 D-42, P-INV-01…05): artículos, almacenes, stock y kárdex, traslados y tomas.
        Route::middleware('module:INVENTARIO')->prefix('inventory')->group(function () {
            $items = \App\Modules\Inventory\Http\Controllers\ItemController::class;
            $warehouses = \App\Modules\Inventory\Http\Controllers\WarehouseController::class;
            $stock = \App\Modules\Inventory\Http\Controllers\StockController::class;
            $transfers = \App\Modules\Inventory\Http\Controllers\TransferController::class;
            $counts = \App\Modules\Inventory\Http\Controllers\CountController::class;
            Route::middleware('permission:inventory.view')->group(function () use ($items, $warehouses, $stock, $transfers, $counts) {
                Route::get('/items', [$items, 'index']);
                Route::get('/items/options', [$items, 'options']);
                Route::get('/items/{item}', [$items, 'show'])->whereUuid('item');
                Route::get('/warehouses', [$warehouses, 'index']);
                Route::get('/warehouses/options', [$warehouses, 'options']);
                Route::get('/warehouses/{warehouse}', [$warehouses, 'show'])->whereUuid('warehouse');
                Route::get('/stock', [$stock, 'stock']);
                Route::get('/movements', [$stock, 'movements']);
                Route::get('/valuation', [$stock, 'valuation']);
                Route::get('/materials', [$stock, 'materials']);
                Route::get('/transfers', [$transfers, 'index']);
                Route::get('/transfers/{transfer}', [$transfers, 'show'])->whereUuid('transfer');
                Route::get('/counts', [$counts, 'index']);
                Route::get('/counts/{count}', [$counts, 'show'])->whereUuid('count');
            });
            // Registrar: saldos iniciales, consumos, devoluciones y ajustes; crear traslados y tomas.
            Route::middleware('permission:inventory.create')->group(function () use ($stock, $transfers, $counts) {
                Route::post('/movements', [$stock, 'store'])->middleware('throttle:120,1,inventory-moves');
                Route::post('/transfers', [$transfers, 'store']);
                Route::post('/counts', [$counts, 'store']);
            });
            // Gestionar: artículos y almacenes; despachar, recibir y anular traslados; contar y mover las tomas
            // (aprobar una toma además exige inventory.approve).
            Route::middleware('permission:inventory.manage')->group(function () use ($items, $warehouses, $transfers, $counts) {
                Route::post('/items', [$items, 'store']);
                Route::patch('/items/{item}', [$items, 'update'])->whereUuid('item');
                Route::get('/items/template', [$items, 'template']);
                Route::post('/items/import', [$items, 'import'])->middleware('throttle:10,1,inventory-import');
                Route::post('/warehouses', [$warehouses, 'store']);
                Route::patch('/warehouses/{warehouse}', [$warehouses, 'update'])->whereUuid('warehouse');
                Route::patch('/transfers/{transfer}', [$transfers, 'update'])->whereUuid('transfer');
                Route::post('/transfers/{transfer}/transitions', [$transfers, 'transition'])->whereUuid('transfer');
                Route::post('/transfers/{transfer}/receive', [$transfers, 'receive'])->whereUuid('transfer');
                Route::put('/counts/{count}/lines', [$counts, 'lines'])->whereUuid('count');
            });
            Route::middleware('permission:inventory.view')->post('/counts/{count}/transitions', [$counts, 'transition'])->whereUuid('count');
        });

        Route::middleware('permission:contracts.view')->group(function () {
            Route::get('/contracts', [ContractController::class, 'index']);
            Route::get('/contracts/{contract}', [ContractController::class, 'show']);
        });
        // Crear es un permiso aparte de gestionar: quien vende genera el contrato o la orden de su
        // cotización aprobada sin poder editarlos, suspenderlos ni terminarlos.
        Route::middleware('permission:contracts.create')->post('/quotations/{quotation}/contract', [ContractController::class, 'generateFromQuotation']);
        Route::middleware('permission:contracts.manage')->group(function () {
            Route::put('/contracts/{contract}', [ContractController::class, 'update']);
            Route::post('/contracts/{contract}/suspend', [ContractController::class, 'suspend']);
            Route::post('/contracts/{contract}/reactivate', [ContractController::class, 'reactivate']);
            Route::post('/contracts/{contract}/terminate', [ContractController::class, 'terminate']);
            Route::post('/contracts/{contract}/expire', [ContractController::class, 'expire']);
        });
        // Activar es un permiso aparte, como aprobar una cotización.
        Route::middleware('permission:contracts.approve')->post('/contracts/{contract}/activate', [ContractController::class, 'activate']);
        // Firma electrónica: ver, enviar y anular (gestionar); firmar por la empresa (aprobar).
        Route::middleware('permission:contracts.view')->get('/contracts/{contract}/signature-requests', [ContractSignatureController::class, 'index']);
        Route::middleware('permission:contracts.manage')->group(function () {
            Route::post('/contracts/{contract}/signature-requests', [ContractSignatureController::class, 'store']);
            Route::post('/contracts/{contract}/signature-requests/{signatureRequest}/cancel', [ContractSignatureController::class, 'cancel']);
        });
        Route::middleware('permission:contracts.approve')->group(function () {
            Route::post('/contracts/{contract}/signature-requests/{signatureRequest}/code', [ContractSignatureController::class, 'code'])->middleware('throttle:5,1,sign-code');
            Route::post('/contracts/{contract}/signature-requests/{signatureRequest}/company-sign', [ContractSignatureController::class, 'sign']);
        });
        Route::middleware('permission:orders.create')->post('/contracts/{contract}/orders', [ContractController::class, 'createOrder']);

        // Orden directa desde una cotización aprobada
        Route::middleware('permission:orders.create')->post('/quotations/{quotation}/order', [OrderController::class, 'generateFromQuotation']);

        // Órdenes
        Route::middleware('permission:orders.view')->group(function () {
            Route::get('/orders', [OrderController::class, 'index']);
            Route::get('/orders/{order}', [OrderController::class, 'show']);
        });
        Route::middleware('permission:orders.manage')->group(function () {
            Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm']);
            Route::post('/orders/{order}/start', [OrderController::class, 'start']);
            Route::post('/orders/{order}/complete', [OrderController::class, 'complete']);
            Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
        });

        // Clientes y actores: la identidad con sus roles de cliente, proveedor y empleado
        Route::middleware('permission:core.view')->group(function () {
            Route::get('/parties', [PartyController::class, 'index']);
            Route::get('/parties/template', [PartyController::class, 'downloadTemplate']);
            Route::get('/parties/{party}', [PartyController::class, 'show']);
        });
        Route::middleware('permission:core.manage')->group(function () {
            Route::post('/parties/bulk-deactivate', [PartyController::class, 'bulkDeactivate']);
            Route::post('/parties/bulk-activate', [PartyController::class, 'bulkActivate']);
            Route::post('/parties/import', [PartyController::class, 'import'])->middleware('permission:imports.create');
            Route::post('/parties', [PartyController::class, 'store']);
            Route::put('/parties/{party}', [PartyController::class, 'update']);
            Route::post('/parties/{party}/roles', [PartyController::class, 'addRole']);
            Route::put('/parties/{party}/supplier', [PartyController::class, 'updateSupplier']);
            Route::post('/parties/{party}/deactivate', [PartyController::class, 'deactivate']);
            Route::post('/parties/{party}/activate', [PartyController::class, 'activate']);
        });

        // Solicitudes del portal (bandeja de la empresa)
        Route::middleware('permission:portal.view')->get('/portal-requests', [PortalRequestController::class, 'index']);
        // Tomar la solicitud es el primer paso de cotizarla.
        Route::middleware('permission:quotations.manage')->post('/portal-requests/{portalRequest}/take', [PortalRequestController::class, 'take']);
        Route::middleware('permission:portal.manage')->post('/portal-requests/{portalRequest}/reject', [PortalRequestController::class, 'reject']);

        // Usuarios del portal y avisos (Administración). Cuelgan del módulo Portal de clientes.
        Route::middleware('permission:portal_users.view')->group(function () {
            Route::get('/portal-users', [PortalUserController::class, 'index']);
            Route::get('/portal-users/summary', [PortalUserController::class, 'summary']);
            Route::get('/portal-users/options', [PortalUserController::class, 'options']);
            Route::get('/portal-notices', [PortalNoticeController::class, 'index']);
        });
        Route::middleware('permission:portal_users.create')->post('/portal-users', [PortalUserController::class, 'store']);
        Route::middleware('permission:portal_users.manage')->group(function () {
            Route::patch('/portal-users/{portalUser}', [PortalUserController::class, 'update']);
            Route::post('/portal-users/{portalUser}/resend', [PortalUserController::class, 'resend']);
            Route::post('/portal-notices', [PortalNoticeController::class, 'store']);
            Route::post('/portal-notices/{notice}/withdraw', [PortalNoticeController::class, 'withdraw']);
        });

        // Plantillas de checklist (Operaciones)
        Route::middleware('permission:checklists.view')->group(function () {
            Route::get('/checklists', [ChecklistController::class, 'index']);
            Route::get('/checklists/summary', [ChecklistController::class, 'summary']);
            Route::get('/checklists/options', [ChecklistController::class, 'options']);
        });
        Route::middleware('permission:checklists.manage')->group(function () {
            Route::get('/checklists/template', [ChecklistController::class, 'importTemplate']);
            Route::post('/checklists/import', [ChecklistController::class, 'import'])->middleware('permission:imports.create');
            Route::post('/checklists', [ChecklistController::class, 'store']);
            Route::put('/checklists/{checklist}', [ChecklistController::class, 'update']);
            Route::post('/checklists/{checklist}/duplicate', [ChecklistController::class, 'duplicate']);
            Route::post('/checklists/{checklist}/deactivate', [ChecklistController::class, 'deactivate']);
            Route::post('/checklists/{checklist}/activate', [ChecklistController::class, 'activate']);
        });
        Route::middleware('permission:checklists.view')->get('/checklists/{checklist}', [ChecklistController::class, 'show']);

        // Servicios contratados
        Route::middleware('permission:contracted_services.view')->group(function () {
            Route::get('/contracted-services', [ContractedServiceController::class, 'index']);
            Route::get('/contracted-services/{contractedService}', [ContractedServiceController::class, 'show']);
        });
        Route::middleware('permission:contracted_services.manage')->group(function () {
            Route::post('/contracted-services/{contractedService}/activate', [ContractedServiceController::class, 'activate']);
            Route::post('/contracted-services/{contractedService}/suspend', [ContractedServiceController::class, 'suspend']);
            Route::post('/contracted-services/{contractedService}/reactivate', [ContractedServiceController::class, 'reactivate']);
            Route::post('/contracted-services/{contractedService}/complete', [ContractedServiceController::class, 'complete']);
            Route::post('/contracted-services/{contractedService}/cancel', [ContractedServiceController::class, 'cancel']);
        });

        // Órdenes de trabajo
        Route::middleware('permission:work_orders.view')->group(function () {
            Route::get('/work-orders', [WorkOrderController::class, 'index']);
            Route::get('/work-orders/options', [WorkOrderController::class, 'options']);
            Route::get('/work-orders/{workOrder}', [WorkOrderController::class, 'show']);
            Route::get('/work-orders/{workOrder}/checklist-items/{item}/evidence-url', [WorkOrderController::class, 'evidenceUrl']);
            // App del técnico: las visitas pendientes de una persona, en el orden sugerido.
            Route::get('/field/route', [FieldController::class, 'route']);
        });
        Route::middleware('permission:work_orders.create')->post('/work-orders', [WorkOrderController::class, 'store']);
        Route::middleware('permission:work_orders.manage')->group(function () {
            Route::put('/work-orders/{workOrder}', [WorkOrderController::class, 'update']);
            Route::post('/work-orders/{workOrder}/start', [WorkOrderController::class, 'start']);
            Route::post('/work-orders/{workOrder}/block', [WorkOrderController::class, 'block']);
            Route::post('/work-orders/{workOrder}/unblock', [WorkOrderController::class, 'unblock']);
            Route::post('/work-orders/{workOrder}/complete', [WorkOrderController::class, 'complete']);
            Route::post('/work-orders/{workOrder}/cancel', [WorkOrderController::class, 'cancel']);
            Route::patch('/work-orders/{workOrder}/checklist-items/{item}', [WorkOrderController::class, 'checkItem']);
            Route::post('/work-orders/{workOrder}/checklist-items/{item}/evidence', [WorkOrderController::class, 'attachEvidence']);
            Route::delete('/work-orders/{workOrder}/checklist-items/{item}/evidence', [WorkOrderController::class, 'removeEvidence']);
            // Consumo de repuestos e insumos en campo (HU-INV-FIELD)
            Route::post('/work-orders/{workOrder}/materials', [WorkOrderController::class, 'recordMaterial'])->whereUuid('workOrder')
                ->middleware(['permission:inventory.create', 'throttle:120,1,inventory-moves']);
            // App del técnico: deja en el historial los cambios sin conexión que no se pudieron aplicar.
            Route::post('/field/sync-log', [FieldController::class, 'syncLog']);
        });
        // Asignar el técnico y revisar el checklist son de quien supervisa, no de quien ejecuta.
        Route::middleware('permission:work_orders.approve')->group(function () {
            Route::post('/work-orders/{workOrder}/assign', [WorkOrderController::class, 'assign']);
            Route::post('/work-orders/{workOrder}/checklist/approve', [WorkOrderController::class, 'approveChecklist']);
            Route::post('/work-orders/{workOrder}/checklist/return', [WorkOrderController::class, 'returnChecklist']);
        });

        // Tareas sueltas (TaskController): desconectadas el 2026-10-14. Las tareas se trabajan dentro
        // de su proyecto (rutas /projects/{project}/tasks); el controlador sigue en el repo.

        // Proyectos, con sus tareas y entregables
        Route::middleware('permission:projects.view')->group(function () {
            Route::get('/projects', [ProjectController::class, 'index']);
            Route::get('/projects/options', [ProjectController::class, 'options']);
            Route::get('/projects/{project}', [ProjectController::class, 'show']);
        });
        Route::middleware('permission:projects.create')->post('/projects', [ProjectController::class, 'store']);
        Route::middleware('permission:projects.manage')->group(function () {
            Route::put('/projects/{project}', [ProjectController::class, 'update']);
            Route::post('/projects/{project}/plan', [ProjectController::class, 'plan']);
            Route::post('/projects/{project}/start', [ProjectController::class, 'start']);
            Route::post('/projects/{project}/hold', [ProjectController::class, 'hold']);
            Route::post('/projects/{project}/resume', [ProjectController::class, 'resume']);
            Route::post('/projects/{project}/cancel', [ProjectController::class, 'cancel']);
        });
        // Trabajar las tareas es de quien ejecuta: no da para pausar el proyecto ni tocar su presupuesto.
        Route::middleware('permission:tasks.manage')->group(function () {
            Route::post('/projects/{project}/tasks', [ProjectController::class, 'storeTask']);
            Route::put('/projects/{project}/tasks/{task}', [ProjectController::class, 'updateTask']);
            Route::post('/projects/{project}/tasks/{task}/move', [ProjectController::class, 'moveTask']);
            Route::patch('/projects/{project}/tasks/{task}/check', [ProjectController::class, 'checkTask']);
        });
        // Cerrar el proyecto es de quien supervisa.
        Route::middleware('permission:projects.approve')->post('/projects/{project}/complete', [ProjectController::class, 'complete']);
        Route::middleware('permission:deliverables.manage')->group(function () {
            Route::post('/projects/{project}/deliverables', [ProjectController::class, 'storeDeliverable']);
            Route::put('/projects/{project}/deliverables/{deliverable}', [ProjectController::class, 'updateDeliverable']);
            Route::post('/projects/{project}/deliverables/{deliverable}/document', [ProjectController::class, 'attachDeliverableDocument']);
            Route::post('/projects/{project}/deliverables/{deliverable}/submit', [ProjectController::class, 'submitDeliverable']);
            Route::post('/projects/{project}/deliverables/{deliverable}/deliver', [ProjectController::class, 'deliverDeliverable']);
        });
        // Descargar el archivo de un entregable: quien puede verlos, dentro de los proyectos que alcanza.
        Route::middleware('permission:deliverables.view')
            ->get('/projects/{project}/deliverables/{deliverable}/document-url', [ProjectController::class, 'deliverableDocumentUrl']);
        Route::middleware('permission:deliverables.approve')->group(function () {
            Route::post('/projects/{project}/deliverables/{deliverable}/approve', [ProjectController::class, 'approveDeliverable']);
            Route::post('/projects/{project}/deliverables/{deliverable}/return', [ProjectController::class, 'returnDeliverable']);
        });

        // Gestión de servicios dentro del proyecto (fases e hitos, equipo, especialistas, bitácora,
        // solicitudes de cambio e informes). Todo cuelga de /projects/{project}: lo protege la versión del proyecto.
        $sm = \App\Modules\Operations\Http\Controllers\ServiceManagementController::class;
        Route::middleware('permission:projects.view')->group(function () use ($sm) {
            Route::get('/projects/{project}/service-options', [$sm, 'options']);
            Route::get('/projects/{project}/external/{assignment}/purchase-orders', [$sm, 'purchaseOrders']);
            Route::get('/projects/{project}/documents/{document}/url', [$sm, 'documentUrl']);
            // La bitácora la escribe quien gestiona el proyecto o trabaja sus tareas (lo comprueba el controlador).
            Route::post('/projects/{project}/logs', [$sm, 'storeLog']);
        });
        Route::middleware('permission:projects.manage')->group(function () use ($sm) {
            Route::post('/projects/{project}/phases', [$sm, 'storePhase']);
            Route::put('/projects/{project}/phases/{phase}', [$sm, 'updatePhase']);
            Route::post('/projects/{project}/milestones', [$sm, 'storeMilestone']);
            Route::put('/projects/{project}/milestones/{milestone}', [$sm, 'updateMilestone']);
            Route::post('/projects/{project}/milestones/{milestone}/start', [$sm, 'startMilestone']);
            Route::post('/projects/{project}/milestones/{milestone}/submit', [$sm, 'submitMilestone']);
            Route::post('/projects/{project}/milestones/{milestone}/complete', [$sm, 'completeMilestone']);
            Route::put('/projects/{project}/members', [$sm, 'saveMember']);
            Route::delete('/projects/{project}/members/{member}', [$sm, 'removeMember']);
            Route::post('/projects/{project}/external', [$sm, 'storeAssignment']);
            Route::put('/projects/{project}/external/{assignment}', [$sm, 'updateAssignment']);
            Route::post('/projects/{project}/external/{assignment}/complete', [$sm, 'completeAssignment']);
            Route::post('/projects/{project}/external/{assignment}/cancel', [$sm, 'cancelAssignment']);
            Route::post('/projects/{project}/changes', [$sm, 'storeChange']);
            Route::put('/projects/{project}/changes/{change}', [$sm, 'updateChange']);
            Route::post('/projects/{project}/changes/{change}/submit', [$sm, 'submitChange']);
            Route::post('/projects/{project}/changes/{change}/document', [$sm, 'attachChangeDocument']);
            Route::post('/projects/{project}/reports', [$sm, 'storeReport']);
            Route::put('/projects/{project}/reports/{report}', [$sm, 'updateReport']);
            Route::post('/projects/{project}/reports/{report}/send', [$sm, 'sendReport']);
        });
        // Lo que decide quien supervisa: cancelar hitos, activar especialistas y decidir los cambios.
        Route::middleware('permission:projects.approve')->group(function () use ($sm) {
            Route::post('/projects/{project}/milestones/{milestone}/cancel', [$sm, 'cancelMilestone']);
            Route::post('/projects/{project}/external/{assignment}/activate', [$sm, 'activateAssignment']);
            Route::post('/projects/{project}/changes/{change}/approve', [$sm, 'approveChange']);
            Route::post('/projects/{project}/changes/{change}/reject', [$sm, 'rejectChange']);
            Route::post('/projects/{project}/changes/{change}/apply', [$sm, 'applyChange']);
        });

        // Tarifarios (P-COM-09): precios por servicio, generales o de un cliente, y el simulador.
        $rc = \App\Modules\Services\Http\Controllers\RateCardController::class;
        Route::middleware('permission:rate_cards.view')->group(function () use ($rc) {
            Route::get('/rate-cards', [$rc, 'index']);
            Route::get('/rate-cards/options', [$rc, 'options']);
            // Antes de /rate-cards/{card}: si no, "resolve" se tomaría por un tarifario.
            Route::get('/rate-cards/resolve', [$rc, 'resolve']);
            Route::get('/rate-cards/{card}', [$rc, 'show']);
        });
        Route::middleware('permission:rate_cards.create')->group(function () use ($rc) {
            Route::post('/rate-cards', [$rc, 'store']);
            Route::put('/rate-cards/{card}', [$rc, 'update']);
            Route::put('/rate-cards/{card}/lines', [$rc, 'saveLine']);
            Route::delete('/rate-cards/{card}/lines/{line}', [$rc, 'removeLine']);
        });
        Route::middleware('permission:rate_cards.manage')->group(function () use ($rc) {
            Route::post('/rate-cards/{card}/activate', [$rc, 'activate']);
            Route::post('/rate-cards/{card}/expire', [$rc, 'expire']);
            Route::post('/rate-cards/{card}/version', [$rc, 'version']);
        });
        // Precio que corresponde a un servicio para el cliente (lo usa el editor de cotizaciones).
        Route::middleware('permission:quotations.view')->get('/price-resolve', [$rc, 'resolve']);

        // SLA por contrato y por servicio (P-SUP-03) y su reporte de cumplimiento.
        $sr = \App\Modules\Support\Http\Controllers\SlaRuleController::class;
        Route::middleware('permission:sla.view')->group(function () use ($sr) {
            Route::get('/sla-rules', [$sr, 'index']);
            Route::get('/sla-rules/resolve', [$sr, 'resolve']);
            Route::get('/sla-compliance', [$sr, 'compliance']);
        });
        Route::middleware('permission:sla.manage')->group(function () use ($sr) {
            Route::post('/sla-rules', [$sr, 'store']);
            Route::put('/sla-rules/{slaRule}', [$sr, 'update']);
        });

        // Flujo de caja proyectado (P-TRE-02): 13 semanas, solo consulta.
        Route::middleware('permission:treasury.view')->get('/cash-flow', [\App\Modules\Finance\Http\Controllers\CashFlowController::class, 'index']);

        // Agenda
        Route::middleware('permission:agenda.view')->group(function () {
            Route::get('/agenda', [AgendaController::class, 'index']);
            Route::get('/agenda/options', [AgendaController::class, 'options']);
            Route::get('/agenda/{agendaEvent}', [AgendaController::class, 'show']);
        });
        Route::middleware('permission:agenda.create')->post('/agenda', [AgendaController::class, 'store']);
        Route::middleware('permission:agenda.manage')->group(function () {
            Route::put('/agenda/{agendaEvent}', [AgendaController::class, 'update']);
            Route::post('/agenda/{agendaEvent}/done', [AgendaController::class, 'done']);
            Route::post('/agenda/{agendaEvent}/cancel', [AgendaController::class, 'cancel']);
        });

        // Registro de horas
        Route::middleware('permission:time_entries.view')->group(function () {
            Route::get('/time-entries', [TimeEntryController::class, 'index']);
            Route::get('/time-entries/summary', [TimeEntryController::class, 'summary']);
            Route::get('/time-entries/options', [TimeEntryController::class, 'options']);
        });
        Route::middleware('permission:time_entries.create')->post('/time-entries', [TimeEntryController::class, 'store']);
        Route::middleware('permission:time_entries.approve')->group(function () {
            Route::post('/time-entries/{timeEntry}/approve', [TimeEntryController::class, 'approve']);
            Route::post('/time-entries/{timeEntry}/reject', [TimeEntryController::class, 'reject']);
        });

        // Costos directos
        Route::middleware('permission:cost_entries.view')->get('/cost-entries', [CostEntryController::class, 'index']);
        Route::middleware('permission:cost_entries.create')->post('/cost-entries', [CostEntryController::class, 'store']);
        Route::middleware('permission:cost_entries.approve')->group(function () {
            Route::post('/cost-entries/{costEntry}/approve', [CostEntryController::class, 'approve']);
            Route::post('/cost-entries/{costEntry}/reject', [CostEntryController::class, 'reject']);
        });

        // Recursos
        Route::middleware('permission:operations.view')->get('/resources', [ResourceController::class, 'index']);
        Route::middleware('permission:operations.manage')->group(function () {
            Route::post('/resources', [ResourceController::class, 'store']);
            Route::post('/resources/{resource}/assign', [ResourceController::class, 'assign']);
        });

        // Documentos (Control → Documentos y la tarjeta de documentos de cada ficha)
        Route::middleware('permission:documents.view')->group(function () {
            Route::get('/documents', [DocumentController::class, 'index']);
            Route::get('/documents/options', [DocumentController::class, 'options']);
            Route::get('/documents/{document}', [DocumentController::class, 'show']);
            Route::get('/documents/{document}/download-url', [DocumentController::class, 'downloadUrl']);
        });
        Route::middleware('permission:documents.create')->group(function () {
            Route::post('/documents', [DocumentController::class, 'store']);
            Route::post('/documents/{document}/versions', [DocumentController::class, 'storeVersion']);
        });
        Route::middleware('permission:documents.manage')->group(function () {
            Route::put('/documents/{document}', [DocumentController::class, 'update']);
            Route::post('/documents/{document}/archive', [DocumentController::class, 'archive']);
        });

        // Finanzas: eventos facturables y comprobantes (sin envío a SUNAT todavía)
        Route::middleware('permission:billing.view')->group(function () {
            Route::get('/billable-events', [BillableEventController::class, 'index']);
            Route::get('/billable-events/options', [BillableEventController::class, 'options']);
            Route::get('/invoices', [InvoiceController::class, 'index']);
            Route::get('/invoices/summary', [InvoiceController::class, 'summary']);
            Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
        });
        Route::middleware('permission:billing.create')->group(function () {
            Route::post('/billable-events', [BillableEventController::class, 'store']);
            Route::post('/invoices/from-events', [InvoiceController::class, 'fromEvents']);
        });
        Route::middleware('permission:billing.manage')->group(function () {
            Route::post('/billable-events/{billableEvent}/cancel', [BillableEventController::class, 'cancel']);
            Route::post('/invoices/{invoice}/discard', [InvoiceController::class, 'discard']);
        });
        // Emitir y corregir es de quien responde por la facturación, no de quien prepara el borrador.
        Route::middleware('permission:billing.approve')->group(function () {
            Route::post('/invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
            Route::post('/invoices/{invoice}/credit-note', [InvoiceController::class, 'creditNote']);
            Route::post('/invoices/{invoice}/fiscal-retry', [InvoiceController::class, 'fiscalRetry']);
        });

        // Monedas y tipo de cambio. El vigente lo lee también quien cotiza en dólares.
        Route::get('/exchange-rates/current', [ExchangeRateController::class, 'current']);
        Route::middleware('permission:fiscal.view')->group(function () {
            Route::get('/exchange-rates', [ExchangeRateController::class, 'index']);
            Route::get('/exchange-rates/summary', [ExchangeRateController::class, 'summary']);
        });
        Route::middleware('permission:fiscal.manage')->group(function () {
            Route::post('/exchange-rates', [ExchangeRateController::class, 'store']);
            Route::post('/exchange-rates/sync', [ExchangeRateController::class, 'sync']);
        });

        // SIRE: el archivo plano del Registro de Ventas e Ingresos y del Registro de Compras.
        // Generarlo es de quien ve la facturación; cotejar el layout con la plantilla oficial es
        // de quien la configura, porque de eso depende lo que se presenta a la SUNAT.
        Route::prefix('sire')->group(function () {
            $sire = \App\Modules\Finance\Http\Controllers\SireController::class;
            Route::middleware('permission:fiscal.view')->group(function () use ($sire) {
                Route::get('/', [$sire, 'index']);
                Route::get('/preview', [$sire, 'preview']);
                Route::get('/download', [$sire, 'download']);
            });
            Route::middleware('permission:fiscal.manage')->post('/confirm/{book}', [$sire, 'confirm']);
        });

        // Facturación electrónica: configuración fiscal, series, contingencia y bajas
        Route::middleware('permission:fiscal.view')->group(function () {
            Route::get('/fiscal/summary', [FiscalController::class, 'summary']);
            Route::get('/fiscal/settings', [FiscalController::class, 'settings']);
            Route::get('/fiscal/contingency', [FiscalController::class, 'contingency']);
            Route::get('/fiscal/voids', [FiscalController::class, 'voids']);
        });
        // Configurar es aparte de registrar el tipo de cambio: cambia cómo emite toda la empresa.
        Route::middleware('permission:fiscal.configure')->group(function () {
            Route::put('/fiscal/settings', [FiscalController::class, 'updateSettings']);
            Route::put('/fiscal/series', [FiscalController::class, 'updateSeries']);
            Route::post('/fiscal/contingency/start', [FiscalController::class, 'startContingency']);
            Route::post('/fiscal/contingency/end', [FiscalController::class, 'endContingency']);
        });
        Route::middleware('permission:billing.manage')->put('/invoices/{invoice}/withholding', [InvoiceController::class, 'withholdingMode']);
        Route::middleware('permission:receivables.manage')->post('/invoices/{invoice}/withholding-receipt', [InvoiceController::class, 'withholdingReceipt']);
        Route::middleware('permission:billing.approve')->post('/invoices/{invoice}/void', [InvoiceController::class, 'void']);

        // Cuentas por cobrar
        // Cobranza automática, promesa de pago y estado de cuenta.
        $col = \App\Modules\Finance\Http\Controllers\CollectionController::class;
        Route::middleware('permission:receivables.view')->group(function () use ($col) {
            Route::get('/collection-rules', [$col, 'index']);
            Route::get('/collection-runs', [$col, 'runs']);
            Route::get('/receivables/statement', [$col, 'statement']);
        });
        Route::middleware('permission:receivables.manage')->group(function () use ($col) {
            Route::post('/collection-rules', [$col, 'store']);
            Route::post('/collection-rules/suggested', [$col, 'suggested']);
            Route::post('/collection-rules/run', [$col, 'run']);
            Route::put('/collection-rules/{collectionRule}', [$col, 'update']);
            Route::post('/receivables/{receivable}/promise', [$col, 'promise']);
            Route::delete('/receivables/{receivable}/promise', [$col, 'clearPromise']);
        });
        Route::middleware('permission:receivables.view')->group(function () {
            Route::get('/receivables', [ReceivableController::class, 'index']);
            Route::get('/receivables/summary', [ReceivableController::class, 'summary']);
            Route::get('/receivables/{receivable}', [ReceivableController::class, 'show']);
        });

        // Cobros
        Route::middleware('permission:payments.view')->group(function () {
            Route::get('/payments', [PaymentController::class, 'index']);
            Route::get('/payments/options', [PaymentController::class, 'options']);
            Route::get('/payments/refunds', [PaymentController::class, 'refunds']);
            Route::get('/payments/{payment}', [PaymentController::class, 'show']);
        });
        Route::middleware('permission:payments.create')->post('/payments', [PaymentController::class, 'store']);
        Route::middleware('permission:payments.manage')->post('/payments/{payment}/allocate', [PaymentController::class, 'allocate']);
        // Conciliar y reembolsar es de quien supervisa la caja, no de quien registra el cobro.
        Route::middleware('permission:payments.approve')->group(function () {
            Route::post('/payments/{payment}/reconcile', [PaymentController::class, 'reconcile']);
            Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund']);
        });

        // Pasarelas de pago del portal (Izipay, Mercado Pago, PayPal): su configuración y el
        // seguimiento de los intentos. El cobro que generan es uno normal, en Cobros.
        $gateways = \App\Modules\Finance\Http\Controllers\PaymentGatewayController::class;
        Route::middleware('permission:payment_gateways.view')->group(function () use ($gateways) {
            Route::get('/payment-gateways', [$gateways, 'index']);
            Route::get('/payment-gateways/intents', [$gateways, 'intents']);
        });
        Route::middleware('permission:payment_gateways.manage')->group(function () use ($gateways) {
            Route::put('/payment-gateways/{provider}', [$gateways, 'save']);
            Route::post('/payment-gateways/{provider}/activate', [$gateways, 'activate']);
            Route::post('/payment-gateways/{provider}/deactivate', [$gateways, 'deactivate']);
        });

        // Servicios recurrentes: instancias, ciclos y renovaciones
        Route::middleware('permission:recurring.view')->group(function () {
            Route::get('/recurring', [RecurringController::class, 'index']);
            Route::get('/recurring/summary', [RecurringController::class, 'summary']);
            Route::get('/recurring/{recurring}', [RecurringController::class, 'show']);
        });
        Route::middleware('permission:recurring.create')->post('/recurring/run-cycles', [RecurringController::class, 'runCycles']);
        Route::middleware('permission:recurring.manage')->group(function () {
            Route::post('/recurring/{recurring}/renew', [RecurringController::class, 'renew']);
            Route::post('/recurring/{recurring}/suspend', [RecurringController::class, 'suspend']);
            Route::post('/recurring/{recurring}/reactivate', [RecurringController::class, 'reactivate']);
            Route::post('/recurring/{recurring}/cancel', [RecurringController::class, 'cancel']);
        });

        // Bancos y caja: cuentas, movimientos, conciliación y caja chica
        Route::middleware('permission:treasury.view')->group(function () {
            Route::get('/bank-accounts', [TreasuryController::class, 'accounts']);
            Route::get('/bank-accounts/summary', [TreasuryController::class, 'summary']);
            Route::get('/bank-movements', [TreasuryController::class, 'movements']);
            Route::get('/bank-statements', [TreasuryController::class, 'reconciliation']);
            Route::get('/cash-expenses', [TreasuryController::class, 'cashExpenses']);
            Route::get('/cash-expenses/options', [TreasuryController::class, 'cashExpenseOptions']);
            Route::get('/bank-statements/{statement}/file-url', [TreasuryController::class, 'statementFile']);
            Route::get('/cash-counts', [TreasuryController::class, 'cashCounts']);
        });
        Route::middleware('permission:treasury.create')->group(function () {
            Route::post('/bank-transfers', [TreasuryController::class, 'transfer']);
            Route::post('/bank-accounts/{bankAccount}/refill', [TreasuryController::class, 'refill']);
            Route::get('/bank-accounts/{bankAccount}/statements/template', [TreasuryController::class, 'statementTemplate']);
            Route::post('/bank-accounts/{bankAccount}/statements/import', [TreasuryController::class, 'importStatement']);
            Route::post('/cash-expenses', [TreasuryController::class, 'storeCashExpense']);
            Route::post('/cash-counts', [TreasuryController::class, 'storeCashCount']);
        });
        // Crear cuentas y conciliar a mano es de quien responde por la tesorería.
        Route::middleware('permission:treasury.manage')->group(function () {
            Route::post('/bank-accounts', [TreasuryController::class, 'storeAccount']);
            Route::put('/bank-accounts/{bankAccount}', [TreasuryController::class, 'updateAccount']);
            Route::post('/bank-statement-lines/{line}/match', [TreasuryController::class, 'matchLine']);
            Route::post('/bank-statement-lines/{line}/resolve', [TreasuryController::class, 'resolveLine']);
            // Corregir la clasificación de un gasto ya registrado es de quien responde por la tesorería.
            Route::post('/cash-expenses/{cashExpense}/reclassify', [TreasuryController::class, 'reclassifyCashExpense']);
        });

        // Compras: órdenes de compra y su recepción
        Route::middleware('permission:purchases.view')->group(function () {
            Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
            Route::get('/purchase-orders/summary', [PurchaseOrderController::class, 'summary']);
            Route::get('/purchase-orders/options', [PurchaseOrderController::class, 'options']);
            Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show']);
        });
        Route::middleware('permission:purchases.create')->post('/purchase-orders', [PurchaseOrderController::class, 'store']);
        Route::middleware('permission:purchases.manage')->group(function () {
            Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
            Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit']);
            Route::post('/purchase-orders/{purchaseOrder}/reopen', [PurchaseOrderController::class, 'reopen']);
            Route::post('/purchase-orders/{purchaseOrder}/receipts', [PurchaseOrderController::class, 'receive']);
            Route::post('/purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'close']);
            Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel']);
        });
        // Aprobar es de otra persona que quien pide: permiso aparte.
        Route::middleware('permission:purchases.approve')->group(function () {
            Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve']);
            Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject']);
        });
        // Centros de costo: se dan de alta en Contabilidad y, rápido, desde los formularios de Compras.
        Route::middleware('permission:budgets.manage')->group(function () {
            Route::post('/cost-centers', [CostCenterController::class, 'store']);
            Route::put('/cost-centers/{costCenter}', [BudgetController::class, 'updateCenter']);
        });

        // Compras: comprobantes de proveedor, cuentas por pagar y pagos a proveedores
        Route::middleware('permission:payables.view')->group(function () {
            Route::get('/supplier-invoices', [SupplierInvoiceController::class, 'index']);
            Route::get('/supplier-invoices/summary', [SupplierInvoiceController::class, 'summary']);
            Route::get('/supplier-invoices/options', [SupplierInvoiceController::class, 'options']);
            Route::get('/supplier-invoices/{supplierInvoice}', [SupplierInvoiceController::class, 'show']);
            Route::get('/payables', [PayableController::class, 'index']);
            Route::get('/payables/summary', [PayableController::class, 'summary']);
            Route::get('/payables/{payable}', [PayableController::class, 'show']);
            Route::get('/supplier-payments', [PayableController::class, 'payments']);
            Route::get('/supplier-payments/{supplierPayment}', [PayableController::class, 'showPayment'])->whereUuid('supplierPayment');
        });
        Route::middleware('permission:payables.create')->post('/supplier-invoices', [SupplierInvoiceController::class, 'store']);
        Route::middleware('permission:payables.manage')->post('/supplier-invoices/{supplierInvoice}/void', [SupplierInvoiceController::class, 'void']);
        // Aprobar un comprobante compromete dinero: permiso aparte de registrar.
        Route::middleware('permission:payables.approve')->group(function () {
            Route::post('/supplier-invoices/{supplierInvoice}/approve', [SupplierInvoiceController::class, 'approve']);
            Route::post('/supplier-invoices/{supplierInvoice}/reject', [SupplierInvoiceController::class, 'reject']);
        });
        // Pagar saca el dinero: es de otra persona que quien aprueba el gasto.
        Route::middleware('permission:payables.pay')->group(function () {
            Route::get('/supplier-payments/options', [PayableController::class, 'paymentOptions']);
            Route::post('/supplier-payments', [PayableController::class, 'pay']);
            Route::post('/supplier-payments/{supplierPayment}/reverse', [PayableController::class, 'reversePayment']);
        });

        // Lotes de pago a proveedores (Telecrédito BCP, BBVA, etc.)
        Route::middleware('permission:payment_batches.view')->group(function () {
            Route::get('/payment-batches', [PaymentBatchController::class, 'index']);
            Route::get('/payment-batches/{paymentBatch}', [PaymentBatchController::class, 'show'])->whereUuid('paymentBatch');
            Route::get('/payment-batches/{paymentBatch}/file', [PaymentBatchController::class, 'downloadFile'])->whereUuid('paymentBatch');
        });
        Route::middleware('permission:payment_batches.create')->group(function () {
            Route::get('/payment-batches/options', [PaymentBatchController::class, 'options']);
            Route::post('/payment-batches', [PaymentBatchController::class, 'store']);
            Route::post('/payment-batches/{paymentBatch}/submit', [PaymentBatchController::class, 'submit'])->whereUuid('paymentBatch');
            Route::delete('/payment-batches/{paymentBatch}', [PaymentBatchController::class, 'destroy'])->whereUuid('paymentBatch');
        });
        Route::middleware('permission:payment_batches.approve')->group(function () {
            Route::post('/payment-batches/{paymentBatch}/approve', [PaymentBatchController::class, 'approve'])->whereUuid('paymentBatch');
            Route::post('/payment-batches/{paymentBatch}/reject', [PaymentBatchController::class, 'reject'])->whereUuid('paymentBatch');
        });
        Route::middleware('permission:payment_batches.confirm')->group(function () {
            Route::post('/payment-batches/{paymentBatch}/confirm', [PaymentBatchController::class, 'confirm'])->whereUuid('paymentBatch');
        });

        // Integración contable (D-43): hechos contables enviados al SaaS contable. Va en paralelo
        // a la contabilidad interna de abajo; la empresa decide con cuál se queda.
        $accountingSync = \App\Modules\Accounting\Http\Controllers\AccountingSyncController::class;
        Route::prefix('accounting-sync')->group(function () use ($accountingSync) {
            Route::middleware('permission:accounting_sync.view')->group(function () use ($accountingSync) {
                Route::get('/connection', [$accountingSync, 'status']);
                Route::get('/events', [$accountingSync, 'events']);
                Route::get('/mapping', [$accountingSync, 'mapping']);
            });
            Route::middleware('permission:accounting_sync.manage')->group(function () use ($accountingSync) {
                Route::put('/connection', [$accountingSync, 'saveConnection']);
                Route::post('/connection/activate', [$accountingSync, 'activate']);
                Route::post('/connection/deactivate', [$accountingSync, 'deactivate']);
                Route::put('/mapping', [$accountingSync, 'updateMapping']);
                Route::post('/events/{fact}/resend', [$accountingSync, 'resend'])->whereUuid('fact');
            });
        });

        // Contabilidad: exportar los asientos al sistema del estudio contable del cliente (CONCAR,
        // CONTASIS, SISCONT). Va antes del bloque de abajo porque descargar es su propio permiso:
        // ver los asientos en pantalla no es lo mismo que sacarlos del sistema.
        Route::prefix('ledger-export')->group(function () {
            $ledgerExport = \App\Modules\Accounting\Http\Controllers\LedgerExportController::class;
            Route::middleware('permission:accounting.view')->group(function () use ($ledgerExport) {
                Route::get('/', [$ledgerExport, 'index']);
                Route::get('/preview', [$ledgerExport, 'preview']);
            });
            Route::middleware('permission:accounting.export')->get('/download', [$ledgerExport, 'download']);
            Route::middleware('permission:accounting.manage')->put('/formats/{preset}', [$ledgerExport, 'saveFormat']);
        });

        // Contabilidad: libro diario, mayor y balance, estados financieros, plan de cuentas y periodos
        Route::middleware('permission:accounting.view')->group(function () {
            Route::get('/journal-entries', [JournalController::class, 'index']);
            Route::get('/journal-entries/summary', [JournalController::class, 'summary']);
            Route::get('/journal-entries/options', [JournalController::class, 'options']);
            // Solo un id: /journal-entries/template es la plantilla de importación.
            Route::get('/journal-entries/{entry}', [JournalController::class, 'show'])->whereUuid('entry');
            Route::get('/ledger/trial-balance', [LedgerController::class, 'trialBalance']);
            Route::get('/ledger/accounts/{code}', [LedgerController::class, 'account']);
            Route::get('/financial-statements', [LedgerController::class, 'statements']);
            Route::get('/accounting-accounts', [ChartController::class, 'accounts']);
            Route::get('/accounting-rules', [ChartController::class, 'rules']);
            Route::get('/accounting-periods', [ChartController::class, 'periods']);
            Route::get('/accounting-years', [FiscalYearController::class, 'index']);
        });
        Route::middleware('permission:accounting.create')->group(function () {
            Route::post('/journal-entries', [JournalController::class, 'store']);
            Route::get('/journal-entries/template', [JournalController::class, 'importTemplate']);
            Route::post('/journal-entries/import', [JournalController::class, 'import'])->middleware('permission:imports.create');
        });
        Route::middleware('permission:accounting.manage')->group(function () {
            Route::post('/accounting-accounts', [ChartController::class, 'storeAccount']);
            Route::put('/accounting-accounts/{account}', [ChartController::class, 'updateAccount']);
        });
        // Extornar y cerrar periodos es de quien responde por la contabilidad, no de quien registra.
        Route::middleware('permission:accounting.approve')->group(function () {
            Route::post('/journal-entries/{entry}/reverse', [JournalController::class, 'reverse']);
            Route::post('/accounting-periods/{period}/close', [ChartController::class, 'closePeriod']);
            Route::post('/accounting-periods/{period}/reopen', [ChartController::class, 'reopenPeriod']);
            Route::post('/accounting-years/{year}/close', [FiscalYearController::class, 'close']);
            Route::post('/accounting-years/{year}/reopen', [FiscalYearController::class, 'reopen']);
        });

        // Centros de costo y presupuestos
        Route::middleware('permission:budgets.view')->group(function () {
            Route::get('/budgets/execution', [BudgetController::class, 'execution']);
            Route::get('/budgets/options', [BudgetController::class, 'options']);
            Route::get('/cost-centers/{costCenter}/budget', [BudgetController::class, 'center']);
        });
        Route::middleware('permission:budgets.manage')->group(function () {
            Route::post('/budgets', [BudgetController::class, 'store']);
            Route::put('/budgets/{budget}/lines', [BudgetController::class, 'saveLine']);
            Route::post('/budgets/{budget}/reopen', [BudgetController::class, 'reopen']);
        });
        Route::middleware('permission:budgets.approve')->group(function () {
            Route::post('/budgets/{budget}/approve', [BudgetController::class, 'approve']);
            Route::post('/budgets/{budget}/close', [BudgetController::class, 'close']);
        });

        // Soporte: tickets y SLA. Las rutas anteriores /support-tickets se reemplazaron por estas.
        Route::middleware('permission:tickets.view')->group(function () {
            Route::get('/tickets', [SupportTicketController::class, 'index']);
            Route::get('/tickets/summary', [SupportTicketController::class, 'summary']);
            Route::get('/tickets/options', [SupportTicketController::class, 'options']);
            Route::get('/tickets/{ticket}', [SupportTicketController::class, 'show']);
        });
        Route::middleware('permission:tickets.create')->post('/tickets', [SupportTicketController::class, 'store']);
        Route::middleware('permission:tickets.manage')->group(function () {
            Route::post('/tickets/{ticket}/triage', [SupportTicketController::class, 'triage']);
            Route::post('/tickets/{ticket}/assign', [SupportTicketController::class, 'assign']);
            Route::post('/tickets/{ticket}/comments', [SupportTicketController::class, 'comment']);
            Route::post('/tickets/{ticket}/start', [SupportTicketController::class, 'start']);
            Route::post('/tickets/{ticket}/wait', [SupportTicketController::class, 'wait']);
            Route::post('/tickets/{ticket}/resume', [SupportTicketController::class, 'resume']);
            Route::post('/tickets/{ticket}/resolve', [SupportTicketController::class, 'resolve']);
            Route::post('/tickets/{ticket}/close', [SupportTicketController::class, 'close']);
            Route::post('/tickets/{ticket}/reopen', [SupportTicketController::class, 'reopen']);
        });
        // Escalar sube la prioridad y acorta el plazo: permiso aparte de atender.
        Route::middleware('permission:tickets.approve')->post('/tickets/{ticket}/escalate', [SupportTicketController::class, 'escalate']);
        // Crear la OT del ticket pide ver el ticket y crear órdenes de trabajo.
        Route::middleware(['permission:tickets.view', 'permission:work_orders.create'])
            ->post('/tickets/{ticket}/work-order', [SupportTicketController::class, 'createWorkOrder']);

        // Soporte: reclamos de garantía
        Route::middleware('permission:warranty.view')->group(function () {
            Route::get('/warranty-claims', [WarrantyClaimController::class, 'index']);
            Route::get('/warranty-claims/options', [WarrantyClaimController::class, 'options']);
            Route::get('/warranty-claims/{claim}', [WarrantyClaimController::class, 'show']);
        });
        Route::middleware('permission:warranty.create')->post('/warranty-claims', [WarrantyClaimController::class, 'store']);
        Route::middleware('permission:warranty.manage')->group(function () {
            Route::post('/warranty-claims/{claim}/check-coverage', [WarrantyClaimController::class, 'coverage']);
            Route::post('/warranty-claims/{claim}/resolve', [WarrantyClaimController::class, 'resolve']);
        });
        Route::middleware('permission:warranty.approve')->group(function () {
            Route::post('/warranty-claims/{claim}/approve', [WarrantyClaimController::class, 'approve']);
            Route::post('/warranty-claims/{claim}/reject', [WarrantyClaimController::class, 'reject']);
        });

        // Administración: calendario laboral y SLA
        Route::middleware('permission:sla.view')->get('/sla-settings', [SlaSettingsController::class, 'show']);
        Route::middleware('permission:sla.manage')->group(function () {
            Route::put('/sla-settings/calendar', [SlaSettingsController::class, 'updateCalendar']);
            Route::put('/sla-settings/policies', [SlaSettingsController::class, 'updatePolicies']);
            Route::post('/sla-settings/holidays', [SlaSettingsController::class, 'addHoliday']);
            Route::delete('/sla-settings/holidays/{holiday}', [SlaSettingsController::class, 'removeHoliday']);
        });

        // Control: Reportes (plan base). Cada reporte pide además el permiso de su módulo.
        Route::middleware('permission:reports.view')->group(function () {
            Route::get('/reports', [ReportController::class, 'index']);
            Route::get('/reports/{report}', [ReportController::class, 'show']);
        });

        // Administración: Seguridad y aislamiento. Ver y probar, quien ve la auditoría; la política, quien administra la empresa.
        Route::middleware('permission:audit.view')->group(function () {
            Route::get('/security', [\App\Http\Controllers\SecurityController::class, 'show']);
            Route::post('/security/isolation-probe', [\App\Http\Controllers\SecurityController::class, 'probe'])->middleware('throttle:6,1,isolation-probe');
        });
        Route::middleware('permission:tenant.manage')->put('/security/policy', [\App\Http\Controllers\SecurityController::class, 'updatePolicy']);

        // Administración: Notificaciones (plan base): plantillas por evento, bitácora de envíos y canales.
        Route::middleware('permission:messaging.view')->group(function () {
            Route::get('/messaging', [\App\Http\Controllers\MessagingController::class, 'show']);
            Route::get('/outgoing-messages', [\App\Http\Controllers\MessagingController::class, 'messages']);
            Route::get('/outgoing-messages/{message}', [\App\Http\Controllers\MessagingController::class, 'message']);
        });
        Route::middleware('permission:messaging.manage')->group(function () {
            Route::put('/message-templates/{event}', [\App\Http\Controllers\MessagingController::class, 'updateTemplate']);
            Route::post('/message-templates/{event}/reset', [\App\Http\Controllers\MessagingController::class, 'resetTemplate']);
            Route::put('/messaging/channels', [\App\Http\Controllers\MessagingController::class, 'updateChannels']);
            Route::post('/outgoing-messages/{message}/retry', [\App\Http\Controllers\MessagingController::class, 'retry'])->middleware('throttle:30,1,message-retry');
        });

        // Administración: Importación masiva (plan base). Validar e importar van a la ruta de cada entidad.
        Route::middleware('permission:imports.view')->group(function () {
            Route::get('/imports', [\App\Http\Controllers\ImportController::class, 'index']);
            Route::get('/import-jobs', [\App\Http\Controllers\ImportController::class, 'jobs']);
            Route::get('/import-jobs/{job}', [\App\Http\Controllers\ImportController::class, 'show']);
        });

        // Control: Workflows (plan base). Las reglas no se borran: se desactivan.
        Route::middleware('permission:workflows.view')->group(function () {
            Route::get('/workflows', [WorkflowController::class, 'index']);
            Route::get('/workflow-runs', [WorkflowController::class, 'runs']);
        });
        Route::middleware('permission:workflows.manage')->group(function () {
            Route::post('/workflows', [WorkflowController::class, 'store']);
            Route::put('/workflows/{workflow}', [WorkflowController::class, 'update']);
            Route::post('/workflows/{workflow}/toggle', [WorkflowController::class, 'toggle']);
        });

        // Personal (módulo PERSONAL): trabajadores y puestos, ausencias, envío a planilla y conexión con el SaaS de RRHH.
        Route::middleware('module:PERSONAL')->prefix('hr')->group(function () {
            $employees = \App\Modules\Personal\Http\Controllers\EmployeeController::class;
            $leaves = \App\Modules\Personal\Http\Controllers\LeaveController::class;
            $exports = \App\Modules\Personal\Http\Controllers\PayrollExportController::class;
            $sync = \App\Modules\Personal\Http\Controllers\HrSyncController::class;

            Route::middleware('permission:employees.view')->group(function () use ($employees) {
                Route::get('/employees', [$employees, 'index']);
                Route::get('/employees/options', [$employees, 'options']);
                Route::get('/employees/{employee}', [$employees, 'show']);
                Route::get('/positions', [$employees, 'positions']);
            });
            Route::middleware('permission:employees.create')->group(function () use ($employees) {
                Route::post('/employees', [$employees, 'store']);
                Route::post('/positions', [$employees, 'storePosition']);
            });
            Route::middleware('permission:employees.manage')->group(function () use ($employees) {
                Route::put('/employees/{employee}', [$employees, 'update']);
                Route::post('/employees/{employee}/terminate', [$employees, 'terminate']);
                Route::post('/employees/{employee}/reinstate', [$employees, 'reinstate']);
                Route::put('/positions/{position}', [$employees, 'updatePosition']);
            });

            Route::middleware('permission:leaves.view')->group(function () use ($leaves) {
                Route::get('/leaves', [$leaves, 'index']);
                Route::get('/leaves/calendar', [$leaves, 'calendar']);
                Route::get('/leaves/options', [$leaves, 'options']);
                Route::get('/leave-types', [$leaves, 'types']);
            });
            Route::middleware('permission:leaves.create')->group(function () use ($leaves) {
                Route::post('/leaves', [$leaves, 'store']);
                // Anular: quien gestiona ausencias, o quien la pidió mientras siga solicitada (se revisa adentro).
                Route::post('/leaves/{leave}/cancel', [$leaves, 'cancel']);
            });
            Route::middleware('permission:leaves.approve')->group(function () use ($leaves) {
                Route::post('/leaves/{leave}/approve', [$leaves, 'approve']);
                Route::post('/leaves/{leave}/reject', [$leaves, 'reject']);
            });
            Route::middleware('permission:leaves.manage')->group(function () use ($leaves) {
                Route::post('/leave-types', [$leaves, 'storeType']);
                Route::put('/leave-types/{type}', [$leaves, 'updateType']);
            });

            Route::middleware('permission:hr_sync.view')->group(function () use ($exports, $sync) {
                Route::get('/payroll-exports', [$exports, 'index']);
                Route::get('/payroll-exports/preview', [$exports, 'preview']);
                Route::get('/payroll-exports/{export}', [$exports, 'show']);
                Route::get('/sync/status', [$sync, 'status']);
                Route::get('/sync/runs', [$sync, 'runs']);
                Route::get('/sync/unmatched', [$sync, 'unmatched']);
                Route::get('/sync/events', [$sync, 'events']);
            });
            Route::middleware('permission:hr_sync.export')->get('/payroll-exports/{export}/file', [$exports, 'file']);
            Route::middleware('permission:hr_sync.create')->post('/payroll-exports', [$exports, 'store']);
            Route::middleware('permission:hr_sync.manage')->group(function () use ($exports, $sync) {
                Route::post('/payroll-exports/{export}/send', [$exports, 'send']);
                Route::put('/sync/connection', [$sync, 'saveConnection']);
                Route::post('/sync/connection/rotate', [$sync, 'rotateSecret']);
                Route::post('/sync/unmatched/{item}/resolve', [$sync, 'resolve']);
                Route::post('/sync/events/{event}/retry', [$sync, 'retry']);
            });
            Route::middleware(['permission:hr_sync.approve', 'throttle:10,1,hr-sync'])->group(function () use ($sync) {
                Route::post('/sync/activate', [$sync, 'activate']);
                Route::post('/sync/deactivate', [$sync, 'deactivate']);
                Route::post('/sync/full-resync', [$sync, 'resync']);
            });
        });

        // Control: Integraciones (módulo INTEGRACIONES). Los webhooks no se borran: se desactivan.
        Route::middleware('permission:integrations.view')->group(function () {
            Route::get('/integrations', [IntegrationController::class, 'index']);
            Route::get('/integration-deliveries', [IntegrationController::class, 'deliveries']);
            Route::get('/integration-deliveries/{delivery}', [IntegrationController::class, 'delivery']);
        });
        Route::middleware('permission:integrations.manage')->group(function () {
            Route::post('/integrations/webhooks', [IntegrationController::class, 'store']);
            Route::put('/integrations/webhooks/{endpoint}', [IntegrationController::class, 'update']);
            Route::post('/integrations/webhooks/{endpoint}/toggle', [IntegrationController::class, 'toggle']);
            Route::post('/integrations/webhooks/{endpoint}/rotate', [IntegrationController::class, 'rotate']);
            Route::post('/integrations/webhooks/{endpoint}/test', [IntegrationController::class, 'test'])->middleware('throttle:10,1,webhook-test');
            Route::post('/integration-deliveries/{delivery}/retry', [IntegrationController::class, 'retry']);
        });

        // Control: Credential Vault (plan base). Cada acción es un permiso distinto.
        Route::middleware('permission:credentials.view')->group(function () {
            Route::get('/credentials', [CredentialController::class, 'index']);
            Route::get('/credentials/{credential}', [CredentialController::class, 'show']);
            Route::get('/credentials/{credential}/history', [CredentialController::class, 'history']);
        });
        Route::middleware('permission:credentials.manage')->group(function () {
            Route::post('/credentials', [CredentialController::class, 'store']);
            Route::post('/credentials/{credential}/rotate', [CredentialController::class, 'rotate']);
        });
        Route::middleware(['permission:credentials.use', 'throttle:30,1,vault'])->post('/credentials/{credential}/use', [CredentialController::class, 'use']);
        Route::middleware(['permission:credentials.reveal', 'throttle:30,1,vault'])->post('/credentials/{credential}/reveal', [CredentialController::class, 'reveal']);
        Route::middleware('permission:credentials.delete')->post('/credentials/{credential}/revoke', [CredentialController::class, 'revoke']);

        // CRM - protegido por permiso Y por el switch ON/OFF del tenant
        // Antes de /crm/leads/{lead}: la plantilla no es un lead.
        Route::middleware(['module:crm', 'permission:leads.manage'])->get('/crm/leads/template', [CrmLeadController::class, 'importTemplate']);
        Route::middleware(['module:crm', 'permission:leads.view'])->group(function () {
            Route::get('/crm/leads', [CrmLeadController::class, 'index']);
            Route::get('/crm/leads/summary', [CrmLeadController::class, 'summary']);
            Route::get('/crm/leads/options', [CrmLeadController::class, 'options']);
            Route::get('/crm/leads/{lead}', [CrmLeadController::class, 'show']);
        });
        Route::middleware(['module:crm', 'permission:leads.manage'])->group(function () {
            Route::post('/crm/leads', [CrmLeadController::class, 'store']);
            Route::post('/crm/leads/import', [CrmLeadController::class, 'import'])->middleware('permission:imports.create');
            Route::put('/crm/leads/{lead}', [CrmLeadController::class, 'update']);
            Route::post('/crm/leads/{lead}/contact', [CrmLeadController::class, 'contact']);
            Route::post('/crm/leads/{lead}/qualify', [CrmLeadController::class, 'qualify']);
            Route::post('/crm/leads/{lead}/disqualify', [CrmLeadController::class, 'disqualify']);
            // Desconectado (2026-10-08): convertía el lead en cliente sin buscar duplicados. El cliente
            // se crea o se reutiliza al convertir la oportunidad ganada (/crm/opportunities/{id}/convert).
            // Route::post('/crm/leads/{lead}/convert', [CrmLeadController::class, 'convert']);
        });

        // Pipeline de oportunidades
        // Actividades comerciales (respetan el alcance del rol)
        Route::middleware(['module:crm', 'permission:activities.view'])->group(function () {
            Route::get('/crm/activities', [CrmActivityController::class, 'index']);
            Route::get('/crm/activities/summary', [CrmActivityController::class, 'summary']);
            Route::get('/crm/activities/options', [CrmActivityController::class, 'options']);
        });
        Route::middleware(['module:crm', 'permission:activities.manage'])->group(function () {
            Route::post('/crm/activities', [CrmActivityController::class, 'store']);
            Route::put('/crm/activities/{activity}', [CrmActivityController::class, 'update']);
            Route::post('/crm/activities/{activity}/toggle', [CrmActivityController::class, 'toggle']);
        });

        // Campañas y sus miembros
        Route::middleware(['module:crm', 'permission:campaigns.view'])->group(function () {
            Route::get('/crm/campaigns', [CrmCampaignController::class, 'index']);
            Route::get('/crm/campaigns/summary', [CrmCampaignController::class, 'summary']);
            Route::get('/crm/campaigns/{campaign}', [CrmCampaignController::class, 'show']);
        });
        Route::middleware(['module:crm', 'permission:campaigns.manage'])->group(function () {
            Route::post('/crm/campaigns', [CrmCampaignController::class, 'store']);
            Route::put('/crm/campaigns/{campaign}', [CrmCampaignController::class, 'update']);
            Route::post('/crm/campaigns/{campaign}/launch', [CrmCampaignController::class, 'launch']);
            Route::post('/crm/campaigns/{campaign}/complete', [CrmCampaignController::class, 'complete']);
            Route::post('/crm/campaigns/{campaign}/cancel', [CrmCampaignController::class, 'cancel']);
            Route::post('/crm/campaigns/{campaign}/members', [CrmCampaignController::class, 'addMember']);
            Route::post('/crm/campaigns/{campaign}/members/{member}/exclude', [CrmCampaignController::class, 'excludeMember']);
        });

        // Puntuación de leads: verla pide ver leads; cambiarla es un permiso propio
        Route::middleware(['module:crm', 'permission:leads.view'])->get('/crm/scoring', [CrmScoringController::class, 'show']);
        Route::middleware(['module:crm', 'permission:scoring.manage'])->group(function () {
            Route::put('/crm/scoring/rules', [CrmScoringController::class, 'updateRules']);
            Route::post('/crm/scoring/rescore', [CrmScoringController::class, 'rescore']);
        });

        Route::middleware(['module:crm', 'permission:opportunities.view'])->group(function () {
            Route::get('/crm/opportunities', [CrmOpportunityController::class, 'index']);
            Route::get('/crm/opportunities/summary', [CrmOpportunityController::class, 'summary']);
            Route::get('/crm/opportunities/options', [CrmOpportunityController::class, 'options']);
            Route::get('/crm/opportunities/{opportunity}', [CrmOpportunityController::class, 'show']);
        });
        Route::middleware(['module:crm', 'permission:opportunities.manage'])->group(function () {
            // Calificar un lead y crear su oportunidad.
            Route::post('/crm/leads/{lead}/opportunity', [CrmLeadController::class, 'createOpportunity']);
            Route::post('/crm/opportunities', [CrmOpportunityController::class, 'store']);
            Route::put('/crm/opportunities/{opportunity}', [CrmOpportunityController::class, 'update']);
            Route::post('/crm/opportunities/{opportunity}/stage', [CrmOpportunityController::class, 'moveStage']);
            Route::post('/crm/opportunities/{opportunity}/win', [CrmOpportunityController::class, 'win']);
            Route::post('/crm/opportunities/{opportunity}/lose', [CrmOpportunityController::class, 'lose']);
            Route::post('/crm/opportunities/{opportunity}/convert', [CrmOpportunityController::class, 'convert']);
        });

        // Rutas de prueba de permisos: solo en desarrollo y en las pruebas automáticas.
        if (app()->environment('local', 'testing')) {
            Route::middleware('permission:users.view')->get('/test/users-permission', function () {
                return response()->json(['message' => 'Tienes permiso para ver usuarios.']);
            });

            // Requiere un permiso que tu usuario NO tiene
            Route::middleware('permission:system.admin')->get('/test/no-permission', function () {
                return response()->json(['message' => 'No deberías poder ver esto.']);
            });
        }
    });

    Route::middleware(['auth:sanctum', 'super.admin'])->prefix('superadmin')->group(function () {
        // Panel de la consola: solo totales de plataforma, leídos con el usuario de base de la consola.
        Route::get('/dashboard', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController::class, 'show']);
        Route::post('/dashboard/exports', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformDashboardController::class, 'export'])->middleware('throttle:30,1,platform-export');

        // Gestión de Planes SaaS (CRUD completo)
        Route::get('/plans', [SaasPlanController::class, 'adminIndex']);
        Route::post('/plans', [SaasPlanController::class, 'store']);
        Route::put('/plans/{id}', [SaasPlanController::class, 'update']);
        Route::delete('/plans/{id}', [SaasPlanController::class, 'destroy']);

        // Catálogo de módulos del ERP (ventana de planes y fichas)
        Route::get('/modules', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'modules']);

        // Tenants / Empresas: lista, ficha, aprovisionar, estado, plan, módulos e invitación
        Route::get('/tenants', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'index']);
        Route::get('/tenants/options', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'options']);
        Route::post('/tenants', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'store'])->middleware('throttle:20,1,platform-provision');
        Route::get('/tenants/{tenant}', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'show']);
        Route::post('/tenants/{tenant}/transitions', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'transition']);
        Route::put('/tenants/{tenant}/plan', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'changePlan']);
        Route::delete('/tenants/{tenant}/plan', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'removePlan']);
        Route::post('/tenants/{tenant}/extend-subscription', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'extendSubscription']);
        Route::put('/tenants/{tenant}/login-slug', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'updateLoginSlug']);
        Route::post('/tenants/{tenant}/login-link', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'sendLoginLink'])->middleware('throttle:10,1,platform-login-link');
        Route::post('/tenants/{tenant}/supervise', [\App\Http\Controllers\SupervisionController::class, 'start'])->whereUuid('tenant')->middleware('throttle:10,1,platform-supervise');
        Route::post('/tenants/{tenant}/apply-plan-modules', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'applyPlanModules']);
        Route::post('/tenants/{tenant}/admins/{user}/invitation', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformTenantController::class, 'resendInvitation'])->middleware('throttle:10,1,platform-invite');

        // Suscripciones de todas las empresas
        Route::get('/subscriptions', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformAuditController::class, 'subscriptions']);

        // Respaldo y mantenimiento: estado del servidor, respaldos, copias de las empresas y caché.
        Route::get('/maintenance', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController::class, 'show']);

        // Errores del sistema: fallas de la API, las pantallas y las tareas, y a quién avisar por correo.
        Route::get('/errors', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'index']);
        Route::put('/errors/settings', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'updateSettings']);
        Route::post('/errors/test-mail', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'testMail'])->middleware('throttle:5,10,platform-errors-mail');
        Route::get('/errors/{error}', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'show'])->whereUuid('error');
        Route::put('/errors/{error}', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformErrorController::class, 'update'])->whereUuid('error');

        // Asistente de la consola (Alt+K): solo datos de control de la plataforma.
        Route::get('/assistant', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformAssistantController::class, 'index']);
        Route::post('/assistant/ask', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformAssistantController::class, 'ask'])->middleware('throttle:30,1,platform-assistant');
        Route::put('/maintenance/settings', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController::class, 'updateSettings']);
        Route::put('/maintenance/restore-requests/{restore}', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController::class, 'updateRestore'])
            ->whereUuid('restore')->middleware('throttle:30,1,platform-restore');
        Route::post('/maintenance/clear-cache', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformMaintenanceController::class, 'clearCache'])->middleware('throttle:5,1,platform-cache');

        // Configuración global de la plataforma (soporte, canales, etc.)
        Route::get('/settings', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformSettingsController::class, 'show']);
        Route::put('/settings', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformSettingsController::class, 'update']);
        Route::put('/landing-blocks', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingBlocksController::class, 'update']);
        // Landing → Secciones: secciones por modelo (borrador / publicado), textos fijos y vista previa.
        Route::prefix('landing')->group(function () {
            $landing = \App\Modules\Subscription\Http\Controllers\SuperAdmin\LandingSectionsController::class;
            Route::get('/sections', [$landing, 'index']);
            Route::post('/sections', [$landing, 'store'])->middleware('throttle:30,1,landing-sections');
            Route::put('/sections/{section}', [$landing, 'update']);
            Route::delete('/sections/{section}', [$landing, 'destroy']);
            Route::post('/sections/{section}/publish', [$landing, 'publish']);
            Route::post('/sections/{section}/unpublish', [$landing, 'unpublish']);
            Route::post('/sections/{section}/discard', [$landing, 'discard']);
            Route::post('/sections/{section}/duplicate', [$landing, 'duplicate'])->middleware('throttle:30,1,landing-sections');
            Route::post('/images', [$landing, 'uploadImage'])->middleware('throttle:30,1,landing-upload');
            Route::put('/texts', [$landing, 'saveTexts']);
            Route::post('/texts/publish', [$landing, 'publishTexts']);
            Route::post('/texts/discard', [$landing, 'discardTexts']);
            Route::get('/preview', [$landing, 'preview']);
            Route::post('/publish', [$landing, 'publishAll']);
            Route::post('/discard', [$landing, 'discardAll']);
        });
        // Libro de Reclamaciones: bandeja y respuesta.
        Route::prefix('complaints')->group(function () {
            $book = \App\Modules\Subscription\Http\Controllers\ComplaintsBookController::class;
            Route::get('/', [$book, 'index']);
            Route::get('/{sheet}', [$book, 'show']);
            Route::post('/{sheet}/respond', [$book, 'respond']);
            Route::post('/{sheet}/resend', [$book, 'resend'])->middleware('throttle:10,1,complaints-resend');
        });
        // Casos de clientes del bloque «Casos» de la landing.
        Route::prefix('landing-cases')->group(function () {
            $cases = \App\Modules\Subscription\Http\Controllers\LandingCaseController::class;
            Route::get('/', [$cases, 'index']);
            Route::post('/', [$cases, 'store']);
            Route::put('/{case}', [$cases, 'update']);
            Route::delete('/{case}', [$cases, 'destroy']);
        });
        // Solicitudes de demo de la landing: bandeja y seguimiento.
        Route::get('/demo-requests', [\App\Modules\Subscription\Http\Controllers\DemoRequestController::class, 'index']);
        Route::put('/demo-requests/{demo}', [\App\Modules\Subscription\Http\Controllers\DemoRequestController::class, 'update'])->middleware('throttle:60,1,demo-requests-update');
        // Blog de la landing y suscriptores del boletín.
        // Documentos legales: versiones, revisión legal y aceptaciones del registro.
        Route::prefix('legal')->group(function () {
            $legal = \App\Modules\Subscription\Http\Controllers\SuperAdmin\LegalDocumentsController::class;
            $pages = 'terminos|privacidad|cookies|nivel-de-servicio';
            Route::get('/versions/{document}', [$legal, 'show'])->whereUuid('document');
            Route::put('/versions/{document}', [$legal, 'update'])->whereUuid('document');
            Route::delete('/versions/{document}', [$legal, 'destroy'])->whereUuid('document');
            Route::post('/versions/{document}/publish', [$legal, 'publish'])->whereUuid('document');
            Route::post('/versions/{document}/reviewed', [$legal, 'reviewed'])->whereUuid('document');
            Route::get('/{page}', [$legal, 'index'])->where('page', $pages);
            Route::post('/{page}/versions', [$legal, 'store'])->where('page', $pages);
            Route::get('/{page}/acceptances', [$legal, 'acceptances'])->where('page', $pages);
        });

        Route::prefix('blog')->group(function () {
            $blog = \App\Modules\Subscription\Http\Controllers\SuperAdmin\BlogController::class;
            Route::get('/posts', [$blog, 'index']);
            Route::post('/posts', [$blog, 'store']);
            Route::get('/posts/{post}', [$blog, 'show']);
            Route::put('/posts/{post}', [$blog, 'update']);
            Route::delete('/posts/{post}', [$blog, 'destroy']);
            Route::post('/posts/{post}/publish', [$blog, 'publish']);
            Route::post('/posts/{post}/unpublish', [$blog, 'unpublish']);
            Route::post('/images', [$blog, 'uploadImage'])->middleware('throttle:30,1,blog-upload');
            Route::get('/subscribers', [$blog, 'subscribers']);
        });

        // Auditoría de plataforma (acciones del super admin)
        Route::get('/audit', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformAuditController::class, 'index']);
        Route::get('/audit/options', [\App\Modules\Subscription\Http\Controllers\SuperAdmin\PlatformAuditController::class, 'options']);

        // Usuarios Super Administrador de la plataforma
        Route::prefix('users')->group(function () {
            $users = \App\Modules\Subscription\Http\Controllers\SuperAdmin\SuperAdminUserController::class;
            Route::get('/', [$users, 'index']);
            Route::post('/', [$users, 'store'])->middleware('throttle:10,1,platform-superadmin-invite');
            Route::post('/{user}/resend-invitation', [$users, 'resendInvitation'])->middleware('throttle:10,1,platform-superadmin-invite');
            Route::post('/{user}/revoke', [$users, 'revoke']);
            Route::post('/{user}/mfa', [$users, 'mfa'])->middleware('throttle:10,1,platform-superadmin-mfa');
            Route::post('/{user}/reactivate', [$users, 'reactivate'])->middleware('throttle:10,1,platform-superadmin-invite');
        });
    });

    // Activar la invitación al portal (sin sesión): código del correo + contraseña.
    Route::post('/portal/activate', [PortalController::class, 'activate'])->middleware('throttle:10,1,portal-activate');

    // Portal del cliente: su propio contexto (portal.user); nunca pasa por tenant.context.
    // portal.section:seccion exige el portal activo en la empresa y la sección en el rol del portal.
    Route::prefix('portal')->middleware(['auth:sanctum', 'portal.user', 'subscription.writable', 'idempotency', 'record.version'])->group(function () {
        Route::get('/me', [PortalController::class, 'me']);
        // La marca de la empresa, para la barra del portal y sus documentos.
        Route::get('/branding', [\App\Http\Controllers\BrandingController::class, 'show']);
        Route::post('/me/password', [\App\Http\Controllers\Auth\AuthController::class, 'changePassword'])->middleware('throttle:5,1,password');
        Route::middleware('portal.section:home')->get('/home', [PortalController::class, 'home']);
        // Avisos al celular (Web Push): cada persona los activa o desactiva en su propio celular.
        Route::get('/push', [\App\Modules\Portal\Http\Controllers\PortalPushController::class, 'show']);
        Route::post('/push', [\App\Modules\Portal\Http\Controllers\PortalPushController::class, 'store'])->middleware('throttle:10,1,portal-push');
        Route::delete('/push', [\App\Modules\Portal\Http\Controllers\PortalPushController::class, 'destroy']);

        Route::middleware('portal.section:quotes')->group(function () {
            Route::get('/quotations', [PortalCommercialController::class, 'quotations']);
            Route::get('/quotations/{quotation}', [PortalCommercialController::class, 'quotation']);
        });
        Route::middleware('portal.section:approve')->post('/quotations/{quotation}/decision', [PortalCommercialController::class, 'decide']);

        Route::middleware('portal.section:services')->get('/services', [PortalCommercialController::class, 'services']);
        Route::middleware('portal.section:services')->get('/hour-banks', [\App\Modules\Services\Http\Controllers\HourBankController::class, 'portal']);
        // Mis proyectos: avance, hitos, horas e informes; aprobar u observar hitos es del Portal Admin.
        Route::middleware('portal.section:projects')->group(function () {
            Route::get('/projects', [\App\Modules\Portal\Http\Controllers\PortalProjectController::class, 'index']);
            Route::get('/projects/{project}', [\App\Modules\Portal\Http\Controllers\PortalProjectController::class, 'show']);
            Route::post('/projects/{project}/documents/{document}/url', [\App\Modules\Portal\Http\Controllers\PortalProjectController::class, 'documentUrl']);
        });
        Route::middleware('portal.section:milestones')
            ->post('/milestones/{milestone}/decision', [\App\Modules\Portal\Http\Controllers\PortalProjectController::class, 'decide']);
        // PDF de un contrato: desde Mis servicios o desde Documentos (el controlador pide una de las dos secciones).
        Route::get('/contracts/{contract}', [PortalCommercialController::class, 'contract']);
        Route::middleware('portal.section:sign')->group(function () {
            Route::get('/signatures', [PortalCommercialController::class, 'signatures']);
            Route::post('/signatures/{signatureRequest}/code', [PortalCommercialController::class, 'signatureCode'])->middleware('throttle:5,1,sign-code');
            Route::post('/signatures/{signatureRequest}/sign', [PortalCommercialController::class, 'sign']);
            Route::post('/signatures/{signatureRequest}/decline', [PortalCommercialController::class, 'declineSignature']);
        });
        Route::middleware('portal.section:requests')->group(function () {
            Route::post('/services/{serviceLine}/renewal', [PortalCommercialController::class, 'renewal']);
            Route::get('/catalog', [PortalCommercialController::class, 'catalog']);
            Route::get('/requests', [PortalCommercialController::class, 'requests']);
            Route::post('/requests', [PortalCommercialController::class, 'storeRequest']);
        });

        Route::middleware('portal.section:documents')->group(function () {
            Route::get('/documents', [PortalFinanceController::class, 'documents']);
            // {file}, no {document}: descargar no cambia la versión del documento que se edita en el sistema.
            Route::post('/documents/{file}/temporary-url', [PortalFinanceController::class, 'documentUrl']);
        });
        Route::middleware('portal.section:invoices')->group(function () {
            Route::get('/invoices', [PortalFinanceController::class, 'invoices']);
            Route::get('/invoices/{invoice}', [PortalFinanceController::class, 'invoice']);
            Route::get('/payments/{payment}', [PortalFinanceController::class, 'payment']);
            Route::get('/statement', [PortalFinanceController::class, 'statement']);
        });

        // Pagar en línea: solo con la sección `pay` del usuario del portal.
        Route::middleware('portal.section:pay')->group(function () {
            Route::get('/payment-gateways', [\App\Modules\Finance\Http\Controllers\PaymentGatewayController::class, 'portalOptions']);
            Route::post('/invoices/{invoice}/pay', [\App\Modules\Finance\Http\Controllers\PaymentGatewayController::class, 'portalPay'])->whereUuid('invoice');
            Route::get('/payment-intents/{intent}', [\App\Modules\Finance\Http\Controllers\PaymentGatewayController::class, 'portalIntent'])->whereUuid('intent');
        });

        Route::middleware('portal.section:support')->group(function () {
            Route::get('/tickets', [PortalSupportController::class, 'index']);
            Route::get('/tickets/{ticket}', [PortalSupportController::class, 'show']);
        });
        // Crear y responder tickets no es de "Solo lectura": solo los roles con support_write.
        Route::middleware('portal.section:support_write')->group(function () {
            Route::post('/tickets', [PortalSupportController::class, 'store']);
            Route::post('/tickets/{ticket}/comments', [PortalSupportController::class, 'comment']);
        });

        Route::middleware('portal.section:users')->group(function () {
            Route::get('/users', [PortalTeamController::class, 'index']);
            Route::post('/users', [PortalTeamController::class, 'store']);
            Route::patch('/users/{portalUser}', [PortalTeamController::class, 'update']);
            Route::post('/users/{portalUser}/resend', [PortalTeamController::class, 'resend']);
        });
    });
});