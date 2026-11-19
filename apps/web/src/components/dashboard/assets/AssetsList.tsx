"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Calculator, Coins, Landmark, Monitor, Plus, TrendingDown, Upload } from "lucide-react";
import { apiFetch, apiFetchLater } from "@/lib/api";
import { excelTone, money, shortDate, stateOf, takeFlash } from "@/lib/commercial";
import { ASSET_CATEGORIES, ASSET_FILTER_STATES, ASSET_STATES, periodLabel } from "@/lib/assets";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, Chip, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  SelectionBar, applySort, useRowSelection, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { ImportModal } from "@/components/dashboard/ImportModal";
import { AssetFormModal, DepreciateModal } from "@/components/dashboard/assets/AssetModals";
import type { Asset, AssetList, AssetOptions } from "@/types/assets";

const assetKey = (asset: Asset) => asset.id;

const EXPORT_COLUMNS: ExportColumn<Asset>[] = [
  { label: "Código", value: (a) => a.code, width: 16, kind: "center" },
  { label: "Activo", value: (a) => a.name, width: 32 },
  { label: "Tipo de bien", value: (a) => a.category_label, width: 20 },
  { label: "Marca", value: (a) => a.brand ?? "", width: 14 },
  { label: "Modelo", value: (a) => a.model ?? "", width: 16 },
  { label: "Serie", value: (a) => a.serial_number ?? "", width: 16 },
  { label: "Custodio", value: (a) => a.custodian?.name ?? "", width: 24 },
  { label: "Ubicación", value: (a) => a.location ?? "", width: 22 },
  { label: "Sede", value: (a) => a.branch?.name ?? "", width: 18 },
  { label: "Centro de costo", value: (a) => a.cost_center?.name ?? "", width: 22 },
  { label: "Cuenta", value: (a) => a.account_label, width: 30 },
  { label: "Fecha de compra", value: (a) => shortDate(a.acquisition_date), width: 14, kind: "center" },
  { label: "En uso desde", value: (a) => shortDate(a.in_service_date), width: 14, kind: "center" },
  { label: "Costo", value: (a) => a.acquisition_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Valor residual", value: (a) => a.salvage_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Vida útil (meses)", value: (a) => a.useful_life_months, width: 10, kind: "number" },
  { label: "Método", value: (a) => a.method_label, width: 16 },
  { label: "Depreciación acumulada", value: (a) => a.accumulated_depreciation, width: 16, kind: "money", currency: () => "PEN" },
  { label: "Valor en libros", value: (a) => a.book_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Depreciado hasta", value: (a) => (a.last_depreciated_period ? periodLabel(a.last_depreciated_period) : ""), width: 16, kind: "center" },
  { label: "Comprobante", value: (a) => a.supplier_invoice?.doc_number ?? "", width: 16, kind: "center" },
  { label: "Próximo mantenimiento", value: (a) => (a.next_maintenance_on ? shortDate(a.next_maintenance_on) : ""), width: 14, kind: "center" },
  { label: "Estado", value: (a) => stateOf(ASSET_STATES, a.status)[0], width: 14, kind: "status", tone: (a) => excelTone(stateOf(ASSET_STATES, a.status)[1]) },
];

type TopFilters = { search: string; status: string; category: string; custodian: string; branch: string };

function withTopFilters(params: URLSearchParams, top: TopFilters) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  if (top.category) params.set("category", top.category);
  if (top.custodian) params.set("custodian_id", top.custodian);
  if (top.branch) params.set("branch_id", top.branch);
  return params;
}

/** Finanzas → Activos fijos: indicadores, filtros, tabla con exportación al pie, alta, importación y depreciación del mes. */
export default function AssetsList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [exporting, setExporting] = useState(false);

  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [custodian, setCustodian] = useState("");
  const [branch, setBranch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [reload, setReload] = useState(0);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const { selection, selectedRows, clear: clearSelection } = useRowSelection(assetKey);

  const [data, setData] = useState<AssetList | null>(null);
  const [options, setOptions] = useState<AssetOptions | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [modal, setModal] = useState<"create" | "import" | "depreciate" | null>(null);
  const top = { search, status, category, custodian, branch };

  useEffect(() => {
    const flash = takeFlash();
    if (flash) toast(flash);
  }, [toast]);

  // Desde «Requiere tu atención» llega con ?status=MAINTENANCE.
  useEffect(() => {
    async function fromLink() {
      const wanted = new URLSearchParams(window.location.search).get("status");
      if (wanted && ASSET_FILTER_STATES.some(([key]) => key === wanted)) setStatus(wanted);
    }
    fromLink();
  }, []);

  useEffect(() => {
    let cancelled = false;
    apiFetchLater<AssetOptions>("/v1/assets/options").then((next) => { if (!cancelled) setOptions(next); }).catch(() => undefined);
    return () => { cancelled = true; };
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const params = withTopFilters(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status, category, custodian, branch });
      applySort(applyFilters(params, columnFilters.param), sort);
      try {
        const response = await apiFetch<AssetList>(`/v1/assets?${params}`);
        if (!cancelled) {
          setData(response);
          setError("");
        }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los activos fijos.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, category, custodian, branch, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv", picked?: Asset[]) {
    setExporting(true);
    try {
      const rows = picked ?? (await fetchAllPages<Asset>("/v1/assets", applySort(columnFilters.apply(withTopFilters(new URLSearchParams(), top)), sort)));
      await recordExport("assets", format, rows.length, Boolean(picked));
      if (format === "xlsx") await exportXlsx("activos-fijos", "Activos fijos", EXPORT_COLUMNS, rows);
      else exportCsv("activos-fijos", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const kpis = data?.kpis;
  const filtered = Boolean(search || status || category || custodian || branch || columnFilters.param !== "[]");

  const cols: Column<Asset>[] = [
    {
      label: "Activo", sortKey: "code", filter: "text",
      render: (a) => (
        <div className="min-w-[170px] max-w-[260px]">
          <strong className="font-semibold">{a.code}</strong>
          <small className="block text-xs">{a.name}</small>
          <small className="app-muted block text-xs">{[a.category_label, a.brand, a.model].filter(Boolean).join(" · ")}</small>
        </div>
      ),
    },
    {
      label: "Custodio / ubicación", sortKey: "custodian", filter: "text",
      render: (a) => (
        <div className="min-w-[140px] max-w-[220px]">
          <span>{a.custodian?.name ?? <span className="app-muted">Sin custodio</span>}</span>
          <small className="app-muted block text-xs">{[a.location, a.branch?.name].filter(Boolean).join(" · ") || "—"}</small>
        </div>
      ),
    },
    {
      label: "Costo", num: true, sortKey: "cost", filter: "number",
      render: (a) => (
        <div className="whitespace-nowrap">
          {money(a.acquisition_cost)}
          <small className="app-muted block text-xs">compra {shortDate(a.acquisition_date)}</small>
        </div>
      ),
    },
    {
      label: "Depreciado", num: true, sortKey: "depreciated",
      render: (a) => (
        <div className="min-w-[110px]" title={a.last_depreciated_period ? `Registrado hasta ${periodLabel(a.last_depreciated_period)}` : "Aún sin depreciación registrada"}>
          <div className="flex items-center justify-end gap-1.5 tabular-nums">{a.depreciated_pct.toLocaleString("es-PE", { maximumFractionDigits: 1 })} %</div>
          <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-[var(--app-surface-muted)]">
            <div className="h-full rounded-full bg-[var(--p-accent,#1B8FC9)]" style={{ width: `${Math.min(100, a.depreciated_pct)}%` }} />
          </div>
        </div>
      ),
    },
    { label: "Valor en libros", num: true, sortKey: "book", filter: "number", render: (a) => <strong className="font-semibold tabular-nums">{money(a.book_value)}</strong> },
    {
      label: "Estado", sortKey: "status", filter: { top: "Estado" },
      render: (a) => {
        const [label, tone] = stateOf(ASSET_STATES, a.status);
        return (
          <div className="flex flex-col items-start gap-1">
            <Badge tone={tone}>{label}</Badge>
            {a.next_maintenance_on && a.status !== "DISPOSED" && (
              <small className="whitespace-nowrap text-xs" title="Próximo mantenimiento">
                {a.maintenance_due ? <Chip tone="warning">Mant. {shortDate(a.next_maintenance_on)}</Chip> : <span className="app-muted">Mant. {shortDate(a.next_maintenance_on)}</span>}
              </small>
            )}
          </div>
        );
      },
    },
  ];

  return (
    <Screen>
      <PageHead
        title="Activos fijos"
        actions={
          <>
            <Btn variant="secondary" onClick={() => setModal("depreciate")} permission="assets.manage">
              <Calculator size={16} />
              <span>Depreciar mes</span>
            </Btn>
            <Btn variant="secondary" onClick={() => setModal("import")} permission="assets.create">
              <Upload size={16} />
              <span>Importar</span>
            </Btn>
            <Btn onClick={() => setModal("create")} permission="assets.create">
              <Plus size={16} />
              <span>Nuevo activo</span>
            </Btn>
          </>
        }
      />

      <Kpis>
        <Kpi
          label="En uso"
          value={kpis ? kpis.in_service : "—"}
          sub={kpis ? [
            kpis.in_repair ? `${kpis.in_repair} en reparación` : null,
            kpis.maintenance_due ? `${kpis.maintenance_due} con mantenimiento por vencer` : null,
          ].filter(Boolean).join(" · ") || undefined : undefined}
          icon={<Monitor size={22} />}
          tone={kpis?.maintenance_due ? "warning" : "brand"}
        />
        <Kpi label="Valor de compra" value={kpis ? <span className="whitespace-nowrap">{money(kpis.cost)}</span> : "—"} icon={<Coins size={22} />} tone="brand" />
        <Kpi label="Valor en libros" value={kpis ? <span className="whitespace-nowrap">{money(kpis.book_value)}</span> : "—"} icon={<Landmark size={22} />} tone="brand" />
        <Kpi
          label={kpis ? `Depreciación de ${periodLabel(kpis.month)}` : "Depreciación del mes"}
          value={kpis ? <span className="whitespace-nowrap">{money(kpis.month_amount)}</span> : "—"}
          sub={kpis?.month_pending ? `${kpis.month_pending} ${kpis.month_pending === 1 ? "activo" : "activos"} sin depreciar` : undefined}
          icon={<TrendingDown size={22} />}
          tone={kpis?.month_pending ? "warning" : "brand"}
        />
      </Kpis>

      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar código, nombre, serie, marca o custodio" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={ASSET_FILTER_STATES} />
        <FilterSelect label="Tipo de bien" value={category} onChange={(value) => { setCategory(value); setPage(1); }} options={ASSET_CATEGORIES} />
        <FilterSelect
          label="Custodio" value={custodian} onChange={(value) => { setCustodian(value); setPage(1); }}
          options={[["none", "Sin custodio"], ...(options?.users ?? []).map((user): [string, string] => [user.id, user.name])]}
        />
        {(options?.branches.length ?? 0) > 1 && (
          <FilterSelect label="Sede" value={branch} onChange={(value) => { setBranch(value); setPage(1); }} options={(options?.branches ?? []).map((item): [string, string] => [item.id, item.name])} />
        )}
        <ColumnFilterBar
          filters={columnFilters}
          hasOtherFilters={Boolean(searchInput || status || category || custodian || branch)}
          onClearAll={() => {
            setSearchInput("");
            setSearch("");
            setStatus("");
            setCategory("");
            setCustodian("");
            setBranch("");
            setPage(1);
          }}
        />
        <ScopeNote resource="assets" />
      </Filters>

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <SelectionBar permission="assets.export" count={selectedRows.length} busy={exporting} onExport={(format) => runExport(format, selectedRows)} onClear={clearSelection} />
          <DataTable
            tableId="assets" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols}
            rows={data?.data ?? []}
            rowKey={assetKey}
            selection={selection}
            onRowClick={(a) => router.push(`/assets/${a.id}`)}
            loading={loading && !data}
            empty={filtered ? "No hay registros con estos filtros." : "Aún no hay activos fijos."}
          />
          {data && (
            <Pager
              loading={loading}
              page={data.current_page}
              lastPage={data.last_page}
              total={data.total}
              perPage={data.per_page}
              onPage={setPage}
              onPerPage={(size) => { setPerPage(size); setPage(1); }}
              left={<ExportButtons permission="assets.export" total={data.total} busy={exporting} onExport={(format) => runExport(format)} />}
            />
          )}
        </Card>
      )}

      {modal === "create" && (
        <AssetFormModal
          toast={toast}
          onClose={() => setModal(null)}
          onSaved={(asset) => {
            setModal(null);
            toast(`Activo ${asset.code} registrado`);
            router.push(`/assets/${asset.id}`);
          }}
        />
      )}
      {modal === "import" && (
        <ImportModal
          title="Importar activos fijos"
          endpoint="/v1/assets"
          templateName="plantilla_importacion_activos_fijos.xlsx"
          hint="Una fila por activo, en soles y sin IGV. Si ya venía depreciándose, indica la depreciación acumulada y desde qué mes sigue. Un código que ya existe se omite."
          onClose={() => setModal(null)}
          onImported={() => setReload((n) => n + 1)}
        />
      )}
      {modal === "depreciate" && (
        <DepreciateModal
          toast={toast}
          onClose={() => setModal(null)}
          onDone={(summary) => {
            setModal(null);
            toast(
              summary.lines
                ? `Depreciación registrada: ${money(summary.amount)}`
                : "No había depreciación pendiente",
              "success",
              summary.lines ? `${summary.assets} ${summary.assets === 1 ? "activo" : "activos"} · ${summary.periods.map(periodLabel).join(", ")}` : undefined,
            );
            setReload((n) => n + 1);
          }}
        />
      )}
      {toasts}
    </Screen>
  );
}
