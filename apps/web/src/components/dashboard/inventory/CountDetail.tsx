"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Ban, CheckCheck, Play, Save, ScanBarcode, Send, Undo2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { COUNT_STATES, inventoryHistoryLabel, qty, unitCost } from "@/lib/inventory";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, DataTable, ExportButtons, INPUT, Kv, LoadError, Notice, PageHead, Screen, StateTrack, Timeline, useToasts, type Column } from "@/components/ui/proto";
import { ReasonModal } from "@/components/dashboard/inventory/InventoryModals";
import type { CountDetail as Detail, CountLine } from "@/types/inventory";

const EXPORT_COLUMNS: ExportColumn<CountLine>[] = [
  { label: "Código", value: (l) => l.item.code, width: 14, kind: "center" },
  { label: "Artículo", value: (l) => l.item.name, width: 32 },
  { label: "Unidad", value: (l) => l.item.unit, width: 10, kind: "center" },
  { label: "Sistema", value: (l) => l.system_qty, width: 12, kind: "number" },
  { label: "Contado", value: (l) => l.counted_qty ?? "", width: 12, kind: "number" },
  { label: "Diferencia", value: (l) => l.difference ?? "", width: 12, kind: "number" },
  { label: "Costo unitario", value: (l) => l.unit_cost, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Diferencia valorizada", value: (l) => l.difference_value ?? "", width: 16, kind: "money", currency: () => "PEN" },
  { label: "Contó", value: (l) => l.counted_by ?? "", width: 20 },
];

const ORDER = ["DRAFT", "COUNTING", "SUBMITTED", "APPROVED"];

/** Ficha de la toma: conteo por artículo (con lector de código de barras), diferencias valorizadas y aprobación por otra persona. */
export default function CountDetail() {
  const { id } = useParams<{ id: string }>();
  const { toast, toasts } = useToasts();
  const [count, setCount] = useState<Detail | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [draft, setDraft] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [cancelling, setCancelling] = useState(false);
  const [scan, setScan] = useState("");
  const [exporting, setExporting] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/inventory/counts/${id}`)
      .then((next) => {
        if (cancelled) return;
        setCount(next);
        setDraft(Object.fromEntries(next.lines.map((l) => [l.id, l.counted_qty === null ? "" : String(l.counted_qty)])));
        setError("");
      })
      .catch((err) => { if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "La toma no existe." : "No se pudo cargar la toma."); });
    return () => { cancelled = true; };
  }, [id, reload]);

  const dirty = useMemo(() => Boolean(count?.lines.some((l) => (draft[l.id] ?? "") !== (l.counted_qty === null ? "" : String(l.counted_qty)))), [count, draft]);

  const refresh = () => setReload((n) => n + 1);
  const back = (
    <Link href="/inventory/counts" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Tomas de inventario
    </Link>
  );

  if (error || !count) {
    return (
      <Screen>
        {back}
        <Card>{error ? <LoadError text={error} onRetry={refresh} /> : <div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" />}</Card>
        {toasts}
      </Screen>
    );
  }

  const counting = count.status === "COUNTING";

  async function saveLines(silent = false): Promise<boolean> {
    if (!dirty) return true;
    setBusy(true);
    try {
      const next = await apiFetch<Detail>(`/v1/inventory/counts/${count!.id}/lines`, {
        method: "PUT",
        body: JSON.stringify({ lines: count!.lines.map((l) => ({ id: l.id, counted_qty: draft[l.id] === "" || draft[l.id] === undefined ? null : Number(draft[l.id]) })) }),
      });
      setCount(next);
      if (!silent) toast("Conteo guardado");
      return true;
    } catch (err) {
      toast(firstError(err, "No se pudo guardar el conteo."), "danger");
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function transition(to: string, reason?: string) {
    if (to === "SUBMITTED" && !(await saveLines(true))) return;
    setBusy(true);
    try {
      const next = await apiFetch<Detail>(`/v1/inventory/counts/${count!.id}/transitions`, { method: "POST", body: JSON.stringify({ to, reason: reason ?? null }) });
      setCount(next);
      setDraft(Object.fromEntries(next.lines.map((l) => [l.id, l.counted_qty === null ? "" : String(l.counted_qty)])));
      setCancelling(false);
      toast({ COUNTING: count!.status === "DRAFT" ? "Conteo iniciado" : "Devuelta a conteo", SUBMITTED: "Enviada a aprobación", APPROVED: "Toma aprobada", CANCELLED: "Toma anulada" }[to] ?? "Listo",
        "success", to === "APPROVED" ? (next.diff_count ? "Cada diferencia quedó como ajuste, con su asiento." : "No había diferencias.") : undefined);
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar la toma."), "danger");
      refresh();
    } finally {
      setBusy(false);
    }
  }

  // Lector: cada lectura suma 1 al artículo leído.
  function scanned() {
    const value = scan.trim();
    setScan("");
    if (!value) return;
    const line = count!.lines.find((l) => l.item.barcode === value || l.item.code.toLowerCase() === value.toLowerCase());
    if (!line) { toast(`${value} no está en esta toma.`, "warning"); return; }
    setDraft((current) => ({ ...current, [line.id]: String((Number(current[line.id]) || 0) + 1) }));
  }

  async function runExport(format: "xlsx" | "csv") {
    setExporting(true);
    try {
      await recordExport("inventory", format, count!.lines.length, false, `count=${count!.number}`);
      if (format === "xlsx") await exportXlsx(`toma-${count!.number}`, `Toma ${count!.number} · ${count!.warehouse.label}`, EXPORT_COLUMNS, count!.lines);
      else exportCsv(`toma-${count!.number}`, EXPORT_COLUMNS, count!.lines);
      toast(`${count!.lines.length} filas exportadas`);
    } catch {
      toast("No se pudo exportar la toma.", "danger");
    } finally {
      setExporting(false);
    }
  }

  const [label, tone] = stateOf(COUNT_STATES, count.status);
  const pending = count.lines.filter((l) => (draft[l.id] ?? "") === "").length;
  const cols: Column<CountLine>[] = [
    { label: "Artículo", render: (l) => <div className="min-w-[180px] max-w-[300px]"><strong className="font-semibold">{l.item.code}</strong> <span>{l.item.name}</span>{l.item.barcode && <small className="app-muted block text-xs">{l.item.barcode}</small>}</div> },
    { label: "Sistema", num: true, render: (l) => <span className="whitespace-nowrap tabular-nums">{qty(l.system_qty)} {l.item.unit}</span> },
    {
      label: "Contado", num: true,
      render: (l) => (counting ? (
        <input type="number" className={`${INPUT} h-9 w-[110px] text-right`} aria-label={`Contado de ${l.item.code}`} min={0} step="any" value={draft[l.id] ?? ""}
          onChange={(e) => setDraft((current) => ({ ...current, [l.id]: e.target.value }))} onClick={(e) => e.stopPropagation()} />
      ) : l.counted_qty === null ? <span className="app-muted">—</span> : <span className="tabular-nums">{qty(l.counted_qty)}</span>),
    },
    {
      label: "Diferencia", num: true,
      render: (l) => {
        const counted = counting ? (draft[l.id] === "" ? null : Number(draft[l.id])) : l.counted_qty;
        if (counted === null || Number.isNaN(counted)) return <span className="app-muted">—</span>;
        const diff = Math.round((counted - l.system_qty) * 1000) / 1000;
        if (!diff) return <span className="app-muted">0</span>;
        return (
          <div className={`whitespace-nowrap tabular-nums ${diff < 0 ? "text-[color:var(--p-danger-text)]" : "text-[color:var(--p-success)]"}`}>
            {diff > 0 ? "+" : ""}{qty(diff)}
            <small className="block text-xs">{money(diff * l.unit_cost)}</small>
          </div>
        );
      },
    },
    { label: "Costo", num: true, render: (l) => unitCost(l.unit_cost) },
  ];

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={`Toma ${count.number}`}
        sub={<span className="inline-flex flex-wrap items-center gap-1.5"><Badge tone={tone}>{label}</Badge><span>{count.warehouse.label}</span></span>}
        actions={
          <>
            {count.status === "DRAFT" && <Btn onClick={() => transition("COUNTING")} permission="inventory.manage" disabled={busy}><Play size={16} /><span>Iniciar conteo</span></Btn>}
            {counting && (
              <>
                <Btn variant="secondary" onClick={() => saveLines()} permission="inventory.manage" disabled={busy || !dirty}><Save size={16} /><span>Guardar conteo</span></Btn>
                <Btn onClick={() => transition("SUBMITTED")} permission="inventory.manage" disabled={busy || pending > 0} title={pending ? `Falta contar ${pending} artículo(s)` : undefined}><Send size={16} /><span>Enviar a aprobación</span></Btn>
              </>
            )}
            {count.status === "SUBMITTED" && (
              <>
                <Btn onClick={() => transition("APPROVED")} permission="inventory.approve" disabled={busy || !count.can_approve}
                  title={count.own ? "Quien creó la toma no la aprueba: debe aprobarla otra persona" : undefined}>
                  <CheckCheck size={16} /><span>Aprobar y ajustar</span>
                </Btn>
                <Btn variant="secondary" onClick={() => transition("COUNTING")} permission="inventory.manage" disabled={busy}><Undo2 size={16} /><span>Devolver a conteo</span></Btn>
              </>
            )}
            {(count.status === "DRAFT" || counting) && <Btn variant="danger-ghost" onClick={() => setCancelling(true)} permission="inventory.manage" disabled={busy}><Ban size={16} /><span>Anular</span></Btn>}
          </>
        }
      />
      {count.status !== "CANCELLED" && <div className="mb-4"><StateTrack states={COUNT_STATES.filter(([key]) => key !== "CANCELLED")} current={count.status} visited={ORDER.slice(0, ORDER.indexOf(count.status))} /></div>}
      {count.status === "SUBMITTED" && count.own && <Notice>Tú creaste esta toma: la aprueba otra persona con permiso de aprobar.</Notice>}
      <div className="grid gap-x-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div className="min-w-0">
          <Card title="Conteo por artículo" flush>
            {count.status === "DRAFT" ? (
              <p className="app-muted p-5 text-[13px]">Al iniciar el conteo se congela lo que dice el sistema de cada artículo del almacén.</p>
            ) : (
              <>
                {counting && (
                  <div className="flex flex-wrap items-center gap-2 px-5 pb-3 pt-1">
                    <div className="relative min-w-[240px] flex-1">
                      <ScanBarcode size={16} className="app-muted pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2" />
                      <input className={`${INPUT} pl-8`} value={scan} onChange={(e) => setScan(e.target.value)} placeholder="Lector: escanea un artículo (suma 1)"
                        onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); scanned(); } }} aria-label="Código de barras" />
                    </div>
                    <span className="app-muted text-[12.5px]">{pending ? `Faltan ${pending} de ${count.lines.length}` : "Todo contado"}</span>
                  </div>
                )}
                <DataTable cols={cols} rows={count.lines} rowKey={(l) => l.id} empty="El almacén no tenía artículos." />
                {count.lines.length > 0 && (
                  <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
                    <ExportButtons permission="inventory.export" total={count.lines.length} busy={exporting} onExport={runExport} />
                    <span className="app-muted text-xs">{count.lines.length} artículos</span>
                  </div>
                )}
              </>
            )}
          </Card>
        </div>
        <div className="min-w-0">
          <Card title="Resumen">
            <Kv
              rows={[
                ["Almacén", count.warehouse.label],
                ["Creó", `${count.created_by ?? "—"} · ${shortDate(count.created_at)}`],
                count.started_at ? ["Conteo iniciado", dateTime(count.started_at)] : null,
                count.lines_count ? ["Contados", `${count.counted_count} de ${count.lines_count}`] : null,
                count.counted_count ? ["Con diferencia", `${count.diff_count} · ${money(count.diff_value)}`] : null,
                count.approved_at ? ["Aprobó", `${count.approved_by ?? "—"} · ${dateTime(count.approved_at)}`] : null,
                count.journal_entry ? ["Asiento", <Link key="je" href={`/journal?search=${count.journal_entry.entry_number}`} className="text-[color:var(--p-brand-text)] hover:underline">{count.journal_entry.entry_number}</Link>] : null,
                count.note ? ["Nota", count.note] : null,
              ]}
            />
            {count.cancel_reason && <div className="mt-3"><Notice>Anulada: {count.cancel_reason}</Notice></div>}
          </Card>
          <Card title="Historial">
            <Timeline
              items={count.history.map((entry, index) => ({
                key: `${entry.at}-${index}`,
                head: <span className="font-medium">{inventoryHistoryLabel(entry.action)}</span>,
                meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                note: (entry.metadata?.note ?? null) as string | null,
              }))}
            />
          </Card>
        </div>
      </div>
      {cancelling && <ReasonModal title={`Anular ${count.number}`} label="Motivo de la anulación" action="Anular toma" onClose={() => setCancelling(false)} onConfirm={(reason) => transition("CANCELLED", reason)} />}
      {toasts}
    </Screen>
  );
}
