"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { apiFetch } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { dateTime } from "@/lib/crm";
import { qty, sourceHref, unitCost } from "@/lib/inventory";
import { exportCsv, exportXlsx, fetchAllPages, recordExport, type ExportColumn } from "@/lib/export-table";
import { Card, Chip, DataTable, ExportButtons, LoadError, PAGE_SIZES, Pager, type Column } from "@/components/ui/proto";
import type { Movement } from "@/types/inventory";
import type { Toast } from "@/components/dashboard/inventory/InventoryModals";

const EXPORT_COLUMNS: ExportColumn<Movement>[] = [
  { label: "Fecha", value: (m) => dateTime(m.moved_at), width: 18, kind: "center" },
  { label: "Movimiento", value: (m) => m.number, width: 18, kind: "center" },
  { label: "Tipo", value: (m) => m.type_label, width: 18 },
  { label: "Código", value: (m) => m.item.code, width: 14, kind: "center" },
  { label: "Artículo", value: (m) => m.item.name, width: 30 },
  { label: "Almacén", value: (m) => `${m.warehouse.code} · ${m.warehouse.name}`, width: 24 },
  { label: "Entrada", value: (m) => (m.direction === "IN" ? m.quantity : ""), width: 10, kind: "number" },
  { label: "Salida", value: (m) => (m.direction === "OUT" ? m.quantity : ""), width: 10, kind: "number" },
  { label: "Costo unitario", value: (m) => m.unit_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Costo total", value: (m) => m.total_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Saldo", value: (m) => m.balance_after, width: 10, kind: "number" },
  { label: "Promedio", value: (m) => m.avg_cost_after, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Documento", value: (m) => m.source?.label ?? "", width: 16, kind: "center" },
  { label: "Motivo", value: (m) => m.reason ?? "", width: 30 },
  { label: "Registró", value: (m) => m.user ?? "", width: 20 },
];

/** Kárdex valorizado (entradas, salidas, saldo y promedio), paginado y con exportación al pie. */
export function KardexTable({ title, query, toast, reload = 0, hideItem = false, flushCard = true }: {
  title?: string; query: string; toast: Toast; reload?: number; hideItem?: boolean; flushCard?: boolean;
}) {
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZES[0]);
  const [data, setData] = useState<{ data: Movement[]; current_page: number; last_page: number; total: number; per_page: number } | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [again, setAgain] = useState(0);
  const [exporting, setExporting] = useState(false);

  // Otro filtro: vuelve a la primera página.
  const [shownQuery, setShownQuery] = useState(query);
  if (shownQuery !== query) {
    setShownQuery(query);
    setPage(1);
  }

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      apiFetch<typeof data & object>(`/v1/inventory/movements?${query}&per_page=${perPage}&page=${page}`)
        .then((next) => { if (!cancelled) { setData(next); setError(""); } })
        .catch(() => { if (!cancelled) setError("No se pudo cargar el kárdex."); })
        .finally(() => { if (!cancelled) setLoading(false); });
    }
    load();
    return () => { cancelled = true; };
  }, [query, page, perPage, reload, again]);

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      const rows = await fetchAllPages<Movement>("/v1/inventory/movements", new URLSearchParams(query));
      await recordExport("inventory", format, rows.length, false, "kardex");
      if (format === "xlsx") await exportXlsx("kardex", "Kárdex valorizado", EXPORT_COLUMNS, rows);
      else exportCsv("kardex", EXPORT_COLUMNS, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar el kárdex.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const cols: Column<Movement>[] = [
    {
      label: "Fecha",
      render: (m) => (
        <div className="whitespace-nowrap">
          {shortDate(m.moved_at)}
          <small className="app-muted block text-xs">{m.number}</small>
        </div>
      ),
    },
    {
      label: "Movimiento",
      render: (m) => {
        const href = sourceHref(m.source);
        return (
          <div className="min-w-[150px] max-w-[260px]">
            <Chip tone={m.direction === "IN" ? "success" : "warning"}>{m.type_label}</Chip>
            {!hideItem && <small className="block text-xs">{m.item.code} · {m.item.name}</small>}
            <small className="app-muted block text-xs">
              {m.warehouse.code}
              {m.source && <> · {href ? <Link href={href} className="text-[color:var(--p-brand-text)] hover:underline" onClick={(e) => e.stopPropagation()}>{m.source.label}</Link> : m.source.label}</>}
              {m.reason && !m.source ? ` · ${m.reason}` : ""}
            </small>
          </div>
        );
      },
    },
    { label: "Entrada", num: true, render: (m) => (m.direction === "IN" ? <span className="tabular-nums text-[color:var(--p-success)]">+{qty(m.quantity)}</span> : "") },
    { label: "Salida", num: true, render: (m) => (m.direction === "OUT" ? <span className="tabular-nums">−{qty(m.quantity)}</span> : "") },
    {
      label: "Costo", num: true,
      render: (m) => (
        <div className="whitespace-nowrap tabular-nums">
          {money(m.total_cost)}
          <small className="app-muted block text-xs">{unitCost(m.unit_cost)} c/u</small>
        </div>
      ),
    },
    {
      label: "Saldo", num: true,
      render: (m) => (
        <div className="whitespace-nowrap tabular-nums">
          <strong className="font-semibold">{qty(m.balance_after)} {m.item.unit}</strong>
          <small className="app-muted block text-xs">prom. {unitCost(m.avg_cost_after)}</small>
        </div>
      ),
    },
  ];

  const body = error ? (
    <div className="p-4"><LoadError text={error} onRetry={() => setAgain((n) => n + 1)} /></div>
  ) : (
    <>
      <DataTable cols={cols} rows={data?.data ?? []} rowKey={(m) => m.id} loading={loading && !data} refreshing={loading} empty="Aún no hay movimientos." />
      {data && data.total > 0 && (
        <Pager
          loading={loading} page={data.current_page} lastPage={data.last_page} total={data.total} perPage={data.per_page}
          onPage={setPage} onPerPage={(size) => { setPerPage(size); setPage(1); }}
          left={<ExportButtons permission="inventory.export" total={data.total} busy={exporting} onExport={runExport} />}
        />
      )}
    </>
  );

  return flushCard ? <Card title={title} flush>{body}</Card> : body;
}
