"use client";

import { useEffect, useMemo, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { fieldErrors, firstError } from "@/lib/crm";
import { ASSET_CATEGORIES, lifeText, limaToday, periodLabel } from "@/lib/assets";
import { Btn, Field, FormGrid, INPUT, Kv, Modal, Notice, SearchSelect } from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type { Asset, AssetDetail, AssetOptions, InvoiceProposal, Maintenance, RunSummary } from "@/types/assets";

export type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;

/** Versión del registro que se tenía a la vista: si otra persona lo cambió, la API responde 409. */
const ifMatch = (version: number | undefined) => (version !== undefined ? { "If-Match": String(version) } : undefined);

const num = (value: string) => (value === "" ? null : Number(value));

/** Opciones del formulario, una sola vez por ventana. */
function useAssetOptions(toast: Toast) {
  const [options, setOptions] = useState<AssetOptions | null>(null);
  useEffect(() => {
    let cancelled = false;
    apiFetch<AssetOptions>("/v1/assets/options")
      .then((next) => { if (!cancelled) setOptions(next); })
      .catch(() => { if (!cancelled) toast("No se pudieron cargar las listas del formulario.", "danger"); });
    return () => { cancelled = true; };
  }, [toast]);
  return options;
}

const userOptions = (options: AssetOptions | null): [string, string][] => [
  ["", "Sin custodio"],
  ...(options?.users ?? []).map((user): [string, string] => [user.id, user.name]),
];
const branchOptions = (options: AssetOptions | null): [string, string][] => [
  ["", "Sin sede"],
  ...(options?.branches ?? []).map((branch): [string, string] => [branch.id, branch.name]),
];

/**
 * Alta o edición de un activo. Desde un comprobante de proveedor (`invoiceId`) propone el nombre,
 * el tipo, la fecha, el costo que queda sin IGV y el centro de costo. Con depreciación registrada,
 * el costo, las fechas y la depreciación acumulada inicial ya no cambian; custodio, ubicación y
 * sede se cambian con un traslado.
 */
export function AssetFormModal({
  asset, invoiceId, onClose, onSaved, toast,
}: {
  asset?: AssetDetail | Asset;
  invoiceId?: string;
  onClose: () => void;
  onSaved: (asset: Asset) => void;
  toast: Toast;
}) {
  const editing = Boolean(asset);
  const options = useAssetOptions(toast);
  const [proposal, setProposal] = useState<InvoiceProposal | null>(null);
  const locked = Boolean(asset?.last_depreciated_period);
  const fully = asset?.status === "FULLY_DEPRECIATED";
  const [form, setForm] = useState({
    name: asset?.name ?? "",
    category: asset?.category ?? "",
    brand: asset?.brand ?? "",
    model: asset?.model ?? "",
    serial_number: asset?.serial_number ?? "",
    acquisition_date: asset?.acquisition_date?.slice(0, 10) ?? limaToday(),
    in_service_date: asset?.in_service_date?.slice(0, 10) ?? "",
    acquisition_cost: asset ? String(asset.acquisition_cost) : "",
    salvage_value: asset ? String(asset.salvage_value) : "0",
    useful_life_months: asset ? String(asset.useful_life_months) : "",
    method: asset?.method ?? "STRAIGHT_LINE",
    opening_accumulated: asset && asset.opening_accumulated ? String(asset.opening_accumulated) : "",
    depreciation_from: asset?.depreciation_from ?? "",
    custodian_user_id: asset?.custodian?.id ?? "",
    location: asset?.location ?? "",
    branch_id: asset?.branch?.id ?? "",
    cost_center_id: asset?.cost_center?.id ?? "",
    description: asset?.description ?? "",
    notes: asset?.notes ?? "",
  });
  const [imported, setImported] = useState(Boolean(asset && asset.opening_accumulated > 0));
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));

  useEffect(() => {
    if (!invoiceId) return;
    let cancelled = false;
    apiFetch<InvoiceProposal>(`/v1/assets/from-invoice/${invoiceId}`)
      .then((next) => {
        if (cancelled) return;
        setProposal(next);
        setForm((current) => ({
          ...current,
          name: current.name || next.suggested.name,
          category: current.category || next.suggested.category || "",
          acquisition_date: next.invoice.issue_date ?? current.acquisition_date,
          acquisition_cost: next.remaining > 0 ? String(next.remaining) : "",
          cost_center_id: current.cost_center_id || next.invoice.cost_center_id || "",
        }));
      })
      .catch((err) => { if (!cancelled) toast(firstError(err, "No se pudo leer el comprobante."), "danger"); });
    return () => { cancelled = true; };
  }, [invoiceId, toast]);

  const category = options?.categories.find((item) => item.value === form.category);

  // Al elegir el tipo de bien se propone su vida útil (si aún no se escribió otra).
  function pickCategory(value: string) {
    const next = options?.categories.find((item) => item.value === value);
    setForm((current) => ({
      ...current,
      category: value,
      useful_life_months: !current.useful_life_months || options?.categories.some((item) => String(item.life_months) === current.useful_life_months)
        ? String(next?.life_months ?? current.useful_life_months) : current.useful_life_months,
    }));
  }

  const life = Number(form.useful_life_months) || 0;
  const rate = life > 0 ? Math.round((1200 / life) * 100) / 100 : 0;
  const overCap = category && life > 0 && rate > category.tax_rate_pct + 0.001;
  const cost = Number(form.acquisition_cost) || 0;
  const salvage = Number(form.salvage_value) || 0;
  const monthly = life > 0 && cost > salvage
    ? form.method === "DECLINING_BALANCE" ? Math.round(((cost - (Number(form.opening_accumulated) || 0)) * 2 / life) * 100) / 100 : Math.round(((cost - salvage) / life) * 100) / 100
    : 0;

  async function save() {
    setBusy(true);
    setErrors({});
    const body: Record<string, unknown> = {
      name: form.name.trim(), category: form.category || null, brand: form.brand.trim() || null, model: form.model.trim() || null,
      serial_number: form.serial_number.trim() || null, salvage_value: num(form.salvage_value) ?? 0, useful_life_months: num(form.useful_life_months),
      method: form.method, cost_center_id: form.cost_center_id || null, description: form.description.trim() || null, notes: form.notes.trim() || null,
    };
    if (!locked) {
      Object.assign(body, {
        acquisition_date: form.acquisition_date, in_service_date: form.in_service_date || null, acquisition_cost: num(form.acquisition_cost),
        opening_accumulated: imported ? num(form.opening_accumulated) ?? 0 : 0, depreciation_from: imported ? form.depreciation_from || null : null,
      });
    }
    if (fully) {
      delete body.salvage_value;
      delete body.useful_life_months;
      delete body.method;
    }
    if (!editing) {
      Object.assign(body, {
        custodian_user_id: form.custodian_user_id || null, location: form.location.trim() || null, branch_id: form.branch_id || null,
        supplier_invoice_id: invoiceId ?? null,
      });
    }
    try {
      const saved = await apiFetch<Asset>(editing ? `/v1/assets/${asset!.id}` : "/v1/assets", {
        method: editing ? "PATCH" : "POST",
        body: JSON.stringify(body),
        headers: editing ? ifMatch(asset!.lock_version) : undefined,
      });
      onSaved(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar el activo."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={editing ? `Editar ${asset!.code}` : proposal ? `Registrar como activo · ${proposal.invoice.doc_number}` : "Nuevo activo fijo"}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options || (Boolean(invoiceId) && !proposal)} permission={editing ? "assets.manage" : "assets.create"}>
            {busy ? "Guardando…" : editing ? "Guardar cambios" : "Registrar activo"}
          </Btn>
        </>
      }
    >
      <div className="grid gap-4">
        {proposal && (
          <Notice>
            <strong className="font-semibold">{proposal.invoice.doc_number}</strong> de {proposal.invoice.supplier.name}: base sin IGV {money(proposal.invoice.base_pen)}
            {proposal.registered.length > 0 && <> · ya registrado {money(proposal.invoice.base_pen - proposal.remaining)} en {proposal.registered.map((item) => item.code).join(", ")}</>}.{" "}
            {proposal.invoice.is_asset_account
              ? "El comprobante ya usa una cuenta de activo fijo: no se agrega ningún asiento."
              : proposal.invoice.status === "APPROVED"
                ? `Ya se contabilizó como gasto (${proposal.invoice.expense_account_label}): al registrar el activo se reclasifica a la cuenta del activo, para no tener gasto y depreciación a la vez.`
                : "Aún no se aprueba: pasará a la cuenta del activo y así se contabilizará al aprobarlo."}
          </Notice>
        )}
        {locked && <Notice>Ya tiene depreciación registrada hasta {periodLabel(asset!.last_depreciated_period)}: el costo, las fechas y la depreciación acumulada inicial no cambian. Los cambios de vida útil, residual o método rigen desde el mes siguiente.</Notice>}
        {fully && <Notice>Está depreciado: su valor residual, vida útil y método ya no cambian.</Notice>}

        <FormGrid>
          <Field label="Nombre" required span={2} error={errors.name}>
            <input className={INPUT} value={form.name} onChange={(e) => set("name", e.target.value)} maxLength={200} placeholder="Ej.: Laptop Dell Latitude 5440" />
          </Field>
          <Field label="Tipo de bien" required error={errors.category} hint={category ? `Cuenta ${category.account_label}` : undefined}>
            <PickSelect className={INPUT} ariaLabel="Tipo de bien" value={form.category} onChange={pickCategory}
              options={[["", "Seleccionar…"], ...(options?.categories.map((item): [string, string] => [item.value, item.label]) ?? ASSET_CATEGORIES)]} />
          </Field>
          <Field label="Marca" error={errors.brand}>
            <input className={INPUT} value={form.brand} onChange={(e) => set("brand", e.target.value)} maxLength={100} />
          </Field>
          <Field label="Modelo" error={errors.model}>
            <input className={INPUT} value={form.model} onChange={(e) => set("model", e.target.value)} maxLength={100} />
          </Field>
          <Field label="N.° de serie" error={errors.serial_number}>
            <input className={INPUT} value={form.serial_number} onChange={(e) => set("serial_number", e.target.value)} maxLength={100} />
          </Field>
        </FormGrid>

        <FormGrid>
          <Field label="Fecha de compra" required error={errors.acquisition_date}>
            <input type="date" className={INPUT} value={form.acquisition_date} onChange={(e) => set("acquisition_date", e.target.value)} max={limaToday()} disabled={locked} />
          </Field>
          <Field label="En uso desde" error={errors.in_service_date} hint="Sin dato, la fecha de compra. La depreciación empieza ese mes.">
            <input type="date" className={INPUT} value={form.in_service_date} onChange={(e) => set("in_service_date", e.target.value)} min={form.acquisition_date || undefined} disabled={locked} />
          </Field>
          <Field label="Costo sin IGV (S/)" required error={errors.acquisition_cost} hint={proposal ? `Queda del comprobante: ${money(proposal.remaining)}` : undefined}>
            <input type="number" className={INPUT} value={form.acquisition_cost} onChange={(e) => set("acquisition_cost", e.target.value)} min={0.01} step="0.01" disabled={locked} />
          </Field>
          <Field label="Valor residual (S/)" error={errors.salvage_value} hint="Lo que valdrá al final de su vida útil.">
            <input type="number" className={INPUT} value={form.salvage_value} onChange={(e) => set("salvage_value", e.target.value)} min={0} step="0.01" disabled={fully} />
          </Field>
          <Field label="Vida útil (meses)" required error={errors.useful_life_months}
            hint={life > 0 ? `${lifeText(life)} · ${rate.toLocaleString("es-PE")} % al año` : category ? `Sugerida: ${lifeText(category.life_months)}` : undefined}>
            <input type="number" className={INPUT} value={form.useful_life_months} onChange={(e) => set("useful_life_months", e.target.value)} min={1} max={1200} step="1" disabled={fully} />
          </Field>
          <Field label="Método" required error={errors.method} hint={monthly > 0 ? `${form.method === "DECLINING_BALANCE" ? "Primer mes" : "Por mes"}: ${money(monthly)}` : undefined}>
            <PickSelect className={INPUT} ariaLabel="Método" value={form.method} onChange={(value) => set("method", value)} disabled={fully}
              options={(options?.methods ?? [{ value: "STRAIGHT_LINE", label: "Línea recta" }, { value: "DECLINING_BALANCE", label: "Saldo decreciente" }]).map((item): [string, string] => [item.value, item.label])} />
          </Field>
        </FormGrid>
        {overCap && category && (
          <Notice tone="warn">
            La tasa anual ({rate.toLocaleString("es-PE")} %) pasa el tope tributario de {category.label} ({category.tax_rate_pct} %): la diferencia no es deducible para el impuesto a la renta.
          </Notice>
        )}

        {!locked && !invoiceId && (
          <label className="flex items-center gap-2 text-[13px]">
            <input type="checkbox" checked={imported} onChange={(e) => setImported(e.target.checked)} />
            Ya venía depreciándose (lo registro con su depreciación acumulada)
          </label>
        )}
        {imported && !locked && (
          <FormGrid>
            <Field label="Depreciación acumulada (S/)" error={errors.opening_accumulated} hint="Lo depreciado antes de registrarlo aquí.">
              <input type="number" className={INPUT} value={form.opening_accumulated} onChange={(e) => set("opening_accumulated", e.target.value)} min={0} step="0.01" />
            </Field>
            <Field label="Depreciar desde (mes)" error={errors.depreciation_from} hint="El primer mes que deprecia el sistema.">
              <input type="month" className={INPUT} value={form.depreciation_from} onChange={(e) => set("depreciation_from", e.target.value)} />
            </Field>
          </FormGrid>
        )}

        <FormGrid>
          {!editing && (
            <>
              <Field label="Custodio" error={errors.custodian_user_id} hint="Quién lo tiene a su cargo.">
                <PickSelect className={INPUT} ariaLabel="Custodio" searchable value={form.custodian_user_id} onChange={(value) => set("custodian_user_id", value)} options={userOptions(options)} />
              </Field>
              <Field label="Ubicación" error={errors.location}>
                <input className={INPUT} value={form.location} onChange={(e) => set("location", e.target.value)} maxLength={200} placeholder="Ej.: Oficina de ventas" />
              </Field>
              <Field label="Sede" error={errors.branch_id}>
                <PickSelect className={INPUT} ariaLabel="Sede" value={form.branch_id} onChange={(value) => set("branch_id", value)} options={branchOptions(options)} />
              </Field>
            </>
          )}
          <Field label="Centro de costo" error={errors.cost_center_id} hint="Recibe el gasto de la depreciación.">
            <SearchSelect
              value={form.cost_center_id}
              onChange={(value) => set("cost_center_id", value)}
              options={[{ value: "", label: "Sin centro de costo" }, ...(options?.cost_centers ?? []).map((center) => ({ value: center.id, label: `${center.code} · ${center.name}` }))]}
              placeholder="Sin centro de costo"
              searchPlaceholder="Buscar centro de costo…"
            />
          </Field>
        </FormGrid>
        {editing && <p className="app-muted text-[12.5px]">El custodio, la ubicación y la sede se cambian con «Trasladar», que deja el historial de custodia.</p>}
        <Field label="Notas" error={errors.notes}>
          <textarea className={INPUT} rows={2} value={form.notes} onChange={(e) => set("notes", e.target.value)} maxLength={2000} />
        </Field>
      </div>
    </Modal>
  );
}

/** Traslado: otro custodio, ubicación o sede. Queda en el historial de custodia. */
export function MoveModal({ asset, onClose, onDone, toast }: { asset: Asset; onClose: () => void; onDone: (asset: Asset) => void; toast: Toast }) {
  const options = useAssetOptions(toast);
  const [form, setForm] = useState({
    moved_on: limaToday(), custodian_user_id: asset.custodian?.id ?? "", location: asset.location ?? "", branch_id: asset.branch?.id ?? "", reason: "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const saved = await apiFetch<Asset>(`/v1/assets/${asset.id}/moves`, {
        method: "POST",
        headers: ifMatch(asset.lock_version),
        body: JSON.stringify({ ...form, custodian_user_id: form.custodian_user_id || null, branch_id: form.branch_id || null, location: form.location.trim() || null, reason: form.reason.trim() || null }),
      });
      onDone(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo registrar el traslado."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`Trasladar ${asset.code}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !options} permission="assets.manage">{busy ? "Guardando…" : "Registrar traslado"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="app-muted text-[12.5px]">
          Hoy: {asset.custodian?.name ?? "sin custodio"} · {[asset.location, asset.branch?.name].filter(Boolean).join(" · ") || "sin ubicación"}
        </p>
        <Field label="Fecha" required error={errors.moved_on}>
          <input type="date" className={INPUT} value={form.moved_on} onChange={(e) => set("moved_on", e.target.value)} max={limaToday()} />
        </Field>
        <Field label="Nuevo custodio" error={errors.custodian_user_id}>
          <PickSelect className={INPUT} ariaLabel="Nuevo custodio" searchable value={form.custodian_user_id} onChange={(value) => set("custodian_user_id", value)} options={userOptions(options)} />
        </Field>
        <Field label="Ubicación" error={errors.location}>
          <input className={INPUT} value={form.location} onChange={(e) => set("location", e.target.value)} maxLength={200} />
        </Field>
        <Field label="Sede" error={errors.branch_id}>
          <PickSelect className={INPUT} ariaLabel="Sede" value={form.branch_id} onChange={(value) => set("branch_id", value)} options={branchOptions(options)} />
        </Field>
        <Field label="Motivo" error={errors.reason}>
          <input className={INPUT} value={form.reason} onChange={(e) => set("reason", e.target.value)} maxLength={500} placeholder="Ej.: Cambio de puesto" />
        </Field>
      </div>
    </Modal>
  );
}

/** Mantenimiento hecho (o corrección de uno), con su costo y la próxima fecha. */
export function MaintenanceModal({
  asset, maintenance, onClose, onDone, toast,
}: { asset: Asset; maintenance?: Maintenance; onClose: () => void; onDone: () => void; toast: Toast }) {
  const options = useAssetOptions(toast);
  const [form, setForm] = useState({
    performed_on: maintenance?.performed_on?.slice(0, 10) ?? limaToday(),
    kind: maintenance?.kind ?? "PREVENTIVE",
    description: maintenance?.description ?? "",
    supplier_id: maintenance?.supplier?.id ?? "",
    cost: maintenance ? String(maintenance.cost) : "",
    next_due_on: maintenance?.next_due_on?.slice(0, 10) ?? "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      await apiFetch(maintenance ? `/v1/assets/${asset.id}/maintenances/${maintenance.id}` : `/v1/assets/${asset.id}/maintenances`, {
        method: maintenance ? "PATCH" : "POST",
        headers: ifMatch(asset.lock_version),
        body: JSON.stringify({ ...form, description: form.description.trim(), supplier_id: form.supplier_id || null, cost: num(form.cost) ?? 0, next_due_on: form.next_due_on || null }),
      });
      onDone();
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar el mantenimiento."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={maintenance ? "Corregir mantenimiento" : `Mantenimiento de ${asset.code}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy} permission="assets.manage">{busy ? "Guardando…" : "Guardar"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Fecha" required error={errors.performed_on}>
            <input type="date" className={INPUT} value={form.performed_on} onChange={(e) => set("performed_on", e.target.value)} max={limaToday()} />
          </Field>
          <Field label="Tipo" required error={errors.kind}>
            <PickSelect className={INPUT} ariaLabel="Tipo" value={form.kind} onChange={(value) => set("kind", value)} options={[["PREVENTIVE", "Preventivo"], ["CORRECTIVE", "Correctivo"]]} />
          </Field>
        </div>
        <Field label="Qué se hizo" required error={errors.description}>
          <textarea className={INPUT} rows={2} value={form.description} onChange={(e) => set("description", e.target.value)} maxLength={1000} />
        </Field>
        <Field label="Proveedor" error={errors.supplier_id} hint="Opcional: si lo hizo un tercero.">
          <SearchSelect
            value={form.supplier_id}
            onChange={(value) => set("supplier_id", value)}
            options={[{ value: "", label: "Hecho por la empresa" }, ...(options?.suppliers ?? []).map((supplier) => ({ value: supplier.id, label: supplier.name, hint: supplier.tax_id ?? undefined }))]}
            placeholder="Hecho por la empresa"
            searchPlaceholder="Buscar proveedor…"
          />
        </Field>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Costo (S/)" error={errors.cost} hint="Referencial: el gasto se registra con su comprobante.">
            <input type="number" className={INPUT} value={form.cost} onChange={(e) => set("cost", e.target.value)} min={0} step="0.01" />
          </Field>
          <Field label="Próximo mantenimiento" error={errors.next_due_on} hint="Avisa en «Requiere tu atención» 7 días antes.">
            <input type="date" className={INPUT} value={form.next_due_on} onChange={(e) => set("next_due_on", e.target.value)} min={form.performed_on || undefined} />
          </Field>
        </div>
      </div>
    </Modal>
  );
}

/** En uso ⇄ En reparación. Enviar a reparación pide el motivo. */
export function RepairModal({ asset, onClose, onDone, toast }: { asset: Asset; onClose: () => void; onDone: (asset: Asset, message: string) => void; toast: Toast }) {
  const back = asset.status === "IN_REPAIR";
  const [reason, setReason] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function save() {
    if (!back && !reason.trim()) {
      setError("Indica el motivo de la reparación.");
      return;
    }
    setBusy(true);
    try {
      const saved = await apiFetch<Asset>(`/v1/assets/${asset.id}/transitions`, {
        method: "POST", headers: ifMatch(asset.lock_version), body: JSON.stringify({ to: back ? "ACTIVE" : "IN_REPAIR", reason: reason.trim() || null }),
      });
      onDone(saved, back ? (saved.status === "FULLY_DEPRECIATED" ? "De vuelta: queda como depreciado" : "Activo de vuelta en uso") : "Activo enviado a reparación");
    } catch (err) {
      setError(fieldErrors(err).reason ?? "");
      toast(firstError(err, "No se pudo cambiar el estado."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={back ? `Volver a uso · ${asset.code}` : `Enviar a reparación · ${asset.code}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy} permission="assets.manage">{busy ? "Guardando…" : back ? "Volver a uso" : "Enviar a reparación"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="text-[13px]">{back ? "El activo vuelve a estar disponible." : "Mientras está en reparación sigue depreciándose."}</p>
        {!back && (
          <Field label="Motivo" required error={error}>
            <textarea className={INPUT} rows={2} value={reason} onChange={(e) => { setReason(e.target.value); setError(""); }} maxLength={500} placeholder="Ej.: Pantalla rota, en servicio técnico" />
          </Field>
        )}
      </div>
    </Modal>
  );
}

/** Baja: tipo, fecha, motivo y, en una venta, el precio. Pone al día la depreciación y deja su asiento. */
export function DisposeModal({ asset, onClose, onDone, toast }: { asset: Asset; onClose: () => void; onDone: (asset: Asset) => void; toast: Toast }) {
  const options = useAssetOptions(toast);
  const [form, setForm] = useState({ disposed_on: limaToday(), disposal_type: "", disposal_amount: "", reason: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));
  const sale = form.disposal_type === "SALE";
  const price = Number(form.disposal_amount) || 0;
  const result = useMemo(() => Math.round((price - asset.book_value) * 100) / 100, [price, asset.book_value]);

  async function save() {
    setBusy(true);
    setErrors({});
    try {
      const saved = await apiFetch<Asset>(`/v1/assets/${asset.id}/dispose`, {
        method: "POST", headers: ifMatch(asset.lock_version),
        body: JSON.stringify({ ...form, disposal_type: form.disposal_type || null, disposal_amount: sale ? num(form.disposal_amount) : null, reason: form.reason.trim() }),
      });
      onDone(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo dar de baja el activo."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`Dar de baja ${asset.code}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn variant="danger" onClick={save} disabled={busy || !options} permission="assets.approve">{busy ? "Guardando…" : "Dar de baja"}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <Notice tone="warn">
          La baja no se deshace. Antes se registra la depreciación que falte hasta el mes anterior; luego el activo sale de los libros con su asiento.
        </Notice>
        <Kv rows={[
          ["Costo", money(asset.acquisition_cost)],
          ["Depreciación acumulada", money(asset.accumulated_depreciation)],
          ["Valor en libros hoy", money(asset.book_value)],
        ]} />
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Tipo de baja" required error={errors.disposal_type}>
            <PickSelect className={INPUT} ariaLabel="Tipo de baja" value={form.disposal_type} onChange={(value) => set("disposal_type", value)}
              options={[["", "Seleccionar…"], ...(options?.disposal_types ?? []).map((item): [string, string] => [item.value, item.label])]} />
          </Field>
          <Field label="Fecha" required error={errors.disposed_on}>
            <input type="date" className={INPUT} value={form.disposed_on} onChange={(e) => set("disposed_on", e.target.value)} max={limaToday()} min={asset.in_service_date.slice(0, 10)} />
          </Field>
        </div>
        {sale && (
          <Field label="Precio de venta sin IGV (S/)" required error={errors.disposal_amount}
            hint={price > 0 ? `${result >= 0 ? "Ganancia" : "Pérdida"} frente al valor en libros: ${money(Math.abs(result))}. El comprobante de la venta se emite aparte.` : undefined}>
            <input type="number" className={INPUT} value={form.disposal_amount} onChange={(e) => set("disposal_amount", e.target.value)} min={0.01} step="0.01" />
          </Field>
        )}
        <Field label="Motivo" required error={errors.reason}>
          <textarea className={INPUT} rows={2} value={form.reason} onChange={(e) => set("reason", e.target.value)} maxLength={1000} />
        </Field>
      </div>
    </Modal>
  );
}

/** «Depreciar mes»: lo que hace la tarea del día 1, para el mes elegido (y los meses atrasados). */
export function DepreciateModal({ onClose, onDone, toast }: { onClose: () => void; onDone: (summary: RunSummary) => void; toast: Toast }) {
  const options = useAssetOptions(toast);
  const [period, setPeriod] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const chosen = period || options?.last_closed_period || "";

  async function save() {
    setBusy(true);
    setError("");
    try {
      onDone(await apiFetch<RunSummary>("/v1/assets/depreciation/run", { method: "POST", body: JSON.stringify({ period: chosen }) }));
    } catch (err) {
      setError(fieldErrors(err).period ?? "");
      toast(firstError(err, "No se pudo correr la depreciación."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="Depreciar mes"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || !chosen} permission="assets.manage">{busy ? "Depreciando…" : `Depreciar ${periodLabel(chosen)}`}</Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="text-[13px]">
          Registra la depreciación del mes de cada activo y su asiento (D 6814 · H 3913). Si algún activo tiene meses atrasados, también los pone al día.
          Lo ya registrado no se repite. La tarea mensual lo hace sola el día 1.
        </p>
        <Field label="Hasta el mes" required error={error}>
          <input type="month" className={INPUT} value={chosen} onChange={(e) => setPeriod(e.target.value)} max={options?.current_period} />
        </Field>
      </div>
    </Modal>
  );
}

