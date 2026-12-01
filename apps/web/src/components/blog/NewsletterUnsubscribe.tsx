"use client";

import { useState } from "react";
import { apiFetch } from "@/lib/api";

/** Darse de baja con el enlace del boletín: pide confirmar con un botón (los lectores de correo abren enlaces solos). */
export function NewsletterUnsubscribe({ token }: { token: string }) {
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const valid = /^[A-Za-z0-9]{48}$/.test(token);

  async function confirm() {
    setBusy(true);
    try {
      const res = await apiFetch<{ message: string }>("/v1/public/blog/newsletter/unsubscribe", { method: "POST", body: JSON.stringify({ token }) });
      setMessage(res.message);
    } catch {
      setMessage("No se pudo procesar la baja. Vuelve a intentarlo en unos minutos.");
    } finally {
      setBusy(false);
    }
  }

  if (!valid) return <p style={{ color: "var(--ink-3)" }}>Este enlace no es válido. Usa el enlace «Darse de baja» del último boletín que recibiste.</p>;
  if (message) return <p role="status" style={{ fontSize: "16px" }}>{message}</p>;
  return (
    <>
      <p style={{ color: "var(--ink-2)" }}>¿Quieres dejar de recibir el boletín mensual? Tu correo no se usará para nada más.</p>
      <button type="button" className="btn btn-orange" onClick={confirm} disabled={busy}>{busy ? "Procesando…" : "Darme de baja"}</button>
    </>
  );
}
