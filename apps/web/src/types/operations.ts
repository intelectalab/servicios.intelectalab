import type { BillingMode, Frequency, HistoryEntry } from "@/types/commercial";
import type { Customer } from "@/types/customer";

export type ContractedServiceStatus = "PENDING" | "ACTIVE" | "SUSPENDED" | "COMPLETED" | "CANCELLED";

export interface ContractedService {
  id: string;
  status: ContractedServiceStatus;
  status_reason: string | null;
  start_date: string | null;
  end_date: string | null;
  quantity: number;
  price: number;
  recurring: boolean;
  customer: Customer | null;
  service: { id: string; code: string; name: string; billing_mode: BillingMode; frequency: Frequency | null } | null;
  /** null si el contrato queda fuera del alcance de quien mira. */
  contract: { id: string; contract_number: string; status: string } | null;
  owner: { id: string; name: string } | null;
  work_orders_count: number;
  created_at: string;
  lock_version: number;
}

export interface ContractedServiceDetail extends ContractedService {
  work_orders: { id: string; code: string; title: string; status: WorkOrderStatus; scheduled_start: string | null; assignee: string | null }[];
  recurring_instance: { id: string; status: string; frequency: Frequency; next_cycle_date: string | null } | null;
  history: HistoryEntry[];
}

export type WorkOrderStatus = "PLANNED" | "ASSIGNED" | "IN_PROGRESS" | "BLOCKED" | "COMPLETED" | "CANCELLED";
export type WorkOrderPriority = "HIGH" | "NORMAL" | "LOW";
export type ChecklistStatus = "PENDING" | "IN_PROGRESS" | "COMPLETED" | "APPROVED";

export interface WorkOrder {
  id: string;
  code: string;
  title: string;
  status: WorkOrderStatus;
  priority: WorkOrderPriority;
  scheduled_start: string | null;
  scheduled_end: string | null;
  location: string | null;
  /** Ubicación de la visita, para el mapa y la ruta del técnico. */
  latitude: number | null;
  longitude: number | null;
  customer: Customer | null;
  assignee: { id: string; name: string } | null;
  checklist: { name: string; status: ChecklistStatus; total: number; done: number; required_pending: number } | null;
  blocked_reason: string | null;
  cancel_reason: string | null;
  created_at: string;
  lock_version: number;
}

export interface ChecklistItem {
  id: string;
  position: number;
  label: string;
  required: boolean;
  /** Se da por hecho solo al adjuntar su foto. */
  evidence_required: boolean;
  done: boolean;
  done_by: string | null;
  done_at: string | null;
  evidence_note: string | null;
  /** Foto de evidencia del ítem (último documento subido); null si no tiene. */
  evidence: { document_id?: string; file_name: string; size_bytes: number; version: number } | null;
  /** Todas las fotos de evidencia subidas al ítem (cada una como documento independiente). */
  evidences?: { document_id?: string; file_name: string; size_bytes: number; version: number }[];
}

export interface WorkOrderDetail extends WorkOrder {
  description: string | null;
  started_at: string | null;
  completed_at: string | null;
  service: { id: string; code: string; name: string; billing_mode: BillingMode } | null;
  /** null si el contrato o el servicio contratado quedan fuera del alcance de quien mira. */
  contract: { id: string; contract_number: string } | null;
  contracted_service: { id: string; status: ContractedServiceStatus } | null;
  creator: { id: string; name: string } | null;
  checklist_items: ChecklistItem[];
  checklist_review: { by: string | null; at: string; note: string | null } | null;
  hours: number;
  /** Lo que la orden dejó por facturar al completarse (servicios que se cobran por evento). */
  billable_event?: { id: string; status: string; amount: number; currency: string } | null;
  customer_contact?: { address: string | null };
  history: HistoryEntry[];
}

/** Listas de los filtros y del formulario de órdenes de trabajo. */
export interface WorkOrderOptions {
  technicians: { id: string; name: string }[];
  templates: { id: string; name: string; items: number; service_id: string | null }[];
  contracted_services: { id: string; service: string | null; service_id: string | null; customer: string | null }[];
}

export type ProjectStatus = "DRAFT" | "PLANNED" | "IN_PROGRESS" | "ON_HOLD" | "COMPLETED" | "CANCELLED";
export type TaskStatus = "TODO" | "IN_PROGRESS" | "BLOCKED" | "DONE" | "CANCELLED";
export type DeliverableStatus = "DRAFT" | "IN_REVIEW" | "RETURNED" | "APPROVED" | "DELIVERED";
export type EntryStatus = "SUBMITTED" | "APPROVED" | "REJECTED";

export interface ProjectMetrics {
  progress: number;
  tasks: number;
  done: number;
  hours: number;
  pending_hours: number;
  labor_cost: number;
  other_cost: number;
  /** Especialistas externos activos o completados: el subtotal de su orden de compra. */
  external_cost: number;
  cost: number;
  margin: number;
  margin_pct: number;
}

export interface Project {
  id: string;
  code: string;
  name: string;
  status: ProjectStatus;
  start_date: string | null;
  end_date: string | null;
  customer: Customer | null;
  manager: { id: string; name: string } | null;
  budget_revenue: number;
  budget_cost: number;
  budget_hours: number;
  metrics: ProjectMetrics;
  hold_reason: string | null;
  cancel_reason: string | null;
  created_at: string;
  lock_version: number;
}

export interface ProjectTask {
  id: string;
  title: string;
  description: string | null;
  status: TaskStatus;
  priority: WorkOrderPriority;
  estimate_hours: number;
  due_at: string | null;
  assignee: { id: string; name: string } | null;
  required_check: string | null;
  required_check_done: boolean;
  blocked_reason: string | null;
}

export interface Deliverable {
  id: string;
  name: string;
  status: DeliverableStatus;
  due_date: string | null;
  /** Nombre del archivo adjunto o, en los entregables anteriores, el enlace escrito. */
  document_ref: string | null;
  /** Archivo adjunto (última versión); null si no tiene o solo lleva un enlace. */
  document: DeliverableDocument | null;
  review_note: string | null;
  delivered_at: string | null;
}

export interface DeliverableDocument {
  id: string;
  title: string;
  category: string;
  visibility: "INTERNAL" | "PORTAL";
  version: number;
  file_name: string;
  size_bytes: number;
  sha256: string;
  antivirus_status: "PENDING" | "CLEAN" | "INFECTED" | "FAILED";
  /** Motor que lo analizó: "SIMULATED" mientras no haya uno real. */
  antivirus_engine: string | null;
}

export interface ProjectDetail extends Project {
  /** null si el contrato queda fuera del alcance de quien mira. */
  contract: { id: string; contract_number: string } | null;
  tasks: ProjectTask[];
  /** null si el rol no tiene permiso de ver entregables. */
  deliverables: Deliverable[] | null;
  history: HistoryEntry[];
  /** Gestión de servicios: fases e hitos, equipo, especialistas, bitácora, cambios, informes y rentabilidad. */
  service: ProjectService;
}

export interface ProjectOptions {
  people: { id: string; name: string }[];
  contracted_services: { id: string; service: string | null; customer: string | null }[];
}

export interface TimeEntry {
  id: string;
  user: { id: string; name: string } | null;
  /** Son las horas de quien mira: no las puede aprobar. */
  own: boolean;
  project: { id: string; code: string; name: string } | null;
  work_order: { id: string; code: string; title: string } | null;
  task: string | null;
  started_at: string;
  ended_at: string;
  hours: number;
  billable: boolean;
  cost: number;
  status: EntryStatus;
  description: string | null;
  reject_reason: string | null;
  lock_version: number;
}

export interface TimeEntryOptions {
  projects: { id: string; code: string; name: string; tasks: { id: string; title: string }[] }[];
  work_orders: { id: string; code: string; title: string }[];
}

export interface TimeSummary {
  mine: number;
  week_hours: number;
  to_approve: number;
  /** null si el rol no ve costos. */
  costs_to_approve: number | null;
}

export interface CostEntry {
  id: string;
  description: string;
  category: string;
  quantity: number;
  unit_cost: number;
  total: number;
  incurred_at: string | null;
  status: EntryStatus;
  reject_reason: string | null;
  project: { id: string; code: string; name: string } | null;
  creator: { id: string; name: string } | null;
  own: boolean;
  lock_version: number;
}

export type AgendaEventType = "MEETING" | "VISIT" | "MAINTENANCE" | "SESSION";
export type AgendaEventStatus = "SCHEDULED" | "DONE" | "CANCELLED";

export interface AgendaEvent {
  id: string;
  title: string;
  event_type: AgendaEventType;
  status: AgendaEventStatus;
  starts_at: string;
  ends_at: string;
  assignee: { id: string; name: string } | null;
  customer: { id: string; name: string | null } | null;
  location: string | null;
  notes: string | null;
  cancel_reason: string | null;
  /** El evento está a cargo de quien mira. */
  own: boolean;
  lock_version: number;
}

/** Orden de trabajo programada, tal como la muestra la agenda. */
export interface AgendaWorkOrder {
  id: string;
  code: string;
  title: string;
  status: WorkOrderStatus;
  starts_at: string;
  ends_at: string;
  assignee: { id: string; name: string } | null;
  customer: string | null;
}

export interface AgendaWeek {
  data: AgendaEvent[];
  /** null si quien mira no puede ver órdenes de trabajo. */
  work_orders: AgendaWorkOrder[] | null;
}

export interface AgendaOptions {
  people: { id: string; name: string }[];
  /** null si quien mira no puede ver clientes. */
  customers: { id: string; name: string }[] | null;
}

export interface FieldMaterial {
  id: string;
  item_id: string;
  code: string;
  name: string;
  unit: string;
  quantity: number;
  unit_cost: number;
  total_cost: number;
  reason: string | null;
  created_at: string;
}

export interface FieldStockItem {
  id: string;
  code: string;
  name: string;
  unit: string;
  barcode: string | null;
  available: number;
  avg_cost: number;
}

/** Visita pendiente de un técnico, tal como la muestra su app. */
export interface FieldOrder {
  id: string;
  code: string;
  title: string;
  status: WorkOrderStatus;
  priority: WorkOrderPriority;
  scheduled_start: string | null;
  location: string | null;
  latitude: number | null;
  longitude: number | null;
  customer: string | null;
  blocked_reason: string | null;
  checklist_status: ChecklistStatus | null;
  materials?: FieldMaterial[];
  checklist_items: {
    id: string;
    label: string;
    required: boolean;
    evidence_required: boolean;
    done: boolean;
    evidence: { document_id?: string; file_name: string; size_bytes: number; version: number } | null;
    evidences?: { document_id?: string; file_name: string; size_bytes: number; version: number }[];
  }[];
  lock_version: number;
}

export interface FieldRoute {
  /** Quien mira (sus cambios sin conexión se guardan a su nombre). */
  viewer_id: string;
  technician: { id: string; name: string | null };
  /** Técnicos cuya app puede ver quien mira; vacío si solo alcanza lo propio. */
  technicians: { id: string; name: string }[];
  /** Almacén móvil asignado al técnico (camioneta/maletín). */
  mobile_warehouse?: { id: string; code: string; name: string; kind?: string } | null;
  /** Artículos e inventario disponible en el almacén móvil para trabajar sin conexión. */
  stock_items?: FieldStockItem[];
  /** En el orden sugerido de recorrido. */
  orders: FieldOrder[];
}

/** Plantilla de checklist, como la muestra el listado. */
export interface ChecklistTemplate {
  id: string;
  name: string;
  description: string | null;
  active: boolean;
  /** Servicio del catálogo al que se asocia: se propone al crear su OT. */
  service: { id: string; code: string; name: string } | null;
  items_count: number;
  required_count: number;
  evidence_count: number;
  /** Órdenes de trabajo (a tu alcance) que copiaron esta plantilla. */
  work_orders_count: number;
  creator: string | null;
  created_at: string | null;
  updated_at: string | null;
  lock_version: number;
}

export interface ChecklistTemplateItem {
  id: string;
  position: number;
  label: string;
  required: boolean;
  evidence_required: boolean;
}

export interface ChecklistTemplateDetail extends ChecklistTemplate {
  items: ChecklistTemplateItem[];
  open_work_orders: number;
  history: HistoryEntry[];
}

export interface ChecklistTemplateSummary {
  active: number;
  inactive: number;
  required_items: number;
  with_evidence: number;
  with_service: number;
  open_work_orders: number;
}

export interface ChecklistTemplateOptions {
  services: { id: string; code: string; name: string; active: boolean }[];
}

// ------------------------------------------------------------------ Gestión de servicios

export type MilestoneStatus = "PENDING" | "IN_PROGRESS" | "AWAITING_CLIENT" | "COMPLETED" | "REJECTED" | "CANCELLED";

export interface ProjectPhase {
  id: string;
  position: number;
  name: string;
  starts_on: string | null;
  ends_on: string | null;
  status: "PENDING" | "IN_PROGRESS" | "DONE";
  status_label: string;
  milestones: number;
  completed: number;
}

export interface ProjectMilestone {
  id: string;
  phase_id?: string;
  position: number;
  name: string;
  description?: string;
  due_date?: string;
  hours_estimated?: number;
  client_approval_required: boolean;
  billing_amount?: number;
  status: MilestoneStatus;
  status_label: string;
  submitted_at?: string;
  decided_by?: string;
  decided_at?: string;
  decision_note?: string;
  completed_on?: string;
  cancel_reason?: string;
  billable_event_id?: string;
  event_status?: "PENDING" | "INVOICED" | "CANCELLED";
  overdue: boolean;
}

export interface ProjectMember {
  id: string;
  user_id: string;
  name: string;
  role: string | null;
  hours_allocated: number | null;
  hours_worked: number;
  hourly_cost: number;
  active: boolean;
  is_manager: boolean;
}

export type AssignmentStatus = "PROPOSED" | "ACTIVE" | "COMPLETED" | "CANCELLED";

export interface ExternalAssignment {
  id: string;
  supplier: { id: string; name: string | null };
  phase: { id: string; name: string } | null;
  scope: string;
  rate_type: "HOURLY" | "FIXED";
  rate_amount: number;
  currency: string;
  hours_estimated: number | null;
  hours_actual: number | null;
  estimated_amount: number;
  actual_amount: number | null;
  purchase_order: { id: string; number: string; status: string; subtotal: number; currency: string } | null;
  status: AssignmentStatus;
  status_label: string;
  cancel_reason: string | null;
  activated_at: string | null;
  completed_at: string | null;
}

export interface TechnicalLog {
  id: string;
  log_date: string;
  category: string;
  category_label: string;
  title: string;
  description: string;
  root_cause: string | null;
  solution: string | null;
  minutes: number | null;
  budget_impact: number | null;
  schedule_impact_days: number | null;
  author: string;
  milestone: { id: string; name: string } | null;
  specialist: { id: string; name: string | null } | null;
  created_at: string;
}

export type ChangeStatus = "DRAFT" | "SUBMITTED" | "APPROVED" | "REJECTED" | "APPLIED";

export interface ChangeRequest {
  id: string;
  code: string;
  title: string;
  description: string;
  origin: "CLIENT" | "INTERNAL";
  requested_by_name: string | null;
  impact_hours: number;
  impact_amount: number;
  currency: string;
  status: ChangeStatus;
  status_label: string;
  created_by: { id: string; name: string };
  created_at: string;
  submitted_at: string | null;
  decided_by: string | null;
  decided_at: string | null;
  decision_note: string | null;
  applied_by: string | null;
  applied_at: string | null;
  document: { id: string; title: string } | null;
}

export interface ReportSnapshot {
  project?: { code: string; name: string; status: string };
  progress?: number;
  hours?: { period: number; total: number; budget: number };
  milestones?: { name: string; status: string; due_date: string | null; completed_on: string | null }[];
  milestones_completed_in_period?: number;
  deliverables?: { name: string; status: string; delivered_at: string | null }[];
  changes?: { code: string; title: string; impact_hours: number }[];
  technical_work?: { category: string; total: number }[];
}

export interface ProjectReport {
  id: string;
  code: string;
  period_start: string;
  period_end: string;
  summary: string;
  snapshot: ReportSnapshot;
  status: "DRAFT" | "SENT";
  status_label: string;
  document_id?: string;
  sent_at?: string;
  sent_by?: string;
  sent_to?: string;
  created_by?: string;
  created_at: string;
}

export interface Profitability {
  revenue: number;
  billed: number;
  invoiced: number;
  pending_billing: number;
  billing_milestones: number;
  labor_cost: number;
  other_cost: number;
  external_cost: number;
  cost: number;
  profit: number;
  profit_pct: number | null;
  expected_margin: number;
  hours_pct: number | null;
  budget_pct: number | null;
  alert_pct: number;
  hours_alert: boolean;
  budget_alert: boolean;
}

export interface ProjectService {
  currency: string;
  phases: ProjectPhase[];
  milestones: ProjectMilestone[];
  members: ProjectMember[];
  external: ExternalAssignment[];
  logs: TechnicalLog[];
  change_requests: ChangeRequest[];
  reports: ProjectReport[];
  profitability: Profitability;
}

export interface ServiceOptions {
  suppliers: { id: string; name: string | null }[];
  people: { id: string; name: string }[];
  currency: string;
}
