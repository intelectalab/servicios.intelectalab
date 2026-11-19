"use client";

import { useEffect, useState } from "react";
import { Hourglass } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { hours, pctText } from "@/lib/hour-banks";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Card, DataTable, LoadError, type Column } from "@/components/ui/proto";
import { PeriodBar } from "@/components/dashboard/hour-banks/UsageBar";
import type { HourBankEntry, HourBankPeriod, PortalHourBank } from "@/types/hour-banks";
import { PortalTitle } from "./PortalShell";
import { PortalExport } from "./PortalExport";

const ENTRY_EXPORT: ExportColumn<HourBankEntry>[] = [
  { label: "Fecha", value: (e) => shortDate(e.date), width: 14, kind: "center" },
  { label: "Trabajo", value: (e) => e.work ?? "", width: 36 },
  { label: "Horas", value: (e) => e.hours, width: 10, kind: "number" },
  { label: "Descripción", value: (e) => e.description ?? "", width: 50 },
];

const PERIOD_EXPORT: ExportColumn<HourBankPeriod>[] = [
  { label: "Periodo", value: (p) => p.period, width: 12, kind: "center" },
  { label: "Disponibles (h)", value: (p) => p.available, width: 14, kind: "number" },
  { label: "Usadas (h)", value: (p) => p.hours_used, width: 12, kind: "number" },
  { label: "Exceso (h)", value: (p) => p.overage_hours, width: 12, kind: "number" },
  { label: "Estado", value: (p) => p.status_label, width: 12, kind: "center" },
];

const ENTRY_COLS: Column<HourBankEntry>[] = [
  { label: "Fecha", render: (e) => <span className="whitespace-nowrap">{shortDate(e.date)}</span> },
  { label: "Trabajo", render: (e) => <span className="block min-w-[140px] max-w-[300px]">{e.work ?? "—"}</span> },
  { label: "Horas", num: true, render: (e) => hours(e.hours) },
  { label: "Descripción", render: (e) => <span className="block min-w-[140px] max-w-[360px]">{e.description ?? "—"}</span> },
];

const PERIOD_COLS: Column<HourBankPeriod>[] = [
  { label: "Periodo", render: (p) => <strong className="font-semibold">{p.period}</strong> },
  { label: "Disponibles", num: true, render: (p) => `${hours(p.available)} h` },
  { label: "Usadas", num: true, render: (p) => `${hours(p.hours_used)} h` },
  {
    label: "Exceso", num: true,
    render: (p) => (p.overage_hours > 0 ? <span className="text-[color:var(--p-danger-text)]">{hours(p.overage_hours)} h</span> : "—"),
  },
];

function BankCard({ bank }: { bank: PortalHourBank }) {
  const current = bank.current;
  return (
    <Card
      title={
        <span className="inline-flex flex-wrap items-center gap-2">
          <span>{bank.service}</span>
          {bank.status === "SUSPENDED" && <Badge tone="warning">{bank.status_label}</Badge>}
        </span>
      }
      flush
    >
      <div className="grid gap-3 px-5 pb-4 pt-2">
        <p className="app-muted text-[12.5px]">
          {bank.contract} · {hours(bank.hours_per_period)} h {bank.frequency_label.toLowerCase()}
          {bank.rollover === "NEXT_PERIOD" ? ` · el saldo pasa al periodo siguiente (hasta ${hours(bank.max_rollover_hours)} h)` : ""}
        </p>
        {current ? (
          <>
            <div>
              <p className="mb-2 text-[13px] font-medium">
                Periodo {current.period} <span className="app-muted font-normal">· {shortDate(current.period_start)} – {shortDate(current.period_end)}</span>
              </p>
              <PeriodBar used={current.hours_used} included={current.hours_included} rolledIn={current.hours_rolled_in} alertPct={bank.alert_pct} />
            </div>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {[
                ["Disponibles", `${hours(current.available)} h`],
                ["Usadas", `${hours(current.hours_used)} h`],
                ["Saldo", `${hours(current.remaining)} h`],
                ["Consumo", pctText(current.pct)],
              ].map(([label, value]) => (
                <div key={label} className="rounded-[9px] bg-[var(--app-surface-muted)] px-3 py-2">
                  <span className="app-muted block text-[10.5px] font-semibold uppercase tracking-[.04em]">{label}</span>
                  <span className="text-[16px] font-semibold tabular-nums">{value}</span>
                </div>
              ))}
            </div>
            {current.overage_hours > 0 && (
              <p className="text-[13px] font-medium text-[color:var(--p-danger-text)]">
                Horas adicionales del periodo: {hours(current.overage_hours)} h ({money(current.overage_amount, bank.currency)})
              </p>
            )}
          </>
        ) : (
          <p className="app-muted">Sin periodo en curso.</p>
        )}
        <p className="text-[13px]">Las horas adicionales se facturan a {money(bank.overage_rate, bank.currency)} la hora al cierre del periodo.</p>
      </div>

      <div className="border-t border-[color:var(--app-border)]">
        <h3 className="px-5 pt-3 text-[13.5px] font-semibold">Horas consumidas del periodo</h3>
        <div className="pt-1">
          <DataTable dense cols={ENTRY_COLS} rows={bank.entries} rowKey={(e) => e.id} empty="Aún no hay horas en este periodo." />
        </div>
        <PortalExport file={`horas-${bank.code}`} title={`Horas consumidas · ${bank.service}`} columns={ENTRY_EXPORT} rows={bank.entries} />
      </div>

      {bank.periods.length > 1 && (
        <div className="border-t border-[color:var(--app-border)]">
          <h3 className="px-5 pt-3 text-[13.5px] font-semibold">Últimos periodos</h3>
          <div className="pt-1">
            <DataTable dense cols={PERIOD_COLS} rows={bank.periods} rowKey={(p) => p.id} />
          </div>
          <PortalExport file={`periodos-${bank.code}`} title={`Periodos · ${bank.service}`} columns={PERIOD_EXPORT} rows={bank.periods} />
        </div>
      )}
    </Card>
  );
}

/** Portal → Bolsas de horas: saldo del periodo y horas consumidas de cada bolsa del cliente. */
export function PortalHourBanks() {
  const [banks, setBanks] = useState<PortalHourBank[] | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    apiFetch<{ data: PortalHourBank[] }>("/v1/portal/hour-banks")
      .then((response) => { if (!cancelled) { setBanks(response.data); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudieron cargar tus bolsas de horas."); });
    return () => { cancelled = true; };
  }, [reload]);

  return (
    <>
      <PortalTitle>Bolsas de horas</PortalTitle>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !banks ? (
        <Card><div className="h-40 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>
      ) : !banks.length ? (
        <Card>
          <div className="grid justify-items-center gap-2 py-8 text-center">
            <span className="grid h-12 w-12 place-items-center rounded-xl bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]"><Hourglass size={22} /></span>
            <p className="app-muted text-[13.5px]">No tienes bolsas de horas contratadas.</p>
          </div>
        </Card>
      ) : (
        banks.map((bank) => <BankCard key={bank.id} bank={bank} />)
      )}
    </>
  );
}
