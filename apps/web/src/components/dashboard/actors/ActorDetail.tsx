"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, FileText, Lock, Pencil, Plus, Settings, Trash2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { useAccess } from "@/lib/access-context";
import { QUOTATION_STATES, historyLabel, money, shortDate, stateOf, takeFlash } from "@/lib/commercial";
import { CONTRACT_STATES } from "@/lib/contracts";
import { LEAD_STATES, OPPORTUNITY_STATES } from "@/lib/crm";
import { WORK_ORDER_STATES } from "@/lib/operations";
import { TICKET_STATES } from "@/lib/support";
import { downloadStatementPdf } from "@/lib/statement-pdf";
import type { PortalStatement } from "@/lib/portal";
import { ACTOR_ENTITY, ACTOR_STATES, ROLE_LABELS, ROLE_TONES, kindLabel, phoneText, rolesText } from "@/lib/actors";
import {
  Badge, Btn, Card, Chip, DataTable, Kv, LinkBtn, LoadError, Modal, Notice, PageHead, Screen, StateTrack, Tabs, Timeline, useDenied, useToasts,
  type Column,
} from "@/components/ui/proto";
import { SortableBoard } from "@/components/ui/sortable-cards";
import { PriorityTag } from "@/components/dashboard/support/SupportParts";
import { ActorForm } from "./ActorForm";
import { ContactForm } from "./ActorModals";
import { DocumentDetailModal, DocumentStatusBadge } from "@/components/dashboard/documents/DocumentModals";
import type { ActorContact, ActorDetail as Actor, CreditStatus } from "@/types/actor";
import type { CustomFieldDefinition } from "@/types/custom-field";
import type { TicketPriority } from "@/types/support";

type Row<K extends keyof Actor> = Actor[K] extends (infer T)[] ? T : never;

const CONTACT_TYPES: Record<string, string> = { EMAIL: "Correo", PHONE: "Teléfono", WHATSAPP: "WhatsApp", ADDRESS: "Dirección", OTHER: "Otro" };

const raw = (status: string) => <Badge tone="neutral">{status}</Badge>;

/** Crédito usado y disponible del cliente, con su barra; en rojo si la deuda ya pasa el límite. */
function CreditUse({ credit }: { credit: CreditStatus }) {
  const used = credit.limit > 0 ? Math.min(100, (credit.debt / credit.limit) * 100) : credit.debt > 0 ? 100 : 0;
  return (
    <div className="mt-3 grid gap-1.5 text-[12.5px]">
      <div className="flex flex-wrap justify-between gap-2">
        <span>Crédito usado <strong className="font-semibold tabular-nums">{money(credit.debt, credit.currency)}</strong></span>
        <span className={credit.available < 0 ? "font-semibold text-[color:var(--p-danger-text)]" : "app-muted"}>
          {credit.available < 0 ? `Excedido por ${money(-credit.available, credit.currency)}` : `Disponible ${money(credit.available, credit.currency)}`}
        </span>
      </div>
      <div
        className="h-2 overflow-hidden rounded-full bg-[var(--app-surface-muted)]"
        role="meter" aria-label="Crédito usado" aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(used)}
      >
        <div
          className={`h-full rounded-full ${credit.available < 0 ? "bg-[color:var(--p-danger-text)]" : "bg-[var(--p-accent)]"}`}
          style={{ width: `${used}%` }}
        />
      </div>
      {credit.rate_missing && <small className="app-muted">No incluye la deuda en otra moneda: no hay tipo de cambio registrado.</small>}
    </div>
  );
}

const QUOTATION_COLUMNS: Column<Row<"quotations">>[] = [
  { label: "Número", render: (row) => <strong className="font-semibold">{row.quotation_number}</strong> },
  { label: "Fecha", render: (row) => shortDate(row.created_at) },
  { label: "Total", num: true, render: (row) => money(row.total, row.currency) },
  { label: "Estado", render: (row) => <Badge tone={stateOf(QUOTATION_STATES, row.status)[1]}>{stateOf(QUOTATION_STATES, row.status)[0]}</Badge> },
];

const CONTRACT_COLUMNS: Column<Row<"contracts">>[] = [
  { label: "Número", render: (row) => <strong className="font-semibold">{row.contract_number}</strong> },
  { label: "Vigencia", render: (row) => <span className="whitespace-nowrap">{shortDate(row.start_date)} → {shortDate(row.end_date)}</span> },
  { label: "Valor", num: true, render: (row) => money(row.total_value, row.currency) },
  { label: "Estado", render: (row) => <Badge tone={stateOf(CONTRACT_STATES, row.status)[1]}>{stateOf(CONTRACT_STATES, row.status)[0]}</Badge> },
];

const WORK_ORDER_COLUMNS: Column<Row<"work_orders">>[] = [
  { label: "Orden", render: (row) => <><strong className="font-semibold">{row.code}</strong><small className="app-muted block text-xs">{row.description}</small></> },
  { label: "Programada", render: (row) => shortDate(row.scheduled_start) },
  { label: "Técnico", render: (row) => row.technician ?? "—" },
  { label: "Estado", render: (row) => <Badge tone={stateOf(WORK_ORDER_STATES, row.status)[1]}>{stateOf(WORK_ORDER_STATES, row.status)[0]}</Badge> },
];

const INVOICE_COLUMNS: Column<Row<"invoices">>[] = [
  { label: "Número", render: (row) => <strong className="font-semibold">{row.invoice_number || "Borrador"}</strong> },
  { label: "Emisión", render: (row) => shortDate(row.issue_date) },
  { label: "Total", num: true, render: (row) => money(row.total, row.currency) },
  { label: "Estado", render: (row) => raw(row.status) },
];

const TICKET_COLUMNS: Column<Row<"tickets">>[] = [
  {
    label: "Ticket",
    render: (row) => (
      <>
        <Link href={`/tickets/${row.id}`} className="font-semibold hover:text-[color:var(--p-brand-text)] hover:underline">{row.ticket_number}</Link>
        <small className="app-muted block text-xs">{row.subject}</small>
      </>
    ),
  },
  { label: "Prioridad", render: (row) => <PriorityTag priority={row.priority as TicketPriority | null} /> },
  { label: "Estado", render: (row) => { const [label, tone] = stateOf(TICKET_STATES, row.status); return <Badge tone={tone}>{label}</Badge>; } },
];

const DOCUMENT_COLUMNS: Column<Row<"documents">>[] = [
  { label: "Documento", render: (row) => <strong className="font-semibold">{row.title}</strong> },
  { label: "Categoría", render: (row) => row.category },
  { label: "Versión", render: (row) => `v${row.version}` },
  { label: "Estado", render: (row) => <DocumentStatusBadge status={row.status} /> },
];

const LEAD_COLUMNS: Column<Row<"leads">>[] = [
  { label: "Lead", render: (row) => <strong className="font-semibold">{row.lead_number}</strong> },
  { label: "Prospecto", render: (row) => row.organization_name || row.person_name || "—" },
  { label: "Estado", render: (row) => <Badge tone={stateOf(LEAD_STATES, row.status)[1]}>{stateOf(LEAD_STATES, row.status)[0]}</Badge> },
];

const OPPORTUNITY_COLUMNS: Column<Row<"opportunities">>[] = [
  { label: "Oportunidad", render: (row) => <strong className="font-semibold">{row.opportunity_number}</strong> },
  { label: "Nombre", render: (row) => row.name },
  { label: "Estado", render: (row) => <Badge tone={stateOf(OPPORTUNITY_STATES, row.status)[1]}>{stateOf(OPPORTUNITY_STATES, row.status)[0]}</Badge> },
];

const dateTime = (value: string) => new Date(value).toLocaleString("es-PE", { dateStyle: "medium", timeStyle: "short" });

function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message;
  return fallback;
}

/** Tabla de una pestaña de la vista 360, dentro de su tarjeta. */
function Listing<T extends { id: string }>({
  title, cols, rows, onRowClick, permission,
}: {
  title: string;
  cols: Column<T>[];
  rows: T[];
  onRowClick?: (row: T) => void;
  /** Permiso de ver de ese módulo: sin él la API no envía las filas y aquí se avisa, sin esconder la sección. */
  permission?: string;
}) {
  const denied = useDenied(permission);
  return (
    <Card title={title} flush>
      {denied ? (
        <p className="app-muted flex items-center gap-2 px-5 pb-5 pt-3 text-[13px]">
          <Lock size={14} className="shrink-0" aria-hidden="true" />
          <span>{denied}</span>
        </p>
      ) : (
        <div className="pt-3 sm:px-1.5 sm:pb-2.5">
          <DataTable cols={cols} rows={rows} rowKey={(row) => row.id} onRowClick={onRowClick} dense />
        </div>
      )}
    </Card>
  );
}

export default function ActorDetail() {
  const { id } = useParams<{ id: string }>();
  const router = useRouter();
  const { toast, toasts } = useToasts();
  // "Ver en Personal" es navegación: solo se ofrece a quien puede ver el personal.
  const access = useAccess();
  const canSeeStaff = !access.loading && access.can("employees.view");

  const [actor, setActor] = useState<Actor | null>(null);
  // Columnas personalizadas de la tabla y lo que este registro tiene en cada una.
  const [customFields, setCustomFields] = useState<CustomFieldDefinition[]>([]);
  const [customValues, setCustomValues] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [tab, setTab] = useState("resumen");
  const [openDocument, setOpenDocument] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  // Contacto que se agrega ("new"), se edita o se va a quitar; y edición de las condiciones de cliente.
  const [contactForm, setContactForm] = useState<ActorContact | "new" | null>(null);
  const [contactToDelete, setContactToDelete] = useState<ActorContact | null>(null);
  const [addingPerson, setAddingPerson] = useState(false);

  useEffect(() => {
    const flash = takeFlash();
    if (flash) toast(flash);
  }, [toast]);

  useEffect(() => {
    let cancelled = false;
    Promise.all([
      apiFetch<Actor>(`/v1/parties/${id}`),
      apiFetch<CustomFieldDefinition[]>(`/v1/custom-fields/definitions?entity_type=${ACTOR_ENTITY}`).catch(() => []),
      apiFetch<{ field_id: string; value: string | null }[]>(`/v1/custom-fields/values?entity_type=${ACTOR_ENTITY}&entity_id=${id}`).catch(() => []),
    ])
      .then(([data, fields, values]) => {
        if (cancelled) return;
        setActor(data);
        setCustomFields(fields);
        setCustomValues(Object.fromEntries(values.map((item) => [item.field_id, item.value ?? ""])));
        setError("");
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "Registro no encontrado" : "No se pudo cargar el registro.");
      });
    return () => { cancelled = true; };
  }, [id, reload]);

  async function setStatus(to: "ACTIVE" | "INACTIVE", label: string) {
    setBusy(true);
    try {
      setActor(await apiFetch<Actor>(`/v1/parties/${id}/${to === "ACTIVE" ? "activate" : "deactivate"}`, { method: "POST" }));
      toast(`${label}: listo`);
    } catch (err) {
      toast(firstError(err, "No se pudo completar la acción."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function deleteContact() {
    if (!contactToDelete) return;
    setBusy(true);
    try {
      await apiFetch(`/v1/contacts/${contactToDelete.id}`, { method: "DELETE" });
      setContactToDelete(null);
      toast("Dato de contacto eliminado");
      setReload((n) => n + 1);
    } catch (err) {
      toast(firstError(err, "No se pudo eliminar el contacto."), "danger");
    } finally {
      setBusy(false);
    }
  }

  const back = (
    <Link href="/actors" className="mb-3 inline-flex items-center gap-1.5 text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">
      <ArrowLeft size={15} /> Clientes y contactos
    </Link>
  );

  if (error) {
    return (
      <Screen>
        {back}
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
        {toasts}
      </Screen>
    );
  }

  if (!actor) {
    return (
      <Screen>
        {back}
        <Card><div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" /></Card>
        {toasts}
      </Screen>
    );
  }

  const isOrg = actor.kind === "ORGANIZATION";
  const isCustomer = actor.roles.includes("CUSTOMER");

  /** Estado de cuenta del cliente: el mismo PDF que ve en su portal, con las cuentas que la persona alcanza. */
  async function statementPdf(customerId: string) {
    try {
      await downloadStatementPdf(await apiFetch<PortalStatement>(`/v1/receivables/statement?customer_id=${customerId}`));
    } catch {
      toast("No se pudo generar el estado de cuenta.", "danger");
    }
  }
  const visited = actor.history.flatMap((entry) => (entry.metadata.to ? [entry.metadata.to] : [])).concat("ACTIVE");

  const tabs: [string, string, number | null][] = [
    ["resumen", "Resumen", null],
    ["comercial", "Comercial", actor.quotations.length + actor.contracts.length],
    ["operaciones", "Operaciones", actor.work_orders.length],
    ["finanzas", "Finanzas", actor.invoices.length],
    ["soporte", "Soporte", actor.tickets.length],
    ["documentos", "Documentos", actor.documents.length],
    ["crm", "CRM", actor.opportunities.length + actor.leads.length],
  ];

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={actor.name}
        sub={`${kindLabel(actor)} · ${rolesText(actor) || "sin roles"} · vista 360`}
        actions={
          <>
            <Btn variant="secondary" onClick={() => setEditing(true)} permission="core.manage" disabled={busy}>
              <Settings size={16} />
              <span>Editar</span>
            </Btn>
            {isCustomer && actor.customer_id && (
              <Btn variant="ghost" permission="receivables.view" onClick={() => statementPdf(actor.customer_id as string)}>
                <FileText size={16} />
                <span>Estado de cuenta</span>
              </Btn>
            )}
            {isCustomer && actor.customer_id && (
              <LinkBtn href={`/quotations/new?c=${actor.customer_id}`} permission="quotations.manage">
                <Plus size={16} />
                <span>Nueva cotización</span>
              </LinkBtn>
            )}
          </>
        }
      />

      <Tabs tabs={tabs} value={tab} onChange={setTab} />

      {tab === "resumen" && (
        <SortableBoard
          storageKey="erp.cards.actor-detail"
          className="grid grid-cols-1 gap-x-4 lg:grid-cols-2"
          zones={[
            { className: "min-w-0 lg:min-h-24", cards: ["identity", "history"] },
            { className: "min-w-0 lg:min-h-24", cards: [...(isOrg ? ["people"] : []), "contacts", "terms", "finance"] },
          ]}
          cards={[
            {
              id: "identity",
              node: (
                <Card title="Identidad canónica">
                  {!isOrg && actor.person?.names_need_review && (
                    <div className="mb-3">
                      <Notice tone="warn">Los nombres y apellidos venían juntos y no se pudo separarlos con seguridad. Revísalos en «Editar».</Notice>
                    </div>
                  )}
                  <Kv
                    rows={[
                      ["Tipo", kindLabel(actor)],
                      isOrg ? ["Razón social", actor.organization?.legal_name ?? "—"] : ["Nombres", actor.person?.given_names || "—"],
                      isOrg ? null : ["Apellido paterno", actor.person?.paternal_surname || "—"],
                      isOrg ? null : ["Apellido materno", actor.person?.maternal_surname || "—"],
                      isOrg && actor.organization?.trade_name ? ["Nombre comercial", actor.organization.trade_name] : null,
                      isOrg
                        ? ["RUC", <code key="ruc">{actor.organization?.tax_identifier || "—"}</code>]
                        : ["Documento", `${actor.person?.document_type ?? ""} ${actor.person?.document_number ?? ""}`.trim() || "—"],
                      [
                        "Roles",
                        <span key="roles" className="inline-flex flex-wrap gap-1">
                          {actor.roles.length ? actor.roles.map((role) => {
                            const off = actor.inactive_roles.includes(role);
                            return (
                              <span key={role} title={off ? `${ROLE_LABELS[role]} inactivo` : undefined} className={off ? "opacity-50" : ""}>
                                <Chip tone={off ? "neutral" : ROLE_TONES[role]}>{ROLE_LABELS[role]}</Chip>
                              </span>
                            );
                          }) : "—"}
                        </span>,
                      ],
                      ["Correo", actor.email || "—"],
                      ["Teléfono", phoneText(actor.phone, actor.phone_country_code) || "—"],
                      ["Dirección", actor.address || "—"],
                      isOrg && actor.sector ? ["Sector", actor.sector] : null,
                      actor.sla_level
                        ? ["Nivel de atención", <Chip key="sla" tone={actor.sla_level === "PREMIUM" ? "accent" : "neutral"}>{actor.sla_level === "PREMIUM" ? "Premium" : "Estándar"}</Chip>]
                        : null,
                      actor.employee_id
                        ? ["Código de empleado", (
                          <span key="employee-code" className="inline-flex flex-wrap items-center gap-x-2.5">
                            <span>{actor.employee_code || "—"}</span>
                            {canSeeStaff && <Link href={`/hr/employees/${actor.employee_id}`} className="text-[color:var(--p-brand-text)] hover:underline">Ver en Personal</Link>}
                          </span>
                        )]
                        : null,
                      !isOrg && (actor.employee_id || actor.position) ? ["Cargo", actor.position || "—"] : null,
                      actor.contact_of
                        ? ["Contacto de", <Link key="contact-of" href={`/actors/${actor.contact_of.id}`} className="text-[color:var(--p-brand-text)] hover:underline">{actor.contact_of.name}</Link>]
                        : null,
                      actor.user_name ? ["Usuario", actor.user_name] : null,
                      ["Alta", shortDate(actor.created_at)],
                      ...customFields.map((field): [string, string] => {
                        const value = customValues[field.id] ?? "";
                        return [field.label, value === "true" ? "Sí" : value === "false" ? "No" : value || "—"];
                      }),
                    ]}
                  />
                  <div className="mt-3 grid gap-3">
                    <StateTrack states={ACTOR_STATES} current={actor.status} visited={visited} />
                    <div className="flex flex-wrap gap-1.5">
                      {actor.status === "ACTIVE" ? (
                        <Btn variant="danger-ghost" onClick={() => setStatus("INACTIVE", "Inactivar (baja lógica)")} permission="core.manage" disabled={busy}>
                          Inactivar (baja lógica)
                        </Btn>
                      ) : (
                        <Btn variant="secondary" onClick={() => setStatus("ACTIVE", "Reactivar")} permission="core.manage" disabled={busy}>
                          Reactivar
                        </Btn>
                      )}
                    </div>
                  </div>
                </Card>
              ),
            },
            // Personas de contacto: quién atiende en la organización (rol Contacto).
            ...(isOrg ? [{
              id: "people",
              node: (
                <Card title="Personas de contacto">
                  {actor.contact_people.length ? (
                    <ul>
                      {actor.contact_people.map((person) => (
                        <li key={person.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-[color:var(--app-border)] py-[7px] last:border-b-0">
                          <Link href={`/actors/${person.id}`} className="font-semibold hover:text-[color:var(--p-brand-text)] hover:underline">{person.name}</Link>
                          {person.position && <span>· {person.position}</span>}
                          {person.status !== "ACTIVE" && <Chip tone="neutral">Inactivo</Chip>}
                          <small className="app-muted w-full text-xs">
                            {[person.email, phoneText(person.phone, person.phone_country_code)].filter(Boolean).join(" · ") || "Sin correo ni teléfono"}
                          </small>
                        </li>
                      ))}
                    </ul>
                  ) : (
                    <p className="app-muted">Sin personas de contacto.</p>
                  )}
                  <div className="mt-3">
                    <Btn variant="secondary" size="sm" permission="core.manage" onClick={() => setAddingPerson(true)}>
                      <Plus size={14} />
                      <span>Nueva persona de contacto</span>
                    </Btn>
                  </div>
                </Card>
              ),
            }] : []),
            // Datos de contacto: teléfonos, correos y direcciones de la propia identidad.
            {
              id: "contacts",
              node: (
                <Card title="Datos de contacto">
                  {actor.contacts.length ? (
                    <ul>
                      {actor.contacts.map((contact) => (
                        <li key={contact.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-[color:var(--app-border)] py-[7px] last:border-b-0">
                          <strong className="font-semibold">{CONTACT_TYPES[contact.contact_type] ?? contact.contact_type}</strong>
                          {contact.contact_name && <span>· {contact.contact_name}</span>}
                          {contact.is_primary && <Chip tone="neutral">Principal</Chip>}
                          <span className="ml-auto flex gap-0.5">
                            <Btn variant="ghost" size="sm" permission="core.manage" onClick={() => setContactForm(contact)} aria-label="Editar dato de contacto" title="Editar">
                              <Pencil size={14} />
                            </Btn>
                            <Btn variant="ghost" size="sm" permission="core.delete" onClick={() => setContactToDelete(contact)} aria-label="Eliminar dato de contacto" title="Eliminar">
                              <Trash2 size={14} />
                            </Btn>
                          </span>
                          <small className="app-muted w-full text-xs">{contact.country_code ? `${contact.country_code} ` : ""}{contact.value}</small>
                        </li>
                      ))}
                    </ul>
                  ) : (
                    <p className="app-muted">Sin teléfonos, correos ni direcciones.</p>
                  )}
                  <div className="mt-3">
                    <Btn variant="secondary" size="sm" permission="core.manage" onClick={() => setContactForm("new")}>
                      <Plus size={14} />
                      <span>Agregar teléfono, correo o dirección</span>
                    </Btn>
                  </div>
                </Card>
              ),
            },
            ...(actor.customer ? [{
              id: "terms",
              node: (
                <Card title="Condiciones comerciales (cliente)">
                  <Kv
                    rows={[
                      ["Días de crédito", actor.customer.payment_terms_days == null ? "—" : actor.customer.payment_terms_days === 0 ? "Contado" : `${actor.customer.payment_terms_days} días`],
                      ["Límite de crédito", actor.customer.credit_limit == null ? "Sin límite" : money(actor.customer.credit_limit, actor.customer.preferred_currency)],
                      ["Moneda", actor.customer.preferred_currency === "USD" ? "USD ($)" : "PEN (S/)"],
                      ["Agente de retención", actor.customer.retention_agent ? "Sí (retiene el 3 % del IGV)" : "No"],
                    ]}
                  />
                  {actor.finance?.credit && <CreditUse credit={actor.finance.credit} />}
                </Card>
              ),
            }] : []),
            ...(actor.finance ? [{
              id: "finance",
              node: (
                <Card title="Situación financiera">
                  <Kv
                    rows={[
                      ["Saldo pendiente", money(actor.finance.outstanding)],
                      ["Vencido", <span key="overdue" className={actor.finance.overdue ? "text-[color:var(--p-danger-text)]" : ""}>{money(actor.finance.overdue)}</span>],
                      ["Documentos abiertos", actor.finance.open_documents],
                    ]}
                  />
                </Card>
              ),
            }] : []),
            {
              id: "history",
              node: (
                <Card title="Historial">
                  <Timeline
                    items={actor.history.map((entry, index) => {
                      const to = entry.metadata.to;
                      return {
                        key: `${entry.at}-${index}`,
                        head: to ? (
                          <>
                            <Badge tone={stateOf(ACTOR_STATES, to)[1]}>{stateOf(ACTOR_STATES, to)[0]}</Badge>
                            {entry.metadata.from && entry.metadata.from !== to && (
                              <span className="app-muted text-[12.5px]">desde {stateOf(ACTOR_STATES, entry.metadata.from)[0]}</span>
                            )}
                          </>
                        ) : (
                          <span className="font-medium">{historyLabel(entry)}</span>
                        ),
                        meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                        note: entry.metadata.note,
                      };
                    })}
                  />
                </Card>
              ),
            },
          ]}
        />
      )}

      {tab === "resumen" && actor.roles.includes("SUPPLIER") && isCustomer && (
        <Notice>
          <strong className="font-semibold">Una sola identidad, dos roles</strong>
          <p>{isOrg ? "Esta organización" : "Esta persona"} es cliente y proveedor a la vez sin duplicarse.</p>
        </Notice>
      )}

      {tab === "comercial" && (
        <>
          <Listing title="Cotizaciones" permission="quotations.view" cols={QUOTATION_COLUMNS} rows={actor.quotations} onRowClick={(row) => router.push(`/quotations/${row.id}`)} />
          <Listing title="Contratos" permission="contracts.view" cols={CONTRACT_COLUMNS} rows={actor.contracts} onRowClick={(row) => router.push(`/contracts/${row.id}`)} />
        </>
      )}
      {tab === "operaciones" && <Listing title="Órdenes de trabajo" permission="work_orders.view" cols={WORK_ORDER_COLUMNS} rows={actor.work_orders} onRowClick={(row) => router.push(`/work-orders/${row.id}`)} />}
      {tab === "finanzas" && <Listing title="Comprobantes" permission="billing.view" cols={INVOICE_COLUMNS} rows={actor.invoices} onRowClick={(row) => router.push(`/invoices/${row.id}`)} />}
      {tab === "soporte" && <Listing title="Tickets" permission="tickets.view" cols={TICKET_COLUMNS} rows={actor.tickets} />}
      {tab === "documentos" && (
        <Listing title="Documentos vinculados" permission="documents.view" cols={DOCUMENT_COLUMNS} rows={actor.documents} onRowClick={(row) => setOpenDocument(row.id)} />
      )}
      {tab === "crm" && (
        <>
          <Listing title="Oportunidades" permission="opportunities.view" cols={OPPORTUNITY_COLUMNS} rows={actor.opportunities} onRowClick={(row) => router.push(`/crm/opportunities/${row.id}`)} />
          <Listing title="Leads" permission="leads.view" cols={LEAD_COLUMNS} rows={actor.leads} onRowClick={(row) => router.push(`/crm/leads/${row.id}`)} />
        </>
      )}

      {contactForm && (
        <ContactForm
          partyId={actor.id}
          contact={contactForm === "new" ? undefined : contactForm}
          onClose={() => setContactForm(null)}
          onSaved={(message) => {
            setContactForm(null);
            toast(message);
            setReload((n) => n + 1);
          }}
        />
      )}

      {contactToDelete && (
        <Modal
          title="Eliminar dato de contacto"
          size="sm"
          onClose={() => setContactToDelete(null)}
          footer={
            <>
              <Btn variant="ghost" onClick={() => setContactToDelete(null)}>Volver</Btn>
              <Btn variant="danger" disabled={busy} onClick={deleteContact}>Eliminar</Btn>
            </>
          }
        >
          <p className="text-[15px]">
            Se eliminará «{contactToDelete.value}» de los datos de contacto de {actor.name}. No se puede deshacer.
          </p>
        </Modal>
      )}

      {addingPerson && (
        <ActorForm
          kind="PERSON"
          contactOf={{ id: actor.id, name: actor.name }}
          customFields={customFields}
          onClose={() => setAddingPerson(false)}
          onSaved={() => {
            setAddingPerson(false);
            toast("Persona de contacto creada");
            setReload((n) => n + 1);
          }}
          onOpenExisting={(otherId) => router.push(`/actors/${otherId}`)}
        />
      )}

      {editing && (
        <ActorForm
          kind={actor.kind}
          actor={actor}
          customFields={customFields}
          customValues={customValues}
          onClose={() => setEditing(false)}
          onSaved={(saved, message) => {
            setActor(saved);
            setEditing(false);
            toast(message);
            setReload((n) => n + 1);
          }}
          onOpenExisting={(otherId) => router.push(`/actors/${otherId}`)}
        />
      )}
      {openDocument && (
        <DocumentDetailModal documentId={openDocument} toast={toast} onClose={() => setOpenDocument(null)} onChanged={() => setReload((n) => n + 1)} />
      )}
      {toasts}
    </Screen>
  );
}
