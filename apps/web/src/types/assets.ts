import type { PaginatedResponse } from "@/types/customer";

export type AssetStatus = "ACTIVE" | "IN_REPAIR" | "FULLY_DEPRECIATED" | "DISPOSED";

export type AssetCategory = "COMPUTO" | "VEHICULO" | "MAQUINARIA" | "MOBILIARIO" | "HERRAMIENTA" | "OTRO";

export type AssetMethod = "STRAIGHT_LINE" | "DECLINING_BALANCE";

export type Ref = { id: string; name: string | null };

export type Asset = {
  id: string;
  code: string;
  name: string;
  description: string | null;
  category: AssetCategory;
  category_label: string;
  brand: string | null;
  model: string | null;
  serial_number: string | null;
  acquisition_date: string;
  in_service_date: string;
  acquisition_cost: number;
  salvage_value: number;
  useful_life_months: number;
  method: AssetMethod;
  method_label: string;
  annual_rate: number;
  tax_rate_pct: number | null;
  tax_warning: string | null;
  currency: string;
  account_code: string;
  account_label: string;
  opening_accumulated: number;
  depreciation_from: string;
  accumulated_depreciation: number;
  book_value: number;
  depreciated_pct: number;
  last_depreciated_period: string | null;
  next_amount: number;
  location: string | null;
  branch: Ref | null;
  custodian: Ref | null;
  cost_center: Ref | null;
  supplier: Ref | null;
  supplier_invoice: { id: string; doc_number: string | null } | null;
  status: AssetStatus;
  status_label: string;
  status_reason: string | null;
  next_maintenance_on: string | null;
  maintenance_due: boolean;
  disposal: { on: string; type: string; type_label: string; amount: number; reason: string } | null;
  notes: string | null;
  created_at: string;
  lock_version: number;
};

export type AssetKpis = {
  in_service: number;
  in_repair: number;
  cost: number;
  book_value: number;
  month: string;
  month_amount: number;
  month_pending: number;
  maintenance_due: number;
};

export type AssetList = PaginatedResponse<Asset> & { kpis: AssetKpis };

export type ScheduleRow = { period: string; amount: number; accumulated: number; book_value: number; projected: boolean; run_id: string | null };

export type CustodyMove = {
  id: string;
  moved_on: string;
  from_user: string | null;
  to_user: string | null;
  from_location: string | null;
  to_location: string | null;
  from_branch: string | null;
  to_branch: string | null;
  reason: string | null;
  by: string | null;
};

export type Maintenance = {
  id: string;
  performed_on: string;
  kind: "PREVENTIVE" | "CORRECTIVE";
  kind_label: string;
  description: string;
  supplier: Ref | null;
  cost: number;
  next_due_on: string | null;
  by: string | null;
};

export type AssetJournalEntry = { id: string; number: string; date: string; description: string; source: string; status: string };

export type AssetHistoryEntry = { action: string; at: string; user: string | null; metadata: Record<string, unknown> | null };

export type AssetDetail = Asset & {
  schedule: ScheduleRow[];
  custody: CustodyMove[];
  maintenances: Maintenance[];
  journal_entries: AssetJournalEntry[];
  history: AssetHistoryEntry[];
};

export type Option = { value: string; label: string };

export type AssetOptions = {
  categories: (Option & { life_months: number; tax_rate_pct: number; account: string; account_label: string })[];
  methods: Option[];
  disposal_types: Option[];
  users: { id: string; name: string; email: string }[];
  branches: { id: string; code: string; name: string }[];
  cost_centers: { id: string; code: string; name: string; active: boolean }[];
  suppliers: { id: string; name: string; tax_id: string | null }[];
  accounts: { code: string; name: string; type: string }[];
  current_period: string;
  last_closed_period: string;
};

export type InvoiceProposal = {
  invoice: {
    id: string;
    doc_number: string;
    description: string | null;
    status: string;
    supplier: { id: string; name: string };
    issue_date: string | null;
    currency: string;
    subtotal: number;
    base_pen: number;
    expense_account: string;
    expense_account_label: string;
    cost_center_id: string | null;
    is_asset_account: boolean;
  };
  registered: { id: string; code: string; name: string; cost: number; status: AssetStatus }[];
  remaining: number;
  suggested: { name: string; category: AssetCategory | null };
};

export type DepreciationRun = {
  id: string;
  period: string;
  origin: string;
  origin_label: string;
  assets: number;
  amount: number;
  at: string;
  user: string | null;
  journal_entry: { id: string; number: string; status: string } | null;
};

export type RunSummary = { periods: string[]; assets: number; lines: number; amount: number };
