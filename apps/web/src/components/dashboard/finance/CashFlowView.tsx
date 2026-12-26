"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { ArrowDownCircle, ArrowUpCircle, Landmark, TrendingDown } from "lucide-react";
import { Bar, CartesianGrid, ComposedChart, Line, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis, type TooltipContentProps } from "recharts";
import type { NameType, ValueType } from "recharts/types/component/DefaultTooltipContent";
import { apiFetch } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { kfmt } from "@/lib/accounting";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import { Card, Chip, ExportButtons, Kpi, Kpis, Kv, LoadError, Notice, PageHead, Screen, TD, TH, useToasts } from "@/components/ui/proto";

type Week = {
  index: number; from: string; to: string; receivables: number; recurring: number; payables: number; purchases: number;
  inflows: number; outflows: number; net: number; opening: number; closing: number;
};
type Item = { kind: string; date: string; amount: number; currency: string; pen: number; reference: string; party: string | null; link: string | null };
type Flow = {
  today: string; end: string; rate: number | null; missing_rate: boolean; opening: number; detraction: number;
  accounts: { name: string; type: string; currency: string; balance: number; pen: number; counts: boolean }[];
  overdue: { receivables: number; payables: number }; weeks: Week[]; items: Item[];
};

const KIND_LABELS: Record<string, string> = {
  RECEIVABLE: "Cuenta por cobrar", RECURRING: "Servicio recurrente", PAYABLE: "Cuenta por pagar", PURCHASE: "Orden de compra por facturar",
  OVERDUE_RECEIVABLE: "Por cobrar vencido", OVERDUE_PAYABLE: "Por pagar vencido",
};

const SERIES = [
  { key: "inflows", label: "Entradas", color: "var(--p-chart-1)" },
  { key: "outflows", label: "Salidas", color: "var(--p-chart-2)" },
] as const;

const weekLabel = (w: Week) => `${shortDate(w.from)} – ${shortDate(w.to)}`;

const WEEK_EXPORT: ExportColumn<Week>[] = [
  { label: "Semana", value: (w) => w.index, width: 8, kind: "number" },
  { label: "Desde", value: (w) => shortDate(w.from), width: 14, kind: "center" },
  { label: "Hasta", value: (w) => shortDate(w.to), width: 14, kind: "center" },
  { label: "Saldo inicial", value: (w) => w.opening, width: 16, kind: "money" },
  { label: "Por cobrar", value: (w) => w.receivables, width: 16, kind: "money" },
  { label: "Recurrentes", value: (w) => w.recurring, width: 16, kind: "money" },
  { label: "Por pagar", value: (w) => w.payables, width: 16, kind: "money" },
  { label: "Compras por facturar", value: (w) => w.purchases, width: 18, kind: "money" },
  { label: "Neto", value: (w) => w.net, width: 16, kind: "money" },
  { label: "Saldo final", value: (w) => w.closing, width: 16, kind: "money" },
];

const ITEM_EXPORT: ExportColumn<Item>[] = [
  { label: "Fecha", value: (i) => shortDate(i.date), width: 14, kind: "center" },
  { label: "Tipo", value: (i) => KIND_LABELS[i.kind] ?? i.kind, width: 26 },
  { label: "Documento", value: (i) => i.reference, width: 30 },
  { label: "Cliente / proveedor", value: (i) => i.party ?? "", width: 30 },
  { label: "Monto", value: (i) => i.amount, width: 16, kind: "money", currency: (i) => i.currency },
  { label: "En soles", value: (i) => i.pen, width: 16, kind: "money" },
];

function WeekTooltip({ active, payload }: Pick<TooltipContentProps<ValueType, NameType>, "active" | "payload">) {
  const week = payload?.[0]?.payload as Week | undefined;
  if (!active || !week) return null;
  return (
    <div className="app-surface app-text min-w-[210px] rounded-lg border border-[color:var(--app-border)] px-3 py-2 text-[12.5px] shadow-[0_8px_24px_rgba(8,25,55,.18)]">
      <p className="mb-1 font-semibold">Semana {week.index} · {weekLabel(week)}</p>
      {SERIES.map((s) => (
        <p key={s.key} className="flex items-center justify-between gap-4">
          <span className="app-muted"><i className="mr-1.5 inline-block h-2.5 w-2.5 rounded-[3px] align-[-1px]" style={{ background: s.color }} />{s.label}</span>
          <span className="tabular-nums">{money(week[s.key])}</span>
        </p>
      ))}
      <p className={`mt-1 flex items-center justify-between gap-4 border-t border-[color:var(--app-border)] pt-1 font-semibold ${week.closing < 0 ? "text-[color:var(--p-danger-text)]" : ""}`}>
        <span>Saldo final</span>
        <span className="tabular-nums">{money(week.closing)}</span>
      </p>
    </div>
  );
}

/** Caja e impuestos → Flujo de caja proyectado: 13 semanas desde hoy, en soles. */
export default function CashFlowView() {
  const { toast, toasts } = useToasts();
  const [flow, setFlow] = useState<Flow | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [withOverdue, setWithOverdue] = useState(false);
  const [week, setWeek] = useState<number | null>(null);
  const [exporting, setExporting] = useState<"weeks" | "items" | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Flow>("/v1/cash-flow")
      .then((next) => { if (!cancelled) { setFlow(next); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo cargar el flujo de caja."); });
    return () => { cancelled = true; };
  }, [reload]);

  // Con lo vencido: lo por cobrar y por pagar vencido entra en la primera semana.
  const weeks = useMemo<Week[]>(() => {
    if (!flow) return [];
    let balance = flow.opening;
    return flow.weeks.map((w, index) => {
      const extraIn = withOverdue && index === 0 ? flow.overdue.receivables : 0;
      const extraOut = withOverdue && index === 0 ? flow.overdue.payables : 0;
      const inflows = w.inflows + extraIn;
      const outflows = w.outflows + extraOut;
      const opening = balance;
      balance += inflows - outflows;
      return { ...w, receivables: w.receivables + extraIn, payables: w.payables + extraOut, inflows, outflows, net: inflows - outflows, opening, closing: balance };
    });
  }, [flow, withOverdue]);

  const negative = weeks.find((w) => w.closing < 0);
  const totalIn = weeks.reduce((s, w) => s + w.inflows, 0);
  const totalOut = weeks.reduce((s, w) => s + w.outflows, 0);
  const items = useMemo(() => {
    if (!flow) return [];
    const picked = week ? weeks.find((w) => w.index === week) : null;
    return flow.items.filter((i) => (picked
      ? (i.date >= picked.from && i.date <= picked.to && !i.kind.startsWith("OVERDUE")) || (withOverdue && picked.index === 1 && i.kind.startsWith("OVERDUE"))
      : true));
  }, [flow, week, weeks, withOverdue]);

  async function exportTable<T>(kind: "weeks" | "items", format: "xlsx" | "csv", rows: T[], columns: ExportColumn<T>[], file: string, title: string) {
    setExporting(kind);
    try {
      await recordExport("treasury", format, rows.length, false, `report=${file}`);
      if (format === "xlsx") await exportXlsx(file, title, columns, rows);
      else exportCsv(file, columns, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar.", "danger");
    } finally {
      setExporting(null);
    }
  }

  return (
    <Screen>
      <PageHead title="Flujo de caja" />
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !flow ? (
        <Card><div className="h-56 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>
      ) : (
        <>
          <Kpis>
            <Kpi label="Disponible hoy" value={money(flow.opening)} icon={<Landmark size={22} />} sub={flow.detraction ? `+ ${money(flow.detraction)} en detracciones` : "bancos y caja"} />
            <Kpi label="Entradas (13 semanas)" value={money(totalIn)} icon={<ArrowDownCircle size={22} />} tone="success" />
            <Kpi label="Salidas (13 semanas)" value={money(totalOut)} icon={<ArrowUpCircle size={22} />} tone="warning" />
            <Kpi label={`Saldo al ${shortDate(flow.end)}`} value={money(weeks.at(-1)?.closing ?? flow.opening)} icon={<TrendingDown size={22} />}
              tone={negative ? "danger" : "brand"} sub={negative ? `negativo desde la semana ${negative.index}` : "sin semanas en negativo"} />
          </Kpis>

          {negative && (
            <Notice tone="warn">
              <strong className="font-semibold">Semana {negative.index} ({weekLabel(negative)}):</strong> el saldo proyectado queda en {money(negative.closing)}.
            </Notice>
          )}
          {flow.missing_rate && <Notice tone="warn">Hay montos en dólares y ningún tipo de cambio registrado: esos montos no entran en la proyección.</Notice>}

          <Card
            title="Proyección semanal"
            flush
            actions={
              <label className="flex cursor-pointer items-center gap-2 text-[12.5px]">
                <input type="checkbox" className="h-4 w-4 cursor-pointer accent-[var(--p-accent)]" checked={withOverdue} onChange={(e) => setWithOverdue(e.target.checked)} />
                <span>Sumar lo vencido a la primera semana</span>
              </label>
            }
          >
            <div className="px-5 pb-4 pt-3">
              <div className="app-muted mb-2 flex flex-wrap gap-4 text-[12.5px]">
                {SERIES.map((s) => <span key={s.key}><i className="mr-1.5 inline-block h-2.5 w-2.5 rounded-[3px] align-[-1px]" style={{ background: s.color }} />{s.label}</span>)}
                <span><i className="mr-1.5 inline-block h-0.5 w-4 align-middle" style={{ background: "var(--app-text)" }} />Saldo final</span>
              </div>
              <div className="h-[260px] w-full" role="img" aria-label="Entradas, salidas y saldo por semana">
                <ResponsiveContainer width="100%" height="100%">
                  <ComposedChart data={weeks} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barGap={2} barCategoryGap="24%"
                    onClick={(state) => { const index = (state as { activeLabel?: number } | null)?.activeLabel; if (typeof index === "number") setWeek(index === week ? null : index); }}>
                    <CartesianGrid vertical={false} stroke="var(--app-border)" strokeOpacity={0.7} />
                    <XAxis dataKey="index" tickFormatter={(v: number) => `S${v}`} tickLine={false} axisLine={{ stroke: "var(--app-border)" }} tick={{ fill: "var(--app-muted)", fontSize: 11 }} />
                    <YAxis width={84} tickFormatter={(v: number) => kfmt(v)} tickLine={false} axisLine={false} tick={{ fill: "var(--app-muted)", fontSize: 11 }} allowDecimals={false} />
                    <Tooltip content={(props) => <WeekTooltip active={props.active} payload={props.payload} />} cursor={{ fill: "var(--app-surface-muted)", opacity: 0.6 }} />
                    <ReferenceLine y={0} stroke="var(--p-danger-text)" strokeOpacity={0.6} />
                    {SERIES.map((s) => <Bar key={s.key} dataKey={s.key} name={s.label} fill={s.color} radius={[4, 4, 0, 0]} maxBarSize={24} isAnimationActive={false} />)}
                    <Line dataKey="closing" name="Saldo final" stroke="var(--app-text)" strokeWidth={2} dot={{ r: 2.5 }} isAnimationActive={false} />
                  </ComposedChart>
                </ResponsiveContainer>
              </div>
            </div>
            <div className="proto-tbl-wrap overflow-x-auto sm:px-2.5 sm:pb-2.5">
              <table className="proto-tbl w-full border-collapse text-[13px]">
                <thead>
                  <tr>{["Semana", "Saldo inicial", "Por cobrar", "Recurrentes", "Por pagar", "Compras", "Neto", "Saldo final"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr>
                </thead>
                <tbody>
                  {weeks.map((w) => (
                    <tr key={w.index} onClick={() => setWeek(w.index === week ? null : w.index)} className={`cursor-pointer ${w.index === week ? "bg-[var(--p-brand-soft)]" : "hover:bg-[var(--app-surface-muted)]"}`}>
                      <td className={TD} data-label="Semana"><strong className="font-semibold">S{w.index}</strong><small className="app-muted block text-xs">{weekLabel(w)}</small></td>
                      <td className={`${TD} tabular-nums`} data-label="Saldo inicial">{money(w.opening)}</td>
                      <td className={`${TD} tabular-nums`} data-label="Por cobrar">{w.receivables ? money(w.receivables) : "—"}</td>
                      <td className={`${TD} tabular-nums`} data-label="Recurrentes">{w.recurring ? money(w.recurring) : "—"}</td>
                      <td className={`${TD} tabular-nums`} data-label="Por pagar">{w.payables ? money(-w.payables) : "—"}</td>
                      <td className={`${TD} tabular-nums`} data-label="Compras">{w.purchases ? money(-w.purchases) : "—"}</td>
                      <td className={`${TD} tabular-nums ${w.net < 0 ? "text-[color:var(--p-danger-text)]" : ""}`} data-label="Neto">{money(w.net)}</td>
                      <td className={`${TD} tabular-nums font-semibold ${w.closing < 0 ? "text-[color:var(--p-danger-text)]" : ""}`} data-label="Saldo final">{money(w.closing)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
              <ExportButtons permission="treasury.export" total={weeks.length} busy={exporting === "weeks"} onExport={(f) => exportTable("weeks", f, weeks, WEEK_EXPORT, "flujo-de-caja", `Flujo de caja al ${shortDate(flow.today)}`)} />
              <span className="app-muted text-xs">Clic en una semana para ver su detalle.</span>
            </div>
          </Card>

          <div className="grid grid-cols-1 gap-x-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <Card title={week ? `Detalle de la semana ${week}` : "Detalle de los 90 días"} flush actions={week ? <button type="button" className="cursor-pointer text-[12.5px] text-[color:var(--p-brand-text)] hover:underline" onClick={() => setWeek(null)}>Ver todo</button> : undefined}>
              {items.length ? (
                <>
                  <div className="proto-tbl-wrap max-h-[460px] overflow-auto sm:px-2.5 sm:pb-2.5">
                    <table className="proto-tbl w-full border-collapse text-[13px]">
                      <thead><tr>{["Fecha", "Movimiento", "Monto"].map((h) => <th key={h} className={TH}>{h}</th>)}</tr></thead>
                      <tbody>
                        {items.map((item, index) => (
                          <tr key={`${item.kind}-${item.reference}-${index}`}>
                            <td className={TD} data-label="Fecha"><span className="whitespace-nowrap">{shortDate(item.date)}</span></td>
                            <td className={TD} data-label="Movimiento">
                              {item.link ? <Link href={item.link} className="font-medium text-[color:var(--p-brand-text)] hover:underline">{item.reference}</Link> : <span className="font-medium">{item.reference}</span>}
                              <small className="app-muted block text-xs">
                                {item.kind.startsWith("OVERDUE") ? <Chip tone="danger">Vencido</Chip> : null} {KIND_LABELS[item.kind] ?? item.kind}{item.party ? ` · ${item.party}` : ""}
                              </small>
                            </td>
                            <td className={`${TD} whitespace-nowrap tabular-nums ${item.pen < 0 ? "" : "text-[color:var(--p-success-text)]"}`} data-label="Monto">
                              {money(item.pen)}
                              {item.currency !== "PEN" && <small className="app-muted block text-xs">{money(item.amount, item.currency)}</small>}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                    <ExportButtons permission="treasury.export" total={items.length} busy={exporting === "items"} onExport={(f) => exportTable("items", f, items, ITEM_EXPORT, "flujo-de-caja-detalle", "Flujo de caja · detalle")} />
                    <span className="app-muted text-xs">{items.length} movimientos</span>
                  </div>
                </>
              ) : <p className="app-muted px-5 pb-5">Sin movimientos esperados en este periodo.</p>}
            </Card>
            <Card title="De dónde sale">
              <Kv rows={[
                ["Por cobrar vencido", <span key="ar" className="tabular-nums text-[color:var(--p-danger-text)]">{money(flow.overdue.receivables)}</span>],
                ["Por pagar vencido", <span key="ap" className="tabular-nums text-[color:var(--p-danger-text)]">{money(flow.overdue.payables)}</span>],
                ...flow.accounts.map((a): [string, React.ReactNode] => [a.name, <span key={a.name} className={`tabular-nums ${a.counts ? "" : "app-muted"}`}>{money(a.balance, a.currency)}{a.counts ? "" : " · no entra"}</span>]),
                flow.rate ? ["Tipo de cambio", `S/ ${flow.rate.toFixed(3)} (venta de hoy)`] : null,
              ]} />
              <p className="app-muted text-xs">Entradas: cuentas por cobrar por vencer y ciclos recurrentes a los días de crédito del cliente. Salidas: cuentas por pagar y órdenes de compra aprobadas sin facturar. La cuenta de detracciones no entra (solo paga tributos).</p>
            </Card>
          </div>
        </>
      )}
      {toasts}
    </Screen>
  );
}
