"use client";

import { useEffect, useRef, useState } from "react";
import { apiFetch } from "@/lib/api";

interface LandingCase { id: string; author_name: string; author_detail: string; quote: string; metrics: { value: string; label: string }[]; initials: string }

/**
 * Casos de clientes del bloque «Casos» (los escribe el superadmin en Consola → Casos). Sin casos
 * publicados, el bloque y los enlaces a #casos no se muestran; en el modo edición queda un aviso.
 */
export function LandingCases() {
  const [cases, setCases] = useState<LandingCase[] | null>(null);
  const [editing, setEditing] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      const inEditor = window.location.search.includes("edit=1");
      let list: LandingCase[] = [];
      try {
        list = (await apiFetch<{ data: LandingCase[] }>("/v1/public/landing-cases")).data;
      } catch {
        list = [];
      }
      if (cancelled) return;
      setEditing(inEditor);
      setCases(list);
      const empty = list.length === 0 && !inEditor;
      ref.current?.closest("section")?.classList.toggle("no-cases", empty);
      document.querySelectorAll('a[href="#casos"]').forEach((a) => {
        const item = (a.closest("li") ?? a) as HTMLElement;
        item.style.display = empty ? "none" : "";
      });
    }
    void load();
    return () => { cancelled = true; };
  }, []);

  if (cases === null) return <div ref={ref} className="testis" aria-busy="true" />;
  if (cases.length === 0) {
    return (
      <div ref={ref}>
        {editing && <p className="sample"><span className="ms" style={{ fontSize: "16px" }}>info</span>Sin casos publicados: el bloque no se muestra a los visitantes. Agrégalos en Consola → Casos.</p>}
      </div>
    );
  }
  return (
    <div ref={ref} className={`testis n${cases.length}`}>
      {cases.map((c, i) => (
        <article key={c.id} className={`testi${i === 0 ? " big" : ""}`}>
          {c.metrics.length > 0 && (
            <div className="testi-metric">{c.metrics.map((m) => <div key={m.label}><b>{m.value}</b><small>{m.label}</small></div>)}</div>
          )}
          <blockquote>“{c.quote}”</blockquote>
          <div className="testi-a"><span className="avatar">{c.initials}</span><div><b>{c.author_name}</b><small>{c.author_detail}</small></div></div>
        </article>
      ))}
    </div>
  );
}
