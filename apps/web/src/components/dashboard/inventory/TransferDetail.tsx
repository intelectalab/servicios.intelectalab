"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Ban, PackageCheck, Pencil, Truck } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { TRANSFER_STATES, inventoryHistoryLabel, qty, unitCost } from "@/lib/inventory";
import { Badge, Btn, Card, DataTable, Kv, LoadError, Notice, PageHead, Screen, StateTrack, Timeline, useToasts, type Column } from "@/components/ui/proto";
import { ReasonModal, ReceiveTransferModal, TransferFormModal } from "@/components/dashboard/inventory/InventoryModals";
import { KardexTable } from "@/components/dashboard/inventory/KardexTable";
import type { TransferDetail as Detail, TransferLine } from "@/types/inventory";

/** Ficha del traslado: artículos, despacho, recepción con diferencia, movimientos e historial. */
export default function TransferDetail() {
  const { id } = useParams<{ id: string }>();
  const { toast, toasts } = useToasts();
  const [transfer, setTransfer] = useState<Detail | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [modal, setModal] = useState<"edit" | "receive" | "cancel" | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/inventory/transfers/${id}`)
      .then((next) => { if (!cancelled) { setTransfer(next); setError(""); } })
      .catch((err) => { if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "El traslado no existe." : "No se pudo cargar el traslado."); });
    return () => { cancelled = true; };
  }, [id, reload]);

  const refresh = () => setReload((n) => n + 1);
  const back = (
    <Link href="/inventory/transfers" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Traslados
    </Link>
  );

  if (error || !transfer) {
    return (
      <Screen>
        {back}
        <Card>{error ? <LoadError text={error} onRetry={refresh} /> : <div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" />}</Card>
        {toasts}
      </Screen>
    );
  }

  async function transition(to: "IN_TRANSIT" | "CANCELLED", reason?: string) {
    setBusy(true);
    try {
      const next = await apiFetch<Detail>(`/v1/inventory/transfers/${transfer!.id}/transitions`, {
        method: "POST", body: JSON.stringify({ to, reason: reason ?? null }), headers: { "If-Match": String(transfer!.lock_version) },
      });
      setTransfer(next);
      setModal(null);
      toast(to === "IN_TRANSIT" ? "Traslado despachado" : "Traslado anulado", "success", to === "IN_TRANSIT" ? "Ya salió del almacén de origen." : undefined);
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar el traslado."), "danger");
      refresh();
    } finally {
      setBusy(false);
    }
  }

  const [label, tone] = stateOf(TRANSFER_STATES, transfer.status);
  const draft = transfer.status === "DRAFT";
  const short = transfer.lines.some((l) => l.received_quantity !== null && l.received_quantity < l.quantity);
  const lineCols: Column<TransferLine>[] = [
    { label: "Artículo", render: (l) => <div className="min-w-[180px]"><Link href={`/inventory/items/${l.item.id}`} className="font-semibold text-[color:var(--p-brand-text)] hover:underline">{l.item.code}</Link> <span>{l.item.name}</span></div> },
    {
      label: "Enviado", num: true,
      render: (l) => (
        <div className="whitespace-nowrap tabular-nums">
          {qty(l.quantity)} {l.item.unit}
          {draft && <small className={`block text-xs ${l.available < l.quantity ? "text-[color:var(--p-danger-text)]" : "app-muted"}`}>disponible {qty(l.available)}</small>}
        </div>
      ),
    },
    {
      label: "Recibido", num: true,
      render: (l) => (l.received_quantity === null ? <span className="app-muted">—</span> : (
        <span className={`tabular-nums ${l.received_quantity < l.quantity ? "text-[color:var(--p-warning-text)]" : ""}`}>{qty(l.received_quantity)} {l.item.unit}</span>
      )),
    },
    { label: "Costo", num: true, render: (l) => <div className="whitespace-nowrap tabular-nums">{money(l.value)}<small className="app-muted block text-xs">{unitCost(l.unit_cost)} c/u</small></div> },
  ];
  const stockShort = draft && transfer.lines.some((l) => l.available < l.quantity);

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={`Traslado ${transfer.number}`}
        sub={<span className="inline-flex flex-wrap items-center gap-1.5"><Badge tone={tone}>{label}</Badge><span>{transfer.from.label} → {transfer.to.label}</span></span>}
        actions={
          <>
            {draft && (
              <>
                <Btn onClick={() => transition("IN_TRANSIT")} permission="inventory.manage" disabled={busy || !transfer.can_ship || stockShort}
                  title={!transfer.can_ship ? "Despacha quien tiene a su alcance el almacén de origen" : stockShort ? "No hay stock suficiente en el origen" : undefined}>
                  <Truck size={16} /><span>{busy ? "Despachando…" : "Despachar"}</span>
                </Btn>
                <Btn variant="secondary" onClick={() => setModal("edit")} permission="inventory.manage"><Pencil size={16} /><span>Editar</span></Btn>
                <Btn variant="danger-ghost" onClick={() => setModal("cancel")} permission="inventory.manage"><Ban size={16} /><span>Anular</span></Btn>
              </>
            )}
            {transfer.status === "IN_TRANSIT" && (
              <Btn onClick={() => setModal("receive")} permission="inventory.manage" disabled={!transfer.can_receive}
                title={!transfer.can_receive ? "Recibe quien tiene a su alcance el almacén de destino" : undefined}>
                <PackageCheck size={16} /><span>Recibir</span>
              </Btn>
            )}
          </>
        }
      />
      {transfer.status !== "CANCELLED" && (
        <div className="mb-4"><StateTrack states={TRANSFER_STATES.filter(([key]) => key !== "CANCELLED")} current={transfer.status} visited={["DRAFT", "IN_TRANSIT", "RECEIVED"].slice(0, ["DRAFT", "IN_TRANSIT", "RECEIVED"].indexOf(transfer.status))} /></div>
      )}
      {stockShort && <Notice tone="warn">No hay stock suficiente en el almacén de origen para todo lo que se traslada: ajusta las cantidades antes de despachar.</Notice>}
      <div className="grid gap-x-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div className="min-w-0">
          <Card title="Artículos" flush>
            <DataTable cols={lineCols} rows={transfer.lines} rowKey={(l) => l.id} empty="Sin artículos." />
          </Card>
          {transfer.status !== "DRAFT" && <KardexTable title="Movimientos del traslado" query={`transfer_id=${transfer.id}`} toast={toast} reload={reload} />}
        </div>
        <div className="min-w-0">
          <Card title="Datos">
            <Kv
              rows={[
                ["Desde", transfer.from.label],
                ["Hacia", transfer.to.label],
                ["Creado", `${shortDate(transfer.created_at)}${transfer.created_by ? ` · ${transfer.created_by}` : ""}`],
                transfer.shipped_at ? ["Despachado", dateTime(transfer.shipped_at)] : null,
                transfer.received_at ? ["Recibido", dateTime(transfer.received_at)] : null,
                transfer.status !== "DRAFT" ? ["Valor despachado", money(transfer.shipped_value)] : null,
                transfer.note ? ["Nota", transfer.note] : null,
              ]}
            />
            {short && transfer.difference_reason && <div className="mt-3"><Notice tone="warn">Llegó con diferencia: {transfer.difference_reason}. Lo que faltó salió como ajuste en el destino.</Notice></div>}
            {transfer.cancel_reason && <div className="mt-3"><Notice>Anulado: {transfer.cancel_reason}</Notice></div>}
          </Card>
          <Card title="Historial">
            <Timeline
              items={transfer.history.map((entry, index) => ({
                key: `${entry.at}-${index}`,
                head: <span className="font-medium">{inventoryHistoryLabel(entry.action)}</span>,
                meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                note: (entry.metadata?.note ?? null) as string | null,
              }))}
            />
          </Card>
        </div>
      </div>
      {modal === "edit" && (
        <TransferFormModal transfer={transfer} toast={toast} onClose={() => { setModal(null); refresh(); }} onSaved={(t) => { setModal(null); setTransfer(t); toast("Traslado actualizado"); }} />
      )}
      {modal === "receive" && (
        <ReceiveTransferModal transfer={transfer} toast={toast} onClose={() => { setModal(null); refresh(); }}
          onDone={(t) => { setModal(null); setTransfer(t); toast("Traslado recibido", "success", t.difference_reason ? "La diferencia quedó como ajuste." : "Todo llegó completo."); }} />
      )}
      {modal === "cancel" && (
        <ReasonModal title={`Anular ${transfer.number}`} label="Motivo de la anulación" action="Anular traslado" onClose={() => setModal(null)} onConfirm={(reason) => transition("CANCELLED", reason)} />
      )}
      {toasts}
    </Screen>
  );
}
