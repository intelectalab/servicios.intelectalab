"use client";

import { useEffect, useReducer, useRef, useState, type PointerEvent as ReactPointerEvent } from "react";
import { createPortal } from "react-dom";
import type { FromLanding } from "./live";

/** Bloques ordenables: los hijos de #blocks (fijos y secciones nuevas). */
function blockEls(): HTMLElement[] {
  const host = document.getElementById("blocks");
  if (!host) return [];
  return Array.from(host.children).filter((el): el is HTMLElement => el instanceof HTMLElement && Boolean(el.dataset.block));
}

/** La caja de un texto editable: el <span data-t> no tiene caja propia (display: contents). */
function textBox(el: Element | null): HTMLElement | null {
  const t = el?.closest("[data-t]");
  return (t?.parentElement as HTMLElement | null) ?? null;
}

type Rect = { top: number; left: number; width: number; height: number };
const rectOf = (el: Element): Rect => {
  const r = el.getBoundingClientRect();
  return { top: r.top, left: r.left, width: r.width, height: r.height };
};

/**
 * Capa del editor en vivo sobre la landing: contorno de lo que está bajo el mouse, barra de la
 * sección (arrastrar, subir, bajar, ocultar) y clic para editar. Los enlaces y botones de la página
 * no hacen nada mientras se edita.
 */
export function LiveOverlay({ names, selected, post }: { names: Record<string, string>; selected: string | null; post: (m: FromLanding) => void }) {
  const [root, setRoot] = useState<HTMLElement | null>(null);
  const [hoverBlock, setHoverBlock] = useState<HTMLElement | null>(null);
  const [hoverText, setHoverText] = useState<HTMLElement | null>(null);
  const [drag, setDrag] = useState<{ key: string; before: string | null; y: number; left: number; width: number } | null>(null);
  const [, tick] = useReducer((n: number) => n + 1, 0);
  const postRef = useRef(post);
  useEffect(() => { postRef.current = post; }, [post]);
  const dragging = useRef(false);

  useEffect(() => {
    queueMicrotask(() => setRoot(document.querySelector<HTMLElement>(".intelecta-landing-container")));
  }, []);

  useEffect(() => {
    let raf = 0;
    const redraw = () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(tick); };
    const onMove = (e: MouseEvent) => {
      if (dragging.current) return;
      const t = e.target as Element | null;
      if (!t || t.closest(".live-ui")) return;
      setHoverBlock((t.closest("#blocks > [data-block]") as HTMLElement | null) ?? null);
      setHoverText(textBox(t));
    };
    const onLeave = () => { if (!dragging.current) { setHoverBlock(null); setHoverText(null); } };
    const onClick = (e: MouseEvent) => {
      const t = e.target as Element | null;
      if (!t || t.closest(".live-ui")) return;
      e.preventDefault();
      e.stopPropagation();
      const text = t.closest("[data-t]")?.getAttribute("data-t") ?? null;
      const block = t.closest("#blocks > [data-block]")?.getAttribute("data-block") ?? null;
      postRef.current({ type: "landing-live:select", block, text });
    };
    const stop = (e: Event) => {
      const t = e.target as Element | null;
      if (t?.closest?.(".live-ui")) return;
      e.preventDefault();
      e.stopPropagation();
    };
    window.addEventListener("mousemove", onMove, { passive: true });
    document.documentElement.addEventListener("mouseleave", onLeave);
    window.addEventListener("click", onClick, true);
    window.addEventListener("submit", stop, true);
    window.addEventListener("auxclick", stop, true);
    window.addEventListener("scroll", redraw, { passive: true });
    window.addEventListener("resize", redraw);
    // El contenido cambia con cada letra: el contorno sigue a la caja.
    const ro = new ResizeObserver(redraw);
    const blocks = document.getElementById("blocks");
    if (blocks) ro.observe(blocks);
    return () => {
      cancelAnimationFrame(raf);
      window.removeEventListener("mousemove", onMove);
      document.documentElement.removeEventListener("mouseleave", onLeave);
      window.removeEventListener("click", onClick, true);
      window.removeEventListener("submit", stop, true);
      window.removeEventListener("auxclick", stop, true);
      window.removeEventListener("scroll", redraw);
      window.removeEventListener("resize", redraw);
      ro.disconnect();
    };
  }, []);

  function startDrag(e: ReactPointerEvent<HTMLButtonElement>, key: string) {
    e.preventDefault();
    dragging.current = true;
    const place = (y: number) => {
      if (y < 70) window.scrollBy(0, -24);
      else if (y > window.innerHeight - 70) window.scrollBy(0, 24);
      const els = blockEls().filter((el) => !el.hidden && el.dataset.block !== key);
      if (!els.length) return;
      const next = els.find((el) => { const r = el.getBoundingClientRect(); return r.top + r.height / 2 > y; }) ?? null;
      const ref = (next ?? els[els.length - 1]).getBoundingClientRect();
      setDrag({ key, before: next?.dataset.block ?? null, y: next ? ref.top : ref.bottom, left: ref.left, width: ref.width });
    };
    place(e.clientY);
    const move = (ev: PointerEvent) => place(ev.clientY);
    const off = () => {
      window.removeEventListener("pointermove", move);
      window.removeEventListener("pointerup", up);
      window.removeEventListener("pointercancel", cancel);
      dragging.current = false;
    };
    const up = () => {
      off();
      setDrag((d) => {
        if (d) queueMicrotask(() => postRef.current({ type: "landing-live:move", key: d.key, before: d.before }));
        return null;
      });
    };
    const cancel = () => {
      off();
      setDrag(null);
    };
    // En la ventana: la barra se esconde mientras se arrastra.
    window.addEventListener("pointermove", move);
    window.addEventListener("pointerup", up);
    window.addEventListener("pointercancel", cancel);
  }

  if (!root) return null;
  const selectedEl = selected ? blockEls().find((el) => el.dataset.block === selected) ?? null : null;
  const barEl = (hoverBlock && hoverBlock.isConnected ? hoverBlock : null) ?? selectedEl;
  const barKey = barEl?.dataset.block ?? "";
  const els = blockEls().filter((el) => !el.hidden);
  const pos = els.findIndex((el) => el === barEl);
  const box = (el: HTMLElement | null, cls: string) => {
    if (!el || !el.isConnected || el.hidden) return null;
    const r = rectOf(el);
    if (r.height === 0) return null;
    return <div className={`live-outline ${cls}`} style={{ top: r.top, left: r.left, width: r.width, height: r.height }} />;
  };
  const barRect = barEl && barEl.isConnected && !barEl.hidden ? rectOf(barEl) : null;

  return createPortal(
    <div className="live-ui" data-no-translate="">
      {box(selectedEl, "sel")}
      {hoverBlock !== selectedEl && box(hoverBlock, "")}
      {box(hoverText, "text")}
      {barRect && !drag && (
        <div className="live-bar" style={{ top: Math.min(Math.max(barRect.top + 8, 8), barRect.top + barRect.height - 40), left: barRect.left + 8 }}>
          <button type="button" className="grip" title="Arrastrar para mover" aria-label={`Arrastrar «${names[barKey] ?? barKey}»`} onPointerDown={(e) => startDrag(e, barKey)}>
            <span className="ms">drag_indicator</span>
          </button>
          <button type="button" className="nm" onClick={() => post({ type: "landing-live:select", block: barKey, text: null })}>{names[barKey] ?? barKey}</button>
          <button type="button" title="Subir" aria-label="Subir" disabled={pos <= 0} onClick={() => post({ type: "landing-live:step", key: barKey, d: -1 })}><span className="ms">arrow_upward</span></button>
          <button type="button" title="Bajar" aria-label="Bajar" disabled={pos < 0 || pos >= els.length - 1} onClick={() => post({ type: "landing-live:step", key: barKey, d: 1 })}><span className="ms">arrow_downward</span></button>
          <button type="button" title="Ocultar" aria-label="Ocultar" onClick={() => { setHoverBlock(null); post({ type: "landing-live:hide", key: barKey }); }}><span className="ms">visibility_off</span></button>
        </div>
      )}
      {drag && <div className="live-line" style={{ top: drag.y - 2, left: drag.left, width: drag.width }}><span>{names[drag.key] ?? drag.key}</span></div>}
    </div>,
    root,
  );
}
