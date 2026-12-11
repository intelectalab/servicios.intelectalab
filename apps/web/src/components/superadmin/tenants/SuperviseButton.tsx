"use client";

import { useEffect, useState } from "react";
import { Eye } from "lucide-react";
import { apiFetch, ApiError } from "@/lib/api";
import { startSession } from "@/lib/auth";
import { rememberSupervision } from "@/lib/supervision";
import { Btn, Field, INPUT, Modal, Notice } from "@/components/ui/proto";

/**
 * Ficha de la empresa → «Entrar como supervisor»: ver la empresa como su administrador, en solo
 * lectura y por 30 minutos. No pide autorización a la empresa (a propósito: docs/decisiones-y-pendientes.md); pide un
 * motivo y la contraseña. La empresa lo ve en su Auditoría, recibe un aviso y puede cortar el acceso.
 */
export function SuperviseButton({ tenantId, tenantName, toast }: {
  tenantId: string;
  tenantName: string;
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState("");
  const [password, setPassword] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  // Al volver de una supervisión que venció.
  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const ended = params.get("supervision");
    if (ended === "vencida" || ended === "cortada") {
      toast(ended === "cortada" ? "La empresa cortó el acceso de supervisor. Volviste a la consola." : "La supervisión terminó por tiempo. Volviste a la consola.", "warning");
      window.history.replaceState(null, "", window.location.pathname);
    }
  }, [toast]);

  async function enter() {
    setBusy(true);
    setErrors({});
    try {
      await apiFetch(`/v1/superadmin/tenants/${tenantId}/supervise`, { method: "POST", body: JSON.stringify({ reason, password }) });
      rememberSupervision(tenantId);
      startSession("tenant", false);
      // Recarga completa: la sesión ya es otra y nada de la consola debe quedar en memoria.
      // eslint-disable-next-line @next/next/no-location-assign-relative-destination
      window.location.href = "/dashboard";
    } catch (err) {
      if (err instanceof ApiError && err.errors) {
        setErrors(Object.fromEntries(Object.entries(err.errors).map(([key, value]) => [key, Array.isArray(value) ? String(value[0]) : String(value)])));
      } else {
        setErrors({ form: err instanceof ApiError ? err.message : "No se pudo entrar a la empresa." });
      }
      setBusy(false);
    }
  }

  return (
    <>
      <Btn variant="secondary" onClick={() => { setReason(""); setPassword(""); setErrors({}); setOpen(true); }}>
        <Eye size={15} /> Entrar como supervisor
      </Btn>
      {open && (
        <Modal
          title="Entrar como supervisor"
          size="sm"
          onClose={() => setOpen(false)}
          footer={<>
            <Btn variant="secondary" onClick={() => setOpen(false)}>Cancelar</Btn>
            <Btn variant="primary" disabled={busy || reason.trim().length < 10 || !password} onClick={() => void enter()}>
              {busy ? "Entrando…" : "Entrar"}
            </Btn>
          </>}
        >
          <Notice tone="info">
            Verás <strong>{tenantName}</strong> como su administrador, en <strong>solo lectura</strong> y por 30 minutos: no se podrá guardar, enviar, exportar ni descargar nada.
            La entrada, el motivo y cada pantalla que abras quedan en la auditoría de la plataforma y en la de la empresa; sus administradores reciben un aviso y pueden cortar el acceso.
          </Notice>
          <div className="mt-3 grid gap-3">
            <Field label="Motivo" required error={errors.reason}>
              <textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} maxLength={300} className={INPUT}
                placeholder="Por ejemplo: revisar el pedido de restauración de hoy" />
            </Field>
            <Field label="Tu contraseña" required error={errors.password}>
              <input type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" className={INPUT}
                onKeyDown={(e) => { if (e.key === "Enter" && reason.trim().length >= 10 && password && !busy) void enter(); }} />
            </Field>
          </div>
          {errors.form && <p className="mt-2 text-[13px] text-[color:var(--p-danger-text)]">{errors.form}</p>}
        </Modal>
      )}
    </>
  );
}
