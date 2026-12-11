"use client";

import { useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { CircleCheck, Clock, Copy, CreditCard, Pencil, TriangleAlert, Wallet } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import { dateTime, fieldErrors, firstError } from "@/lib/crm";
import { useAccess } from "@/lib/access-context";
import {
  Badge, Btn, Card, Field, FormGrid, INPUT, Kpi, Kpis, Kv, LoadError, Modal, Notice, PageHead, Screen, TD, TH, Tabs, useToasts,
  type Tone,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type { PaginatedResponse } from "@/types/customer";
import type { PaymentGatewayRow, PaymentGatewaysData, PaymentIntentRow } from "@/types/finance";

type Tab = "PROV" | "INTENTS";

const TABLE = "proto-tbl w-full border-collapse text-[13px]";

const GATEWAY_STATES: Record<PaymentGatewayRow["status"], [string, Tone]> = {
  NONE: ["Sin configurar", "muted"],
  INACTIVE: ["Configurada, inactiva", "warning"],
  ACTIVE: ["Activa", "success"],
};

const INTENT_STATES: Record<PaymentIntentRow["status"], [string, Tone]> = {
  CREATED: ["Abriendo", "neutral"],
  PENDING: ["En proceso", "info"],
  PAID: ["Pagado", "success"],
  FAILED: ["Fallido", "danger"],
  CANCELLED: ["Cancelado", "muted"],
  EXPIRED: ["Vencido", "muted"],
};

/** Qué le pide cada proveedor y de dónde lo saca la empresa. */
const HELP: Record<PaymentGatewayRow["provider"], { merchant: string; secret: string; webhook?: string; note: string }> = {
  izipay: {
    merchant: "Identificador de la tienda (USERNAME)",
    secret: "Clave de la API (PASSWORD)",
    webhook: "Clave HMAC-SHA256",
    note: "Izipay entrega cuatro datos, distintos para pruebas y para producción. El pago se dibuja dentro del portal, así que la tarjeta nunca pasa por el ERP.",
  },
  mercadopago: {
    merchant: "Identificador de la aplicación",
    secret: "Access token",
    webhook: "Clave secreta de los webhooks",
    note: "La clave de los webhooks aparece en «Tus integraciones» al configurar las notificaciones. Sin ella no se puede comprobar que un aviso viene de Mercado Pago.",
  },
  paypal: {
    merchant: "Client ID",
    secret: "Client secret",
    note: "PayPal verifica la firma de sus avisos con el id del webhook que configures en su panel, así que ese id también hace falta.",
  },
};

/** Alta o cambio de una pasarela. Los secretos no vuelven del servidor: vacío = sin cambios. */
function GatewayModal({ row, onClose, onSaved }: { row: PaymentGatewayRow; onClose: () => void; onSaved: (next: PaymentGatewaysData) => void }) {
  const help = HELP[row.provider];
  const [environment, setEnvironment] = useState<string>(row.environment);
  const [merchantId, setMerchantId] = useState(row.merchant_id ?? "");
  const [publicKey, setPublicKey] = useState(row.public_key ?? "");
  const [secret, setSecret] = useState("");
  const [webhookSecret, setWebhookSecret] = useState("");
  const [webhookId, setWebhookId] = useState(row.webhook_id ?? "");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError("");
    setErrors({});
    try {
      onSaved(await apiFetch<PaymentGatewaysData>(`/v1/payment-gateways/${row.provider}`, {
        method: "PUT",
        body: JSON.stringify({
          environment,
          merchant_id: merchantId.trim(),
          public_key: publicKey.trim() || null,
          secret: secret.trim() || null,
          webhook_secret: webhookSecret.trim() || null,
          webhook_id: webhookId.trim() || null,
        }),
      }));
    } catch (err) {
      const fields = fieldErrors(err);
      setErrors(fields);
      if (!Object.keys(fields).length) setError(firstError(err, "No se pudo guardar la pasarela."));
      setSaving(false);
    }
  }

  const secretHint = (set: boolean) => set
    ? "Ya hay una guardada. Déjala vacía para no cambiarla."
    : "Se guarda cifrada en el Credential Vault. No vuelve a mostrarse.";

  return (
    <Modal
      title={`Configurar ${row.name}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn type="submit" form="gateway-form" disabled={saving} permission="payment_gateways.manage">{saving ? "Guardando…" : "Guardar"}</Btn>
        </>
      }
    >
      <form id="gateway-form" onSubmit={submit}>
        {error && <Notice tone="warn">{error}</Notice>}
        <p className="app-muted mb-3 text-[12.5px]">{help.note}</p>
        <FormGrid>
          <Field label="Entorno" error={errors.environment} hint={row.status === "ACTIVE" ? "Para cambiar de entorno, desactiva la pasarela primero." : undefined}>
            <PickSelect
              className={INPUT} ariaLabel="Entorno" value={environment} onChange={setEnvironment}
              options={[["TEST", "Pruebas"], ["PRODUCTION", "Producción"]]}
            />
          </Field>
          <Field label={help.merchant} span={2} required error={errors.merchant_id}>
            <input className={INPUT} value={merchantId} onChange={(e) => setMerchantId(e.target.value)} maxLength={200} autoComplete="off" />
          </Field>
          {row.provider === "izipay" && (
            <Field label="Clave pública" span={3} required error={errors.public_key} hint="No es secreta: la usa el navegador para dibujar el formulario de pago.">
              <input className={INPUT} value={publicKey} onChange={(e) => setPublicKey(e.target.value)} maxLength={300} autoComplete="off" />
            </Field>
          )}
          <Field label={help.secret} span={3} required={!row.secret_set} error={errors.secret} hint={secretHint(row.secret_set)}>
            <input
              className={INPUT} type="password" autoComplete="off" value={secret} onChange={(e) => setSecret(e.target.value)}
              maxLength={500} placeholder={row.secret_set ? "•••••••• (sin cambios)" : "Pega aquí la clave"}
            />
          </Field>
          {help.webhook && (
            <Field label={help.webhook} span={3} required={!row.webhook_secret_set} error={errors.webhook_secret} hint={secretHint(row.webhook_secret_set)}>
              <input
                className={INPUT} type="password" autoComplete="off" value={webhookSecret} onChange={(e) => setWebhookSecret(e.target.value)}
                maxLength={500} placeholder={row.webhook_secret_set ? "•••••••• (sin cambios)" : "Pega aquí la clave"}
              />
            </Field>
          )}
          {row.provider === "paypal" && (
            <Field label="Id del webhook de PayPal" span={3} required error={errors.webhook_id} hint="Lo da su panel al crear el webhook con la dirección de abajo.">
              <input className={INPUT} value={webhookId} onChange={(e) => setWebhookId(e.target.value)} maxLength={100} autoComplete="off" placeholder="WH-0000000000000000" />
            </Field>
          )}
        </FormGrid>
      </form>
    </Modal>
  );
}

/** Tarjeta de un proveedor: estado, datos, dirección del aviso y acciones. */
function GatewayCard({ row, onEdit, onChanged }: { row: PaymentGatewayRow; onEdit: () => void; onChanged: (next: PaymentGatewaysData) => void }) {
  const { toast, toasts } = useToasts();
  const [busy, setBusy] = useState(false);
  const [label, tone] = GATEWAY_STATES[row.status];

  async function toggle(action: "activate" | "deactivate") {
    setBusy(true);
    try {
      onChanged(await apiFetch<PaymentGatewaysData>(`/v1/payment-gateways/${row.provider}/${action}`, { method: "POST" }));
      toast(action === "activate" ? `${row.name} activada: el portal ya la ofrece.` : `${row.name} desactivada.`);
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar el estado."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function copyUrl() {
    if (!row.webhook_url) return;
    try {
      await navigator.clipboard.writeText(row.webhook_url);
      toast("Dirección copiada: pégala en el panel del proveedor.");
    } catch {
      toast("No se pudo copiar; selecciónala a mano.", "danger");
    }
  }

  const missing = row.status !== "NONE" && (!row.secret_set || (row.needs_webhook_secret && !row.webhook_secret_set));

  return (
    <section className="app-surface flex flex-col rounded-xl p-4 shadow-[0_1px_2px_rgba(16,24,40,.05),0_2px_8px_rgba(16,24,40,.06)]">
      {toasts}
      <div className="flex items-start justify-between gap-3">
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-[var(--p-brand-soft)] text-[color:var(--p-brand)]"><CreditCard size={18} /></span>
          <strong className="min-w-0 font-semibold [overflow-wrap:anywhere]">{row.name}</strong>
        </div>
        <Badge tone={tone}>{label}</Badge>
      </div>

      {row.status === "NONE" ? (
        <p className="app-muted mt-2 text-[12.5px]">{HELP[row.provider].note}</p>
      ) : (
        <dl className="mt-3 grid grid-cols-[112px_1fr] gap-x-2 gap-y-1.5 text-[12.5px]">
          <dt className="app-muted">Entorno</dt>
          <dd>{row.environment === "PRODUCTION" ? "Producción" : "Pruebas"}</dd>
          <dt className="app-muted">Comercio</dt>
          <dd className="[overflow-wrap:anywhere]">{row.merchant_id ?? "—"}</dd>
          <dt className="app-muted">Credenciales</dt>
          <dd>
            {row.secret_set ? "Clave guardada" : <span className="text-[color:var(--p-danger-text)]">Falta la clave</span>}
            {row.needs_webhook_secret && <> · {row.webhook_secret_set ? "firma guardada" : <span className="text-[color:var(--p-danger-text)]">falta la firma</span>}</>}
          </dd>
          <dt className="app-muted">Último aviso</dt>
          <dd>{row.last_event_at ? dateTime(row.last_event_at) : <span className="app-muted">Ninguno todavía</span>}</dd>
        </dl>
      )}

      {row.webhook_url && (
        <div className="mt-3">
          <p className="app-muted text-[11.5px] font-semibold uppercase tracking-wide">Dirección para sus avisos</p>
          <div className="mt-1 flex items-start gap-1.5">
            <code className="min-w-0 flex-1 rounded bg-[var(--app-surface-muted)] px-1.5 py-1 text-[11.5px] [overflow-wrap:anywhere]">{row.webhook_url}</code>
            <Btn size="sm" variant="ghost" onClick={copyUrl} title="Copiar la dirección"><Copy size={14} /></Btn>
          </div>
          <p className="app-muted mt-1 text-[11.5px]">Pégala en el panel del proveedor; sin eso, los pagos no se confirman solos.</p>
        </div>
      )}

      {missing && <p className="mt-3 text-xs text-[color:var(--p-warning-text)]">Faltan credenciales: no se puede activar.</p>}
      {row.status === "ACTIVE" && row.environment === "TEST" && (
        <p className="mt-3 text-xs text-[color:var(--p-warning-text)]">Está activa en pruebas: los pagos del portal no son reales.</p>
      )}

      <div className="mt-auto flex flex-wrap gap-1.5 pt-3">
        <Btn size="sm" variant="ghost" onClick={onEdit} permission="payment_gateways.manage">
          <Pencil size={14} />
          <span>{row.status === "NONE" ? "Configurar" : "Editar"}</span>
        </Btn>
        {row.status === "INACTIVE" && (
          <Btn size="sm" disabled={busy} onClick={() => toggle("activate")} permission="payment_gateways.manage">Activar</Btn>
        )}
        {row.status === "ACTIVE" && (
          <Btn size="sm" variant="ghost" disabled={busy} onClick={() => toggle("deactivate")} permission="payment_gateways.manage">Desactivar</Btn>
        )}
      </div>
    </section>
  );
}

/** Intentos de pago del portal. */
function IntentsTable() {
  const [status, setStatus] = useState("");
  const [rows, setRows] = useState<PaginatedResponse<PaymentIntentRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const { can } = useAccess();

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const p = new URLSearchParams({ per_page: "25" });
      if (status) p.set("status", status);
      try {
        const response = await apiFetch<PaginatedResponse<PaymentIntentRow>>(`/v1/payment-gateways/intents?${p}`);
        if (!cancelled) { setRows(response); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los intentos de pago.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
  }, [status, reload]);

  if (error) return <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>;

  return (
    <Card
      flush
      actions={
        <PickSelect
          className={`${INPUT} max-w-[200px]`} ariaLabel="Estado" value={status} onChange={setStatus}
          options={[["", "Todos los estados"], ...Object.entries(INTENT_STATES).map(([key, [text]]): [string, string] => [key, text])]}
        />
      }
    >
      <div className="overflow-x-auto">
        <table className={TABLE}>
          <thead>
            <tr>
              <th className={TH}>Fecha</th>
              <th className={TH}>Comprobante</th>
              <th className={TH}>Pasarela</th>
              <th className={`${TH} text-right`}>Importe</th>
              <th className={TH}>Estado</th>
              <th className={TH}>Cobro</th>
              <th className={TH}>Detalle</th>
            </tr>
          </thead>
          <tbody>
            {loading && !rows ? (
              <tr><td className={TD} colSpan={7}><span className="app-muted">Cargando…</span></td></tr>
            ) : !rows?.data.length ? (
              <tr><td className={TD} colSpan={7}><span className="app-muted">Todavía no hay pagos en línea.</span></td></tr>
            ) : rows.data.map((intent) => {
              const [text, tone] = INTENT_STATES[intent.status];
              return (
                <tr key={intent.id}>
                  <td className={TD} data-label="Fecha"><span className="whitespace-nowrap">{dateTime(intent.created_at)}</span></td>
                  <td className={TD} data-label="Comprobante"><span className="whitespace-nowrap font-semibold tabular-nums">{intent.invoice_number ?? "—"}</span></td>
                  <td className={TD} data-label="Pasarela">{intent.provider}</td>
                  <td className={`${TD} text-right tabular-nums`} data-label="Importe">{money(intent.amount, intent.currency)}</td>
                  <td className={TD} data-label="Estado"><Badge tone={tone}>{text}</Badge></td>
                  <td className={TD} data-label="Cobro">
                    {intent.payment_number
                      ? (can("payments.view")
                        ? <Link href="/payments" className="whitespace-nowrap tabular-nums text-[color:var(--p-brand-text)] hover:underline">{intent.payment_number}</Link>
                        : <span className="whitespace-nowrap tabular-nums">{intent.payment_number}</span>)
                      : <span className="app-muted">—</span>}
                  </td>
                  <td className={TD} data-label="Detalle">
                    <span className="app-muted text-[12.5px] [overflow-wrap:anywhere]">
                      {intent.failure_reason ?? intent.provider_reference ?? "—"}
                    </span>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

/** Finanzas → Pasarelas de pago: conectar Izipay, Mercado Pago o PayPal y seguir los pagos del portal. */
export default function PaymentGateways() {
  const [data, setData] = useState<PaymentGatewaysData | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [editing, setEditing] = useState<PaymentGatewayRow | null>(null);
  const [tab, setTab] = useState<Tab>("PROV");

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const response = await apiFetch<PaymentGatewaysData>("/v1/payment-gateways");
        if (!cancelled) { setData(response); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudieron cargar las pasarelas de pago.");
      }
    }
    load();
    return () => { cancelled = true; };
  }, [reload]);

  const active = data?.providers.filter((p) => p.status === "ACTIVE").length ?? 0;

  const tabs: [string, string, number | null][] = data
    ? [["PROV", "Pasarelas", data.providers.length], ["INTENTS", "Pagos del portal", data.intents.paid + data.intents.pending + data.intents.failed]]
    : [];

  return (
    <Screen>
      <PageHead
        title="Pasarelas de pago"
        sub="El cliente paga sus comprobantes desde el portal. El cobro lo confirma el proveedor, nunca el navegador."
      />

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !data ? (
        <Card><p className="app-muted">Cargando pasarelas…</p></Card>
      ) : (
        <>
          <Kpis>
            <Kpi label="Pasarelas activas" value={active} icon={<Wallet size={16} />} tone={active ? "success" : "warning"} sub={active ? "El portal ya puede cobrar" : "El portal todavía no puede cobrar"} />
            <Kpi label="Pagados" value={data.intents.paid} icon={<CircleCheck size={16} />} tone="success" />
            <Kpi label="En proceso" value={data.intents.pending} icon={<Clock size={16} />} tone="brand" />
            <Kpi label="Fallidos" value={data.intents.failed} icon={<TriangleAlert size={16} />} tone={data.intents.failed ? "danger" : "brand"} />
          </Kpis>

          {!active && (
            <Notice tone="warn">
              Mientras no haya una pasarela activa, el botón «Pagar en línea» del portal avisa al cliente que todavía no se puede pagar por ahí.
            </Notice>
          )}

          <Tabs tabs={tabs} value={tab} onChange={(key) => setTab(key as Tab)} />

          {tab === "PROV" && (
            <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
              {data.providers.map((row) => (
                <GatewayCard key={row.provider} row={row} onEdit={() => setEditing(row)} onChanged={setData} />
              ))}
            </div>
          )}

          {tab === "INTENTS" && <IntentsTable />}

          {tab === "PROV" && (
            <Card title="Antes de activar en producción">
              <Kv rows={[
                ["Dirección del aviso", "Cada pasarela tiene la suya, en su tarjeta. Hay que pegarla en el panel del proveedor: sin eso, el pago del cliente no se confirma solo."],
                ["Prueba primero", "Deja la pasarela en «Pruebas», paga un comprobante de prueba desde el portal y comprueba que aparece su cobro en Cobros."],
                ["Si un aviso se pierde", "Cada 5 minutos el sistema le pregunta a la pasarela por los pagos que quedaron abiertos, así que un aviso perdido no deja el pago colgado."],
                ["Dinero que no cuadra", "Si el proveedor informa un importe distinto al del intento, no se registra cobro y el intento queda fallido con su motivo, para revisarlo a mano."],
              ]} />
            </Card>
          )}
        </>
      )}

      {editing && (
        <GatewayModal
          row={editing}
          onClose={() => setEditing(null)}
          onSaved={(next) => { setData(next); setEditing(null); }}
        />
      )}
    </Screen>
  );
}
