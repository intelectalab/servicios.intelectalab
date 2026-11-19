"use client";

import { useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate } from "@/lib/commercial";
import { fieldErrors, firstError } from "@/lib/crm";
import { HOUR_BANK_FREQUENCIES, HOUR_BANK_ROLLOVER, hours, limaToday } from "@/lib/hour-banks";
import { Btn, Field, FormGrid, INPUT, Modal, Notice, SearchSelect } from "@/components/ui/proto";
import type { HourBank, HourBankOptions, HourBankPeriod } from "@/types/hour-banks";

export type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;

/** Versión del registro que se tenía a la vista: si otra persona lo cambió, la API responde 409. */
export const ifMatch = (version: number | undefined) => (version !== undefined ? { "If-Match": String(version) } : undefined);

const currencyName = (currency: string) => (currency === "USD" ? "US$" : "S/");

/** Alta o edición de una bolsa. Al editar, el contrato, la frecuencia y el inicio no cambian. */
export function HourBankFormModal({
  bank, onClose, onSaved, toast,
}: {
  bank?: HourBank;
  onClose: () => void;
  onSaved: (bank: HourBank) => void;
  toast: Toast;
}) {
  const editing = Boolean(bank);
  const [options, setOptions] = useState<HourBankOptions | null>(null);
  const [form, setForm] = useState({
    contracted_service_id: "",
    hours_per_period: bank ? String(bank.hours_per_period) : "",
    frequency: bank?.frequency ?? "MONTHLY",
    rollover: bank?.rollover ?? "NONE",
    max_rollover_hours: bank && bank.rollover === "NEXT_PERIOD" ? String(bank.max_rollover_hours) : "",
    overage_rate: bank ? String(bank.overage_rate) : "",
    alert_pct: bank ? String(bank.alert_pct) : "80",
    starts_on: bank?.starts_on?.slice(0, 10) ?? limaToday(),
    ends_on: bank?.ends_on?.slice(0, 10) ?? "",
    notes: bank?.notes ?? "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (editing) return;
    let cancelled = false;
    apiFetch<HourBankOptions>("/v1/hour-banks/options")
      .then((next) => { if (!cancelled) setOptions(next); })
      .catch(() => { if (!cancelled) toast("No se pudieron cargar los servicios contratados.", "danger"); });
    return () => { cancelled = true; };
  }, [editing, toast]);

  const set = (key: keyof typeof form, value: string) => setForm((current) => ({ ...current, [key]: value }));
  const services = options?.contracted_services ?? [];
  const chosen = services.find((item) => item.id === form.contracted_service_id);
  const currency = bank?.currency ?? chosen?.currency ?? "PEN";
  const rolls = form.rollover === "NEXT_PERIOD";
  const num = (value: string) => (value === "" ? null : Number(value));

  function pickService(id: string) {
    const item = services.find((service) => service.id === id);
    setForm((current) => ({
      ...current,
      contracted_service_id: id,
      // Si el servicio empezó después de hoy, la bolsa rige desde su inicio.
      starts_on: item?.start_date && item.start_date.slice(0, 10) > current.starts_on ? item.start_date.slice(0, 10) : current.starts_on,
    }));
  }

  async function save() {
    setBusy(true);
    setErrors({});
    const common = {
      hours_per_period: num(form.hours_per_period),
      rollover: form.rollover,
      max_rollover_hours: rolls ? num(form.max_rollover_hours) ?? 0 : 0,
      overage_rate: num(form.overage_rate),
      alert_pct: num(form.alert_pct),
      ends_on: form.ends_on || null,
      notes: form.notes.trim() || null,
    };
    const body = editing
      ? common
      : { ...common, contracted_service_id: form.contracted_service_id || null, frequency: form.frequency, starts_on: form.starts_on };
    try {
      const saved = await apiFetch<HourBank>(editing ? `/v1/hour-banks/${bank!.id}` : "/v1/hour-banks", {
        method: editing ? "PATCH" : "POST",
        body: JSON.stringify(body),
        headers: editing ? ifMatch(bank!.lock_version) : undefined,
      });
      onSaved(saved);
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar la bolsa."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={editing ? `Editar ${bank!.code}` : "Nueva bolsa de horas"}
      size="lg"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn onClick={save} disabled={busy || (!editing && !options)} permission={editing ? "hour_banks.manage" : "hour_banks.create"}>
            {busy ? "Guardando…" : editing ? "Guardar cambios" : "Crear bolsa"}
          </Btn>
        </>
      }
    >
      <div className="grid gap-4">
        {editing && <Notice>Los cambios rigen desde el próximo periodo; el actual conserva sus horas incluidas.</Notice>}

        {editing ? (
          <p className="text-[13px]">
            <strong className="font-semibold">{bank!.contract.number} · {bank!.service.name}</strong>
            <span className="app-muted"> · {bank!.customer.name ?? "—"} · {bank!.frequency_label} desde {shortDate(bank!.starts_on)}</span>
          </p>
        ) : (
          <Field label="Contrato y servicio" required error={errors.contracted_service_id}>
            <SearchSelect
              value={form.contracted_service_id}
              onChange={pickService}
              options={services.map((item) => ({
                value: item.id,
                label: `${item.contract_number} · ${item.service}${item.customer ? ` · ${item.customer}` : ""}`,
                hint: item.currency,
              }))}
              placeholder={options ? (services.length ? "Seleccionar…" : "No hay servicios contratados sin bolsa") : "Cargando…"}
              searchPlaceholder="Buscar contrato, servicio o cliente…"
            />
          </Field>
        )}

        <FormGrid>
          <Field label="Horas por periodo" required error={errors.hours_per_period}>
            <input type="number" className={INPUT} value={form.hours_per_period} onChange={(e) => set("hours_per_period", e.target.value)} min={0.5} step="0.5" />
          </Field>
          <Field label="Frecuencia" required error={errors.frequency} hint={editing ? "No se cambia" : undefined}>
            <select className={INPUT} value={form.frequency} onChange={(e) => set("frequency", e.target.value)} disabled={editing}>
              {(options?.frequencies.map((item): [string, string] => [item.value, item.label]) ?? HOUR_BANK_FREQUENCIES).map(([value, label]) => (
                <option key={value} value={value}>{label}</option>
              ))}
            </select>
          </Field>
          <Field label="Umbral de alerta (%)" required error={errors.alert_pct}>
            <input type="number" className={INPUT} value={form.alert_pct} onChange={(e) => set("alert_pct", e.target.value)} min={1} max={100} step="1" />
          </Field>
          <Field label="Arrastre del saldo" required error={errors.rollover}>
            <select className={INPUT} value={form.rollover} onChange={(e) => set("rollover", e.target.value)}>
              {(options?.rollover.map((item): [string, string] => [item.value, item.label]) ?? HOUR_BANK_ROLLOVER).map(([value, label]) => (
                <option key={value} value={value}>{label}</option>
              ))}
            </select>
          </Field>
          <Field label="Tope de arrastre (horas)" error={errors.max_rollover_hours} hint={rolls ? undefined : "Se guarda con «Al periodo siguiente»"}>
            <input type="number" className={INPUT} value={rolls ? form.max_rollover_hours : ""} onChange={(e) => set("max_rollover_hours", e.target.value)} min={0} step="0.5" disabled={!rolls} />
          </Field>
          <Field label={`Tarifa de la hora adicional (${currencyName(currency)})`} required error={errors.overage_rate} hint={chosen || bank ? `Moneda del contrato: ${currency}` : undefined}>
            <input type="number" className={INPUT} value={form.overage_rate} onChange={(e) => set("overage_rate", e.target.value)} min={0.01} step="0.01" />
          </Field>
          <Field label="Desde" required error={errors.starts_on} hint={editing ? "No se cambia" : undefined}>
            <input type="date" className={INPUT} value={form.starts_on} onChange={(e) => set("starts_on", e.target.value)} disabled={editing} />
          </Field>
          <Field label="Hasta" error={errors.ends_on} hint="Opcional">
            <input type="date" className={INPUT} value={form.ends_on} onChange={(e) => set("ends_on", e.target.value)} min={form.starts_on || undefined} />
          </Field>
        </FormGrid>
        <Field label="Notas" error={errors.notes}>
          <textarea className={INPUT} rows={3} value={form.notes} onChange={(e) => set("notes", e.target.value)} maxLength={2000} />
        </Field>
      </div>
    </Modal>
  );
}

type Transition = "ACTIVE" | "SUSPENDED" | "CLOSED";

const TRANSITION_TEXT: Record<Transition, { title: string; confirm: string; done: string }> = {
  ACTIVE: { title: "Reactivar bolsa", confirm: "Reactivar", done: "Bolsa reactivada" },
  SUSPENDED: { title: "Suspender bolsa", confirm: "Suspender", done: "Bolsa suspendida" },
  CLOSED: { title: "Cerrar bolsa", confirm: "Cerrar bolsa", done: "Bolsa cerrada" },
};

/** Suspender, reactivar o cerrar. Suspender y cerrar piden motivo; cerrar avisa que factura el exceso. */
export function HourBankTransitionModal({
  bank, to, onClose, onDone, toast,
}: { bank: HourBank; to: Transition; onClose: () => void; onDone: (bank: HourBank, message: string) => void; toast: Toast }) {
  const [reason, setReason] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const text = TRANSITION_TEXT[to];
  const overage = bank.current?.overage ?? 0;

  async function save() {
    if (to !== "ACTIVE" && !reason.trim()) {
      setError("Indica el motivo.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const next = await apiFetch<HourBank>(`/v1/hour-banks/${bank.id}/transitions`, {
        method: "POST",
        body: JSON.stringify({ to, reason: reason.trim() || null }),
        headers: ifMatch(bank.lock_version),
      });
      onDone(next, text.done);
    } catch (err) {
      const fields = fieldErrors(err);
      setError(fields.reason ?? "");
      toast(firstError(err, "No se pudo cambiar el estado."), "danger");
      if (err instanceof ApiError && err.status === 409) onClose();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={text.title}
      size="sm"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Volver</Btn>
          <Btn variant={to === "ACTIVE" ? "primary" : "danger"} onClick={save} disabled={busy} permission="hour_banks.manage">
            {busy ? "Guardando…" : text.confirm}
          </Btn>
        </>
      }
    >
      <div className="grid gap-3">
        <p className="text-[15px]">{bank.code} · {bank.service.name}</p>
        {to === "CLOSED" && (
          <Notice tone="warn">
            {overage > 0
              ? `Se factura el exceso del periodo abierto (${hours(overage)} h = ${money(overage * bank.overage_rate, bank.currency)}). `
              : "Se cierra el periodo abierto. "}
            La bolsa no se puede reabrir.
          </Notice>
        )}
        {to === "SUSPENDED" && <p className="app-muted text-[13px]">Mientras esté suspendida, las horas aprobadas no se descuentan de la bolsa.</p>}
        {to !== "ACTIVE" && (
          <Field label="Motivo" required error={error}>
            <textarea className={INPUT} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} placeholder="Queda registrado en auditoría" autoFocus />
          </Field>
        )}
      </div>
    </Modal>
  );
}

/** Confirmar el cierre de un periodo terminado: factura el exceso y arrastra el saldo. */
export function ClosePeriodModal({
  bank, period, onClose, onDone, toast,
}: { bank: HourBank; period: HourBankPeriod; onClose: () => void; onDone: () => void; toast: Toast }) {
  const [busy, setBusy] = useState(false);
  const overage = Math.max(0, period.hours_used - period.available);
  const rolled = bank.rollover === "NEXT_PERIOD" ? Math.min(Math.max(0, period.available - period.hours_used), bank.max_rollover_hours) : 0;

  async function save() {
    setBusy(true);
    try {
      await apiFetch(`/v1/hour-banks/${bank.id}/periods/${period.id}/close`, { method: "POST" });
      onDone();
    } catch (err) {
      toast(firstError(err, "No se pudo cerrar el periodo."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`Cerrar periodo ${period.period}`}
      size="sm"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Volver</Btn>
          <Btn onClick={save} disabled={busy} permission="hour_banks.approve">{busy ? "Cerrando…" : "Cerrar periodo"}</Btn>
        </>
      }
    >
      <div className="grid gap-2 text-[13.5px]">
        <p>{bank.code} · {shortDate(period.period_start)} – {shortDate(period.period_end)}</p>
        <p>
          {overage > 0 ? `Se factura el exceso (${hours(overage)} h = ${money(overage * bank.overage_rate, bank.currency)})` : "Sin exceso que facturar"}
          {rolled > 0 ? ` y se arrastran ${hours(rolled)} h al periodo siguiente.` : bank.rollover === "NEXT_PERIOD" ? "; no quedan horas que arrastrar." : "; el saldo no se arrastra."}
        </p>
      </div>
    </Modal>
  );
}
