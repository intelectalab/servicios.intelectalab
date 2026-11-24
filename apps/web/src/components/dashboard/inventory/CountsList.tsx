"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { ClipboardCheck, ClipboardList, Coins, Plus, Stamp } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { excelTone, money, shortDate, stateOf } from "@/lib/commercial";
import { COUNT_STATES } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  applySort, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { CountCreateModal } from "@/components/dashboard/inventory/InventoryModals";
import type { Count, CountList } from "@/types/inventory";

const EXPORT_COLUMNS: ExportColumn<Count>[] = [
  { label: "Toma", value: (c) => c.number, width: 16, kind: "center" },
  { label: "Almacén", value: (c) => c.warehouse.label, width: 28 },
  { label: "Artículos", value: (c) => c.lines_count, width: 10, kind: "number" },
  { label: "Contados", value: (c) => c.counted_count, width: 10, kind: "number" },
  { label: "Con diferencia", value: (c) => c.diff_count, width: 12, kind: "number" },
  { label: "Diferencia valorizada", value: (c) => c.diff_value, width: 16, kind: "money", currency: () => "PEN" },
  { label: "Creó", value: (c) => c.created_by ?? "", width: 20 },
  { label: "Aprobó", value: (c) => c.approved_by ?? "", width: 20 },
  { label: "Creada", value: (c) => shortDate(c.created_at), width: 14, kind: "center" },
  { label: "Estado", value: (c) => stateOf(COUNT_STATES, c.status)[0], width: 14, kind: "status", tone: (c) => excelTone(stateOf(COUNT_STATES, c.status)[1]) },
];

const FILTER_STATES: [string, string][] = COUNT_STATES.map(([key, label]) => [key, label]);

function withTop(params: URLSearchParams, top: { search: string; status: string }) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  return params;
}

/** Inventario → Tomas de inventario. */
export default function CountsList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const [data, setData] = useState<CountList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [exporting, setExporting] = useState(false);
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    async function fromLink() {
      const wanted = new URLSearchParams(window.location.search).get("status");
      if (wanted && FILTER_STATES.some(([key]) => key === wanted)) setStatus(wanted);
    }
    fromLink();
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => { setSearch(searchInput.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const params = withTop(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status });
      applySort(applyFilters(params, columnFilters.param), sort);
      apiFetch<CountList>(`/v1/inventory/counts?${params}`)
        .then((next) => { if (!cancelled) { setData(next); setError(""); } })
        .catch(() => { if (!cancelled) setError("No se pudieron cargar las tomas de inventario."); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<Count>("/v1/inventory/counts", applySort(columnFilters.apply(withTop(new URLSearchParams(), { search, status })), sort));
      await recordExport("inventory", format, rows.length, false, "counts");
      if (format === "xlsx") await exportXlsx("tomas-de-inventario", "Tomas de inventario", EXPORT_COLUMNS, rows);
      else exportCsv("tomas-de-inventario", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const cols: Column<Count>[] = [
    { label: "Toma", sortKey: "number", filter: "text", render: (c) => <div className="whitespace-nowrap"><strong className="font-semibold">{c.number}</strong><small className="app-muted block text-xs">{c.created_by ?? ""}</small></div> },
    { label: "Almacén", sortKey: "warehouse", filter: "text", render: (c) => <span className="min-w-[160px]">{c.warehouse.label}</span> },
    { label: "Avance", num: true, render: (c) => (c.lines_count ? <span className="tabular-nums">{c.counted_count} de {c.lines_count}</span> : <span className="app-muted">—</span>) },
    {
      label: "Diferencias", num: true,
      render: (c) => (c.diff_count ? (
        <div className="whitespace-nowrap tabular-nums">
          {c.diff_count}
          <small className={`block text-xs ${c.diff_value < 0 ? "text-[color:var(--p-danger-text)]" : "text-[color:var(--p-success)]"}`}>{money(c.diff_value)}</small>
        </div>
      ) : <span className="app-muted">—</span>),
    },
    { label: "Fecha", sortKey: "created", filter: "date", render: (c) => <span className="whitespace-nowrap">{shortDate(c.approved_at ?? c.created_at)}</span> },
    { label: "Estado", sortKey: "status", filter: { top: "Estado" }, render: (c) => { const [label, tone] = stateOf(COUNT_STATES, c.status); return <Badge tone={tone}>{label}</Badge>; } },
  ];

  return (
    <Screen>
      <PageHead title="Tomas de inventario" actions={<Btn onClick={() => setCreating(true)} permission="inventory.create"><Plus size={16} /><span>Nueva toma</span></Btn>} />
      <Kpis>
        <Kpi label="Abiertas" value={kpis ? kpis.open : "—"} sub="En borrador o en conteo" icon={<ClipboardList size={22} />} tone="brand" />
        <Kpi label="Por aprobar" value={kpis ? kpis.to_approve : "—"} icon={<Stamp size={22} />} tone={kpis?.to_approve ? "warning" : "brand"} />
        <Kpi label="Aprobadas este año" value={kpis ? kpis.approved_year : "—"} icon={<ClipboardCheck size={22} />} tone="brand" />
        <Kpi label="Ajustado este año" value={kpis ? <span className="whitespace-nowrap">{money(kpis.adjusted_year)}</span> : "—"} sub="Sobrantes menos faltantes" icon={<Coins size={22} />} tone={kpis && kpis.adjusted_year < 0 ? "danger" : "brand"} />
      </Kpis>
      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar número, almacén o nota" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={FILTER_STATES} />
        <ColumnFilterBar filters={columnFilters} hasOtherFilters={Boolean(searchInput || status)} onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setPage(1); }} />
        <ScopeNote resource="inventory" />
      </Filters>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <DataTable
            tableId="inventory-counts" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols} rows={data?.data ?? []} rowKey={(c) => c.id} onRowClick={(c) => router.push(`/inventory/counts/${c.id}`)} loading={loading && !data}
            empty={search || status ? "No hay registros con estos filtros." : "Aún no hay tomas de inventario."}
          />
          {data && (
            <Pager loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={runExport} />} />
          )}
        </Card>
      )}
      {creating && <CountCreateModal toast={toast} onClose={() => setCreating(false)} onSaved={(id) => { setCreating(false); router.push(`/inventory/counts/${id}`); }} />}
      {toasts}
    </Screen>
  );
}
