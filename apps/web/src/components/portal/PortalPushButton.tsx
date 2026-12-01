"use client";

import { useEffect, useState } from "react";
import { Bell, BellOff, BellRing } from "lucide-react";
import { disablePush, enablePush, pushState, type PushState } from "@/lib/portal-push";

const LABEL: Record<PushState, string> = {
  unsupported: "",
  unavailable: "",
  denied: "Los avisos están bloqueados en este navegador: habilítalos en la configuración del sitio.",
  off: "Recibe en este celular un aviso cuando termine un trabajo, se emita un comprobante o haya un hito por aprobar.",
  on: "Recibes avisos en este celular. Toca para desactivarlos.",
};

/** «Avisos» en la cabecera del portal: activa o desactiva los avisos al celular de esta cuenta. */
export function PortalPushButton() {
  const [state, setState] = useState<PushState>("unsupported");
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const next = await pushState();
        if (!cancelled) setState(next);
      } catch {
        if (!cancelled) setState("unsupported");
      }
    }
    void load();
    return () => { cancelled = true; };
  }, []);

  // Sin soporte en el navegador o sin avisos configurados en la plataforma: no se ofrece.
  if (state === "unsupported" || state === "unavailable") return null;

  async function toggle() {
    setBusy(true);
    setMessage("");
    try {
      const next = state === "on" ? await disablePush() : await enablePush();
      setState(next);
      setMessage(next === "on" ? "Avisos activados en este celular." : next === "denied" ? LABEL.denied : next === "off" && state === "on" ? "Avisos desactivados." : "");
    } catch {
      setMessage("No se pudieron cambiar los avisos. Inténtalo de nuevo.");
    } finally {
      setBusy(false);
      window.setTimeout(() => setMessage(""), 5000);
    }
  }

  const Icon = state === "on" ? BellRing : state === "denied" ? BellOff : Bell;
  return (
    <span className="relative">
      <button
        type="button"
        onClick={toggle}
        disabled={busy || state === "denied"}
        title={LABEL[state]}
        aria-pressed={state === "on"}
        className="inline-flex h-[30px] cursor-pointer items-center gap-1.5 rounded-[7px] border border-[rgb(255_255_255/0.22)] bg-[rgb(255_255_255/0.12)] px-2.5 text-xs font-medium hover:bg-[rgb(255_255_255/0.2)] disabled:cursor-not-allowed disabled:opacity-60"
      >
        <Icon size={14} aria-hidden="true" />
        <span className="hidden sm:inline">{state === "on" ? "Avisos activos" : "Avisos"}</span>
      </button>
      {message && (
        <span role="status" className="absolute right-0 top-[36px] z-50 w-64 rounded-lg bg-[var(--surface,#fff)] p-2.5 text-[12px] leading-snug text-[color:var(--app-fg,#1D1D1B)] shadow-lg">
          {message}
        </span>
      )}
    </span>
  );
}
