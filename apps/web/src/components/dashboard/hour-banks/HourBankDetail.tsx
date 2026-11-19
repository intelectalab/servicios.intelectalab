"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Ban, CirclePause, CirclePlay, Lock, Pencil } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime } from "@/lib/crm";
import { HOUR_BANK_STATES, hourBankHistoryLabel, hours, pctText, periodEnded, rateText } from "@/lib/hour-banks";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Chip, DataTable, ExportButtons, Kv, LoadError, PageHead, Screen, Timeline, useToasts, type Column } from "@/components/ui/proto";
import { SortableBoard } from "@/components/ui/sortable-cards";
import { ClosePeriodModal, HourBankFormModal, HourBankTransitionModal, type Toast } from "@/components/dashboard/hour-banks/HourBankModals";
import { PeriodBar } from "@/components/dashboard/hour-banks/UsageBar";
import type { HourBankDetail as Detail, HourBankEntry, HourBankPeriod } from "@/types/hour-banks";

const LINK = "text-[color:var(--p-brand-text)] hover:underline";

const periodExport = (currency: string): ExportColumn<HourBankPeriod>[] => [
  { label: "Periodo", value: (p) => p.period, width: 12, kind: "center" },
  { label: "Desde", value: (p) => shortDate(p.period_start), width: 14, kind: "center" },
  { label: "Hasta", value: (p) => shortDate(p.period_end), width: 14, kind: "center" },
  { label: "Incluidas (h)", value: (p) => p.hours_included, width: 12, kind: "number" },
  { label: "Arrastradas (h)", value: (p) => p.hours_rolled_in, width: 12, kind: "number" },
  { label: "Usadas (h)", value: (p) => p.hours_used, width: 12, kind: "number" },
  { label: "Exceso (h)", value: (p) => p.overage_hours, width: 12, kind: "number" },
  { label: "Monto del exceso", value: (p) => p.overage_amount, width: 14, kind: "money", currency: () => currency },
  { label: "Al siguiente (h)", value: (p) => p.hours_rolled_out, width: 12, kind: "number" },
  { label: "Estado", value: (p) => p.status_label, width: 12, kind: "status", tone: (p) => (p.status === "OPEN" ? "info" : "neutral") },
];

const ENTRY_EXPORT: ExportColumn<HourBankEntry>[] = [
  { label: "Fecha", value: (e) => shortDate(e.date), width: 14, kind: "center" },
  { label: "Trabajo", value: (e) => e.work ?? "", width: 36 },
  { label: "Persona", value: (e) => e.person ?? "", width: 24 },
  { label: "Horas", value: (e) => e.hours, width: 10, kind: "number" },
  { label: "Descripción", value: (e) => e.description ?? "", width: 50 },
];

/** Pie de una tabla de la ficha: exporta sus filas (no se paginan). */
function TableFoot<T>({
  file, title, columns, rows, context, toast,
}: { file: string; title: string; columns: ExportColumn<T>[]; rows: T[]; context: string; toast: Toast }) {
  const [busy, setBusy] = useState(false);
  if (!rows.length) return null;

  async function run(format: "xlsx" | "csv") {
    setBusy(true);
    try {
      await recordExport("hour_banks", format, rows.length, false, context);
      if (format === "xlsx") await exportXlsx(file, title, columns, rows);
      else exportCsv(file, columns, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
      <ExportButtons permission="hour_banks.export" total={rows.length} busy={busy} onExport={run} />
      <span className="app-muted text-xs">{rows.length} {rows.length === 1 ? "registro" : "registros"}</span>
    </div>
  );
}

/** Ficha de la bolsa: periodo actual, condiciones, periodos, horas consumidas e historial. */
export default function HourBankDetail() {
  const { id } = useParams<{ id: string }>();
  const { toast, toasts } = useToasts();
  const [bank, setBank] = useState<Detail | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [modal, setModal] = useState<"edit" | "ACTIVE" | "SUSPENDED" | "CLOSED" | null>(null);
  const [closing, setClosing] = useState<HourBankPeriod | null>(null);

  // Periodo cuyas horas se ven (por defecto, el actual) y sus horas si es otro.
  const [picked, setPicked] = useState<string | null>(null);
  const [pickedEntries, setPickedEntries] = useState<{ period: string; rows: HourBankEntry[] } | null>(null);
  const [entriesError, setEntriesError] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/hour-banks/${id}`)
      .then((next) => {
        if (cancelled) return;
        setBank(next);
        setError("");
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "La bolsa de horas no existe." : "No se pudo cargar la bolsa de horas.");
      });
    return () => { cancelled = true; };
  }, [id, reload]);

  const currentId = bank?.current?.id ?? null;
  const shownPeriod = picked ?? currentId ?? bank?.periods[0]?.id ?? null;
  const usesDetailEntries = shownPeriod !== null && shownPeriod === currentId;

  useEffect(() => {
    if (!bank || !shownPeriod || shownPeriod === currentId) return;
    let cancelled = false;
    apiFetch<{ data: HourBankEntry[] }>(`/v1/hour-banks/${bank.id}/periods/${shownPeriod}/entries`)
      .then((response) => {
        if (cancelled) return;
        setPickedEntries({ period: shownPeriod, rows: response.data });
        setEntriesError(false);
      })
      .catch(() => { if (!cancelled) setEntriesError(true); });
    return () => { cancelled = true; };
  }, [bank, shownPeriod, currentId, reload]);

  const back = (
    <Link href="/hour-banks" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Bolsas de horas
    </Link>
  );

  if (error) {
    return (
      <Screen>
        {back}
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
        {toasts}
      </Screen>
    );
  }

  if (!bank) {
    return (
      <Screen>
        {back}
        <Card><div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>
        {toasts}
      </Screen>
    );
  }

  const [statusLabel, statusTone] = stateOf(HOUR_BANK_STATES, bank.status);
  const closed = bank.status === "CLOSED";
  const current = bank.current;
  const currentPeriod = bank.periods.find((p) => p.id === current?.id) ?? null;
  const shown = bank.periods.find((p) => p.id === shownPeriod) ?? null;
  const entries = usesDetailEntries ? bank.entries : pickedEntries?.period === shownPeriod ? pickedEntries.rows : null;
  const eventLink = (p: HourBankPeriod) => `/billable-events?search=${encodeURIComponent(`Horas adicionales · ${bank.service.name} · periodo ${p.period}`)}`;

  const closeButton = (p: HourBankPeriod, size: "sm" | "md" = "sm") => {
    const ended = periodEnded(p.period_end);
    return (
      <Btn
        size={size} variant="secondary" permission="hour_banks.approve" disabled={!ended}
        title={ended ? undefined : "El periodo aún no termina"}
        onClick={(event) => { event.stopPropagation(); setClosing(p); }}
      >
        <Lock size={size === "sm" ? 13 : 15} />
        <span>Cerrar periodo</span>
      </Btn>
    );
  };

  const periodCols: Column<HourBankPeriod>[] = [
    {
      label: "Periodo",
      render: (p) => (
        <div className="min-w-[110px]">
          <span className="inline-flex items-center gap-1.5">
            <strong className="font-semibold">{p.period}</strong>
            {p.id === shownPeriod && <Chip tone="accent">Viendo</Chip>}
          </span>
          <small className="app-muted block whitespace-nowrap text-xs">{shortDate(p.period_start)} – {shortDate(p.period_end)}</small>
        </div>
      ),
    },
    {
      label: "Horas", num: true,
      render: (p) => (
        <div className="whitespace-nowrap" title={pctText(p.pct)}>
          {hours(p.hours_used)} de {hours(p.available)} h
          <small className="app-muted block text-xs">{hours(p.hours_included)} incl.{p.hours_rolled_in > 0 ? ` + ${hours(p.hours_rolled_in)} arrastr.` : ""}</small>
        </div>
      ),
    },
    {
      label: "Exceso", num: true,
      render: (p) => (
        <div className="whitespace-nowrap">
          {p.overage_hours > 0 ? (
            <span className="text-[color:var(--p-danger-text)]">{hours(p.overage_hours)} h · {money(p.overage_amount, bank.currency)}</span>
          ) : <span className="app-muted">—</span>}
          {p.status === "CLOSED" && p.hours_rolled_out > 0 && <small className="app-muted block text-xs">{hours(p.hours_rolled_out)} h al siguiente</small>}
        </div>
      ),
    },
    {
      label: "Estado",
      render: (p) => (
        <div className="flex flex-wrap items-center gap-1.5">
          <Badge tone={p.status === "OPEN" ? "info" : "neutral"}>{p.status_label}</Badge>
          {p.status === "CLOSED" && p.billable_event_id && (
            <Link href={eventLink(p)} onClick={(event) => event.stopPropagation()} className={`${LINK} text-xs font-medium`}>
              {p.event_status === "INVOICED" ? "Facturado" : p.event_status === "CANCELLED" ? "Evento anulado" : "Por facturar"}
            </Link>
          )}
          {p.status === "OPEN" && p.id !== current?.id && closeButton(p)}
        </div>
      ),
    },
  ];

  const entryCols: Column<HourBankEntry>[] = [
    { label: "Fecha", render: (e) => <span className="whitespace-nowrap">{shortDate(e.date)}</span> },
    { label: "Trabajo", render: (e) => <span className="block min-w-[140px] max-w-[260px]">{e.work ?? <span className="app-muted">—</span>}</span> },
    { label: "Persona", render: (e) => e.person ?? <span className="app-muted">—</span> },
    { label: "Horas", num: true, render: (e) => hours(e.hours) },
    { label: "Descripción", render: (e) => <span className="block min-w-[140px] max-w-[320px]">{e.description ?? <span className="app-muted">—</span>}</span> },
  ];

  const overageMoney = current ? money(current.overage * bank.overage_rate, bank.currency) : "";

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={`${bank.code} · ${bank.service.name}`}
        sub={
          <span className="inline-flex flex-wrap items-center gap-1.5">
            <Badge tone={statusTone}>{statusLabel}</Badge>
            {current?.alert && !closed && <Badge tone={current.pct > 100 ? "danger" : "warning"}>{current.pct > 100 ? "Con exceso" : "En alerta"}</Badge>}
            <span>{bank.customer.name ?? "—"} ·</span>
            <Link href={`/contracts/${bank.contract.id}`} className={LINK}>{bank.contract.number}</Link>
          </span>
        }
        actions={
          <>
            <Btn onClick={() => setModal("edit")} permission="hour_banks.manage" disabled={closed} title={closed ? "Una bolsa cerrada no se edita" : undefined}>
              <Pencil size={16} />
              <span>Editar</span>
            </Btn>
            {bank.status === "SUSPENDED" ? (
              <Btn variant="secondary" onClick={() => setModal("ACTIVE")} permission="hour_banks.manage">
                <CirclePlay size={16} />
                <span>Reactivar</span>
              </Btn>
            ) : (
              <Btn variant="secondary" onClick={() => setModal("SUSPENDED")} permission="hour_banks.manage" disabled={closed} title={closed ? "La bolsa está cerrada" : undefined}>
                <CirclePause size={16} />
                <span>Suspender</span>
              </Btn>
            )}
            <Btn variant="danger-ghost" onClick={() => setModal("CLOSED")} permission="hour_banks.manage" disabled={closed} title={closed ? "La bolsa ya está cerrada" : undefined}>
              <Ban size={16} />
              <span>Cerrar bolsa</span>
            </Btn>
          </>
        }
      />

      <SortableBoard
        storageKey="erp.cards.hour-bank-detail"
        className="grid grid-cols-1 gap-x-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]"
        zones={[
          { className: "min-w-0 lg:min-h-24", cards: ["current", "periods", "entries"] },
          { className: "min-w-0 lg:min-h-24", cards: ["conditions", "history"] },
        ]}
        cards={[
          {
            id: "current",
            node: (
              <Card
                title={current ? `Periodo actual · ${current.period}` : "Periodo actual"}
                actions={current && currentPeriod && currentPeriod.status === "OPEN" ? closeButton(currentPeriod) : undefined}
              >
                {current ? (
                  <div className="grid gap-4">
                    <div>
                      <p className="app-muted mb-2 text-[12.5px]">{shortDate(current.period_start)} – {shortDate(current.period_end)}</p>
                      <PeriodBar used={current.hours_used} included={current.hours_included} rolledIn={current.hours_rolled_in} alertPct={bank.alert_pct} />
                    </div>
                    <Kv
                      rows={[
                        ["Incluidas", `${hours(current.hours_included)} h`],
                        ["Arrastradas", `${hours(current.hours_rolled_in)} h`],
                        ["Usadas", `${hours(current.hours_used)} h · ${pctText(current.pct)}`],
                        ["Saldo", `${hours(current.remaining)} h`],
                        [
                          "Exceso estimado",
                          current.overage > 0
                            ? <span key="over" className="font-medium text-[color:var(--p-danger-text)]">{hours(current.overage)} h · {overageMoney}</span>
                            : "—",
                        ],
                        ["Aviso de umbral", current.alert_sent_at ? `Enviado ${dateTime(current.alert_sent_at)}` : "No enviado"],
                        current.status === "CLOSED" ? ["Estado del periodo", "Cerrado"] : null,
                      ]}
                    />
                  </div>
                ) : (
                  <p className="app-muted">{closed ? "La bolsa está cerrada." : "Hoy no hay un periodo en curso (fuera de la vigencia)."}</p>
                )}
              </Card>
            ),
          },
          {
            id: "conditions",
            node: (
              <Card title="Condiciones">
                <Kv
                  rows={[
                    ["Contrato", <Link key="contract" href={`/contracts/${bank.contract.id}`} className={LINK}>{bank.contract.number}</Link>],
                    ["Cliente", bank.customer.name ?? "—"],
                    ["Servicio", bank.service.name],
                    ["Horas por periodo", `${hours(bank.hours_per_period)} h`],
                    ["Frecuencia", bank.frequency_label],
                    ["Arrastre", bank.rollover === "NEXT_PERIOD" ? `${bank.rollover_label} · tope ${hours(bank.max_rollover_hours)} h` : bank.rollover_label],
                    ["Tarifa de la hora adicional", rateText(bank.overage_rate, bank.currency)],
                    ["Umbral de alerta", pctText(bank.alert_pct)],
                    ["Vigencia", `${shortDate(bank.starts_on)} – ${bank.ends_on ? shortDate(bank.ends_on) : "sin fin"}`],
                    bank.status_reason ? [bank.status === "CLOSED" ? "Motivo del cierre" : "Motivo de la suspensión", bank.status_reason] : null,
                    ["Notas", bank.notes ?? "—"],
                  ]}
                />
              </Card>
            ),
          },
          {
            id: "periods",
            node: (
              <Card title="Periodos" flush>
                <div className="pt-2">
                  <DataTable
                    dense cols={periodCols} rows={bank.periods} rowKey={(p) => p.id}
                    onRowClick={(p) => setPicked(p.id)}
                    empty="Sin periodos."
                  />
                </div>
                <TableFoot file={`periodos-${bank.code}`} title={`Periodos de ${bank.code}`} columns={periodExport(bank.currency)} rows={bank.periods} context={`bank=${bank.code}&table=periods`} toast={toast} />
              </Card>
            ),
          },
          {
            id: "entries",
            node: (
              <Card title={shown ? `Horas consumidas · ${shown.period}` : "Horas consumidas"} flush>
                {entriesError && !usesDetailEntries ? (
                  <LoadError text="No se pudieron cargar las horas del periodo." onRetry={() => setReload((n) => n + 1)} />
                ) : (
                  <>
                    <div className="pt-2">
                      <DataTable dense cols={entryCols} rows={entries ?? []} rowKey={(e) => e.id} loading={entries === null && shownPeriod !== null} empty="Sin horas aprobadas en este periodo." />
                    </div>
                    {shown && entries && (
                      <TableFoot file={`horas-${bank.code}-${shown.period}`} title={`Horas de ${bank.code} · ${shown.period}`} columns={ENTRY_EXPORT} rows={entries} context={`bank=${bank.code}&period=${shown.period}`} toast={toast} />
                    )}
                  </>
                )}
              </Card>
            ),
          },
          {
            id: "history",
            node: (
              <Card title="Historial">
                <Timeline
                  items={(bank.history ?? []).map((entry, index) => ({
                    key: `${entry.at}-${index}`,
                    head: <span className="font-medium">{hourBankHistoryLabel(entry.action)}</span>,
                    meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                    note: (entry.metadata?.reason ?? entry.metadata?.note ?? null) as string | null,
                  }))}
                />
              </Card>
            ),
          },
        ]}
      />

      {modal === "edit" && (
        <HourBankFormModal
          bank={bank}
          toast={toast}
          onClose={() => {
            setModal(null);
            setReload((n) => n + 1);
          }}
          onSaved={() => {
            setModal(null);
            toast("Bolsa actualizada", "success", "Los cambios rigen desde el próximo periodo.");
            setReload((n) => n + 1);
          }}
        />
      )}
      {(modal === "ACTIVE" || modal === "SUSPENDED" || modal === "CLOSED") && (
        <HourBankTransitionModal
          bank={bank}
          to={modal}
          toast={toast}
          onClose={() => {
            setModal(null);
            setReload((n) => n + 1);
          }}
          onDone={(_, message) => {
            setModal(null);
            toast(message);
            setReload((n) => n + 1);
          }}
        />
      )}
      {closing && (
        <ClosePeriodModal
          bank={bank}
          period={closing}
          toast={toast}
          onClose={() => setClosing(null)}
          onDone={() => {
            setClosing(null);
            toast(`Periodo ${closing.period} cerrado`);
            setReload((n) => n + 1);
          }}
        />
      )}
      {toasts}
    </Screen>
  );
}
