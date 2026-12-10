"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { ArrowUpRight, BookOpen, Bot, ChevronRight, GraduationCap, Lock, SendHorizontal, ThumbsDown, ThumbsUp, Trash2, X } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { poppins } from "@/lib/fonts";
import { manualFor, searchTopics, topicState, type HelpAccess, type HelpManual } from "@/lib/help";
import { GoToModule } from "@/components/help/HelpTopicBody";

type ItemTone = "info" | "success" | "warning" | "danger" | null;
type CardItem = { label: string; sub: string | null; value: string | null; tone: ItemTone; href: string | null };
type Card = { title: string; text: string | null; items: CardItem[]; href: string | null; href_label: string | null; needs_input?: boolean };
type AskResponse = {
  id: string | null;
  kind: "answer" | "denied" | "unknown" | "greeting" | "capabilities";
  intent: string | null;
  card?: Card;
  lock?: "role" | "plan";
  how_to?: boolean;
  suggestions?: string[];
};
type Message =
  | { id: number; from: "user"; text: string }
  | { id: number; from: "bot"; question: string; response: AskResponse; feedback?: boolean }
  | { id: number; from: "error"; text: string };
type Alias = { id: string; term: string; meaning: string };
type Teaching = { aliases: Alias[]; unknown: { question: string; times: number }[]; stats: { total: number; answered: number; unknown: number; helpful: number; not_helpful: number } };

const TONES: Record<Exclude<ItemTone, null>, string> = {
  info: "border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]",
  success: "border-[color:var(--p-success-line)] bg-[var(--p-success-soft)] text-[color:var(--p-success-text)]",
  warning: "border-[color:var(--p-warning-text)]/30 bg-[var(--p-warning-soft)] text-[color:var(--p-warning-text)]",
  danger: "border-[color:var(--p-danger-line)] bg-[var(--p-danger-soft)] text-[color:var(--p-danger-text)]",
};

/**
 * Asistente (botón flotante y Alt+K): preguntas con palabras propias. Los datos los responde la API
 * con los permisos y el alcance de la persona; los "¿cómo hago...?", el manual (ya recortado por rol).
 * Quien administra la empresa le enseña palabras propias y ve lo que no entendió.
 */
export function AssistantPanel({
  endpoint, manual: fullManual, access, helpHref, storageKey,
}: { endpoint: string; manual: HelpManual; access: HelpAccess; helpHref: string; storageKey: string }) {
  const router = useRouter();
  const manual = useMemo(() => manualFor(fullManual, access), [fullManual, access]);
  const [open, setOpen] = useState(false);
  const [view, setView] = useState<"chat" | "teach">("chat");
  const [messages, setMessages] = useState<Message[]>([]);
  const [suggestions, setSuggestions] = useState<string[]>([]);
  const [canTeach, setCanTeach] = useState(false);
  const [text, setText] = useState("");
  const [thinking, setThinking] = useState(false);
  const listRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const nextId = useRef(1);
  const loaded = useRef(false);

  // La conversación sigue mientras la pestaña esté abierta (no se guarda en el servidor).
  useEffect(() => {
    try {
      const saved = sessionStorage.getItem(storageKey);
      if (saved) {
        const list = JSON.parse(saved) as Message[];
        // eslint-disable-next-line react-hooks/set-state-in-effect -- la conversación guardada solo existe en el navegador
        setMessages(list);
        nextId.current = Math.max(0, ...list.map((m) => m.id)) + 1;
      }
    } catch { /* sin conversación guardada */ }
  }, [storageKey]);
  useEffect(() => {
    try { sessionStorage.setItem(storageKey, JSON.stringify(messages.slice(-40))); } catch { /* almacenamiento lleno o bloqueado */ }
  }, [messages, storageKey]);

  const toggle = useCallback(() => setOpen((value) => !value), []);
  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.altKey && !event.ctrlKey && !event.metaKey && event.code === "KeyK") {
        event.preventDefault();
        toggle();
      } else if (event.key === "Escape" && open && !document.querySelector('[role="dialog"][aria-modal="true"]')) {
        setOpen(false);
      }
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [open, toggle]);

  useEffect(() => {
    if (!open) return;
    setTimeout(() => inputRef.current?.focus(), 50);
    if (loaded.current) return;
    loaded.current = true;
    apiFetch<{ suggestions: string[]; can_teach: boolean }>(endpoint)
      .then((data) => { setSuggestions(data.suggestions); setCanTeach(data.can_teach); })
      .catch(() => setSuggestions([]));
  }, [open, endpoint]);

  useEffect(() => {
    if (open && listRef.current) listRef.current.scrollTop = listRef.current.scrollHeight;
  }, [messages, thinking, open, view]);

  async function ask(question: string) {
    const value = question.trim();
    if (!value || thinking) return;
    setText("");
    setMessages((list) => [...list, { id: nextId.current++, from: "user", text: value }]);
    setThinking(true);
    try {
      const response = await apiFetch<AskResponse>(`${endpoint}/ask`, { method: "POST", body: JSON.stringify({ question: value }) });
      setMessages((list) => [...list, { id: nextId.current++, from: "bot", question: value, response }]);
    } catch (error) {
      const message = error instanceof ApiError && error.status === 429
        ? "Hiciste muchas preguntas seguidas. Espera un minuto e inténtalo de nuevo."
        : "No pude responder ahora. Inténtalo de nuevo en un momento.";
      setMessages((list) => [...list, { id: nextId.current++, from: "error", text: message }]);
    } finally {
      setThinking(false);
    }
  }

  async function sendFeedback(message: Extract<Message, { from: "bot" }>, helpful: boolean) {
    setMessages((list) => list.map((m) => (m.id === message.id ? { ...m, feedback: helpful } : m)));
    if (!message.response.id) return;
    try {
      await apiFetch(`${endpoint}/questions/${message.response.id}/feedback`, { method: "POST", body: JSON.stringify({ helpful }) });
    } catch { /* la marca es opcional */ }
  }

  // Al abrir un enlace el panel se cierra, para que se vea la pantalla (y se note aunque ya se esté en ella).
  function navigate(href: string) {
    setOpen(false);
    router.push(href);
  }

  function submit(event: FormEvent) {
    event.preventDefault();
    void ask(text);
  }

  return (
    <>
      {!open && (
        <button
          type="button"
          onClick={toggle}
          title="Asistente (Alt+K)"
          aria-label="Abrir el asistente (Alt+K)"
          className="fixed bottom-4 right-4 z-[250] grid size-12 cursor-pointer place-items-center rounded-full bg-[var(--p-accent,#1B8FC9)] text-[color:var(--p-on-accent,#fff)] shadow-[0_10px_25px_rgba(8,25,55,.28)] transition-transform hover:scale-105 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--p-accent,#1B8FC9)] print:hidden"
        >
          <Bot size={24} aria-hidden="true" />
        </button>
      )}
      {open && (
        <section
          role="complementary"
          aria-label="Asistente"
          className={`${poppins.className} app-text fixed inset-0 z-[250] flex flex-col bg-[var(--app-page)] text-sm sm:inset-auto sm:bottom-4 sm:right-4 sm:h-[min(640px,calc(100dvh-5rem))] sm:w-[420px] sm:rounded-2xl sm:border sm:border-[color:var(--app-border)] sm:shadow-[0_20px_50px_rgba(8,25,55,.28)] print:hidden`}
        >
          <header className="app-surface flex items-center gap-2 border-b border-[color:var(--app-border)] px-3 py-2.5 sm:rounded-t-2xl">
            <span className="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]">
              <Bot size={17} aria-hidden="true" />
            </span>
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-semibold">{view === "teach" ? "Enseñar al asistente" : "Asistente"}</span>
              <span className="app-muted block text-[11px]">{view === "teach" ? "Palabras propias de tu empresa" : "Responde con los datos que puedes ver · Alt+K"}</span>
            </span>
            {canTeach && (
              <button type="button" onClick={() => setView(view === "teach" ? "chat" : "teach")} title={view === "teach" ? "Volver al chat" : "Enseñar palabras"}
                aria-label={view === "teach" ? "Volver al chat" : "Enseñar palabras"} aria-pressed={view === "teach"}
                className="app-muted grid size-8 cursor-pointer place-items-center rounded-lg hover:bg-[var(--app-surface-muted)] hover:text-[var(--app-text)]">
                <GraduationCap size={17} />
              </button>
            )}
            {view === "chat" && messages.length > 0 && (
              <button type="button" onClick={() => setMessages([])} title="Borrar la conversación" aria-label="Borrar la conversación"
                className="app-muted grid size-8 cursor-pointer place-items-center rounded-lg hover:bg-[var(--app-surface-muted)] hover:text-[var(--app-text)]">
                <Trash2 size={16} />
              </button>
            )}
            <button type="button" onClick={() => setOpen(false)} title="Cerrar (Esc)" aria-label="Cerrar el asistente"
              className="app-muted grid size-8 cursor-pointer place-items-center rounded-lg hover:bg-[var(--app-surface-muted)] hover:text-[var(--app-text)]">
              <X size={18} />
            </button>
          </header>

          {view === "teach" ? (
            <TeachView endpoint={endpoint} onUse={(term) => { setView("chat"); void ask(term); }} />
          ) : (
            <>
              <div ref={listRef} className="flex-1 space-y-3 overflow-y-auto p-3" aria-live="polite">
                {messages.length === 0 && (
                  <div className="app-surface rounded-xl border border-dashed border-[color:var(--app-border)] p-3">
                    <p className="font-semibold">Hola, ¿en qué te ayudo?</p>
                    <p className="app-muted mt-0.5 text-[12.5px]">Pregunta por tus pendientes, un documento por su código o cómo hacer algo en el sistema.</p>
                    <Suggestions list={suggestions} onPick={ask} />
                  </div>
                )}
                {messages.map((message) => {
                  if (message.from === "user") {
                    return (
                      <div key={message.id} className="flex justify-end">
                        <p className="max-w-[85%] rounded-2xl rounded-br-md bg-[var(--p-accent,#1B8FC9)] px-3 py-2 text-[13px] text-[color:var(--p-on-accent,#fff)]">{message.text}</p>
                      </div>
                    );
                  }
                  if (message.from === "error") {
                    return <p key={message.id} className="rounded-xl border border-[color:var(--p-danger-line)] bg-[var(--p-danger-soft)] px-3 py-2 text-[12.5px] text-[color:var(--p-danger-text)]">{message.text}</p>;
                  }
                  return (
                    <BotAnswer key={message.id} message={message} manual={manual} access={access} helpHref={helpHref}
                      onNavigate={navigate} onClose={() => setOpen(false)} onPick={ask} onFeedback={(helpful) => sendFeedback(message, helpful)} />
                  );
                })}
                {thinking && (
                  <p className="app-muted flex items-center gap-1.5 px-1 text-[12.5px]" role="status">
                    <span className="inline-flex gap-0.5" aria-hidden="true">
                      <span className="size-1.5 animate-bounce rounded-full bg-current [animation-delay:-0.3s]" />
                      <span className="size-1.5 animate-bounce rounded-full bg-current [animation-delay:-0.15s]" />
                      <span className="size-1.5 animate-bounce rounded-full bg-current" />
                    </span>
                    Buscando…
                  </p>
                )}
              </div>
              <form onSubmit={submit} className="app-surface flex items-center gap-2 border-t border-[color:var(--app-border)] p-2.5 sm:rounded-b-2xl">
                <label className="relative min-w-0 flex-1">
                  <span className="sr-only">Escribe tu pregunta</span>
                  <input
                    ref={inputRef}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    maxLength={200}
                    placeholder="Escribe tu pregunta, por ejemplo: ¿Qué vence esta semana?"
                    className="app-surface w-full rounded-xl border border-[color:var(--app-border)] px-3 py-2 text-[13px] outline-none focus:border-[color:var(--p-accent,#1B8FC9)]"
                  />
                </label>
                <button type="submit" disabled={!text.trim() || thinking} aria-label="Enviar pregunta"
                  className="grid size-9 shrink-0 cursor-pointer place-items-center rounded-xl bg-[var(--p-accent,#1B8FC9)] text-[color:var(--p-on-accent,#fff)] disabled:cursor-not-allowed disabled:opacity-40">
                  <SendHorizontal size={17} />
                </button>
              </form>
            </>
          )}
        </section>
      )}
    </>
  );
}

function Suggestions({ list, onPick }: { list: string[]; onPick: (question: string) => void }) {
  if (!list.length) return null;
  return (
    <div className="mt-2 flex flex-wrap gap-1.5">
      {list.map((question) => (
        <button key={question} type="button" onClick={() => onPick(question)}
          className="app-surface cursor-pointer rounded-full border border-[color:var(--app-border)] px-2.5 py-1 text-left text-[12px] hover:border-[color:var(--p-brand-line)] hover:text-[color:var(--p-brand-text)]">
          {question}
        </button>
      ))}
    </div>
  );
}

function BotAnswer({
  message, manual, access, helpHref, onNavigate, onClose, onPick, onFeedback,
}: {
  message: Extract<Message, { from: "bot" }>;
  manual: HelpManual;
  access: HelpAccess;
  helpHref: string;
  onNavigate: (href: string) => void;
  onClose: () => void;
  onPick: (question: string) => void;
  onFeedback: (helpful: boolean) => void;
}) {
  const { response, question } = message;
  // Lo que no es una consulta de datos se busca en el manual (solo los temas de la persona).
  const topics = useMemo(() => (response.kind === "unknown" ? searchTopics(manual.sections, question) : []), [response.kind, manual.sections, question]);
  const askFeedback = (response.kind === "answer" && !response.card?.needs_input) || (response.kind === "unknown" && topics.length > 0);

  return (
    <div className="space-y-2">
      {response.kind === "greeting" && (
        <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
          <p className="text-[13px]">Hola. Pregúntame con tus palabras; por ejemplo:</p>
          <Suggestions list={response.suggestions ?? []} onPick={onPick} />
        </div>
      )}

      {response.card && <AnswerCard card={response.card} locked={response.kind === "denied"} onNavigate={onNavigate} />}

      {response.kind === "unknown" && (
        topics.length > 0 ? (
          <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
            <p className="flex items-center gap-1.5 text-[12.5px] font-semibold"><BookOpen size={14} aria-hidden="true" /> En el manual</p>
            <div className="mt-2 space-y-2.5">
              {topics.map(({ section, topic }) => (
                <div key={topic.id} className="rounded-lg border border-[color:var(--app-border)] p-2.5">
                  <p className="app-muted text-[10.5px] font-semibold uppercase tracking-[.06em]">{section.title}</p>
                  <p className="text-[13px] font-semibold">{topic.title}</p>
                  {topic.steps.length > 0 && (
                    <ol className="mt-1 list-decimal space-y-0.5 pl-4 text-[12.5px]">
                      {topic.steps.slice(0, 4).map((step) => <li key={step}>{step}</li>)}
                    </ol>
                  )}
                  <div className="mt-2 flex flex-wrap items-center gap-2">
                    <GoToModule topic={topic} state={topicState(topic, access)} onNavigate={onClose} />
                    <Link href={`${helpHref}#${topic.id}`} onClick={onClose} className="inline-flex items-center gap-1 text-[12px] font-medium text-[color:var(--p-brand-text)] hover:underline">
                      Ver en el manual <ArrowUpRight size={13} />
                    </Link>
                  </div>
                </div>
              ))}
            </div>
          </div>
        ) : (
          <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
            <p className="text-[13px]">No entendí la pregunta. Prueba con otras palabras o con una de estas:</p>
            <Suggestions list={response.suggestions ?? []} onPick={onPick} />
            <Link href={helpHref} onClick={onClose} className="mt-2 inline-flex items-center gap-1 text-[12px] font-medium text-[color:var(--p-brand-text)] hover:underline">
              Buscar en el manual <ArrowUpRight size={13} />
            </Link>
          </div>
        )
      )}

      {askFeedback && (
        <div className="app-muted flex items-center gap-1.5 px-1 text-[11.5px]">
          {message.feedback === undefined ? (
            <>
              <span>¿Te sirvió?</span>
              <button type="button" onClick={() => onFeedback(true)} aria-label="Sí, me sirvió" className="grid size-6 cursor-pointer place-items-center rounded-md hover:bg-[var(--app-surface-muted)] hover:text-[color:var(--p-success-text)]"><ThumbsUp size={13} /></button>
              <button type="button" onClick={() => onFeedback(false)} aria-label="No me sirvió" className="grid size-6 cursor-pointer place-items-center rounded-md hover:bg-[var(--app-surface-muted)] hover:text-[color:var(--p-danger-text)]"><ThumbsDown size={13} /></button>
            </>
          ) : (
            <span>{message.feedback ? "Gracias." : "Gracias: lo usaremos para mejorar las respuestas."}</span>
          )}
        </div>
      )}
    </div>
  );
}

function AnswerCard({ card, locked, onNavigate }: { card: Card; locked: boolean; onNavigate: (href: string) => void }) {
  return (
    <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
      <p className="flex items-center gap-1.5 text-[13px] font-semibold">
        {locked && <Lock size={14} className="text-[color:var(--p-warning-text)]" aria-hidden="true" />}
        {card.title}
      </p>
      {card.text && <p className="app-muted mt-0.5 text-[12.5px]">{card.text}</p>}
      {card.items.length > 0 && (
        <ul className="mt-2 space-y-1.5">
          {card.items.map((item, index) => {
            const body = (
              <>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-[12.5px] font-medium">{item.label}</span>
                  {item.sub && <span className="app-muted block truncate text-[11.5px]">{item.sub}</span>}
                </span>
                {item.value && (
                  <span className={`shrink-0 rounded-md border px-1.5 py-0.5 text-[11.5px] font-semibold ${item.tone ? TONES[item.tone] : "border-[color:var(--app-border)]"}`}>{item.value}</span>
                )}
                {!item.value && item.tone && <span className={`size-2 shrink-0 rounded-full border ${TONES[item.tone]}`} aria-hidden="true" />}
                {item.href && <ChevronRight size={15} className="app-muted shrink-0" aria-hidden="true" />}
              </>
            );
            return (
              <li key={`${item.label}-${index}`}>
                {item.href ? (
                  <button type="button" onClick={() => onNavigate(item.href as string)}
                    className="flex w-full cursor-pointer items-center gap-2 rounded-lg border border-[color:var(--app-border)] px-2.5 py-1.5 text-left hover:border-[color:var(--p-brand-line)]">
                    {body}
                  </button>
                ) : (
                  <div className="flex items-center gap-2 rounded-lg border border-[color:var(--app-border)] px-2.5 py-1.5">{body}</div>
                )}
              </li>
            );
          })}
        </ul>
      )}
      {card.href && (
        <button type="button" onClick={() => onNavigate(card.href as string)}
          className="mt-2 inline-flex cursor-pointer items-center gap-1 text-[12px] font-medium text-[color:var(--p-brand-text)] hover:underline">
          {card.href_label ?? "Ver en el módulo"} <ArrowUpRight size={13} />
        </button>
      )}
    </div>
  );
}

/** Sinónimos de la empresa y las preguntas que el asistente no entendió (30 días). */
function TeachView({ endpoint, onUse }: { endpoint: string; onUse: (question: string) => void }) {
  const [data, setData] = useState<Teaching | null>(null);
  const [failed, setFailed] = useState(false);
  const [term, setTerm] = useState("");
  const [meaning, setMeaning] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const load = useCallback(() => {
    apiFetch<Teaching>(`${endpoint}/teaching`).then(setData).catch(() => setFailed(true));
  }, [endpoint]);
  useEffect(() => { load(); }, [load]);

  async function add(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError(null);
    try {
      await apiFetch(`${endpoint}/aliases`, { method: "POST", body: JSON.stringify({ term, meaning }) });
      setTerm("");
      setMeaning("");
      load();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "No se pudo guardar.");
    } finally {
      setSaving(false);
    }
  }

  async function remove(alias: Alias) {
    try {
      await apiFetch(`${endpoint}/aliases/${alias.id}`, { method: "DELETE" });
      load();
    } catch {
      setError("No se pudo quitar.");
    }
  }

  const input = "app-surface w-full rounded-lg border border-[color:var(--app-border)] px-2.5 py-1.5 text-[13px] outline-none focus:border-[color:var(--p-accent,#1B8FC9)]";

  return (
    <div className="flex-1 space-y-3 overflow-y-auto p-3">
      <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
        <p className="text-[13px] font-semibold">Palabras propias</p>
        <p className="app-muted mt-0.5 text-[12px]">Si en tu empresa a la orden de trabajo le dicen «guía», escribe «guía» = «orden de trabajo». Vale para todos los usuarios de tu empresa.</p>
        <form onSubmit={add} className="mt-2 grid grid-cols-[1fr_auto_1fr] items-center gap-1.5">
          <label><span className="sr-only">Palabra</span><input className={input} value={term} onChange={(e) => setTerm(e.target.value)} placeholder="guía" maxLength={60} required /></label>
          <span className="app-muted text-[12px]">=</span>
          <label><span className="sr-only">Significa</span><input className={input} value={meaning} onChange={(e) => setMeaning(e.target.value)} placeholder="orden de trabajo" maxLength={80} required /></label>
          <button type="submit" disabled={saving || term.trim().length < 2 || meaning.trim().length < 2}
            className="col-span-3 mt-1 cursor-pointer rounded-lg bg-[var(--p-accent,#1B8FC9)] px-3 py-1.5 text-[12.5px] font-semibold text-[color:var(--p-on-accent,#fff)] disabled:cursor-not-allowed disabled:opacity-40">
            {saving ? "Guardando…" : "Enseñar"}
          </button>
        </form>
        {error && <p className="mt-1.5 text-[12px] text-[color:var(--p-danger-text)]" role="alert">{error}</p>}
        {failed && <p className="mt-1.5 text-[12px] text-[color:var(--p-danger-text)]" role="alert">No se pudo cargar.</p>}
        {data && data.aliases.length > 0 && (
          <ul className="mt-2.5 space-y-1">
            {data.aliases.map((alias) => (
              <li key={alias.id} className="flex items-center gap-2 rounded-lg border border-[color:var(--app-border)] px-2.5 py-1.5 text-[12.5px]">
                <span className="min-w-0 flex-1 truncate"><strong>{alias.term}</strong> <span className="app-muted">=</span> {alias.meaning}</span>
                <button type="button" onClick={() => remove(alias)} aria-label={`Quitar ${alias.term}`} className="app-muted grid size-6 cursor-pointer place-items-center rounded-md hover:text-[color:var(--p-danger-text)]"><Trash2 size={13} /></button>
              </li>
            ))}
          </ul>
        )}
      </div>

      {data && (
        <div className="app-surface rounded-xl border border-[color:var(--app-border)] p-3">
          <p className="text-[13px] font-semibold">Lo que no entendió (30 días)</p>
          <p className="app-muted mt-0.5 text-[12px]">
            {data.stats.total
              ? `${data.stats.answered} de ${data.stats.total} preguntas respondidas · ${data.stats.helpful} útiles · ${data.stats.not_helpful} no útiles. Los números se ocultan (#).`
              : "Todavía no hay preguntas."}
          </p>
          {data.unknown.length > 0 && (
            <ul className="mt-2 space-y-1">
              {data.unknown.map((row) => (
                <li key={row.question} className="flex items-center gap-2 rounded-lg border border-[color:var(--app-border)] px-2.5 py-1.5 text-[12.5px]">
                  <span className="min-w-0 flex-1">{row.question}</span>
                  {row.times > 1 && <span className="app-muted shrink-0 text-[11px]">{row.times} veces</span>}
                  <button type="button" onClick={() => onUse(row.question.replace(/#/g, ""))} title="Volver a preguntar" aria-label="Volver a preguntar"
                    className="app-muted grid size-6 cursor-pointer place-items-center rounded-md hover:text-[color:var(--p-brand-text)]"><SendHorizontal size={13} /></button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
