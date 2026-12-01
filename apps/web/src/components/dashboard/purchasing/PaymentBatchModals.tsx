"use client";

import { useEffect, useState } from "react";
import { Download, CheckCircle2, XCircle, Send, Building, ShieldAlert, AlertCircle } from "lucide-react";
import { apiFetch, apiFetchLater } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { PAYMENT_BATCH_FORMATS, PAYMENT_BATCH_STATES } from "@/lib/purchasing";
import { Btn, Chip, Field, INPUT, Modal } from "@/components/ui/proto";
import type { PayAccount, Payable, PaymentBatch, PaymentBatchFormat } from "@/types/purchasing";

type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;

/**
 * Modal para armar un lote de pagos masivos a proveedores.
 */
export function CreatePaymentBatchModal({
  payables,
  onClose,
  onCreated,
  toast,
}: {
  payables: Payable[];
  onClose: () => void;
  onCreated: () => void;
  toast: Toast;
}) {
  const [accounts, setAccounts] = useState<PayAccount[]>([]);
  const [selectedAccount, setSelectedAccount] = useState("");
  const [fileFormat, setFileFormat] = useState<PaymentBatchFormat>("BCP");
  const [paymentDate, setPaymentDate] = useState(() => new Date().toISOString().slice(0, 10));
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const currency = payables[0]?.currency ?? "PEN";
  const totalAmount = payables.reduce((acc, p) => acc + p.balance_amount, 0);

  useEffect(() => {
    apiFetchLater<{ accounts: PayAccount[] }>("/v1/payment-batches/options")
      .then((res) => {
        // Solo cuentas bancarias en la misma moneda que las facturas
        const valid = (res.accounts || []).filter((a) => a.account_type === "BANK" && a.currency === currency);
        setAccounts(valid);
        if (valid.length > 0) setSelectedAccount(valid[0].id);
      })
      .catch(() => undefined);
  }, [currency]);

  async function handleCreate() {
    if (!selectedAccount) {
      setError("Selecciona la cuenta bancaria de cargo.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      await apiFetch("/v1/payment-batches", {
        method: "POST",
        body: JSON.stringify({
          payable_ids: payables.map((p) => p.id),
          financial_account_id: selectedAccount,
          payment_date: paymentDate,
          file_format: fileFormat,
          note: note.trim() || null,
        }),
      });
      toast("Lote de pago creado en borrador", "success");
      onCreated();
      onClose();
    } catch (err: unknown) {
      const msg = err && typeof err === "object" && "message" in err ? String(err.message) : "No se pudo crear el lote de pago.";
      setError(msg);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="Nuevo lote de pago bancario"
      size="md"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose} disabled={busy}>Cancelar</Btn>
          <Btn onClick={handleCreate} disabled={busy || !selectedAccount || accounts.length === 0}>
            {busy ? "Creando..." : "Crear lote de pago"}
          </Btn>
        </>
      }
    >
      <div className="mb-4 rounded-xl border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] p-3 text-[13px]">
        <div className="flex items-center justify-between">
          <span className="app-muted">Facturas seleccionadas:</span>
          <strong>{payables.length}</strong>
        </div>
        <div className="mt-1 flex items-center justify-between border-t border-[color:var(--app-border)] pt-1 text-[14px]">
          <span className="font-medium">Total a pagar:</span>
          <strong className="text-[color:var(--p-brand)]">{money(totalAmount, currency)}</strong>
        </div>
      </div>

      {error && (
        <div className="mb-3 flex items-start gap-2 rounded-lg border border-[var(--p-danger-line)] bg-[var(--p-danger-soft)] p-2.5 text-[12.5px] text-[var(--p-danger-soft-text)]">
          <AlertCircle size={16} className="mt-0.5 shrink-0" />
          <span>{error}</span>
        </div>
      )}

      <div className="grid gap-3.5">
        <Field label="Cuenta de cargo" required>
          {accounts.length === 0 ? (
            <p className="app-muted text-[12.5px]">No hay cuentas bancarias activas en {currency}.</p>
          ) : (
            <select
              className={INPUT}
              value={selectedAccount}
              onChange={(e) => setSelectedAccount(e.target.value)}
            >
              {accounts.map((acc) => (
                <option key={acc.id} value={acc.id}>
                  {acc.name} — Saldo: {money(acc.balance, acc.currency)}
                </option>
              ))}
            </select>
          )}
        </Field>

        <div className="grid grid-cols-2 gap-3">
          <Field label="Formato bancario" required>
            <select
              className={INPUT}
              value={fileFormat}
              onChange={(e) => setFileFormat(e.target.value as PaymentBatchFormat)}
            >
              {PAYMENT_BATCH_FORMATS.map(([fmt, label]) => (
                <option key={fmt} value={fmt}>{label}</option>
              ))}
            </select>
          </Field>

          <Field label="Fecha de pago" required>
            <input
              type="date"
              className={INPUT}
              value={paymentDate}
              onChange={(e) => setPaymentDate(e.target.value)}
            />
          </Field>
        </div>

        <Field label="Glosa / Referencia">
          <input
            type="text"
            className={INPUT}
            placeholder="Ej. Quincena de proveedores o mantenimiento"
            value={note}
            onChange={(e) => setNote(e.target.value)}
            maxLength={255}
          />
        </Field>
      </div>
    </Modal>
  );
}

/**
 * Modal de detalle, aprobación, descarga de archivo plano y confirmación del lote.
 */
export function PaymentBatchDetailModal({
  batchId,
  onClose,
  onChanged,
  onRefresh,
  toast,
}: {
  batchId: string;
  onClose: () => void;
  onChanged: () => void;
  /** Actualiza la lista sin cerrar el detalle (al descargar el archivo se sigue con «Confirmar pago masivo»). */
  onRefresh?: () => void;
  toast: Toast;
}) {
  const [data, setData] = useState<{ batch: PaymentBatch; creator_name: string | null; approver_name: string | null } | null>(null);
  const [busy, setBusy] = useState(false);
  const [rejectionModal, setRejectionModal] = useState(false);
  const [rejectionReason, setRejectionReason] = useState("");
  const [error, setError] = useState("");

  async function load() {
    try {
      const res = await apiFetch<{ batch: PaymentBatch; creator_name: string | null; approver_name: string | null }>(`/v1/payment-batches/${batchId}`);
      setData(res);
    } catch {
      toast("No se pudo cargar el lote de pago.", "danger");
      onClose();
    }
  }

  useEffect(() => {
    let cancelled = false;
    apiFetch<{ batch: PaymentBatch; creator_name: string | null; approver_name: string | null }>(`/v1/payment-batches/${batchId}`)
      .then((res) => { if (!cancelled) setData(res); })
      .catch(() => {
        if (cancelled) return;
        toast("No se pudo cargar el lote de pago.", "danger");
        onClose();
      });
    return () => { cancelled = true; };
    // Solo al cambiar de lote: toast y onClose cambian en cada render del padre.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [batchId]);

  if (!data) return null;
  const { batch, creator_name, approver_name } = data;
  const [stateLabel, stateTone] = stateOf(PAYMENT_BATCH_STATES, batch.status);

  async function handleSubmit() {
    setBusy(true);
    setError("");
    try {
      await apiFetch(`/v1/payment-batches/${batch.id}/submit`, { method: "POST" });
      toast("Lote enviado a aprobación", "success");
      await load();
      onChanged();
    } catch (err: unknown) {
      setError(err && typeof err === "object" && "message" in err ? String(err.message) : "Error al enviar a aprobación.");
    } finally {
      setBusy(false);
    }
  }

  async function handleApprove() {
    setBusy(true);
    setError("");
    try {
      await apiFetch(`/v1/payment-batches/${batch.id}/approve`, { method: "POST" });
      toast("Lote aprobado correctamente", "success");
      await load();
      onChanged();
    } catch (err: unknown) {
      setError(err && typeof err === "object" && "message" in err ? String(err.message) : "Error al aprobar.");
    } finally {
      setBusy(false);
    }
  }

  async function handleReject() {
    if (!rejectionReason.trim()) return;
    setBusy(true);
    try {
      await apiFetch(`/v1/payment-batches/${batch.id}/reject`, {
        method: "POST",
        body: JSON.stringify({ reason: rejectionReason }),
      });
      toast("Lote rechazado", "warning");
      setRejectionModal(false);
      await load();
      onChanged();
    } catch (err: unknown) {
      setError(err && typeof err === "object" && "message" in err ? String(err.message) : "Error al rechazar.");
    } finally {
      setBusy(false);
    }
  }

  async function handleDownloadFile() {
    setBusy(true);
    try {
      const res = await fetch(`/api/v1/payment-batches/${batch.id}/file`, {
        headers: { Authorization: `Bearer ${localStorage.getItem("token") || ""}` },
      });
      if (!res.ok) throw new Error("Error al descargar archivo bancario.");
      const blob = await res.blob();
      const disposition = res.headers.get("Content-Disposition");
      let filename = `lote_${batch.number}.txt`;
      if (disposition && disposition.includes("filename=")) {
        filename = disposition.split("filename=")[1].replace(/"/g, "");
      }
      const url = window.URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
      toast("Archivo bancario descargado", "success");
      await load();
      if (onRefresh) onRefresh();
      else onChanged();
    } catch {
      toast("No se pudo descargar el archivo bancario.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function handleConfirm() {
    if (!confirm(`¿Confirmar el pago masivo del lote ${batch.number}? Esto liquidará las cuentas por pagar asociadas y registrará la salida de dinero.`)) return;
    setBusy(true);
    setError("");
    try {
      await apiFetch(`/v1/payment-batches/${batch.id}/confirm`, { method: "POST" });
      toast("Pago masivo confirmado y liquidado", "success");
      await load();
      onChanged();
    } catch (err: unknown) {
      setError(err && typeof err === "object" && "message" in err ? String(err.message) : "Error al confirmar el pago.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Modal
        title={`Lote de pago ${batch.number}`}
        size="lg"
        onClose={onClose}
        footer={
          <div className="flex w-full flex-wrap items-center justify-between gap-2">
            <Btn variant="ghost" onClick={onClose}>Cerrar</Btn>
            <div className="flex items-center gap-2">
              {batch.status === "DRAFT" && (
                <Btn onClick={handleSubmit} disabled={busy} permission="payment_batches.create">
                  <Send size={15} />
                  <span>Enviar a aprobación</span>
                </Btn>
              )}
              {batch.status === "SUBMITTED" && (
                <>
                  <Btn variant="secondary" onClick={() => setRejectionModal(true)} disabled={busy} permission="payment_batches.approve">
                    <XCircle size={15} />
                    <span>Rechazar</span>
                  </Btn>
                  <Btn onClick={handleApprove} disabled={busy} permission="payment_batches.approve">
                    <CheckCircle2 size={15} />
                    <span>Aprobar lote</span>
                  </Btn>
                </>
              )}
              {(batch.status === "APPROVED" || batch.status === "SENT") && (
                <>
                  <Btn variant="secondary" onClick={handleDownloadFile} disabled={busy} permission="payment_batches.view">
                    <Download size={15} />
                    <span>Descargar archivo {batch.file_format}</span>
                  </Btn>
                  <Btn onClick={handleConfirm} disabled={busy} permission="payment_batches.confirm">
                    <CheckCircle2 size={15} />
                    <span>Confirmar pago masivo</span>
                  </Btn>
                </>
              )}
            </div>
          </div>
        }
      >
        {error && (
          <div className="mb-4 flex items-start gap-2 rounded-lg border border-[var(--p-danger-line)] bg-[var(--p-danger-soft)] p-3 text-[12.5px] text-[var(--p-danger-soft-text)]">
            <ShieldAlert size={18} className="mt-0.5 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div className="rounded-xl border border-[color:var(--app-border)] p-2.5">
            <span className="app-muted block text-[11px] uppercase tracking-wide">Estado</span>
            <Chip tone={stateTone}>{stateLabel}</Chip>
          </div>
          <div className="rounded-xl border border-[color:var(--app-border)] p-2.5">
            <span className="app-muted block text-[11px] uppercase tracking-wide">Monto total</span>
            <strong className="text-[14px] font-semibold">{money(batch.total_amount, batch.currency)}</strong>
          </div>
          <div className="rounded-xl border border-[color:var(--app-border)] p-2.5">
            <span className="app-muted block text-[11px] uppercase tracking-wide">Formato</span>
            <strong className="text-[13px]">{batch.file_format}</strong>
          </div>
          <div className="rounded-xl border border-[color:var(--app-border)] p-2.5">
            <span className="app-muted block text-[11px] uppercase tracking-wide">Fecha pago</span>
            <span className="text-[13px]">{shortDate(batch.payment_date)}</span>
          </div>
        </div>

        <div className="mb-4 flex items-center gap-3 rounded-xl border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] p-3 text-[12.5px]">
          <Building size={18} className="text-[color:var(--p-brand)]" />
          <div className="min-w-0 flex-1">
            <span className="app-muted block">Cuenta de cargo:</span>
            <strong>{batch.account?.name ?? "Cuenta bancaria"}</strong>
            {batch.account?.account_number && (
              <span className="app-muted ml-2 font-mono">({batch.account.account_number})</span>
            )}
          </div>
          <div className="text-right text-[12px]">
            {creator_name && <span className="app-muted block">Armado por: {creator_name}</span>}
            {approver_name && <span className="text-[color:var(--p-success-text)] block">Aprobado por: {approver_name}</span>}
          </div>
        </div>

        {batch.rejection_reason && (
          <div className="mb-4 rounded-xl border border-[var(--p-danger-line)] bg-[var(--p-danger-soft)] p-3 text-[12.5px] text-[var(--p-danger-soft-text)]">
            <strong>Motivo de rechazo:</strong> {batch.rejection_reason}
          </div>
        )}

        <h4 className="mb-2 text-[13px] font-semibold">Comprobantes incluidos ({batch.items?.length ?? 0})</h4>
        <div className="max-h-[280px] overflow-y-auto rounded-xl border border-[color:var(--app-border)]">
          <table className="w-full border-collapse text-[12.5px]">
            <thead>
              <tr className="border-b border-[color:var(--app-border)] bg-[var(--app-surface-muted)] text-left text-[11.5px] font-medium text-[color:var(--app-muted)]">
                <th className="p-2.5 pl-3">Comprobante</th>
                <th className="p-2.5">Proveedor</th>
                <th className="p-2.5">Banco y cuenta abono</th>
                <th className="p-2.5 pr-3 text-right">Monto</th>
              </tr>
            </thead>
            <tbody>
              {(batch.items || []).map((item) => (
                <tr key={item.id} className="border-b border-[color:var(--app-border)] last:border-b-0 hover:bg-[var(--app-surface-muted)]">
                  <td className="p-2.5 pl-3 font-medium">
                    {item.payable?.invoice?.doc_number ?? "Factura"}
                  </td>
                  <td className="p-2.5">
                    <span>{item.beneficiary_name}</span>
                  </td>
                  <td className="p-2.5 font-mono text-[11px]">
                    <span className="app-muted">{item.beneficiary_bank}: </span>
                    {item.beneficiary_account || item.beneficiary_cci || "Sin cuenta"}
                  </td>
                  <td className="p-2.5 pr-3 text-right font-semibold tabular-nums">
                    {money(item.amount, batch.currency)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Modal>

      {rejectionModal && (
        <Modal
          title="Rechazar lote de pago"
          size="sm"
          onClose={() => setRejectionModal(false)}
          footer={
            <>
              <Btn variant="ghost" onClick={() => setRejectionModal(false)} disabled={busy}>Cancelar</Btn>
              <Btn variant="secondary" onClick={handleReject} disabled={busy || !rejectionReason.trim()}>
                Rechazar lote
              </Btn>
            </>
          }
        >
          <Field label="Motivo del rechazo" required>
            <textarea
              className={`${INPUT} min-h-[90px]`}
              placeholder="Indica qué debe corregirse en el lote..."
              value={rejectionReason}
              onChange={(e) => setRejectionReason(e.target.value)}
              autoFocus
            />
          </Field>
        </Modal>
      )}
    </>
  );
}
