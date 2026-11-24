"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, Boxes, Coins, PackageX, Plus, Upload } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { ITEM_FILTER_STATES, ITEM_KINDS, qty, unitCost } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  SelectionBar, applySort, useRowSelection, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { ImportModal } from "@/components/dashboard/ImportModal";
import { ItemFormModal, useInventoryOptions } from "@/components/dashboard/inventory/InventoryModals";
import type { Item, ItemList } from "@/types/inventory";

const itemKey = (item: Item) => item.id;

const EXPORT_COLUMNS: ExportColumn<Item>[] = [
  { label: "Código", value: (i) => i.code, width: 16, kind: "center" },
  { label: "Artículo", value: (i) => i.name, width: 34 },
  { label: "Tipo", value: (i) => i.kind_label, width: 14 },
  { label: "Unidad", value: (i) => i.unit, width: 10, kind: "center" },
  { label: "Stock", value: (i) => i.stock_qty, width: 12, kind: "number" },
  { label: "Mínimo", value: (i) => i.min_stock, width: 12, kind: "number" },
  { label: "A reponer", value: (i) => i.reorder_qty, width: 12, kind: "number" },
  { label: "Costo promedio", value: (i) => i.avg_cost ?? "", width: 14, kind: "money", currency: () => "PEN" },
  { label: "Valor", value: (i) => i.stock_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Costo de referencia", value: (i) => i.default_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Cuenta", value: (i) => i.account_label, width: 30 },
  { label: "Código de barras", value: (i) => i.barcode ?? "", width: 18, kind: "center" },
  { label: "Estado", value: (i) => (i.active ? (i.low_stock ? "Bajo mínimo" : "Activo") : "Inactivo"), width: 14, kind: "status", tone: (i) => (i.active ? (i.low_stock ? "warning" : "success") : "neutral") },
];

type TopFilters = { search: string; status: string; kind: string; warehouse: string };

function withTopFilters(params: URLSearchParams, top: TopFilters) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  if (top.kind) params.set("kind", top.kind);
  if (top.warehouse) params.set("warehouse_id", top.warehouse);
  return params;
}

/** Inventario → Artículos: indicadores, filtros, tabla con exportación al pie, alta e importación desde Excel. */
export default function ItemsList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const options = useInventoryOptions();
  const [exporting, setExporting] = useState(false);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [kind, setKind] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [reload, setReload] = useState(0);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const { selection, selectedRows, clear: clearSelection } = useRowSelection(itemKey);
  const [data, setData] = useState<ItemList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [modal, setModal] = useState<"create" | "import" | null>(null);
  const top = { search, status, kind, warehouse };

  // Desde «Requiere tu atención» llega con ?status=LOW.
  useEffect(() => {
    async function fromLink() {
      const wanted = new URLSearchParams(window.location.search).get("status");
      if (wanted && ITEM_FILTER_STATES.some(([key]) => key === wanted)) setStatus(wanted);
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
      const params = withTopFilters(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status, kind, warehouse });
      applySort(applyFilters(params, columnFilters.param), sort);
      try {
        const response = await apiFetch<ItemList>(`/v1/inventory/items?${params}`);
        if (!cancelled) { setData(response); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los artículos.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, kind, warehouse, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv", picked?: Item[]) {
    setExporting(true);
    try {
      const rows = picked ?? (await fetchAllPages<Item>("/v1/inventory/items", applySort(columnFilters.apply(withTopFilters(new URLSearchParams(), top)), sort)));
      await recordExport("inventory", format, rows.length, Boolean(picked), "items");
      if (format === "xlsx") await exportXlsx("articulos", "Artículos", EXPORT_COLUMNS, rows);
      else exportCsv("articulos", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const filtered = Boolean(search || status || kind || warehouse || columnFilters.param !== "[]");

  const cols: Column<Item>[] = [
    {
      label: "Artículo", sortKey: "code", filter: "text",
      render: (i) => (
        <div className="min-w-[180px] max-w-[300px]">
          <strong className="font-semibold">{i.code}</strong>
          <small className="block text-xs">{i.name}</small>
          {i.barcode && <small className="app-muted block text-xs">{i.barcode}</small>}
        </div>
      ),
    },
    { label: "Tipo", sortKey: "kind", render: (i) => <span className="whitespace-nowrap">{i.kind_label}</span> },
    { label: "Unidad", sortKey: "unit", render: (i) => <span title={i.unit_label}>{i.unit}</span> },
    {
      label: "Stock", num: true, sortKey: "stock", filter: "number",
      render: (i) => (
        <div className="whitespace-nowrap tabular-nums">
          <strong className={`font-semibold ${i.low_stock ? "text-[color:var(--p-warning-text)]" : ""}`}>{qty(i.stock_qty)}</strong>
          {i.low_stock && <small className="block text-xs text-[color:var(--p-warning-text)]">bajo mínimo</small>}
        </div>
      ),
    },
    { label: "Mínimo", num: true, sortKey: "min", filter: "number", render: (i) => (i.min_stock ? qty(i.min_stock) : <span className="app-muted">—</span>) },
    { label: "Costo promedio", num: true, sortKey: "cost", render: (i) => (i.avg_cost !== null ? unitCost(i.avg_cost) : <span className="app-muted" title="Costo de referencia">{unitCost(i.default_cost)}</span>) },
    { label: "Valor", num: true, sortKey: "value", render: (i) => <strong className="font-semibold tabular-nums">{money(i.stock_value)}</strong> },
    {
      label: "Estado", sortKey: "status", filter: { top: "Estado" },
      render: (i) => (i.active ? (i.low_stock ? <Badge tone="warning">Reponer</Badge> : <Badge tone="success">Activo</Badge>) : <Badge tone="muted">Inactivo</Badge>),
    },
  ];

  return (
    <Screen>
      <PageHead
        title="Artículos"
        actions={
          <>
            <Btn variant="secondary" onClick={() => setModal("import")} permission="inventory.manage"><Upload size={16} /><span>Importar</span></Btn>
            <Btn onClick={() => setModal("create")} permission="inventory.manage"><Plus size={16} /><span>Nuevo artículo</span></Btn>
          </>
        }
      />

      <Kpis>
        <Kpi label="Artículos activos" value={kpis ? kpis.active : "—"} icon={<Boxes size={22} />} tone="brand" />
        <Kpi label="Valor del inventario" value={kpis ? <span className="whitespace-nowrap">{money(kpis.value)}</span> : "—"} sub="Al costo promedio, en tus almacenes" icon={<Coins size={22} />} tone="brand" />
        <Kpi label="Bajo mínimo" value={kpis ? kpis.low : "—"} sub={kpis?.low ? "Piden reposición" : undefined} icon={<AlertTriangle size={22} />} tone={kpis?.low ? "warning" : "brand"} />
        <Kpi label="Sin stock" value={kpis ? kpis.out : "—"} icon={<PackageX size={22} />} tone={kpis?.out ? "danger" : "brand"} />
      </Kpis>

      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar código, nombre o código de barras" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={ITEM_FILTER_STATES} />
        <FilterSelect label="Tipo" value={kind} onChange={(value) => { setKind(value); setPage(1); }} options={ITEM_KINDS} />
        <FilterSelect label="Con stock en" value={warehouse} onChange={(value) => { setWarehouse(value); setPage(1); }}
          options={(options?.warehouses ?? []).map((w): [string, string] => [w.id, `${w.code} · ${w.name}`])} />
        <ColumnFilterBar
          filters={columnFilters}
          hasOtherFilters={Boolean(searchInput || status || kind || warehouse)}
          onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setKind(""); setWarehouse(""); setPage(1); }}
        />
        <ScopeNote resource="inventory" />
      </Filters>

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <SelectionBar permission="inventory.export" count={selectedRows.length} busy={exporting} onExport={(format) => runExport(format, selectedRows)} onClear={clearSelection} />
          <DataTable
            tableId="inventory-items" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols}
            rows={data?.data ?? []}
            rowKey={itemKey}
            selection={selection}
            onRowClick={(i) => router.push(`/inventory/items/${i.id}`)}
            loading={loading && !data}
            empty={filtered ? "No hay registros con estos filtros." : "Aún no hay artículos."}
          />
          {data && (
            <Pager
              loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={(format) => runExport(format)} />}
            />
          )}
        </Card>
      )}

      {modal === "create" && (
        <ItemFormModal
          toast={toast}
          onClose={() => setModal(null)}
          onSaved={(item) => { setModal(null); toast(`Artículo ${item.code} registrado`); router.push(`/inventory/items/${item.id}`); }}
        />
      )}
      {modal === "import" && (
        <ImportModal
          title="Importar artículos"
          endpoint="/v1/inventory/items"
          templateName="plantilla_importacion_articulos.xlsx"
          hint="Una fila por artículo, en soles y sin IGV. Con almacén y stock inicial, entra también su saldo inicial. Un código que ya existe se omite."
          onClose={() => setModal(null)}
          onImported={() => setReload((n) => n + 1)}
        />
      )}
      {toasts}
    </Screen>
  );
}

