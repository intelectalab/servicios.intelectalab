import type { HistoryEntry } from "@/types/commercial";

export type ItemKind = "MATERIAL" | "REPUESTO" | "CONSUMIBLE" | "HERRAMIENTA";
export type WarehouseKind = "MAIN" | "BRANCH" | "MOBILE";
export type MovementType = "INITIAL" | "PURCHASE_RECEIPT" | "CONSUMPTION" | "RETURN" | "TRANSFER_OUT" | "TRANSFER_IN" | "ADJUSTMENT_IN" | "ADJUSTMENT_OUT";
export type TransferStatus = "DRAFT" | "IN_TRANSIT" | "RECEIVED" | "CANCELLED";
export type CountStatus = "DRAFT" | "COUNTING" | "SUBMITTED" | "APPROVED" | "CANCELLED";

type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; per_page: number };

export type Item = {
  id: string;
  code: string;
  name: string;
  kind: ItemKind;
  kind_label: string;
  unit: string;
  unit_label: string;
  track_stock: boolean;
  min_stock: number;
  reorder_qty: number;
  default_cost: number;
  currency: string;
  account_code: string;
  account_label: string;
  barcode: string | null;
  description: string | null;
  active: boolean;
  stock_qty: number;
  stock_value: number;
  avg_cost: number | null;
  low_stock: boolean;
  created_at: string;
  lock_version: number;
};

export type ItemList = Page<Item> & { kpis: { active: number; value: number; low: number; out: number } };

export type WarehouseRef = { id: string; code: string; name: string; kind: WarehouseKind; kind_label: string; custodian?: string | null; active?: boolean };

export type ItemStock = {
  warehouse: WarehouseRef;
  quantity: number;
  avg_cost: number;
  value: number;
  low: boolean;
  last_movement_at: string | null;
};

export type ItemDetail = Item & {
  stock: ItemStock[];
  purchase_orders: { id: string; number: string; status: string; pending: number }[];
  history: HistoryEntry[];
};

export type InventoryOptions = {
  kinds: { value: ItemKind; label: string; account: string }[];
  units: { value: string; label: string }[];
  accounts: { code: string; name: string; label?: string }[];
  warehouses: { id: string; code: string; name: string; kind: WarehouseKind; kind_label: string; active: boolean; custodian_id: string | null; custodian: string | null }[];
  items: { id: string; code: string; name: string; unit: string; barcode: string | null; default_cost: number }[];
  movement_types: { value: MovementType; label: string }[];
};

export type Warehouse = {
  id: string;
  code: string;
  name: string;
  kind: WarehouseKind;
  kind_label: string;
  branch: { id: string; name: string } | null;
  custodian: { id: string; name: string } | null;
  address: string | null;
  notes: string | null;
  active: boolean;
  items_count: number;
  stock_value: number;
  low_count: number;
  created_at: string;
  lock_version: number;
};

export type WarehouseList = Page<Warehouse> & { kpis: { active: number; mobile: number; value: number; in_transit: number } };

export type WarehouseOptions = {
  kinds: { value: WarehouseKind; label: string }[];
  branches: { id: string; code: string; name: string }[];
  users: { id: string; name: string; email: string }[];
  my_branch_id: string | null;
  scope: string;
};

export type StockRow = {
  id: string;
  item: { id: string; code: string; name: string; kind: ItemKind; kind_label: string; unit: string; active: boolean };
  warehouse: WarehouseRef;
  quantity: number;
  reserved: number;
  available: number;
  min_stock: number;
  reorder_qty: number;
  avg_cost: number;
  value: number;
  low: boolean;
  last_movement_at: string | null;
};

export type StockList = Page<StockRow> & { kpis: { value: number; lines: number; low: number; consumed_month: number; month: string } };

export type MovementSource = { kind: "work_order" | "project" | "transfer" | "count" | "purchase_order"; id: string; label: string } | null;

export type Movement = {
  id: string;
  number: string;
  type: MovementType;
  type_label: string;
  direction: "IN" | "OUT";
  item: { id: string; code: string; name: string; unit: string };
  warehouse: { id: string; code: string; name: string };
  quantity: number;
  unit_cost: number;
  total_cost: number;
  balance_after: number;
  avg_cost_after: number;
  reason: string | null;
  source: MovementSource;
  reverses_id: string | null;
  returned: number;
  moved_at: string;
  user: string | null;
};

export type MaterialRow = Movement & { pending: number; net_cost: number; can_return: boolean };

export type Materials = { data: MaterialRow[]; total: number; locked: boolean };

export type Valuation = {
  date: string;
  total: number;
  by_warehouse: { warehouse: { id: string; code: string; name: string; kind_label: string }; items: number; value: number }[];
  by_kind: { kind: ItemKind; label: string; items: number; value: number }[];
  lines: { item: { id: string; code: string; name: string; unit: string; kind_label: string }; warehouse: { id: string; code: string; name: string; kind_label: string }; quantity: number; avg_cost: number; value: number }[];
};

export type Transfer = {
  id: string;
  number: string;
  status: TransferStatus;
  status_label: string;
  from: { id: string; label: string };
  to: { id: string; label: string };
  lines_count: number;
  shipped_value: number;
  shipped_at: string | null;
  received_at: string | null;
  difference_reason: string | null;
  cancel_reason: string | null;
  note: string | null;
  created_at: string;
  created_by: string | null;
  lock_version: number;
};

export type TransferList = Page<Transfer> & { kpis: { draft: number; in_transit: number; to_receive: number; in_transit_value: number } };

export type TransferLine = {
  id: string;
  item: { id: string; code: string; name: string; unit: string };
  quantity: number;
  received_quantity: number | null;
  available: number;
  unit_cost: number;
  value: number;
};

export type TransferDetail = Transfer & { lines: TransferLine[]; can_ship: boolean; can_receive: boolean; history: HistoryEntry[] };

export type Count = {
  id: string;
  number: string;
  status: CountStatus;
  status_label: string;
  warehouse: { id: string; label: string };
  lines_count: number;
  counted_count: number;
  diff_count: number;
  diff_value: number;
  started_at: string | null;
  submitted_at: string | null;
  approved_at: string | null;
  approved_by: string | null;
  created_by: string | null;
  own: boolean;
  cancel_reason: string | null;
  note: string | null;
  created_at: string;
  lock_version: number;
};

export type CountList = Page<Count> & { kpis: { open: number; to_approve: number; approved_year: number; adjusted_year: number } };

export type CountLine = {
  id: string;
  item: { id: string; code: string; name: string; unit: string; barcode: string | null };
  system_qty: number;
  counted_qty: number | null;
  difference: number | null;
  unit_cost: number;
  difference_value: number | null;
  counted_by: string | null;
  counted_at: string | null;
};

export type CountDetail = Count & { lines: CountLine[]; can_approve: boolean; journal_entry: { id: string; entry_number: string } | null; history: HistoryEntry[] };
