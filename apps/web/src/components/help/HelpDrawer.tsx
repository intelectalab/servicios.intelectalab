"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { ArrowUpRight, ChevronRight, FileDown, LifeBuoy, X } from "lucide-react";
import { poppins } from "@/lib/fonts";
import { announcedHelpTopic } from "@/lib/help/current";
import { findTopic, manualFor, topicForPath, topicState, type HelpAccess, type HelpManual } from "@/lib/help";
import { downloadManual } from "./HelpCenter";
import { GoToModule, HelpTopicBody, RoleChips, SectionIcon, StateChip } from "./HelpTopicBody";

/**
 * Autoayuda contextual: panel lateral con la ayuda de la pantalla abierta (o la de cualquier módulo,
 * en "Explorar todos los módulos"), el enlace al manual completo y la descarga del PDF.
 */
export function HelpDrawer({
  manual: fullManual, access, brand, pathname, helpHref, onClose,
}: { manual: HelpManual; access: HelpAccess; brand: "tenant" | "platform"; pathname: string; helpHref: string; onClose: () => void }) {
  const manual = useMemo(() => manualFor(fullManual, access), [fullManual, access]);
  const here = useMemo(() => topicForPath(manual.sections, pathname, announcedHelpTopic()), [manual.sections, pathname]);
  const [tab, setTab] = useState<"here" | "all">(here ? "here" : "all");
  const [picked, setPicked] = useState<string | null>(null);
  const [downloading, setDownloading] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => { if (event.key === "Escape") onClose(); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [onClose]);

  const explored = picked ? findTopic(manual.sections, picked) : null;
  const shown = tab === "here" ? here : explored;

  async function download() {
    setDownloading(true);
    setFailed(false);
    try {
      await downloadManual(manual, access, brand);
    } catch {
      setFailed(true);
    } finally {
      setDownloading(false);
    }
  }

  const tabClass = (on: boolean) =>
    `-mb-px cursor-pointer whitespace-nowrap border-b-2 px-3 py-2 text-[13px] font-medium ${
      on ? "border-[color:var(--p-accent,#1B8FC9)] text-[color:var(--p-brand-text)]" : "app-muted border-transparent hover:text-[var(--app-text)]"
    }`;

  return (
    <div className={`${poppins.className} fixed inset-0 z-[300] text-sm`}>
      <div className="proto-fade-in absolute inset-0 bg-[rgb(5_20_45/0.4)]" onClick={onClose} />
      <aside
        role="dialog"
        aria-modal="true"
        aria-label="Autoayuda contextual"
        className="app-surface app-text absolute inset-y-0 right-0 flex w-[min(520px,100vw)] flex-col shadow-[0_20px_50px_rgba(8,25,55,.28)]"
      >
        <header className="flex items-center justify-between gap-2.5 bg-[var(--p-accent,#1B8FC9)] px-[18px] py-3 text-[color:var(--p-on-accent,#fff)]">
          <div className="flex min-w-0 items-center gap-2">
            <LifeBuoy size={18} aria-hidden="true" />
            <div className="min-w-0">
              <p className="text-[10.5px] font-semibold uppercase tracking-[.08em] opacity-85">Autoayuda contextual</p>
              {shown && (
                <p className="flex min-w-0 items-center gap-1 truncate text-[14px] font-medium">
                  <span className="truncate">{shown.section.title}</span>
                  <ChevronRight size={14} className="shrink-0 opacity-75" aria-hidden="true" />
                  <span className="truncate">{shown.topic.title}</span>
                </p>
              )}
            </div>
          </div>
          <button type="button" onClick={onClose} aria-label="Cerrar ayuda" className="grid h-9 w-9 shrink-0 cursor-pointer place-items-center rounded-[10px] hover:bg-[rgb(255_255_255/0.12)]">
            <X size={18} />
          </button>
        </header>

        <div role="tablist" className="flex gap-0.5 border-b border-[color:var(--app-border)] px-3">
          <button type="button" role="tab" aria-selected={tab === "here"} className={tabClass(tab === "here")} onClick={() => setTab("here")}>
            Ayuda de esta pantalla
          </button>
          <button type="button" role="tab" aria-selected={tab === "all"} className={tabClass(tab === "all")} onClick={() => { setTab("all"); setPicked(null); }}>
            Explorar todos los módulos
          </button>
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto px-[18px] py-4">
          {shown ? (
            <>
              {tab === "all" && (
                <button type="button" onClick={() => setPicked(null)} className="mb-3 cursor-pointer text-[12.5px] font-medium text-[color:var(--p-brand-text)] hover:underline">
                  ← Todos los módulos
                </button>
              )}
              <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                  <h2 className="text-[16px] font-semibold">{shown.topic.title}</h2>
                  <StateChip state={topicState(shown.topic, access)} />
                </div>
                <GoToModule topic={shown.topic} state={topicState(shown.topic, access)} onNavigate={onClose} />
              </div>
              <div className="mb-4"><RoleChips topic={shown.topic} /></div>
              <HelpTopicBody topic={shown.topic} compact />
              {shown.section.topics.length > 1 && (
                <div className="mt-5">
                  <p className="app-muted mb-2 text-[10.5px] font-semibold uppercase tracking-[.08em]">Otras pantallas de {shown.section.title}</p>
                  <div className="flex flex-wrap gap-1.5">
                    {shown.section.topics.filter((item) => item.id !== shown.topic.id).map((item) => (
                      <button
                        key={item.id}
                        type="button"
                        onClick={() => { setTab("all"); setPicked(item.id); }}
                        className="cursor-pointer rounded-full border border-[color:var(--app-border)] px-3 py-1 text-[12px] font-medium hover:border-[color:var(--p-brand-line)] hover:text-[color:var(--p-brand-text)]"
                      >
                        {item.title}
                      </button>
                    ))}
                  </div>
                </div>
              )}
            </>
          ) : tab === "here" ? (
            <p className="app-muted text-[13px]">Esta pantalla todavía no tiene una ayuda propia. Explora los módulos o abre el manual completo.</p>
          ) : (
            <div className="grid gap-4">
              {manual.sections.map((section) => (
                <div key={section.id}>
                  <p className="mb-1.5 flex items-center gap-2 text-[13px] font-semibold">
                    <span className="text-[color:var(--p-brand-text)]"><SectionIcon name={section.icon} size={16} /></span>
                    {section.title}
                  </p>
                  <div className="flex flex-wrap gap-1.5">
                    {section.topics.map((item) => (
                      <button
                        key={item.id}
                        type="button"
                        onClick={() => setPicked(item.id)}
                        className="cursor-pointer rounded-full border border-[color:var(--app-border)] px-3 py-1 text-[12px] font-medium hover:border-[color:var(--p-brand-line)] hover:text-[color:var(--p-brand-text)]"
                      >
                        {item.title}
                      </button>
                    ))}
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>

        <footer className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-[18px] py-3">
          <Link
            href={shown ? `${helpHref}#${shown.topic.id}` : helpHref}
            onClick={onClose}
            className="inline-flex min-h-9 items-center gap-1.5 rounded-[9px] border border-[color:var(--p-brand-line)] px-3 text-[12.5px] font-medium text-[color:var(--p-brand-text)] hover:bg-[var(--p-brand-soft)]"
          >
            Ver manual completo <ArrowUpRight size={14} aria-hidden="true" />
          </Link>
          <button
            type="button"
            onClick={download}
            disabled={downloading}
            className="app-muted inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-[9px] px-3 text-[12.5px] font-medium hover:bg-[var(--app-surface-muted)] hover:text-[var(--app-text)] disabled:cursor-wait"
          >
            <FileDown size={14} aria-hidden="true" /> {downloading ? "Generando…" : "Descargar manual PDF"}
          </button>
          {failed && <span className="text-[12px] text-[color:var(--p-danger-text)]">No se pudo generar el PDF.</span>}
        </footer>
      </aside>
    </div>
  );
}
