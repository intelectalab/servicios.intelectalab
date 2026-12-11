import type { Tone } from "@/components/ui/proto";

export type ReportKey = "ventas" | "pipeline" | "cobranza" | "rentabilidad" | "sla" | "renovaciones" | "operaciones" | "utilizacion";

export type ReportRow = Record<string, string | number | null>;

export type ReportPage = {
  data: ReportRow[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  summary: {
    months?: { key: string; amount: number }[];
    aging?: { key: string; label: string; amount: number }[];
    missing_rate?: boolean;
    sla?: Record<string, number>;
    states?: Record<string, number>;
  } | null;
  kpis: ReportKpi[] | null;
  period: { from: string; to: string; prev_from: string; prev_to: string; custom: boolean } | null;
};

/** Indicador de arriba del reporte; `previous` es la cifra del periodo anterior (si se compara). */
export type ReportKpi = {
  label: string;
  value: number | null;
  format: "money" | "count" | "percent" | "hours";
  previous: number | null;
  hint: string | null;
  /**
   * Si subir es lo bueno. Sin valor se decide por el formato, como hasta ahora: en horas bajar es
   * bueno (tiempo de atención) y en el resto subir. Lo trae explícito el indicador donde esa regla
   * no aplica, como las horas facturables, que cuantas más, mejor.
   */
  higher_is_better?: boolean | null;
};

/** Ficha que abre una fila (o null si se abre en una ventana de la propia pantalla). */
export const RECORD_PATHS: Record<ReportKey, ((id: string) => string) | null> = {
  ventas: (id) => `/quotations/${id}`,
  pipeline: (id) => `/crm/opportunities/${id}`,
  cobranza: null,
  rentabilidad: (id) => `/projects/${id}`,
  sla: (id) => `/tickets/${id}`,
  renovaciones: (id) => `/recurring/${id}`,
  operaciones: (id) => `/work-orders/${id}`,
  // Una fila es una persona y no un documento: no hay ficha que abrir desde el reporte.
  utilizacion: null,
};

/** "1–15 nov. 2026" o "28 oct.–3 nov. 2026". */
export function periodLabel(from: string, to: string) {
  const day = (value: string, withYear: boolean) => {
    const [y, m, d] = value.split("-").map(Number);
    return new Date(y, m - 1, d).toLocaleDateString("es-PE", { day: "numeric", month: "short", ...(withYear ? { year: "numeric" } : {}) });
  };
  return from === to ? day(to, true) : `${day(from, false)} – ${day(to, true)}`;
}

export type ReportsIndex = {
  reports: { key: ReportKey; label: string }[];
  exports: { report: string | null; label: string; format: "xlsx" | "csv" | "pdf" | null; rows: number; selection: boolean; at: string }[];
};

/** Reportes con una fecha propia: se filtran por rango. */
export const DATED: Partial<Record<ReportKey, string>> = {
  ventas: "Fecha de la cotización",
  sla: "Apertura del ticket",
  renovaciones: "Fin de vigencia",
  operaciones: "Fecha programada",
  // El rango no filtra filas: define el periodo sobre el que se calculan las horas de cada persona.
  utilizacion: "Periodo de las horas",
};

export const QUOTATION_SOURCES: Record<string, string> = { OPPORTUNITY: "Oportunidad CRM", PORTAL: "Portal" };

export const SLA_STATES: [string, string, Tone][] = [
  ["breached", "Vencido", "danger"],
  ["risk", "En riesgo", "warning"],
  ["ok", "A tiempo", "success"],
  ["paused", "En pausa", "muted"],
  ["met", "Cumplido", "success"],
  ["none", "Sin SLA", "neutral"],
];

/** "2026-10" → "oct 2026". */
export const monthLabel = (key: string) => {
  const [year, month] = key.split("-").map(Number);
  return new Date(year, month - 1, 1).toLocaleDateString("es-PE", { month: "short", year: "numeric" }).replace(".", "");
};
