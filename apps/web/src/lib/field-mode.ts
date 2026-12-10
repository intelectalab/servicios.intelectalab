"use client";

import { createContext, useContext } from "react";

/**
 * App de campo a pantalla completa: al técnico, «App del técnico» (/campo) se le abre como app del
 * teléfono, sin el menú ni la barra del ERP. El armazón (AppShell) decide y le pasa lo que necesita
 * su barra propia: quién es, la empresa y cómo salir. Quien supervisa (aprueba órdenes) sigue viendo
 * la vista con «Ver como» dentro del ERP.
 */
export type FieldMode = {
  fullScreen: boolean;
  userName?: string;
  tenantName?: string;
  tenantLogo?: string | null;
  onLogout?: () => void;
  loggingOut?: boolean;
};

export const FieldModeContext = createContext<FieldMode>({ fullScreen: false });

export const useFieldMode = () => useContext(FieldModeContext);

/** Quien ejecuta órdenes de trabajo sin planificarlas ni aprobarlas: al entrar va a su app de campo. */
export const isTechnician = (permissions: string[], modules: string[]) =>
  modules.includes("ORDENES_TRABAJO") && permissions.includes("work_orders.manage") && !permissions.includes("work_orders.approve");

// Lo último que se supo en este teléfono, para abrir la app sin señal (sin /me/access) ya a pantalla completa.
const HINT_KEY = "erp-field-fullscreen";

export function fieldFullScreenHint(): boolean | null {
  if (typeof window === "undefined") return null;
  const value = window.localStorage.getItem(HINT_KEY);
  return value === null ? null : value === "1";
}

export function rememberFieldFullScreen(on: boolean) {
  if (typeof window !== "undefined") window.localStorage.setItem(HINT_KEY, on ? "1" : "0");
}

/** Al salir: la siguiente cuenta que entre en este teléfono no hereda la vista de la anterior. */
export function forgetFieldFullScreen() {
  if (typeof window !== "undefined") window.localStorage.removeItem(HINT_KEY);
}

/** ¿La página se abrió desde el ícono de la app instalada (no es una recarga ni volver atrás)? */
export function launchedFromInstalledApp(): boolean {
  if (typeof window === "undefined") return false;
  const standalone = window.matchMedia("(display-mode: standalone)").matches
    || (navigator as Navigator & { standalone?: boolean }).standalone === true;
  if (!standalone) return false;
  const entry = performance.getEntriesByType("navigation")[0] as PerformanceNavigationTiming | undefined;
  return !entry || entry.type === "navigate";
}
