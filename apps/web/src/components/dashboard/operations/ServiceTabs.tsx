"use client";

import { useEffect, useMemo, useState, type ReactNode } from "react";
import { Check, Download, FileText, Pencil, Plus, Send, Trash2, Upload } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { customerName, money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { sha256Of } from "@/lib/documents";
import { downloadDocumentPdf, type PdfDocument } from "@/lib/document-pdf";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import { ASSIGNMENT_STATES, CHANGE_STATES, LOG_CATEGORIES, MILESTONE_STATES, PHASE_TONES, hoursText } from "@/lib/operations";
import { useAccess } from "@/lib/access-context";
import {
  Badge, Btn, Card, Chip, ExportButtons, Field, FormGrid, INPUT, Kv, Modal, Notice, SearchSelect, TD, TH,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type {
  ChangeRequest, ExternalAssignment, ProjectDetail, ProjectMember, ProjectMilestone, ProjectPhase, ProjectReport,
  ServiceOptions, TechnicalLog,
} from "@/types/operations";

type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;
/** Acción sobre la ficha: llama a la API y la refresca con lo que devuelve. */
export type Act = (path: string, method: "POST" | "PUT" | "PATCH" | "DELETE", body: unknown, done: string) => Promise<boolean>;
/** Acción que pide un motivo antes de ejecutarse. */
export type AskReason = (spec: { title: string; text: string; label: string; confirm: string; run: (reason: string) => Promise<boolean> }) => void;

type TabProps = { project: ProjectDetail; act: Act; busy: boolean; toast: Toast; ask: AskReason };

const LINK = "text-[color:var(--p-brand-text)] hover:underline";
const TABLE_PAD = "sm:px-2.5 sm:pb-2.5 sm:[&_tbody_tr:last-child>td]:border-b-0";
const CHECKBOX = "mt-0.5 h-4 w-4 cursor-pointer rounded border-[color:var(--p-field-border)] accent-[#1B8FC9]";
const num = (value: string) => (value === "" ? null : Number(value));
const str = (value: number | null | undefined) => (value === null || value === undefined ? "" : String(value));

/** Tabla de la ficha con su pie de exportar (no se pagina: son las filas del proyecto). */
function Table<T>({
  head, rows, render, empty, exportSpec, toast,
}: {
  head: string[];
  rows: T[];
  render: (row: T) => ReactNode;
  empty: string;
  exportSpec: { file: string; title: string; columns: ExportColumn<T>[]; context: string };
  toast: Toast;
}) {
  const [busy, setBusy] = useState(false);

  async function run(format: "xlsx" | "csv") {
    setBusy(true);
    try {
      await recordExport("projects", format, rows.length, false, exportSpec.context);
      if (format === "xlsx") await exportXlsx(exportSpec.file, exportSpec.title, exportSpec.columns, rows);
      else exportCsv(exportSpec.file, exportSpec.columns, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setBusy(false);
    }
  }

  if (!rows.length) return <p className="app-muted px-5 pb-5">{empty}</p>;

  return (
    <>
      <div className={`proto-tbl-wrap overflow-x-auto ${TABLE_PAD}`}>
        <table className="proto-tbl w-full border-collapse text-[13px]">
          <thead>
            <tr>{head.map((label) => <th key={label} className={TH}>{label}</th>)}</tr>
          </thead>
          <tbody>{rows.map(render)}</tbody>
        </table>
      </div>
      <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
        <ExportButtons permission="projects.export" total={rows.length} busy={busy} onExport={run} />
        <span className="app-muted text-xs">{rows.length} {rows.length === 1 ? "registro" : "registros"}</span>
      </div>
    </>
  );
}

/** Pie de un formulario: cancelar y guardar con su permiso. */
function Footer({ onClose, onSave, saving, label, permission }: { onClose: () => void; onSave: () => void; saving: boolean; label: string; permission: string }) {
  return (
    <>
      <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
      <Btn onClick={onSave} disabled={saving} permission={permission}>{label}</Btn>
    </>
  );
}

function useServiceOptions(projectId: string, wanted: boolean) {
  const [options, setOptions] = useState<ServiceOptions | null>(null);
  useEffect(() => {
    if (!wanted || options) return;
    let cancelled = false;
    apiFetch<ServiceOptions>(`/v1/projects/${projectId}/service-options`)
      .then((next) => { if (!cancelled) setOptions(next); })
      .catch(() => { if (!cancelled) setOptions({ suppliers: [], people: [], currency: "PEN" }); });
    return () => { cancelled = true; };
  }, [projectId, wanted, options]);
  return options;
}

// ====================================================================== Plan: fases e hitos

export function PlanTab({ project, act, busy, toast, ask }: TabProps) {
  const { phases, milestones, currency } = project.service;
  const [phaseForm, setPhaseForm] = useState<{ phase?: ProjectPhase } | null>(null);
  const [milestoneForm, setMilestoneForm] = useState<{ milestone?: ProjectMilestone } | null>(null);
  const open = ["DRAFT", "PLANNED", "IN_PROGRESS", "ON_HOLD"].includes(project.status);
  const running = project.status === "IN_PROGRESS";
  const closedNote = open ? undefined : "Proyecto cerrado";
  const phaseName = (id?: string) => phases.find((phase) => phase.id === id)?.name ?? "Sin fase";
  const awaiting = milestones.filter((m) => m.status === "AWAITING_CLIENT").length;

  const columns: ExportColumn<ProjectMilestone>[] = [
    { label: "Fase", value: (m) => phaseName(m.phase_id), width: 22 },
    { label: "Hito", value: (m) => m.name, width: 36 },
    { label: "Vence", value: (m) => shortDate(m.due_date), width: 14, kind: "center" },
    { label: "Horas estimadas", value: (m) => m.hours_estimated ?? "", width: 12, kind: "number" },
    { label: "Aprobación del cliente", value: (m) => (m.client_approval_required ? "Sí" : "No"), width: 12, kind: "center" },
    { label: "Monto a facturar", value: (m) => m.billing_amount ?? "", width: 16, kind: "money", currency: () => currency },
    { label: "Estado", value: (m) => m.status_label, width: 20, kind: "status", tone: (m) => (m.status === "COMPLETED" ? "success" : m.status === "REJECTED" ? "warning" : "neutral") },
    { label: "Completado", value: (m) => shortDate(m.completed_on), width: 14, kind: "center" },
  ];

  const step = (m: ProjectMilestone, path: string, done: string) => act(`milestones/${m.id}/${path}`, "POST", null, done);

  return (
    <>
      {awaiting > 0 && (
        <Notice>{awaiting === 1 ? "1 hito espera" : `${awaiting} hitos esperan`} la aprobación del cliente en su portal.</Notice>
      )}
      <Card
        title="Fases"
        flush
        actions={
          <Btn size="sm" variant="secondary" onClick={() => setPhaseForm({})} permission="projects.manage" disabled={!open || busy} title={closedNote}>
            <Plus size={14} />
            <span>Nueva fase</span>
          </Btn>
        }
      >
        {phases.length ? (
          <ol className="grid gap-2.5 px-5 pb-5 sm:grid-cols-2 xl:grid-cols-3">
            {phases.map((phase, index) => {
              const pct = phase.milestones ? Math.round((phase.completed / phase.milestones) * 100) : 0;
              return (
                <li key={phase.id} className="rounded-xl border border-[color:var(--app-border)] p-3">
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <span className="app-muted text-[11px] font-semibold uppercase tracking-[.06em]">Fase {index + 1}</span>
                      <strong className="block font-semibold leading-snug">{phase.name}</strong>
                    </div>
                    <div className="flex items-center gap-1">
                      <Badge tone={PHASE_TONES[phase.status]}>{phase.status_label}</Badge>
                      {open && (
                        <Btn size="sm" variant="ghost" permission="projects.manage" disabled={busy} onClick={() => setPhaseForm({ phase })} aria-label={`Editar fase ${phase.name}`}>
                          <Pencil size={13} />
                        </Btn>
                      )}
                    </div>
                  </div>
                  <div className="app-muted mt-1 text-xs">
                    {phase.starts_on || phase.ends_on ? `${shortDate(phase.starts_on)} → ${shortDate(phase.ends_on)}` : "Sin fechas"}
                    {" · "}{phase.completed}/{phase.milestones} hitos
                  </div>
                  <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-[var(--app-surface-muted)]">
                    <div className="h-full rounded-full bg-[var(--p-accent,#1B8FC9)]" style={{ width: `${pct}%` }} />
                  </div>
                </li>
              );
            })}
          </ol>
        ) : (
          <p className="app-muted px-5 pb-5">Sin fases. Agrupa los hitos del servicio en fases para ver su avance.</p>
        )}
      </Card>

      <Card
        title="Hitos"
        flush
        actions={
          <Btn size="sm" variant="secondary" onClick={() => setMilestoneForm({})} permission="projects.manage" disabled={!open || busy} title={closedNote}>
            <Plus size={14} />
            <span>Nuevo hito</span>
          </Btn>
        }
      >
        <Table
          head={["Hito", "Fase", "Vence", "Cliente", "Facturación", "Estado", "Acciones"]}
          rows={milestones}
          empty="Sin hitos."
          toast={toast}
          exportSpec={{ file: `hitos-${project.code}`, title: `Hitos · ${project.code}`, columns, context: `project=${project.code}&table=milestones` }}
          render={(m) => {
            const editable = open && ["PENDING", "IN_PROGRESS", "REJECTED"].includes(m.status);
            const [label, tone] = stateOf(MILESTONE_STATES, m.status);
            return (
              <tr key={m.id}>
                <td className={TD} data-label="Hito">
                  <strong className="font-semibold">{m.name}</strong>
                  {m.description && <small className="app-muted block text-xs">{m.description}</small>}
                  {m.status === "REJECTED" && m.decision_note && (
                    <small className="block text-xs text-[color:var(--p-warning-text)]">Observación del cliente: {m.decision_note}</small>
                  )}
                  {m.status === "CANCELLED" && m.cancel_reason && <small className="app-muted block text-xs">Cancelado: {m.cancel_reason}</small>}
                </td>
                <td className={TD} data-label="Fase">{phaseName(m.phase_id)}</td>
                <td className={TD} data-label="Vence">
                  <span className={m.overdue ? "text-[color:var(--p-danger-text)]" : undefined}>{shortDate(m.due_date)}</span>
                  {m.hours_estimated ? <small className="app-muted block text-xs">{hoursText(m.hours_estimated)} est.</small> : null}
                </td>
                <td className={TD} data-label="Cliente">
                  {m.client_approval_required ? (
                    <>
                      <span>Aprueba el cliente</span>
                      {m.decided_by && <small className="app-muted block text-xs">{m.decided_by} · {dateTime(m.decided_at ?? "")}</small>}
                    </>
                  ) : <span className="app-muted">No requiere</span>}
                </td>
                <td className={TD} data-label="Facturación">
                  {m.billing_amount ? (
                    <>
                      <span>{money(m.billing_amount, currency)} + IGV</span>
                      {m.event_status && <small className="app-muted block text-xs">{m.event_status === "INVOICED" ? "Facturado" : m.event_status === "PENDING" ? "Por facturar" : "Evento anulado"}</small>}
                    </>
                  ) : <span className="app-muted">—</span>}
                </td>
                <td className={TD} data-label="Estado"><Badge tone={tone}>{label}</Badge></td>
                <td className={TD} data-label="Acciones">
                  <div className="flex flex-wrap gap-1.5">
                    {editable && (
                      <Btn size="sm" variant="ghost" permission="projects.manage" disabled={busy} onClick={() => setMilestoneForm({ milestone: m })}>Editar</Btn>
                    )}
                    {m.status === "PENDING" && (
                      <Btn size="sm" variant="secondary" permission="projects.manage" disabled={busy || !running} title={running ? undefined : "Los hitos avanzan con el proyecto en ejecución"} onClick={() => step(m, "start", "Hito iniciado")}>
                        Iniciar
                      </Btn>
                    )}
                    {(m.status === "IN_PROGRESS" || m.status === "REJECTED") && m.client_approval_required && (
                      <Btn size="sm" variant="secondary" permission="projects.manage" disabled={busy || !running} title={running ? undefined : "Los hitos avanzan con el proyecto en ejecución"} onClick={() => step(m, "submit", "Hito enviado al cliente")}>
                        <Send size={13} />
                        <span>Enviar al cliente</span>
                      </Btn>
                    )}
                    {m.status === "IN_PROGRESS" && !m.client_approval_required && (
                      <Btn size="sm" variant="secondary" permission="projects.manage" disabled={busy || !running} title={running ? undefined : "Los hitos avanzan con el proyecto en ejecución"} onClick={() => step(m, "complete", m.billing_amount ? "Hito completado: quedó por facturar" : "Hito completado")}>
                        <Check size={13} />
                        <span>Completar</span>
                      </Btn>
                    )}
                    {m.status === "AWAITING_CLIENT" && <span className="app-muted text-xs">Esperando al cliente desde {dateTime(m.submitted_at ?? "")}</span>}
                    {editable && (
                      <Btn
                        size="sm" variant="danger-ghost" permission="projects.approve" disabled={busy}
                        onClick={() => ask({ title: "Cancelar hito", text: m.name, label: "Motivo de la cancelación", confirm: "Cancelar hito", run: (reason) => act(`milestones/${m.id}/cancel`, "POST", { reason }, "Hito cancelado") })}
                      >
                        Cancelar
                      </Btn>
                    )}
                    {m.status === "COMPLETED" && m.completed_on && <span className="app-muted text-xs">Completado el {shortDate(m.completed_on)}</span>}
                  </div>
                </td>
              </tr>
            );
          }}
        />
      </Card>

      {phaseForm && <PhaseModal phase={phaseForm.phase} act={act} onClose={() => setPhaseForm(null)} />}
      {milestoneForm && <MilestoneModal milestone={milestoneForm.milestone} phases={phases} currency={currency} act={act} onClose={() => setMilestoneForm(null)} />}
    </>
  );
}

function PhaseModal({ phase, act, onClose }: { phase?: ProjectPhase; act: Act; onClose: () => void }) {
  const [name, setName] = useState(phase?.name ?? "");
  const [start, setStart] = useState(phase?.starts_on ?? "");
  const [end, setEnd] = useState(phase?.ends_on ?? "");
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function save() {
    if (!name.trim()) return setError("El nombre es obligatorio.");
    if (start && end && end < start) return setError("El fin no puede ser anterior al inicio.");
    setSaving(true);
    const ok = await act(phase ? `phases/${phase.id}` : "phases", phase ? "PUT" : "POST", { name: name.trim(), starts_on: start || null, ends_on: end || null }, phase ? "Fase actualizada" : "Fase creada");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={phase ? "Editar fase" : "Nueva fase"} size="sm" onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label={phase ? "Guardar" : "Crear fase"} permission="projects.manage" />}>
      <FormGrid>
        <Field label="Nombre" required span={3} error={error}>
          <input className={INPUT} value={name} onChange={(e) => setName(e.target.value)} maxLength={150} autoFocus />
        </Field>
        <Field label="Inicio"><input className={INPUT} type="date" value={start} onChange={(e) => setStart(e.target.value)} /></Field>
        <Field label="Fin" span={2}><input className={INPUT} type="date" value={end} min={start || undefined} onChange={(e) => setEnd(e.target.value)} /></Field>
      </FormGrid>
    </Modal>
  );
}

function MilestoneModal({ milestone, phases, currency, act, onClose }: { milestone?: ProjectMilestone; phases: ProjectPhase[]; currency: string; act: Act; onClose: () => void }) {
  const [name, setName] = useState(milestone?.name ?? "");
  const [description, setDescription] = useState(milestone?.description ?? "");
  const [phase, setPhase] = useState(milestone?.phase_id ?? "");
  const [due, setDue] = useState(milestone?.due_date ?? "");
  const [hours, setHours] = useState(str(milestone?.hours_estimated));
  const [client, setClient] = useState(milestone?.client_approval_required ?? false);
  const [amount, setAmount] = useState(str(milestone?.billing_amount));
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function save() {
    if (!name.trim()) return setError("El nombre es obligatorio.");
    if (amount !== "" && Number(amount) <= 0) return setError("El monto a facturar debe ser mayor que cero.");
    setSaving(true);
    const ok = await act(milestone ? `milestones/${milestone.id}` : "milestones", milestone ? "PUT" : "POST", {
      name: name.trim(), description: description.trim() || null, phase_id: phase || null, due_date: due || null,
      hours_estimated: num(hours), client_approval_required: client, billing_amount: num(amount),
    }, milestone ? "Hito actualizado" : "Hito creado");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={milestone ? "Editar hito" : "Nuevo hito"} onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label={milestone ? "Guardar" : "Crear hito"} permission="projects.manage" />}>
      <FormGrid>
        <Field label="Nombre" required span={3} error={error}>
          <input className={INPUT} value={name} onChange={(e) => setName(e.target.value)} maxLength={200} autoFocus />
        </Field>
        <Field label="Descripción" span={3}>
          <textarea className={`${INPUT} min-h-[70px]`} value={description} onChange={(e) => setDescription(e.target.value)} maxLength={5000} />
        </Field>
        <Field label="Fase">
          <PickSelect className={INPUT} ariaLabel="Fase" value={phase} onChange={setPhase} options={[["", "Sin fase"], ...phases.map((p): [string, string] => [p.id, p.name])]} />
        </Field>
        <Field label="Vence"><input className={INPUT} type="date" value={due} onChange={(e) => setDue(e.target.value)} /></Field>
        <Field label="Horas estimadas"><input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} /></Field>
        <Field label={`Monto a facturar (${currency === "USD" ? "US$" : "S/"}, sin IGV)`} span={2} hint="Al completarse, queda en Por facturar una sola vez.">
          <input className={INPUT} type="number" min="0" step="0.01" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
        </Field>
        <label className="flex items-start gap-2 self-center text-[13px] md:col-span-3">
          <input type="checkbox" className={CHECKBOX} checked={client} onChange={(e) => setClient(e.target.checked)} />
          <span>Requiere la aprobación del cliente <small className="app-muted block text-xs">Solo el cliente lo da por completado, desde su portal.</small></span>
        </label>
      </FormGrid>
    </Modal>
  );
}

// ====================================================================== Equipo y especialistas

export function TeamTab({ project, act, busy, toast, ask }: TabProps) {
  const { members, external, phases, currency } = project.service;
  const [memberForm, setMemberForm] = useState<{ member?: ProjectMember } | null>(null);
  const [assignmentForm, setAssignmentForm] = useState<{ assignment?: ExternalAssignment } | null>(null);
  const [activating, setActivating] = useState<ExternalAssignment | null>(null);
  const [completing, setCompleting] = useState<ExternalAssignment | null>(null);
  const options = useServiceOptions(project.id, Boolean(memberForm || assignmentForm));
  const open = ["DRAFT", "PLANNED", "IN_PROGRESS", "ON_HOLD"].includes(project.status);
  const closedNote = open ? undefined : "Proyecto cerrado";

  const memberColumns: ExportColumn<ProjectMember>[] = [
    { label: "Persona", value: (m) => m.name, width: 28 },
    { label: "Papel", value: (m) => m.role ?? "", width: 22 },
    { label: "Horas asignadas", value: (m) => m.hours_allocated ?? "", width: 14, kind: "number" },
    { label: "Horas aprobadas", value: (m) => m.hours_worked, width: 14, kind: "number" },
    { label: "Costo por hora", value: (m) => m.hourly_cost, width: 14, kind: "money" },
  ];
  const externalColumns: ExportColumn<ExternalAssignment>[] = [
    { label: "Especialista", value: (a) => a.supplier.name ?? "", width: 28 },
    { label: "Fase", value: (a) => a.phase?.name ?? "", width: 18 },
    { label: "Alcance", value: (a) => a.scope, width: 40 },
    { label: "Tarifa", value: (a) => `${money(a.rate_amount, a.currency)}${a.rate_type === "HOURLY" ? " / h" : " fija"}`, width: 16 },
    { label: "Estimado", value: (a) => a.estimated_amount, width: 14, kind: "money", currency: (a) => a.currency },
    { label: "Real (OC)", value: (a) => a.actual_amount ?? "", width: 14, kind: "money", currency: (a) => a.currency },
    { label: "Orden de compra", value: (a) => a.purchase_order?.number ?? "", width: 18 },
    { label: "Estado", value: (a) => a.status_label, width: 14, kind: "status", tone: (a) => (a.status === "ACTIVE" ? "info" : a.status === "COMPLETED" ? "success" : "neutral") },
  ];

  return (
    <>
      <Card
        title="Equipo interno"
        flush
        actions={
          <Btn size="sm" variant="secondary" onClick={() => setMemberForm({})} permission="projects.manage" disabled={!open || busy} title={closedNote}>
            <Plus size={14} />
            <span>Agregar persona</span>
          </Btn>
        }
      >
        <Table
          head={["Persona", "Papel", "Horas asignadas", "Horas aprobadas", "Costo por hora", "Acciones"]}
          rows={members}
          empty="Sin personas en el equipo. Quien está en el equipo ve el proyecto aunque su alcance sea solo lo propio."
          toast={toast}
          exportSpec={{ file: `equipo-${project.code}`, title: `Equipo · ${project.code}`, columns: memberColumns, context: `project=${project.code}&table=members` }}
          render={(m) => {
            const over = m.hours_allocated !== null && m.hours_worked > m.hours_allocated;
            return (
              <tr key={m.id}>
                <td className={TD} data-label="Persona">
                  <strong className="font-semibold">{m.name}</strong>
                  {m.is_manager && <small className="app-muted block text-xs">Responsable del proyecto</small>}
                  {!m.active && <small className="block text-xs text-[color:var(--p-warning-text)]">Sin acceso vigente a la empresa</small>}
                </td>
                <td className={TD} data-label="Papel">{m.role ?? <span className="app-muted">—</span>}</td>
                <td className={TD} data-label="Horas asignadas">{m.hours_allocated !== null ? hoursText(m.hours_allocated) : "—"}</td>
                <td className={TD} data-label="Horas aprobadas">
                  <span className={over ? "text-[color:var(--p-danger-text)]" : undefined}>{hoursText(m.hours_worked)}</span>
                </td>
                <td className={TD} data-label="Costo por hora">{money(m.hourly_cost)}</td>
                <td className={TD} data-label="Acciones">
                  <div className="flex flex-wrap gap-1.5">
                    <Btn size="sm" variant="ghost" permission="projects.manage" disabled={!open || busy} onClick={() => setMemberForm({ member: m })}>Editar</Btn>
                    <Btn size="sm" variant="danger-ghost" permission="projects.manage" disabled={!open || busy} onClick={() => act(`members/${m.id}`, "DELETE", null, "Persona retirada del equipo")} aria-label={`Retirar a ${m.name}`}>
                      <Trash2 size={13} />
                      <span>Retirar</span>
                    </Btn>
                  </div>
                </td>
              </tr>
            );
          }}
        />
      </Card>

      <Card
        title="Especialistas externos"
        flush
        actions={
          <Btn size="sm" variant="secondary" onClick={() => setAssignmentForm({})} permission="projects.manage" disabled={!open || busy} title={closedNote}>
            <Plus size={14} />
            <span>Proponer especialista</span>
          </Btn>
        }
      >
        <Table
          head={["Especialista", "Alcance", "Tarifa", "Estimado", "Real", "Orden de compra", "Estado", "Acciones"]}
          rows={external}
          empty="Sin especialistas externos. Un especialista es un proveedor y se activa con su orden de compra aprobada."
          toast={toast}
          exportSpec={{ file: `especialistas-${project.code}`, title: `Especialistas externos · ${project.code}`, columns: externalColumns, context: `project=${project.code}&table=external` }}
          render={(a) => {
            const [label, tone] = stateOf(ASSIGNMENT_STATES, a.status);
            return (
              <tr key={a.id}>
                <td className={TD} data-label="Especialista">
                  <strong className="font-semibold">{a.supplier.name ?? "Proveedor"}</strong>
                  {a.phase && <small className="app-muted block text-xs">{a.phase.name}</small>}
                </td>
                <td className={TD} data-label="Alcance">
                  <span className="[overflow-wrap:anywhere]">{a.scope}</span>
                  {a.status === "CANCELLED" && a.cancel_reason && <small className="app-muted block text-xs">Cancelada: {a.cancel_reason}</small>}
                </td>
                <td className={TD} data-label="Tarifa">
                  {money(a.rate_amount, a.currency)}{a.rate_type === "HOURLY" ? " / h" : " fija"}
                  {a.rate_type === "HOURLY" && <small className="app-muted block text-xs">{hoursText(a.hours_estimated ?? 0)} est.{a.hours_actual !== null ? ` · ${hoursText(a.hours_actual)} reales` : ""}</small>}
                </td>
                <td className={TD} data-label="Estimado">{money(a.estimated_amount, a.currency)}</td>
                <td className={TD} data-label="Real">
                  {a.actual_amount !== null ? (
                    <span className={a.actual_amount > a.estimated_amount ? "text-[color:var(--p-danger-text)]" : undefined}>{money(a.actual_amount, a.currency)}</span>
                  ) : <span className="app-muted">—</span>}
                </td>
                <td className={TD} data-label="Orden de compra">
                  {a.purchase_order ? <a href={`/purchase-orders/${a.purchase_order.id}`} className={LINK}>{a.purchase_order.number}</a> : <span className="app-muted">Sin orden</span>}
                </td>
                <td className={TD} data-label="Estado"><Badge tone={tone}>{label}</Badge></td>
                <td className={TD} data-label="Acciones">
                  <div className="flex flex-wrap gap-1.5">
                    {a.status === "PROPOSED" && (
                      <>
                        <Btn size="sm" variant="ghost" permission="projects.manage" disabled={!open || busy} onClick={() => setAssignmentForm({ assignment: a })}>Editar</Btn>
                        <Btn size="sm" variant="secondary" permission="projects.approve" disabled={!open || busy} onClick={() => setActivating(a)}>Activar</Btn>
                      </>
                    )}
                    {a.status === "ACTIVE" && (
                      <Btn size="sm" variant="secondary" permission="projects.manage" disabled={busy} onClick={() => setCompleting(a)}>
                        <Check size={13} />
                        <span>Completar</span>
                      </Btn>
                    )}
                    {(a.status === "PROPOSED" || a.status === "ACTIVE") && (
                      <Btn
                        size="sm" variant="danger-ghost" permission="projects.manage" disabled={busy}
                        onClick={() => ask({ title: "Cancelar asignación", text: a.supplier.name ?? "Especialista", label: "Motivo de la cancelación", confirm: "Cancelar asignación", run: (reason) => act(`external/${a.id}/cancel`, "POST", { reason }, "Asignación cancelada") })}
                      >
                        Cancelar
                      </Btn>
                    )}
                  </div>
                </td>
              </tr>
            );
          }}
        />
        {external.some((a) => a.status === "ACTIVE" || a.status === "COMPLETED") && (
          <p className="app-muted px-5 pb-4 text-xs">El costo de un especialista en la rentabilidad es el subtotal de su orden de compra (sin IGV).</p>
        )}
      </Card>

      {memberForm && <MemberModal member={memberForm.member} options={options} act={act} onClose={() => setMemberForm(null)} />}
      {assignmentForm && <AssignmentModal assignment={assignmentForm.assignment} options={options} phases={phases} currency={currency} act={act} onClose={() => setAssignmentForm(null)} />}
      {activating && <ActivateModal projectId={project.id} assignment={activating} act={act} onClose={() => setActivating(null)} />}
      {completing && <CompleteAssignmentModal assignment={completing} act={act} onClose={() => setCompleting(null)} />}
    </>
  );
}

function MemberModal({ member, options, act, onClose }: { member?: ProjectMember; options: ServiceOptions | null; act: Act; onClose: () => void }) {
  const [user, setUser] = useState(member?.user_id ?? "");
  const [role, setRole] = useState(member?.role ?? "");
  const [hours, setHours] = useState(str(member?.hours_allocated));
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function save() {
    if (!user) return setError("Elige a la persona.");
    setSaving(true);
    const ok = await act("members", "PUT", { user_id: user, role: role.trim() || null, hours_allocated: num(hours) }, member ? "Equipo actualizado" : "Persona agregada al equipo");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={member ? `Editar · ${member.name}` : "Agregar persona al equipo"} size="sm" onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Guardar" permission="projects.manage" />}>
      <FormGrid>
        <Field label="Persona" required span={3} error={error} hint="Su costo por hora es el de Usuarios.">
          {member ? (
            <input className={INPUT} value={member.name} disabled />
          ) : (
            <SearchSelect
              value={user} onChange={setUser} disabled={!options}
              options={(options?.people ?? []).map((p) => ({ value: p.id, label: p.name }))}
              placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar persona…"
            />
          )}
        </Field>
        <Field label="Papel" span={2}><input className={INPUT} value={role} onChange={(e) => setRole(e.target.value)} maxLength={100} placeholder="Consultor, analista…" /></Field>
        <Field label="Horas asignadas"><input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} /></Field>
      </FormGrid>
    </Modal>
  );
}

function AssignmentModal({
  assignment, options, phases, currency, act, onClose,
}: { assignment?: ExternalAssignment; options: ServiceOptions | null; phases: ProjectPhase[]; currency: string; act: Act; onClose: () => void }) {
  const [supplier, setSupplier] = useState(assignment?.supplier.id ?? "");
  const [phase, setPhase] = useState(assignment?.phase?.id ?? "");
  const [scope, setScope] = useState(assignment?.scope ?? "");
  const [type, setType] = useState<"HOURLY" | "FIXED">(assignment?.rate_type ?? "HOURLY");
  const [rate, setRate] = useState(str(assignment?.rate_amount));
  const [hours, setHours] = useState(str(assignment?.hours_estimated));
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const estimate = (Number(rate) || 0) * (type === "HOURLY" ? Number(hours) || 0 : 1);

  async function save() {
    const found: Record<string, string> = {};
    if (!supplier) found.supplier = "Elige el proveedor especialista.";
    if (!scope.trim()) found.scope = "Describe el alcance del trabajo.";
    if (!(Number(rate) > 0)) found.rate = "La tarifa debe ser mayor que cero.";
    if (type === "HOURLY" && !(Number(hours) > 0)) found.hours = "Con tarifa por hora, indica las horas estimadas.";
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    const ok = await act(assignment ? `external/${assignment.id}` : "external", assignment ? "PUT" : "POST", {
      supplier_id: supplier, phase_id: phase || null, scope: scope.trim(), rate_type: type, rate_amount: Number(rate), hours_estimated: num(hours),
    }, assignment ? "Especialista actualizado" : "Especialista propuesto");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={assignment ? "Editar especialista" : "Proponer especialista externo"} onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Guardar" permission="projects.manage" />}>
      <FormGrid>
        <Field label="Proveedor especialista" required span={2} error={errors.supplier} hint={options && !options.suppliers.length ? "No hay proveedores activos: regístralo en Clientes y actores." : undefined}>
          <SearchSelect
            value={supplier} onChange={setSupplier} disabled={!options}
            options={(options?.suppliers ?? []).map((s) => ({ value: s.id, label: s.name ?? "Proveedor" }))}
            placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar proveedor…"
          />
        </Field>
        <Field label="Fase">
          <PickSelect className={INPUT} ariaLabel="Fase" value={phase} onChange={setPhase} options={[["", "Sin fase"], ...phases.map((p): [string, string] => [p.id, p.name])]} />
        </Field>
        <Field label="Alcance" required span={3} error={errors.scope}>
          <textarea className={`${INPUT} min-h-[70px]`} value={scope} onChange={(e) => setScope(e.target.value)} maxLength={5000} />
        </Field>
        <Field label="Tipo de tarifa">
          <PickSelect className={INPUT} ariaLabel="Tipo de tarifa" value={type} onChange={(v) => setType(v as "HOURLY" | "FIXED")} options={[["HOURLY", "Por hora"], ["FIXED", "Monto fijo"]]} />
        </Field>
        <Field label={`Tarifa (${currency === "USD" ? "US$" : "S/"})`} required error={errors.rate}>
          <input className={INPUT} type="number" min="0" step="0.01" inputMode="decimal" value={rate} onChange={(e) => setRate(e.target.value)} />
        </Field>
        <Field label="Horas estimadas" required={type === "HOURLY"} error={errors.hours}>
          <input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} />
        </Field>
      </FormGrid>
      <p className="app-muted mt-3 text-[12.5px]">Estimado: <strong className="app-text font-semibold">{money(estimate, currency)}</strong>. Se activa con una orden de compra aprobada del mismo proveedor, en la moneda del contrato.</p>
    </Modal>
  );
}

function ActivateModal({ projectId, assignment, act, onClose }: { projectId: string; assignment: ExternalAssignment; act: Act; onClose: () => void }) {
  const [orders, setOrders] = useState<{ id: string; number: string; status: string; subtotal: number; currency: string }[] | null>(null);
  const [order, setOrder] = useState("");
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    apiFetch<{ data: { id: string; number: string; status: string; subtotal: number; currency: string }[] }>(`/v1/projects/${projectId}/external/${assignment.id}/purchase-orders`)
      .then((res) => setOrders(res.data)).catch(() => setOrders([]));
  }, [projectId, assignment.id]);

  async function save() {
    setSaving(true);
    const ok = await act(`external/${assignment.id}/activate`, "POST", { purchase_order_id: order }, "Especialista activado");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title="Activar especialista" size="sm" onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn onClick={save} disabled={saving || !order} permission="projects.approve">Activar</Btn>
      </>
    }>
      <p className="mb-3 text-[13px]">{assignment.supplier.name} · estimado {money(assignment.estimated_amount, assignment.currency)}</p>
      <Field label="Orden de compra aprobada" required hint={orders && !orders.length ? `No hay órdenes aprobadas de este proveedor en ${assignment.currency === "USD" ? "dólares" : "soles"} sin otro proyecto. Pídela en Compras.` : "Del mismo proveedor y moneda. Queda ligada a este proyecto."}>
        <PickSelect
          className={INPUT} ariaLabel="Orden de compra" value={order} onChange={setOrder} disabled={!orders?.length}
          options={[["", orders ? "Seleccionar…" : "Cargando…"], ...(orders ?? []).map((o): [string, string] => [o.id, `${o.number} · ${money(o.subtotal, o.currency)} sin IGV`])]}
        />
      </Field>
    </Modal>
  );
}

function CompleteAssignmentModal({ assignment, act, onClose }: { assignment: ExternalAssignment; act: Act; onClose: () => void }) {
  const [hours, setHours] = useState(str(assignment.hours_estimated));
  const [saving, setSaving] = useState(false);

  async function save() {
    setSaving(true);
    const ok = await act(`external/${assignment.id}/complete`, "POST", { hours_actual: num(hours) }, "Asignación completada");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title="Completar asignación" size="sm" onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Completar" permission="projects.manage" />}>
      <p className="mb-3 text-[13px]">{assignment.supplier.name}</p>
      <Field label="Horas reales" hint="Opcional: para comparar con lo estimado.">
        <input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} />
      </Field>
    </Modal>
  );
}

// ====================================================================== Bitácora técnica

export function LogTab({ project, act, busy, toast }: TabProps) {
  const { can } = useAccess();
  const { logs, milestones, external } = project.service;
  const [category, setCategory] = useState("");
  const [creating, setCreating] = useState(false);
  const open = ["DRAFT", "PLANNED", "IN_PROGRESS", "ON_HOLD"].includes(project.status);
  const rows = useMemo(() => logs.filter((l) => !category || l.category === category), [logs, category]);
  // La escribe quien gestiona el proyecto o trabaja sus tareas.
  const permission = can("projects.manage") ? "projects.manage" : "tasks.manage";
  const totals = useMemo(() => ({
    minutes: rows.reduce((sum, l) => sum + (l.minutes ?? 0), 0),
    budget: rows.reduce((sum, l) => sum + (l.budget_impact ?? 0), 0),
    days: rows.reduce((sum, l) => sum + (l.schedule_impact_days ?? 0), 0),
  }), [rows]);

  const columns: ExportColumn<TechnicalLog>[] = [
    { label: "Fecha", value: (l) => shortDate(l.log_date), width: 12, kind: "center" },
    { label: "Categoría", value: (l) => l.category_label, width: 18 },
    { label: "Título", value: (l) => l.title, width: 30 },
    { label: "Descripción", value: (l) => l.description, width: 50 },
    { label: "Causa raíz", value: (l) => l.root_cause ?? "", width: 30 },
    { label: "Solución", value: (l) => l.solution ?? "", width: 30 },
    { label: "Minutos", value: (l) => l.minutes ?? "", width: 10, kind: "number" },
    { label: "Impacto en costo", value: (l) => l.budget_impact ?? "", width: 14, kind: "money" },
    { label: "Impacto en días", value: (l) => l.schedule_impact_days ?? "", width: 12, kind: "number" },
    { label: "Hito", value: (l) => l.milestone?.name ?? "", width: 24 },
    { label: "Especialista", value: (l) => l.specialist?.name ?? "", width: 24 },
    { label: "Registró", value: (l) => l.author, width: 22 },
  ];

  return (
    <Card
      title="Bitácora técnica"
      flush
      actions={
        <div className="flex flex-wrap items-center gap-2">
          <PickSelect
            className={`${INPUT} min-h-8 w-auto py-1 text-xs`} ariaLabel="Categoría" value={category} onChange={setCategory}
            options={[["", "Todas las categorías"], ...LOG_CATEGORIES]}
          />
          <Btn size="sm" variant="secondary" onClick={() => setCreating(true)} permission={permission} disabled={!open || busy} title={open ? undefined : "Proyecto cerrado"}>
            <Plus size={14} />
            <span>Nuevo registro</span>
          </Btn>
        </div>
      }
    >
      {rows.length > 0 && (
        <div className="app-muted flex flex-wrap gap-x-4 gap-y-1 px-5 pb-3 text-[12.5px]">
          <span>{hoursText(Math.round((totals.minutes / 60) * 10) / 10)} registradas</span>
          <span>Impacto en costo: {money(totals.budget)}</span>
          <span>Impacto en plazo: {totals.days} {Math.abs(totals.days) === 1 ? "día" : "días"}</span>
        </div>
      )}
      <Table
        head={["Fecha", "Registro", "Impacto", "Registró"]}
        rows={rows}
        empty={category ? "Sin registros de esta categoría." : "Sin registros en la bitácora."}
        toast={toast}
        exportSpec={{ file: `bitacora-${project.code}`, title: `Bitácora técnica · ${project.code}`, columns, context: `project=${project.code}&table=logs${category ? `&category=${category}` : ""}` }}
        render={(l) => (
          <tr key={l.id}>
            <td className={TD} data-label="Fecha">{shortDate(l.log_date)}</td>
            <td className={TD} data-label="Registro">
              <div className="flex flex-wrap items-center gap-1.5">
                <Chip>{l.category_label}</Chip>
                <strong className="font-semibold">{l.title}</strong>
              </div>
              <p className="mt-1 whitespace-pre-line [overflow-wrap:anywhere]">{l.description}</p>
              {l.root_cause && <small className="app-muted block text-xs">Causa raíz: {l.root_cause}</small>}
              {l.solution && <small className="app-muted block text-xs">Solución: {l.solution}</small>}
              {(l.milestone || l.specialist) && (
                <small className="app-muted block text-xs">{[l.milestone ? `Hito: ${l.milestone.name}` : null, l.specialist ? `Especialista: ${l.specialist.name}` : null].filter(Boolean).join(" · ")}</small>
              )}
            </td>
            <td className={TD} data-label="Impacto">
              {[l.minutes !== null ? `${l.minutes} min` : null, l.budget_impact !== null ? money(l.budget_impact) : null,
                l.schedule_impact_days !== null ? `${l.schedule_impact_days} ${Math.abs(l.schedule_impact_days) === 1 ? "día" : "días"}` : null]
                .filter(Boolean).join(" · ") || <span className="app-muted">—</span>}
            </td>
            <td className={TD} data-label="Registró">
              {l.author}
              <small className="app-muted block text-xs">{dateTime(l.created_at)}</small>
            </td>
          </tr>
        )}
      />
      {creating && <LogModal milestones={milestones} external={external} permission={permission} act={act} onClose={() => setCreating(false)} />}
    </Card>
  );
}

function LogModal({ milestones, external, permission, act, onClose }: { milestones: ProjectMilestone[]; external: ExternalAssignment[]; permission: string; act: Act; onClose: () => void }) {
  const today = new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
  const [date, setDate] = useState(today);
  const [category, setCategory] = useState("BUG_FIX");
  const [title, setTitle] = useState("");
  const [description, setDescription] = useState("");
  const [cause, setCause] = useState("");
  const [solution, setSolution] = useState("");
  const [minutes, setMinutes] = useState("");
  const [budget, setBudget] = useState("");
  const [days, setDays] = useState("");
  const [milestone, setMilestone] = useState("");
  const [specialist, setSpecialist] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const specialists = external.filter((a) => a.status !== "CANCELLED");

  async function save() {
    const found: Record<string, string> = {};
    if (!date) found.date = "Indica la fecha.";
    else if (date > today) found.date = "La fecha no puede ser futura.";
    if (!title.trim()) found.title = "El título es obligatorio.";
    if (!description.trim()) found.description = "Describe lo que se hizo.";
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    const ok = await act("logs", "POST", {
      log_date: date, category, title: title.trim(), description: description.trim(), root_cause: cause.trim() || null, solution: solution.trim() || null,
      minutes: num(minutes), budget_impact: num(budget), schedule_impact_days: num(days), milestone_id: milestone || null, supplier_id: specialist || null,
    }, "Registro agregado a la bitácora");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title="Nuevo registro en la bitácora" size="lg" onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Registrar" permission={permission} />}>
      <FormGrid>
        <Field label="Fecha" required error={errors.date}><input className={INPUT} type="date" value={date} max={today} onChange={(e) => setDate(e.target.value)} /></Field>
        <Field label="Categoría" required span={2}>
          <PickSelect className={INPUT} ariaLabel="Categoría" value={category} onChange={setCategory} options={LOG_CATEGORIES} />
        </Field>
        <Field label="Título" required span={3} error={errors.title}><input className={INPUT} value={title} onChange={(e) => setTitle(e.target.value)} maxLength={200} autoFocus /></Field>
        <Field label="Qué se hizo" required span={3} error={errors.description}>
          <textarea className={`${INPUT} min-h-[80px]`} value={description} onChange={(e) => setDescription(e.target.value)} maxLength={10000} />
        </Field>
        <Field label="Causa raíz" span={3}><textarea className={`${INPUT} min-h-[50px]`} value={cause} onChange={(e) => setCause(e.target.value)} maxLength={5000} /></Field>
        <Field label="Solución" span={3}><textarea className={`${INPUT} min-h-[50px]`} value={solution} onChange={(e) => setSolution(e.target.value)} maxLength={5000} /></Field>
        <Field label="Minutos"><input className={INPUT} type="number" min="0" step="1" inputMode="numeric" value={minutes} onChange={(e) => setMinutes(e.target.value)} /></Field>
        <Field label="Impacto en costo (S/)"><input className={INPUT} type="number" step="0.01" inputMode="decimal" value={budget} onChange={(e) => setBudget(e.target.value)} /></Field>
        <Field label="Impacto en plazo (días)"><input className={INPUT} type="number" step="1" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} /></Field>
        <Field label="Hito" span={specialists.length ? undefined : 3}>
          <PickSelect className={INPUT} ariaLabel="Hito" value={milestone} onChange={setMilestone} options={[["", "Sin hito"], ...milestones.filter((m) => m.status !== "CANCELLED").map((m): [string, string] => [m.id, m.name])]} />
        </Field>
        {specialists.length > 0 && (
          <Field label="Especialista" span={2} hint="Si lo hizo un especialista externo del proyecto.">
            <PickSelect className={INPUT} ariaLabel="Especialista" value={specialist} onChange={setSpecialist} options={[["", "Nadie externo"], ...specialists.map((a): [string, string] => [a.supplier.id, a.supplier.name ?? "Proveedor"])]} />
          </Field>
        )}
      </FormGrid>
      <p className="app-muted mt-3 text-[12.5px]">Un registro de la bitácora no se edita ni se borra.</p>
    </Modal>
  );
}

// ====================================================================== Solicitudes de cambio

export function ChangesTab({ project, act, busy, toast, ask, onProject }: TabProps & { onProject: (project: ProjectDetail | undefined) => void }) {
  const { change_requests: changes, currency } = project.service;
  const [form, setForm] = useState<{ change?: ChangeRequest } | null>(null);
  const [attaching, setAttaching] = useState<ChangeRequest | null>(null);
  const open = ["DRAFT", "PLANNED", "IN_PROGRESS", "ON_HOLD"].includes(project.status);

  const columns: ExportColumn<ChangeRequest>[] = [
    { label: "Código", value: (c) => c.code, width: 16 },
    { label: "Título", value: (c) => c.title, width: 30 },
    { label: "Descripción", value: (c) => c.description, width: 50 },
    { label: "Origen", value: (c) => (c.origin === "CLIENT" ? "Cliente" : "Interno"), width: 12 },
    { label: "Pidió", value: (c) => c.requested_by_name ?? "", width: 20 },
    { label: "Horas", value: (c) => c.impact_hours, width: 10, kind: "number" },
    { label: "Monto", value: (c) => c.impact_amount, width: 14, kind: "money", currency: (c) => c.currency },
    { label: "Estado", value: (c) => c.status_label, width: 16, kind: "status", tone: (c) => (c.status === "REJECTED" ? "danger" : c.status === "APPLIED" || c.status === "APPROVED" ? "success" : "info") },
    { label: "Registró", value: (c) => c.created_by.name, width: 20 },
    { label: "Decidió", value: (c) => c.decided_by ?? "", width: 20 },
  ];

  async function downloadDocument(change: ChangeRequest) {
    if (!change.document) return;
    try {
      const { url } = await apiFetch<{ url: string }>(`/v1/projects/${project.id}/documents/${change.document.id}/url`);
      window.location.assign(url);
    } catch (err) {
      toast(firstError(err, "No se pudo descargar la adenda."), "danger");
    }
  }

  return (
    <Card
      title="Solicitudes de cambio"
      flush
      actions={
        <Btn size="sm" variant="secondary" onClick={() => setForm({})} permission="projects.manage" disabled={!open || busy} title={open ? undefined : "Proyecto cerrado"}>
          <Plus size={14} />
          <span>Nueva solicitud</span>
        </Btn>
      }
    >
      <Table
        head={["Solicitud", "Impacto", "Estado", "Decisión", "Acciones"]}
        rows={changes}
        empty="Sin solicitudes de cambio."
        toast={toast}
        exportSpec={{ file: `cambios-${project.code}`, title: `Solicitudes de cambio · ${project.code}`, columns, context: `project=${project.code}&table=changes` }}
        render={(c) => {
          const [label, tone] = stateOf(CHANGE_STATES, c.status);
          const run = (path: string, done: string, body: unknown = null) => act(`changes/${c.id}/${path}`, "POST", body, done);
          return (
            <tr key={c.id}>
              <td className={TD} data-label="Solicitud">
                <span className="app-muted text-xs">{c.code} · {c.origin === "CLIENT" ? "Pedido del cliente" : "Interno"}{c.requested_by_name ? ` · ${c.requested_by_name}` : ""}</span>
                <strong className="block font-semibold">{c.title}</strong>
                <p className="whitespace-pre-line text-[12.5px] [overflow-wrap:anywhere]">{c.description}</p>
                {c.document && (
                  <button type="button" onClick={() => downloadDocument(c)} className={`${LINK} mt-1 inline-flex cursor-pointer items-center gap-1 text-xs`}>
                    <FileText size={13} />
                    <span>{c.document.title}</span>
                  </button>
                )}
              </td>
              <td className={TD} data-label="Impacto">
                +{hoursText(c.impact_hours)}
                <small className="app-muted block text-xs">+{money(c.impact_amount, c.currency || currency)}</small>
              </td>
              <td className={TD} data-label="Estado"><Badge tone={tone}>{label}</Badge></td>
              <td className={TD} data-label="Decisión">
                <span className="text-[12.5px]">Registró {c.created_by.name}</span>
                {c.decided_by && <small className="app-muted block text-xs">{c.status === "REJECTED" ? "Rechazó" : "Aprobó"} {c.decided_by} · {dateTime(c.decided_at ?? "")}</small>}
                {c.decision_note && <small className="app-muted block text-xs">{c.decision_note}</small>}
                {c.applied_at && <small className="app-muted block text-xs">Aplicó {c.applied_by} · {dateTime(c.applied_at)}</small>}
              </td>
              <td className={TD} data-label="Acciones">
                <div className="flex flex-wrap gap-1.5">
                  {c.status === "DRAFT" && (
                    <>
                      <Btn size="sm" variant="ghost" permission="projects.manage" disabled={!open || busy} onClick={() => setForm({ change: c })}>Editar</Btn>
                      <Btn size="sm" variant="secondary" permission="projects.manage" disabled={!open || busy} onClick={() => run("submit", "Solicitud enviada a evaluación")}>Enviar a evaluación</Btn>
                    </>
                  )}
                  {c.status === "SUBMITTED" && (
                    <>
                      <Btn size="sm" variant="secondary" permission="projects.approve" disabled={!open || busy} onClick={() => run("approve", "Solicitud aprobada")}>Aprobar</Btn>
                      <Btn
                        size="sm" variant="danger-ghost" permission="projects.approve" disabled={busy}
                        onClick={() => ask({ title: "Rechazar solicitud", text: `${c.code} · ${c.title}`, label: "Motivo del rechazo", confirm: "Rechazar", run: (reason) => run("reject", "Solicitud rechazada", { reason }) })}
                      >
                        Rechazar
                      </Btn>
                    </>
                  )}
                  {c.status === "APPROVED" && (
                    <Btn size="sm" variant="secondary" permission="projects.approve" disabled={!open || busy} onClick={() => run("apply", "Cambio aplicado al presupuesto")}>
                      Aplicar al presupuesto
                    </Btn>
                  )}
                  {["DRAFT", "SUBMITTED", "APPROVED"].includes(c.status) && (
                    <Btn size="sm" variant="ghost" permission="projects.manage" disabled={busy} onClick={() => setAttaching(c)}>
                      <Upload size={13} />
                      <span>{c.document ? "Nueva versión" : "Adjuntar adenda"}</span>
                    </Btn>
                  )}
                </div>
              </td>
            </tr>
          );
        }}
      />
      <p className="app-muted px-5 pb-4 text-xs">La solicitud la aprueba alguien distinto de quien la registró. Aplicarla suma sus horas al presupuesto de horas y su monto al ingreso del proyecto.</p>
      {form && <ChangeModal change={form.change} currency={currency} act={act} onClose={() => setForm(null)} />}
      {attaching && <UploadModal title={`Adenda · ${attaching.code}`} path={`/v1/projects/${project.id}/changes/${attaching.id}/document`} toast={toast} onClose={() => setAttaching(null)} onUploaded={onProject} />}
    </Card>
  );
}

function ChangeModal({ change, currency, act, onClose }: { change?: ChangeRequest; currency: string; act: Act; onClose: () => void }) {
  const [title, setTitle] = useState(change?.title ?? "");
  const [description, setDescription] = useState(change?.description ?? "");
  const [origin, setOrigin] = useState<string>(change?.origin ?? "CLIENT");
  const [requested, setRequested] = useState(change?.requested_by_name ?? "");
  const [hours, setHours] = useState(str(change?.impact_hours));
  const [amount, setAmount] = useState(str(change?.impact_amount));
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);

  async function save() {
    const found: Record<string, string> = {};
    if (!title.trim()) found.title = "El título es obligatorio.";
    if (!description.trim()) found.description = "Describe el cambio.";
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    const ok = await act(change ? `changes/${change.id}` : "changes", change ? "PUT" : "POST", {
      title: title.trim(), description: description.trim(), origin, requested_by_name: requested.trim() || null, impact_hours: num(hours) ?? 0, impact_amount: num(amount) ?? 0,
    }, change ? "Solicitud actualizada" : "Solicitud registrada");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={change ? `Editar ${change.code}` : "Nueva solicitud de cambio"} onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Guardar" permission="projects.manage" />}>
      <FormGrid>
        <Field label="Título" required span={3} error={errors.title}><input className={INPUT} value={title} onChange={(e) => setTitle(e.target.value)} maxLength={200} autoFocus /></Field>
        <Field label="Descripción" required span={3} error={errors.description}>
          <textarea className={`${INPUT} min-h-[80px]`} value={description} onChange={(e) => setDescription(e.target.value)} maxLength={10000} />
        </Field>
        <Field label="Origen">
          <PickSelect className={INPUT} ariaLabel="Origen" value={origin} onChange={setOrigin} options={[["CLIENT", "Pedido del cliente"], ["INTERNAL", "Interno"]]} />
        </Field>
        <Field label="Quién lo pidió" span={2}><input className={INPUT} value={requested} onChange={(e) => setRequested(e.target.value)} maxLength={150} /></Field>
        <Field label="Horas adicionales"><input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} /></Field>
        <Field label={`Monto adicional (${currency === "USD" ? "US$" : "S/"}, sin IGV)`} span={2} hint="Se suma al ingreso del proyecto al aplicarse.">
          <input className={INPUT} type="number" min="0" step="0.01" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
        </Field>
      </FormGrid>
    </Modal>
  );
}

/** Sube un archivo (adenda) y refresca la ficha con lo que devuelve la API. */
function UploadModal({ title, path, toast, onClose, onUploaded }: { title: string; path: string; toast: Toast; onClose: () => void; onUploaded: (project: ProjectDetail | undefined) => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [saving, setSaving] = useState(false);

  async function save() {
    if (!file) return;
    setSaving(true);
    try {
      const body = new FormData();
      body.set("file", file);
      const sha = await sha256Of(file).catch(() => null);
      if (sha) body.set("sha256", sha);
      onUploaded(await apiFetch<ProjectDetail>(path, { method: "POST", body }));
      toast("Archivo adjuntado");
      onClose();
    } catch (err) {
      toast(firstError(err, "No se pudo subir el archivo."), "danger");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Modal title={title} size="sm" onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn onClick={save} disabled={saving || !file} permission="projects.manage">{saving ? "Subiendo…" : "Subir"}</Btn>
      </>
    }>
      <Field label="Archivo" required hint="PDF, documento de oficina o imagen; hasta 20 MB. Pasa por el antivirus y guarda sus versiones.">
        <input className={INPUT} type="file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </Field>
    </Modal>
  );
}

// ====================================================================== Informes al cliente

/** PDF del informe con la marca de la empresa: el mismo que se envía al cliente. */
export function reportPdf(project: ProjectDetail, report: ProjectReport): PdfDocument {
  const snap = report.snapshot;
  const hours = snap.hours;
  return {
    file: `Informe_${report.code}`,
    title: "INFORME DE AVANCE",
    number: report.code,
    watermark: report.status === "DRAFT" ? "BORRADOR" : undefined,
    left: [
      ["Cliente", customerName(project.customer)],
      ["Proyecto", `${project.code} · ${project.name}`],
      ["Responsable", project.manager?.name ?? "-"],
    ],
    right: [
      ["Periodo", `${shortDate(report.period_start)} al ${shortDate(report.period_end)}`],
      ["Estado", snap.project?.status ?? "-"],
      ["Avance", `${snap.progress ?? 0} %`],
      ["Horas del periodo", hours ? hoursText(hours.period) : "-"],
      ["Horas acumuladas", hours ? `${hoursText(hours.total)}${hours.budget ? ` de ${hoursText(hours.budget)}` : ""}` : "-"],
    ],
    head: ["#", "Hito", "Estado", "Vence", "Completado"],
    rows: (snap.milestones ?? []).map((m, index) => [String(index + 1), m.name, m.status, m.due_date ? shortDate(m.due_date) : "-", m.completed_on ? shortDate(m.completed_on) : "-"]),
    numCols: [],
    totals: [],
    notes: [
      ["Resumen", report.summary],
      ...((snap.deliverables ?? []).length ? [["Entregables", (snap.deliverables ?? []).map((d) => `${d.name} (${d.status}${d.delivered_at ? ` el ${shortDate(d.delivered_at)}` : ""})`).join("; ")] as [string, string]] : []),
      ...((snap.changes ?? []).length ? [["Cambios aplicados", (snap.changes ?? []).map((c) => `${c.code} ${c.title} (+${hoursText(c.impact_hours)})`).join("; ")] as [string, string]] : []),
      ...((snap.technical_work ?? []).length ? [["Trabajo técnico", (snap.technical_work ?? []).map((t) => `${t.category}: ${t.total}`).join(" · ")] as [string, string]] : []),
    ],
    signatures: (companyName) => [`Responsable del proyecto · ${companyName}`],
  };
}

export function ReportsTab({ project, busy, toast, act, onProject }: TabProps & { onProject: (project: ProjectDetail | undefined) => void }) {
  const { reports } = project.service;
  const [form, setForm] = useState<{ report?: ProjectReport } | null>(null);
  const [sending, setSending] = useState<string | null>(null);

  const columns: ExportColumn<ProjectReport>[] = [
    { label: "Código", value: (r) => r.code, width: 16 },
    { label: "Desde", value: (r) => shortDate(r.period_start), width: 12, kind: "center" },
    { label: "Hasta", value: (r) => shortDate(r.period_end), width: 12, kind: "center" },
    { label: "Resumen", value: (r) => r.summary, width: 60 },
    { label: "Estado", value: (r) => r.status_label, width: 12, kind: "status", tone: (r) => (r.status === "SENT" ? "success" : "neutral") },
    { label: "Enviado", value: (r) => (r.sent_at ? dateTime(r.sent_at) : ""), width: 18 },
    { label: "Enviado a", value: (r) => r.sent_to ?? "", width: 30 },
  ];

  async function send(report: ProjectReport) {
    setSending(report.id);
    try {
      const blob = await downloadDocumentPdf(reportPdf(project, { ...report, status: "SENT" }), { asBlob: true });
      if (!blob) throw new Error("sin PDF");
      const file = new File([blob], `Informe_${report.code}.pdf`, { type: "application/pdf" });
      const body = new FormData();
      body.set("file", file);
      const sha = await sha256Of(file).catch(() => null);
      if (sha) body.set("sha256", sha);
      onProject(await apiFetch<ProjectDetail>(`/v1/projects/${project.id}/reports/${report.id}/send`, { method: "POST", body }));
      toast("Informe enviado al cliente");
    } catch (err) {
      toast(firstError(err, "No se pudo enviar el informe."), "danger");
    } finally {
      setSending(null);
    }
  }

  async function downloadSent(report: ProjectReport) {
    try {
      const { url } = await apiFetch<{ url: string }>(`/v1/projects/${project.id}/documents/${report.document_id}/url`);
      window.location.assign(url);
    } catch (err) {
      toast(firstError(err, "No se pudo descargar el informe."), "danger");
    }
  }

  return (
    <Card
      title="Informes al cliente"
      flush
      actions={
        <Btn size="sm" variant="secondary" onClick={() => setForm({})} permission="projects.manage" disabled={busy}>
          <Plus size={14} />
          <span>Nuevo informe</span>
        </Btn>
      }
    >
      <Table
        head={["Informe", "Periodo", "Resumen", "Estado", "Acciones"]}
        rows={reports}
        empty="Sin informes. Un informe resume el avance de un periodo y se envía al portal del cliente en PDF."
        toast={toast}
        exportSpec={{ file: `informes-${project.code}`, title: `Informes al cliente · ${project.code}`, columns, context: `project=${project.code}&table=reports` }}
        render={(r) => (
          <tr key={r.id}>
            <td className={TD} data-label="Informe">
              <strong className="font-semibold">{r.code}</strong>
              {r.created_by && <small className="app-muted block text-xs">Preparó {r.created_by}</small>}
            </td>
            <td className={TD} data-label="Periodo">{shortDate(r.period_start)} al {shortDate(r.period_end)}</td>
            <td className={TD} data-label="Resumen"><p className="line-clamp-3 whitespace-pre-line text-[12.5px] [overflow-wrap:anywhere]">{r.summary}</p></td>
            <td className={TD} data-label="Estado">
              <Badge tone={r.status === "SENT" ? "success" : "neutral"}>{r.status_label}</Badge>
              {r.sent_at && <small className="app-muted block text-xs">{dateTime(r.sent_at)}{r.sent_by ? ` · ${r.sent_by}` : ""}</small>}
              {r.status === "SENT" && <small className="app-muted block text-xs">{r.sent_to ? `A ${r.sent_to}` : "Sin usuarios del portal: se avisó al correo del cliente"}</small>}
            </td>
            <td className={TD} data-label="Acciones">
              <div className="flex flex-wrap gap-1.5">
                {r.status === "DRAFT" ? (
                  <>
                    <Btn size="sm" variant="ghost" permission="projects.manage" disabled={busy} onClick={() => setForm({ report: r })}>Editar</Btn>
                    <Btn size="sm" variant="ghost" onClick={() => downloadDocumentPdf(reportPdf(project, r))}>
                      <Download size={13} />
                      <span>Vista previa</span>
                    </Btn>
                    <Btn size="sm" variant="secondary" permission="projects.manage" disabled={busy || sending !== null} onClick={() => send(r)}>
                      <Send size={13} />
                      <span>{sending === r.id ? "Enviando…" : "Enviar al cliente"}</span>
                    </Btn>
                  </>
                ) : (
                  <Btn size="sm" variant="ghost" onClick={() => downloadSent(r)}>
                    <FileText size={13} />
                    <span>PDF enviado</span>
                  </Btn>
                )}
              </div>
            </td>
          </tr>
        )}
      />
      {form && <ReportModal report={form.report} act={act} onClose={() => setForm(null)} />}
    </Card>
  );
}

function ReportModal({ report, act, onClose }: { report?: ProjectReport; act: Act; onClose: () => void }) {
  const today = new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" });
  const monthStart = `${today.slice(0, 8)}01`;
  const [from, setFrom] = useState(report?.period_start ?? monthStart);
  const [to, setTo] = useState(report?.period_end ?? today);
  const [summary, setSummary] = useState(report?.summary ?? "");
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function save() {
    if (!from || !to) return setError("Indica el periodo.");
    if (to < from) return setError("El fin no puede ser anterior al inicio.");
    if (!summary.trim()) return setError("Escribe el resumen para el cliente.");
    setSaving(true);
    const ok = await act(report ? `reports/${report.id}` : "reports", report ? "PUT" : "POST", { period_start: from, period_end: to, summary: summary.trim() }, report ? "Informe actualizado" : "Informe creado");
    setSaving(false);
    if (ok) onClose();
  }

  return (
    <Modal title={report ? `Editar ${report.code}` : "Nuevo informe al cliente"} onClose={onClose} footer={<Footer onClose={onClose} onSave={save} saving={saving} label="Guardar borrador" permission="projects.manage" />}>
      <FormGrid>
        <Field label="Desde" required><input className={INPUT} type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
        <Field label="Hasta" required span={2}><input className={INPUT} type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} /></Field>
        <Field label="Resumen para el cliente" required span={3} error={error} hint="El informe suma el avance, los hitos, las horas, los entregables y los cambios del periodo. No muestra costos.">
          <textarea className={`${INPUT} min-h-[110px]`} value={summary} onChange={(e) => setSummary(e.target.value)} maxLength={10000} autoFocus />
        </Field>
      </FormGrid>
    </Modal>
  );
}

// ====================================================================== Rentabilidad (Resumen y estados)

export function ProfitabilityCard({ project }: { project: ProjectDetail }) {
  const p = project.service.profitability;
  const currency = project.service.currency;
  const bar = (pct: number | null, alert: boolean) => (
    pct === null ? <span className="app-muted">Sin presupuesto</span> : (
      <div className="flex items-center gap-2">
        <div className="relative h-2 w-28 overflow-hidden rounded-full bg-[var(--app-surface-muted)]">
          <div className={`h-full rounded-full ${pct > 100 ? "bg-[var(--p-danger,#dc2626)]" : alert ? "bg-[var(--p-warning,#d97706)]" : "bg-[var(--p-accent,#1B8FC9)]"}`} style={{ width: `${Math.min(pct, 100)}%` }} />
          <i className="absolute inset-y-0 w-px bg-[var(--app-text)] opacity-40" style={{ left: `${p.alert_pct}%` }} />
        </div>
        <span className={pct > 100 ? "text-[color:var(--p-danger-text)]" : alert ? "text-[color:var(--p-warning-text)]" : undefined}>{pct} %</span>
      </div>
    )
  );

  return (
    <Card title="Rentabilidad">
      {(p.hours_alert || p.budget_alert) && (
        <Notice tone="warn">
          El proyecto pasó el {p.alert_pct} % {[p.hours_alert ? "de sus horas" : null, p.budget_alert ? "de su costo presupuestado" : null].filter(Boolean).join(" y ")}.
        </Notice>
      )}
      <Kv
        rows={[
          ["Facturado por hitos", <span key="billed">{money(p.billed, currency)}<small className="app-muted block text-xs">{money(p.invoiced, currency)} emitido · {money(p.pending_billing, currency)} por facturar</small></span>],
          ["Costo de horas", money(p.labor_cost)],
          ["Otros costos", money(p.other_cost)],
          ["Especialistas externos", money(p.external_cost, currency)],
          ["Costo total", <strong key="cost" className="font-semibold">{money(p.cost)}</strong>],
          [
            "Rentabilidad",
            p.billing_milestones ? (
              <strong key="profit" className={`font-semibold ${p.profit < 0 ? "text-[color:var(--p-danger-text)]" : "text-[color:var(--p-success-text)]"}`}>
                {money(p.profit, currency)}{p.profit_pct !== null ? ` · ${p.profit_pct} %` : ""}
              </strong>
            ) : <span key="profit" className="app-muted">Sin hitos con monto a facturar</span>,
          ],
          ["Margen esperado", <span key="expected" className={p.expected_margin < 0 ? "text-[color:var(--p-danger-text)]" : undefined}>{money(p.expected_margin, currency)}</span>],
          ["Horas consumidas", bar(p.hours_pct, p.hours_alert)],
          ["Presupuesto consumido", bar(p.budget_pct, p.budget_alert)],
        ]}
      />
      <p className="app-muted text-xs">Rentabilidad = facturado − (horas aprobadas × costo por hora + costos aprobados + especialistas). Margen esperado = ingreso atribuible − el mismo costo. Avisa al {p.alert_pct} % de las horas o del presupuesto.</p>
    </Card>
  );
}
