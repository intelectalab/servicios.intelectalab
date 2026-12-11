"use client";

import { useEffect, useState } from "react";
import { Eye, LogOut } from "lucide-react";
import { usePathname } from "next/navigation";
import { leaveSupervision, recordScreen, type SupervisionInfo } from "@/lib/supervision";
import { logoutPath } from "@/lib/login-company";

function remaining(expiresAt: string | null, now: number) {
  if (!expiresAt) return null;
  const seconds = Math.max(0, Math.floor((new Date(expiresAt).getTime() - now) / 1000));
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
}

/**
 * Franja fija del modo supervisor: qué empresa se ve, que es solo lectura, el motivo, cuánto
 * queda y el botón para volver a la consola. Al llegar a cero vuelve sola.
 */
export function SupervisionBar({ info, tenantName }: { info: SupervisionInfo; tenantName?: string }) {
  const [now, setNow] = useState(() => Date.now());
  const [leaving, setLeaving] = useState(false);

  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, []);

  // Cada pantalla que se abre queda en la auditoría de la empresa y en la de la plataforma.
  const pathname = usePathname();
  useEffect(() => {
    const frameId = window.requestAnimationFrame(() => recordScreen(pathname + window.location.search, document.title));
    return () => window.cancelAnimationFrame(frameId);
  }, [pathname]);

  const left = remaining(info.expires_at, now);
  const expired = left === "0:00";

  useEffect(() => {
    if (!expired) return;
    void leaveSupervision("resume").then((url) => { window.location.href = url ?? logoutPath(); });
  }, [expired]);

  async function exit() {
    setLeaving(true);
    const url = await leaveSupervision("exit");
    window.location.href = url ?? logoutPath();
  }

  return (
    <div
      role="status"
      className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-[color:var(--p-notice-line)] bg-[var(--p-warning-soft)] px-4 py-2 text-xs text-[color:var(--p-warning-text)]"
    >
      <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
        <span className="inline-flex items-center gap-1 rounded bg-[var(--app-surface)] px-1.5 py-0.5 text-[10.5px] font-semibold uppercase tracking-wide">
          <Eye size={12} /> Modo supervisor
        </span>
        <span>
          Estás viendo <strong className="font-semibold">{tenantName ?? "la empresa"}</strong> en <strong className="font-semibold">solo lectura</strong>: no se guarda ningún cambio.
        </span>
        <span className="opacity-80">Motivo: {info.reason}</span>
      </div>
      <div className="flex items-center gap-3">
        {left && <span className="tabular-nums">Termina en <strong className="font-semibold">{left}</strong></span>}
        <button
          type="button"
          onClick={exit}
          disabled={leaving}
          className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-current/30 bg-[var(--app-surface)] px-2.5 py-1 font-medium transition hover:opacity-80 disabled:opacity-60"
        >
          <LogOut size={13} /> {leaving ? "Volviendo…" : "Volver a la consola"}
        </button>
      </div>
    </div>
  );
}
