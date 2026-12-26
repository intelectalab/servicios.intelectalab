"use client";

import { useState, type ReactNode } from "react";
import Image from "next/image";
import Link from "next/link";
import { LayoutGrid, LogOut, Moon, Sun, Wifi, WifiOff } from "lucide-react";
import { Btn, Modal } from "@/components/ui/proto";
import { useFieldMode } from "@/lib/field-mode";

const BAR_BUTTON = "grid h-10 w-10 shrink-0 cursor-pointer place-items-center rounded-lg text-[#fff] transition hover:bg-[rgba(255,255,255,.16)] disabled:cursor-wait disabled:opacity-60";

/**
 * Marco de la app de campo a pantalla completa (técnico, app instalada o navegador del teléfono):
 * barra propia con la marca de la empresa, tema, «Ir al sistema» (el ERP con solo lo que su rol abre)
 * y Salir. Debajo, el contenido de la app: aviso de cambios guardados, mapa y visitas.
 */
export function FieldAppFrame({
  name, now, offline, busy, pending, queued, onToggleNetwork, children,
}: {
  /** Nombre del técnico según su ruta (sirve también sin señal, con la ruta guardada). */
  name?: string;
  now: string;
  offline: boolean;
  busy: boolean;
  /** Visitas pendientes; null mientras carga la ruta. */
  pending: number | null;
  /** Cambios guardados en el teléfono que aún no se enviaron. */
  queued: number;
  onToggleNetwork: () => void;
  children: ReactNode;
}) {
  const { userName, tenantName, tenantLogo, onLogout, loggingOut } = useFieldMode();
  // El tema ya lo puso el arranque de la página (layout.tsx); aquí solo se lee para el ícono.
  const [dark, setDark] = useState(() => typeof document !== "undefined" && document.documentElement.dataset.theme === "dark");
  const [confirmExit, setConfirmExit] = useState(false);

  function toggleTheme() {
    const next = !dark;
    setDark(next);
    window.localStorage.setItem("theme", next ? "dark" : "light");
    document.documentElement.dataset.theme = next ? "dark" : "light";
    document.documentElement.classList.toggle("dark", next);
  }

  function exit() {
    // Con cambios sin enviar, se avisa: quedan en el teléfono hasta que vuelva a entrar con su usuario.
    if (queued > 0) setConfirmExit(true);
    else onLogout?.();
  }

  return (
    <div className="app-page app-font min-h-dvh">
      <div className="mx-auto flex min-h-dvh w-full max-w-[560px] flex-col bg-[var(--app-bg,var(--app-surface-muted))]" data-field-app="full">
        <header className="sticky top-0 z-[100] bg-[var(--p-accent)] text-[#fff] shadow-[0_2px_10px_rgba(8,25,55,.18)]" style={{ paddingTop: "env(safe-area-inset-top)" }}>
          <div className="flex items-center gap-1 px-3 pt-2">
            <div className="mr-auto flex min-w-0 items-center">
              {tenantLogo ? (
                <span className="flex h-9 max-w-[150px] items-center rounded-md bg-[#fff] px-2 py-1">
                  {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo de la empresa. */}
                  <img src={tenantLogo} alt={tenantName ? `Logo de ${tenantName}` : "Logo de la empresa"} className="max-h-7 max-w-full object-contain" />
                </span>
              ) : (
                <span className="relative block h-8 w-[132px]">
                  <Image src="/brand/intelectaerp-logo-blanco.png" unoptimized alt="IntelectaERP" fill priority sizes="132px" className="object-contain object-left" />
                </span>
              )}
            </div>
            <button type="button" onClick={toggleTheme} aria-label="Cambiar tema" title="Cambiar tema" className={BAR_BUTTON}>
              {dark ? <Sun size={19} aria-hidden="true" /> : <Moon size={19} aria-hidden="true" />}
            </button>
            <Link href="/dashboard" aria-label="Ir al sistema" title="Ir al sistema: las demás pantallas de tu rol" className={BAR_BUTTON}>
              <LayoutGrid size={19} aria-hidden="true" />
            </Link>
            <button type="button" onClick={exit} disabled={loggingOut} aria-label="Salir" title="Salir" className={BAR_BUTTON}>
              <LogOut size={19} aria-hidden="true" />
            </button>
          </div>

          <div className="flex items-center justify-between gap-2.5 px-4 pb-3 pt-1.5">
            <div className="min-w-0">
              <strong className="block truncate text-[15px] font-semibold">{name ?? userName ?? "—"}</strong>
              <small className="flex flex-wrap items-center gap-x-1.5 text-xs opacity-90">
                <span>{pending === null ? "Cargando visitas…" : `${pending} visita(s) pendientes`}</span>
                {now && <span className="tabular-nums" aria-hidden="true">· {now}</span>}
              </small>
              <span className={`mt-1 inline-flex items-center gap-1 rounded-full px-2 py-px text-[11px] font-semibold ${offline ? "bg-[var(--p-danger-soft)] text-[color:var(--p-danger-text)]" : "bg-[var(--p-success-soft)] text-[color:var(--p-success-text)]"}`}>
                {offline ? <WifiOff size={11} aria-hidden="true" /> : <Wifi size={11} aria-hidden="true" />}
                {offline ? "Sin conexión" : "En línea"}
              </span>
            </div>
            <button
              type="button" onClick={onToggleNetwork} disabled={busy}
              className={`h-10 shrink-0 cursor-pointer whitespace-nowrap rounded-md border px-3 text-[12.5px] font-medium disabled:cursor-wait disabled:opacity-60 ${
                offline ? "border-[#fff] bg-[#fff] text-[color:var(--p-brand-text)]" : "border-[rgba(255,255,255,.35)] bg-[rgba(255,255,255,.14)] text-[#fff]"
              }`}
            >
              {offline ? "Volver a conectar" : "Trabajar sin conexión"}
            </button>
          </div>
        </header>

        <main className="flex-1" style={{ paddingBottom: "env(safe-area-inset-bottom)" }}>{children}</main>
      </div>

      {confirmExit && (
        <Modal
          title="Salir de la app"
          size="sm"
          onClose={() => setConfirmExit(false)}
          footer={
            <>
              <Btn variant="secondary" onClick={() => setConfirmExit(false)}>Cancelar</Btn>
              <Btn variant="danger" onClick={() => { setConfirmExit(false); onLogout?.(); }} disabled={loggingOut}>Salir</Btn>
            </>
          }
        >
          <p className="text-[13.5px]">
            Tienes <strong className="font-semibold">{queued}</strong> cambio(s) sin sincronizar. Se quedan guardados en este teléfono y podrás enviarlos cuando vuelvas a entrar con tu usuario.
          </p>
          {offline && <p className="app-muted mt-2 text-[12.5px]">Sin conexión no podrás volver a entrar hasta tener señal.</p>}
        </Modal>
      )}
    </div>
  );
}
