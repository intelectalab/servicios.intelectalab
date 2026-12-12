"use client";

import { useEffect, useState, type FormEvent } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { ACTOR_ENTITY, DOCUMENT_TYPES, ROLE_LABELS } from "@/lib/actors";
import { Search } from "lucide-react";
import { PickSelect } from "@/components/ui/pick-select";
import { Btn, Field, FormGrid, INPUT, Modal, Notice } from "@/components/ui/proto";
import type { Actor, ActorDetail, ActorDuplicate, ActorKind, ActorRole } from "@/types/actor";
import type { CustomFieldDefinition } from "@/types/custom-field";
import type { PaginatedResponse } from "@/types/customer";
import { PhoneField } from "./ActorModals";

/** Bancos habituales en Perú para la cuenta del proveedor (el archivo del lote usa el nombre). */
const SUPPLIER_BANKS = ["BCP", "BBVA", "Interbank", "Scotiabank", "BanBif", "Banco Pichincha", "Banco de la Nación", "Mibanco", "Banco GNB", "Caja Arequipa", "Caja Huancayo", "Caja Piura", "Otro"];

const ROLES: ActorRole[] = ["CUSTOMER", "SUPPLIER", "CONTACT", "EMPLOYEE"];
const CHECK = "h-[17px] w-[17px] accent-[#1B8FC9]";

type Values = Record<string, string>;

/** Respuesta de /v1/party-lookup. `found: null` es «el servicio no respondió». */
type LookupResponse = {
  found: boolean | null;
  identity?: { name?: string; trade_name?: string; address?: string; status?: string; condition?: string; given_names?: string; paternal_surname?: string; maternal_surname?: string; family_name?: string };
  warning?: string | null;
  message?: string;
};

/** Lo que la pantalla muestra bajo el campo mientras y después de consultar. */
type LookupState = { busy: boolean; text: string; tone: "info" | "warn" } | null;

function initialValues(kind: ActorKind, actor?: ActorDetail, contactOf?: string): Values {
  const phone_country_code = actor?.phone_country_code || "+51";
  if (kind === "ORGANIZATION") {
    return {
      legal_name: actor?.organization?.legal_name ?? "",
      trade_name: actor?.organization?.trade_name ?? "",
      tax_identifier: actor?.organization?.tax_identifier ?? "",
      sector: actor?.sector ?? "",
      sla_level: actor?.sla_level ?? "ESTANDAR",
      email: actor?.email ?? "",
      phone: actor?.phone ?? "",
      phone_country_code,
      address: actor?.address ?? "",
    };
  }
  return {
    given_names: actor?.person?.given_names ?? "",
    paternal_surname: actor?.person?.paternal_surname ?? "",
    maternal_surname: actor?.person?.maternal_surname ?? "",
    document_type: actor?.person?.document_type ?? "DNI",
    document_number: actor?.person?.document_number ?? "",
    email: actor?.email ?? "",
    phone: actor?.phone ?? "",
    phone_country_code,
    position: actor?.position ?? "",
    contact_of: actor?.contact_of?.id ?? contactOf ?? "",
  };
}

/** Alta o edición de una organización o persona, con sus roles. No deja duplicar identidades. */
export function ActorForm({
  kind, actor, contactOf, customFields = [], customValues = {}, onClose, onSaved, onOpenExisting,
}: {
  kind: ActorKind;
  /** Al editar. */
  actor?: ActorDetail;
  /** Persona nueva que nace como contacto de esta organización. */
  contactOf?: { id: string; name: string };
  /** Columnas personalizadas de la tabla: también se llenan aquí. */
  customFields?: CustomFieldDefinition[];
  /** Sus valores actuales, al editar. */
  customValues?: Record<string, string>;
  onClose: () => void;
  onSaved: (actor: ActorDetail, message: string) => void;
  /** Abrir la identidad que ya existía en lugar de crear otra. */
  onOpenExisting: (id: string, message?: string) => void;
}) {
  const isOrg = kind === "ORGANIZATION";
  const [values, setValues] = useState<Values>(() => initialValues(kind, actor, contactOf?.id));
  // Como en el prototipo: una organización nace cliente y una persona nace contacto.
  const [roles, setRoles] = useState<ActorRole[]>(actor?.roles ?? [isOrg ? "CUSTOMER" : "CONTACT"]);
  // Organizaciones para "Contacto de (organización)".
  const [organizations, setOrganizations] = useState<[string, string][]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [lookup, setLookup] = useState<LookupState>(null);
  const [duplicates, setDuplicates] = useState<ActorDuplicate[]>([]);
  const [custom, setCustom] = useState<Record<string, string>>(() => ({ ...customValues }));
  const [saving, setSaving] = useState(false);
  // Condiciones comerciales del rol Cliente (las mismas que se ven en Clientes).
  const [terms, setTerms] = useState(() => ({
    days: actor?.customer ? (actor.customer.payment_terms_days == null ? "" : String(actor.customer.payment_terms_days)) : "30",
    limit: actor?.customer?.credit_limit == null ? "" : Number(actor.customer.credit_limit).toFixed(2),
    currency: actor?.customer?.preferred_currency === "USD" ? "USD" : "PEN",
    retention: Boolean(actor?.customer?.retention_agent),
  }));
  // Dato del rol Proveedor: su cuenta de detracciones en el Banco de la Nación.
  const [bnAccount, setBnAccount] = useState(actor?.supplier?.detraction_account ?? "");
  // Y su cuenta bancaria, adonde se le transfiere al pagarle (lotes de pago).
  const [bank, setBank] = useState(() => ({
    name: actor?.supplier?.bank_name ?? "",
    account: actor?.supplier?.bank_account ?? "",
    cci: actor?.supplier?.bank_cci ?? "",
  }));
  // Un teléfono guardado sin prefijo se edita "sin formato", tal como está.
  const [unformatted, setUnformatted] = useState(Boolean(actor?.phone && !actor.phone_country_code));

  const set = (key: string) => (event: { target: { value: string } }) => setValues((current) => ({ ...current, [key]: event.target.value }));
  // Campos que dependen de un rol: las condiciones comerciales piden Cliente;
  // "Contacto de", Contacto; el cargo, Empleado o Contacto.
  const isCustomer = roles.includes("CUSTOMER");
  // Los plazos habituales (0 = al contado), más el que ya tuviera el cliente si es otro.
  const dayOptions: [string, string][] = [
    ["", "---"],
    ...[...new Set(["0", "15", "30", "45", "60", ...(terms.days ? [terms.days] : [])])]
      .sort((a, b) => Number(a) - Number(b))
      .map((days): [string, string] => [days, days === "0" ? "Contado" : `${days} días`]),
  ];
  const isContact = roles.includes("CONTACT");
  const isSupplier = roles.includes("SUPPLIER");
  const hasPosition = roles.includes("EMPLOYEE") || isContact;
  const availableRoles = ROLES.filter((role) => isOrg ? role !== "EMPLOYEE" && role !== "CONTACT" : true);

  useEffect(() => {
    if (isOrg) return;
    let cancelled = false;
    apiFetch<PaginatedResponse<Actor>>("/v1/parties?kind=ORGANIZATION&per_page=200")
      .then((page) => {
        if (!cancelled) setOrganizations(page.data.map((item): [string, string] => [item.id, item.name]).sort((a, b) => a[1].localeCompare(b[1], "es")));
      })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, [isOrg]);

  // La organización ya elegida aparece aunque la lista aún no haya llegado (o no la traiga).
  const known = actor?.contact_of ?? contactOf;
  const organizationOptions: [string, string][] = [
    ["", "— Ninguna —"],
    ...(known && !organizations.some(([id]) => id === known.id) ? [[known.id, known.name] as [string, string]] : []),
    ...organizations.filter(([id]) => id !== actor?.id),
  ];

  /**
   * Trae del padrón la razón social (RUC) o el nombre (DNI) y rellena los campos vacíos.
   *
   * No sobreescribe lo que ya está escrito: si alguien corrigió la razón social a mano, la
   * consulta no se la pisa. Un RUC de baja o no habido se avisa, pero no bloquea el alta: la
   * decisión de facturarle es del área contable, no de esta pantalla.
   */
  async function runLookup() {
    const type = isOrg ? "RUC" : values.document_type;
    const number = (isOrg ? values.tax_identifier : values.document_number).replace(/\D/g, "");
    if (type !== "RUC" && type !== "DNI") {
      setLookup({ busy: false, text: "Solo se puede consultar RUC y DNI.", tone: "warn" });
      return;
    }
    if (number.length !== (type === "RUC" ? 11 : 8)) {
      setLookup({ busy: false, text: type === "RUC" ? "El RUC tiene 11 dígitos." : "El DNI tiene 8 dígitos.", tone: "warn" });
      return;
    }

    setLookup({ busy: true, text: "Consultando el padrón…", tone: "info" });
    try {
      const found = await apiFetch<LookupResponse>(`/v1/party-lookup?document_type=${type}&document_number=${number}`);
      const identity = found.identity ?? {};
      setValues((current) => ({
        ...current,
        ...(isOrg
          ? {
              legal_name: current.legal_name.trim() || identity.name || current.legal_name,
              trade_name: current.trade_name.trim() || identity.trade_name || current.trade_name,
              address: current.address.trim() || identity.address || current.address,
            }
          : {
              given_names: current.given_names.trim() || identity.given_names || current.given_names,
              paternal_surname: current.paternal_surname.trim() || identity.paternal_surname || current.paternal_surname,
              maternal_surname: current.maternal_surname.trim() || identity.maternal_surname || current.maternal_surname,
            }),
      }));
      // Un DNI que no trae las partes por separado no se parte a ciegas: se muestra para copiarlo.
      const whole = !isOrg && !identity.given_names && !identity.paternal_surname && identity.name;
      setLookup({
        busy: false,
        text: found.warning ?? (whole ? `El padrón devuelve «${identity.name}».` : "Datos traídos del padrón."),
        tone: found.warning ? "warn" : "info",
      });
    } catch (error) {
      // 404 es «no existe» y 503 es «el servicio no respondió»: son cosas distintas y el
      // mensaje del servidor ya las distingue.
      setLookup({
        busy: false,
        text: error instanceof ApiError ? (error.message || "No se pudo consultar el padrón.") : "No se pudo consultar el padrón.",
        tone: "warn",
      });
    }
  }

  function validate() {
    const found: Record<string, string> = {};
    if (isOrg) {
      if (!values.legal_name.trim()) found.legal_name = "Este dato es obligatorio.";
      if (!/^(10|20)\d{9}$/.test(values.tax_identifier.trim())) found.tax_identifier = "RUC inválido (11 dígitos).";
    } else {
      if (!values.given_names.trim()) found.given_names = "Este dato es obligatorio.";
      if (!values.paternal_surname.trim()) found.paternal_surname = "Este dato es obligatorio.";
    }
    if (!roles.length) found.roles = "Selecciona al menos un rol.";
    if (isCustomer && terms.limit !== "" && !(Number(terms.limit) >= 0)) found.credit_limit = "El límite no puede ser negativo.";
    if (isSupplier && bnAccount.trim() && !/^\d{2}-\d{3}-\d{6}$/.test(bnAccount.trim())) found.detraction_account = "La cuenta de detracciones tiene el formato 00-000-000000.";
    if (isSupplier) {
      const account = bank.account.trim();
      const cci = bank.cci.replace(/\s/g, "");
      if (account && !/^[0-9][0-9-]{5,28}[0-9]$/.test(account)) found.bank_account = "Solo números y guiones (de 7 a 30 caracteres).";
      if (cci && !/^\d{20}$/.test(cci)) found.bank_cci = "El CCI tiene 20 dígitos.";
      if ((account || cci) && !bank.name) found.bank_name = "Elige el banco.";
    }
    return found;
  }

  /** Guarda las columnas personalizadas que cambiaron. */
  async function saveCustom(partyId: string) {
    const changed = customFields.filter((field) => (custom[field.id] ?? "") !== (customValues[field.id] ?? ""));
    await Promise.all(changed.map((field) => apiFetch("/v1/custom-fields/values", {
      method: "POST",
      body: JSON.stringify({ field_id: field.id, entity_type: ACTOR_ENTITY, entity_id: partyId, value: custom[field.id] ?? "" }),
    })));
  }

  /** Guarda las condiciones comerciales en el cliente de la identidad. */
  async function saveTerms(customerId: string | null) {
    if (!isCustomer || !customerId) return;
    await apiFetch(`/v1/customers/${customerId}`, {
      method: "PUT",
      body: JSON.stringify({
        payment_terms_days: terms.days === "" ? null : Number(terms.days),
        credit_limit: terms.limit === "" ? null : Number(terms.limit),
        preferred_currency: terms.currency,
        retention_agent: terms.retention,
      }),
    });
  }

  /** Guarda la cuenta de detracciones en el proveedor de la identidad, si cambió. */
  async function saveSupplier(partyId: string, supplierId: string | null) {
    if (!isSupplier || !supplierId) return;
    const next = {
      detraction_account: bnAccount.trim() || null,
      bank_name: bank.name || null,
      bank_account: bank.account.trim() || null,
      bank_cci: bank.cci.replace(/\s/g, "") || null,
    };
    const current = actor?.supplier;
    if (current && next.detraction_account === (current.detraction_account ?? null) && next.bank_name === (current.bank_name ?? null)
      && next.bank_account === (current.bank_account ?? null) && next.bank_cci === (current.bank_cci ?? null)) return;
    await apiFetch(`/v1/parties/${partyId}/supplier`, { method: "PUT", body: JSON.stringify(next) });
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    const found = validate();
    setErrors(found);
    setDuplicates([]);
    if (Object.keys(found).length) return;

    const fields: Record<string, string | null> = Object.fromEntries(Object.entries(values).map(([key, value]) => [key, value.trim()]));
    // Sin teléfono no hay prefijo que guardar; sin organización, el enlace se quita.
    if (unformatted || !fields.phone || (fields.phone_country_code ?? "").length < 2) fields.phone_country_code = null;
    if (!isOrg) {
      // Cada dato va con su rol: sin el rol, no se guarda.
      fields.contact_of = isContact ? fields.contact_of || null : null;
      if (!hasPosition) delete fields.position;
    }

    setSaving(true);
    try {
      if (actor) {
        let saved = await apiFetch<ActorDetail>(`/v1/parties/${actor.id}`, { method: "PUT", body: JSON.stringify(fields) });
        for (const role of roles.filter((item) => !actor.roles.includes(item))) {
          saved = await apiFetch<ActorDetail>(`/v1/parties/${actor.id}/roles`, { method: "POST", body: JSON.stringify({ role }) });
        }
        await saveTerms(saved.customer_id);
        await saveSupplier(actor.id, saved.supplier_id);
        await saveCustom(actor.id);
        onSaved(saved, "Ficha actualizada");
      } else {
        const saved = await apiFetch<ActorDetail>("/v1/parties", { method: "POST", body: JSON.stringify({ ...fields, kind, roles }) });
        // La identidad ya existe: si un campo personalizado falla, se completa luego desde la tabla.
        await saveTerms(saved.customer_id).catch(() => undefined);
        await saveSupplier(saved.id, saved.supplier_id).catch(() => undefined);
        await saveCustom(saved.id).catch(() => undefined);
        onSaved(saved, "Ficha creada");
      }
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) {
        setDuplicates(((err.body as { duplicates?: ActorDuplicate[] } | undefined)?.duplicates) ?? []);
      } else if (err instanceof ApiError && err.errors) {
        setErrors(Object.fromEntries(Object.entries(err.errors).map(([field, messages]) => [field.split(".")[0], messages[0]])));
      } else {
        setErrors({ form: err instanceof ApiError ? err.message : "No se pudo guardar." });
      }
      setSaving(false);
    }
  }

  async function addRole(duplicate: ActorDuplicate, role: ActorRole) {
    setSaving(true);
    try {
      await apiFetch(`/v1/parties/${duplicate.id}/roles`, { method: "POST", body: JSON.stringify({ role }) });
      onOpenExisting(duplicate.id, "Rol agregado a la ficha existente");
    } catch (err) {
      setErrors({ form: err instanceof ApiError ? err.message : "No se pudo agregar el rol." });
      setSaving(false);
    }
  }

  const title = actor ? `Editar ${actor.name}` : isOrg ? "Nueva organización" : "Nueva persona";

  return (
    <Modal title={title} size="lg" onClose={onClose}>
      <form onSubmit={submit} noValidate>
        <FormGrid>
          {isOrg ? (
            <>
              <Field label="Razón social" required span={2} error={errors.legal_name}>
                <input className={INPUT} value={values.legal_name} onChange={set("legal_name")} autoFocus />
              </Field>
              <Field label="Nombre comercial" error={errors.trade_name}>
                <input className={INPUT} value={values.trade_name} onChange={set("trade_name")} />
              </Field>
              <Field
                label="RUC"
                required
                error={errors.tax_identifier}
                hint={lookup ? <span className={lookup.tone === "warn" ? "text-[color:var(--p-notice-text)]" : undefined}>{lookup.text}</span> : "Se valida duplicidad por RUC y nombre"}
              >
                <div className="flex gap-1.5">
                  <input
                    className={INPUT}
                    value={values.tax_identifier}
                    onChange={(event) => { setLookup(null); set("tax_identifier")(event); }}
                    placeholder="20XXXXXXXXX"
                    inputMode="numeric"
                    maxLength={11}
                  />
                  <Btn variant="ghost" onClick={runLookup} disabled={lookup?.busy} title="Traer la razón social del padrón de SUNAT">
                    <Search size={15} aria-hidden="true" />
                    <span className="sr-only">Consultar el RUC en el padrón</span>
                  </Btn>
                </div>
              </Field>
              <Field label="Sector" error={errors.sector}>
                <input className={INPUT} value={values.sector} onChange={set("sector")} />
              </Field>
              <Field label="Nivel de SLA" error={errors.sla_level}>
                <PickSelect
                  className={INPUT}
                  value={values.sla_level}
                  onChange={(value) => setValues((current) => ({ ...current, sla_level: value }))}
                  options={[["ESTANDAR", "Estándar"], ["PREMIUM", "Premium"]]}
                />
              </Field>
              <Field label="Correo" error={errors.email}>
                <input className={INPUT} type="email" value={values.email} onChange={set("email")} />
              </Field>
              <Field label="Teléfono" span={2} error={errors.phone}>
                <PhoneField
                  code={values.phone_country_code}
                  onCode={(code) => setValues((current) => ({ ...current, phone_country_code: code }))}
                  value={values.phone}
                  onValue={(phone) => setValues((current) => ({ ...current, phone }))}
                  unformatted={unformatted}
                  onUnformatted={setUnformatted}
                />
              </Field>
              <Field label="Dirección fiscal" span={2} error={errors.address}>
                <input className={INPUT} value={values.address} onChange={set("address")} />
              </Field>
            </>
          ) : (
            <>
              {actor?.person?.names_need_review && (
                <div className="md:col-span-3">
                  <Notice tone="warn">
                    Revisa los nombres y apellidos: venían en una sola caja y no se pudo saber cuál es cuál. Al guardar quedan revisados.
                  </Notice>
                </div>
              )}
              <Field label="Nombres" required error={errors.given_names}>
                <input className={INPUT} value={values.given_names} onChange={set("given_names")} autoFocus />
              </Field>
              <Field label="Apellido paterno" required error={errors.paternal_surname}>
                <input className={INPUT} value={values.paternal_surname} onChange={set("paternal_surname")} />
              </Field>
              <Field label="Apellido materno" error={errors.maternal_surname}>
                <input className={INPUT} value={values.maternal_surname} onChange={set("maternal_surname")} />
              </Field>
              <Field label="Tipo doc." error={errors.document_type}>
                <PickSelect
                  className={INPUT}
                  value={values.document_type}
                  onChange={(value) => setValues((current) => ({ ...current, document_type: value }))}
                  options={DOCUMENT_TYPES}
                />
              </Field>
              <Field
                label="Número de documento"
                error={errors.document_number}
                hint={lookup ? <span className={lookup.tone === "warn" ? "text-[color:var(--p-notice-text)]" : undefined}>{lookup.text}</span> : undefined}
              >
                <div className="flex gap-1.5">
                  <input
                    className={INPUT}
                    value={values.document_number}
                    onChange={(event) => { setLookup(null); set("document_number")(event); }}
                    inputMode={values.document_type === "DNI" ? "numeric" : undefined}
                  />
                  {values.document_type === "DNI" || values.document_type === "RUC" ? (
                    <Btn variant="ghost" onClick={runLookup} disabled={lookup?.busy} title="Traer el nombre del padrón">
                      <Search size={15} aria-hidden="true" />
                      <span className="sr-only">Consultar el documento en el padrón</span>
                    </Btn>
                  ) : null}
                </div>
              </Field>
              <Field label="Correo" error={errors.email}>
                <input className={INPUT} type="email" value={values.email} onChange={set("email")} />
              </Field>
              <Field label="Teléfono" span={2} error={errors.phone}>
                <PhoneField
                  code={values.phone_country_code}
                  onCode={(code) => setValues((current) => ({ ...current, phone_country_code: code }))}
                  value={values.phone}
                  onValue={(phone) => setValues((current) => ({ ...current, phone }))}
                  unformatted={unformatted}
                  onUnformatted={setUnformatted}
                />
              </Field>
              <Field label="Contacto de (organización)" span={2} error={errors.contact_of} hint={isContact ? undefined : "Se guarda con el rol Contacto"}>
                <PickSelect
                  searchable
                  disabled={!isContact}
                  className={`${INPUT} disabled:opacity-60`}
                  value={isContact ? values.contact_of : ""}
                  onChange={(value) => setValues((current) => ({ ...current, contact_of: value }))}
                  options={organizationOptions}
                />
              </Field>
              <Field label="Cargo" error={errors.position} hint={hasPosition ? undefined : "Se guarda con el rol Empleado o Contacto"}>
                <input className={INPUT} value={hasPosition ? values.position : ""} onChange={set("position")} disabled={!hasPosition} />
              </Field>
            </>
          )}
        </FormGrid>

        <div className="mt-3.5">
          <p className="app-muted mb-2 text-[11px] font-semibold uppercase tracking-[.06em]">Condiciones comerciales</p>
          <FormGrid>
            <Field label="Días de crédito" hint={isCustomer ? undefined : "Se guarda con el rol Cliente"}>
              <PickSelect
                disabled={!isCustomer}
                className={`${INPUT} disabled:opacity-60`}
                value={isCustomer ? terms.days : ""}
                onChange={(days) => setTerms((current) => ({ ...current, days }))}
                options={dayOptions}
              />
            </Field>
            <Field label="Límite de crédito" error={errors.credit_limit}>
              <input
                className={INPUT}
                type="number"
                min="0"
                step="0.01"
                value={isCustomer ? terms.limit : ""}
                onChange={(event) => setTerms((current) => ({ ...current, limit: event.target.value }))}
                placeholder="Sin límite"
                disabled={!isCustomer}
              />
            </Field>
            <Field label="Moneda">
              <PickSelect
                disabled={!isCustomer}
                className={`${INPUT} disabled:opacity-60`}
                value={terms.currency}
                onChange={(currency) => setTerms((current) => ({ ...current, currency }))}
                options={[["PEN", "PEN (S/)"], ["USD", "USD ($)"]]}
              />
            </Field>
          </FormGrid>
          <label className={`relative mt-3 flex items-start gap-2 text-[13px] ${isCustomer ? "cursor-pointer" : "opacity-60"}`}>
            <input
              type="checkbox" className="mt-0.5 h-4 w-4 accent-[#1B8FC9]" disabled={!isCustomer} checked={isCustomer && terms.retention}
              onChange={(event) => setTerms((current) => ({ ...current, retention: event.target.checked }))}
            />
            <span>
              Agente de retención del IGV
              <small className="app-muted block text-xs">{isCustomer ? "Al facturarle más de S/ 700 sin detracción, retiene el 3 %." : "Se guarda con el rol Cliente"}</small>
            </span>
          </label>
          <div className="mt-3">
            <FormGrid>
              <Field label="Cuenta de detracciones (Banco de la Nación)" error={errors.detraction_account} hint={isSupplier ? "Adonde se deposita la detracción al pagarle. Formato 00-000-000000." : "Se guarda con el rol Proveedor"}>
                <input className={INPUT} value={isSupplier ? bnAccount : ""} onChange={(event) => setBnAccount(event.target.value)} placeholder="00-000-000000" maxLength={13} disabled={!isSupplier} />
              </Field>
              <Field label="Banco" error={errors.bank_name} hint={isSupplier ? "Adonde se le transfiere al pagarle por lote." : "Se guarda con el rol Proveedor"}>
                <PickSelect
                  className={INPUT}
                  value={isSupplier ? bank.name : ""}
                  onChange={(value) => setBank((current) => ({ ...current, name: value }))}
                  options={[["", "Sin cuenta bancaria"], ...SUPPLIER_BANKS.map((name): [string, string] => [name, name])]}
                  disabled={!isSupplier}
                />
              </Field>
              <Field label="Número de cuenta" error={errors.bank_account} hint="En el mismo banco que la cuenta de cargo se paga a esta cuenta.">
                <input className={INPUT} value={isSupplier ? bank.account : ""} onChange={(event) => setBank((current) => ({ ...current, account: event.target.value }))} placeholder="191-12345678-0-12" maxLength={30} disabled={!isSupplier} />
              </Field>
              <Field label="CCI (cuenta interbancaria)" error={errors.bank_cci} hint="20 dígitos. Para pagarle desde otro banco.">
                <input className={`${INPUT} tabular-nums`} value={isSupplier ? bank.cci : ""} onChange={(event) => setBank((current) => ({ ...current, cci: event.target.value }))} placeholder="00219100123456780012" maxLength={24} inputMode="numeric" disabled={!isSupplier} />
              </Field>
            </FormGrid>
          </div>
        </div>

        {customFields.length > 0 && (
          <div className="mt-3.5">
            <p className="app-muted mb-2 text-[11px] font-semibold uppercase tracking-[.06em]">Columnas personalizadas</p>
            <FormGrid>
              {customFields.map((field) => (
                field.field_type === "boolean" ? (
                  <label key={field.id} className="flex cursor-pointer items-center gap-2 self-end pb-2.5">
                    <input
                      type="checkbox"
                      className={CHECK}
                      checked={custom[field.id] === "true"}
                      onChange={(event) => setCustom((current) => ({ ...current, [field.id]: String(event.target.checked) }))}
                    />
                    <span className="text-[12.5px] font-medium">{field.label}</span>
                  </label>
                ) : (
                  <Field key={field.id} label={field.label}>
                    <input
                      className={INPUT}
                      type={field.field_type}
                      value={custom[field.id] ?? ""}
                      onChange={(event) => setCustom((current) => ({ ...current, [field.id]: event.target.value }))}
                    />
                  </Field>
                )
              ))}
            </FormGrid>
          </div>
        )}

        <fieldset className="mt-3.5 rounded-[7px] border border-[color:var(--app-border)] px-3 pb-2.5 pt-2">
          <legend className="px-1 text-[12.5px] font-medium">Roles en CORE <em className="not-italic text-[color:var(--p-danger-text)]">*</em></legend>
          <div className="flex flex-wrap gap-x-5 gap-y-2">
            {availableRoles.map((role) => {
              // Un rol que la identidad ya tiene no se quita desde aquí.
              const locked = Boolean(actor?.roles.includes(role));
              return (
                <label key={role} className={`flex items-center gap-2 ${locked ? "opacity-70" : "cursor-pointer"}`}>
                  <input
                    type="checkbox"
                    className={CHECK}
                    checked={roles.includes(role)}
                    disabled={locked}
                    onChange={(event) => setRoles((current) => (event.target.checked ? [...current, role] : current.filter((item) => item !== role)))}
                  />
                  <span>{ROLE_LABELS[role]}</span>
                </label>
              );
            })}
          </div>
          {errors.roles && <small className="mt-1 block text-xs text-[color:var(--p-danger-text)]">{errors.roles}</small>}
        </fieldset>

        {duplicates.length > 0 && (
          <div className="mt-3.5">
            <Notice tone="warn">
              <strong className="font-semibold">Ya existe en CORE</strong>
              <p>Para no duplicar identidades, reutiliza la existente o agrégale el rol.</p>
              {duplicates.map((duplicate) => (
                <div key={duplicate.id} className="mt-2 flex flex-wrap items-center gap-1.5">
                  <span>{duplicate.name} · {duplicate.roles.map((role) => ROLE_LABELS[role]).join(", ") || "sin roles"}</span>
                  <Btn variant="ghost" size="sm" onClick={() => onOpenExisting(duplicate.id)}>Abrir</Btn>
                  {roles.filter((role) => !duplicate.roles.includes(role)).map((role) => (
                    <Btn key={role} variant="secondary" size="sm" permission="core.manage" disabled={saving} onClick={() => addRole(duplicate, role)}>
                      Agregar rol {ROLE_LABELS[role]}
                    </Btn>
                  ))}
                </div>
              ))}
            </Notice>
          </div>
        )}

        {errors.form && <p className="mt-3 text-[12.5px] text-[color:var(--p-danger-text)]">{errors.form}</p>}

        <div className="mt-4 flex justify-end gap-2">
          <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
          <Btn type="submit" disabled={saving}>{saving ? "Guardando…" : "Guardar en CORE"}</Btn>
        </div>
      </form>
    </Modal>
  );
}
