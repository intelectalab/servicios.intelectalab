"use client";

import { useEffect, useState } from "react";
import { BellRing, CalendarClock, HandCoins, ListChecks, Plus, Send, Wand2 } from "lucide-react";
import { apiFetch, apiFetchLater } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, Chip, DataTable, ExportButtons, Field, FilterSelect, Filters, FormGrid, INPUT, Kpi, Kpis, LoadError, Modal, Notice,
  PAGE_SIZES, PageHead, Pager, Screen, SearchInput, TD, TH, applySort, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { ReceivableModal } from "@/components/dashboard/finance/Receivables";
import { useAccess } from "@/lib/access-context";
import type { PaginatedResponse } from "@/types/customer";

type Rule = {
  id: string; name: string; days_offset: number; action: string; action_label: string; min_amount: number; active: boolean;
  sent: number; created_by: string | null; lock_version: number;
};

type Overview = {
  rules: Rule[];
  kpis: { active_rules: number; sent_30: number; receivables_30: number; promises: number; broken_promises: number; overdue: number };
  actions: { value: string; label: string }[];
  suggested: { days_offset: number; name: string; action: string }[];
  last_run: string | null;
};

type Run = {
  id: string; run_date: string; receivable_id: string; invoice_number: string | null; customer: string | null; rule: string; days_offset: number;
  action: string; action_label: string; status: "SENT" | "SKIPPED" | "FAILED"; status_label: string; detail: string | null; origin: string; created_at: string;
};

const ACTION_LABELS: Record<string, string> = {
  EMAIL: "Correo al cliente", PORTAL_NOTICE: "Aviso en su portal", INTERNAL: "Aviso interno", WHATSAPP: "WhatsApp al cliente",
};

/** "3 días antes", "el día del vencimiento", "15 días después". */
export const whenText = (days: number) =>
  days < 0 ? `${-days} ${days === -1 ? "día" : "días"} antes del vencimiento` : days === 0 ? "El día del vencimiento" : `${days} ${days === 1 ? "día" : "días"} de atraso`;

const RULE_EXPORT: ExportColumn<Rule>[] = [
  { label: "Regla", value: (r) => r.name, width: 34 },
  { label: "Cuándo", value: (r) => whenText(r.days_offset), width: 26 },
  { label: "Días", value: (r) => r.days_offset, width: 8, kind: "number" },
  { label: "Acción", value: (r) => r.action_label, width: 22 },
  { label: "Saldo mínimo", value: (r) => r.min_amount, width: 14, kind: "money" },
  { label: "Envíos", value: (r) => r.sent, width: 10, kind: "number" },
  { label: "Estado", value: (r) => (r.active ? "Activa" : "Inactiva"), width: 12, kind: "status", tone: (r) => (r.active ? "success" : "neutral") },
];

const RUN_EXPORT: ExportColumn<Run>[] = [
  { label: "Fecha", value: (r) => shortDate(r.run_date), width: 14, kind: "center" },
  { label: "Comprobante", value: (r) => r.invoice_number ?? "", width: 18 },
  { label: "Cliente", value: (r) => r.customer ?? "", width: 30 },
  { label: "Regla", value: (r) => r.rule, width: 30 },
  { label: "Acción", value: (r) => r.action_label, width: 20 },
  { label: "Resultado", value: (r) => r.status_label, width: 12, kind: "status", tone: (r) => (r.status === "SENT" ? "success" : r.status === "FAILED" ? "danger" : "neutral") },
  { label: "Detalle", value: (r) => r.detail ?? "", width: 50 },
  { label: "Origen", value: (r) => r.origin, width: 22 },
];

const STATUS_FILTER: [string, string][] = [["SENT", "Enviado"], ["SKIPPED", "Omitido"], ["FAILED", "Fallido"]];
const ACTION_FILTER: [string, string][] = Object.entries(ACTION_LABELS);

const runKey = (run: Run) => run.id;

/** Facturar y cobrar → Cobranza automática: la escalera de reglas, la corrida a mano y la bitácora de envíos. */
export default function CollectionsView() {
  const { can } = useAccess();
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<{ rule?: Rule } | null>(null);
  const [exportingRules, setExportingRules] = useState(false);

  // Bitácora
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [action, setAction] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const [runs, setRuns] = useState<PaginatedResponse<Run> | null>(null);
  const [runsLoading, setRunsLoading] = useState(true);
  const [exporting, setExporting] = useState(false);
  const [openReceivable, setOpenReceivable] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Overview>("/v1/collection-rules")
      .then((next) => { if (!cancelled) { setData(next); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo cargar la cobranza automática."); });
    return () => { cancelled = true; };
  }, [reload]);

  useEffect(() => {
    const timer = window.setTimeout(() => { setSearch(searchInput.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const topParams = (params: URLSearchParams) => {
    if (search) params.set("search", search);
    if (status) params.set("status", status);
    if (action) params.set("action", action);
    return params;
  };

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setRunsLoading(true);
      const params = topParams(new URLSearchParams({ per_page: String(perPage), page: String(page) }));
      applySort(applyFilters(params, columnFilters.param), sort);
      try {
        const next = await apiFetchLater<PaginatedResponse<Run>>(`/v1/collection-runs?${params}`);
        if (!cancelled) setRuns(next);
      } catch {
        // La bitácora queda como estaba; las reglas tienen su propio aviso de error.
      } finally {
        if (!cancelled) setRunsLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, perPage, search, status, action, columnFilters.param, sort, reload]);

  async function run() {
    setBusy(true);
    try {
      const result = await apiFetch<{ receivables: number; sent: number; skipped: number; failed: number }>("/v1/collection-rules/run", { method: "POST" });
      if (!result.receivables) toast("No había envíos pendientes: cada regla ya se aplicó o ninguna cuenta la alcanza.", "warning");
      else toast(`${result.sent} ${result.sent === 1 ? "envío" : "envíos"} a ${result.receivables} ${result.receivables === 1 ? "cuenta" : "cuentas"}`,
        result.failed ? "warning" : "success",
        [result.skipped ? `${result.skipped} omitidos` : null, result.failed ? `${result.failed} fallidos (se reintentan en la próxima corrida)` : null].filter(Boolean).join(" · ") || undefined);
      setReload((n) => n + 1);
    } catch (err) {
      toast(firstError(err, "No se pudo correr la cobranza."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function useSuggested() {
    setBusy(true);
    try {
      setData(await apiFetch<Overview>("/v1/collection-rules/suggested", { method: "POST" }));
      toast("Escalera sugerida creada");
    } catch (err) {
      toast(firstError(err, "No se pudo crear la escalera."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function toggle(rule: Rule) {
    setBusy(true);
    try {
      setData(await apiFetch<Overview>(`/v1/collection-rules/${rule.id}`, {
        method: "PUT", body: JSON.stringify({ name: rule.name, days_offset: rule.days_offset, action: rule.action, min_amount: rule.min_amount, active: !rule.active }),
      }));
      toast(rule.active ? "Regla desactivada" : "Regla activada");
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar la regla."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function exportRules(format: "xlsx" | "csv") {
    if (!data) return;
    setExportingRules(true);
    try {
      await recordExport("receivables", format, data.rules.length, false, "table=collection-rules");
      if (format === "xlsx") await exportXlsx("reglas-de-cobranza", "Reglas de cobranza", RULE_EXPORT, data.rules);
      else exportCsv("reglas-de-cobranza", RULE_EXPORT, data.rules);
      toast(`${data.rules.length} ${data.rules.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setExportingRules(false);
    }
  }

  async function exportRuns(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<Run>("/v1/collection-runs", applySort(columnFilters.apply(topParams(new URLSearchParams())), sort));
      await recordExport("receivables", format, rows.length, false, "table=collection-runs");
      if (format === "xlsx") await exportXlsx("bitacora-de-cobranza", "Bitácora de cobranza", RUN_EXPORT, rows);
      else exportCsv("bitacora-de-cobranza", RUN_EXPORT, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la bitácora.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const active = (data?.rules ?? []).filter((rule) => rule.active).sort((a, b) => a.days_offset - b.days_offset);

  const runCols: Column<Run>[] = [
    { label: "Fecha", sortKey: "date", filter: "date", render: (r) => <span className="whitespace-nowrap">{shortDate(r.run_date)}</span> },
    {
      label: "Comprobante", sortKey: "invoice", filter: "text",
      render: (r) => (
        <div className="min-w-[140px]">
          <strong className="font-semibold">{r.invoice_number ?? "—"}</strong>
          <small className="app-muted block text-xs">{r.customer ?? "—"}</small>
        </div>
      ),
    },
    {
      label: "Regla", sortKey: "rule", filter: "text",
      render: (r) => (
        <div className="min-w-[160px] max-w-[260px]">
          <span>{r.rule}</span>
          <small className="app-muted block text-xs">{r.action_label} · {whenText(r.days_offset).toLowerCase()}</small>
        </div>
      ),
    },
    {
      label: "Resultado", sortKey: "status",
      render: (r) => <Badge tone={r.status === "SENT" ? "success" : r.status === "FAILED" ? "danger" : "neutral"}>{r.status_label}</Badge>,
    },
    { label: "Detalle", render: (r) => <span className="block min-w-[180px] max-w-[320px] text-[12.5px]">{r.detail ?? "—"}</span> },
    { label: "Origen", render: (r) => <span className="app-muted whitespace-nowrap text-[12.5px]">{r.origin}</span> },
  ];

  return (
    <Screen>
      <PageHead
        title="Cobranza automática"
        actions={
          <>
            <Btn variant="secondary" onClick={run} permission="receivables.manage" disabled={busy || !active.length} title={active.length ? "Aplica ahora las reglas activas" : "No hay reglas activas"}>
              <Send size={16} />
              <span>Correr ahora</span>
            </Btn>
            <Btn onClick={() => setForm({})} permission="receivables.manage">
              <Plus size={16} />
              <span>Nueva regla</span>
            </Btn>
          </>
        }
      />

      <Kpis>
        <Kpi label="Reglas activas" value={kpis ? kpis.active_rules : "—"} icon={<ListChecks size={22} />} sub={data?.last_run ? `Última corrida: ${dateTime(data.last_run)}` : "Aún no se ha corrido"} />
        <Kpi label="Envíos (30 días)" value={kpis ? kpis.sent_30 : "—"} icon={<BellRing size={22} />} tone="success" sub={kpis ? `a ${kpis.receivables_30} ${kpis.receivables_30 === 1 ? "cuenta" : "cuentas"}` : undefined} />
        <Kpi label="Cuentas vencidas" value={kpis ? kpis.overdue : "—"} icon={<CalendarClock size={22} />} tone={kpis?.overdue ? "danger" : "brand"} />
        <Kpi label="Promesas de pago" value={kpis ? kpis.promises : "—"} icon={<HandCoins size={22} />} tone={kpis?.broken_promises ? "warning" : "brand"} sub={kpis?.broken_promises ? `${kpis.broken_promises} incumplidas` : "vigentes"} />
      </Kpis>

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <>
          {data && !data.rules.length && (
            <Card title="Empieza con la escalera sugerida">
              <ol className="mb-3 grid gap-1.5 text-[13px]">
                {data.suggested.map((step, index) => (
                  <li key={index} className="flex flex-wrap items-center gap-2">
                    <Chip tone={step.days_offset < 0 ? "info" : step.days_offset >= 30 ? "danger" : "warning"}>{whenText(step.days_offset)}</Chip>
                    <span>{step.name}</span>
                    <span className="app-muted">· {ACTION_LABELS[step.action]}</span>
                  </li>
                ))}
              </ol>
              <div className="flex flex-wrap gap-2">
                <Btn onClick={useSuggested} permission="receivables.manage" disabled={busy}>
                  <Wand2 size={16} />
                  <span>Usar escalera sugerida</span>
                </Btn>
                <Btn variant="ghost" onClick={() => setForm({})} permission="receivables.manage">Armar la mía</Btn>
              </div>
            </Card>
          )}

          {active.length > 0 && (
            <Card title="Escalera de cobranza">
              <ol className="flex gap-2 overflow-x-auto pb-1">
                {active.map((rule) => (
                  <li key={rule.id} className="min-w-[150px] rounded-xl border border-[color:var(--app-border)] p-2.5">
                    <Chip tone={rule.days_offset < 0 ? "info" : rule.days_offset >= 30 ? "danger" : "warning"}>
                      {rule.days_offset < 0 ? `${rule.days_offset} d` : rule.days_offset === 0 ? "Día 0" : `+${rule.days_offset} d`}
                    </Chip>
                    <strong className="mt-1 block text-[13px] font-semibold leading-snug">{rule.name}</strong>
                    <small className="app-muted block text-xs">{rule.action_label}{rule.min_amount ? ` · desde ${money(rule.min_amount)}` : ""}</small>
                  </li>
                ))}
              </ol>
              <p className="app-muted mt-2 text-xs">Corre cada día a las 08:00. Cada regla se aplica una sola vez por comprobante; si a uno le tocan varias de la misma acción, sale la más avanzada. Un comprobante con promesa de pago no recibe cobranza hasta el día siguiente a la fecha prometida.</p>
            </Card>
          )}

          {data && data.rules.length > 0 && (
            <Card title="Reglas" flush>
              <div className="proto-tbl-wrap overflow-x-auto sm:px-2.5 sm:pb-2.5">
                <table className="proto-tbl w-full border-collapse text-[13px]">
                  <thead>
                    <tr>{["Regla", "Cuándo", "Acción", "Saldo mínimo", "Envíos", "Estado", "Acciones"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr>
                  </thead>
                  <tbody>
                    {data.rules.map((rule) => (
                      <tr key={rule.id} className={rule.active ? undefined : "opacity-60"}>
                        <td className={TD} data-label="Regla"><strong className="font-semibold">{rule.name}</strong></td>
                        <td className={TD} data-label="Cuándo">{whenText(rule.days_offset)}</td>
                        <td className={TD} data-label="Acción">
                          {rule.action_label}
                          {rule.action === "WHATSAPP" && <small className="block text-xs text-[color:var(--p-warning-text)]">Sin proveedor de WhatsApp: queda omitido</small>}
                        </td>
                        <td className={TD} data-label="Saldo mínimo">{rule.min_amount ? money(rule.min_amount) : "—"}</td>
                        <td className={TD} data-label="Envíos">{rule.sent}</td>
                        <td className={TD} data-label="Estado"><Badge tone={rule.active ? "success" : "neutral"}>{rule.active ? "Activa" : "Inactiva"}</Badge></td>
                        <td className={TD} data-label="Acciones">
                          <div className="flex flex-wrap gap-1.5">
                            <Btn size="sm" variant="ghost" permission="receivables.manage" disabled={busy} onClick={() => setForm({ rule })}>Editar</Btn>
                            <Btn size="sm" variant={rule.active ? "danger-ghost" : "secondary"} permission="receivables.manage" disabled={busy} onClick={() => toggle(rule)}>
                              {rule.active ? "Desactivar" : "Activar"}
                            </Btn>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                <ExportButtons permission="receivables.export" total={data.rules.length} busy={exportingRules} onExport={exportRules} />
                <span className="app-muted text-xs">{data.rules.length} {data.rules.length === 1 ? "regla" : "reglas"}</span>
              </div>
            </Card>
          )}

          <h2 className="mb-2 mt-1 text-[15px] font-semibold">Bitácora de envíos</h2>
          <Filters>
            <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar comprobante, cliente o regla" />
            <FilterSelect label="Resultado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={STATUS_FILTER} />
            <FilterSelect label="Acción" value={action} onChange={(value) => { setAction(value); setPage(1); }} options={ACTION_FILTER} />
            <ColumnFilterBar
              filters={columnFilters}
              hasOtherFilters={Boolean(searchInput || status || action)}
              onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setAction(""); setPage(1); }}
            />
          </Filters>
          <Card flush>
            <DataTable
              tableId="collection-runs" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={runsLoading}
              onFilter={(column) => addColumnFilter(columnFilters, column)}
              cols={runCols}
              rows={runs?.data ?? []}
              rowKey={runKey}
              onRowClick={(r) => setOpenReceivable(r.receivable_id)}
              loading={runsLoading && !runs}
              empty={search || status || action || columnFilters.param !== "[]" ? "No hay envíos con estos filtros." : "Aún no hay envíos de cobranza."}
            />
            {runs && (
              <Pager
                loading={runsLoading}
                page={runs.current_page}
                lastPage={runs.last_page}
                total={runs.total}
                perPage={runs.per_page}
                onPage={setPage}
                onPerPage={(size) => { setPerPage(size); setPage(1); }}
                left={<ExportButtons permission="receivables.export" total={runs.total} busy={exporting} onExport={exportRuns} />}
              />
            )}
          </Card>
        </>
      )}

      {form && data && (
        <RuleModal
          rule={form.rule}
          actions={data.actions}
          onClose={() => setForm(null)}
          onSaved={(next) => { setData(next); setForm(null); toast(form.rule ? "Regla actualizada" : "Regla creada"); }}
        />
      )}
      {openReceivable && <ReceivableModal id={openReceivable} version={reload} seesInvoices={can("billing.view")} onClose={() => setOpenReceivable(null)} />}
      {toasts}
    </Screen>
  );
}

function RuleModal({ rule, actions, onClose, onSaved }: { rule?: Rule; actions: { value: string; label: string }[]; onClose: () => void; onSaved: (data: Overview) => void }) {
  const [name, setName] = useState(rule?.name ?? "");
  const [when, setWhen] = useState<"before" | "due" | "after">(rule ? (rule.days_offset < 0 ? "before" : rule.days_offset === 0 ? "due" : "after") : "after");
  const [days, setDays] = useState(rule ? String(Math.abs(rule.days_offset) || "") : "1");
  const [action, setAction] = useState(rule?.action ?? "EMAIL");
  const [min, setMin] = useState(rule?.min_amount ? String(rule.min_amount) : "");
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);
  const offset = when === "due" ? 0 : (when === "before" ? -1 : 1) * (Number(days) || 0);

  async function save() {
    if (!name.trim()) return setError("El nombre es obligatorio.");
    if (when !== "due" && !(Number(days) > 0)) return setError("Indica los días.");
    if (offset < -30 || offset > 365) return setError("Antes del vencimiento van hasta 30 días; después, hasta 365.");
    setSaving(true);
    setError("");
    try {
      onSaved(await apiFetch<Overview>(rule ? `/v1/collection-rules/${rule.id}` : "/v1/collection-rules", {
        method: rule ? "PUT" : "POST",
        body: JSON.stringify({ name: name.trim(), days_offset: offset, action, min_amount: min === "" ? 0 : Number(min) }),
      }));
    } catch (err) {
      setError(firstError(err, "No se pudo guardar la regla."));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Modal title={rule ? "Editar regla de cobranza" : "Nueva regla de cobranza"} onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn onClick={save} disabled={saving} permission="receivables.manage">Guardar</Btn>
      </>
    }>
      <FormGrid>
        <Field label="Nombre" required span={3} error={error}>
          <input className={INPUT} value={name} onChange={(e) => setName(e.target.value)} maxLength={150} autoFocus placeholder="Segundo recordatorio" />
        </Field>
        <Field label="Cuándo">
          <PickSelect className={INPUT} ariaLabel="Cuándo" value={when} onChange={(v) => setWhen(v as typeof when)}
            options={[["before", "Antes del vencimiento"], ["due", "El día del vencimiento"], ["after", "Después del vencimiento"]]} />
        </Field>
        <Field label="Días" hint={when === "due" ? undefined : when === "before" ? "Hasta 30" : "Hasta 365"}>
          <input className={INPUT} type="number" min="1" max={when === "before" ? 30 : 365} disabled={when === "due"} value={when === "due" ? "" : days} onChange={(e) => setDays(e.target.value)} />
        </Field>
        <Field label="Acción">
          <PickSelect className={INPUT} ariaLabel="Acción" value={action} onChange={setAction} options={actions.map((a): [string, string] => [a.value, a.label])} />
        </Field>
        <Field label="Saldo mínimo" span={3} hint="Solo para comprobantes con al menos este saldo (en su moneda). Vacío: todos.">
          <input className={INPUT} type="number" min="0" step="0.01" inputMode="decimal" value={min} onChange={(e) => setMin(e.target.value)} />
        </Field>
      </FormGrid>
      <Notice>
        {action === "EMAIL" ? (offset < 0 ? "Correo «Comprobante por vencer»" : "Correo «Comprobante vencido»") + " a los usuarios del portal del cliente o a su correo principal. Su texto se cambia en Administración → Notificaciones."
          : action === "PORTAL_NOTICE" ? "Aviso en el portal del cliente durante 7 días."
            : action === "INTERNAL" ? "Aviso a quien vendió y a quienes gestionan la cobranza."
              : "WhatsApp no tiene proveedor conectado: el envío queda omitido en la bitácora."}
      </Notice>
    </Modal>
  );
}
