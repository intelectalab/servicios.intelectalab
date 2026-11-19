import type { Tone } from "@/components/ui/proto";
import type { AssetCategory, AssetStatus } from "@/types/assets";

export const ASSET_STATES: [AssetStatus, string, Tone][] = [
  ["ACTIVE", "En uso", "success"],
  ["IN_REPAIR", "En reparación", "warning"],
  ["FULLY_DEPRECIATED", "Depreciado", "info"],
  ["DISPOSED", "Dado de baja", "muted"],
];

/** Filtro "Estado" del listado: los cuatro estados y dos vistas. */
export const ASSET_FILTER_STATES: [string, string][] = [
  ["IN_SERVICE", "En libros (no dados de baja)"],
  ["ACTIVE", "En uso"],
  ["IN_REPAIR", "En reparación"],
  ["FULLY_DEPRECIATED", "Depreciado"],
  ["DISPOSED", "Dado de baja"],
  ["MAINTENANCE", "Mantenimiento por vencer"],
];

/** Tipos de bien (los mismos de la API, para pintar antes de cargar las opciones). */
export const ASSET_CATEGORIES: [AssetCategory, string][] = [
  ["COMPUTO", "Equipo de cómputo"],
  ["VEHICULO", "Vehículos"],
  ["MAQUINARIA", "Maquinaria y equipo"],
  ["MOBILIARIO", "Muebles y enseres"],
  ["HERRAMIENTA", "Herramientas"],
  ["OTRO", "Otros bienes"],
];

const MONTHS = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "setiembre", "octubre", "noviembre", "diciembre"];
const SHORT = ["ene.", "feb.", "mar.", "abr.", "may.", "jun.", "jul.", "ago.", "set.", "oct.", "nov.", "dic."];

/** "2026-10" → "octubre 2026". */
export function periodLabel(period: string | null | undefined): string {
  if (!period) return "—";
  const [year, month] = period.split("-");
  return `${MONTHS[Number(month) - 1] ?? month} ${year}`;
}

/** "2026-10" → "oct. 2026". */
export function periodShort(period: string | null | undefined): string {
  if (!period) return "—";
  const [year, month] = period.split("-");
  return `${SHORT[Number(month) - 1] ?? month} ${year}`;
}

/** "48 meses (4 años)". */
export function lifeText(months: number): string {
  const years = months / 12;
  const yearsText = Number.isInteger(years) ? `${years} ${years === 1 ? "año" : "años"}` : `${years.toLocaleString("es-PE", { maximumFractionDigits: 1 })} años`;
  return `${months} ${months === 1 ? "mes" : "meses"} (${yearsText})`;
}

const HISTORY: Record<string, string> = {
  "asset.create": "Activo registrado",
  "asset.update": "Datos actualizados",
  "asset.repair": "Enviado a reparación",
  "asset.back_in_service": "De vuelta en uso",
  "asset.dispose": "Dado de baja",
  "asset.move": "Traslado",
  "asset.maintenance": "Mantenimiento registrado",
  "asset.maintenance_update": "Mantenimiento corregido",
};

export const assetHistoryLabel = (action: string) => HISTORY[action] ?? action;

/** Fecha de hoy en Lima, "YYYY-MM-DD". */
export const limaToday = () => new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
