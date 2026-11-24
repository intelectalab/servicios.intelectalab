"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Plus, Undo2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { useAccess } from "@/lib/access-context";
import { qty, unitCost } from "@/lib/inventory";
import { Btn, Card, DataTable, type Column } from "@/components/ui/proto";
import { ConsumeModal, ReturnModal, type Toast } from "@/components/dashboard/inventory/InventoryModals";
import type { MaterialRow, Materials } from "@/types/inventory";

/**
 * Materiales usados en una OT o un proyecto (RN-INV-05): cada consumo descuenta del almacén y deja
 * su costo aprobado; una devolución revierte las dos cosas. Sin el módulo Inventario o sin permiso
 * de verlo, la tarjeta no aparece.
 */
export function MaterialsCard({ workOrderId, projectId, label, toast, onChanged }: {
  workOrderId?: string; projectId?: string; label: string; toast: Toast; onChanged?: () => void;
}) {
  const { can } = useAccess();
  const [data, setData] = useState<Materials | null>(null);
  const [hidden, setHidden] = useState(false);
  const [reload, setReload] = useState(0);
  const [consuming, setConsuming] = useState(false);
  const [returning, setReturning] = useState<MaterialRow | null>(null);
  const visible = can("inventory.view");
  const query = workOrderId ? `work_order_id=${workOrderId}` : `project_id=${projectId}`;

  useEffect(() => {
    if (!visible) return;
    let cancelled = false;
    apiFetch<Materials>(`/v1/inventory/materials?${query}`)
      .then((next) => { if (!cancelled) setData(next); })
      .catch((err) => { if (!cancelled && err instanceof ApiError && (err.status === 403 || err.status === 404)) setHidden(true); });
    return () => { cancelled = true; };
  }, [query, reload, visible]);

  if (!visible || hidden) return null;

  const done = () => { setReload((n) => n + 1); onChanged?.(); };
  const cols: Column<MaterialRow>[] = [
    {
      label: "Material",
      render: (m) => (
        <div className="min-w-[150px] max-w-[260px]">
          <Link href={`/inventory/items/${m.item.id}`} className="font-semibold text-[color:var(--p-brand-text)] hover:underline">{m.item.code}</Link> <span>{m.item.name}</span>
          <small className="app-muted block text-xs">{shortDate(m.moved_at)} · {m.warehouse.code}{m.user ? ` · ${m.user}` : ""}</small>
        </div>
      ),
    },
    {
      label: "Cantidad", num: true,
      render: (m) => (
        <div className="whitespace-nowrap tabular-nums">
          {qty(m.quantity)} {m.item.unit}
          {m.returned > 0 && <small className="app-muted block text-xs">devuelto {qty(m.returned)}</small>}
        </div>
      ),
    },
    { label: "Costo", num: true, render: (m) => <div className="whitespace-nowrap tabular-nums">{money(m.net_cost)}<small className="app-muted block text-xs">{unitCost(m.unit_cost)} c/u</small></div> },
    {
      label: "",
      render: (m) => (m.can_return ? (
        <Btn variant="ghost" size="sm" permission="inventory.create" onClick={() => setReturning(m)} aria-label={`Devolver ${m.item.code}`} title="Devolver al almacén">
          <Undo2 size={15} />
        </Btn>
      ) : null),
    },
  ];

  return (
    <>
      <Card
        title="Materiales"
        flush
        actions={
          <Btn size="sm" variant="secondary" permission="inventory.create" onClick={() => setConsuming(true)} disabled={!data || data.locked}
            title={data?.locked ? "Ya no registra materiales (anulado o terminado)" : undefined}>
            <Plus size={15} /><span>Registrar material</span>
          </Btn>
        }
      >
        <DataTable cols={cols} rows={data?.data ?? []} rowKey={(m) => m.id} loading={!data} empty="Aún no se usaron materiales del almacén." dense />
        {data && data.data.length > 0 && (
          <div className="flex items-center justify-between gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5 text-[13px]">
            <span className="app-muted">Costo de materiales (ya aprobado)</span>
            <strong className="font-semibold tabular-nums">{money(data.total)}</strong>
          </div>
        )}
      </Card>
      {consuming && (
        <ConsumeModal target={{ work_order_id: workOrderId, project_id: projectId, label }} toast={toast} onClose={() => setConsuming(false)}
          onDone={() => { setConsuming(false); toast("Material registrado", "success", "Salió del almacén y su costo quedó aprobado."); done(); }} />
      )}
      {returning && (
        <ReturnModal movement={returning} toast={toast} onClose={() => setReturning(null)}
          onDone={() => { setReturning(null); toast("Devolución registrada", "success", "Volvió al almacén y el costo bajó en lo devuelto."); done(); }} />
      )}
    </>
  );
}
