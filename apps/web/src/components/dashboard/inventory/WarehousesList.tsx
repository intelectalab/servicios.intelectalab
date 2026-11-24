"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Coins, Pencil, Plus, Truck, Warehouse as WarehouseIcon } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { WAREHOUSE_KINDS } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  applySort, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { WarehouseFormModal } from "@/components/dashboard/inventory/InventoryModals";
import type { Warehouse, WarehouseList } from "@/types/inventory";

const EXPORT_COLUMNS: ExportColumn<Warehouse>[] = [
  { label: "Código", value: (w) => w.code, width: 14, kind: "center" },
  { label: "Almacén", value: (w) => w.name, width: 30 },
  { label: "Tipo", value: (w) => w.kind_label, width: 16 },
  { label: "Sede", value: (w) => w.branch?.name ?? "", width: 20 },
  { label: "Custodio", value: (w) => w.custodian?.name ?? "", width: 24 },
  { label: "Dirección o unidad", value: (w) => w.address ?? "", width: 28 },
  { label: "Artículos con stock", value: (w) => w.items_count, width: 12, kind: "number" },
  { label: "Valor", value: (w) => w.stock_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Bajo mínimo", value: (w) => w.low_count, width: 12, kind: "number" },
  { label: "Estado", value: (w) => (w.active ? "Activo" : "Inactivo"), width: 12, kind: "status", tone: (w) => (w.active ? "success" : "neutral") },
];

type Top = { search: string; status: string; kind: string };

function withTop(params: URLSearchParams, top: Top) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  if (top.kind) params.set("kind", top.kind);
  return params;
}

/** Inventario → Almacenes: principal, de sede o móvil (con su custodio). */
export default function WarehousesList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [kind, setKind] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const [data, setData] = useState<WarehouseList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [exporting, setExporting] = useState(false);
  const [editing, setEditing] = useState<Warehouse | "new" | null>(null);
  const top = { search, status, kind };

  useEffect(() => {
    const timer = window.setTimeout(() => { setSearch(searchInput.trim()); setPage(1); }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const params = withTop(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status, kind });
      applySort(applyFilters(params, columnFilters.param), sort);
      apiFetch<WarehouseList>(`/v1/inventory/warehouses?${params}`)
        .then((next) => { if (!cancelled) { setData(next); setError(""); } })
        .catch(() => { if (!cancelled) setError("No se pudieron cargar los almacenes."); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, kind, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<Warehouse>("/v1/inventory/warehouses", applySort(columnFilters.apply(withTop(new URLSearchParams(), top)), sort));
      await recordExport("inventory", format, rows.length, false, "warehouses");
      if (format === "xlsx") await exportXlsx("almacenes", "Almacenes", EXPORT_COLUMNS, rows);
      else exportCsv("almacenes", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const cols: Column<Warehouse>[] = [
    {
      label: "Almacén", sortKey: "code", filter: "text",
      render: (w) => (
        <div className="min-w-[170px] max-w-[280px]">
          <strong className="font-semibold">{w.code}</strong>
          <small className="block text-xs">{w.name}</small>
          {w.address && <small className="app-muted block text-xs">{w.address}</small>}
        </div>
      ),
    },
    { label: "Tipo", sortKey: "kind", render: (w) => <span className="whitespace-nowrap">{w.kind_label}</span> },
    { label: "Sede", sortKey: "branch", render: (w) => w.branch?.name ?? <span className="app-muted">—</span> },
    { label: "Custodio", sortKey: "custodian", filter: "text", render: (w) => w.custodian?.name ?? <span className="app-muted">—</span> },
    { label: "Artículos", num: true, sortKey: "items", render: (w) => <span className="tabular-nums">{w.items_count}{w.low_count ? <small className="block text-xs text-[color:var(--p-warning-text)]">{w.low_count} bajo mínimo</small> : null}</span> },
    { label: "Valor", num: true, sortKey: "value", filter: "number", render: (w) => <strong className="font-semibold tabular-nums">{money(w.stock_value)}</strong> },
    { label: "Estado", sortKey: "status", filter: { top: "Estado" }, render: (w) => (w.active ? <Badge tone="success">Activo</Badge> : <Badge tone="muted">Inactivo</Badge>) },
    {
      label: "",
      render: (w) => (
        <Btn variant="ghost" size="sm" permission="inventory.manage" onClick={(e) => { e.stopPropagation(); setEditing(w); }} aria-label={`Editar ${w.code}`}>
          <Pencil size={15} />
        </Btn>
      ),
    },
  ];

  return (
    <Screen>
      <PageHead title="Almacenes" actions={<Btn onClick={() => setEditing("new")} permission="inventory.manage"><Plus size={16} /><span>Nuevo almacén</span></Btn>} />
      <Kpis>
        <Kpi label="Almacenes activos" value={kpis ? kpis.active : "—"} icon={<WarehouseIcon size={22} />} tone="brand" />
        <Kpi label="Móviles (técnicos)" value={kpis ? kpis.mobile : "—"} icon={<Truck size={22} />} tone="brand" />
        <Kpi label="Valor en almacenes" value={kpis ? <span className="whitespace-nowrap">{money(kpis.value)}</span> : "—"} icon={<Coins size={22} />} tone="brand" />
        <Kpi label="Traslados en camino" value={kpis ? kpis.in_transit : "—"} icon={<Truck size={22} />} tone={kpis?.in_transit ? "warning" : "brand"} />
      </Kpis>
      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar código, nombre, dirección o custodio" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={[["ACTIVE", "Activos"], ["INACTIVE", "Inactivos"]]} />
        <FilterSelect label="Tipo" value={kind} onChange={(value) => { setKind(value); setPage(1); }} options={WAREHOUSE_KINDS} />
        <ColumnFilterBar filters={columnFilters} hasOtherFilters={Boolean(searchInput || status || kind)}
          onClearAll={() => { setSearchInput(""); setSearch(""); setStatus(""); setKind(""); setPage(1); }} />
        <ScopeNote resource="inventory" />
      </Filters>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <DataTable
            tableId="inventory-warehouses" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols} rows={data?.data ?? []} rowKey={(w) => w.id}
            onRowClick={(w) => router.push(`/inventory/stock?warehouse=${w.id}`)}
            loading={loading && !data}
            empty={search || status || kind ? "No hay registros con estos filtros." : "Aún no hay almacenes."}
          />
          {data && (
            <Pager loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
              onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={runExport} />} />
          )}
        </Card>
      )}
      {editing && (
        <WarehouseFormModal
          warehouse={editing === "new" ? undefined : editing}
          toast={toast}
          onClose={() => setEditing(null)}
          onSaved={(w) => { setEditing(null); toast(editing === "new" ? `Almacén ${w.code} registrado` : "Almacén actualizado"); setReload((n) => n + 1); }}
        />
      )}
      {toasts}
    </Screen>
  );
}
