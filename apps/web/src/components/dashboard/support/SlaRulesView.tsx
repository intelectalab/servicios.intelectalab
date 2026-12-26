"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { CalendarCheck, Gavel, Plus, Scale, ShieldCheck } from "lucide-react";
import { apiFetch, apiFetchLater } from "@/lib/api";
import { money } from "@/lib/commercial";
import { firstError } from "@/lib/crm";
import { SLA_MODES, minutesText } from "@/lib/support";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, Chip, ExportButtons, Field, FormGrid, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, SearchSelect, TD, TH,
  useToasts,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";

type Rule = {
  id: string; contract: { id: string; number: string; customer: string | null } | null; service: { id: string; name: string } | null; scope_label: string;
  priority: string; response_minutes: number; resolution_minutes: number; calendar_mode: string; penalty_pct: number; penalty_cap_pct: number;
  notes: string | null; active: boolean; tickets: number;
};

type Overview = {
  rules: Rule[];
  policies: { priority: string; label: string; response_minutes: number; resolution_minutes: number; mode: string }[];
  premium_factor: number;
  contracts: { id: string; contract_number: string; status: string; sla_level: string; customer: string | null }[];
  services: { id: string; code: string; name: string }[];
};

type ComplianceRow = {
  contract: { id: string; number?: string; customer?: string | null; sla_level?: string }; currency: string; resolved: number; met: number; late: number;
  open_breached: number; compliance: number | null; with_rule: number; billed: number; penalty_pct: number; penalty_capped: boolean; penalty: number;
};
type Compliance = { month: string; rows: ComplianceRow[]; totals: { resolved: number; met: number; late: number; open_breached: number; compliance: number | null } };

const PRIORITIES: [string, string][] = [["P1", "P1 · Crítica"], ["P2", "P2 · Alta"], ["P3", "P3 · Media"], ["P4", "P4 · Baja"]];

const RULE_EXPORT: ExportColumn<Rule>[] = [
  { label: "Contrato", value: (r) => r.contract?.number ?? "", width: 16 },
  { label: "Cliente", value: (r) => r.contract?.customer ?? "", width: 28 },
  { label: "Servicio", value: (r) => r.service?.name ?? "", width: 26 },
  { label: "Prioridad", value: (r) => r.priority, width: 10, kind: "center" },
  { label: "Respuesta (min)", value: (r) => r.response_minutes, width: 12, kind: "number" },
  { label: "Resolución (min)", value: (r) => r.resolution_minutes, width: 12, kind: "number" },
  { label: "Cálculo", value: (r) => SLA_MODES[r.calendar_mode as keyof typeof SLA_MODES] ?? r.calendar_mode, width: 14 },
  { label: "Penalidad %", value: (r) => r.penalty_pct, width: 10, kind: "number" },
  { label: "Tope %", value: (r) => r.penalty_cap_pct, width: 10, kind: "number" },
  { label: "Tickets", value: (r) => r.tickets, width: 10, kind: "number" },
  { label: "Estado", value: (r) => (r.active ? "Activa" : "Inactiva"), width: 12, kind: "status", tone: (r) => (r.active ? "success" : "neutral") },
];

const COMPLIANCE_EXPORT: ExportColumn<ComplianceRow>[] = [
  { label: "Contrato", value: (r) => r.contract.number ?? "", width: 16 },
  { label: "Cliente", value: (r) => r.contract.customer ?? "", width: 30 },
  { label: "Resueltos", value: (r) => r.resolved, width: 10, kind: "number" },
  { label: "A tiempo", value: (r) => r.met, width: 10, kind: "number" },
  { label: "Fuera de plazo", value: (r) => r.late, width: 12, kind: "number" },
  { label: "Vencidos abiertos", value: (r) => r.open_breached, width: 12, kind: "number" },
  { label: "Cumplimiento %", value: (r) => r.compliance ?? "", width: 12, kind: "number" },
  { label: "Facturado del mes", value: (r) => r.billed, width: 16, kind: "money", currency: (r) => r.currency },
  { label: "Penalidad %", value: (r) => r.penalty_pct, width: 12, kind: "number" },
  { label: "Penalidad estimada", value: (r) => r.penalty, width: 16, kind: "money", currency: (r) => r.currency },
];

const thisMonth = () => new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" }).slice(0, 7);

/** Atención al cliente → Tiempos de atención: reglas por contrato o servicio y cumplimiento con penalidades. */
export default function SlaRulesView() {
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<{ rule?: Rule } | null>(null);
  const [month, setMonth] = useState(thisMonth());
  const [compliance, setCompliance] = useState<Compliance | null>(null);
  const [exporting, setExporting] = useState<"rules" | "compliance" | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Overview>("/v1/sla-rules")
      .then((next) => { if (!cancelled) { setData(next); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo cargar los tiempos de atención."); });
    return () => { cancelled = true; };
  }, [reload]);

  useEffect(() => {
    let cancelled = false;
    apiFetchLater<Compliance>(`/v1/sla-compliance?month=${month}`).then((next) => { if (!cancelled) setCompliance(next); }).catch(() => undefined);
    return () => { cancelled = true; };
  }, [month, reload]);

  async function toggle(rule: Rule) {
    setBusy(true);
    try {
      setData(await apiFetch<Overview>(`/v1/sla-rules/${rule.id}`, {
        method: "PUT",
        body: JSON.stringify({
          contract_id: rule.contract?.id ?? null, service_id: rule.service?.id ?? null, priority: rule.priority, response_minutes: rule.response_minutes,
          resolution_minutes: rule.resolution_minutes, calendar_mode: rule.calendar_mode, penalty_pct: rule.penalty_pct, penalty_cap_pct: rule.penalty_cap_pct,
          notes: rule.notes, active: !rule.active,
        }),
      }));
      toast(rule.active ? "Regla desactivada" : "Regla activada");
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar la regla."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function exportTable<T>(kind: "rules" | "compliance", format: "xlsx" | "csv", rows: T[], columns: ExportColumn<T>[], file: string, title: string) {
    setExporting(kind);
    try {
      await recordExport("tickets", format, rows.length, false, `table=${file}`);
      if (format === "xlsx") await exportXlsx(file, title, columns, rows);
      else exportCsv(file, columns, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setExporting(null);
    }
  }

  const active = (data?.rules ?? []).filter((r) => r.active);
  const penalty = (compliance?.rows ?? []).reduce((sum, row) => sum + (row.currency === "PEN" ? row.penalty : 0), 0);

  return (
    <Screen>
      <PageHead
        title="Tiempos de atención"
        actions={
          <Btn onClick={() => setForm({})} permission="sla.manage">
            <Plus size={16} />
            <span>Nueva regla</span>
          </Btn>
        }
      />
      <Kpis>
        <Kpi label="Reglas activas" value={data ? active.length : "—"} icon={<Scale size={22} />} />
        <Kpi label="Contratos con tiempos propios" value={data ? new Set(active.filter((r) => r.contract).map((r) => r.contract!.id)).size : "—"} icon={<ShieldCheck size={22} />} />
        <Kpi label="Cumplimiento del mes" value={compliance?.totals.compliance != null ? `${compliance.totals.compliance}%` : "—"} icon={<CalendarCheck size={22} />}
          tone={compliance?.totals.compliance != null && compliance.totals.compliance < 90 ? "warning" : "success"} sub={compliance ? `${compliance.totals.met} de ${compliance.totals.resolved} a tiempo` : undefined} />
        <Kpi label="Penalidad estimada" value={compliance ? money(penalty) : "—"} icon={<Gavel size={22} />} tone={penalty > 0 ? "danger" : "brand"} sub="del mes, en soles" />
      </Kpis>

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <>
          <Card title="Reglas" flush>
            {data && data.rules.length ? (
              <>
                <div className="proto-tbl-wrap overflow-x-auto sm:px-2.5 sm:pb-2.5">
                  <table className="proto-tbl w-full border-collapse text-[13px]">
                    <thead>
                      <tr>{["Aplica a", "Prioridad", "Respuesta", "Resolución", "Penalidad", "Tickets", "Estado", "Acciones"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr>
                    </thead>
                    <tbody>
                      {data.rules.map((rule) => (
                        <tr key={rule.id} className={rule.active ? undefined : "opacity-60"}>
                          <td className={TD} data-label="Aplica a">
                            {rule.contract ? (
                              <Link href={`/contracts/${rule.contract.id}`} className="font-semibold text-[color:var(--p-brand-text)] hover:underline">{rule.contract.number}</Link>
                            ) : <strong className="font-semibold">Todos los contratos</strong>}
                            <small className="app-muted block text-xs">{[rule.contract?.customer, rule.service ? `Servicio: ${rule.service.name}` : "Cualquier servicio"].filter(Boolean).join(" · ")}</small>
                          </td>
                          <td className={TD} data-label="Prioridad"><Chip tone={rule.priority === "P1" ? "danger" : rule.priority === "P2" ? "warning" : "neutral"}>{rule.priority}</Chip></td>
                          <td className={TD} data-label="Respuesta">{minutesText(rule.response_minutes)}</td>
                          <td className={TD} data-label="Resolución">
                            {minutesText(rule.resolution_minutes)}
                            <small className="app-muted block text-xs">{SLA_MODES[rule.calendar_mode as keyof typeof SLA_MODES] ?? rule.calendar_mode}</small>
                          </td>
                          <td className={TD} data-label="Penalidad">{rule.penalty_pct ? `${rule.penalty_pct} % por incumplido${rule.penalty_cap_pct ? ` · tope ${rule.penalty_cap_pct} %` : ""}` : "—"}</td>
                          <td className={TD} data-label="Tickets">{rule.tickets}</td>
                          <td className={TD} data-label="Estado"><Badge tone={rule.active ? "success" : "neutral"}>{rule.active ? "Activa" : "Inactiva"}</Badge></td>
                          <td className={TD} data-label="Acciones">
                            <div className="flex flex-wrap gap-1.5">
                              <Btn size="sm" variant="ghost" permission="sla.manage" disabled={busy} onClick={() => setForm({ rule })}>Editar</Btn>
                              <Btn size="sm" variant={rule.active ? "danger-ghost" : "secondary"} permission="sla.manage" disabled={busy} onClick={() => toggle(rule)}>{rule.active ? "Desactivar" : "Activar"}</Btn>
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                  <ExportButtons permission="tickets.export" total={data.rules.length} busy={exporting === "rules"} onExport={(format) => exportTable("rules", format, data.rules, RULE_EXPORT, "reglas-de-sla", "Reglas de SLA por contrato")} />
                  <span className="app-muted text-xs">{data.rules.length} {data.rules.length === 1 ? "regla" : "reglas"}</span>
                </div>
              </>
            ) : (
              <p className="app-muted px-5 pb-5">{data ? "Sin reglas: todos los tickets siguen la política de la empresa." : "Cargando…"}</p>
            )}
            <p className="app-muted px-5 pb-4 text-xs">
              Orden: regla del contrato y el servicio, regla del contrato, regla del servicio y, si no hay ninguna, la política de la empresa (con el factor Premium).
              Un cambio vale para los tickets que se clasifiquen desde ahora.
            </p>
          </Card>

          {data && (
            <Card title="Política de la empresa" actions={<Link href="/sla-calendar" className="text-[12.5px] text-[color:var(--p-brand-text)] hover:underline">Calendario laboral y SLA</Link>}>
              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {data.policies.map((p) => (
                  <div key={p.priority} className="rounded-xl border border-[color:var(--app-border)] p-2.5">
                    <strong className="font-semibold">{p.priority} · {p.label}</strong>
                    <small className="app-muted block text-xs">Respuesta {minutesText(p.response_minutes)} · resolución {minutesText(p.resolution_minutes)}</small>
                    <small className="app-muted block text-xs">{SLA_MODES[p.mode as keyof typeof SLA_MODES] ?? p.mode}</small>
                  </div>
                ))}
              </div>
              <p className="app-muted mt-2 text-xs">Contrato Premium sin regla propia: {Math.round(data.premium_factor * 100)} % de estos tiempos.</p>
            </Card>
          )}

          <Card
            title="Cumplimiento por contrato"
            flush
            actions={<input type="month" className={`${INPUT} min-h-8 w-auto py-1 text-xs`} value={month} max={thisMonth()} onChange={(e) => e.target.value && setMonth(e.target.value)} aria-label="Mes" />}
          >
            {compliance && compliance.rows.length ? (
              <>
                <div className="proto-tbl-wrap overflow-x-auto sm:px-2.5 sm:pb-2.5">
                  <table className="proto-tbl w-full border-collapse text-[13px]">
                    <thead>
                      <tr>{["Contrato", "Resueltos", "A tiempo", "Fuera de plazo", "Vencidos abiertos", "Cumplimiento", "Facturado", "Penalidad"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr>
                    </thead>
                    <tbody>
                      {compliance.rows.map((row) => (
                        <tr key={row.contract.id}>
                          <td className={TD} data-label="Contrato">
                            <Link href={`/contracts/${row.contract.id}`} className="font-semibold text-[color:var(--p-brand-text)] hover:underline">{row.contract.number ?? "Contrato"}</Link>
                            <small className="app-muted block text-xs">{row.contract.customer}{row.contract.sla_level === "PREMIUM" ? " · Premium" : ""}</small>
                          </td>
                          <td className={TD} data-label="Resueltos">{row.resolved}</td>
                          <td className={TD} data-label="A tiempo">{row.met}</td>
                          <td className={TD} data-label="Fuera de plazo"><span className={row.late ? "text-[color:var(--p-danger-text)]" : undefined}>{row.late}</span></td>
                          <td className={TD} data-label="Vencidos abiertos"><span className={row.open_breached ? "text-[color:var(--p-danger-text)]" : undefined}>{row.open_breached}</span></td>
                          <td className={TD} data-label="Cumplimiento">{row.compliance != null ? `${row.compliance} %` : "—"}</td>
                          <td className={TD} data-label="Facturado">{money(row.billed, row.currency)}</td>
                          <td className={TD} data-label="Penalidad">
                            {row.penalty_pct ? (
                              <>
                                <strong className="font-semibold">{money(row.penalty, row.currency)}</strong>
                                <small className="app-muted block text-xs">{row.penalty_pct} %{row.penalty_capped ? " (tope)" : ""}</small>
                              </>
                            ) : "—"}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                  <ExportButtons permission="tickets.export" total={compliance.rows.length} busy={exporting === "compliance"} onExport={(format) => exportTable("compliance", format, compliance.rows, COMPLIANCE_EXPORT, `cumplimiento-sla-${month}`, `Cumplimiento de SLA · ${month}`)} />
                  <span className="app-muted text-xs">{compliance.rows.length} {compliance.rows.length === 1 ? "contrato" : "contratos"}</span>
                </div>
              </>
            ) : (
              <p className="app-muted px-5 pb-5">{compliance ? "Sin tickets de contratos resueltos o vencidos en este mes." : "Cargando…"}</p>
            )}
            <Notice>La penalidad es un cálculo: el porcentaje de la regla por cada ticket incumplido sobre lo facturado del contrato en el mes (sin IGV), hasta el tope. No emite notas de crédito.</Notice>
          </Card>
        </>
      )}

      {form && data && <RuleModal rule={form.rule} data={data} onClose={() => setForm(null)} onSaved={(next) => { setData(next); setForm(null); toast(form.rule ? "Regla actualizada" : "Regla creada"); }} />}
      {toasts}
    </Screen>
  );
}

function RuleModal({ rule, data, onClose, onSaved }: { rule?: Rule; data: Overview; onClose: () => void; onSaved: (data: Overview) => void }) {
  const [contract, setContract] = useState(rule?.contract?.id ?? "");
  const [service, setService] = useState(rule?.service?.id ?? "");
  const [priority, setPriority] = useState(rule?.priority ?? "P2");
  const [response, setResponse] = useState(String(rule?.response_minutes ?? 60));
  const [resolution, setResolution] = useState(String(rule?.resolution_minutes ?? 240));
  const [mode, setMode] = useState(rule?.calendar_mode ?? "BUSINESS");
  const [penalty, setPenalty] = useState(rule?.penalty_pct ? String(rule.penalty_pct) : "");
  const [cap, setCap] = useState(rule?.penalty_cap_pct ? String(rule.penalty_cap_pct) : "");
  const [notes, setNotes] = useState(rule?.notes ?? "");
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);
  const policy = data.policies.find((p) => p.priority === priority);

  async function save() {
    if (!contract && !service) return setError("Elige el contrato, el servicio o los dos.");
    if (!(Number(response) > 0) || !(Number(resolution) > 0)) return setError("Indica los tiempos en minutos.");
    if (Number(resolution) < Number(response)) return setError("La resolución no puede ser menor que la respuesta.");
    setSaving(true);
    setError("");
    try {
      onSaved(await apiFetch<Overview>(rule ? `/v1/sla-rules/${rule.id}` : "/v1/sla-rules", {
        method: rule ? "PUT" : "POST",
        body: JSON.stringify({
          contract_id: contract || null, service_id: service || null, priority, response_minutes: Number(response), resolution_minutes: Number(resolution),
          calendar_mode: mode, penalty_pct: penalty === "" ? 0 : Number(penalty), penalty_cap_pct: cap === "" ? 0 : Number(cap), notes: notes.trim() || null,
        }),
      }));
    } catch (err) {
      setError(firstError(err, "No se pudo guardar la regla."));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Modal title={rule ? "Editar tiempos de atención" : "Nuevos tiempos de atención"} onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn onClick={save} disabled={saving} permission="sla.manage">Guardar</Btn>
      </>
    }>
      <FormGrid>
        <Field label="Contrato" span={2} hint="Vacío: vale para el servicio en cualquier contrato.">
          <SearchSelect value={contract} onChange={setContract} options={[{ value: "", label: "Cualquier contrato" }, ...data.contracts.map((c) => ({ value: c.id, label: c.contract_number, hint: [c.customer, c.sla_level === "PREMIUM" ? "Premium" : null].filter(Boolean).join(" · ") }))]}
            placeholder="Seleccionar…" searchPlaceholder="Buscar contrato o cliente…" />
        </Field>
        <Field label="Prioridad">
          <PickSelect className={INPUT} ariaLabel="Prioridad" value={priority} onChange={setPriority} options={PRIORITIES} />
        </Field>
        <Field label="Servicio" span={3} hint="Vacío: vale para cualquier servicio del contrato.">
          <SearchSelect value={service} onChange={setService} options={[{ value: "", label: "Cualquier servicio" }, ...data.services.map((s) => ({ value: s.id, label: s.name, hint: s.code }))]}
            placeholder="Seleccionar…" searchPlaceholder="Buscar servicio…" />
        </Field>
        <Field label="Respuesta (minutos)" hint={policy ? `Política: ${minutesText(policy.response_minutes)}` : undefined}>
          <input className={INPUT} type="number" min="1" max="43200" value={response} onChange={(e) => setResponse(e.target.value)} />
        </Field>
        <Field label="Resolución (minutos)" hint={policy ? `Política: ${minutesText(policy.resolution_minutes)}` : undefined}>
          <input className={INPUT} type="number" min="1" max="43200" value={resolution} onChange={(e) => setResolution(e.target.value)} />
        </Field>
        <Field label="Cálculo">
          <PickSelect className={INPUT} ariaLabel="Cálculo" value={mode} onChange={setMode} options={[["BUSINESS", "Horario hábil"], ["24X7", "24×7"]]} />
        </Field>
        <Field label="Penalidad por incumplido (%)">
          <input className={INPUT} type="number" min="0" max="100" step="0.5" value={penalty} onChange={(e) => setPenalty(e.target.value)} />
        </Field>
        <Field label="Tope del mes (%)" span={2} hint="Sobre lo facturado del contrato en el mes. Vacío: sin tope.">
          <input className={INPUT} type="number" min="0" max="100" step="0.5" value={cap} onChange={(e) => setCap(e.target.value)} />
        </Field>
        <Field label="Nota" span={3} error={error}>
          <input className={INPUT} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} placeholder="Anexo SLA del contrato" />
        </Field>
      </FormGrid>
    </Modal>
  );
}
