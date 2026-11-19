import type { Tone } from "@/components/ui/proto";
import { money } from "@/lib/commercial";
import type { HourBankStatus } from "@/types/hour-banks";

export const HOUR_BANK_STATES: [HourBankStatus, string, Tone][] = [
  ["ACTIVE", "Vigente", "success"],
  ["SUSPENDED", "Suspendida", "warning"],
  ["CLOSED", "Cerrada", "muted"],
];

/** Filtro "Estado" del listado: los tres estados y dos vistas del consumo. */
export const HOUR_BANK_FILTER_STATES: [string, string][] = [
  ["ACTIVE", "Vigente"],
  ["SUSPENDED", "Suspendida"],
  ["CLOSED", "Cerrada"],
  ["ALERT", "En alerta"],
  ["OVER", "Con exceso"],
];

export const HOUR_BANK_FREQUENCIES: [string, string][] = [
  ["MONTHLY", "Mensual"],
  ["QUARTERLY", "Trimestral"],
  ["YEARLY", "Anual"],
];

export const HOUR_BANK_ROLLOVER: [string, string][] = [
  ["NONE", "No se arrastra"],
  ["NEXT_PERIOD", "Al periodo siguiente"],
];

const HISTORY: Record<string, string> = {
  "hour_bank.create": "Bolsa creada",
  "hour_bank.update": "Condiciones actualizadas",
  "hour_bank.suspend": "Bolsa suspendida",
  "hour_bank.reactivate": "Bolsa reactivada",
  "hour_bank.close": "Bolsa cerrada",
  "hour_bank.period_close": "Periodo cerrado",
  "hour_bank.alert": "Aviso de umbral enviado",
};

export const hourBankHistoryLabel = (action: string) => HISTORY[action] ?? action;

/** Horas con hasta dos decimales: "6", "7,5". */
export const hours = (value: number | null | undefined) => Number(value ?? 0).toLocaleString("es-PE", { maximumFractionDigits: 2 });

export const pctText = (value: number | null | undefined) => `${Number(value ?? 0).toLocaleString("es-PE", { maximumFractionDigits: 1 })} %`;

/** Tono del consumo: aviso desde el umbral, peligro pasado el 100 %. */
export function usageTone(pct: number, alertPct: number): "brand" | "warning" | "danger" {
  if (pct > 100) return "danger";
  if (pct >= alertPct) return "warning";
  return "brand";
}

export const rateText = (rate: number, currency: string) => `${money(rate, currency)} / h`;

/** Fecha de hoy en Lima, "YYYY-MM-DD" (para saber si un periodo ya terminó). */
export const limaToday = () => new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });

export const periodEnded = (periodEnd: string) => periodEnd.slice(0, 10) <= limaToday();
