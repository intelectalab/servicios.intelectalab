"use client";

import { useState } from "react";
import { LayoutList, MousePointerClick } from "lucide-react";
import { Btn, Modal, Notice, Screen } from "@/components/ui/proto";
import { LandingEditorView } from "./LandingEditorView";
import { LiveEditor } from "./LiveEditor";

/** Consola → Modificar Landing: el editor en vivo (por omisión) o la lista de bloques con indicadores y exportación. */
export function LandingAdmin() {
  const [mode, setMode] = useState<"live" | "list">("live");
  const [dirty, setDirty] = useState(false);
  const [blocked, setBlocked] = useState(false);

  function choose(next: "live" | "list") {
    if (next === mode) return;
    if (mode === "live" && dirty) { setBlocked(true); return; }
    setMode(next);
  }

  return (
    <Screen>
      <h1 className="sr-only">Modificar Landing</h1>
      <div role="tablist" aria-label="Forma de editar" className="mb-2.5 flex gap-1">
        {([["live", "Editar en vivo", MousePointerClick], ["list", "Lista", LayoutList]] as const).map(([k, label, Icon]) => (
          <button key={k} role="tab" type="button" aria-selected={mode === k} onClick={() => choose(k)}
            className={`inline-flex items-center gap-1.5 rounded-[8px] border px-3 py-1.5 text-[13px] font-medium ${mode === k ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "border-[color:var(--app-border)]"}`}>
            <Icon size={15} /> {label}
          </button>
        ))}
      </div>
      {mode === "live" ? <LiveEditor onDirtyChange={setDirty} /> : <LandingEditorView />}
      {blocked && (
        <Modal title="Cambios sin guardar" size="sm" onClose={() => setBlocked(false)} footer={<Btn onClick={() => setBlocked(false)}>Entendido</Btn>}>
          <Notice tone="warn">Tienes cambios sin guardar en el editor en vivo. Pulsa «Guardar borrador» (o «Descartar») antes de ir a la lista, para no perderlos.</Notice>
        </Modal>
      )}
    </Screen>
  );
}
