"use client";

import { createContext, useContext, useEffect, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";

/**
 * Contenido editable de la landing (Consola → Landing → Secciones): textos fijos, secciones nuevas
 * armadas desde un modelo y el orden de los bloques. Todo llega ya validado y saneado por la API;
 * aquí los textos se muestran siempre como texto (React los escapa). El único HTML es el del texto
 * libre, que la API limpia con las mismas reglas del blog.
 */

export type Lang = "es" | "en";
export interface Pair { es: string; en: string }
export interface Button { action: "none" | "demo" | "register" | "link"; label: Pair; url: string }
export interface SectionContent {
  background?: "white" | "sand" | "blue" | "navy";
  [field: string]: unknown;
}
export interface LandingSection { key: string; type: string; content: SectionContent }
export interface LandingBlocks { order: string[]; hidden: string[] }
export interface LandingData {
  preview?: boolean;
  blocks: LandingBlocks | null;
  sections: LandingSection[];
  texts: Record<string, Pair>;
}

const TextsContext = createContext<{ texts: Record<string, Pair>; lang: Lang; live: boolean }>({ texts: {}, lang: "es", live: false });

/** live: editor en vivo; cada texto editable queda marcado (data-t) para poder elegirlo con un clic. */
export function LandingTextsProvider({ texts, lang, live = false, children }: { texts: Record<string, Pair>; lang: Lang; live?: boolean; children: ReactNode }) {
  return <TextsContext.Provider value={{ texts, lang, live }}>{children}</TextsContext.Provider>;
}

/** El texto en el idioma pedido; sin inglés, el castellano. */
export function pick(pair: unknown, lang: Lang): string {
  if (!pair || typeof pair !== "object") return "";
  const p = pair as Partial<Pair>;
  return (lang === "en" ? p.en || p.es : p.es) || "";
}

/** *Así* marca la parte resaltada (en la portada, el subrayado de marca). */
export function marked(text: string, mark?: string): ReactNode {
  const parts = text.split("*");
  if (parts.length < 3) return text;
  return parts.map((part, i) => (i % 2 === 1 && i < parts.length - 1 ? (mark ? <span key={i} className={mark}>{part}</span> : <em key={i}>{part}</em>) : part));
}

/**
 * Texto fijo editable. Sin cambio guardado muestra el de siempre (y el traductor de la landing lo
 * pasa al inglés con landing-en.ts); con cambio, el guardado en el idioma elegido.
 */
export function T({ k, mark, children }: { k: string; mark?: string; children: ReactNode }) {
  const { texts, lang, live } = useContext(TextsContext);
  const value = texts[k] ? (lang === "en" ? texts[k].en || texts[k].es : texts[k].es) : "";
  if (!value) return live ? <span data-t={k} style={{ display: "contents" }}>{children}</span> : <>{children}</>;
  return <span data-no-translate="" data-t={k} style={{ display: "contents" }}>{marked(value, mark)}</span>;
}

// ---- Orden de los bloques ----

/**
 * Ordena y oculta los bloques de #blocks. Lo que no está en el orden guardado queda donde estaba;
 * una sección nueva sin lugar guardado va antes del llamado final.
 */
export function applyBlockOrder(host: HTMLElement, blocks: LandingBlocks | null) {
  const els = Array.from(host.children).filter((el): el is HTMLElement => el instanceof HTMLElement && Boolean(el.dataset.block));
  const byKey = new Map(els.map((el) => [el.dataset.block as string, el]));
  const keys = (blocks?.order ?? els.map((el) => el.dataset.block as string)).filter((k) => byKey.has(k));
  for (const el of els) {
    const k = el.dataset.block as string;
    if (keys.includes(k)) continue;
    const cta = keys.indexOf("cta");
    if (k.startsWith("s-") && cta >= 0) keys.splice(cta, 0, k);
    else keys.push(k);
  }
  const hidden = new Set(blocks?.hidden ?? []);
  for (const k of keys) {
    const el = byKey.get(k)!;
    host.appendChild(el);
    el.hidden = hidden.has(k);
  }
}

// ---- Secciones nuevas ----

const BG: Record<string, string> = { white: "sec", sand: "sec b-sand", blue: "sec b-blue", navy: "sec b-navy on-dark" };
// .b-blue la landing la redefine como banda clara con bordes: solo .b-navy es fondo oscuro.
const DARK = new Set(["navy"]);

function Btn({ b, lang, primary, dark }: { b?: Button; lang: Lang; primary: boolean; dark: boolean }) {
  if (!b || b.action === "none") return null;
  const label = pick(b.label, lang);
  if (!label) return null;
  const cls = `btn ${primary ? "btn-orange" : dark ? "btn-line-w" : "btn-secondary"}`;
  if (b.action === "demo") return <button className={cls} type="button" data-open="m-demo">{label}</button>;
  const href = b.action === "register" ? "#precios" : b.url;
  const external = /^https:\/\//i.test(href);
  return <a className={cls} href={href} {...(external ? { target: "_blank", rel: "noopener noreferrer" } : {})}>{label}</a>;
}

function Head({ c, lang, sub }: { c: SectionContent; lang: Lang; sub?: string }) {
  const kicker = pick(c.kicker, lang);
  const title = pick(c.title, lang);
  const text = sub ? pick(c[sub], lang) : "";
  if (!kicker && !title && !text) return null;
  return (
    <div className="sec-head">
      {kicker && <span className="eyebrow">{kicker}</span>}
      {title && <h2>{title}</h2>}
      {text && <p>{text}</p>}
    </div>
  );
}

function Paragraphs({ text }: { text: string }) {
  return <>{text.split(/\n{2,}/).map((p, i) => <p key={i}>{p}</p>)}</>;
}

function Faq({ items, lang }: { items: { q: Pair; a: Pair }[]; lang: Lang }) {
  const [open, setOpen] = useState(0);
  return (
    <div className="faq-list">
      {items.map((it, i) => (
        <div key={i} className={`faq-item${open === i ? " open" : ""}`}>
          <button className="faq-q" type="button" aria-expanded={open === i} onClick={() => setOpen(open === i ? -1 : i)}>
            {pick(it.q, lang)}<span className="ic"><span className="ms">add</span></span>
          </button>
          <div className="faq-a"><div><Paragraphs text={pick(it.a, lang)} /></div></div>
        </div>
      ))}
    </div>
  );
}

function initials(name: string) {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
}

/** Lo de adentro de una sección según su modelo. */
export function SectionBody({ s, lang }: { s: LandingSection; lang: Lang }) {
  const c = s.content;
  const dark = DARK.has(c.background ?? "white");
  const items = (Array.isArray(c.items) ? c.items : []) as Record<string, unknown>[];

  switch (s.type) {
    case "text_image": {
      const body = pick(c.body, lang);
      return (
        <div className="wrap">
          <div className={`ls-media${c.side === "right" ? " img-right" : ""}`}>
            {typeof c.image === "string" && c.image && (
              <figure className="ls-media-img"><img src={c.image} alt={pick(c.image_alt, lang)} loading="lazy" /></figure>
            )}
            <div className="ls-media-copy">
              <Head c={c} lang={lang} />
              {body && <div className="ls-body"><Paragraphs text={body} /></div>}
              <div className="ls-actions"><Btn b={c.button as Button} lang={lang} primary dark={dark} /></div>
            </div>
          </div>
        </div>
      );
    }
    case "cards":
      return (
        <div className="wrap">
          <Head c={c} lang={lang} sub="subtitle" />
          <div className={`mods ls-cards n${items.length}`}>
            {items.map((it, i) => (
              <article className="mod" key={i}>
                <div className="mod-top"><span className="mod-ic"><span className="ms">{String(it.icon ?? "bolt")}</span></span></div>
                <h3>{pick(it.title, lang)}</h3>
                {pick(it.text, lang) && <p>{pick(it.text, lang)}</p>}
              </article>
            ))}
          </div>
        </div>
      );
    case "testimonials":
      return (
        <div className="wrap">
          <Head c={c} lang={lang} />
          <div className={`testis n${Math.min(items.length, 3)}`}>
            {items.map((it, i) => {
              const name = pick(it.name, lang);
              return (
                <article key={i} className={`testi${i === 0 && items.length > 1 ? " big" : ""}`}>
                  <blockquote>“{pick(it.quote, lang)}”</blockquote>
                  <div className="testi-a"><span className="avatar">{initials(name)}</span><div><b>{name}</b>{pick(it.detail, lang) && <small>{pick(it.detail, lang)}</small>}</div></div>
                </article>
              );
            })}
          </div>
        </div>
      );
    case "faq":
      return (
        <div className="wrap">
          <Head c={c} lang={lang} />
          <Faq items={items as unknown as { q: Pair; a: Pair }[]} lang={lang} />
        </div>
      );
    case "cta":
      return (
        <div className="wrap ls-cta">
          {pick(c.title, lang) && <h2>{pick(c.title, lang)}</h2>}
          {pick(c.text, lang) && <p>{pick(c.text, lang)}</p>}
          <div className="ls-actions">
            <Btn b={c.button as Button} lang={lang} primary dark={dark} />
            <Btn b={c.button2 as Button} lang={lang} primary={false} dark={dark} />
          </div>
        </div>
      );
    case "logos":
      return (
        <div className="wrap">
          <Head c={c} lang={lang} />
          <div className="ls-logos">
            {items.map((it, i) => (typeof it.image === "string" && it.image ? (
              <figure key={i}><img src={it.image} alt={pick(it.name, lang)} title={pick(it.name, lang)} loading="lazy" /></figure>
            ) : null))}
          </div>
        </div>
      );
    case "video": {
      const v = c.video as { provider?: string; id?: string } | null;
      const src = v?.provider === "youtube" && /^[A-Za-z0-9_-]{11}$/.test(v.id ?? "")
        ? `https://www.youtube-nocookie.com/embed/${v.id}?rel=0`
        : v?.provider === "vimeo" && /^\d{6,12}$/.test(v.id ?? "") ? `https://player.vimeo.com/video/${v.id}?dnt=1` : null;
      return (
        <div className="wrap">
          <Head c={c} lang={lang} sub="text" />
          {src && (
            <div className="ls-video">
              <iframe src={src} title={pick(c.title, lang) || "Video"} loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" referrerPolicy="strict-origin-when-cross-origin" allowFullScreen />
            </div>
          )}
        </div>
      );
    }
    case "rich": {
      const html = pick(c.html, lang);
      return (
        <div className="wrap">
          <Head c={c} lang={lang} />
          {/* HTML saneado por la API (mismas reglas que el blog): sin scripts, estilos ni atributos. */}
          <div className="ls-rich" dangerouslySetInnerHTML={{ __html: html }} />
        </div>
      );
    }
    default:
      return null;
  }
}

/**
 * Crea un <section> por sección nueva dentro de #blocks (la landing los mueve para ordenarlos, así
 * que React solo dibuja su contenido, con portales) y aplica el orden y los ocultos guardados.
 */
export function LandingSections({ data, lang }: { data: LandingData | null; lang: Lang }) {
  const [hosts, setHosts] = useState<Map<string, HTMLElement>>(new Map());
  // Los <section> se rehacen solo si cambia qué secciones hay, su modelo o su fondo: en el editor en
  // vivo cada letra cambia el contenido, y eso lo dibujan los portales sin mover nada.
  const shape = data ? data.sections.map((s) => `${s.key}:${s.type}:${s.content.background ?? "white"}`).join("|") : null;
  const blocksSig = data ? JSON.stringify(data.blocks) : null;

  useEffect(() => {
    const host = document.getElementById("blocks");
    if (!host || shape === null) return;
    const made = new Map<string, HTMLElement>();
    for (const part of shape ? shape.split("|") : []) {
      const [key, type, bg] = part.split(":");
      const el = document.createElement("section");
      el.dataset.block = key;
      el.dataset.name = type;
      el.id = key;
      el.className = `${BG[bg] ?? "sec"} ls ls-s-${type.replace("_", "-")}`;
      // Lo escribió el superadmin en los dos idiomas: el diccionario de la landing no lo toca.
      el.setAttribute("data-no-translate", "");
      const cta = host.querySelector(':scope > [data-block="cta"]');
      host.insertBefore(el, cta);
      made.set(key, el);
    }
    // Los portales se dibujan cuando los <section> ya están en su lugar.
    let alive = true;
    queueMicrotask(() => { if (alive) setHosts(made); });
    return () => {
      alive = false;
      made.forEach((el) => el.remove());
    };
  }, [shape]);

  useEffect(() => {
    const host = document.getElementById("blocks");
    if (!host || blocksSig === null) return;
    applyBlockOrder(host, JSON.parse(blocksSig) as LandingBlocks | null);
  }, [blocksSig, hosts]);

  if (!data) return null;
  return (
    <>
      {data.sections.map((s) => {
        const el = hosts.get(s.key);
        return el ? createPortal(<SectionBody s={s} lang={lang} />, el, s.key) : null;
      })}
    </>
  );
}
