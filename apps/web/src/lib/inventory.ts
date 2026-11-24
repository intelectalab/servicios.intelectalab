import type { Tone } from "@/components/ui/proto";
import type { CountStatus, ItemKind, MovementSource, MovementType, TransferStatus, WarehouseKind } from "@/types/inventory";

export const ITEM_KINDS: [ItemKind, string][] = [
  ["MATERIAL", "Material"],
  ["REPUESTO", "Repuesto"],
  ["CONSUMIBLE", "Consumible"],
  ["HERRAMIENTA", "Herramienta"],
];

export const WAREHOUSE_KINDS: [WarehouseKind, string][] = [
  ["MAIN", "Principal"],
  ["BRANCH", "De sede"],
  ["MOBILE", "Móvil (técnico)"],
];

export const ITEM_FILTER_STATES: [string, string][] = [
  ["ACTIVE", "Activos"],
  ["LOW", "Bajo mínimo"],
  ["OUT", "Sin stock"],
  ["INACTIVE", "Inactivos"],
];

export const STOCK_FILTER_STATES: [string, string][] = [
  ["WITH", "Con stock"],
  ["LOW", "Bajo mínimo"],
  ["OUT", "Agotado"],
];

export const MOVEMENT_TYPES: [MovementType, string][] = [
  ["INITIAL", "Saldo inicial"],
  ["PURCHASE_RECEIPT", "Ingreso por compra"],
  ["CONSUMPTION", "Consumo"],
  ["RETURN", "Devolución"],
  ["TRANSFER_OUT", "Traslado (salida)"],
  ["TRANSFER_IN", "Traslado (entrada)"],
  ["ADJUSTMENT_IN", "Ajuste (entrada)"],
  ["ADJUSTMENT_OUT", "Ajuste (salida)"],
];

export const TRANSFER_STATES: [TransferStatus, string, Tone][] = [
  ["DRAFT", "Borrador", "neutral"],
  ["IN_TRANSIT", "En tránsito", "info"],
  ["RECEIVED", "Recibido", "success"],
  ["CANCELLED", "Anulado", "muted"],
];

export const COUNT_STATES: [CountStatus, string, Tone][] = [
  ["DRAFT", "Borrador", "neutral"],
  ["COUNTING", "En conteo", "info"],
  ["SUBMITTED", "Por aprobar", "warning"],
  ["APPROVED", "Aprobada", "success"],
  ["CANCELLED", "Anulada", "muted"],
];

/** Cantidad sin ceros de más: 2,5 · 1 250 (máximo 3 decimales). */
export function qty(value: number | null | undefined): string {
  if (value === null || value === undefined) return "—";
  return value.toLocaleString("es-PE", { maximumFractionDigits: 3 });
}

/** Costo unitario con hasta 4 decimales (el promedio no siempre es redondo). */
export function unitCost(value: number | null | undefined): string {
  if (value === null || value === undefined) return "—";
  return `S/ ${value.toLocaleString("es-PE", { minimumFractionDigits: 2, maximumFractionDigits: 4 })}`;
}

/** Enlace al documento de origen de un movimiento. */
export function sourceHref(source: MovementSource): string | null {
  if (!source) return null;
  return {
    work_order: `/work-orders/${source.id}`,
    project: `/projects/${source.id}`,
    transfer: `/inventory/transfers/${source.id}`,
    count: `/inventory/counts/${source.id}`,
    purchase_order: `/purchase-orders/${source.id}`,
  }[source.kind];
}

const HISTORY: Record<string, string> = {
  "inventory_item.create": "Artículo registrado",
  "inventory_item.update": "Datos actualizados",
  "inventory_warehouse.create": "Almacén registrado",
  "inventory_warehouse.update": "Datos actualizados",
  "inventory.initial": "Saldo inicial",
  "inventory.adjustment_in": "Ajuste de entrada",
  "inventory.adjustment_out": "Ajuste de salida",
  "inventory.consumption": "Consumo",
  "inventory.return": "Devolución",
  "inventory_transfer.create": "Traslado creado",
  "inventory_transfer.update": "Traslado editado",
  "inventory_transfer.ship": "Despachado",
  "inventory_transfer.receive": "Recibido",
  "inventory_transfer.cancel": "Anulado",
  "inventory_count.create": "Toma creada",
  "inventory_count.counting": "En conteo",
  "inventory_count.lines": "Conteo registrado",
  "inventory_count.submitted": "Enviada a aprobación",
  "inventory_count.approved": "Aprobada y ajustada",
  "inventory_count.cancelled": "Anulada",
};

export const inventoryHistoryLabel = (action: string) => HISTORY[action] ?? action;

/** Clave para un envío idempotente (un doble clic no registra dos veces). */
export const opKey = () => (typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`);
