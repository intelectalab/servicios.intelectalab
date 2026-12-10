"use client";

import Link from "next/link";
import {
  ArrowUpRight, BookOpen, BriefcaseBusiness, Building2, CircleHelp, Coins, Globe, Home, LifeBuoy, Lock, Package, Settings, ShieldCheck,
  ShoppingCart, Target, UserRound, Users, Wrench, type LucideIcon,
} from "lucide-react";
import { HELP_ROLE_LABELS, type HelpSection, type HelpTopic, type TopicState } from "@/lib/help";

const ICONS: Record<string, LucideIcon> = {
  BookOpen, BriefcaseBusiness, Building2, Coins, Globe, Home, LifeBuoy, Package, Settings, ShieldCheck, ShoppingCart, Target, UserRound, Users, Wrench,
};

export function SectionIcon({ name, size = 18 }: { name: string; size?: number }) {
  const Icon = ICONS[name] ?? CircleHelp;
  return <Icon size={size} aria-hidden="true" />;
}

export const STATE_TEXT: Record<Exclude<TopicState, "open">, string> = {
  plan: "Esta pantalla no está incluida en el plan de tu empresa",
  off: "Este módulo está apagado en tu empresa: el administrador puede encenderlo en Administración → Módulos y plan",
  role: "Tu rol no tiene permiso para abrir esta pantalla",
};

const STATE_CHIP: Record<Exclude<TopicState, "open">, string> = { plan: "Plan", off: "Apagado", role: "Sin permiso" };

export function StateChip({ state }: { state: TopicState }) {
  if (state === "open") return null;
  return (
    <span title={STATE_TEXT[state]} className="app-muted inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--app-surface-muted)] px-2 py-0.5 text-[10.5px] font-semibold">
      <Lock size={11} aria-hidden="true" />
      {STATE_CHIP[state]}
    </span>
  );
}

/** "Ir a este módulo": con candado y su motivo si la persona no puede abrir la pantalla. */
export function GoToModule({ topic, state, onNavigate }: { topic: HelpTopic; state: TopicState; onNavigate?: () => void }) {
  if (!topic.href) return null;
  const base = "inline-flex min-h-9 items-center gap-1.5 rounded-[9px] border px-3 text-[12.5px] font-medium whitespace-nowrap";
  if (state !== "open") {
    return (
      <span title={STATE_TEXT[state]} aria-disabled="true" className={`${base} app-muted cursor-not-allowed border-[color:var(--app-border)] opacity-70`}>
        Ir a este módulo <Lock size={13} aria-hidden="true" />
      </span>
    );
  }
  return (
    <Link href={topic.href} onClick={onNavigate} className={`${base} border-[color:var(--p-brand-line)] text-[color:var(--p-brand-text)] hover:bg-[var(--p-brand-soft)]`}>
      Ir a este módulo <ArrowUpRight size={14} aria-hidden="true" />
    </Link>
  );
}

export function RoleChips({ topic }: { topic: HelpTopic }) {
  return (
    <div className="flex flex-wrap items-center gap-1.5">
      <span className="app-muted text-[12px]">Aplica a:</span>
      {topic.roles.map((role) => (
        <span key={role} className="rounded-full bg-[var(--p-brand-soft)] px-2 py-0.5 text-[11px] font-medium text-[color:var(--p-brand-soft-text)]">
          {HELP_ROLE_LABELS[role]}
        </span>
      ))}
    </div>
  );
}

const LABEL = "app-muted mb-2 text-[10.5px] font-semibold uppercase tracking-[.08em]";

/** Los cuatro bloques de un tema: qué haces, acciones y botones, pasos y dudas. */
export function HelpTopicBody({ topic, compact = false }: { topic: HelpTopic; compact?: boolean }) {
  return (
    <div className="grid gap-4">
      <div className="rounded-xl border border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] px-4 py-3 text-[color:var(--p-brand-soft-text)]">
        <p className="text-[12.5px] font-semibold">¿Qué estás haciendo en {topic.title}?</p>
        <p className="mt-1 text-[13px] leading-relaxed">{topic.what}</p>
      </div>

      {topic.actions.length > 0 && (
        <div>
          <p className={LABEL}>Acciones clave y botones</p>
          <div className={`grid gap-2 ${compact ? "" : "md:grid-cols-2"}`}>
            {topic.actions.map((action) => (
              <div key={action.label} className="rounded-xl border border-[color:var(--app-border)] px-3.5 py-2.5">
                <p className="text-[13px] font-semibold">{action.label}</p>
                <p className="app-muted mt-0.5 text-[12.5px] leading-relaxed">{action.text}</p>
              </div>
            ))}
          </div>
        </div>
      )}

      {topic.steps.length > 0 && (
        <div>
          <p className={LABEL}>Guía operativa paso a paso</p>
          <ol className="grid gap-2">
            {topic.steps.map((step, index) => (
              <li key={step} className="flex items-start gap-2.5 text-[13px] leading-relaxed">
                <span className="grid h-6 w-6 shrink-0 place-items-center rounded-full bg-[var(--p-accent,#1B8FC9)] text-[11px] font-semibold text-[color:var(--p-on-accent,#fff)]">{index + 1}</span>
                <span className="pt-0.5">{step}</span>
              </li>
            ))}
          </ol>
        </div>
      )}

      {topic.faqs && topic.faqs.length > 0 && (
        <div>
          <p className={LABEL}>Dudas frecuentes de esta pantalla</p>
          <div className="grid gap-2">
            {topic.faqs.map((faq) => (
              <div key={faq.q} className="rounded-xl bg-[var(--app-surface-muted)] px-3.5 py-2.5">
                <p className="text-[13px] font-semibold">{faq.q}</p>
                <p className="app-muted mt-0.5 text-[12.5px] leading-relaxed">{faq.a}</p>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}

/** Pestañas de los temas de un módulo (bajan de línea en vez de esconderse). */
export function TopicTabs({ section, value, onChange }: { section: HelpSection; value: string; onChange: (id: string) => void }) {
  if (section.topics.length < 2) return null;
  return (
    <div role="tablist" aria-label={`Temas de ${section.title}`} className="flex flex-wrap gap-1.5">
      {section.topics.map((topic) => {
        const on = topic.id === value;
        return (
          <button
            key={topic.id}
            type="button"
            role="tab"
            aria-selected={on}
            onClick={() => onChange(topic.id)}
            className={`cursor-pointer rounded-full border px-3 py-1 text-[12.5px] font-medium transition ${
              on
                ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-accent,#1B8FC9)] text-[color:var(--p-on-accent,#fff)]"
                : "border-[color:var(--app-border)] hover:border-[color:var(--p-brand-line)] hover:text-[color:var(--p-brand-text)]"
            }`}
          >
            {topic.title}
          </button>
        );
      })}
    </div>
  );
}
