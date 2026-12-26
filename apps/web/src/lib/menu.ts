import {
  ArrowLeftRight, Bell, BellRing, BookOpen, Boxes, BriefcaseBusiness, Calendar, CalendarClock, CalendarDays, CalendarOff, ChartColumn, ChartLine, ChartPie, ClipboardCheck, Clock, Coins, Contact, CreditCard, Crosshair, Eye, FileSignature, FileSpreadsheet, FileText, Filter, Folder, Globe, HandCoins, Home, Hourglass, Key, KeyRound, Landmark, Laptop, Layers, LifeBuoy, ListChecks, ListTree, Lock, Package, Plug, Receipt, ReceiptText, RefreshCw, Repeat, Scale, Send, Settings, Shield, ShieldCheck, ShoppingCart, Smartphone, Sparkles, SquareKanban, Tags, Target, ToggleLeft, TrendingUp, Upload, UserCog, UserRound, UsersRound, Wallet, Warehouse, Workflow, Wrench, Zap,
} from "lucide-react";
import type { BuiltMenuItem } from "@/components/layout/Sidebar";

/**
 * Menú del sistema de la empresa, ordenado por lo que la persona quiere hacer (vender, cumplir el
 * trabajo, facturar y cobrar…) y con nombres del negocio, no de la herramienta.
 *
 *  - "module" es el código del catálogo (module_catalog) y decide si la empresa lo tiene en su plan;
 *    "requiredPermission" decide si el rol del usuario lo ve.
 *  - "hint" explica la pantalla en una frase: sale en «Tus herramientas» del inicio y en el buscador.
 *  - "aka" es el nombre anterior: el buscador (Ctrl K) lo sigue encontrando.
 */
export type WorkMenuItem = BuiltMenuItem & { hint: string; aka?: string };

/** El área de la pantalla de inicio: sale suelta arriba del menú, sin grupo. */
export const HOME_AREA = "Inicio";

export const MENU_ITEMS: WorkMenuItem[] = [
  // Sin permiso propio: cada bloque del inicio se muestra según los permisos de la persona.
  { href: "/dashboard", label: "Inicio", requiredPermission: "", icon: Home, superModule: HOME_AREA, hint: "Tus pendientes y cómo va el negocio", aka: "Panel de control" },

  // Ventas
  { href: "/crm/leads", label: "Leads", module: "CRM", requiredPermission: "leads.view", icon: Target, superModule: "Ventas", hint: "Personas y empresas que preguntaron por tus servicios" },
  { href: "/crm/opportunities", label: "Oportunidades", module: "CRM", requiredPermission: "opportunities.view", icon: Filter, superModule: "Ventas", hint: "Ventas en curso y en qué etapa va cada una", aka: "Pipeline" },
  { href: "/quotations", label: "Cotizaciones", module: "COTIZACIONES", requiredPermission: "quotations.view", icon: FileText, superModule: "Ventas", hint: "Prepara, envía y aprueba propuestas" },
  { href: "/portal-requests", label: "Solicitudes de clientes", module: "COTIZACIONES", requiredPermission: "portal.view", icon: Globe, superModule: "Ventas", hint: "Lo que tus clientes piden desde su portal", aka: "Solicitudes del portal" },
  { href: "/crm/activities", label: "Actividades", module: "CRM", requiredPermission: "activities.view", icon: CalendarDays, superModule: "Ventas", hint: "Llamadas, visitas y tareas de seguimiento" },
  { href: "/crm/campaigns", label: "Campañas", module: "CRM", requiredPermission: "campaigns.view", icon: Send, superModule: "Ventas", hint: "Envíos a grupos de contactos y su resultado" },
  { href: "/crm/scoring", label: "Prioridad de leads", module: "CRM", requiredPermission: "leads.view", icon: ChartColumn, superModule: "Ventas", hint: "Qué contacto conviene atender primero", aka: "Puntuación de leads" },

  // Clientes y contratos
  { href: "/actors", label: "Clientes y contactos", module: "CLIENTES", requiredPermission: "core.view", icon: Contact, superModule: "Clientes y contratos", hint: "Clientes, proveedores y personas en una sola ficha", aka: "Clientes y actores" },
  { href: "/contracts", label: "Contratos", module: "CONTRATOS", requiredPermission: "contracts.view", icon: FileSignature, superModule: "Clientes y contratos", hint: "Acuerdos vigentes, firmas y vencimientos" },
  { href: "/orders", label: "Órdenes", module: "CONTRATOS", requiredPermission: "orders.view", icon: Package, superModule: "Clientes y contratos", hint: "Lo que el cliente ya aprobó y hay que cumplir" },
  { href: "/hour-banks", label: "Bolsas de horas", module: "CONTRATOS", requiredPermission: "hour_banks.view", icon: Hourglass, superModule: "Clientes y contratos", hint: "Horas compradas por el cliente y su saldo" },
  { href: "/services", label: "Catálogo de servicios", module: "SERVICIOS", requiredPermission: "services.view", icon: BriefcaseBusiness, superModule: "Clientes y contratos", hint: "Lo que vendes, con su precio y condiciones" },
  { href: "/rate-cards", label: "Tarifarios", module: "SERVICIOS", requiredPermission: "rate_cards.view", icon: Tags, superModule: "Clientes y contratos", hint: "Precios por cliente, sede o tipo de servicio" },

  // Trabajos
  { href: "/work-orders", label: "Órdenes de trabajo", module: "ORDENES_TRABAJO", requiredPermission: "work_orders.view", icon: Wrench, superModule: "Trabajos", hint: "Qué se hace hoy, quién y cómo va" },
  { href: "/agenda", label: "Agenda", module: "AGENDA", requiredPermission: "agenda.view", icon: Calendar, superModule: "Trabajos", hint: "Visitas y citas del equipo por día o semana" },
  { href: "/projects", label: "Proyectos", module: "PROYECTOS", requiredPermission: "projects.view", icon: SquareKanban, superModule: "Trabajos", hint: "Avance, tareas y costos de cada proyecto" },
  { href: "/contracted-services", label: "Servicios contratados", module: "ORDENES_TRABAJO", requiredPermission: "contracted_services.view", icon: Layers, superModule: "Trabajos", hint: "Servicios activos de cada cliente" },
  { href: "/timesheets", label: "Horas y costos", module: "TIMESHEETS", requiredPermission: "time_entries.view", icon: Clock, superModule: "Trabajos", hint: "Horas trabajadas y gastos por aprobar" },
  { href: "/campo", label: "App del técnico", module: "ORDENES_TRABAJO", requiredPermission: "work_orders.view", icon: Smartphone, superModule: "Trabajos", hint: "La ruta del día, vista desde el teléfono" },
  { href: "/checklist-templates", label: "Plantillas de checklist", module: "ORDENES_TRABAJO", requiredPermission: "checklists.view", icon: ListChecks, superModule: "Trabajos", hint: "Pasos que el técnico debe cumplir en cada visita" },

  // Atención al cliente
  { href: "/tickets", label: "Tickets de atención", module: "SOPORTE", requiredPermission: "tickets.view", icon: LifeBuoy, superModule: "Atención al cliente", hint: "Consultas y averías, con su plazo de respuesta", aka: "Tickets y SLA" },
  { href: "/warranty-claims", label: "Garantías", module: "SOPORTE", requiredPermission: "warranty.view", icon: Shield, superModule: "Atención al cliente", hint: "Reclamos de trabajos y equipos en garantía" },
  { href: "/sla-rules", label: "Tiempos de atención", module: "SOPORTE", requiredPermission: "sla.view", icon: Scale, superModule: "Atención al cliente", hint: "Plazos de respuesta acordados por contrato", aka: "SLA por contrato" },

  // Facturar y cobrar
  { href: "/billable-events", label: "Por facturar", module: "FINANZAS", requiredPermission: "billing.view", icon: Zap, superModule: "Facturar y cobrar", hint: "Trabajo terminado que aún no se factura" },
  { href: "/invoices", label: "Comprobantes", module: "FINANZAS", requiredPermission: "billing.view", icon: Receipt, superModule: "Facturar y cobrar", hint: "Facturas, boletas y notas de crédito" },
  { href: "/receivables", label: "Cuentas por cobrar", module: "FINANZAS", requiredPermission: "receivables.view", icon: Coins, superModule: "Facturar y cobrar", hint: "Quién te debe, cuánto y desde cuándo" },
  { href: "/payments", label: "Cobros", module: "FINANZAS", requiredPermission: "payments.view", icon: Wallet, superModule: "Facturar y cobrar", hint: "Pagos recibidos y a qué factura corresponden" },
  { href: "/collections", label: "Cobranza automática", module: "FINANZAS", requiredPermission: "receivables.view", icon: BellRing, superModule: "Facturar y cobrar", hint: "Recordatorios que se envían solos" },
  { href: "/recurring", label: "Servicios recurrentes", module: "FINANZAS", requiredPermission: "recurring.view", icon: Repeat, superModule: "Facturar y cobrar", hint: "Lo que se cobra cada mes o periodo", aka: "Recurrencia" },
  { href: "/payment-gateways", label: "Pagos en línea", module: "FINANZAS", requiredPermission: "payment_gateways.view", icon: CreditCard, superModule: "Facturar y cobrar", hint: "Tarjetas y billeteras para que te paguen", aka: "Pasarelas de pago" },

  // Caja e impuestos
  { href: "/banks", label: "Bancos y caja", module: "FINANZAS", requiredPermission: "treasury.view", icon: Landmark, superModule: "Caja e impuestos", hint: "Saldos, movimientos y conciliación" },
  { href: "/cash-flow", label: "Flujo de caja", module: "FINANZAS", requiredPermission: "treasury.view", icon: ChartLine, superModule: "Caja e impuestos", hint: "Cuánto dinero tendrás en las próximas semanas" },
  { href: "/fiscal", label: "Facturación electrónica", module: "FINANZAS", requiredPermission: "fiscal.view", icon: ShieldCheck, superModule: "Caja e impuestos", hint: "Series, IGV y conexión con SUNAT" },
  { href: "/sire", label: "Registro de ventas y compras (SIRE)", module: "FINANZAS", requiredPermission: "fiscal.view", icon: BookOpen, superModule: "Caja e impuestos", hint: "Lo que se presenta cada mes a SUNAT", aka: "SIRE (ventas y compras)" },
  { href: "/exchange-rates", label: "Monedas y tipo de cambio", module: "FINANZAS", requiredPermission: "fiscal.view", icon: TrendingUp, superModule: "Caja e impuestos", hint: "Tipo de cambio del día y su historial" },

  // Contabilidad
  { href: "/journal", label: "Libro diario", module: "CONTABILIDAD", requiredPermission: "accounting.view", icon: BookOpen, superModule: "Contabilidad", hint: "Asientos registrados, día por día" },
  { href: "/ledger", label: "Mayor y balance", module: "CONTABILIDAD", requiredPermission: "accounting.view", icon: Scale, superModule: "Contabilidad", hint: "Movimientos y saldo de cada cuenta" },
  { href: "/financial-statements", label: "Estados financieros", module: "CONTABILIDAD", requiredPermission: "accounting.view", icon: ChartPie, superModule: "Contabilidad", hint: "Ganancias, pérdidas y situación de la empresa" },
  { href: "/budgets", label: "Centros de costo y presupuestos", module: "CONTABILIDAD", requiredPermission: "budgets.view", icon: Crosshair, superModule: "Contabilidad", hint: "Lo planeado frente a lo gastado" },
  { href: "/assets", label: "Activos fijos", module: "ACTIVOS", requiredPermission: "assets.view", icon: Laptop, superModule: "Contabilidad", hint: "Equipos y bienes, su valor y mantenimiento" },
  { href: "/chart-of-accounts", label: "Plan de cuentas y periodos", module: "CONTABILIDAD", requiredPermission: "accounting.view", icon: ListTree, superModule: "Contabilidad", hint: "Cuentas contables y cierre de mes" },
  { href: "/ledger-export", label: "Exportar al sistema contable", module: "CONTABILIDAD", requiredPermission: "accounting.view", icon: FileSpreadsheet, superModule: "Contabilidad", hint: "Archivos para tu contador" },
  { href: "/accounting-sync", label: "Integración contable", module: "FINANZAS", requiredPermission: "accounting_sync.view", icon: ArrowLeftRight, superModule: "Contabilidad", hint: "Envío automático a tu sistema contable" },

  // Compras
  { href: "/purchase-orders", label: "Órdenes de compra", module: "COMPRAS", requiredPermission: "purchases.view", icon: ShoppingCart, superModule: "Compras", hint: "Pedidos a proveedores y su aprobación" },
  { href: "/supplier-invoices", label: "Comprobantes de proveedor", module: "COMPRAS", requiredPermission: "payables.view", icon: ReceiptText, superModule: "Compras", hint: "Facturas que recibes" },
  { href: "/payables", label: "Cuentas por pagar", module: "COMPRAS", requiredPermission: "payables.view", icon: HandCoins, superModule: "Compras", hint: "Qué debes pagar y cuándo" },

  // Inventario
  { href: "/inventory/items", label: "Artículos", module: "INVENTARIO", requiredPermission: "inventory.view", icon: Boxes, superModule: "Inventario", hint: "Materiales y repuestos que usas" },
  { href: "/inventory/stock", label: "Stock y kárdex", module: "INVENTARIO", requiredPermission: "inventory.view", icon: Layers, superModule: "Inventario", hint: "Cuánto hay, dónde y qué se movió" },
  { href: "/inventory/warehouses", label: "Almacenes", module: "INVENTARIO", requiredPermission: "inventory.view", icon: Warehouse, superModule: "Inventario", hint: "Almacenes fijos y los de cada técnico" },
  { href: "/inventory/transfers", label: "Traslados", module: "INVENTARIO", requiredPermission: "inventory.view", icon: ArrowLeftRight, superModule: "Inventario", hint: "Envíos entre almacenes" },
  { href: "/inventory/counts", label: "Tomas de inventario", module: "INVENTARIO", requiredPermission: "inventory.view", icon: ClipboardCheck, superModule: "Inventario", hint: "Conteo físico frente al sistema" },

  // Personal
  { href: "/hr/employees", label: "Trabajadores y puestos", module: "PERSONAL", requiredPermission: "employees.view", icon: UsersRound, superModule: "Personal", hint: "Tu equipo, sus puestos y sus datos" },
  { href: "/hr/leaves", label: "Vacaciones y ausencias", module: "PERSONAL", requiredPermission: "leaves.view", icon: CalendarOff, superModule: "Personal", hint: "Solicitudes, saldos y calendario" },
  { href: "/hr/payroll-exports", label: "Envío de horas a planilla", module: "PERSONAL", requiredPermission: "hr_sync.view", icon: FileSpreadsheet, superModule: "Personal", hint: "Horas listas para pagar" },
  { href: "/hr/sync", label: "Sincronización con RRHH", module: "PERSONAL", requiredPermission: "hr_sync.view", icon: RefreshCw, superModule: "Personal", hint: "Conexión con tu sistema de personal" },

  // Informes y control
  { href: "/reports", label: "Reportes", requiredPermission: "reports.view", icon: ChartLine, superModule: "Informes y control", hint: "Resultados para revisar o descargar" },
  { href: "/documents", label: "Documentos", module: "DOCUMENTOS", requiredPermission: "documents.view", icon: Folder, superModule: "Informes y control", hint: "Archivos de clientes, trabajos y contratos" },
  { href: "/audit", label: "Historial de cambios", requiredPermission: "audit.view", icon: Eye, superModule: "Informes y control", hint: "Quién hizo qué y cuándo", aka: "Auditoría" },
  { href: "/credentials", label: "Bóveda de claves", requiredPermission: "credentials.view", icon: KeyRound, superModule: "Informes y control", hint: "Accesos y contraseñas, guardados con cifrado", aka: "Credential Vault" },

  // Administración
  { href: "/settings", label: "Configuración", requiredPermission: "tenant.manage", icon: Settings, superModule: "Administración", hint: "Datos, logo, colores y documentos de tu empresa" },
  { href: "/bienvenida", label: "Puesta en marcha", requiredPermission: "tenant.manage", icon: Sparkles, superModule: "Administración", hint: "Los pasos para dejar todo listo" },
  { href: "/users", label: "Usuarios", requiredPermission: "users.view", icon: UserCog, superModule: "Administración", hint: "Quién entra al sistema" },
  { href: "/roles", label: "Roles y permisos", requiredPermission: "users.view", icon: Key, superModule: "Administración", hint: "Qué puede ver y hacer cada persona" },
  { href: "/plan", label: "Módulos y plan", requiredPermission: "tenant.manage", icon: ToggleLeft, superModule: "Administración", hint: "Lo que incluye tu suscripción" },
  { href: "/approval-rules", label: "Reglas de aprobación", module: "COTIZACIONES", requiredPermission: "approvals.view", icon: ListChecks, superModule: "Administración", hint: "Quién aprueba y desde qué monto" },
  { href: "/portal-users", label: "Usuarios del portal", module: "PORTAL", requiredPermission: "portal_users.view", icon: UserRound, superModule: "Administración", hint: "Clientes con acceso a su portal" },
  { href: "/messaging", label: "Notificaciones", requiredPermission: "messaging.view", icon: Bell, superModule: "Administración", hint: "Avisos y mensajes que envía el sistema" },
  { href: "/sla-calendar", label: "Horario laboral y feriados", module: "SOPORTE", requiredPermission: "sla.view", icon: CalendarClock, superModule: "Administración", hint: "Los días y horas que cuentan para los plazos", aka: "Calendario laboral y SLA" },
  { href: "/workflows", label: "Automatizaciones", requiredPermission: "workflows.view", icon: Workflow, superModule: "Administración", hint: "Acciones que se hacen solas", aka: "Workflows" },
  { href: "/integrations", label: "Integraciones", module: "INTEGRACIONES", requiredPermission: "integrations.view", icon: Plug, superModule: "Administración", hint: "Conexión con otros sistemas" },
  { href: "/imports", label: "Importación masiva", requiredPermission: "imports.view", icon: Upload, superModule: "Administración", hint: "Carga tus datos desde Excel" },
  { href: "/security", label: "Seguridad", requiredPermission: "audit.view", icon: Lock, superModule: "Administración", hint: "Verificación, sesiones y protección de datos", aka: "Seguridad y aislamiento" },
];

/** Ícono de cada área del menú. */
export const AREA_ICONS = {
  [HOME_AREA]: Home,
  "Ventas": Target,
  "Clientes y contratos": BriefcaseBusiness,
  "Trabajos": Wrench,
  "Atención al cliente": LifeBuoy,
  "Facturar y cobrar": Receipt,
  "Caja e impuestos": Landmark,
  "Contabilidad": BookOpen,
  "Compras": ShoppingCart,
  "Inventario": Package,
  "Personal": UsersRound,
  "Informes y control": ChartLine,
  "Administración": Settings,
};

/**
 * Dos preguntas distintas por pantalla:
 *  - la empresa no tiene el módulo en su plan → se muestra con candado y aviso de plan;
 *  - lo tiene, pero el rol de la persona no lo incluye → se oculta.
 */
export function visibleMenu(modules: string[], modulesOff: string[], permissions: string[]): WorkMenuItem[] {
  return MENU_ITEMS.map((item) => ({
    ...item,
    // Sin "module" la pantalla es de administración de la empresa: no depende del plan.
    locked: item.module !== undefined && !modules.includes(item.module),
    lockReason: item.module !== undefined && modulesOff.includes(item.module) ? ("off" as const) : ("plan" as const),
  })).filter((item) => item.locked || !item.requiredPermission || permissions.includes(item.requiredPermission));
}
