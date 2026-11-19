import type { PaginatedResponse } from "@/types/customer";

export type HourBankStatus = "ACTIVE" | "SUSPENDED" | "CLOSED";
export type HourBankFrequency = "MONTHLY" | "QUARTERLY" | "YEARLY";
export type HourBankRollover = "NONE" | "NEXT_PERIOD";

/** Periodo abierto hoy, tal como viene en el listado y la ficha. */
export type HourBankCurrent = {
  id: string;
  period: string;
  period_start: string;
  period_end: string;
  hours_included: number;
  hours_rolled_in: number;
  available: number;
  hours_used: number;
  remaining: number;
  overage: number;
  pct: number;
  alert: boolean;
  alert_sent_at: string | null;
  status: "OPEN" | "CLOSED";
};

export type HourBank = {
  id: string;
  code: string;
  customer: { id: string; name: string | null };
  contract: { id: string; number: string };
  service: { id: string; name: string };
  contracted_service_id: string;
  hours_per_period: number;
  frequency: HourBankFrequency;
  frequency_label: string;
  rollover: HourBankRollover;
  rollover_label: string;
  max_rollover_hours: number;
  overage_rate: number;
  currency: string;
  alert_pct: number;
  starts_on: string;
  ends_on: string | null;
  status: HourBankStatus;
  status_label: string;
  status_reason: string | null;
  notes: string | null;
  owner_user_id: string | null;
  current: HourBankCurrent | null;
  lock_version: number;
};

export type HourBankKpis = { active: number; alert: number; over: number; overage_hours: number; overage_amount: number; overage_amount_usd: number };

export type HourBankList = PaginatedResponse<HourBank> & { kpis: HourBankKpis };

export type HourBankPeriod = {
  id: string;
  period: string;
  period_start: string;
  period_end: string;
  hours_included: number;
  hours_rolled_in: number;
  available: number;
  hours_used: number;
  remaining: number;
  overage_hours: number;
  overage_amount: number;
  hours_rolled_out: number;
  pct: number;
  alert_sent_at: string | null;
  status: "OPEN" | "CLOSED";
  status_label: string;
  closed_at: string | null;
  billable_event_id: string | null;
  event_status: string | null;
};

export type HourBankEntry = {
  id: string;
  date: string;
  hours: number;
  work: string | null;
  description: string | null;
  person?: string | null;
};

export type HourBankHistoryEntry = { action: string; user: string | null; at: string; metadata: Record<string, string | number | undefined> | null };

export type HourBankDetail = HourBank & {
  periods: HourBankPeriod[];
  entries: HourBankEntry[];
  history: HourBankHistoryEntry[];
};

export type HourBankOptions = {
  contracted_services: {
    id: string;
    contract_id: string;
    contract_number: string;
    customer: string | null;
    service: string;
    currency: string;
    start_date: string | null;
    end_date: string | null;
  }[];
  frequencies: { value: HourBankFrequency; label: string }[];
  rollover: { value: HourBankRollover; label: string }[];
};

export type PortalHourBank = {
  id: string;
  code: string;
  service: string;
  contract: string;
  frequency_label: string;
  hours_per_period: number;
  rollover: HourBankRollover;
  max_rollover_hours: number;
  overage_rate: number;
  currency: string;
  alert_pct: number;
  status: HourBankStatus;
  status_label: string;
  current: HourBankPeriod | null;
  entries: HourBankEntry[];
  periods: HourBankPeriod[];
};
