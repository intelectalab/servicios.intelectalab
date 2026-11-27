"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { Camera, Check, FileText, Kanban, MessageSquareWarning, X } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime } from "@/lib/crm";
import { MILESTONE_STATES, PHASE_TONES, PROJECT_STATES, hoursText } from "@/lib/operations";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, DataTable, Field, INPUT, LoadError, Modal, Notice, type Column } from "@/components/ui/proto";
import type { ProjectMilestone, ProjectPhase, ProjectReport } from "@/types/operations";
import { PortalBack, PortalTitle, usePortal } from "./PortalShell";
import { PortalExport } from "./PortalExport";

type PortalProject = {
  id: string;
  code: string;
  name: string;
  status: string;
  status_label: string;
  start_date: string | null;
  end_date: string | null;
  progress: number;
  hours: number;
  budget_hours: number;
  milestones: { total: number; done: number; awaiting: number };
};

type PortalProjectDetail = PortalProject & {
  manager: string | null;
  currency: string;
  phases: ProjectPhase[];
  milestones: ProjectMilestone[];
  deliverables: { id: string; name: string; status: string; status_label: string; due_date: string | null; delivered_at: string | null; document_id: string | null }[];
  reports: ProjectReport[];
};

const errorText = (err: unknown, fallback: string) =>
  err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : fallback;

function Progress({ value }: { value: number }) {
  return (
    <div className="h-2 overflow-hidden rounded-full bg-[var(--app-surface-muted)]">
      <div className="h-full rounded-full bg-[var(--p-accent,#1B8FC9)]" style={{ width: `${Math.min(value, 100)}%` }} />
    </div>
  );
}

/** Horas consumidas frente a las contratadas. */
function HoursUsage({ used, budget }: { used: number; budget: number }) {
  if (!budget) return <span>{hoursText(used)} trabajadas</span>;
  const pct = Math.round((used / budget) * 100);
  return (
    <span className={pct > 100 ? "text-[color:var(--p-danger-text)]" : undefined}>
      {hoursText(used)} de {hoursText(budget)} ({pct} %)
    </span>
  );
}

/** Portal → Mis proyectos: avance de los proyectos del cliente. */
export function PortalProjects() {
  const [projects, setProjects] = useState<PortalProject[] | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    apiFetch<{ data: PortalProject[] }>("/v1/portal/projects")
      .then((response) => { if (!cancelled) { setProjects(response.data); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudieron cargar tus proyectos."); });
    return () => { cancelled = true; };
  }, [reload]);

  return (
    <>
      <PortalTitle>Mis proyectos</PortalTitle>
      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !projects ? (
        <Card><div className="h-40 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>
      ) : !projects.length ? (
        <Card>
          <div className="flex flex-col items-center px-4 py-10 text-center">
            <Kanban size={28} className="app-muted mb-2" />
            <p className="app-muted">Aún no tienes proyectos en curso.</p>
          </div>
        </Card>
      ) : (
        <div className="grid gap-3.5 md:grid-cols-2 xl:grid-cols-3">
          {projects.map((project) => {
            const [, tone] = stateOf(PROJECT_STATES, project.status);
            return (
              <Link key={project.id} href={`/portal/projects/${project.id}`} className="app-surface block rounded-[14px] border border-[color:var(--app-border)] p-4 shadow-sm transition hover:border-[color:var(--p-accent,#1B8FC9)]">
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <strong className="block font-semibold leading-snug">{project.name}</strong>
                    <span className="app-muted text-xs">{project.code}</span>
                  </div>
                  <Badge tone={tone}>{project.status_label}</Badge>
                </div>
                <div className="mt-3"><Progress value={project.progress} /></div>
                <div className="app-muted mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px]">
                  <span><strong className="app-text font-semibold">{project.progress} %</strong> avance</span>
                  <span>{project.milestones.done}/{project.milestones.total} hitos</span>
                  <HoursUsage used={project.hours} budget={project.budget_hours} />
                </div>
                {project.milestones.awaiting > 0 && (
                  <p className="mt-2 text-[12.5px] font-medium text-[color:var(--p-brand-text)]">
                    {project.milestones.awaiting === 1 ? "1 hito espera tu aprobación" : `${project.milestones.awaiting} hitos esperan tu aprobación`}
                  </p>
                )}
              </Link>
            );
          })}
        </div>
      )}
    </>
  );
}

const MILESTONE_EXPORT: ExportColumn<ProjectMilestone>[] = [
  { label: "Hito", value: (m) => m.name, width: 36 },
  { label: "Vence", value: (m) => shortDate(m.due_date), width: 14, kind: "center" },
  { label: "Estado", value: (m) => m.status_label, width: 22 },
  { label: "Completado", value: (m) => shortDate(m.completed_on), width: 14, kind: "center" },
  { label: "Tu observación", value: (m) => m.decision_note ?? "", width: 40 },
];

/** Ficha del proyecto en el portal: hitos (aprobar u observar), horas, entregables e informes. */
export function PortalProjectDetail({ id }: { id: string }) {
  const { can, toast } = usePortal();
  const [project, setProject] = useState<PortalProjectDetail | null>(null);
  const [error, setError] = useState("");
  const [missing, setMissing] = useState(false);
  const [reload, setReload] = useState(0);
  const [deciding, setDeciding] = useState<{ milestone: ProjectMilestone; decision: "APPROVED" | "REJECTED" } | null>(null);
  const [note, setNote] = useState("");
  const [noteError, setNoteError] = useState("");
  const [evidencePhoto, setEvidencePhoto] = useState<string | null>(null);
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const [busy, setBusy] = useState(false);
  const canDecide = can("milestones");

  function handlePhotoChange(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    if (!file) return;
    if (file.size > 8 * 1024 * 1024) {
      toast("La imagen no debe superar los 8 MB.", "warning");
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      const img = new window.Image();
      img.onload = () => {
        const canvas = document.createElement("canvas");
        const maxDim = 1000;
        let w = img.width;
        let h = img.height;
        if (w > maxDim || h > maxDim) {
          if (w > h) {
            h = Math.round((h * maxDim) / w);
            w = maxDim;
          } else {
            w = Math.round((w * maxDim) / h);
            h = maxDim;
          }
        }
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext("2d");
        ctx?.drawImage(img, 0, 0, w, h);
        const dataUrl = canvas.toDataURL("image/jpeg", 0.82);
        setEvidencePhoto(dataUrl);
      };
      img.src = reader.result as string;
    };
    reader.readAsDataURL(file);
  }

  useEffect(() => {
    let cancelled = false;
    apiFetch<PortalProjectDetail>(`/v1/portal/projects/${id}`)
      .then((next) => { if (!cancelled) { setProject(next); setError(""); } })
      .catch((err) => {
        if (cancelled) return;
        if (err instanceof ApiError && err.status === 404) setMissing(true);
        else setError("No se pudo cargar el proyecto.");
      });
    return () => { cancelled = true; };
  }, [id, reload]);

  async function decide() {
    if (!deciding) return;
    if (deciding.decision === "REJECTED" && !note.trim() && !evidencePhoto) {
      setNoteError("Cuéntanos qué hay que corregir.");
      return;
    }
    setBusy(true);
    try {
      setProject(await apiFetch<PortalProjectDetail>(`/v1/portal/milestones/${deciding.milestone.id}/decision`, {
        method: "POST", body: JSON.stringify({
          decision: deciding.decision,
          note: note.trim() || null,
          evidence_image: evidencePhoto,
        }),
      }));
      toast(deciding.decision === "APPROVED" ? "Hito aprobado" : "Observación enviada");
      setDeciding(null);
      setNote("");
      setEvidencePhoto(null);
    } catch (err) {
      toast(errorText(err, "No se pudo registrar tu decisión."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function download(documentId: string) {
    try {
      const { url } = await apiFetch<{ url: string }>(`/v1/portal/projects/${id}/documents/${documentId}/url`, { method: "POST" });
      window.location.assign(url);
    } catch (err) {
      toast(errorText(err, "No se pudo descargar el documento."), "danger");
    }
  }

  if (missing) {
    return (
      <>
        <PortalBack href="/portal/projects">Mis proyectos</PortalBack>
        <Card><p className="app-muted px-1 py-6 text-center">Este proyecto no existe o no es de tu empresa.</p></Card>
      </>
    );
  }
  if (error) return <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>;
  if (!project) return <Card><div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>;

  const [, tone] = stateOf(PROJECT_STATES, project.status);
  const awaiting = project.milestones.filter((m) => m.status === "AWAITING_CLIENT");
  const phaseName = (phaseId?: string) => project.phases.find((p) => p.id === phaseId)?.name ?? "—";

  const milestoneCols: Column<ProjectMilestone>[] = [
    {
      label: "Hito",
      render: (m) => (
        <div className="min-w-[180px]">
          <strong className="font-semibold">{m.name}</strong>
          {m.description && <small className="app-muted block text-xs">{m.description}</small>}
          {m.decision_note && <small className="block text-xs text-[color:var(--p-warning-text)]">Tu observación: {m.decision_note}</small>}
        </div>
      ),
    },
    { label: "Fase", render: (m) => phaseName(m.phase_id) },
    { label: "Vence", render: (m) => <span className="whitespace-nowrap">{shortDate(m.due_date)}</span> },
    {
      label: "Estado",
      render: (m) => {
        const [label, t] = stateOf(MILESTONE_STATES, m.status);
        return (
          <>
            <Badge tone={t}>{m.status === "AWAITING_CLIENT" ? "Espera tu aprobación" : label}</Badge>
            {m.decided_at && m.status === "COMPLETED" && m.decided_by && <small className="app-muted block text-xs">Aprobó {m.decided_by} · {dateTime(m.decided_at)}</small>}
          </>
        );
      },
    },
    {
      label: "",
      render: (m) => m.status === "AWAITING_CLIENT" ? (
        <div className="flex flex-wrap gap-1.5">
          <Btn size="sm" disabled={!canDecide || busy} title={canDecide ? undefined : "Lo aprueba el administrador del portal de tu empresa"} onClick={() => { setNote(""); setNoteError(""); setDeciding({ milestone: m, decision: "APPROVED" }); }}>
            <Check size={13} />
            <span>Aprobar</span>
          </Btn>
          <Btn size="sm" variant="secondary" disabled={!canDecide || busy} title={canDecide ? undefined : "Lo aprueba el administrador del portal de tu empresa"} onClick={() => { setNote(""); setNoteError(""); setDeciding({ milestone: m, decision: "REJECTED" }); }}>
            <MessageSquareWarning size={13} />
            <span>Observar</span>
          </Btn>
        </div>
      ) : null,
    },
  ];

  return (
    <>
      <PortalBack href="/portal/projects">Mis proyectos</PortalBack>
      <PortalTitle>
        <span>{project.name}</span>
        <Badge tone={tone}>{project.status_label}</Badge>
      </PortalTitle>
      <p className="app-muted -mt-2 mb-4 text-[13px]">
        {[project.code, project.manager ? `Responsable: ${project.manager}` : null, project.start_date || project.end_date ? `${shortDate(project.start_date)} – ${shortDate(project.end_date)}` : null].filter(Boolean).join(" · ")}
      </p>

      {awaiting.length > 0 && (
        <Notice>{awaiting.length === 1 ? "Un hito espera tu aprobación." : `${awaiting.length} hitos esperan tu aprobación.`}{canDecide ? "" : " Lo aprueba el administrador del portal de tu empresa."}</Notice>
      )}

      <div className="mb-4 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
        {[
          ["Avance", `${project.progress} %`],
          ["Hitos", `${project.milestones.filter((m) => m.status === "COMPLETED").length}/${project.milestones.filter((m) => m.status !== "CANCELLED").length}`],
          ["Horas trabajadas", hoursText(project.hours)],
          ["Horas contratadas", project.budget_hours ? hoursText(project.budget_hours) : "—"],
        ].map(([label, value]) => (
          <div key={label} className="app-surface rounded-[12px] border border-[color:var(--app-border)] px-3.5 py-2.5">
            <span className="app-muted block text-[10.5px] font-semibold uppercase tracking-[.04em]">{label}</span>
            <span className="text-[18px] font-semibold tabular-nums">{value}</span>
          </div>
        ))}
      </div>

      {project.phases.length > 0 && (
        <Card title="Fases">
          <ol className="grid gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
            {project.phases.map((phase) => (
              <li key={phase.id} className="rounded-xl border border-[color:var(--app-border)] p-3">
                <div className="flex items-start justify-between gap-2">
                  <strong className="font-semibold">{phase.name}</strong>
                  <Badge tone={PHASE_TONES[phase.status]}>{phase.status_label}</Badge>
                </div>
                <div className="app-muted mt-1 text-xs">{phase.completed}/{phase.milestones} hitos{phase.ends_on ? ` · hasta ${shortDate(phase.ends_on)}` : ""}</div>
                <div className="mt-2"><Progress value={phase.milestones ? Math.round((phase.completed / phase.milestones) * 100) : 0} /></div>
              </li>
            ))}
          </ol>
        </Card>
      )}

      <Card title="Hitos" flush>
        <div className="pt-1">
          <DataTable dense cols={milestoneCols} rows={project.milestones.filter((m) => m.status !== "CANCELLED")} rowKey={(m) => m.id} empty="Aún no hay hitos." />
        </div>
        <PortalExport file={`hitos-${project.code}`} title={`Hitos · ${project.name}`} columns={MILESTONE_EXPORT} rows={project.milestones.filter((m) => m.status !== "CANCELLED")} />
      </Card>

      <div className="grid gap-x-4 lg:grid-cols-2">
        <Card title="Entregables" flush>
          {project.deliverables.length ? (
            <ul className="divide-y divide-[color:var(--app-border)] px-5 pb-3">
              {project.deliverables.map((d) => (
                <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5">
                  <div className="min-w-0">
                    <strong className="font-medium">{d.name}</strong>
                    <small className="app-muted block text-xs">{d.status_label}{d.delivered_at ? ` el ${shortDate(d.delivered_at)}` : ""}</small>
                  </div>
                  {d.document_id && (
                    <Btn size="sm" variant="ghost" onClick={() => download(d.document_id as string)}>
                      <FileText size={13} />
                      <span>Descargar</span>
                    </Btn>
                  )}
                </li>
              ))}
            </ul>
          ) : <p className="app-muted px-5 pb-5">Aún no hay entregables aprobados.</p>}
        </Card>

        <Card title="Informes de avance" flush>
          {project.reports.length ? (
            <ul className="divide-y divide-[color:var(--app-border)] px-5 pb-3">
              {project.reports.map((r) => (
                <li key={r.id} className="py-2.5">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="min-w-0">
                      <strong className="font-medium">{r.code} · {shortDate(r.period_start)} al {shortDate(r.period_end)}</strong>
                      <small className="app-muted block text-xs">Enviado el {dateTime(r.sent_at ?? "")}</small>
                    </div>
                    {r.document_id && (
                      <Btn size="sm" variant="ghost" onClick={() => download(r.document_id as string)}>
                        <FileText size={13} />
                        <span>PDF</span>
                      </Btn>
                    )}
                  </div>
                  <p className="mt-1 line-clamp-3 whitespace-pre-line text-[12.5px]">{r.summary}</p>
                </li>
              ))}
            </ul>
          ) : <p className="app-muted px-5 pb-5">Aún no hay informes.</p>}
        </Card>
      </div>

      {deciding && (
        <Modal
          title={deciding.decision === "APPROVED" ? "Aprobar hito" : "Observar hito"}
          size="sm"
          onClose={() => { setDeciding(null); setEvidencePhoto(null); }}
          footer={
            <>
              <Btn variant="ghost" onClick={() => { setDeciding(null); setEvidencePhoto(null); }}>Cancelar</Btn>
              <Btn onClick={decide} disabled={busy || (deciding.decision === "REJECTED" && !note.trim() && !evidencePhoto)} variant={deciding.decision === "APPROVED" ? "primary" : "secondary"}>
                {deciding.decision === "APPROVED" ? "Aprobar" : "Enviar observación"}
              </Btn>
            </>
          }
        >
          <p className="mb-3 text-[13px]"><strong className="font-semibold">{deciding.milestone.name}</strong></p>
          {deciding.decision === "APPROVED" && deciding.milestone.billing_amount ? (
            <p className="app-muted mb-3 text-[12.5px]">Al aprobarlo, el hito queda para facturar: {money(deciding.milestone.billing_amount, project.currency)} + IGV.</p>
          ) : null}
          <Field label={deciding.decision === "APPROVED" ? "Comentario" : "Qué hay que corregir"} required={deciding.decision === "REJECTED"} error={noteError}>
            <textarea className={`${INPUT} min-h-[90px]`} value={note} onChange={(e) => { setNote(e.target.value); setNoteError(""); }} maxLength={2000} autoFocus />
          </Field>
          <input
            ref={fileInputRef}
            type="file"
            accept="image/*"
            capture="environment"
            className="hidden"
            onChange={handlePhotoChange}
          />
          <div className="mt-3">
            <span className="mb-1.5 block text-[12px] font-medium text-[color:var(--app-muted)]">
              Foto o evidencia móvil {deciding.decision === "APPROVED" ? "(opcional)" : "(recomendado si hay falla visible)"}
            </span>
            {evidencePhoto ? (
              <div className="relative inline-block overflow-hidden rounded-lg border border-[color:var(--app-border)]">
                {/* eslint-disable-next-line @next/next/no-img-element */}
                <img src={evidencePhoto} alt="Evidencia" className="h-28 w-28 object-cover" />
                <button
                  type="button"
                  onClick={() => {
                    setEvidencePhoto(null);
                    if (fileInputRef.current) fileInputRef.current.value = "";
                  }}
                  className="absolute right-1 top-1 rounded-full bg-black/70 p-1 text-white hover:bg-black"
                  aria-label="Quitar foto"
                >
                  <X size={14} />
                </button>
              </div>
            ) : (
              <button
                type="button"
                onClick={() => fileInputRef.current?.click()}
                className="inline-flex items-center gap-2 rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] px-3 py-2 text-[12.5px] font-medium text-[color:var(--app-fg)] hover:bg-[var(--app-surface)]"
              >
                <Camera size={16} className="text-[color:var(--p-brand)]" />
                <span>Tomar foto / adjuntar evidencia</span>
              </button>
            )}
          </div>
        </Modal>
      )}
    </>
  );
}
