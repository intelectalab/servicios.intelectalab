"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { ArrowRight, Coins, FilePen, PackageCheck, Plus, Truck } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { excelTone, money, shortDate, stateOf } from "@/lib/commercial";
import { TRANSFER_STATES } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  applySort, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { TransferFormModal } from "@/components/dashboard/inventory/InventoryModals";
import type { Transfer, TransferList } from "@/types/inventory";

const EXPORT_COLUMNS: ExportColumn<Transfer>[] = [
  { label: "Traslado", value: (t) => t.number, width: 16, kind: "center" },
  { label: "Desde", value: (t) => t.from.label, width: 28 },
  { label: "Hacia", value: (t) => t.to.label, width: 28 },
  { label: "Artículos", value: (t) => t.lines_count, width: 10, kind: "number" },
  { label: "Valor despachado", value: (t) => t.shipped_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Creado", value: (t) => shortDate(t.created_at), width: 14, kind: "center" },
  { label: "Despachado", value: (t) => (t.shipped_at ? shortDate(t.shipped_at) : ""), width: 14, kind: "center" },
  { label: "Recibido", value: (t) => (t.received_at ? shortDate(t.received_at) : ""), width: 14, kind: "center" },
  { label: "Diferencia", value: (t) => t.difference_reason ?? "", width: 28 },
  { label: "Estado", value: (t) => stateOf(TRANSFER_STATES, t.status)[0], width: 14, kind: "status", tone: (t) => excelTone(stateOf(TRANSFER_STATES, t.status)[1]) },
];

const FILTER_STATES: [string, string][] = TRANSFER_STATES.map(([key, label]) => [key, label]);

function withTop(params: URLSearchParams, top: { search: string; status: string }) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  return params;
}

/** Inventario → Traslados entre almacenes. */
export default function TransfersList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const [data, setData] = useState<TransferList | null>(null);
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
      apiFetch<TransferList>(`/v1/inventory/transfers?${params}`)
        .then((next) => { if (!cancelled) { setData(next); setError(""); } })
        .catch(() => { if (!cancelled) setError("No se pudieron cargar los traslados."); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<Transfer>("/v1/inventory/transfers", applySort(columnFilters.apply(withTop(new URLSearchParams(), { search, status })), sort));
      await recordExport("inventory", format, rows.length, false, "transfers");
      if (format === "xlsx") await exportXlsx("traslados", "Traslados entre almacenes", EXPORT_COLUMNS, rows);
      else exportCsv("traslados", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const cols: Column<Transfer>[] = [
    { label: "Traslado", sortKey: "number", filter: "text", render: (t) => <div className="whitespace-nowrap"><strong className="font-semibold">{t.number}</strong><small className="app-muted block text-xs">{t.created_by ?? ""}</small></div> },
    {
      label: "Ruta", sortKey: "from", filter: "text",
      render: (t) => <div className="min-w-[200px] max-w-[360px]">{t.from.label} <ArrowRight size={13} className="app-muted inline" /> {t.to.label}</div>,
    },
    { label: "Artículos", num: true, render: (t) => t.lines_count },
    { label: "Valor", num: true, sortKey: "value", render: (t) => (t.shipped_value ? <span className="tabular-nums">{money(t.shipped_value)}</span> : <span className="app-muted">—</span>) },
    { label: "Fecha", sortKey: "created", filter: "date", render: (t) => <span className="whitespace-nowrap">{shortDate(t.received_at ?? t.shipped_at ?? t.created_at)}</span> },
    {
      label: "Estado", sortKey: "status", filter: { top: "Estado" },
      render: (t) => {
        const [label, tone] = stateOf(TRANSFER_STATES, t.status);
        return <div className="flex flex-col items-start gap-1"><Badge tone={tone}>{label}</Badge>{t.difference_reason && <small className="text-xs text-[color:var(--p-warning-text)]">con diferencia</small>}</div>;
      },
    },
  ];

  return (
    <Screen>
      <PageHead title="Traslados entre almacenes" actions={<Btn onClick={() => setCreating(true)} permission="inventory.create"><Plus size={16} /><span>Nuevo traslado</span></Btn>} />
      <Kpis>
        <Kpi label="En borrador" value={kpis ? kpis.draft : "—"} icon={<FilePen size={22} />} tone="brand" />
        <Kpi label="En tránsito" value={kpis ? kpis.in_transit : "—"} icon={<Truck size={22} />} tone="brand" />
        <Kpi label="Por recibir en tus almacenes" value={kpis ? kpis.to_receive : "—"} icon={<PackageCheck size={22} />} tone={kpis?.to_receive ? "warning" : "brand"} />
        <Kpi label="Valor en tránsito" value={kpis ? <span className="whitespace-nowrap">{money(kpis.in_transit_value)}</span> : "—"} icon={<Coins size={22} />} tone="brand" />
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
            tableId="inventory-transfers" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols} rows={data?.data ?? []} rowKey={(t) => t.id} onRowClick={(t) => router.push(`/inventory/transfers/${t.id}`)} loading={loading && !data}
            empty={search || status ? "No hay registros con estos filtros." : "Aún no hay traslados."}
          />
          {data && (
            <Pager loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={runExport} />} />
          )}
        </Card>
      )}
      {creating && (
        <TransferFormModal toast={toast} onClose={() => setCreating(false)} onSaved={(t) => { setCreating(false); toast(`Traslado ${t.number} creado en borrador`); router.push(`/inventory/transfers/${t.id}`); }} />
      )}
      {toasts}
    </Screen>
  );
}
