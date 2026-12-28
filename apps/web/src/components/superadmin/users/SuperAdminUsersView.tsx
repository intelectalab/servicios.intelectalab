"use client";

import { useEffect, useMemo, useState } from "react";
import { Clock, KeyRound, Mail, Plus, RotateCcw, ShieldCheck, ShieldOff, UserCheck, UserX } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { count } from "@/lib/platform";
import {
  Badge,
  Btn,
  Card,
  Chip,
  Field,
  FilterSelect,
  Filters,
  INPUT,
  Kpi,
  Kpis,
  LoadError,
  Modal,
  Notice,
  PageHead,
  Screen,
  SearchInput,
  useToasts,
  type Tone,
} from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";

interface SuperAdminUser {
  id: string;
  name: string;
  email: string;
  status: string;
  mfa_enabled: boolean;
  /** Ingresa a la consola solo con su contraseña. */
  mfa_exempt: boolean;
  last_login_at: string | null;
  created_at: string | null;
  is_current_user: boolean;
  pending_activation: boolean;
}

interface Summary {
  total: number;
  active: number;
  pending: number;
  disabled: number;
}

function userState(user: SuperAdminUser): [string, Tone] {
  if (user.status !== "ACTIVE") return ["Desactivado", "muted"];
  if (user.pending_activation) return ["Pendiente de activar", "warning"];
  return ["Activo", "success"];
}

const EXPORT_COLS: ExportColumn<SuperAdminUser>[] = [
  { label: "Nombre", value: (u) => u.name, width: 28 },
  { label: "Correo", value: (u) => u.email, width: 32 },
  { label: "Estado", value: (u) => userState(u)[0], width: 22 },
  { label: "Verificación en dos pasos", value: (u) => (u.mfa_exempt ? "Sin código" : "Con código"), width: 26 },
  { label: "Último ingreso", value: (u) => (u.last_login_at ? dateTime(u.last_login_at) : "Sin ingresos"), width: 22 },
  { label: "Fecha de alta", value: (u) => (u.created_at ? dateTime(u.created_at) : "—"), width: 22 },
];

export function SuperAdminUsersView() {
  const { toast, toasts } = useToasts();
  const [rows, setRows] = useState<SuperAdminUser[] | null>(null);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState(false);
  const [reload, setReload] = useState(0);

  const [search, setSearch] = useState("");
  const [stateFilter, setStateFilter] = useState("");

  const [inviteOpen, setInviteOpen] = useState(false);
  const [inviteName, setInviteName] = useState("");
  const [inviteEmail, setInviteEmail] = useState("");
  const [inviteError, setInviteError] = useState("");
  const [saving, setSaving] = useState(false);

  const [confirmRevoke, setConfirmRevoke] = useState<SuperAdminUser | null>(null);
  const [mfaUser, setMfaUser] = useState<SuperAdminUser | null>(null);
  const [mfaPassword, setMfaPassword] = useState("");
  const [mfaError, setMfaError] = useState("");
  const [busyId, setBusyId] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<{ summary: Summary; data: SuperAdminUser[] }>("/v1/superadmin/users");
        if (!cancelled) {
          setSummary(res.summary);
          setRows(res.data);
          setError(false);
        }
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => {
      cancelled = true;
    };
  }, [reload]);

  const filtered = useMemo(() => {
    const term = search.trim().toLowerCase();
    return (rows ?? []).filter((u) => {
      if (stateFilter === "ACTIVE" && (u.status !== "ACTIVE" || u.pending_activation)) return false;
      if (stateFilter === "PENDING" && !u.pending_activation) return false;
      if (stateFilter === "DISABLED" && u.status === "ACTIVE") return false;
      if (term && !`${u.name} ${u.email}`.toLowerCase().includes(term)) return false;
      return true;
    });
  }, [rows, search, stateFilter]);

  async function submitInvite(e: React.FormEvent) {
    e.preventDefault();
    setInviteError("");
    const email = inviteEmail.trim();
    if (!email) {
      setInviteError("Ingresa el correo electrónico.");
      return;
    }

    setSaving(true);
    try {
      const res = await apiFetch<{ message: string }>("/v1/superadmin/users", {
        method: "POST",
        body: JSON.stringify({
          email,
          name: inviteName.trim() || undefined,
        }),
      });
      toast(res.message || "Invitación enviada.");
      setInviteOpen(false);
      setInviteName("");
      setInviteEmail("");
      setReload((n) => n + 1);
    } catch (err) {
      setInviteError(err instanceof ApiError ? err.message : "No se pudo enviar la invitación.");
    } finally {
      setSaving(false);
    }
  }

  async function handleResend(user: SuperAdminUser) {
    setBusyId(user.id);
    try {
      const res = await apiFetch<{ message: string }>(`/v1/superadmin/users/${user.id}/resend-invitation`, {
        method: "POST",
      });
      toast(res.message || "Invitación reenviada.");
    } catch (err) {
      toast(err instanceof ApiError ? err.message : "No se pudo reenviar la invitación.", "danger");
    } finally {
      setBusyId(null);
    }
  }

  async function handleRevoke(user: SuperAdminUser) {
    setBusyId(user.id);
    try {
      const res = await apiFetch<{ message: string }>(`/v1/superadmin/users/${user.id}/revoke`, {
        method: "POST",
      });
      toast(res.message || "Acceso quitado.");
      setConfirmRevoke(null);
      setReload((n) => n + 1);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : "No se pudo quitar el acceso.", "danger");
    } finally {
      setBusyId(null);
    }
  }

  async function handleReactivate(user: SuperAdminUser) {
    setBusyId(user.id);
    try {
      const res = await apiFetch<{ message: string }>(`/v1/superadmin/users/${user.id}/reactivate`, {
        method: "POST",
      });
      toast(res.message || "Cuenta reactivada.");
      setReload((n) => n + 1);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : "No se pudo reactivar la cuenta.", "danger");
    } finally {
      setBusyId(null);
    }
  }

  async function submitMfa(e: React.FormEvent) {
    e.preventDefault();
    if (!mfaUser) return;
    if (!mfaPassword) {
      setMfaError("Escribe tu contraseña.");
      return;
    }
    setMfaError("");
    setBusyId(mfaUser.id);
    try {
      const res = await apiFetch<{ message: string }>(`/v1/superadmin/users/${mfaUser.id}/mfa`, {
        method: "POST",
        body: JSON.stringify({ exempt: !mfaUser.mfa_exempt, password: mfaPassword }),
      });
      toast(res.message);
      setMfaUser(null);
      setReload((n) => n + 1);
    } catch (err) {
      setMfaError(err instanceof ApiError ? err.message : "No se pudo guardar el cambio.");
    } finally {
      setBusyId(null);
    }
  }

  const cols: ClientColumn<SuperAdminUser>[] = [
    {
      label: "Usuario",
      sortKey: "name",
      sortValue: (u) => u.name,
      render: (u) => (
        <div className="min-w-[200px]">
          <div className="flex items-center gap-2">
            <strong className="font-semibold">{u.name}</strong>
            {u.is_current_user && <Chip tone="info">Tú</Chip>}
          </div>
          <span className="app-muted block text-xs">{u.email}</span>
        </div>
      ),
    },
    {
      label: "Estado",
      sortKey: "status",
      sortValue: (u) => userState(u)[0],
      render: (u) => {
        const [label, tone] = userState(u);
        return <Badge tone={tone}>{label}</Badge>;
      },
    },
    {
      label: "Seguridad",
      render: (u) =>
        u.mfa_exempt ? (
          <Chip tone="warning">Ingresa sin código</Chip>
        ) : (
          <span className="inline-flex items-center gap-1.5 text-xs text-[color:var(--p-success-text)]">
            <ShieldCheck size={14} /> Verificación en dos pasos
          </span>
        ),
    },
    {
      label: "Último ingreso",
      sortKey: "last_login_at",
      sortValue: (u) => u.last_login_at ?? "",
      render: (u) => (u.last_login_at ? dateTime(u.last_login_at) : <span className="app-muted">Sin ingresos</span>),
    },
    {
      label: "Alta",
      sortKey: "created_at",
      sortValue: (u) => u.created_at ?? "",
      render: (u) => (u.created_at ? dateTime(u.created_at) : "—"),
    },
    {
      label: "Acciones",
      render: (u) => {
        const busy = busyId === u.id;
        return (
          <div className="flex flex-wrap justify-end gap-1.5">
            {u.pending_activation && (
              <Btn size="sm" variant="secondary" disabled={busy} onClick={() => void handleResend(u)}>
                <Mail size={14} /> Reenviar invitación
              </Btn>
            )}
            {u.status === "ACTIVE" && (
              <Btn
                size="sm"
                variant="secondary"
                disabled={busy}
                onClick={() => {
                  setMfaPassword("");
                  setMfaError("");
                  setMfaUser(u);
                }}
              >
                <KeyRound size={14} /> {u.mfa_exempt ? "Exigir código" : "Quitar código"}
              </Btn>
            )}
            {u.status === "ACTIVE" && !u.is_current_user && (
              <Btn size="sm" variant="danger-ghost" disabled={busy} onClick={() => setConfirmRevoke(u)}>
                <ShieldOff size={14} /> Quitar acceso
              </Btn>
            )}
            {u.status !== "ACTIVE" && (
              <Btn size="sm" variant="secondary" disabled={busy} onClick={() => void handleReactivate(u)}>
                <RotateCcw size={14} /> Reactivar
              </Btn>
            )}
          </div>
        );
      },
    },
  ];

  return (
    <Screen>
      <PageHead
        title="Usuarios SuperAdmin"
        sub="Cuentas con acceso a la consola de plataforma. Toda invitación o cambio queda registrado en la auditoría."
        actions={
          <Btn
            onClick={() => {
              setInviteError("");
              setInviteName("");
              setInviteEmail("");
              setInviteOpen(true);
            }}
          >
            <Plus size={15} /> Invitar SuperAdmin
          </Btn>
        }
      />

      <Kpis>
        <Kpi label="Activos" value={summary ? count(summary.active) : "—"} icon={<UserCheck size={20} />} tone="success" />
        <Kpi label="Pendientes de activar" value={summary ? count(summary.pending) : "—"} icon={<Clock size={20} />} tone="warning" />
        <Kpi label="Desactivados" value={summary ? count(summary.disabled) : "—"} icon={<UserX size={20} />} />
      </Kpis>

      <Filters>
        <SearchInput value={search} onChange={setSearch} placeholder="Buscar por nombre o correo" />
        <FilterSelect
          label="Estado"
          value={stateFilter}
          onChange={setStateFilter}
          options={[
            ["ACTIVE", "Activos (ingresaron)"],
            ["PENDING", "Pendientes de activar"],
            ["DISABLED", "Desactivados"],
          ]}
        />
      </Filters>

      <Card flush>
        {error ? (
          <LoadError text="No se pudieron cargar los usuarios SuperAdmin." onRetry={() => setReload((n) => n + 1)} />
        ) : (
          <ClientTable
            table="super_admins"
            title="Usuarios SuperAdmin"
            file="usuarios-superadmin"
            cols={cols}
            rows={filtered}
            rowKey={(u) => u.id}
            exportCols={EXPORT_COLS}
            loading={rows === null}
            empty={search || stateFilter ? "No hay cuentas que coincidan con el filtro." : "Sin usuarios SuperAdmin."}
            toast={toast}
          />
        )}
      </Card>

      {inviteOpen && (
        <Modal
          title="Invitar Super Administrador"
          onClose={() => !saving && setInviteOpen(false)}
          footer={
            <>
              <Btn variant="secondary" disabled={saving} onClick={() => setInviteOpen(false)}>
                Cancelar
              </Btn>
              <Btn type="submit" form="invite-superadmin-form" disabled={saving}>
                <Mail size={15} /> {saving ? "Enviando…" : "Enviar invitación"}
              </Btn>
            </>
          }
        >
          <form id="invite-superadmin-form" onSubmit={submitInvite} className="space-y-4">
            <Notice tone="info">
              Se enviará un correo con un código válido por <strong>3 días</strong> para que defina su contraseña. Ingresará con verificación en dos pasos.
            </Notice>
            {inviteError && <Notice tone="warn">{inviteError}</Notice>}
            <Field label="Nombre completo" hint="Opcional. Si lo dejas vacío, usará el inicio del correo.">
              <input
                type="text"
                className={INPUT}
                value={inviteName}
                onChange={(e) => setInviteName(e.target.value)}
                placeholder="Ej. Daniel Pérez"
                maxLength={120}
              />
            </Field>
            <Field label="Correo electrónico" required hint="Debe ser un correo que no pertenezca a una empresa ni al portal de clientes.">
              <input
                type="email"
                required
                className={INPUT}
                value={inviteEmail}
                onChange={(e) => setInviteEmail(e.target.value)}
                placeholder="nombre@ejemplo.com"
                maxLength={255}
              />
            </Field>
          </form>
        </Modal>
      )}

      {confirmRevoke && (
        <Modal
          title="Quitar acceso de Super Administrador"
          onClose={() => !busyId && setConfirmRevoke(null)}
          footer={
            <>
              <Btn variant="secondary" disabled={Boolean(busyId)} onClick={() => setConfirmRevoke(null)}>
                Cancelar
              </Btn>
              <Btn variant="danger" disabled={Boolean(busyId)} onClick={() => void handleRevoke(confirmRevoke)}>
                <ShieldOff size={15} /> {busyId ? "Desactivando…" : "Quitar acceso"}
              </Btn>
            </>
          }
        >
          <p className="text-sm">
            Se desactivará la cuenta de <strong>{confirmRevoke.name}</strong> ({confirmRevoke.email}) y se cerrarán todas sus sesiones activas en la consola.
          </p>
        </Modal>
      )}

      {mfaUser && (
        <Modal
          title={mfaUser.mfa_exempt ? "Exigir código al ingresar" : "Quitar código al ingresar"}
          onClose={() => !busyId && setMfaUser(null)}
          footer={
            <>
              <Btn variant="secondary" disabled={Boolean(busyId)} onClick={() => setMfaUser(null)}>
                Cancelar
              </Btn>
              <Btn type="submit" form="superadmin-mfa-form" variant={mfaUser.mfa_exempt ? undefined : "danger"} disabled={Boolean(busyId)}>
                <KeyRound size={15} /> {busyId ? "Guardando…" : mfaUser.mfa_exempt ? "Exigir código" : "Quitar código"}
              </Btn>
            </>
          }
        >
          <form id="superadmin-mfa-form" onSubmit={submitMfa} className="space-y-4">
            {mfaUser.mfa_exempt ? (
              <p className="text-sm">
                <strong>{mfaUser.name}</strong> ({mfaUser.email}) volverá a ingresar con un código enviado a su correo. Se cerrarán sus sesiones abiertas sin código
                {mfaUser.is_current_user ? ", incluida esta si entraste sin él" : ""}.
              </p>
            ) : (
              <Notice tone="warn">
                <strong>{mfaUser.name}</strong> ({mfaUser.email}) ingresará solo con su contraseña. Quien la consiga podrá ver y cambiar todas las empresas, así que debe ser larga y no usarse en otro sitio.
              </Notice>
            )}
            {mfaError && <Notice tone="warn">{mfaError}</Notice>}
            <Field label="Tu contraseña" required hint="Para confirmar que eres tú quien hace el cambio.">
              <input
                type="password"
                autoComplete="current-password"
                className={INPUT}
                value={mfaPassword}
                onChange={(e) => setMfaPassword(e.target.value)}
              />
            </Field>
          </form>
        </Modal>
      )}

      {toasts}
    </Screen>
  );
}
