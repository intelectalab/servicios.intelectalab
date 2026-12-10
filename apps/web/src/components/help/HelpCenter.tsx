"use client";

import { useEffect, useMemo, useState } from "react";
import { BookOpen, ChevronRight, FileDown, Search, X } from "lucide-react";
import {
  HELP_ROLE_LABELS, ROLE_FILTER_ALL, ROLE_FILTER_MINE, filterSections, findTopic, manualFor, seesWholeManual, topicCount, topicState,
  type HelpAccess, type HelpManual, type HelpRole, type RoleFilter,
} from "@/lib/help";
import { downloadHelpPdf } from "@/lib/help/pdf";
import { Btn, Card, INPUT, PageHead, Screen, useToasts } from "@/components/ui/proto";
import { GoToModule, HelpTopicBody, RoleChips, SectionIcon, StateChip, TopicTabs } from "./HelpTopicBody";

const FEATURED_TONES = {
  amber: "border-[#c2770e]/30 bg-[#c2770e]/[0.08] [&_svg]:text-[#c2770e]",
  // Con el color de la empresa (no el azul fijo: la marca de la empresa reemplaza ese azul por su color sólido).
  blue: "border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] [&_svg]:text-[color:var(--p-brand-text)]",
  green: "border-[#15803d]/30 bg-[#15803d]/[0.08] [&_svg]:text-[#15803d]",
  violet: "border-[#6d4fd8]/30 bg-[#6d4fd8]/[0.08] [&_svg]:text-[#6d4fd8]",
} as const;

const ROLES = Object.keys(HELP_ROLE_LABELS) as HelpRole[];

/** Secciones del PDF: en la empresa, solo los temas de módulos que tiene en su plan. */
export function pdfSections(manual: HelpManual, access: HelpAccess) {
  return manual.sections
    .map((section) => ({ ...section, topics: section.topics.filter((topic) => { const state = topicState(topic, access); return state !== "plan"; }) }))
    .filter((section) => section.topics.length > 0);
}

export async function downloadManual(fullManual: HelpManual, access: HelpAccess, brand: "tenant" | "platform") {
  const manual = manualFor(fullManual, access);
  const notes: Record<string, string> = {};
  for (const section of manual.sections) {
    for (const topic of section.topics) {
      if (topicState(topic, access) === "off") notes[topic.id] = "Módulo apagado en la empresa: el administrador puede encenderlo en Administración -> Módulos y plan.";
    }
  }
  await downloadHelpPdf({ sections: pdfSections(manual, access), brand, notes });
}

/** Manual y autoayuda: buscador, perfiles, destacadas, módulos con sus temas y preguntas frecuentes. */
export function HelpCenter({ manual: fullManual, access, brand }: { manual: HelpManual; access: HelpAccess; brand: "tenant" | "platform" }) {
  const { toast, toasts } = useToasts();
  const manual = useMemo(() => manualFor(fullManual, access), [fullManual, access]);
  const whole = seesWholeManual(access);
  const [query, setQuery] = useState("");
  const [role, setRole] = useState<RoleFilter>(brand === "tenant" ? ROLE_FILTER_MINE : ROLE_FILTER_ALL);
  const [sectionId, setSectionId] = useState(manual.sections[0]?.id ?? "");
  const [topicId, setTopicId] = useState(manual.sections[0]?.topics[0]?.id ?? "");
  const [downloading, setDownloading] = useState(false);

  const visible = useMemo(() => filterSections(manual.sections, access, role, query), [manual.sections, access, role, query]);

  // "#tema" en la dirección (desde la ayuda contextual) abre ese tema.
  useEffect(() => {
    const wanted = decodeURIComponent(window.location.hash.slice(1));
    const found = wanted ? findTopic(manual.sections, wanted) : null;
    if (found) {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- el tema viene de la dirección (#tema), que no existe al renderizar en el servidor
      setSectionId(found.section.id);
      setTopicId(found.topic.id);
      setRole(ROLE_FILTER_ALL);
    }
  }, [manual.sections]);

  // Al filtrar, si el módulo elegido sale de la lista, se pasa al primero que quede (si queda alguno).
  const current = visible.find((section) => section.id === sectionId) ?? visible[0] ?? null;
  const topic = current?.topics.find((item) => item.id === topicId) ?? current?.topics[0] ?? null;

  function open(id: string) {
    const found = findTopic(manual.sections, id);
    if (!found) return;
    if (!visible.some((section) => section.topics.some((item) => item.id === id))) {
      setRole(ROLE_FILTER_ALL);
      setQuery("");
    }
    setSectionId(found.section.id);
    setTopicId(found.topic.id);
    document.getElementById("help-detail")?.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  async function download() {
    setDownloading(true);
    try {
      await downloadManual(manual, access, brand);
    } catch {
      toast("No se pudo generar el manual en PDF.", "danger");
    } finally {
      setDownloading(false);
    }
  }

  // Sin el manual entero no hay perfiles que elegir: solo se ve lo que la persona puede usar.
  const chips: [RoleFilter, string][] = !whole ? [] : [
    ...(brand === "tenant" ? [[ROLE_FILTER_MINE, "Lo que puedo usar"] as [RoleFilter, string]] : []),
    [ROLE_FILTER_ALL, "Todos"],
    ...(brand === "tenant" ? ROLES.map((item) => [item, HELP_ROLE_LABELS[item]] as [RoleFilter, string]) : []),
  ];

  return (
    <Screen>
      <PageHead
        title="Manual y autoayuda"
        actions={
          <Btn onClick={download} disabled={downloading}>
            <FileDown size={16} />
            <span>{downloading ? "Generando manual…" : "Descargar manual PDF completo"}</span>
          </Btn>
        }
        sub={
          <span className="inline-flex items-center gap-2">
            <BookOpen size={16} className="shrink-0 text-[color:var(--p-brand-text)]" aria-hidden="true" />
            Qué haces en cada pantalla, sus botones, los pasos más comunes y las dudas frecuentes.
          </span>
        }
      />

      <Card>
        <label className="relative block">
          <span className="sr-only">Buscar en el manual</span>
          <Search size={16} className="app-muted pointer-events-none absolute left-3 top-1/2 -translate-y-1/2" aria-hidden="true" />
          <input
            type="search"
            className={`${INPUT} !pl-9 !pr-9`}
            placeholder="¿Qué necesitas hacer? Busca por acción, pantalla o concepto (ej.: anular comprobante, respaldo)"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
          />
          {query && (
            <button type="button" onClick={() => setQuery("")} aria-label="Limpiar búsqueda" className="app-muted absolute right-2 top-1/2 grid h-7 w-7 -translate-y-1/2 cursor-pointer place-items-center rounded-md hover:bg-[var(--app-surface-muted)]">
              <X size={15} />
            </button>
          )}
        </label>
        {chips.length > 1 && (
          <div className="mt-3 flex flex-wrap items-center gap-1.5" role="group" aria-label="Perfil">
            <span className="app-muted mr-1 text-[12px]">Perfil:</span>
            {chips.map(([key, label]) => (
              <button
                key={key}
                type="button"
                aria-pressed={role === key}
                onClick={() => setRole(key)}
                className={`cursor-pointer rounded-full border px-3 py-1 text-[12.5px] font-medium transition ${
                  role === key
                    ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-accent,#1B8FC9)] text-[color:var(--p-on-accent,#fff)]"
                    : "border-[color:var(--app-border)] hover:border-[color:var(--p-brand-line)]"
                }`}
              >
                {label}
              </button>
            ))}
          </div>
        )}
      </Card>

      <p className="app-muted mb-2.5 text-[10.5px] font-semibold uppercase tracking-[.08em]">Áreas de ayuda destacadas</p>
      <div className="mb-[18px] grid gap-2.5 sm:grid-cols-2 xl:grid-cols-4">
        {manual.featured.map((item) => {
          const found = findTopic(manual.sections, item.topicId);
          if (!found) return null;
          return (
            <button
              key={item.topicId}
              type="button"
              onClick={() => open(item.topicId)}
              className={`flex cursor-pointer items-start gap-3 rounded-xl border px-3.5 py-3 text-left transition hover:shadow-[0_6px_16px_rgba(8,25,55,.10)] ${FEATURED_TONES[item.tone]}`}
            >
              <span className="mt-0.5 shrink-0"><SectionIcon name={found.section.icon} /></span>
              <span className="grid min-w-0 gap-0.5">
                <strong className="text-[13px] font-semibold">{item.title}</strong>
                <small className="app-muted text-[12px] leading-snug">{item.text}</small>
              </span>
            </button>
          );
        })}
      </div>

      <div className="grid gap-[18px] lg:grid-cols-[minmax(250px,320px)_minmax(0,1fr)]">
        {/* Margen propio: si la lista es más alta que el tema, no queda pegada a las preguntas frecuentes. */}
        <div className="min-w-0 lg:mb-[18px]">
          <p className="app-muted mb-2.5 text-[10.5px] font-semibold uppercase tracking-[.08em]">
            Módulos del sistema ({visible.length}) · {topicCount(visible)} pantallas
          </p>
          {visible.length === 0 ? (
            <Card>
              <p className="app-muted text-[13px]">
                {query ? "Ningún módulo menciona lo que buscas. Prueba con otras palabras." : "Tu perfil no tiene módulos con ayuda disponible. Puedes descargar el manual completo en PDF."}
              </p>
            </Card>
          ) : (
            <nav aria-label="Módulos del manual" className="grid gap-1.5">
              {visible.map((section) => {
                const on = section.id === current?.id;
                return (
                  <button
                    key={section.id}
                    type="button"
                    aria-current={on ? "true" : undefined}
                    onClick={() => { setSectionId(section.id); setTopicId(section.topics[0]?.id ?? ""); }}
                    className={`flex cursor-pointer items-center gap-3 rounded-xl border px-3 py-2.5 text-left transition ${
                      on
                        ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-accent,#1B8FC9)] text-[color:var(--p-on-accent,#fff)]"
                        : "app-surface border-[color:var(--app-border)] hover:border-[color:var(--p-brand-line)]"
                    }`}
                  >
                    <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-lg ${on ? "bg-white/15" : "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]"}`}>
                      <SectionIcon name={section.icon} />
                    </span>
                    <span className="grid min-w-0 flex-1">
                      <strong className="truncate text-[13px] font-semibold">{section.title}</strong>
                      <small className={`line-clamp-2 text-[11.5px] leading-snug ${on ? "opacity-85" : "app-muted"}`}>{section.summary}</small>
                    </span>
                    <span className={`shrink-0 text-[11px] tabular-nums ${on ? "opacity-85" : "app-muted"}`}>{section.topics.length}</span>
                    <ChevronRight size={16} className="shrink-0 opacity-70" aria-hidden="true" />
                  </button>
                );
              })}
            </nav>
          )}
        </div>

        <div id="help-detail" className="min-w-0 scroll-mt-4">
          {current && topic && (
            <Card>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 items-center gap-2.5">
                  <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]">
                    <SectionIcon name={current.icon} size={20} />
                  </span>
                  <div className="min-w-0">
                    <h2 className="text-[16px] font-semibold leading-tight">{current.title}</h2>
                    <p className="app-muted text-[12px]">{current.summary}</p>
                  </div>
                </div>
              </div>
              <div className="mt-3.5">
                <TopicTabs section={current} value={topic.id} onChange={setTopicId} />
              </div>
              <div className="mt-4 flex flex-wrap items-center justify-between gap-2.5 border-t border-[color:var(--app-border)] pt-3.5">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                  <h3 className="text-[15px] font-semibold">{topic.title}</h3>
                  <StateChip state={topicState(topic, access)} />
                </div>
                <GoToModule topic={topic} state={topicState(topic, access)} />
              </div>
              <div className="mb-4 mt-2"><RoleChips topic={topic} /></div>
              <HelpTopicBody topic={topic} />
            </Card>
          )}
        </div>
      </div>

      <Card title="Preguntas frecuentes del sistema">
        <div className="grid gap-2 md:grid-cols-2">
          {manual.faqs.map((faq) => (
            <div key={faq.q} className="flex items-start gap-2.5 rounded-xl border border-[color:var(--app-border)] px-3.5 py-2.5">
              <span className="mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full bg-[var(--p-brand-soft)] text-[11px] font-bold text-[color:var(--p-brand-text)]">?</span>
              <div className="min-w-0">
                <p className="text-[13px] font-semibold">{faq.q}</p>
                <p className="app-muted mt-0.5 text-[12.5px] leading-relaxed">{faq.a}</p>
              </div>
            </div>
          ))}
        </div>
      </Card>
      {toasts}
    </Screen>
  );
}
