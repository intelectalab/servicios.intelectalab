"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Pencil, SlidersHorizontal } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { dateTime } from "@/lib/crm";
import { inventoryHistoryLabel, qty, unitCost } from "@/lib/inventory";
import { Badge, Btn, Card, Chip, DataTable, Kv, LoadError, PageHead, Screen, Timeline, useToasts, type Column } from "@/components/ui/proto";
import { SortableBoard } from "@/components/ui/sortable-cards";
import { ItemFormModal, MovementModal } from "@/components/dashboard/inventory/InventoryModals";
import { KardexTable } from "@/components/dashboard/inventory/KardexTable";
import type { ItemDetail as Detail, ItemStock } from "@/types/inventory";

/** Ficha del artículo: stock por almacén, kárdex, compras en camino, datos e historial. */
export default function ItemDetail() {
  const { id } = useParams<{ id: string }>();
  const { toast, toasts } = useToasts();
  const [item, setItem] = useState<Detail | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [modal, setModal] = useState<"edit" | "move" | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/inventory/items/${id}`)
      .then((next) => { if (!cancelled) { setItem(next); setError(""); } })
      .catch((err) => { if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "El artículo no existe." : "No se pudo cargar el artículo."); });
    return () => { cancelled = true; };
  }, [id, reload]);

  const refresh = () => setReload((n) => n + 1);
  const back = (
    <Link href="/inventory/items" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Artículos
    </Link>
  );

  if (error || !item) {
    return (
      <Screen>
        {back}
        <Card>{error ? <LoadError text={error} onRetry={refresh} /> : <div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" />}</Card>
        {toasts}
      </Screen>
    );
  }

  const stockCols: Column<ItemStock>[] = [
    {
      label: "Almacén",
      render: (s) => (
        <div className="min-w-[150px]">
          <strong className="font-semibold">{s.warehouse.code}</strong> {s.warehouse.name}
          <small className="app-muted block text-xs">{s.warehouse.kind_label}{s.warehouse.custodian ? ` · ${s.warehouse.custodian}` : ""}</small>
        </div>
      ),
    },
    {
      label: "Stock", num: true,
      render: (s) => (
        <div className="whitespace-nowrap tabular-nums">
          <strong className={`font-semibold ${s.low ? "text-[color:var(--p-warning-text)]" : ""}`}>{qty(s.quantity)} {item.unit}</strong>
          {s.low && <small className="block text-xs text-[color:var(--p-warning-text)]">bajo mínimo</small>}
        </div>
      ),
    },
    { label: "Costo promedio", num: true, render: (s) => unitCost(s.avg_cost) },
    { label: "Valor", num: true, render: (s) => <span className="tabular-nums">{money(s.value)}</span> },
  ];

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={`${item.code} · ${item.name}`}
        sub={
          <span className="inline-flex flex-wrap items-center gap-1.5">
            {item.active ? <Badge tone="success">Activo</Badge> : <Badge tone="muted">Inactivo</Badge>}
            {item.low_stock && <Badge tone="warning">Bajo mínimo</Badge>}
            <span>{item.kind_label} · {item.unit_label} ({item.unit})</span>
          </span>
        }
        actions={
          <>
            <Btn onClick={() => setModal("edit")} permission="inventory.manage"><Pencil size={16} /><span>Editar</span></Btn>
            <Btn variant="secondary" onClick={() => setModal("move")} permission="inventory.create" disabled={!item.active || !item.track_stock}>
              <SlidersHorizontal size={16} />
              <span>Ajuste o saldo inicial</span>
            </Btn>
          </>
        }
      />

      <SortableBoard
        storageKey="erp.cards.inventory-item"
        className="grid grid-cols-1 gap-x-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]"
        zones={[
          { className: "min-w-0 lg:min-h-24", cards: ["stock", "purchases"] },
          { className: "min-w-0 lg:min-h-24", cards: ["data", "history"] },
        ]}
        cards={[
          {
            id: "stock",
            node: (
              <Card title="Stock por almacén" flush>
                <div className="flex flex-wrap gap-x-6 gap-y-1 px-5 pb-3 pt-1 text-[13px]">
                  <span>Total: <strong className="font-semibold tabular-nums">{qty(item.stock_qty)} {item.unit}</strong></span>
                  <span>Valor: <strong className="font-semibold tabular-nums">{money(item.stock_value)}</strong></span>
                  <span>Promedio: <strong className="font-semibold tabular-nums">{item.avg_cost !== null ? unitCost(item.avg_cost) : "—"}</strong></span>
                </div>
                <DataTable cols={stockCols} rows={item.stock} rowKey={(s) => s.warehouse.id} empty="Aún sin stock en tus almacenes." />
              </Card>
            ),
          },
          {
            id: "data",
            node: (
              <Card title="Datos">
                <Kv
                  rows={[
                    ["Código", item.code],
                    ["Tipo", item.kind_label],
                    ["Unidad", `${item.unit_label} (${item.unit})`],
                    ["Stock mínimo", item.min_stock ? `${qty(item.min_stock)} ${item.unit}` : "Sin mínimo"],
                    ["Cantidad a reponer", item.reorder_qty ? `${qty(item.reorder_qty)} ${item.unit}` : "—"],
                    ["Costo de referencia", `${money(item.default_cost)} sin IGV`],
                    ["Cuenta contable", item.account_label],
                    ["Código de barras", item.barcode ?? "—"],
                    item.description ? ["Descripción", item.description] : null,
                  ]}
                />
              </Card>
            ),
          },
          {
            id: "purchases",
            node: (
              <Card title="Compras en camino">
                {item.purchase_orders.length ? (
                  <ul className="grid gap-2 text-[13px]">
                    {item.purchase_orders.map((o) => (
                      <li key={o.id} className="flex items-center justify-between gap-2">
                        <Link href={`/purchase-orders/${o.id}`} className="text-[color:var(--p-brand-text)] hover:underline">{o.number}</Link>
                        <Chip tone="info">Por recibir {qty(o.pending)} {item.unit}</Chip>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="app-muted text-[13px]">Sin órdenes de compra aprobadas pendientes de recibir.</p>
                )}
              </Card>
            ),
          },
          {
            id: "history",
            node: (
              <Card title="Historial">
                <Timeline
                  items={item.history.map((entry, index) => ({
                    key: `${entry.at}-${index}`,
                    head: <span className="font-medium">{inventoryHistoryLabel(entry.action)}</span>,
                    meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                    note: (entry.metadata?.note ?? null) as string | null,
                  }))}
                />
              </Card>
            ),
          },
        ]}
      />

      {/* El kárdex necesita todo el ancho: sus columnas (entrada, salida, costo, saldo) no caben en media tarjeta. */}
      <KardexTable title="Kárdex" query={`item_id=${item.id}`} toast={toast} reload={reload} hideItem />

      {modal === "edit" && (
        <ItemFormModal item={item} toast={toast} onClose={() => { setModal(null); refresh(); }} onSaved={() => { setModal(null); toast("Artículo actualizado"); refresh(); }} />
      )}
      {modal === "move" && (
        <MovementModal itemId={item.id} toast={toast} onClose={() => setModal(null)} onDone={(m) => { setModal(null); toast(`${m.type_label} registrado`, "success", `${m.number} · saldo ${qty(m.balance_after)} ${item.unit}`); refresh(); }} />
      )}
      {toasts}
    </Screen>
  );
}
