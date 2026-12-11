"use client";

import { useCallback, useEffect, useState } from "react";
import { Eye, ShieldOff } from "lucide-react";
import { apiFetch, ApiError } from "@/lib/api";
import { Btn, Modal, Notice } from "@/components/ui/proto";

type Session = { id: string; by: string; reason: string; started_at: string; expires_at: string | null };

const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString("es-PE", { hour: "2-digit", minute: "2-digit" }) : "—");

/**
 * A quien administra la empresa: franja cuando alguien de la plataforma la está viendo en modo
 * supervisor (solo lectura), con quién, el motivo y hasta qué hora, y el botón «Cortar acceso».
 * Se consulta al cargar y cada minuto.
 */
export function SupervisedNotice({ toast }: { toast?: (text: string, tone?: "success" | "danger" | "warning") => void }) {
  const [sessions, setSessions] = useState<Session[]>([]);
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      const response = await apiFetch<{ data: Session[] }>("/v1/tenant/supervision");
      setSessions(response.data);
    } catch {
      /* sin conexión o sin permiso: no se muestra nada */
    }
  }, []);

  useEffect(() => {
    const first = window.setTimeout(() => void load(), 0);
    const timer = window.setInterval(() => void load(), 60_000);
    return () => { window.clearTimeout(first); window.clearInterval(timer); };
  }, [load]);

  async function cut() {
    setBusy(true);
    setError(null);
    try {
      const response = await apiFetch<{ message: string }>("/v1/tenant/supervision", { method: "DELETE" });
      setSessions([]);
      setConfirming(false);
      toast?.(response.message, "success");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "No se pudo cortar el acceso.");
    } finally {
      setBusy(false);
    }
  }

  if (!sessions.length) return null;
  const first = sessions[0];
  const until = sessions.map((session) => session.expires_at).filter(Boolean).sort().at(-1) ?? null;

  return (
    <>
      <div role="status" data-banner="supervised" className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-[color:var(--p-notice-line)] bg-[var(--p-notice-bg)] px-4 py-2 text-xs text-[color:var(--p-notice-text)]">
        <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
          <span className="inline-flex items-center gap-1 rounded bg-[var(--p-warning-soft)] px-1.5 py-0.5 text-[10.5px] font-semibold text-[color:var(--p-warning-text)]">
            <Eye size={12} /> Soporte de la plataforma
          </span>
          <span>
            <strong className="font-semibold">{first.by}</strong>
            {sessions.length > 1 ? ` y ${sessions.length - 1} más` : ""} está viendo la empresa en solo lectura hasta las {time(until)}. Motivo: {first.reason}
          </span>
        </div>
        <button
          type="button"
          onClick={() => { setError(null); setConfirming(true); }}
          className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-[color:var(--p-notice-line)] bg-[var(--app-surface)] px-2.5 py-1 text-xs font-medium text-[color:var(--p-notice-text)] transition hover:bg-[var(--app-surface-muted)]"
        >
          <ShieldOff size={13} /> Cortar acceso
        </button>
      </div>
      {confirming && (
        <Modal
          title="Cortar el acceso de soporte"
          size="sm"
          onClose={() => setConfirming(false)}
          footer={<>
            <Btn variant="secondary" onClick={() => setConfirming(false)}>Cancelar</Btn>
            <Btn variant="danger" disabled={busy} onClick={() => void cut()}>{busy ? "Cortando…" : "Cortar acceso"}</Btn>
          </>}
        >
          <Notice tone="warn">
            {first.by} deja de ver la empresa en este momento. Entró a las {time(first.started_at)} por este motivo: {first.reason}.
            Queda anotado en la Auditoría. Si soporte te estaba ayudando, no podrá seguir hasta que vuelva a entrar.
          </Notice>
          {error && <p className="mt-2 text-[13px] text-[color:var(--p-danger-text)]">{error}</p>}
        </Modal>
      )}
    </>
  );
}
