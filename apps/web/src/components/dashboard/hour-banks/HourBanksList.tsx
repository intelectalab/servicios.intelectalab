"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AlertTriangle, Coins, Hourglass, Plus, RefreshCw, TrendingUp } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { excelTone, money, shortDate, stateOf, takeFlash } from "@/lib/commercial";
import { firstError } from "@/lib/crm";
import { HOUR_BANK_FILTER_STATES, HOUR_BANK_STATES, hours, rateText } from "@/lib/hour-banks";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import {
  Badge, Btn, Card, DataTable, ExportButtons, FilterSelect, Filters, Kpi, Kpis, LoadError, PAGE_SIZES, PageHead, Pager, Screen, SearchInput,
  SelectionBar, applySort, useRowSelection, useToasts, type Column, type SortState,
} from "@/components/ui/proto";
import { ScopeNote } from "@/components/dashboard/ScopeNote";
import { ColumnFilterBar, addColumnFilter, applyFilters, useServerColumnFilters } from "@/components/dashboard/ColumnFilters";
import { HourBankFormModal } from "@/components/dashboard/hour-banks/HourBankModals";
import { UsageBar } from "@/components/dashboard/hour-banks/UsageBar";
import type { HourBank, HourBankList } from "@/types/hour-banks";

const bankKey = (bank: HourBank) => bank.id;

const EXPORT_COLUMNS: ExportColumn<HourBank>[] = [
  { label: "Bolsa", value: (b) => b.code, width: 14, kind: "center" },
  { label: "Servicio", value: (b) => b.service.name, width: 30 },
  { label: "Cliente", value: (b) => b.customer.name ?? "", width: 30 },
  { label: "Contrato", value: (b) => b.contract.number, width: 16, kind: "center" },
  { label: "Horas por periodo", value: (b) => b.hours_per_period, width: 12, kind: "number" },
  { label: "Frecuencia", value: (b) => b.frequency_label, width: 12, kind: "center" },
  { label: "Arrastre", value: (b) => b.rollover_label, width: 20 },
  { label: "Tope de arrastre (h)", value: (b) => (b.rollover === "NEXT_PERIOD" ? b.max_rollover_hours : ""), width: 12, kind: "number" },
  { label: "Umbral %", value: (b) => b.alert_pct, width: 10, kind: "number" },
  { label: "Periodo actual", value: (b) => b.current?.period ?? "", width: 12, kind: "center" },
  { label: "Disponibles (h)", value: (b) => b.current?.available ?? "", width: 12, kind: "number" },
  { label: "Usadas (h)", value: (b) => b.current?.hours_used ?? "", width: 12, kind: "number" },
  { label: "Saldo (h)", value: (b) => b.current?.remaining ?? "", width: 12, kind: "number" },
  { label: "Exceso (h)", value: (b) => b.current?.overage ?? "", width: 12, kind: "number" },
  { label: "Consumo %", value: (b) => b.current?.pct ?? "", width: 10, kind: "number" },
  { label: "Tarifa extra", value: (b) => b.overage_rate, width: 14, kind: "money", currency: (b) => b.currency },
  { label: "Moneda", value: (b) => b.currency, width: 8, kind: "center" },
  { label: "Desde", value: (b) => shortDate(b.starts_on), width: 14, kind: "center" },
  { label: "Hasta", value: (b) => (b.ends_on ? shortDate(b.ends_on) : ""), width: 14, kind: "center" },
  { label: "Estado", value: (b) => stateOf(HOUR_BANK_STATES, b.status)[0], width: 13, kind: "status", tone: (b) => excelTone(stateOf(HOUR_BANK_STATES, b.status)[1]) },
];

type TopFilters = { search: string; status: string };

function withTopFilters(params: URLSearchParams, top: TopFilters) {
  if (top.search) params.set("search", top.search);
  if (top.status) params.set("status", top.status);
  return params;
}

/** Clientes y contratos → Bolsas de horas: indicadores, filtros, tabla con exportación al pie y alta. */
export default function HourBanksList() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [exporting, setExporting] = useState(false);
  const [running, setRunning] = useState(false);

  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [reload, setReload] = useState(0);
  const [sort, setSort] = useState<SortState>(null);
  const columnFilters = useServerColumnFilters(() => setPage(1));
  const { selection, selectedRows, clear: clearSelection } = useRowSelection(bankKey);

  const [data, setData] = useState<HourBankList | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    const flash = takeFlash();
    if (flash) toast(flash);
  }, [toast]);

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
      const params = withTopFilters(new URLSearchParams({ per_page: String(perPage), page: String(page) }), { search, status });
      applySort(applyFilters(params, columnFilters.param), sort);
      try {
        const response = await apiFetch<HourBankList>(`/v1/hour-banks?${params}`);
        if (!cancelled) {
          setData(response);
          setError("");
        }
      } catch {
        if (!cancelled) setError("No se pudieron cargar las bolsas de horas.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, columnFilters.param, sort, reload]);

  async function runExport(format: "xlsx" | "csv", picked?: HourBank[]) {
    setExporting(true);
    try {
      const rows = picked ?? (await fetchAllPages<HourBank>("/v1/hour-banks", applySort(columnFilters.apply(withTopFilters(new URLSearchParams(), { search, status })), sort)));
      await recordExport("hour_banks", format, rows.length, Boolean(picked));
      if (format === "xlsx") await exportXlsx("bolsas-de-horas", "Bolsas de horas", EXPORT_COLUMNS, rows);
      else exportCsv("bolsas-de-horas", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el listado.", "danger");
    } finally {
      setExporting(false);
    }
  }

  async function runPeriods() {
    setRunning(true);
    try {
      const result = await apiFetch<{ closed_periods: number }>("/v1/hour-banks/run", { method: "POST" });
      toast(result.closed_periods ? `${result.closed_periods} ${result.closed_periods === 1 ? "periodo cerrado" : "periodos cerrados"}` : "No había periodos por cerrar");
      setReload((n) => n + 1);
    } catch (err) {
      toast(firstError(err, "No se pudieron procesar los periodos."), "danger");
    } finally {
      setRunning(false);
    }
  }

  const kpis = data?.kpis;

  const cols: Column<HourBank>[] = [
    {
      label: "Bolsa", sortKey: "code", filter: "text",
      render: (b) => (
        <div className="min-w-[150px] max-w-[240px]">
          <strong className="font-semibold">{b.code}</strong>
          <small className="app-muted block text-xs">{b.service.name}</small>
        </div>
      ),
    },
    {
      label: "Cliente / contrato", sortKey: "customer", filter: "text",
      render: (b) => (
        <div className="min-w-[150px] max-w-[240px]">
          <span>{b.customer.name ?? "—"}</span>
          <small className="app-muted block text-xs">{b.contract.number}</small>
        </div>
      ),
    },
    {
      label: "Horas por periodo", num: true, sortKey: "hours", filter: "number",
      render: (b) => (
        <div>
          <span>{hours(b.hours_per_period)} h</span>
          <small className="app-muted block text-xs">{b.frequency_label}</small>
        </div>
      ),
    },
    {
      label: "Consumo del periodo", sortKey: "used",
      render: (b) => (b.current ? (
        <div title={`Periodo ${b.current.period}${b.current.hours_rolled_in ? ` · ${hours(b.current.hours_rolled_in)} h arrastradas` : ""}`}>
          <UsageBar used={b.current.hours_used} available={b.current.available} pct={b.current.pct} alertPct={b.alert_pct} />
        </div>
      ) : <span className="app-muted">Sin periodo hoy</span>),
    },
    { label: "Tarifa extra", num: true, sortKey: "rate", filter: "number", render: (b) => rateText(b.overage_rate, b.currency) },
    {
      label: "Vigencia", sortKey: "starts", filter: "date",
      render: (b) => <span className="whitespace-nowrap">{shortDate(b.starts_on)} – {b.ends_on ? shortDate(b.ends_on) : "sin fin"}</span>,
    },
    {
      label: "Estado", sortKey: "status", filter: { top: "Estado" },
      render: (b) => {
        const [label, tone] = stateOf(HOUR_BANK_STATES, b.status);
        return <Badge tone={tone}>{label}</Badge>;
      },
    },
  ];

  return (
    <Screen>
      <PageHead
        title="Bolsas de horas"
        actions={
          <>
            <Btn variant="secondary" onClick={runPeriods} permission="hour_banks.manage" disabled={running} title="Cierra los periodos que ya terminaron y abre los nuevos">
              <RefreshCw size={16} className={running ? "animate-spin" : undefined} />
              <span>{running ? "Procesando…" : "Procesar periodos"}</span>
            </Btn>
            <Btn onClick={() => setCreating(true)} permission="hour_banks.create">
              <Plus size={16} />
              <span>Nueva bolsa</span>
            </Btn>
          </>
        }
      />

      <Kpis>
        <Kpi label="Vigentes" value={kpis ? kpis.active : "—"} icon={<Hourglass size={22} />} tone="success" />
        <Kpi label="En alerta" value={kpis ? kpis.alert : "—"} icon={<AlertTriangle size={22} />} tone="warning" />
        <Kpi label="Con exceso" value={kpis ? kpis.over : "—"} icon={<TrendingUp size={22} />} tone={kpis?.over ? "danger" : "brand"} />
        <Kpi
          label="Exceso por facturar"
          value={kpis ? `${hours(kpis.overage_hours)} h` : "—"}
          sub={kpis ? [money(kpis.overage_amount), kpis.overage_amount_usd ? money(kpis.overage_amount_usd, "USD") : null].filter(Boolean).join(" · ") : undefined}
          icon={<Coins size={22} />}
          tone={kpis?.overage_hours ? "danger" : "brand"}
        />
      </Kpis>

      <Filters>
        <SearchInput value={searchInput} onChange={setSearchInput} placeholder="Buscar bolsa, cliente, servicio o contrato" />
        <FilterSelect label="Estado" value={status} onChange={(value) => { setStatus(value); setPage(1); }} options={HOUR_BANK_FILTER_STATES} />
        <ColumnFilterBar
          filters={columnFilters}
          hasOtherFilters={Boolean(searchInput || status)}
          onClearAll={() => {
            setSearchInput("");
            setSearch("");
            setStatus("");
            setPage(1);
          }}
        />
        <ScopeNote resource="hour_banks" />
      </Filters>

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : (
        <Card flush>
          <SelectionBar permission="hour_banks.export" count={selectedRows.length} busy={exporting} onExport={(format) => runExport(format, selectedRows)} onClear={clearSelection} />
          <DataTable
            tableId="hour-banks" sort={sort} onSort={(next) => { setSort(next); setPage(1); }} refreshing={loading}
            onFilter={(column) => addColumnFilter(columnFilters, column)}
            cols={cols}
            rows={data?.data ?? []}
            rowKey={bankKey}
            selection={selection}
            onRowClick={(b) => router.push(`/hour-banks/${b.id}`)}
            loading={loading && !data}
            empty={search || status || columnFilters.param !== "[]" ? "No hay registros con estos filtros." : "Aún no hay bolsas de horas."}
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
              left={<ExportButtons permission="hour_banks.export" total={data.total} busy={exporting} onExport={(format) => runExport(format)} />}
            />
          )}
        </Card>
      )}

      {creating && (
        <HourBankFormModal
          toast={toast}
          onClose={() => setCreating(false)}
          onSaved={(bank) => {
            setCreating(false);
            toast(`Bolsa ${bank.code} creada`);
            router.push(`/hour-banks/${bank.id}`);
          }}
        />
      )}
      {toasts}
    </Screen>
  );
}
