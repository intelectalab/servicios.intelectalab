"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, CalendarClock, Copy, FileStack, Pencil, Plus, Search, Tags, Trash2, Users, Zap } from "lucide-react";
import { ApiError, apiFetch, apiFetchLater } from "@/lib/api";
import { excelTone, historyLabel, money, shortDate } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, Chip, DataTable, ExportButtons, Field, FilterSelect, Filters, FormGrid, INPUT, Kpi, Kpis, Kv, LoadError, Modal, Notice,
  PAGE_SIZES, PageHead, Pager, Screen, SearchInput, SearchSelect, SelectionBar, TD, TH, Timeline, applySort, useRowSelection, useToasts,
  type Column, type SortState, type Tone,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import { SortableBoard } from "@/components/ui/sortable-cards";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { ReasonModal } from "@/components/dashboard/crm/CrmModals";
import type { HistoryEntry } from "@/types/commercial";
import type { PaginatedResponse } from "@/types/customer";

type Status = "DRAFT" | "ACTIVE" | "EXPIRED";

type RateCard = {
  id: string; code: string; name: string; customer: { id: string; name: string | null } | null; currency: string;
  valid_from: string; valid_to: string | null; status: Status; status_label: string; lines_count: number; notes: string | null;
  expired_reason: string | null; previous_id: string | null; lock_version: number; created_at: string;
};

type Line = {
  id: string; service: { id: string; code: string; name: string; unit: string | null }; unit_price: number; min_quantity: number | null;
  notes: string | null; catalog_price: number | null;
};

type Detail = RateCard & {
  activated_by: string | null; activated_at: string | null; previous: { id: string; code: string } | null;
  next: { id: string; code: string; status: Status } | null; lines: Line[];
  contracts: { id: string; contract_number: string; status: string }[]; history: HistoryEntry[];
};

type Options = {
  customers: { id: string; name: string }[];
  services: { id: string; code: string; name: string; unit: string | null; status: string; catalog_price: number | null }[];
};

type Resolved = {
  source: string; source_label: string; rate_card_code: string | null; rate_card_name: string | null; unit_price: number | null;
  currency: string; min_quantity: number | null; original_price: number | null; original_currency: string | null;
};

const TONES: Record<Status, Tone> = { DRAFT: "neutral", ACTIVE: "success", EXPIRED: "muted" };
const STATUS_FILTER: [string, string][] = [["ACTIVE", "Vigente"], ["DRAFT", "Borrador"], ["EXPIRED", "Vencido"]];
const SCOPE_FILTER: [string, string][] = [["GENERAL", "General"], ["CUSTOMER", "De un cliente"]];
const period = (card: RateCard) => `${shortDate(card.valid_from)} – ${card.valid_to ? shortDate(card.valid_to) : "sin fin"}`;
const diffPct = (price: number, catalog: number | null) => (catalog ? Math.round(((price - catalog) / catalog) * 1000) / 10 : null);

const EXPORT_COLUMNS: ExportColumn<RateCard>[] = [
  { label: "Código", value: (c) => c.code, width: 16, kind: "center" },
  { label: "Nombre", value: (c) => c.name, width: 30 },
  { label: "Cliente", value: (c) => c.customer?.name ?? "General", width: 30 },
  { label: "Moneda", value: (c) => c.currency, width: 8, kind: "center" },
  { label: "Desde", value: (c) => shortDate(c.valid_from), width: 14, kind: "center" },
  { label: "Hasta", value: (c) => (c.valid_to ? shortDate(c.valid_to) : ""), width: 14, kind: "center" },
  { label: "Precios", value: (c) => c.lines_count, width: 10, kind: "number" },
  { label: "Estado", value: (c) => c.status_label, width: 12, kind: "status", tone: (c) => excelTone(TONES[c.status]) },
];

const LINE_EXPORT: ExportColumn<Line>[] = [
  { label: "Código", value: (l) => l.service.code, width: 14, kind: "center" },
  { label: "Servicio", value: (l) => l.service.name, width: 34 },
  { label: "Unidad", value: (l) => l.service.unit ?? "", width: 12 },
  { label: "Precio del catálogo (S/)", value: (l) => l.catalog_price ?? "", width: 16, kind: "money" },
  { label: "Precio del tarifario", value: (l) => l.unit_price, width: 16, kind: "money" },
  { label: "Diferencia %", value: (l) => diffPct(l.unit_price, l.catalog_price) ?? "", width: 12, kind: "number" },
  { label: "Cantidad mínima", value: (l) => l.min_quantity ?? "", width: 12, kind: "number" },
  { label: "Nota", value: (l) => l.notes ?? "", width: 30 },
];

const cardKey = (card: RateCard) => card.id;

// ====================================================================== Listado

/** Clientes y contratos → Tarifarios: precios por servicio, generales o de un cliente. */
export function RateCardsList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [scope, setScope] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const [reload, setReload] = useState(0);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const { selection, selectedRows, clear } = useRowSelection(cardKey);
  const [data, setData] = useState<(PaginatedResponse<RateCard> & { kpis: { active: number; customers: number; drafts: number; expiring: number } }) | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [exporting, setExporting] = useState(false);
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    const timer = window.setTimeout(() => { setSearch(searchInput.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const top = (params: URLSearchParams) => {
    if (search) params.set("search", search);
    if (status) params.set("status", status);
    if (scope) params.set("scope", scope);
    return params;
  };

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const params = top(new URLSearchParams({ per_page: String(perPage), page: String(page) }));
      applySort(applyFilters(params, columnFilters.param), sort);
      try {
        const next = await apiFetch<typeof data>(`/v1/rate-cards?${params}`);
        if (!cancelled) { setData(next); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los tarifarios.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, perPage, search, status, scope, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv", picked?: RateCard[]) {
    setExporting(true);
    try {
      const rows = picked ?? (await fetchAllPages<RateCard>("/v1/rate-cards", applySort(columnFilters.apply(top(new URLSearchParams())), sort)));
      await recordExport("rate_cards", format, rows.length, Boolean(picked));
      if (format === "xlsx") await exportXlsx("tarifarios", "Tarifarios", EXPORT_COLUMNS, rows);
      else exportCsv("tarifarios", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const cols: Column<RateCard>[] = [
    {
      label: "Tarifario", sortKey: "card", filter: "text",
      render: (c) => (
        <div className="min-w-[160px] max-w-[260px]">
          <strong className="font-semibold">{c.name}</strong>
          <small className="app-muted block text-xs">{c.code}</small>
        </div>
      ),
    },
    { label: "Cliente", sortKey: "customer", filter: "text", render: (c) => (c.customer ? c.customer.name : <Chip tone="info">General</Chip>) },
    { label: "Moneda", render: (c) => c.currency },
    { label: "Vigencia", sortKey: "from", filter: "date", render: (c) => <span className="whitespace-nowrap">{period(c)}</span> },
    { label: "Precios", num: true, sortKey: "lines", render: (c) => c.lines_count },
    { label: "Estado", sortKey: "status", filter: { top: "Estado" }, render: (c) => <Badge tone={TONES[c.status]}>{c.status_label}</Badge> },
  ];

  return (
    <Screen>
      <PageHead
        title="Tarifarios"
        actions={
          <Btn onClick={() => setCreating(true)} permission="rate_cards.create">
            <Plus size={16} />
            <span>Nuevo tarifario</span>
          </Btn>
        }
      />
      <Kpis>
        <Kpi label="Vigentes" value={kpis ? kpis.active : "—"} icon={<Tags size={22} />} tone="success" />
        <Kpi label="Clientes con tarifario" value={kpis ? kpis.customers : "—"} icon={<Users size={22} />} />
        <Kpi label="Borradores" value={kpis ? kpis.drafts : "—"} icon={<FileStack size={22} />} />
        <Kpi label="Vencen en 30 días" value={kpis ? kpis.expiring : "—"} icon={<CalendarClock size={22} />} tone={kpis?.expiring ? "warning" : "brand"} />
      </Kpis>
      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar tarifario o cliente" />
        <FilterSelect label="Estado" value={status} onChange={(v) => { setStatus(v); setPage(1); }} options={STATUS_FILTER} />
        <FilterSelect label="Alcance" value={scope} onChange={(v) => { setScope(v); setPage(1); }} options={SCOPE_FILTER} />
        <ColumnFilterBar filters={columnFilters} hasOtherFilters={Boolean(searchInput || status || scope)} onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setScope(""); setPage(1); }} />
      </Filters>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <SelectionBar permission="rate_cards.export" count={selectedRows.length} busy={exporting} onExport={(format) => runExport(format, selectedRows)} onClear={clear} />
          <DataTable
            tableId="rate-cards" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols} rows={data?.data ?? []} rowKey={cardKey} selection={selection}
            onRowClick={(c) => router.push(`/rate-cards/${c.id}`)}
            loading={loading && !data}
            empty={search || status || scope || columnFilters.param !== "[]" ? "No hay tarifarios con estos filtros." : "Aún no hay tarifarios: los precios salen del catálogo."}
          />
          {data && (
            <Pager
              loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="rate_cards.export" total={data.total} busy={exporting} onExport={(format) => runExport(format)} />}
            />
          )}
        </Card>
      )}
      {creating && <CardFormModal onClose={() => setCreating(false)} onSaved={(card) => router.push(`/rate-cards/${card.id}`)} toast={toast} />}
      {toasts}
    </Screen>
  );
}

// ====================================================================== Ficha

/** Ficha del tarifario: datos, precios por servicio, simulador, contratos que lo usan e historial. */
export function RateCardDetail() {
  const { id } = useParams<{ id: string }>();
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [card, setCard] = useState<Detail | null>(null);
  const [options, setOptions] = useState<Options | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState(false);
  const [lineForm, setLineForm] = useState<{ line?: Line } | null>(null);
  const [expiring, setExpiring] = useState(false);
  const [exporting, setExporting] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/rate-cards/${id}`)
      .then((next) => { if (!cancelled) { setCard(next); setError(""); } })
      .catch((err) => { if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "El tarifario no existe." : "No se pudo cargar el tarifario."); });
    return () => { cancelled = true; };
  }, [id, reload]);

  useEffect(() => {
    apiFetchLater<Options>("/v1/rate-cards/options").then(setOptions).catch(() => undefined);
  }, []);

  async function act(path: string, method: "POST" | "PUT" | "DELETE", body: unknown, done: string, go = false): Promise<boolean> {
    setBusy(true);
    try {
      const next = await apiFetch<Detail>(`/v1/rate-cards/${id}${path}`, { method, body: body ? JSON.stringify(body) : undefined });
      toast(done);
      if (go && next.id !== id) router.push(`/rate-cards/${next.id}`);
      else setCard(next);
      return true;
    } catch (err) {
      toast(firstError(err, "No se pudo completar la acción."), "danger");
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function exportLines(format: "xlsx" | "csv") {
    if (!card) return;
    setExporting(true);
    try {
      await recordExport("rate_cards", format, card.lines.length, false, `rate_card=${card.code}`);
      if (format === "xlsx") await exportXlsx(`tarifario-${card.code}`, `Tarifario ${card.code} · ${card.name}`, LINE_EXPORT, card.lines);
      else exportCsv(`tarifario-${card.code}`, LINE_EXPORT, card.lines);
      toast(`${card.lines.length} ${card.lines.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const back = (
    <Link href="/rate-cards" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Tarifarios
    </Link>
  );

  if (error) return <Screen>{back}<Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>{toasts}</Screen>;
  if (!card) return <Screen>{back}<Card><div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>{toasts}</Screen>;

  const draft = card.status === "DRAFT";
  const active = card.status === "ACTIVE";

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={card.name}
        sub={[card.code, card.customer ? card.customer.name : "General", card.currency, period(card)].filter(Boolean).join(" · ")}
        actions={
          <>
            {card.status !== "EXPIRED" && (
              <Btn variant="secondary" onClick={() => setEditing(true)} permission="rate_cards.create" disabled={busy}>
                <Pencil size={16} />
                <span>Editar</span>
              </Btn>
            )}
            {draft && (
              <Btn onClick={() => act("/activate", "POST", null, card.previous ? "Tarifario activado: la versión anterior vence" : "Tarifario activado")} permission="rate_cards.manage" disabled={busy || !card.lines.length} title={card.lines.length ? undefined : "Agrega al menos un precio"}>
                <Zap size={16} />
                <span>Activar</span>
              </Btn>
            )}
            {active && (
              <>
                <Btn variant="secondary" onClick={() => act("/version", "POST", null, "Versión nueva creada en borrador", true)} permission="rate_cards.manage" disabled={busy || Boolean(card.next && card.next.status === "DRAFT")}
                  title={card.next?.status === "DRAFT" ? `Ya está la versión ${card.next.code} en borrador` : "Copia los precios en un borrador para cambiarlos"}>
                  <Copy size={16} />
                  <span>Versión nueva</span>
                </Btn>
                <Btn variant="danger-ghost" onClick={() => setExpiring(true)} permission="rate_cards.manage" disabled={busy}>Dar de baja</Btn>
              </>
            )}
          </>
        }
      />

      {card.status === "EXPIRED" && card.expired_reason && <Notice tone="warn"><strong className="font-semibold">Vencido:</strong> {card.expired_reason}</Notice>}
      {card.next && card.next.status === "DRAFT" && (
        <Notice>La versión <Link href={`/rate-cards/${card.next.id}`} className="font-semibold underline">{card.next.code}</Link> está en borrador: al activarla, este tarifario vence.</Notice>
      )}

      <Card
        title="Precios por servicio"
        flush
        actions={draft ? (
          <Btn size="sm" variant="secondary" onClick={() => setLineForm({})} permission="rate_cards.create" disabled={busy}>
            <Plus size={14} />
            <span>Agregar precio</span>
          </Btn>
        ) : undefined}
      >
        {card.lines.length ? (
          <>
            <div className="proto-tbl-wrap overflow-x-auto sm:px-2.5 sm:pb-2.5">
              <table className="proto-tbl w-full border-collapse text-[13px]">
                <thead>
                  <tr>{["Servicio", "Catálogo (S/)", "Tarifario", "Diferencia", "Cantidad mínima", ...(draft ? ["Acciones"] : [])].map((h) => <th key={h} className={TH}>{h}</th>)}</tr>
                </thead>
                <tbody>
                  {card.lines.map((line) => {
                    const diff = diffPct(line.unit_price, line.catalog_price);
                    return (
                      <tr key={line.id}>
                        <td className={TD} data-label="Servicio">
                          <strong className="font-semibold">{line.service.name}</strong>
                          <small className="app-muted block text-xs">{[line.service.code, line.service.unit, line.notes].filter(Boolean).join(" · ")}</small>
                        </td>
                        <td className={TD} data-label="Catálogo (S/)">{line.catalog_price !== null ? money(line.catalog_price) : "—"}</td>
                        <td className={TD} data-label="Tarifario"><strong className="font-semibold">{money(line.unit_price, card.currency)}</strong></td>
                        <td className={TD} data-label="Diferencia">
                          {diff === null || card.currency !== "PEN" ? "—" : <span className={diff < 0 ? "text-[color:var(--p-success-text)]" : diff > 0 ? "text-[color:var(--p-warning-text)]" : undefined}>{diff > 0 ? "+" : ""}{diff} %</span>}
                        </td>
                        <td className={TD} data-label="Cantidad mínima">{line.min_quantity ?? "—"}</td>
                        {draft && (
                          <td className={TD} data-label="Acciones">
                            <div className="flex flex-wrap gap-1.5">
                              <Btn size="sm" variant="ghost" permission="rate_cards.create" disabled={busy} onClick={() => setLineForm({ line })}>Editar</Btn>
                              <Btn size="sm" variant="danger-ghost" permission="rate_cards.create" disabled={busy} onClick={() => act(`/lines/${line.id}`, "DELETE", null, "Precio quitado")} aria-label={`Quitar ${line.service.name}`}>
                                <Trash2 size={13} />
                              </Btn>
                            </div>
                          </td>
                        )}
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
              <ExportButtons permission="rate_cards.export" total={card.lines.length} busy={exporting} onExport={exportLines} />
              <span className="app-muted text-xs">{card.lines.length} {card.lines.length === 1 ? "precio" : "precios"}</span>
            </div>
          </>
        ) : (
          <p className="app-muted px-5 pb-5">Sin precios. Agrega los servicios con su precio para este tarifario.</p>
        )}
        {!draft && card.status !== "EXPIRED" && <p className="app-muted px-5 pb-4 text-xs">Los precios de un tarifario vigente no cambian: crea una versión nueva y actívala.</p>}
      </Card>

      <SortableBoard
        storageKey="erp.cards.rate-card"
        className="grid grid-cols-1 gap-x-4 lg:grid-cols-2"
        zones={[{ className: "min-w-0", cards: ["simulator", "data"] }, { className: "min-w-0", cards: ["contracts", "history"] }]}
        cards={[
          { id: "simulator", node: <Simulator options={options} defaultCustomer={card.customer?.id ?? ""} currency={card.currency} /> },
          {
            id: "data",
            node: (
              <Card title="Datos">
                <Kv rows={[
                  ["Alcance", card.customer ? `Cliente: ${card.customer.name}` : "General: todos los clientes sin tarifario propio"],
                  ["Moneda", card.currency === "USD" ? "Dólares" : "Soles"],
                  ["Vigencia", period(card)],
                  ["Estado", <Badge key="status" tone={TONES[card.status]}>{card.status_label}</Badge>],
                  card.activated_at ? ["Activado", `${card.activated_by ?? "—"} · ${dateTime(card.activated_at)}`] : null,
                  card.previous ? ["Versión anterior", <Link key="prev" href={`/rate-cards/${card.previous.id}`} className="text-[color:var(--p-brand-text)] hover:underline">{card.previous.code}</Link>] : null,
                  card.notes ? ["Notas", card.notes] : null,
                ]} />
              </Card>
            ),
          },
          {
            id: "contracts",
            node: (
              <Card title="Contratos con este tarifario">
                {card.contracts.length ? (
                  <ul className="grid gap-1.5">
                    {card.contracts.map((contract) => (
                      <li key={contract.id}><Link href={`/contracts/${contract.id}`} className="text-[color:var(--p-brand-text)] hover:underline">{contract.contract_number}</Link></li>
                    ))}
                  </ul>
                ) : <p className="app-muted">Ningún contrato lo usa. Se elige al editar un contrato en borrador.</p>}
              </Card>
            ),
          },
          {
            id: "history",
            node: (
              <Card title="Historial">
                <Timeline items={card.history.map((entry, index) => ({
                  key: `${entry.at}-${index}`, head: <span className="font-medium">{historyLabel(entry) === entry.action ? RATE_HISTORY[entry.action] ?? entry.action : historyLabel(entry)}</span>,
                  meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`, note: entry.metadata.note,
                }))} />
              </Card>
            ),
          },
        ]}
      />

      {editing && <CardFormModal card={card} onClose={() => setEditing(false)} onSaved={(next) => { setCard(next as Detail); setEditing(false); toast("Tarifario actualizado"); }} toast={toast} />}
      {lineForm && (
        <LineModal
          line={lineForm.line} options={options} currency={card.currency} taken={card.lines.map((l) => l.service.id)}
          onClose={() => setLineForm(null)}
          onSave={async (body) => { const ok = await act("/lines", "PUT", body, lineForm.line ? "Precio actualizado" : "Precio agregado"); if (ok) setLineForm(null); }}
          busy={busy}
        />
      )}
      {expiring && (
        <ReasonModal
          title="Dar de baja el tarifario" text={`${card.code} · ${card.name}`} label="Motivo" confirmLabel="Dar de baja" busy={busy}
          onClose={() => setExpiring(false)}
          onConfirm={async (reason) => { if (await act("/expire", "POST", { reason }, "Tarifario dado de baja")) setExpiring(false); }}
        />
      )}
      {toasts}
    </Screen>
  );
}

const RATE_HISTORY: Record<string, string> = {
  "rate_card.create": "Tarifario creado", "rate_card.update": "Datos editados", "rate_card.activate": "Activado", "rate_card.expire": "Dado de baja",
  "rate_card.version": "Versión nueva", "rate_card.line_add": "Precio agregado", "rate_card.line_update": "Precio cambiado", "rate_card.line_remove": "Precio quitado",
};

/** Simulador: qué precio corresponde a un servicio para un cliente (el mismo cálculo de la cotización). */
function Simulator({ options, defaultCustomer, currency }: { options: Options | null; defaultCustomer: string; currency: string }) {
  const [customer, setCustomer] = useState(defaultCustomer);
  const [service, setService] = useState("");
  const [money_, setMoney] = useState(currency);
  const [result, setResult] = useState<Resolved | null>(null);
  const [error, setError] = useState("");

  async function simulate() {
    if (!service) return setError("Elige el servicio.");
    setError("");
    try {
      const params = new URLSearchParams({ service_id: service, currency: money_ });
      if (customer) params.set("customer_id", customer);
      setResult(await apiFetch<Resolved>(`/v1/rate-cards/resolve?${params}`));
    } catch (err) {
      setError(firstError(err, "No se pudo calcular el precio."));
    }
  }

  return (
    <Card title="Simulador de precio">
      <div className="grid gap-2.5">
        <Field label="Cliente" hint="Vacío: un cliente sin tarifario propio.">
          <SearchSelect value={customer} onChange={setCustomer} options={[{ value: "", label: "Sin cliente" }, ...(options?.customers ?? []).map((c) => ({ value: c.id, label: c.name }))]}
            placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar cliente…" disabled={!options} />
        </Field>
        <Field label="Servicio" error={error}>
          <SearchSelect value={service} onChange={setService} options={(options?.services ?? []).map((s) => ({ value: s.id, label: s.name, hint: s.code }))}
            placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar servicio…" disabled={!options} />
        </Field>
        <div className="flex flex-wrap items-end gap-2">
          <Field label="Moneda">
            <PickSelect className={`${INPUT} w-36`} ariaLabel="Moneda" value={money_} onChange={setMoney} options={[["PEN", "Soles"], ["USD", "Dólares"]]} />
          </Field>
          <Btn variant="secondary" onClick={simulate}>
            <Search size={15} />
            <span>Calcular</span>
          </Btn>
        </div>
        {result && (
          <div className="rounded-xl border border-[color:var(--app-border)] p-3">
            <p className="text-[20px] font-semibold tabular-nums">{result.unit_price !== null ? money(result.unit_price, result.currency) : "Sin precio"}</p>
            <p className="text-[13px]">
              <Chip tone={result.source === "CATALOG" ? "neutral" : "accent"}>{result.source_label}</Chip>{" "}
              {result.rate_card_code ? `${result.rate_card_code} · ${result.rate_card_name}` : ""}
            </p>
            {result.original_currency && result.original_currency !== result.currency && result.original_price !== null && (
              <p className="app-muted text-xs">Convertido desde {money(result.original_price, result.original_currency)} al tipo de cambio de venta de hoy.</p>
            )}
            {result.min_quantity && <p className="app-muted text-xs">Cantidad mínima: {result.min_quantity}</p>}
          </div>
        )}
        <p className="app-muted text-xs">Orden: tarifario del contrato vigente del cliente, tarifario del cliente, tarifario general y, al final, el catálogo.</p>
      </div>
    </Card>
  );
}

function CardFormModal({ card, onClose, onSaved, toast }: { card?: Detail; onClose: () => void; onSaved: (card: Detail) => void; toast: (t: string, tone?: "success" | "danger" | "warning") => void }) {
  const [options, setOptions] = useState<Options | null>(null);
  const [name, setName] = useState(card?.name ?? "");
  const [customer, setCustomer] = useState(card?.customer?.id ?? "");
  const [currency, setCurrency] = useState(card?.currency ?? "PEN");
  const [from, setFrom] = useState(card?.valid_from ?? new Date().toLocaleDateString("en-CA", { timeZone: "America/Lima" }));
  const [to, setTo] = useState(card?.valid_to ?? "");
  const [notes, setNotes] = useState(card?.notes ?? "");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const locked = card?.status === "ACTIVE";

  useEffect(() => {
    apiFetch<Options>("/v1/rate-cards/options").then(setOptions).catch(() => setOptions({ customers: [], services: [] }));
  }, []);

  async function save() {
    const found: Record<string, string> = {};
    if (!name.trim()) found.name = "El nombre es obligatorio.";
    if (!from) found.valid_from = "Indica desde cuándo vale.";
    if (to && from && to < from) found.valid_to = "El fin no puede ser anterior al inicio.";
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    try {
      onSaved(await apiFetch<Detail>(card ? `/v1/rate-cards/${card.id}` : "/v1/rate-cards", {
        method: card ? "PUT" : "POST",
        body: JSON.stringify({ name: name.trim(), customer_id: customer || null, currency, valid_from: from, valid_to: to || null, notes: notes.trim() || null }),
      }));
    } catch (err) {
      const messages = err instanceof ApiError && err.errors ? Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])) : {};
      setErrors(messages);
      toast(firstError(err, "No se pudo guardar el tarifario."), "danger");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Modal title={card ? `Editar ${card.code}` : "Nuevo tarifario"} onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn onClick={save} disabled={saving} permission="rate_cards.create">{card ? "Guardar" : "Crear tarifario"}</Btn>
      </>
    }>
      <FormGrid>
        <Field label="Nombre" required span={3} error={errors.name}>
          <input className={INPUT} value={name} onChange={(e) => setName(e.target.value)} maxLength={150} autoFocus placeholder="Tarifario 2027" />
        </Field>
        <Field label="Cliente" span={2} hint={locked ? "No cambia en un tarifario vigente." : "Vacío: tarifario general, para los clientes sin uno propio."} error={errors.customer_id}>
          <SearchSelect value={customer} onChange={setCustomer} disabled={!options || locked}
            options={[{ value: "", label: "General (todos los clientes)" }, ...(options?.customers ?? []).map((c) => ({ value: c.id, label: c.name }))]}
            placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar cliente…" />
        </Field>
        <Field label="Moneda">
          <PickSelect className={INPUT} ariaLabel="Moneda" value={currency} onChange={setCurrency} disabled={locked} options={[["PEN", "Soles"], ["USD", "Dólares"]]} />
        </Field>
        <Field label="Desde" required error={errors.valid_from}>
          <input className={INPUT} type="date" value={from} disabled={locked} onChange={(e) => setFrom(e.target.value)} />
        </Field>
        <Field label="Hasta" span={2} hint="Vacío: sin fecha de fin." error={errors.valid_to}>
          <input className={INPUT} type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
        </Field>
        <Field label="Notas" span={3}>
          <textarea className={`${INPUT} min-h-[60px]`} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={5000} />
        </Field>
      </FormGrid>
    </Modal>
  );
}

function LineModal({
  line, options, currency, taken, onClose, onSave, busy,
}: {
  line?: Line; options: Options | null; currency: string; taken: string[]; onClose: () => void;
  onSave: (body: { service_id: string; unit_price: number; min_quantity: number | null; notes: string | null }) => void; busy: boolean;
}) {
  const [service, setService] = useState(line?.service.id ?? "");
  const [price, setPrice] = useState(line ? String(line.unit_price) : "");
  const [min, setMin] = useState(line?.min_quantity ? String(line.min_quantity) : "");
  const [notes, setNotes] = useState(line?.notes ?? "");
  const [error, setError] = useState("");
  const picked = options?.services.find((s) => s.id === service);

  return (
    <Modal title={line ? `Precio de ${line.service.name}` : "Agregar precio"} size="sm" onClose={onClose} footer={
      <>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn disabled={busy} permission="rate_cards.create" onClick={() => {
          if (!service) return setError("Elige el servicio.");
          if (!(Number(price) > 0)) return setError("El precio debe ser mayor que cero.");
          onSave({ service_id: service, unit_price: Number(price), min_quantity: min ? Number(min) : null, notes: notes.trim() || null });
        }}>Guardar</Btn>
      </>
    }>
      <div className="grid gap-3">
        <Field label="Servicio" required error={error}>
          {line ? <input className={INPUT} value={line.service.name} disabled /> : (
            <SearchSelect value={service} onChange={setService} disabled={!options}
              options={(options?.services ?? []).filter((s) => !taken.includes(s.id)).map((s) => ({ value: s.id, label: s.name, hint: s.catalog_price !== null ? `catálogo ${money(s.catalog_price)}` : s.code }))}
              placeholder={options ? "Seleccionar…" : "Cargando…"} searchPlaceholder="Buscar servicio…" />
          )}
        </Field>
        <Field label={`Precio (${currency === "USD" ? "US$" : "S/"}, sin IGV)`} required hint={(picked ?? line)?.catalog_price != null ? `Catálogo: ${money(((picked ?? line) as { catalog_price: number }).catalog_price)}` : undefined}>
          <input className={INPUT} type="number" min="0" step="0.01" inputMode="decimal" value={price} onChange={(e) => setPrice(e.target.value)} />
        </Field>
        <Field label="Cantidad mínima" hint="Opcional: la cotización la propone al agregar la línea.">
          <input className={INPUT} type="number" min="0" step="0.5" inputMode="decimal" value={min} onChange={(e) => setMin(e.target.value)} />
        </Field>
        <Field label="Nota">
          <input className={INPUT} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} />
        </Field>
      </div>
    </Modal>
  );
}
