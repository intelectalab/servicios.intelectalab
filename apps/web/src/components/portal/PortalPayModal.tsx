"use client";

import { useEffect, useRef, useState } from "react";
import { ExternalLink, Wallet } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money } from "@/lib/commercial";
import type { PortalReceivable } from "@/lib/portal";
import { Badge, Btn, LoadError, Modal, Notice } from "@/components/ui/proto";

/** Pasarela activa de la empresa. */
type Provider = { provider: string; name: string; environment: "TEST" | "PRODUCTION" };

/** Lo que devuelve la API al abrir el pago. */
type Start =
  | { kind: "redirect"; intent_id: string; reference: string; amount: number; currency: string; url: string }
  | { kind: "form"; intent_id: string; reference: string; amount: number; currency: string; form_token: string; public_key: string; endpoint: string };

function errorText(err: unknown, fallback: string) {
  return err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : fallback;
}

/**
 * «Pagar en línea» del portal. Paga **un comprobante a la vez**: cada pago queda atado a su
 * comprobante, que es lo que permite aplicarlo sin que nadie tenga que cuadrarlo a mano.
 *
 * Según la pasarela, el pago se abre de dos formas:
 * - `redirect` (Mercado Pago, PayPal): se lleva al cliente al sitio del proveedor.
 * - `form` (Izipay): el formulario se dibuja aquí mismo con su librería, así que la tarjeta no pasa
 *   por el ERP ni por el portal.
 *
 * El portal nunca da un pago por hecho: quien lo confirma es el proveedor, con su aviso firmado.
 * Al volver, se consulta el intento y se dice lo que el servidor diga, no lo que diga el navegador.
 */
export function PortalPayModal({
  rows, companyName, onClose, onDone,
}: {
  rows: PortalReceivable[];
  companyName: string;
  onClose: () => void;
  onDone: () => void;
}) {
  const [providers, setProviders] = useState<Provider[] | null>(null);
  const [provider, setProvider] = useState("");
  const [invoiceId, setInvoiceId] = useState(rows[0]?.invoice_id ?? "");
  const [loadError, setLoadError] = useState("");
  const [error, setError] = useState("");
  const [starting, setStarting] = useState(false);
  const [started, setStarted] = useState<Start | null>(null);
  const [reload, setReload] = useState(0);
  const formHost = useRef<HTMLDivElement>(null);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const response = await apiFetch<{ providers: Provider[] }>("/v1/portal/payment-gateways");
        if (cancelled) return;
        setProviders(response.providers);
        setProvider(response.providers[0]?.provider ?? "");
        setLoadError("");
      } catch {
        if (!cancelled) setLoadError("No se pudieron cargar las formas de pago.");
      }
    }
    load();
    return () => { cancelled = true; };
  }, [reload]);

  // Izipay dibuja su formulario con su propia librería, cargada con la clave pública del comercio.
  useEffect(() => {
    if (started?.kind !== "form" || !formHost.current) return;
    let cancelled = false;

    const script = document.createElement("script");
    script.src = `${started.endpoint}/static/js/krypton-client/V4.0/stable/kr-payment-form.min.js`;
    script.setAttribute("kr-public-key", started.public_key);
    script.setAttribute("kr-post-url-success", "");
    script.onerror = () => { if (!cancelled) setError("No se pudo cargar el formulario de pago. Vuelve a intentarlo."); };
    document.head.appendChild(script);

    const container = document.createElement("div");
    container.className = "kr-embedded";
    container.setAttribute("kr-form-token", started.form_token);
    container.innerHTML = '<div class="kr-pan"></div><div class="kr-expiry"></div><div class="kr-security-code"></div><button class="kr-payment-button"></button><div class="kr-form-error"></div>';
    formHost.current.replaceChildren(container);

    return () => {
      cancelled = true;
      script.remove();
    };
  }, [started]);

  const chosen = rows.find((row) => row.invoice_id === invoiceId) ?? rows[0];
  const total = rows.reduce((sum, row) => sum + row.balance_amount, 0);
  const currency = rows[0]?.currency ?? "PEN";

  async function start() {
    if (!provider || !chosen) return;
    setStarting(true);
    setError("");
    try {
      const response = await apiFetch<Start>(`/v1/portal/invoices/${chosen.invoice_id}/pay`, {
        method: "POST",
        body: JSON.stringify({ provider }),
      });
      setStarted(response);
      // Con redirección se sale del portal; al volver, la pantalla se recarga y muestra el saldo real.
      if (response.kind === "redirect") window.location.href = response.url;
    } catch (err) {
      setError(errorText(err, "No se pudo abrir el pago. Vuelve a intentarlo en unos minutos."));
    } finally {
      setStarting(false);
    }
  }

  const selected = providers?.find((p) => p.provider === provider);

  return (
    <Modal
      title="Pagar en línea"
      size={started?.kind === "form" ? "md" : "sm"}
      onClose={() => { onClose(); if (started) onDone(); }}
      footer={
        started?.kind === "form" ? (
          <Btn variant="ghost" onClick={() => { onClose(); onDone(); }}>Cerrar</Btn>
        ) : (
          <>
            <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
            <Btn
              disabled={!provider || starting || !chosen || !!started}
              title={provider ? undefined : "Elige una forma de pago"}
              onClick={start}
            >
              {starting ? "Abriendo…" : <><Wallet size={15} /> Pagar {chosen ? money(chosen.balance_amount, chosen.currency) : ""}</>}
            </Btn>
          </>
        )
      }
    >
      {loadError ? (
        <LoadError text={loadError} onRetry={() => setReload((n) => n + 1)} />
      ) : !providers ? (
        <p className="app-muted">Cargando formas de pago…</p>
      ) : providers.length === 0 ? (
        <>
          <Notice>El pago en línea aún no está disponible: {companyName} todavía no activó su pasarela de pagos.</Notice>
          <p>
            Para pagar <strong className="tabular-nums">{money(total, currency)}</strong> usa las cuentas que figuran en tus comprobantes o
            coordina con tu ejecutivo. Cuando registremos tu pago, verás el saldo actualizado aquí.
          </p>
        </>
      ) : started?.kind === "form" ? (
        <>
          {error && <Notice tone="warn">{error}</Notice>}
          <p className="text-[13px]">
            Pagando <strong className="tabular-nums">{money(started.amount, started.currency)}</strong> del comprobante{" "}
            <strong className="tabular-nums">{chosen?.invoice_number ?? "—"}</strong>.
          </p>
          <div ref={formHost} className="mt-3" />
          <p className="app-muted mt-3 text-xs">
            Los datos de tu tarjeta van directo a la pasarela: no pasan por este portal. El saldo se actualiza cuando el proveedor confirma
            el pago, puede tardar unos segundos.
          </p>
        </>
      ) : (
        <>
          {error && <Notice tone="warn">{error}</Notice>}

          {rows.length > 1 ? (
            <>
              <p className="text-[13px]">
                Seleccionaste {rows.length} comprobantes por <strong className="tabular-nums">{money(total, currency)}</strong>. El pago en
                línea se hace de uno en uno; elige con cuál empezar.
              </p>
              <div className="mt-2 flex flex-col gap-1.5">
                {rows.map((row) => (
                  <label key={row.id} className="flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-[color:var(--app-border)] px-3 py-2 text-[13px]">
                    <span className="flex min-w-0 items-center gap-2">
                      <input
                        type="radio" name="portal-pay-invoice" className="h-4 w-4 accent-[#1B8FC9]"
                        checked={row.invoice_id === invoiceId} onChange={() => setInvoiceId(row.invoice_id)}
                      />
                      <span className="tabular-nums font-semibold">{row.invoice_number ?? "—"}</span>
                      {row.overdue && <Badge tone="danger">Vencido</Badge>}
                    </span>
                    <strong className="tabular-nums">{money(row.balance_amount, row.currency)}</strong>
                  </label>
                ))}
              </div>
            </>
          ) : (
            <p className="text-[13px]">
              Vas a pagar <strong className="tabular-nums">{money(chosen?.balance_amount ?? 0, chosen?.currency ?? currency)}</strong> del
              comprobante <strong className="tabular-nums">{chosen?.invoice_number ?? "—"}</strong>.
            </p>
          )}

          <p className="app-muted mt-3 text-[11.5px] font-semibold uppercase tracking-wide">Forma de pago</p>
          <div className="mt-1 flex flex-col gap-1.5">
            {providers.map((item) => (
              <label key={item.provider} className="flex cursor-pointer items-center gap-2 rounded-lg border border-[color:var(--app-border)] px-3 py-2 text-[13px]">
                <input
                  type="radio" name="portal-pay-provider" className="h-4 w-4 accent-[#1B8FC9]"
                  checked={item.provider === provider} onChange={() => setProvider(item.provider)}
                />
                <span className="font-semibold">{item.name}</span>
                {item.environment === "TEST" && <Badge tone="warning">Modo de prueba</Badge>}
              </label>
            ))}
          </div>

          {selected && selected.environment === "TEST" && (
            <Notice tone="warn">Esta forma de pago está en modo de prueba: no se cobrará nada de verdad.</Notice>
          )}

          <p className="app-muted mt-3 text-xs">
            {selected?.provider === "izipay"
              ? "El formulario se abre aquí mismo; los datos de tu tarjeta no pasan por este portal."
              : <>Se abrirá el sitio de {selected?.name ?? "la pasarela"} para completar el pago <ExternalLink size={12} className="inline align-[-1px]" />. Al terminar volverás aquí.</>}
          </p>
        </>
      )}
    </Modal>
  );
}
