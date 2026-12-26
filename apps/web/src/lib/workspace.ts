"use client";

import { useMemo, useSyncExternalStore } from "react";
import type { WorkMenuItem } from "@/lib/menu";
import { newHref } from "@/lib/open-new";
import type { DashboardAttention, DashboardKpi } from "@/types/dashboard";

/**
 * El puesto de trabajo de cada persona: qué tiene a mano, qué puede empezar y en qué orden ve sus
 * datos. Sale de sus permisos, nunca del nombre del rol (una empresa puede llamarlo como quiera).
 */
export type Focus = "direccion" | "ventas" | "operaciones" | "finanzas" | "soporte" | "campo" | "general";

export function workFocus(permissions: string[], modules: string[]): Focus {
  const can = (permission: string) => permissions.includes(permission);
  if (can("tenant.manage") || can("quotations.approve")) return "direccion";
  if (can("work_orders.approve")) return "operaciones";
  if (can("payments.create") || can("treasury.manage")) return "finanzas";
  if (can("tickets.approve") || (can("tickets.create") && can("tickets.manage"))) return "soporte";
  if (can("quotations.manage") || can("opportunities.manage") || can("leads.manage")) return "ventas";
  if (modules.includes("ORDENES_TRABAJO") && can("work_orders.manage")) return "campo";
  return "general";
}

/** Lo que cada puesto abre todos los días; la persona lo cambia con la estrella del menú. */
const DAILY: Record<Focus, string[]> = {
  direccion: ["/quotations", "/work-orders", "/invoices", "/receivables", "/tickets", "/reports"],
  ventas: ["/crm/leads", "/crm/opportunities", "/quotations", "/actors", "/crm/activities", "/portal-requests"],
  operaciones: ["/work-orders", "/agenda", "/projects", "/contracted-services", "/timesheets", "/inventory/stock"],
  finanzas: ["/billable-events", "/invoices", "/receivables", "/payments", "/banks", "/payables"],
  soporte: ["/tickets", "/warranty-claims", "/work-orders", "/agenda", "/actors", "/contracted-services"],
  campo: ["/campo", "/agenda", "/timesheets", "/documents"],
  general: [],
};

export const MAX_FAVORITES = 8;

const EVENT = "erp-favorites-change";
// Si el navegador no deja guardar, la elección vale hasta cerrar la pestaña.
const unsaved = new Map<string, string>();
const keyOf = (focus: Focus) => `erp-favorites-${focus}`;

function subscribe(onChange: () => void) {
  window.addEventListener(EVENT, onChange);
  window.addEventListener("storage", onChange);
  return () => {
    window.removeEventListener(EVENT, onChange);
    window.removeEventListener("storage", onChange);
  };
}

function read(key: string) {
  const pending = unsaved.get(key);
  if (pending !== undefined) return pending;
  try {
    return window.localStorage.getItem(key) ?? "";
  } catch {
    return "";
  }
}

function save(key: string, hrefs: string[]) {
  const text = JSON.stringify(hrefs);
  try {
    window.localStorage.setItem(key, text);
    unsaved.delete(key);
  } catch {
    unsaved.set(key, text);
  }
  window.dispatchEvent(new Event(EVENT));
}

function parse(text: string): string[] | null {
  if (!text) return null;
  try {
    const value: unknown = JSON.parse(text);
    return Array.isArray(value) ? value.filter((href): href is string => typeof href === "string") : null;
  } catch {
    return null;
  }
}

/** «Tu día a día»: las pantallas del puesto o las que la persona eligió. Se recuerda en su navegador. */
export function useFavorites(focus: Focus, menu: WorkMenuItem[]) {
  const key = keyOf(focus);
  const stored = useSyncExternalStore(subscribe, () => read(key), () => "");
  const open = menu.filter((item) => !item.locked && item.href !== "/dashboard");
  const available = open.map((item) => item.href).join("|");

  return useMemo(() => {
    const reachable = new Set(available.split("|"));
    const daily = DAILY[focus].filter((href) => reachable.has(href));
    // Un rol a medida puede no abrir ninguna de las habituales: se le muestran sus primeras pantallas.
    const base = daily.length >= 3 ? daily : [...new Set([...daily, ...available.split("|").filter(Boolean)])].slice(0, 5);
    const hrefs = (parse(stored) ?? base).filter((href) => reachable.has(href)).slice(0, MAX_FAVORITES);
    return {
      hrefs,
      toggle: (href: string) => {
        const next = hrefs.includes(href) ? hrefs.filter((other) => other !== href) : [...hrefs, href].slice(-MAX_FAVORITES);
        save(key, next);
      },
    };
  }, [available, focus, key, stored]);
}

export type QuickAction = { label: string; href: string; permission: string; module?: string };

const ACTIONS: Record<string, QuickAction> = {
  quotation: { label: "Nueva cotización", href: "/quotations/new", permission: "quotations.manage", module: "COTIZACIONES" },
  lead: { label: "Nuevo lead", href: newHref("/crm/leads"), permission: "leads.manage", module: "CRM" },
  client: { label: "Nuevo cliente", href: newHref("/actors"), permission: "core.manage", module: "CLIENTES" },
  order: { label: "Nueva orden de trabajo", href: newHref("/work-orders"), permission: "work_orders.create", module: "ORDENES_TRABAJO" },
  payment: { label: "Registrar cobro", href: newHref("/payments"), permission: "payments.create", module: "FINANZAS" },
  ticket: { label: "Nuevo ticket", href: newHref("/tickets"), permission: "tickets.create", module: "SOPORTE" },
  field: { label: "Ver mis órdenes", href: "/campo", permission: "work_orders.manage", module: "ORDENES_TRABAJO" },
};

const START: Record<Focus, (keyof typeof ACTIONS)[]> = {
  direccion: ["quotation", "order", "payment", "client", "ticket"],
  ventas: ["quotation", "lead", "client"],
  operaciones: ["order", "ticket"],
  finanzas: ["payment", "client"],
  soporte: ["ticket", "order"],
  campo: ["field"],
  general: ["quotation", "order", "payment", "ticket", "client"],
};

/** Lo que la persona puede empezar desde el inicio: la primera es la principal. */
export function quickActions(focus: Focus, can: (permission: string) => boolean, modules: string[]) {
  return START[focus].map((key) => ACTIONS[key])
    .filter((action) => can(action.permission) && (!action.module || modules.includes(action.module)))
    .slice(0, 3);
}

/** Qué gráfico interesa primero en cada puesto. */
export const CHART_ORDER: Record<Focus, string[]> = {
  direccion: ["billing", "aging", "pipeline", "tickets"],
  ventas: ["pipeline", "aging", "tickets"],
  operaciones: ["tickets", "billing"],
  finanzas: ["aging", "billing"],
  soporte: ["tickets"],
  campo: ["tickets"],
  general: ["billing", "aging", "pipeline", "tickets"],
};

export const CHART_TITLES: Record<string, string> = {
  billing: "Facturado en los últimos 6 meses",
  aging: "Cuánto te deben y desde cuándo",
  pipeline: "Oportunidades por etapa",
  tickets: "Tickets abiertos según su plazo",
};

const ROW_LABELS: Record<string, string> = { "Sin triage": "Sin clasificar", "> 90 días": "Más de 90 días" };

export const rowLabel = (label: string) => ROW_LABELS[label] ?? label;

// Clave de la API → [una, varias, qué hacer]. Lo que no esté aquí sale con el texto de la API.
const PENDING: Record<string, [string, string, string]> = {
  quotations: ["cotización espera tu aprobación", "cotizaciones esperan tu aprobación", "Revisar"],
  tickets_breached: ["ticket pasó su plazo de atención", "tickets pasaron su plazo de atención", "Atender"],
  tickets_risk: ["ticket está por pasar su plazo", "tickets están por pasar su plazo", "Atender"],
  tickets_triage: ["ticket nuevo sin clasificar", "tickets nuevos sin clasificar", "Clasificar"],
  receivables: ["cuenta vencida", "cuentas vencidas", "Cobrar"],
  credit_limit: ["cliente superó su límite de crédito", "clientes superaron su límite de crédito", "Revisar"],
  billable: ["trabajo listo para facturar", "trabajos listos para facturar", "Facturar"],
  sunat_rejected: ["comprobante rechazado por SUNAT", "comprobantes rechazados por SUNAT", "Corregir"],
  wo_blocked: ["orden de trabajo detenida", "órdenes de trabajo detenidas", "Revisar"],
  wo_unassigned: ["orden de trabajo sin técnico", "órdenes de trabajo sin técnico", "Asignar"],
  hours: ["registro de horas por aprobar", "registros de horas por aprobar", "Aprobar"],
  costs: ["costo de proyecto por aprobar", "costos de proyecto por aprobar", "Aprobar"],
  dlq: ["envío a otro sistema no llegó", "envíos a otros sistemas no llegaron", "Revisar"],
  credentials: ["clave vencida o por vencer en 30 días", "claves vencidas o por vencer en 30 días", "Revisar"],
  renewals: ["servicio recurrente por renovar", "servicios recurrentes por renovar", "Renovar"],
  cycles: ["cobro periódico por generar", "cobros periódicos por generar", "Generar"],
  leads: ["lead nuevo sin contactar", "leads nuevos sin contactar", "Contactar"],
  portal: ["solicitud de cliente por responder", "solicitudes de clientes por responder", "Responder"],
  purchases: ["orden de compra por aprobar", "órdenes de compra por aprobar", "Aprobar"],
  supplier_invoices: ["factura de proveedor por aprobar", "facturas de proveedor por aprobar", "Aprobar"],
  payables: ["cuenta por pagar vencida", "cuentas por pagar vencidas", "Pagar"],
  bank: ["movimiento bancario por conciliar", "movimientos bancarios por conciliar", "Conciliar"],
  signatures: ["contrato espera la firma de tu empresa", "contratos esperan la firma de tu empresa", "Firmar"],
  inventory_low: ["artículo por debajo de su mínimo", "artículos por debajo de su mínimo", "Reponer"],
  inventory_receive: ["traslado por recibir", "traslados por recibir", "Recibir"],
  inventory_counts: ["toma de inventario por aprobar", "tomas de inventario por aprobar", "Aprobar"],
  my_work_orders: ["orden de trabajo asignada a ti", "órdenes de trabajo asignadas a ti", "Abrir"],
  my_tasks: ["tarea a tu cargo", "tareas a tu cargo", "Abrir"],
};

export function pendingText(item: DashboardAttention): { text: string; action: string } {
  const words = PENDING[item.key];
  if (!words) return { text: item.text, action: "Ver" };
  // El monto vencido viene dentro del texto de la API: «cuentas vencidas por S/ 12.70».
  const amount = item.key === "receivables" ? (/ por .+$/.exec(item.text)?.[0] ?? "") : "";
  return { text: words[item.count === 1 ? 0 : 1] + amount, action: words[2] };
}

const URGENCY = { danger: 0, warning: 1, info: 2, neutral: 3, success: 4 } as const;

/** Primero lo vencido, luego lo que está por vencer; dentro de cada grupo, el orden de la API. */
export const byUrgency = (items: DashboardAttention[]) => [...items].sort((a, b) => URGENCY[a.tone] - URGENCY[b.tone]);

const KPI_LABELS: Record<string, string> = {
  pipeline: "Oportunidades abiertas",
  close_rate: "Ventas ganadas",
  quotations: "Cotizaciones abiertas",
  quotation_rate: "Cotizaciones aprobadas",
  receivables: "Por cobrar",
  work_orders: "Órdenes de trabajo en curso",
  sla: "Tickets atendidos a tiempo",
  projects: "Proyectos en marcha",
  my_hours: "Mis horas en 7 días",
};

export const kpiLabel = (kpi: DashboardKpi) => KPI_LABELS[kpi.key] ?? kpi.label;

/** El detalle del indicador, con el singular bien puesto y sin términos internos. */
export function kpiDetail(kpi: DashboardKpi): string | undefined {
  if (kpi.key === "billed") return "Ya descontadas las notas de crédito";
  return kpi.sub
    ?.replace(/ · ponderado .+$/, "")
    .replace(" · ", ", ")
    .replace(/\b1 (oportunidad)es\b/, "1 $1").replace(/\b1 (ganada|cerrada|aprobada|decidida|completada|crítico|ticket)s\b/g, "1 $1")
    .replace("1 ticket abiertos", "1 ticket abierto").replace("1 programadas", "1 programada")
    .replace(" / ", " de ");
}

/**
 * «Del pedido al cobro»: cuánto hay en cada etapa del trabajo. Se arma con lo que la API ya entrega,
 * así que cada persona ve solo las etapas que su rol alcanza.
 */
export type Stage = { key: string; label: string; value: string; detail?: string; alert?: boolean; href: string; locked?: boolean };

export function stagesOf(kpis: DashboardKpi[], attention: DashboardAttention[], canBill: boolean, format: (kpi: DashboardKpi) => string): Stage[] {
  const find = (...keys: string[]) => kpis.find((kpi) => keys.includes(kpi.key));
  const stages: Stage[] = [];
  const sell = find("pipeline", "quotations");
  if (sell) stages.push({ key: sell.key, label: "Por vender", value: format(sell), detail: kpiDetail(sell), href: sell.href ?? "/quotations", locked: sell.locked });
  const work = find("work_orders");
  if (work) {
    const running = work.value ?? 0;
    stages.push({ key: work.key, label: "En trabajo", value: running.toLocaleString("es-PE"), detail: running === 1 ? "orden en curso" : "órdenes en curso", href: work.href ?? "/work-orders", locked: work.locked });
  }
  if (canBill) {
    const ready = attention.find((item) => item.key === "billable")?.count ?? 0;
    stages.push({ key: "billable", label: "Por facturar", value: ready.toLocaleString("es-PE"), detail: ready === 1 ? "trabajo terminado" : "trabajos terminados", href: "/billable-events" });
  }
  const collect = find("receivables");
  if (collect) stages.push({ key: collect.key, label: "Por cobrar", value: format(collect), detail: collect.sub, alert: collect.sub_tone === "danger", href: collect.href ?? "/receivables", locked: collect.locked });
  return stages.length >= 2 ? stages : [];
}
