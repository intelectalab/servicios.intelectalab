"use client";

import { useEffect, useState, type FormEvent } from "react";
import { ArrowLeftRight, CircleCheck, Clock, Copy, Plus, RotateCw, Trash2, TriangleAlert } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { dateTime, fieldErrors, firstError } from "@/lib/crm";
import {
  Badge, Btn, Card, Field, FormGrid, INPUT, Kpi, Kpis, Kv, LoadError, Modal, Notice, PageHead, Screen, TD, TH, Tabs, useToasts,
  type Tone,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type { PaginatedResponse } from "@/types/customer";
import type { AccountingFactRow, AccountingMapping, AccountingSyncStatus } from "@/types/finance";

type Tab = "CONN" | "FACTS" | "MAP";

const TABLE = "proto-tbl w-full border-collapse text-[13px]";

const FACT_STATES: Record<AccountingFactRow["status"], [string, Tone]> = {
  PENDING: ["En cola", "neutral"],
  RETRY: ["Reintentando", "warning"],
  SENT: ["Entregado", "success"],
  DEAD: ["Fallido", "danger"],
};

/** De dónde salió el hecho contable, en palabras. */
const SOURCES: Record<string, string> = {
  INVOICE: "Comprobante de venta",
  PAYMENT: "Cobro",
  REFUND: "Reembolso",
  WITHHOLDING: "Detracción o retención",
  SUPPLIER_INVOICE: "Comprobante de proveedor",
  SUPPLIER_PAYMENT: "Pago a proveedor",
  CASH_EXPENSE: "Gasto de caja",
  BANK_MOVEMENT: "Movimiento bancario",
  TRANSFER: "Transferencia entre cuentas",
  ASSET: "Activo fijo",
  INVENTORY: "Inventario",
};

/** Alta o cambio de la conexión con el SaaS contable. */
function ConnectionModal({ status, onClose, onSaved }: { status: AccountingSyncStatus; onClose: () => void; onSaved: (next: AccountingSyncStatus, secret: string | null) => void }) {
  const [baseUrl, setBaseUrl] = useState(status.base_url ?? "");
  const [token, setToken] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError("");
    setErrors({});
    try {
      const response = await apiFetch<{ status: AccountingSyncStatus; secret: string | null }>("/v1/accounting-sync/connection", {
        method: "PUT",
        body: JSON.stringify({ base_url: baseUrl.trim(), token: token.trim() || null }),
      });
      onSaved(response.status, response.secret);
    } catch (err) {
      const fields = fieldErrors(err);
      setErrors(fields);
      if (!Object.keys(fields).length) setError(firstError(err, "No se pudo guardar la conexión."));
      setSaving(false);
    }
  }

  return (
    <Modal
      title="Conexión con el SaaS contable"
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn type="submit" form="accounting-connection-form" disabled={saving} permission="accounting_sync.manage">{saving ? "Guardando…" : "Guardar"}</Btn>
        </>
      }
    >
      <form id="accounting-connection-form" onSubmit={submit}>
        {error && <Notice tone="warn">{error}</Notice>}
        <p className="app-muted mb-3 text-[12.5px]">
          El ERP le entrega cada asiento como hecho contable, firmado. La dirección debe empezar con https:// y se comprueba al guardar.
        </p>
        <FormGrid>
          <Field
            label="Dirección del SaaS contable" span={3} required error={errors.base_url}
            hint={status.status === "ACTIVE" ? "Para cambiar la dirección, desactiva el envío primero." : "Sin la ruta final: el ERP agrega /api/v1/erp-sync/accounting-facts."}
          >
            <input className={INPUT} value={baseUrl} onChange={(e) => setBaseUrl(e.target.value)} maxLength={300} inputMode="url" placeholder="https://contable.example.com" />
          </Field>
          <Field
            label="Token de servicio" span={3} required={!status.token_set} error={errors.token}
            hint={status.token_set
              ? "Ya hay uno guardado. Déjalo vacío para no cambiarlo."
              : "Se guarda cifrado en el Credential Vault, con su historial. No vuelve a mostrarse."}
          >
            <input
              className={INPUT} type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)}
              maxLength={500} placeholder={status.token_set ? "•••••••• (sin cambios)" : "Pega aquí el token"}
            />
          </Field>
        </FormGrid>
      </form>
    </Modal>
  );
}

/** La clave de firma se muestra una sola vez, al crear la conexión. */
function SecretModal({ secret, onClose }: { secret: string; onClose: () => void }) {
  const { toast, toasts } = useToasts();

  async function copy() {
    try {
      await navigator.clipboard.writeText(secret);
      toast("Clave copiada.");
    } catch {
      toast("No se pudo copiar; selecciónala a mano.", "danger");
    }
  }

  return (
    <Modal title="Clave de firma" onClose={onClose} footer={<Btn onClick={onClose}>Ya la guardé</Btn>}>
      {toasts}
      <Notice tone="warn">Esta clave se muestra una sola vez. Guárdala ahora: con ella el SaaS contable comprueba que cada hecho viene de tu ERP.</Notice>
      <div className="mt-3 flex items-start gap-1.5">
        <code className="min-w-0 flex-1 rounded bg-[var(--app-surface-muted)] px-2 py-1.5 text-[12.5px] [overflow-wrap:anywhere]">{secret}</code>
        <Btn size="sm" variant="ghost" onClick={copy} title="Copiar"><Copy size={14} /></Btn>
      </div>
    </Modal>
  );
}

/** Hechos contables: lo entregado, lo que espera y lo que falló. */
function FactsTable({ status, version, onChanged }: { status: AccountingSyncStatus; version: number; onChanged: () => void }) {
  const { toast, toasts } = useToasts();
  const [state, setState] = useState("");
  const [rows, setRows] = useState<PaginatedResponse<AccountingFactRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState("");

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const p = new URLSearchParams({ per_page: "25" });
      if (state) p.set("status", state);
      try {
        const response = await apiFetch<PaginatedResponse<AccountingFactRow>>(`/v1/accounting-sync/events?${p}`);
        if (!cancelled) { setRows(response); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los hechos contables.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    load();
    return () => { cancelled = true; };
  }, [state, reload, version]);

  async function resend(id: string) {
    setBusy(id);
    try {
      const response = await apiFetch<{ status: string }>(`/v1/accounting-sync/events/${id}/resend`, { method: "POST" });
      toast(response.status === "SENT" ? "Entregado." : "Vuelve a la cola: sale en el próximo minuto.");
      setReload((n) => n + 1);
      onChanged();
    } catch (err) {
      toast(firstError(err, "No se pudo reenviar."), "danger");
    } finally {
      setBusy("");
    }
  }

  if (error) return <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>;

  return (
    <Card
      flush
      actions={
        <PickSelect
          className={`${INPUT} max-w-[200px]`} ariaLabel="Estado" value={state} onChange={setState}
          options={[["", "Todos los estados"], ...Object.entries(FACT_STATES).map(([key, [text]]): [string, string] => [key, text])]}
        />
      }
    >
      {toasts}
      <div className="overflow-x-auto">
        <table className={TABLE}>
          <thead>
            <tr>
              <th className={TH}>Fecha</th>
              <th className={TH}>Origen</th>
              <th className={TH}>Documento</th>
              <th className={TH}>Estado</th>
              <th className={`${TH} text-right`}>Intentos</th>
              <th className={TH}>Resultado</th>
              <th className={TH}></th>
            </tr>
          </thead>
          <tbody>
            {loading && !rows ? (
              <tr><td className={TD} colSpan={7}><span className="app-muted">Cargando…</span></td></tr>
            ) : !rows?.data.length ? (
              <tr><td className={TD} colSpan={7}><span className="app-muted">Todavía no se envió ningún hecho contable.</span></td></tr>
            ) : rows.data.map((fact) => {
              const [text, tone] = FACT_STATES[fact.status];
              return (
                <tr key={fact.id}>
                  <td className={TD} data-label="Fecha"><span className="whitespace-nowrap">{dateTime(fact.created_at)}</span></td>
                  <td className={TD} data-label="Origen">{SOURCES[fact.source_type] ?? fact.source_type}</td>
                  <td className={TD} data-label="Documento"><span className="whitespace-nowrap tabular-nums">{fact.source_number ?? "—"}</span></td>
                  <td className={TD} data-label="Estado"><Badge tone={tone}>{text}</Badge></td>
                  <td className={`${TD} text-right tabular-nums`} data-label="Intentos">{fact.attempts} / {status.max_attempts}</td>
                  <td className={TD} data-label="Resultado">
                    <span className="app-muted text-[12.5px] [overflow-wrap:anywhere]">
                      {fact.status === "SENT" ? `HTTP ${fact.response_code ?? 200}` : fact.last_error ?? (fact.status === "PENDING" ? "Sale en el próximo minuto" : "—")}
                      {fact.status === "RETRY" && fact.next_attempt_at && <small className="block">Próximo intento: {dateTime(fact.next_attempt_at)}</small>}
                    </span>
                  </td>
                  <td className={TD}>
                    {(fact.status === "DEAD" || fact.status === "RETRY") && (
                      <Btn size="sm" variant="ghost" disabled={busy === fact.id} onClick={() => resend(fact.id)} permission="accounting_sync.manage">
                        <RotateCw size={14} />
                        <span>Reenviar</span>
                      </Btn>
                    )}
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

/** Mapeo de cuentas: qué código espera el SaaS contable en lugar del del plan del ERP. */
function MappingTab() {
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<AccountingMapping | null>(null);
  const [rows, setRows] = useState<{ erp_account: string; account: string }[]>([]);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const response = await apiFetch<AccountingMapping>("/v1/accounting-sync/mapping");
        if (!cancelled) { setData(response); setRows(response.mapping); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudo cargar el mapeo de cuentas.");
      }
    }
    load();
    return () => { cancelled = true; };
  }, [reload]);

  async function save() {
    setSaving(true);
    try {
      const response = await apiFetch<AccountingMapping>("/v1/accounting-sync/mapping", {
        method: "PUT",
        body: JSON.stringify({ mapping: rows.filter((r) => r.erp_account && r.account.trim()) }),
      });
      setData(response);
      setRows(response.mapping);
      toast("Mapeo guardado.");
    } catch (err) {
      toast(firstError(err, "No se pudo guardar el mapeo."), "danger");
    } finally {
      setSaving(false);
    }
  }

  if (error) return <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>;
  if (!data) return <Card><p className="app-muted">Cargando cuentas…</p></Card>;

  return (
    <Card
      title="Mapeo de cuentas"
      actions={
        <div className="flex gap-1.5">
          <Btn size="sm" variant="ghost" onClick={() => setRows([...rows, { erp_account: "", account: "" }])} permission="accounting_sync.manage">
            <Plus size={14} />
            <span>Agregar</span>
          </Btn>
          <Btn size="sm" disabled={saving} onClick={save} permission="accounting_sync.manage">{saving ? "Guardando…" : "Guardar"}</Btn>
        </div>
      }
    >
      {toasts}
      <p className="app-muted text-[12.5px]">
        Solo hace falta si el SaaS contable usa otros códigos. Lo que no esté aquí viaja con el código del plan del ERP tal cual. El hecho
        contable lleva los dos códigos, para poder cuadrar.
      </p>

      {rows.length === 0 ? (
        <p className="mt-3 text-[13px]">Sin mapeo: cada asiento sale con las cuentas del plan de la empresa.</p>
      ) : (
        <div className="mt-3 flex flex-col gap-2">
          {rows.map((row, index) => (
            <div key={index} className="flex items-end gap-2">
              <div className="min-w-0 flex-1">
                <PickSelect
                  className={INPUT} ariaLabel="Cuenta del ERP" searchable value={row.erp_account}
                  onChange={(value) => setRows(rows.map((r, i) => (i === index ? { ...r, erp_account: value } : r)))}
                  options={[["", "Elige una cuenta"], ...data.accounts.map((a): [string, string] => [a.code, `${a.code} · ${a.name}`])]}
                />
              </div>
              <span className="app-muted pb-2 text-[13px]">→</span>
              <div className="min-w-0 flex-1">
                <input
                  className={INPUT} value={row.account} maxLength={40} placeholder="Código en el SaaS contable"
                  aria-label="Código en el SaaS contable"
                  onChange={(e) => setRows(rows.map((r, i) => (i === index ? { ...r, account: e.target.value } : r)))}
                />
              </div>
              <Btn size="sm" variant="ghost" title="Quitar" onClick={() => setRows(rows.filter((_, i) => i !== index))} permission="accounting_sync.manage">
                <Trash2 size={14} />
              </Btn>
            </div>
          ))}
        </div>
      )}
    </Card>
  );
}

/** Contabilidad → Integración contable (P-ACC-07): hechos contables enviados al SaaS contable. */
export default function AccountingSync() {
  const { toast, toasts } = useToasts();
  const [status, setStatus] = useState<AccountingSyncStatus | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [editing, setEditing] = useState(false);
  const [secret, setSecret] = useState<string | null>(null);
  const [tab, setTab] = useState<Tab>("CONN");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const response = await apiFetch<AccountingSyncStatus>("/v1/accounting-sync/connection");
        if (!cancelled) { setStatus(response); setError(""); }
      } catch {
        if (!cancelled) setError("No se pudo cargar la integración contable.");
      }
    }
    load();
    return () => { cancelled = true; };
  }, [reload]);

  async function toggle(action: "activate" | "deactivate") {
    setBusy(true);
    try {
      setStatus(await apiFetch<AccountingSyncStatus>(`/v1/accounting-sync/connection/${action}`, { method: "POST" }));
      toast(action === "activate"
        ? "Envío activado: desde ahora cada asiento sale también como hecho contable."
        : "Envío desactivado. Lo que estaba en cola espera, no se pierde.");
    } catch (err) {
      toast(firstError(err, "No se pudo cambiar el estado."), "danger");
    } finally {
      setBusy(false);
    }
  }

  const tabs: [string, string, number | null][] = status
    ? [["CONN", "Conexión", null], ["FACTS", "Hechos enviados", status.counts.queued + status.counts.dead || null], ["MAP", "Mapeo de cuentas", null]]
    : [];

  return (
    <Screen>
      {toasts}
      <PageHead
        title="Integración contable"
        sub="El ERP publica cada asiento como hecho contable al SaaS contable de la empresa. Su contabilidad interna no cambia."
        actions={
          status && status.status !== "NONE" ? (
            status.status === "ACTIVE"
              ? <Btn variant="ghost" disabled={busy} onClick={() => toggle("deactivate")} permission="accounting_sync.manage">Desactivar envío</Btn>
              : <Btn disabled={busy} onClick={() => toggle("activate")} permission="accounting_sync.manage">Activar envío</Btn>
          ) : undefined
        }
      />

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !status ? (
        <Card><p className="app-muted">Cargando integración contable…</p></Card>
      ) : (
        <>
          <Kpis>
            <Kpi
              label="Envío" value={status.status === "ACTIVE" ? "Activo" : status.status === "INACTIVE" ? "Inactivo" : "Sin configurar"}
              icon={<ArrowLeftRight size={16} />} tone={status.status === "ACTIVE" ? "success" : "warning"}
              sub={status.last_event_at ? `Último: ${dateTime(status.last_event_at)}` : undefined}
            />
            <Kpi label="Entregados" value={status.counts.sent} icon={<CircleCheck size={16} />} tone="success" />
            <Kpi label="En cola" value={status.counts.queued} icon={<Clock size={16} />} tone="brand" />
            <Kpi label="Fallidos" value={status.counts.dead} icon={<TriangleAlert size={16} />} tone={status.counts.dead ? "danger" : "brand"} />
          </Kpis>

          {status.status === "ACTIVE" && status.internal_accounting && (
            <Notice tone="info">
              Las dos conviven: el ERP sigue llevando su libro diario y además publica cada asiento. Si la contabilidad la lleva el SaaS
              contable, puedes apagar el módulo Contabilidad en Administración → Módulos y plan; el envío sigue funcionando igual.
            </Notice>
          )}

          <Tabs tabs={tabs} value={tab} onChange={(key) => setTab(key as Tab)} />

          {tab === "CONN" && (
            <Card
              title="Conexión"
              actions={
                <Btn size="sm" variant="ghost" onClick={() => setEditing(true)} permission="accounting_sync.manage">
                  {status.status === "NONE" ? "Configurar" : "Editar"}
                </Btn>
              }
            >
              {status.status === "NONE" ? (
                <>
                  <p className="font-semibold">Todavía no hay un SaaS contable conectado.</p>
                  <p className="app-muted mt-1 text-[13px]">
                    Mientras no lo haya, el ERP solo lleva su contabilidad interna y no publica nada. Conectarlo no cambia lo que ya está
                    registrado: solo empieza a publicar los asientos nuevos.
                  </p>
                </>
              ) : (
                <Kv rows={[
                  ["Dirección", <code key="url" className="text-[12.5px] [overflow-wrap:anywhere]">{status.base_url}</code>],
                  ["Token", status.token_set ? "Guardado en el Credential Vault" : "Falta"],
                  ["Estado", status.status === "ACTIVE" ? "Activo" : "Configurado, sin activar"],
                  status.activated_at ? ["Activado", dateTime(status.activated_at)] : null,
                  ["Qué se envía", "Cada asiento del ERP: ventas, cobros, compras, pagos, caja, banco, depreciación, inventario y extornos. Va cuadrado, con su documento de origen."],
                  ["Si falla", `Se reintenta hasta ${status.max_attempts} veces con espera creciente; después queda en Fallidos para reenviarlo a mano.`],
                ]} />
              )}
            </Card>
          )}

          {tab === "FACTS" && <FactsTable status={status} version={reload} onChanged={() => setReload((n) => n + 1)} />}

          {tab === "MAP" && <MappingTab />}
        </>
      )}

      {editing && status && (
        <ConnectionModal
          status={status}
          onClose={() => setEditing(false)}
          onSaved={(next, newSecret) => {
            setStatus(next);
            setEditing(false);
            if (newSecret) setSecret(newSecret);
          }}
        />
      )}

      {secret && <SecretModal secret={secret} onClose={() => setSecret(null)} />}
    </Screen>
  );
}
