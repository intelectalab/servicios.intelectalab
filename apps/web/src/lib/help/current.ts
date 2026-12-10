"use client";

import { useEffect } from "react";

// Tema de ayuda de la pantalla abierta, cuando la ruta no basta para saberlo (p. ej. una pestaña de
// Configuración): la pantalla lo anuncia y el panel de ayuda contextual lo abre en vez del de la ruta.
const ATTRIBUTE = "helpTopic";

export function useHelpTopic(topicId: string | null) {
  useEffect(() => {
    if (!topicId) return;
    document.body.dataset[ATTRIBUTE] = topicId;
    return () => {
      if (document.body.dataset[ATTRIBUTE] === topicId) delete document.body.dataset[ATTRIBUTE];
    };
  }, [topicId]);
}

export function announcedHelpTopic(): string | null {
  return typeof document === "undefined" ? null : document.body.dataset[ATTRIBUTE] ?? null;
}
