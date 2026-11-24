"use client";

import { useEffect, useMemo, useState } from "react";
import { Plus, ScanBarcode, Trash2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { fieldErrors, firstError } from "@/lib/crm";
import { ITEM_KINDS, WAREHOUSE_KINDS, qty, unitCost } from "@/lib/inventory";
import { Btn, Field, FormGrid, INPUT, Kv, Modal, Notice } from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type {
  InventoryOptions, Item, ItemDetail, MaterialRow, Movement, TransferDetail, Warehouse, WarehouseOptions,
} from "@/types/inventory";

export type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;

/** Versión del registro que se tenía a la vista: si otra persona lo cambió, la API responde 409. */
const ifMatch = (version: number | undefined) => (version !== undefined ? { "If-Match": String(version) } : undefined);

const num = (value: string) => (value === "" ? null : Number(value));

/** Listas de los formularios de inventario (artículos, almacenes que alcanzo, unidades…). */
export function useInventoryOptions(toast?: Toast) {
  const [options, setOptions] = useState<InventoryOptions | null>(null);
  useEffect(() => {
    let cancelled = false;
    apiFetch<InventoryOptions>("/v1/inventory/items/options")
      .then((next) => { if (!cancelled) setOptions(next); })
      .catch(() => { if (!cancelled) toast?.("No se pudieron cargar las listas del formulario.", "danger"); });
    return () => { cancelled = true; };
  }, [toast]);
  return options;
}

const itemOptions = (options: InventoryOptions | null): [string, string][] => [
  ["", "Seleccionar…"],
  ...(options?.items ?? []).map((item): [string, string] => [item.id, `${item.code} · ${item.name}`]),
];

const warehouseOptions = (options: InventoryOptions | null, onlyActive = true): [string, string][] => [
  ["", "Seleccionar…"],
  ...(options?.warehouses ?? []).filter((w) => !onlyActive || w.active)
    .map((w): [string, string] => [w.id, `${w.code} · ${w.name}${w.kind === "MOBILE" && w.custodian ? ` (${w.custodian})` : ""}`]),
];

/** Lector de código de barras: el lector "escribe" el código y un Enter; se busca el artículo. */
function BarcodeInput({ options, onFound, toast }: { options: InventoryOptions | null; onFound: (itemId: string) => void; toast: Toast }) {
  const [code, setCode] = useState("");
  function find() {
    const value = code.trim();
    if (!value) return;
    const item = options?.items.find((i) => i.barcode === value || i.code.toLowerCase() === value.toLowerCase());
    if (item) onFound(item.id);
    else toast(`No hay un artículo con el código ${value}.`, "warning");
    setCode("");
  }
  return (
    <div className="relative">
      <ScanBarcode size={16} className="app-muted pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2" />
      <input
        className={`${INPUT} pl-8`}
        value={code}
        onChange={(e) => setCode(e.target.value)}
        onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); find(); } }}
        placeholder="Escanea o escribe el código y pulsa Enter"
        aria-label="Código de barras"
      />
    </div>
  );
}

// ------------------------------------------------------------------ Artículo

export function ItemFormModal({ item, onClose, onSaved, toast }: { item?: Item | ItemDetail; onClose: () => void; onSaved: (item: Item) => void; toast: Toast }) {
  const editing = Boolean(item);
  const options = useInventoryOptions(toast);
  const [form, setForm] = useState({
    code: item?.code ?? "", name: item?.name ?? "", kind: item?.kind ?? "", unit: item?.unit ?? "NIU",
    min_stock: item ? String(item.min_stock) : "", reorder_qty: item ? String(item.reorder_qty) : "", default_cost: item ? String(item.default_cost) : "",
    account_code: item?.account_code ?? "", barcode: item?.barcode ?? "", description: item?.description ?? "", active: item?.active ?? true,
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string | boolean) => setForm((current) => ({ ...current, [key]: value }));
  const kind = options?.kinds.find((k) => k.value === form.kind);
  const moved = editing && (item!.stock_qty > 0 || "stock" in item! && (item as ItemDetail).stock.length > 0);

  function pickKind(value: string) {
    const next = options?.kinds.find((k) => k.value === value);
    setForm((current) => ({ ...current, kind: value as Item["kind"], account_code: !current.account_code || options?.kinds.some((k) => k.account === current.account_code) ? next?.account ?? "" : current.account_code }));
  }

  async function save() {
    setBusy(true);
    setErrors({});
    const body: Record<string, unknown> = {
      code: form.code.trim() || null, name: form.name.trim(), kind: form.kind || null, unit: form.unit,
      min_stock: num(form.min_stock) ?? 0, reorder_qty: num(form.reorder_qty) ?? 0, default_cost: num(form.default_cost) ?? 0,
      account_code: form.account_code || null, barcode: form.barcode.trim() || null, description: form.description.trim() || null,
    };
    if (editing) body.active = form.active;
    try {
      const saved = await apiFetch<Item>(editing ? `/v1/inventory/items/${item!.id}` : "/v1/inventory/items", {
        method: editing ? "PATCH" : "POST", body: JSON.stringify(body), headers: editing ? ifMatch(item!.lock_version) : undefined,
      });
      onSaved(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar el artículo."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={editing ? `Editar ${item!.code}` : "Nuevo artículo"}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="inventory.manage">{busy ? "Guardando…" : editing ? "Guardar cambios" : "Registrar artículo"}</Btn>
        </>
      }
    >
      <div className="grid gap-4">
        <FormGrid>
          <Field label="Nombre" required span={2} error={errors.name}>
            <input className={INPUT} value={form.name} onChange={(e) => set("name", e.target.value)} maxLength={200} placeholder="Ej.: Cable THW 14 AWG" />
          </Field>
          <Field label="Código" error={errors.code} hint={editing ? undefined : "En blanco: el siguiente (ART-año-número)."}>
            <input className={INPUT} value={form.code} onChange={(e) => set("code", e.target.value)} maxLength={40} />
          </Field>
          <Field label="Tipo" required error={errors.kind} hint={kind ? `Cuenta ${kind.account}` : undefined}>
            <PickSelect className={INPUT} ariaLabel="Tipo" value={form.kind} onChange={pickKind}
              options={[["", "Seleccionar…"], ...(options?.kinds.map((k): [string, string] => [k.value, k.label]) ?? ITEM_KINDS)]} />
          </Field>
          <Field label="Unidad" required error={errors.unit} hint={moved ? "Con movimientos ya no cambia." : undefined}>
            <PickSelect className={INPUT} ariaLabel="Unidad" searchable value={form.unit} onChange={(value) => set("unit", value)} disabled={moved}
              options={(options?.units ?? [{ value: "NIU", label: "Unidad (NIU)" }]).map((u): [string, string] => [u.value, u.label])} />
          </Field>
          <Field label="Código de barras" error={errors.barcode}>
            <input className={INPUT} value={form.barcode} onChange={(e) => set("barcode", e.target.value)} maxLength={60} />
          </Field>
        </FormGrid>
        <FormGrid>
          <Field label="Stock mínimo" error={errors.min_stock} hint="Con esto o menos pide reposición (almacén principal o de sede).">
            <input type="number" className={INPUT} value={form.min_stock} onChange={(e) => set("min_stock", e.target.value)} min={0} step="any" />
          </Field>
          <Field label="Cantidad a reponer" error={errors.reorder_qty} hint="Lo que se sugiere comprar.">
            <input type="number" className={INPUT} value={form.reorder_qty} onChange={(e) => set("reorder_qty", e.target.value)} min={0} step="any" />
          </Field>
          <Field label="Costo de referencia (S/)" error={errors.default_cost} hint="Sin IGV. El costo real es el promedio de cada almacén.">
            <input type="number" className={INPUT} value={form.default_cost} onChange={(e) => set("default_cost", e.target.value)} min={0} step="0.01" />
          </Field>
          <Field label="Cuenta contable" error={errors.account_code} hint={moved ? "Con movimientos ya no cambia." : undefined}>
            <PickSelect className={INPUT} ariaLabel="Cuenta contable" value={form.account_code} onChange={(value) => set("account_code", value)} disabled={moved}
              options={[["", kind ? `Según el tipo (${kind.account})` : "Según el tipo"], ...(options?.accounts ?? []).map((a): [string, string] => [a.code, `${a.code} · ${a.name}`])]} />
          </Field>
        </FormGrid>
        <Field label="Descripción" error={errors.description}>
          <textarea className={INPUT} rows={2} value={form.description} onChange={(e) => set("description", e.target.value)} maxLength={2000} />
        </Field>
        {editing && (
          <label className="flex items-center gap-2 text-[13px]">
            <input type="checkbox" checked={form.active} onChange={(e) => set("active", e.target.checked)} />
            Activo (desactívalo cuando ya no se use: debe quedar sin stock)
          </label>
        )}
      </div>
    </Modal>
  );
}

// ------------------------------------------------------------------ Almacén

export function WarehouseFormModal({ warehouse, onClose, onSaved, toast }: { warehouse?: Warehouse; onClose: () => void; onSaved: (w: Warehouse) => void; toast: Toast }) {
  const editing = Boolean(warehouse);
  const [options, setOptions] = useState<WarehouseOptions | null>(null);
  const [form, setForm] = useState({
    code: warehouse?.code ?? "", name: warehouse?.name ?? "", kind: warehouse?.kind ?? "MAIN", branch_id: warehouse?.branch?.id ?? "",
    custodian_id: warehouse?.custodian?.id ?? "", address: warehouse?.address ?? "", notes: warehouse?.notes ?? "", active: warehouse?.active ?? true,
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string | boolean) => setForm((current) => ({ ...current, [key]: value }));

  useEffect(() => {
    let cancelled = false;
    apiFetch<WarehouseOptions>("/v1/inventory/warehouses/options")
      .then((next) => {
        if (cancelled) return;
        setOptions(next);
        if (!warehouse && next.scope === "BRANCH" && next.my_branch_id) setForm((current) => ({ ...current, branch_id: current.branch_id || next.my_branch_id! }));
      })
      .catch(() => { if (!cancelled) toast("No se pudieron cargar las listas del formulario.", "danger"); });
    return () => { cancelled = true; };
  }, [toast, warehouse]);

  async function save() {
    setBusy(true);
    setErrors({});
    const body: Record<string, unknown> = {
      code: form.code.trim() || null, name: form.name.trim(), kind: form.kind, branch_id: form.branch_id || null,
      custodian_id: form.custodian_id || null, address: form.address.trim() || null, notes: form.notes.trim() || null,
    };
    if (editing) body.active = form.active;
    try {
      const saved = await apiFetch<Warehouse>(editing ? `/v1/inventory/warehouses/${warehouse!.id}` : "/v1/inventory/warehouses", {
        method: editing ? "PATCH" : "POST", body: JSON.stringify(body), headers: editing ? ifMatch(warehouse!.lock_version) : undefined,
      });
      onSaved(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar el almacén."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={editing ? `Editar ${warehouse!.code}` : "Nuevo almacén"}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="inventory.manage">{busy ? "Guardando…" : editing ? "Guardar cambios" : "Registrar almacén"}</Btn>
        </>
      }
    >
      <div className="grid gap-4">
        <FormGrid>
          <Field label="Nombre" required span={2} error={errors.name}>
            <input className={INPUT} value={form.name} onChange={(e) => set("name", e.target.value)} maxLength={150} placeholder="Ej.: Almacén central" />
          </Field>
          <Field label="Código" error={errors.code} hint={editing ? undefined : "En blanco: ALM-año-número."}>
            <input className={INPUT} value={form.code} onChange={(e) => set("code", e.target.value)} maxLength={30} />
          </Field>
          <Field label="Tipo" required error={errors.kind}>
            <PickSelect className={INPUT} ariaLabel="Tipo" value={form.kind} onChange={(value) => set("kind", value)} options={WAREHOUSE_KINDS} />
          </Field>
          <Field label="Sede" required={form.kind === "BRANCH"} error={errors.branch_id}>
            <PickSelect className={INPUT} ariaLabel="Sede" value={form.branch_id} onChange={(value) => set("branch_id", value)}
              options={[["", "Sin sede"], ...(options?.branches ?? []).map((b): [string, string] => [b.id, b.name])]} />
          </Field>
          <Field label="Custodio" required={form.kind === "MOBILE"} error={errors.custodian_id} hint={form.kind === "MOBILE" ? "El técnico que lleva la unidad." : "Responsable del almacén."}>
            <PickSelect className={INPUT} ariaLabel="Custodio" searchable value={form.custodian_id} onChange={(value) => set("custodian_id", value)}
              options={[["", "Sin custodio"], ...(options?.users ?? []).map((u): [string, string] => [u.id, u.name])]} />
          </Field>
        </FormGrid>
        <Field label={form.kind === "MOBILE" ? "Unidad (placa) o ubicación" : "Dirección"} error={errors.address}>
          <input className={INPUT} value={form.address} onChange={(e) => set("address", e.target.value)} maxLength={300} />
        </Field>
        <Field label="Notas" error={errors.notes}>
          <textarea className={INPUT} rows={2} value={form.notes} onChange={(e) => set("notes", e.target.value)} maxLength={2000} />
        </Field>
        {editing && (
          <label className="flex items-center gap-2 text-[13px]">
            <input type="checkbox" checked={form.active} onChange={(e) => set("active", e.target.checked)} />
            Activo (para desactivarlo debe quedar sin stock ni traslados en camino)
          </label>
        )}
      </div>
    </Modal>
  );
}

// ------------------------------------------------------------------ Movimiento a mano

const MANUAL: [string, string][] = [["ADJUSTMENT_IN", "Ajuste de entrada (sobrante)"], ["ADJUSTMENT_OUT", "Ajuste de salida (faltante, merma)"], ["INITIAL", "Saldo inicial"]];

/** Saldo inicial o ajuste con motivo. Sale en la tabla de stock y en el kárdex. */
export function MovementModal({ itemId, warehouseId, onClose, onDone, toast }: { itemId?: string; warehouseId?: string; onClose: () => void; onDone: (m: Movement) => void; toast: Toast }) {
  const options = useInventoryOptions(toast);
  const [form, setForm] = useState({ type: "ADJUSTMENT_IN", item_id: itemId ?? "", warehouse_id: warehouseId ?? "", quantity: "", unit_cost: "", reason: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));
  const item = options?.items.find((i) => i.id === form.item_id);
  const entry = form.type !== "ADJUSTMENT_OUT";

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const saved = await apiFetch<Movement>("/v1/inventory/movements", {
        method: "POST",
        body: JSON.stringify({
          type: form.type, item_id: form.item_id || null, warehouse_id: form.warehouse_id || null, quantity: num(form.quantity),
          unit_cost: entry ? num(form.unit_cost) : null, reason: form.reason.trim() || null,
        }),
      });
      onDone(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo registrar el movimiento."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="Registrar ajuste o saldo inicial"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="inventory.create">{busy ? "Registrando…" : "Registrar"}</Btn>
        </>
      }
    >
      <div className="grid gap-4">
        <FormGrid>
          <Field label="Movimiento" required span={3} error={errors.type}>
            <PickSelect className={INPUT} ariaLabel="Movimiento" value={form.type} onChange={(value) => set("type", value)} options={MANUAL} />
          </Field>
        </FormGrid>
        {!itemId && <BarcodeInput options={options} onFound={(id) => set("item_id", id)} toast={toast} />}
        <FormGrid>
          <Field label="Artículo" required span={2} error={errors.item_id}>
            <PickSelect className={INPUT} ariaLabel="Artículo" searchable value={form.item_id} onChange={(value) => set("item_id", value)} options={itemOptions(options)} />
          </Field>
          <Field label="Almacén" required error={errors.warehouse_id}>
            <PickSelect className={INPUT} ariaLabel="Almacén" searchable value={form.warehouse_id} onChange={(value) => set("warehouse_id", value)} options={warehouseOptions(options)} />
          </Field>
          <Field label={`Cantidad${item ? ` (${item.unit})` : ""}`} required error={errors.quantity}>
            <input type="number" className={INPUT} value={form.quantity} onChange={(e) => set("quantity", e.target.value)} min={0} step="any" />
          </Field>
          {entry && (
            <Field label="Costo unitario (S/)" error={errors.unit_cost} hint="Sin dato: el promedio del almacén o el de referencia.">
              <input type="number" className={INPUT} value={form.unit_cost} onChange={(e) => set("unit_cost", e.target.value)} min={0} step="0.0001"
                placeholder={item ? String(item.default_cost) : undefined} />
            </Field>
          )}
        </FormGrid>
        <Field label="Motivo" required={form.type !== "INITIAL"} error={errors.reason}>
          <input className={INPUT} value={form.reason} onChange={(e) => set("reason", e.target.value)} maxLength={500} placeholder={form.type === "ADJUSTMENT_OUT" ? "Ej.: merma, rotura, vencido" : "Ej.: sobrante encontrado"} />
        </Field>
        <p className="app-muted text-[12.5px]">
          {form.type === "INITIAL"
            ? "El saldo inicial no deja asiento: se entiende que ya está en tus libros."
            : form.type === "ADJUSTMENT_OUT"
              ? "Sale al costo promedio del almacén y deja su asiento (D 6563 · H 25)."
              : "Entra al costo indicado y deja su asiento (D 25 · H 6563)."}
        </p>
      </div>
    </Modal>
  );
}

// ------------------------------------------------------------------ Traslados

type DraftLine = { key: string; item_id: string; quantity: string };
const newLine = (): DraftLine => ({ key: Math.random().toString(36).slice(2), item_id: "", quantity: "" });

export function TransferFormModal({ transfer, onClose, onSaved, toast }: { transfer?: TransferDetail; onClose: () => void; onSaved: (t: TransferDetail) => void; toast: Toast }) {
  const editing = Boolean(transfer);
  const options = useInventoryOptions(toast);
  const [allWarehouses, setAllWarehouses] = useState<{ id: string; code: string; name: string; kind: string; active: boolean }[]>([]);
  const [from, setFrom] = useState(transfer?.from.id ?? "");
  const [to, setTo] = useState(transfer?.to.id ?? "");
  const [note, setNote] = useState(transfer?.note ?? "");
  const [lines, setLines] = useState<DraftLine[]>(transfer?.lines.map((l) => ({ key: l.id, item_id: l.item.id, quantity: String(l.quantity) })) ?? [newLine()]);
  const [stock, setStock] = useState<Record<string, number>>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  // El destino puede ser cualquier almacén activo de la empresa: la lista viene de Almacenes con alcance; si no alcanzo uno, igual se puede escribir desde aquí.
  useEffect(() => {
    let cancelled = false;
    apiFetch<{ data: { id: string; code: string; name: string; kind: string; active: boolean }[] }>("/v1/inventory/warehouses?per_page=200&status=ACTIVE")
      .then((next) => { if (!cancelled) setAllWarehouses(next.data); })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, []);

  useEffect(() => {
    if (!from) return;
    let cancelled = false;
    apiFetch<{ data: { item: { id: string }; available: number }[] }>(`/v1/inventory/stock?warehouse_id=${from}&per_page=200&status=WITH`)
      .then((next) => { if (!cancelled) setStock(Object.fromEntries(next.data.map((row) => [row.item.id, row.available]))); })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, [from]);

  const destinations = useMemo(() => {
    const own = (options?.warehouses ?? []).filter((w) => w.active).map((w) => ({ id: w.id, label: `${w.code} · ${w.name}` }));
    const rest = allWarehouses.filter((w) => !own.some((o) => o.id === w.id)).map((w) => ({ id: w.id, label: `${w.code} · ${w.name}` }));
    return [...own, ...rest].filter((w) => w.id !== from);
  }, [options, allWarehouses, from]);

  const setLine = (key: string, patch: Partial<DraftLine>) => setLines((current) => current.map((l) => (l.key === key ? { ...l, ...patch } : l)));

  function addScanned(itemId: string) {
    setLines((current) => {
      const found = current.find((l) => l.item_id === itemId);
      if (found) return current.map((l) => (l.key === found.key ? { ...l, quantity: String((Number(l.quantity) || 0) + 1) } : l));
      const empty = current.find((l) => !l.item_id);
      if (empty) return current.map((l) => (l.key === empty.key ? { ...l, item_id: itemId, quantity: l.quantity || "1" } : l));
      return [...current, { ...newLine(), item_id: itemId, quantity: "1" }];
    });
  }

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const body = { from_warehouse_id: from || null, to_warehouse_id: to || null, note: note.trim() || null,
        lines: lines.filter((l) => l.item_id).map((l) => ({ item_id: l.item_id, quantity: num(l.quantity) })) };
      const saved = await apiFetch<TransferDetail>(editing ? `/v1/inventory/transfers/${transfer!.id}` : "/v1/inventory/transfers", {
        method: editing ? "PATCH" : "POST", body: JSON.stringify(body), headers: editing ? ifMatch(transfer!.lock_version) : undefined,
      });
      onSaved(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar el traslado."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={editing ? `Editar ${transfer!.number}` : "Nuevo traslado"}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission={editing ? "inventory.manage" : "inventory.create"}>{busy ? "Guardando…" : editing ? "Guardar cambios" : "Crear borrador"}</Btn>
        </>
      }
    >
      <div className="grid gap-4">
        <FormGrid>
          <Field label="Desde" required error={errors.from_warehouse_id}>
            <PickSelect className={INPUT} ariaLabel="Desde" searchable value={from} onChange={setFrom} options={warehouseOptions(options)} />
          </Field>
          <Field label="Hacia" required error={errors.to_warehouse_id}>
            <PickSelect className={INPUT} ariaLabel="Hacia" searchable value={to} onChange={setTo}
              options={[["", "Seleccionar…"], ...destinations.map((d): [string, string] => [d.id, d.label])]} />
          </Field>
          <Field label="Nota" error={errors.note}>
            <input className={INPUT} value={note} onChange={(e) => setNote(e.target.value)} maxLength={2000} placeholder="Ej.: reposición de la camioneta" />
          </Field>
        </FormGrid>
        <BarcodeInput options={options} onFound={addScanned} toast={toast} />
        <div className="grid gap-2">
          {lines.map((line) => {
            const item = options?.items.find((i) => i.id === line.item_id);
            const available = line.item_id && from ? stock[line.item_id] ?? 0 : null;
            const over = available !== null && (Number(line.quantity) || 0) > available;
            return (
              <div key={line.key} className="grid grid-cols-[minmax(0,1fr)_120px_36px] items-start gap-2">
                <div>
                  <PickSelect className={INPUT} ariaLabel="Artículo" searchable value={line.item_id} onChange={(value) => setLine(line.key, { item_id: value })} options={itemOptions(options)} />
                  {available !== null && <small className={`text-xs ${over ? "text-[color:var(--p-danger-text)]" : "app-muted"}`}>Disponible en origen: {qty(available)} {item?.unit}</small>}
                </div>
                <input type="number" className={INPUT} aria-label="Cantidad" value={line.quantity} onChange={(e) => setLine(line.key, { quantity: e.target.value })} min={0} step="any" placeholder="Cantidad" />
                <button type="button" aria-label="Quitar artículo" onClick={() => setLines((current) => (current.length > 1 ? current.filter((l) => l.key !== line.key) : [newLine()]))}
                  className="app-muted grid h-10 w-9 place-items-center rounded-lg hover:bg-[var(--app-surface-muted)] hover:text-[color:var(--p-danger-text)]">
                  <Trash2 size={16} />
                </button>
              </div>
            );
          })}
          {errors.lines && <small className="text-xs text-[color:var(--p-danger-text)]">{errors.lines}</small>}
          <div>
            <Btn variant="ghost" size="sm" onClick={() => setLines((current) => [...current, newLine()])}><Plus size={15} /><span>Agregar artículo</span></Btn>
          </div>
        </div>
        <p className="app-muted text-[12.5px]">Queda en borrador. Al despachar sale del almacén de origen; al recibir entra al destino lo que llegó.</p>
      </div>
    </Modal>
  );
}

export function ReceiveTransferModal({ transfer, onClose, onDone, toast }: { transfer: TransferDetail; onClose: () => void; onDone: (t: TransferDetail) => void; toast: Toast }) {
  const [received, setReceived] = useState<Record<string, string>>(Object.fromEntries(transfer.lines.map((l) => [l.id, String(l.quantity)])));
  const [reason, setReason] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const short = transfer.lines.some((l) => (Number(received[l.id]) || 0) < l.quantity);
  const missingValue = transfer.lines.reduce((sum, l) => sum + Math.max(0, l.quantity - (Number(received[l.id]) || 0)) * l.unit_cost, 0);

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const saved = await apiFetch<TransferDetail>(`/v1/inventory/transfers/${transfer.id}/receive`, {
        method: "POST",
        body: JSON.stringify({ lines: transfer.lines.map((l) => ({ id: l.id, received_quantity: num(received[l.id] ?? "") })), reason: reason.trim() || null }),
        headers: ifMatch(transfer.lock_version),
      });
      onDone(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo recibir el traslado."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`Recibir ${transfer.number}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy} permission="inventory.manage">{busy ? "Recibiendo…" : "Confirmar recepción"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="app-muted text-[13px]">{transfer.from.label} → {transfer.to.label}. Indica lo que llegó de cada artículo.</p>
        {transfer.lines.map((l) => (
          <div key={l.id} className="grid grid-cols-[minmax(0,1fr)_130px] items-center gap-3">
            <div className="min-w-0">
              <strong className="font-semibold">{l.item.code}</strong> <span>{l.item.name}</span>
              <small className="app-muted block text-xs">Enviado: {qty(l.quantity)} {l.item.unit}</small>
            </div>
            <input type="number" className={INPUT} aria-label={`Recibido de ${l.item.code}`} value={received[l.id] ?? ""} min={0} max={l.quantity} step="any"
              onChange={(e) => setReceived((current) => ({ ...current, [l.id]: e.target.value }))} />
          </div>
        ))}
        {errors.lines && <small className="text-xs text-[color:var(--p-danger-text)]">{errors.lines}</small>}
        {short && (
          <>
            <Notice tone="warn">Llegó menos de lo enviado: la diferencia ({money(missingValue)}) sale como ajuste en el destino, con su asiento.</Notice>
            <Field label="Motivo de la diferencia" required error={errors.reason}>
              <input className={INPUT} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} placeholder="Ej.: una caja llegó dañada" />
            </Field>
          </>
        )}
      </div>
    </Modal>
  );
}

/** Motivo para anular (traslado o toma). */
export function ReasonModal({ title, label, action, onClose, onConfirm }: { title: string; label: string; action: string; onClose: () => void; onConfirm: (reason: string) => Promise<void> }) {
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  return (
    <Modal
      title={title}
      size="sm"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Volver</Btn>
          <Btn variant="danger" disabled={busy || !reason.trim()} onClick={async () => { setBusy(true); try { await onConfirm(reason.trim()); } finally { setBusy(false); } }}>
            {busy ? "Anulando…" : action}
          </Btn>
        </>
      }
    >
      <Field label={label} required>
        <textarea className={INPUT} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} />
      </Field>
    </Modal>
  );
}

export function CountCreateModal({ onClose, onSaved, toast }: { onClose: () => void; onSaved: (id: string) => void; toast: Toast }) {
  const options = useInventoryOptions(toast);
  const [warehouse, setWarehouse] = useState("");
  const [note, setNote] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const saved = await apiFetch<{ id: string }>("/v1/inventory/counts", { method: "POST", body: JSON.stringify({ warehouse_id: warehouse || null, note: note.trim() || null }) });
      onSaved(saved.id);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo crear la toma."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="Nueva toma de inventario"
      size="sm"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="inventory.create">{busy ? "Creando…" : "Crear toma"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <Field label="Almacén que se cuenta" required error={errors.warehouse_id}>
          <PickSelect className={INPUT} ariaLabel="Almacén" searchable value={warehouse} onChange={setWarehouse} options={warehouseOptions(options)} />
        </Field>
        <Field label="Nota" error={errors.note}>
          <input className={INPUT} value={note} onChange={(e) => setNote(e.target.value)} maxLength={2000} placeholder="Ej.: cierre de noviembre" />
        </Field>
        <p className="app-muted text-[12.5px]">Al iniciar el conteo se congela lo que dice el sistema de cada artículo. Al aprobarla (otra persona) se ajusta cada diferencia.</p>
      </div>
    </Modal>
  );
}

// ------------------------------------------------------------------ Materiales en una OT o proyecto

export function ConsumeModal({ target, onClose, onDone, toast }: { target: { work_order_id?: string; project_id?: string; label: string }; onClose: () => void; onDone: () => void; toast: Toast }) {
  const options = useInventoryOptions(toast);
  const [form, setForm] = useState({ item_id: "", warehouse_id: "", quantity: "" });
  const [stockOf, setStockOf] = useState<{ key: string; quantity: number; avg: number } | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));
  const item = options?.items.find((i) => i.id === form.item_id);

  // Si la persona solo alcanza un almacén (el móvil del técnico), queda elegido.
  const activeWarehouses = options?.warehouses.filter((w) => w.active) ?? [];
  const warehouseId = form.warehouse_id || (activeWarehouses.length === 1 ? activeWarehouses[0].id : "");
  const stockKey = form.item_id && warehouseId ? `${form.item_id}:${warehouseId}` : "";
  const available = stockOf && stockOf.key === stockKey ? stockOf : null;

  useEffect(() => {
    if (!stockKey) return;
    let cancelled = false;
    const [itemId, whId] = stockKey.split(":");
    apiFetch<{ data: { available: number; avg_cost: number }[] }>(`/v1/inventory/stock?item_id=${itemId}&warehouse_id=${whId}&status=WITH`)
      .then((next) => { if (!cancelled) setStockOf({ key: stockKey, quantity: next.data[0]?.available ?? 0, avg: next.data[0]?.avg_cost ?? 0 }); })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, [stockKey]);

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      await apiFetch<Movement>("/v1/inventory/movements", {
        method: "POST",
        body: JSON.stringify({ type: "CONSUMPTION", item_id: form.item_id || null, warehouse_id: warehouseId || null, quantity: num(form.quantity),
          work_order_id: target.work_order_id ?? null, project_id: target.project_id ?? null }),
      });
      onDone();
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo registrar el material."), "danger");
    } finally {
      setBusy(false);
    }
  }

  const cost = available && Number(form.quantity) > 0 ? Number(form.quantity) * available.avg : 0;

  return (
    <Modal
      title={`Registrar material · ${target.label}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="inventory.create">{busy ? "Registrando…" : "Registrar material"}</Btn>
        </>
      }
    >
      <div className="grid gap-4">
        <BarcodeInput options={options} onFound={(id) => set("item_id", id)} toast={toast} />
        <FormGrid>
          <Field label="Artículo" required span={2} error={errors.item_id}>
            <PickSelect className={INPUT} ariaLabel="Artículo" searchable value={form.item_id} onChange={(value) => set("item_id", value)} options={itemOptions(options)} />
          </Field>
          <Field label={`Cantidad${item ? ` (${item.unit})` : ""}`} required error={errors.quantity}
            hint={available ? `Disponible: ${qty(available.quantity)} ${item?.unit ?? ""}` : undefined}>
            <input type="number" className={INPUT} value={form.quantity} onChange={(e) => set("quantity", e.target.value)} min={0} step="any" />
          </Field>
          <Field label="Sale del almacén" required span={3} error={errors.warehouse_id}>
            <PickSelect className={INPUT} ariaLabel="Almacén" searchable value={warehouseId} onChange={(value) => set("warehouse_id", value)} options={warehouseOptions(options)} />
          </Field>
        </FormGrid>
        {cost > 0 && <Kv rows={[["Costo al promedio", `${money(cost)} (${unitCost(available!.avg)} c/u)`]]} />}
        <p className="app-muted text-[12.5px]">Descuenta del almacén y deja el costo, ya aprobado, en «Horas y costos» de {target.label}.</p>
      </div>
    </Modal>
  );
}

export function ReturnModal({ movement, onClose, onDone, toast }: { movement: MaterialRow; onClose: () => void; onDone: () => void; toast: Toast }) {
  const [quantity, setQuantity] = useState(String(movement.pending));
  const [reason, setReason] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      await apiFetch<Movement>("/v1/inventory/movements", {
        method: "POST", body: JSON.stringify({ type: "RETURN", reverses_id: movement.id, quantity: num(quantity), reason: reason.trim() || null }),
      });
      onDone();
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo registrar la devolución."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`Devolver ${movement.item.code} al almacén`}
      size="sm"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy} permission="inventory.create">{busy ? "Registrando…" : "Registrar devolución"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="app-muted text-[13px]">{movement.item.name}: vuelve a {movement.warehouse.code} al costo con que salió ({unitCost(movement.unit_cost)}) y el costo de la OT o proyecto baja en lo devuelto.</p>
        <Field label={`Cantidad (${movement.item.unit})`} required error={errors.quantity} hint={`Hasta ${qty(movement.pending)}`}>
          <input type="number" className={INPUT} value={quantity} onChange={(e) => setQuantity(e.target.value)} min={0} max={movement.pending} step="any" />
        </Field>
        <Field label="Motivo" error={errors.reason}>
          <input className={INPUT} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} placeholder="Ej.: sobró del trabajo" />
        </Field>
      </div>
    </Modal>
  );
}
