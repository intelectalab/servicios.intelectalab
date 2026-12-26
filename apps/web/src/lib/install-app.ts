"use client";

import { useSyncExternalStore } from "react";

/** Evento de Chrome, Edge y Samsung para instalar la app (no está en los tipos del DOM). */
type InstallPromptEvent = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: "accepted" | "dismissed" }> };

// El navegador avisa una sola vez, a veces antes de que se dibuje la pantalla: se guarda al cargar el módulo.
let deferred: InstallPromptEvent | null = null;
let installed = false;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((listener) => listener());
if (typeof window !== "undefined") {
  window.addEventListener("beforeinstallprompt", (event) => { event.preventDefault(); deferred = event as InstallPromptEvent; notify(); });
  window.addEventListener("appinstalled", () => { deferred = null; installed = true; notify(); });
}
const subscribe = (listener: () => void) => { listeners.add(listener); return () => { listeners.delete(listener); }; };
const never = () => () => {};

/** Ya abierta como app, desde el ícono de la pantalla de inicio. */
const isStandalone = () =>
  window.matchMedia("(display-mode: standalone)").matches || (navigator as Navigator & { standalone?: boolean }).standalone === true;

/** iPhone o iPad: Safari no ofrece instalar, se hace con Compartir → «Agregar a inicio». */
const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);

export type InstallDevice = "ios-safari" | "ios-other" | "samsung" | "android-chrome" | "android-other" | "desktop";

/** Navegador del equipo, para mostrar los pasos que le tocan. */
function device(): InstallDevice {
  const ua = navigator.userAgent;
  if (isIos()) return /CriOS|FxiOS|EdgiOS|OPiOS/i.test(ua) ? "ios-other" : "ios-safari";
  if (/Android/i.test(ua)) {
    if (/SamsungBrowser/i.test(ua)) return "samsung";
    if (/Firefox|OPR|Opera|MiuiBrowser|UCBrowser|HuaweiBrowser|YaBrowser/i.test(ua)) return "android-other";
    return "android-chrome";
  }
  return "desktop";
}

/** Abre el aviso del navegador. Devuelve false si no lo dio: hay que explicar los pasos a mano. */
async function install(): Promise<boolean> {
  if (!deferred) return false;
  const event = deferred;
  // El aviso sirve una sola vez, se acepte o no.
  deferred = null;
  await event.prompt();
  const choice = await event.userChoice.catch(() => null);
  if (choice?.outcome === "accepted") installed = true;
  notify();
  return true;
}

/** Estado de la instalación para la página /instalar y el menú de usuario. */
export function useInstallApp() {
  return {
    canPrompt: useSyncExternalStore(subscribe, () => deferred !== null, () => false),
    installed: useSyncExternalStore(subscribe, () => installed, () => false),
    standalone: useSyncExternalStore(never, isStandalone, () => false),
    device: useSyncExternalStore(never, device, () => null),
    install,
  };
}
