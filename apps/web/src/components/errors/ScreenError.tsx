"use client";

import { useEffect } from "react";
import { RefreshCw, TriangleAlert } from "lucide-react";
import { isOldVersion, reportClientError } from "@/lib/client-errors";
import { Btn } from "@/components/ui/proto";

/** Lo que ve la persona cuando una pantalla se rompe. El menú sigue en su sitio para salir de ahí. */
export function ScreenError({ error, retry }: { error: unknown; retry: () => void }) {
  const old = isOldVersion(error);
  useEffect(() => reportClientError(error), [error]);

  return (
    <div role="alert" className="mx-auto flex w-full max-w-md flex-1 flex-col items-center justify-center px-5 py-16 text-center">
      {old ? <RefreshCw size={30} className="mb-3 text-[color:var(--p-brand-text)]" /> : <TriangleAlert size={30} className="mb-3 text-[color:var(--p-danger-text)]" />}
      <h1 className="app-text text-[19px] font-semibold">{old ? "Hay una versión nueva" : "Esta pantalla falló"}</h1>
      <p className="app-muted mt-1.5 text-[13.5px]">
        {old ? "El sistema se actualizó mientras tenías esta pestaña abierta. Recárgala para continuar." : "Lo que no habías guardado en esta pantalla puede haberse perdido. Vuelve a intentarlo; si se repite, avisa a soporte."}
      </p>
      <div className="mt-5 flex flex-wrap justify-center gap-2.5">
        {!old && <Btn onClick={retry}>Reintentar</Btn>}
        <Btn variant={old ? "primary" : "secondary"} onClick={() => window.location.reload()}>Recargar la página</Btn>
      </div>
    </div>
  );
}
