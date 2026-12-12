import type { Tone } from "@/components/ui/proto";

export type LegalPageSlug = "terminos" | "privacidad" | "cookies" | "nivel-de-servicio";
export type LegalStatus = "DRAFT" | "PUBLISHED" | "REPLACED";

export const LEGAL_TABS: [LegalPageSlug, string][] = [
  ["terminos", "Términos y condiciones"],
  ["privacidad", "Política de privacidad"],
  ["cookies", "Política de cookies"],
  ["nivel-de-servicio", "Nivel de servicio"],
];

export const LEGAL_STATES: Record<LegalStatus, [string, Tone]> = {
  DRAFT: ["Borrador", "warning"],
  PUBLISHED: ["Publicada", "success"],
  REPLACED: ["Reemplazada", "muted"],
};

export interface LegalVersionRow {
  id: string;
  version: number;
  title: string;
  change_summary: string | null;
  status: LegalStatus;
  legal_reviewed: boolean;
  reviewed_at: string | null;
  reviewed_by_name: string | null;
  published_at: string | null;
  published_by_name: string | null;
  replaced_at: string | null;
  updated_at: string;
  acceptances: number;
}

export interface LegalList {
  kind: string;
  name: string;
  page: LegalPageSlug;
  accepted_on_signup: boolean;
  data: LegalVersionRow[];
  current: LegalVersionRow | null;
  draft: LegalVersionRow | null;
  totals: { versions: number; acceptances: number; acceptances_current: number };
}

export interface LegalVersion {
  id: string;
  kind: string;
  name: string;
  page: LegalPageSlug;
  version: number;
  title: string;
  body_html: string;
  change_summary: string | null;
  status: LegalStatus;
  legal_reviewed: boolean;
  reviewed_at: string | null;
  reviewed_by_name: string | null;
  published_at: string | null;
  published_by_name: string | null;
  replaced_at: string | null;
  updated_at: string;
  lock_version: number;
}

export interface LegalAcceptance {
  id: string;
  version: number;
  email: string;
  company_name: string | null;
  ruc: string | null;
  ip: string | null;
  user_agent: string | null;
  accepted_at: string;
}
