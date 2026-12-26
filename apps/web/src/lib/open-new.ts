"use client";

import { useEffect, useRef } from "react";
import { useAccess } from "@/lib/access-context";

/** Dirección de una acción del inicio («Nueva orden de trabajo»): la pantalla abre su formulario al llegar. */
export const newHref = (href: string) => `${href}?nuevo=1`;

/**
 * Si se llegó con `?nuevo=1`, abre el formulario una vez y limpia la dirección (recargar no lo repite).
 * Espera a los permisos: sin el de crear, la pantalla se queda en su listado.
 */
export function useOpenNew(open: () => void, permission: string) {
  const { can, loading } = useAccess();
  const allowed = !loading && can(permission);
  const latest = useRef(open);
  useEffect(() => { latest.current = open; });
  useEffect(() => {
    if (!allowed) return;
    const url = new URL(window.location.href);
    if (url.searchParams.get("nuevo") !== "1") return;
    const frame = window.requestAnimationFrame(() => {
      url.searchParams.delete("nuevo");
      window.history.replaceState(window.history.state, "", `${url.pathname}${url.search}`);
      latest.current();
    });
    return () => window.cancelAnimationFrame(frame);
  }, [allowed]);
}
