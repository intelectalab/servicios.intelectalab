/**
 * Idioma de la landing (ES / EN). El castellano es el texto de la página; el inglés sale de un
 * diccionario «texto en castellano → texto en inglés» (landing-en.ts). Se aplica sobre los textos y
 * los atributos visibles (placeholder, aria-label, title, alt) y se guarda el original de cada uno
 * para volver al castellano. Lo que React o el chat agregan o cambian después se traduce al vuelo.
 */
import { EN } from "./landing-en";

export type LandingLang = "es" | "en";

const STORAGE_KEY = "ie-lang";
const ATTRS = ["placeholder", "aria-label", "title", "alt"] as const;
const SKIP = new Set(["SCRIPT", "STYLE", "NOSCRIPT", "TEXTAREA"]);

const originals = new WeakMap<Text, string>();
const written = new WeakMap<Text, string>();
const attrOriginals = new WeakMap<Element, Record<string, string>>();
let current: LandingLang = "es";
let observer: MutationObserver | null = null;
let originalTitle: string | null = null;

const key = (value: string) => value.replace(/\s+/g, " ").trim();

function skipped(el: Element | null): boolean {
  // Íconos (Material Symbols usa el nombre del ícono como texto) y la capa de desarrollo de Next.
  return !el || SKIP.has(el.tagName) || Boolean(el.closest(".ms, nextjs-portal, [data-no-translate]"));
}

function translateText(node: Text) {
  if (skipped(node.parentElement)) return;
  const now = node.nodeValue ?? "";
  // Si el texto cambió por fuera (React, el chat), ese es el nuevo original.
  if (!originals.has(node) || (written.has(node) && written.get(node) !== now)) originals.set(node, now);
  const original = originals.get(node) ?? now;
  let next = original;
  if (current === "en") {
    const k = key(original);
    const tr = k ? EN[k] : undefined;
    if (tr !== undefined) next = (original.match(/^\s*/)?.[0] ?? "") + tr + (original.match(/\s*$/)?.[0] ?? "");
  }
  written.set(node, next);
  if (now !== next) node.nodeValue = next;
}

function translateAttrs(el: Element) {
  if (SKIP.has(el.tagName) || el.closest("nextjs-portal, [data-no-translate]")) return;
  let saved = attrOriginals.get(el);
  for (const name of ATTRS) {
    const value = el.getAttribute(name);
    if (value === null) continue;
    if (!saved) {
      saved = {};
      attrOriginals.set(el, saved);
    }
    const lastWritten = saved[`w:${name}`];
    if (saved[name] === undefined || (lastWritten !== undefined && lastWritten !== value)) saved[name] = value;
    const original = saved[name];
    const next = current === "en" ? EN[key(original)] ?? original : original;
    saved[`w:${name}`] = next;
    if (value !== next) el.setAttribute(name, next);
  }
}

function walk(root: Node) {
  if (root.nodeType === Node.TEXT_NODE) {
    translateText(root as Text);
    return;
  }
  if (!(root instanceof Element) && root !== document.body) return;
  const tree = document.createTreeWalker(root, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
  let node: Node | null = root;
  while (node) {
    if (node.nodeType === Node.TEXT_NODE) translateText(node as Text);
    else if (node instanceof Element) translateAttrs(node);
    node = tree.nextNode();
  }
}

export function savedLandingLang(): LandingLang {
  try {
    return window.localStorage.getItem(STORAGE_KEY) === "en" ? "en" : "es";
  } catch {
    return "es";
  }
}

/** persist=false: el editor en vivo cambia el idioma de la vista sin tocar la preferencia guardada. */
export function applyLandingLang(lang: LandingLang, persist = true) {
  current = lang;
  try {
    if (persist) window.localStorage.setItem(STORAGE_KEY, lang);
  } catch {
    // sin almacenamiento: el idioma vale para esta visita
  }
  document.documentElement.lang = lang === "en" ? "en" : "es";
  if (originalTitle === null) originalTitle = document.title;
  document.title = lang === "en" ? EN[key(originalTitle)] ?? originalTitle : originalTitle;
  walk(document.body);

  if (!observer) {
    observer = new MutationObserver((mutations) => {
      if (current !== "en") return;
      for (const m of mutations) {
        if (m.type === "characterData") translateText(m.target as Text);
        else if (m.type === "attributes" && m.target instanceof Element) translateAttrs(m.target);
        else m.addedNodes.forEach((n) => walk(n));
      }
    });
    observer.observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: [...ATTRS] });
  }
}
