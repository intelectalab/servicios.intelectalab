import { hours, pctText, usageTone } from "@/lib/hour-banks";

const FILL = {
  brand: "bg-[var(--p-brand)]",
  warning: "bg-[var(--p-warning-text)]",
  danger: "bg-[var(--p-danger-text)]",
} as const;

const TEXT = {
  brand: "",
  warning: "text-[color:var(--p-warning-text)]",
  danger: "text-[color:var(--p-danger-text)]",
} as const;

/** Barra compacta del listado: usadas sobre disponibles, con la marca del umbral. */
export function UsageBar({ used, available, pct, alertPct }: { used: number; available: number; pct: number; alertPct: number }) {
  const tone = usageTone(pct, alertPct);
  const width = Math.max(0, Math.min(100, pct));
  return (
    <div className="grid min-w-[120px] max-w-[180px] gap-1">
      <div
        className="relative h-2 rounded-full bg-[var(--app-surface-muted)]"
        role="progressbar" aria-valuenow={Math.round(pct)} aria-valuemin={0} aria-valuemax={100} aria-label="Consumo del periodo"
      >
        <div className={`h-full rounded-full ${FILL[tone]}`} style={{ width: `${width}%` }} />
        <span
          aria-hidden="true"
          title={`Umbral ${pctText(alertPct)}`}
          className="absolute -top-0.5 h-3 w-0.5 rounded bg-[var(--app-text)] opacity-60"
          style={{ left: `calc(${Math.min(100, alertPct)}% - 1px)` }}
        />
      </div>
      <small className={`text-xs tabular-nums ${TEXT[tone] || "app-muted"}`}>
        {hours(used)} de {hours(available)} h · {pctText(pct)}
      </small>
    </div>
  );
}

/**
 * Barra grande de la ficha y del portal: el total disponible (incluidas + arrastradas), la marca
 * del umbral y, si se pasó, el exceso en rojo más allá del disponible.
 */
export function PeriodBar({
  used, included, rolledIn, alertPct,
}: { used: number; included: number; rolledIn: number; alertPct: number }) {
  const available = included + rolledIn;
  const pct = available > 0 ? (used / available) * 100 : used > 0 ? 101 : 0;
  const tone = usageTone(pct, alertPct);
  const scale = Math.max(available, used, 0.0001);
  const within = Math.min(used, available);
  const over = Math.max(0, used - available);
  const pos = (value: number) => `${(value / scale) * 100}%`;

  return (
    <div className="grid gap-1.5">
      <div
        className="relative h-4 overflow-visible rounded-full bg-[var(--app-surface-muted)]"
        role="progressbar" aria-valuenow={Math.round(pct)} aria-valuemin={0} aria-valuemax={100} aria-label="Consumo del periodo"
      >
        <div className="absolute inset-y-0 left-0 flex overflow-hidden rounded-full" style={{ width: pos(within + over) }}>
          <div className={`h-full ${FILL[tone === "danger" ? "warning" : tone]}`} style={{ width: `${(within / Math.max(within + over, 0.0001)) * 100}%` }} />
          {over > 0 && <div className={`h-full ${FILL.danger}`} style={{ flex: 1 }} />}
        </div>
        {rolledIn > 0 && (
          <span aria-hidden="true" title="Fin de las horas incluidas" className="absolute inset-y-0 w-px bg-[var(--app-border)]" style={{ left: pos(included) }} />
        )}
        {available > 0 && (
          <span
            aria-hidden="true"
            title={`Umbral ${pctText(alertPct)}`}
            className="absolute -bottom-1 -top-1 w-0.5 rounded bg-[var(--app-text)] opacity-70"
            style={{ left: `calc(${pos((available * Math.min(100, alertPct)) / 100)} - 1px)` }}
          />
        )}
      </div>
      <div className="app-muted flex flex-wrap justify-between gap-x-3 gap-y-0.5 text-xs tabular-nums">
        <span className={TEXT[tone]}>
          <strong className="font-semibold">{hours(used)}</strong> de {hours(available)} h · {pctText(available > 0 ? pct : 0)}
        </span>
        <span>Umbral {pctText(alertPct)}</span>
      </div>
    </div>
  );
}
