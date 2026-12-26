"use client";

import { useEffect, useState } from "react";
import { Download, Share2, Smartphone, X } from "lucide-react";
import { Btn } from "@/components/ui/proto";

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: "accepted" | "dismissed" }>;
}

const DISMISS_KEY = "portal_pwa_prompt_dismissed";
const DISMISS_DAYS = 7;

/**
 * Banner amigable de instalación del Portal como aplicación web (PWA) en el celular.
 * HU-POR-PWA
 */
export function PortalInstallPrompt() {
  const [deferredPrompt, setDeferredPrompt] = useState<BeforeInstallPromptEvent | null>(null);
  const [showPrompt, setShowPrompt] = useState(false);
  const [isIos, setIsIos] = useState(false);

  useEffect(() => {
    // Verificar si ya se ejecuta como PWA instalada
    const isStandalone =
      window.matchMedia("(display-mode: standalone)").matches ||
      (window.navigator as unknown as { standalone?: boolean }).standalone === true;

    // Ya instalada: no se ofrece de nuevo.
    if (isStandalone) return;

    // Verificar si el usuario lo descartó recientemente
    try {
      const dismissedAt = localStorage.getItem(DISMISS_KEY);
      if (dismissedAt) {
        const diffDays = (Date.now() - Number(dismissedAt)) / (1000 * 60 * 60 * 24);
        if (diffDays < DISMISS_DAYS) {
          return;
        }
      }
    } catch {
      // Ignorar fallo de storage
    }

    // Detectar iOS Safari
    const ua = window.navigator.userAgent.toLowerCase();
    const isIosDevice = /iphone|ipad|ipod/.test(ua);
    const isSafari = /safari/.test(ua) && !/chrome|crios|fxios/.test(ua);

    if (isIosDevice && isSafari) {
      // Fuera del cuerpo del efecto (regla de React): se muestra en el siguiente ciclo.
      const timer = window.setTimeout(() => {
        setIsIos(true);
        setShowPrompt(true);
      }, 0);
      return () => window.clearTimeout(timer);
    }

    // En navegadores con soporte de beforeinstallprompt (Android Chrome, Edge, etc.)
    const handler = (e: Event) => {
      e.preventDefault();
      setDeferredPrompt(e as BeforeInstallPromptEvent);
      setShowPrompt(true);
    };

    window.addEventListener("beforeinstallprompt", handler);

    return () => {
      window.removeEventListener("beforeinstallprompt", handler);
    };
  }, []);

  function handleDismiss() {
    setShowPrompt(false);
    try {
      localStorage.setItem(DISMISS_KEY, Date.now().toString());
    } catch {
      // Ignorar
    }
  }

  async function handleInstall() {
    if (!deferredPrompt) return;
    try {
      await deferredPrompt.prompt();
      const choice = await deferredPrompt.userChoice;
      if (choice.outcome === "accepted") {
        setShowPrompt(false);
      }
    } catch {
      setShowPrompt(false);
    } finally {
      setDeferredPrompt(null);
    }
  }

  if (!showPrompt) {
    return null;
  }

  return (
    <div className="relative mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[color:var(--p-brand)] bg-[var(--p-brand-soft)] p-3.5 text-[color:var(--p-brand)] shadow-sm">
      <div className="flex items-start gap-3 min-w-0 flex-1">
        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--p-accent)] text-white shadow-sm">
          <Smartphone size={20} />
        </span>
        <div className="min-w-0">
          <h4 className="text-[13.5px] font-semibold leading-tight">Instala el portal en tu celular</h4>
          <p className="mt-0.5 text-[12px] opacity-90">
            {isIos
              ? "Accede desde tu pantalla de inicio y consulta servicios sin señal: pulsa Compartir y 'Agregar a inicio'."
              : "Accede con un toque desde tu pantalla de inicio, consulta tus servicios sin internet y aprueba hitos rápido."}
          </p>
        </div>
      </div>

      <div className="flex items-center gap-2">
        {isIos ? (
          <span className="inline-flex items-center gap-1.5 rounded-lg border border-[color:var(--p-brand)] bg-[var(--app-surface)] px-3 py-1.5 text-[12px] font-medium text-[color:var(--p-brand)]">
            <Share2 size={14} /> Pulsa Compartir
          </span>
        ) : (
          <Btn variant="primary" size="sm" onClick={handleInstall} className="font-semibold text-[12.5px]">
            <Download size={14} className="mr-1" /> Instalar app
          </Btn>
        )}
        <button
          type="button"
          onClick={handleDismiss}
          className="rounded-lg p-1.5 text-[color:var(--app-muted)] hover:bg-[var(--app-surface-muted)] hover:text-[color:var(--app-text)]"
          title="Descartar"
        >
          <X size={16} />
        </button>
      </div>
    </div>
  );
}
