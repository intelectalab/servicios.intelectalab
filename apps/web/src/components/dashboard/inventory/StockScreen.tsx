"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, Coins, Layers, SlidersHorizontal, TrendingDown } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { limaToday, periodLabel } from "@/lib/assets";
import { ITEM_KINDS, MOVEMENT_TYPES, STOCK_FILTER_STATES, qty, unitCost } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, INPUT, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  Tabs, applySort, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { MovementModal, useInventoryOptions } from "@/components/dashboard/inventory/InventoryModals";
import { KardexTable } from "@/components/dashboard/inventory/KardexTable";
import type { StockList, StockRow, Valuation } from "@/types/inventory";

const STOCK_EXPORT: ExportColumn<StockRow>[] = [
  { label: "Código", value: (s) => s.item.code, width: 14, kind: "center" },
  { label: "Artículo", value: (s) => s.item.name, width: 32 },
  { label: "Tipo", value: (s) => s.item.kind_label, width: 14 },
  { label: "Almacén", value: (s) => `${s.warehouse.code} · ${s.warehouse.name}`, width: 26 },
  { label: "Unidad", value: (s) => s.item.unit, width: 10, kind: "center" },
  { label: "Stock", value: (s) => s.quantity, width: 12, kind: "number" },
  { label: "Mínimo", value: (s) => s.min_stock, width: 12, kind: "number" },
  { label: "Costo promedio", value: (s) => s.avg_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Valor", value: (s) => s.value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Estado", value: (s) => (s.low ? "Bajo mínimo" : s.quantity > 0 ? "Con stock" : "Agotado"), width: 14, kind: "status", tone: (s) => (s.low ? "warning" : s.quantity > 0 ? "success" : "neutral") },
];

type Top = { search: string; status: string; kind: string; warehouse: string };

function withTop(params: URLSearchParams, top: Top) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  if (top.kind) params.set("kind", top.kind);
  if (top.warehouse) params.set("warehouse_id", top.warehouse);
  return params;
}

/** Inventario → Stock y kárdex: saldo por artículo y almacén, kárdex valorizado y valorización a una fecha. */
export default function StockScreen() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const options = useInventoryOptions();
  const [tab, setTab] = useState("stock");
  const [modal, setModal] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    async function fromLink() {
      const params = new URLSearchParams(window.location.search);
      const wanted = params.get("tab");
      if (wanted === "kardex" || wanted === "valuation") setTab(wanted);
    }
    fromLink();
  }, []);

  return (
    <Screen>
      <PageHead
        title="Stock y kárdex"
        actions={<Btn onClick={() => setModal(true)} permission="inventory.create"><SlidersHorizontal size={16} /><span>Ajuste o saldo inicial</span></Btn>}
      />
      <Tabs tabs={[["stock", "Stock", null], ["kardex", "Kárdex", null], ["valuation", "Valorización", null]]} value={tab} onChange={setTab} />
      {tab === "stock" && <StockTab options={options} reload={reload} toast={toast} onItem={(id) => router.push(`/inventory/items/${id}`)} />}
      {tab === "kardex" && <KardexTab options={options} reload={reload} toast={toast} />}
      {tab === "valuation" && <ValuationTab toast={toast} />}
      {modal && (
        <MovementModal
          toast={toast}
          onClose={() => setModal(false)}
          onDone={(m) => { setModal(false); toast(`${m.type_label} registrado`, "success", `${m.number} · ${m.item.code} · saldo ${qty(m.balance_after)} ${m.item.unit}`); setReload((n) => n + 1); }}
        />
      )}
      {toasts}
    </Screen>
  );
}

type Opts = ReturnType<typeof useInventoryOptions>;
type ToastFn = ReturnType<typeof useToasts>["toast"];

function StockTab({ options, reload, toast, onItem }: { options: Opts; reload: number; toast: ToastFn; onItem: (id: string) => void }) {
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [kind, setKind] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const [data, setData] = useState<StockList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [again, setAgain] = useState(0);
  const [exporting, setExporting] = useState(false);
  const top = { search, status, kind, warehouse };

  useEffect(() => {
    async function fromLink() {
      const params = new URLSearchParams(window.location.search);
      const wanted = params.get("status");
      if (wanted && STOCK_FILTER_STATES.some(([key]) => key === wanted)) setStatus(wanted);
      // Desde Almacenes llega con ?warehouse=<id>.
      const fromWarehouse = params.get("warehouse");
      if (fromWarehouse) setWarehouse(fromWarehouse);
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
      const params = withTop(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status, kind, warehouse });
      applySort(applyFilters(params, columnFilters.param), sort);
      apiFetch<StockList>(`/v1/inventory/stock?${params}`)
        .then((next) => { if (!cancelled) { setData(next); setError(""); } })
        .catch(() => { if (!cancelled) setError("No se pudo cargar el stock."); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, kind, warehouse, columnFilters.param, sort, reload, again]);

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<StockRow>("/v1/inventory/stock", applySort(columnFilters.apply(withTop(new URLSearchParams(), top)), sort));
      await recordExport("inventory", format, rows.length, false, "stock");
      if (format === "xlsx") await exportXlsx("stock", "Stock por almacén", STOCK_EXPORT, rows);
      else exportCsv("stock", STOCK_EXPORT, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el stock.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const cols: Column<StockRow>[] = [
    {
      label: "Artículo", sortKey: "item", filter: "text",
      render: (s) => (
        <div className="min-w-[180px] max-w-[300px]">
          <strong className="font-semibold">{s.item.code}</strong>
          <small className="block text-xs">{s.item.name}</small>
          <small className="app-muted block text-xs">{s.item.kind_label}</small>
        </div>
      ),
    },
    {
      label: "Almacén", sortKey: "warehouse", filter: "text",
      render: (s) => (
        <div className="min-w-[140px]">
          {s.warehouse.code} · {s.warehouse.name}
          <small className="app-muted block text-xs">{s.warehouse.kind_label}{s.warehouse.custodian ? ` · ${s.warehouse.custodian}` : ""}</small>
        </div>
      ),
    },
    {
      label: "Stock", num: true, sortKey: "quantity", filter: "number",
      render: (s) => <strong className={`whitespace-nowrap font-semibold tabular-nums ${s.low ? "text-[color:var(--p-warning-text)]" : ""}`}>{qty(s.quantity)} {s.item.unit}</strong>,
    },
    { label: "Mínimo", num: true, sortKey: "min", render: (s) => (s.min_stock && s.warehouse.kind !== "MOBILE" ? qty(s.min_stock) : <span className="app-muted">—</span>) },
    { label: "Costo promedio", num: true, sortKey: "avg_cost", filter: "number", render: (s) => unitCost(s.avg_cost) },
    { label: "Valor", num: true, sortKey: "value", filter: "number", render: (s) => <span className="tabular-nums">{money(s.value)}</span> },
    { label: "Estado", render: (s) => (s.low ? <Badge tone="warning">Reponer</Badge> : s.quantity > 0 ? <Badge tone="success">Con stock</Badge> : <Badge tone="muted">Agotado</Badge>) },
  ];

  return (
    <>
      <Kpis>
        <Kpi label="Valor del inventario" value={kpis ? <span className="whitespace-nowrap">{money(kpis.value)}</span> : "—"} icon={<Coins size={22} />} tone="brand" />
        <Kpi label="Artículos con stock" value={kpis ? kpis.lines : "—"} sub="Por artículo y almacén" icon={<Layers size={22} />} tone="brand" />
        <Kpi label="Bajo mínimo" value={kpis ? kpis.low : "—"} icon={<AlertTriangle size={22} />} tone={kpis?.low ? "warning" : "brand"} />
        <Kpi label={kpis ? `Consumido en ${periodLabel(kpis.month)}` : "Consumido en el mes"} value={kpis ? <span className="whitespace-nowrap">{money(kpis.consumed_month)}</span> : "—"} sub="En OT y proyectos, neto de devoluciones" icon={<TrendingDown size={22} />} tone="brand" />
      </Kpis>
      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar artículo, código de barras o almacén" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={STOCK_FILTER_STATES} />
        <FilterSelect label="Almacén" value={warehouse} onChange={(value) => { setWarehouse(value); setPage(1); }}
          options={(options?.warehouses ?? []).map((w): [string, string] => [w.id, `${w.code} · ${w.name}`])} />
        <FilterSelect label="Tipo" value={kind} onChange={(value) => { setKind(value); setPage(1); }} options={ITEM_KINDS} />
        <ColumnFilterBar filters={columnFilters} hasOtherFilters={Boolean(searchInput || status || kind || warehouse)}
          onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setKind(""); setWarehouse(""); setPage(1); }} />
        <ScopeNote resource="inventory" />
      </Filters>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setAgain((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <DataTable
            tableId="inventory-stock" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols} rows={data?.data ?? []} rowKey={(s) => s.id} onRowClick={(s) => onItem(s.item.id)} loading={loading && !data}
            empty={status || search || kind || warehouse ? "No hay registros con estos filtros." : "Aún no hay stock. Registra un saldo inicial o recibe una orden de compra."}
          />
          {data && (
            <Pager loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={runExport} />} />
          )}
        </Card>
      )}
    </>
  );
}

function KardexTab({ options, reload, toast }: { options: Opts; reload: number; toast: ToastFn }) {
  const [item, setItem] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [type, setType] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");

  useEffect(() => {
    const timer = window.setTimeout(() => setSearch(searchInput.trim()), 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const params = new URLSearchParams();
  if (item) params.set("item_id", item);
  if (warehouse) params.set("warehouse_id", warehouse);
  if (type) params.set("type", type);
  if (from) params.set("from", from);
  if (to) params.set("to", to);
  if (search) params.set("search", search);

  return (
    <>
      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar movimiento, artículo, orden o motivo" />
        <FilterSelect label="Artículo" value={item} onChange={setItem} options={(options?.items ?? []).map((i): [string, string] => [i.id, `${i.code} · ${i.name}`])} />
        <FilterSelect label="Almacén" value={warehouse} onChange={setWarehouse} options={(options?.warehouses ?? []).map((w): [string, string] => [w.id, `${w.code} · ${w.name}`])} />
        <FilterSelect label="Tipo" value={type} onChange={setType} options={MOVEMENT_TYPES} />
        <label className="relative flex items-center gap-1.5 text-[12.5px]">
          <span className="app-muted">Desde</span>
          <input type="date" className={`${INPUT} h-10 w-[150px]`} value={from} onChange={(e) => setFrom(e.target.value)} max={limaToday()} aria-label="Desde" />
        </label>
        <label className="relative flex items-center gap-1.5 text-[12.5px]">
          <span className="app-muted">Hasta</span>
          <input type="date" className={`${INPUT} h-10 w-[150px]`} value={to} onChange={(e) => setTo(e.target.value)} max={limaToday()} aria-label="Hasta" />
        </label>
        <ScopeNote resource="inventory" />
      </Filters>
      <KardexTable query={params.toString()} toast={toast} reload={reload} />
    </>
  );
}

const VALUATION_EXPORT: ExportColumn<Valuation["lines"][number]>[] = [
  { label: "Almacén", value: (l) => `${l.warehouse.code} · ${l.warehouse.name}`, width: 26 },
  { label: "Código", value: (l) => l.item.code, width: 14, kind: "center" },
  { label: "Artículo", value: (l) => l.item.name, width: 32 },
  { label: "Tipo", value: (l) => l.item.kind_label, width: 14 },
  { label: "Cantidad", value: (l) => l.quantity, width: 12, kind: "number" },
  { label: "Unidad", value: (l) => l.item.unit, width: 10, kind: "center" },
  { label: "Costo promedio", value: (l) => l.avg_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Valor", value: (l) => l.value, width: 14, kind: "money", currency: () => "PEN" },
];

function ValuationTab({ toast }: { toast: ToastFn }) {
  const [date, setDate] = useState(limaToday());
  const [data, setData] = useState<Valuation | null>(null);
  const [error, setError] = useState("");
  const [exporting, setExporting] = useState(false);
  const [again, setAgain] = useState(0);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Valuation>(`/v1/inventory/valuation?date=${date}`)
      .then((next) => { if (!cancelled) { setData(next); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo calcular la valorización."); });
    return () => { cancelled = true; };
  }, [date, again]);

  async function runExport(format: "xlsx" | "csv") {
    if (!data) return;
    setExporting(true);
    try {
      await recordExport("inventory", format, data.lines.length, false, `valuation=${date}`);
      if (format === "xlsx") await exportXlsx(`valorizacion-${date}`, `Valorización del inventario al ${date}`, VALUATION_EXPORT, data.lines);
      else exportCsv(`valorizacion-${date}`, VALUATION_EXPORT, data.lines);
      toast(`${data.lines.length} ${data.lines.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la valorización.", "danger");
    } finally {
      setExporting(false);
    }
  }

  return (
    <>
      <Filters>
        <label className="relative flex items-center gap-1.5 text-[12.5px]">
          <span className="app-muted">Al</span>
          <input type="date" className={`${INPUT} h-10 w-[160px]`} value={date} max={limaToday()} onChange={(e) => setDate(e.target.value || limaToday())} aria-label="Fecha de la valorización" />
        </label>
        <span className="text-[13px]">Total: <strong className="font-semibold tabular-nums">{data ? money(data.total) : "—"}</strong></span>
      </Filters>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setAgain((n) => n + 1)} /></Card>
      ) : (
        <>
          <div className="grid gap-x-4 lg:grid-cols-2">
            <Card title="Por almacén" flush>
              <DataTable
                cols={[
                  { label: "Almacén", render: (r: Valuation["by_warehouse"][number]) => <span>{r.warehouse.code} · {r.warehouse.name} <small className="app-muted">({r.warehouse.kind_label})</small></span> },
                  { label: "Artículos", num: true, render: (r) => r.items },
                  { label: "Valor", num: true, render: (r) => <strong className="font-semibold tabular-nums">{money(r.value)}</strong> },
                ]}
                rows={data?.by_warehouse ?? []} rowKey={(r) => r.warehouse.id} loading={!data} empty="Sin stock a esa fecha."
              />
            </Card>
            <Card title="Por tipo de artículo" flush>
              <DataTable
                cols={[
                  { label: "Tipo", render: (r: Valuation["by_kind"][number]) => r.label },
                  { label: "Artículos", num: true, render: (r) => r.items },
                  { label: "Valor", num: true, render: (r) => <strong className="font-semibold tabular-nums">{money(r.value)}</strong> },
                ]}
                rows={data?.by_kind ?? []} rowKey={(r) => r.kind} loading={!data} empty="Sin stock a esa fecha."
              />
            </Card>
          </div>
          <Card title="Detalle" flush>
            <DataTable
              cols={[
                { label: "Artículo", render: (l: Valuation["lines"][number]) => <span><strong className="font-semibold">{l.item.code}</strong> {l.item.name}</span> },
                { label: "Almacén", render: (l) => l.warehouse.code },
                { label: "Cantidad", num: true, render: (l) => `${qty(l.quantity)} ${l.item.unit}` },
                { label: "Costo promedio", num: true, render: (l) => unitCost(l.avg_cost) },
                { label: "Valor", num: true, render: (l) => <span className="tabular-nums">{money(l.value)}</span> },
              ]}
              rows={data?.lines ?? []} rowKey={(l) => `${l.item.id}-${l.warehouse.id}`} loading={!data} empty="Sin stock a esa fecha."
            />
            {data && data.lines.length > 0 && (
              <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                <ExportButtons permission="inventory.export" total={data.lines.length} busy={exporting} onExport={runExport} />
                <span className="app-muted text-xs">{data.lines.length} {data.lines.length === 1 ? "registro" : "registros"}</span>
              </div>
            )}
          </Card>
        </>
      )}
    </>
  );
}
