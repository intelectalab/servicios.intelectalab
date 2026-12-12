"use client";

import { useState, useSyncExternalStore } from "react";
import { Palette } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { brandingTrial, endBrandingTrial, subscribeToTrial, trialBarHosted, type Branding } from "@/lib/branding";
import { firstError } from "@/lib/crm";

/**
 * Barra de «Probar en el sistema» (Configuración → Apariencia): mientras la apariencia del
 * formulario se ve en esta pestaña sin guardarse, se puede guardar o descartar desde cualquier pantalla.
 * Nadie más la ve.
 */
export function BrandingTrialBar() {
  const trial = useSyncExternalStore(subscribeToTrial, brandingTrial, () => null);
  // En Apariencia la barra fija del formulario ya guarda y descarta la prueba: no se repite arriba.
  const hosted = useSyncExternalStore(subscribeToTrial, trialBarHosted, () => false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  if (!trial || hosted) return null;

  async function save() {
    if (!trial) return;
    setBusy(true);
    setError("");
    try {
      const saved = await apiFetch<Branding>("/v1/branding/appearance", { method: "PUT", body: JSON.stringify(trial.draft) });
      endBrandingTrial(saved);
    } catch (err) {
      setError(firstError(err, "No se pudo guardar la apariencia."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div role="status" className="flex flex-wrap items-center justify-between gap-2 border-b border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] px-4 py-2 text-[13px] text-[color:var(--p-brand-soft-text)]">
      <span className="flex min-w-0 items-center gap-2">
        <Palette size={15} aria-hidden="true" className="shrink-0" />
        <span>
          <strong className="font-semibold">Vista de prueba de la apariencia.</strong> Aún no está guardada: solo la ves tú, en esta pestaña.
          {error && <span className="ml-1 font-medium text-[color:var(--p-danger-text)]">{error}</span>}
        </span>
      </span>
      <span className="flex shrink-0 gap-2">
        <button
          type="button" disabled={busy} onClick={() => endBrandingTrial()}
          className="cursor-pointer rounded-md border border-[color:var(--p-brand-line)] bg-[var(--app-surface)] px-2.5 py-1 text-xs font-medium text-[color:var(--app-text)] transition hover:bg-[var(--app-surface-muted)] disabled:opacity-60"
        >
          Descartar
        </button>
        <button
          type="button" disabled={busy} onClick={save}
          className="cursor-pointer rounded-md bg-[var(--p-accent,#1B8FC9)] px-2.5 py-1 text-xs font-semibold text-[color:var(--p-on-accent,#fff)] transition hover:bg-[var(--p-accent-hover,#1679AB)] disabled:opacity-60"
        >
          {busy ? "Guardando…" : "Guardar para todos"}
        </button>
      </span>
    </div>
  );
}
