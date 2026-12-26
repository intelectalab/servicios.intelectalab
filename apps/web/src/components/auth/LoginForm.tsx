"use client";

import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { motion } from "framer-motion";
import { Eye, EyeOff, Loader2, Users, Check } from "lucide-react";
import AuthShell, { item, authLabel, authInput, authInputIcon, authButton, authGhostButton, BRAND } from "./AuthShell";
import { startSession } from "@/lib/auth";
import { rememberLoginCompany, useLoginBrand, withCompany, type LoginBrand } from "@/lib/login-brand";

type LoginResponse = {
  token?: string;
  user?: { is_super_admin?: boolean; portal?: boolean };
  mfa_required?: boolean;
  /** Ingresó por la dirección general y su empresa tiene la suya: ahí se termina de entrar. */
  redirect?: string;
  mfa_token?: string;
  message?: string;
  errors?: Record<string, string[]>;
};

async function postJson(path: string, body: unknown): Promise<LoginResponse> {
  const base = process.env.NEXT_PUBLIC_API_URL ?? "";
  const res = await fetch(`${base}${path}`, {
    method: "POST",
    // La API responde con la cookie HttpOnly de la sesión: el navegador la guarda.
    credentials: "include",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify(body),
  });

  const data: LoginResponse = await res.json();

  if (!res.ok) {
    const firstError = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
    throw new Error(firstError || data?.message || "No se pudo iniciar sesión.");
  }

  return data;
}

/** Textos de cada página de ingreso: general (/login), empresas, portal de clientes y consola. */
export type LoginAccess = "general" | "empresa" | "clientes" | "consola";

const ACCESS_TEXT: Record<LoginAccess, { title: string; subtitle: string; placeholder: string }> = {
  general: { title: "Iniciar sesión", subtitle: "Bienvenido(a). Ingrese sus credenciales.", placeholder: "nombre@empresa.pe" },
  empresa: { title: "Ingresar a mi empresa", subtitle: "Para los equipos que trabajan en el sistema.", placeholder: "nombre@empresa.pe" },
  clientes: { title: "Portal de clientes", subtitle: "Revise sus cotizaciones, servicios, facturas y pagos.", placeholder: "nombre@correo.com" },
  consola: { title: "Consola de la plataforma", subtitle: "Acceso del equipo que administra la plataforma.", placeholder: "nombre@intelectaerp.com" },
};

const linkClass = "font-medium text-[color:var(--p-brand-text)] hover:underline";

export default function LoginForm({
  homeUrl = "/", plansUrl = "/#plans", slug = null, initialBrand, access = "general",
}: {
  /** Qué página de ingreso es: cambia el título, el texto y los enlaces del pie. Entra cualquier cuenta. */
  access?: LoginAccess;
  homeUrl?: string;
  plansUrl?: string;
  /** Enlace de la empresa (/e/{slug}): la pantalla sale con su marca. */
  slug?: string | null;
  /** Marca ya consultada por el servidor web (null = no hay); sin ella se consulta en el navegador. */
  initialBrand?: LoginBrand | null;
}) {
  const router = useRouter();
  const { brand, ready } = useLoginBrand(slug, initialBrand);
  // Con marca: sin "Volver al inicio" ni "Ver planes" (son de la página del SaaS).
  const company = brand?.slug ?? null;
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [remember, setRemember] = useState(true);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  // Segundo paso: solo cuando el usuario tiene mfa_enabled.
  const [mfaToken, setMfaToken] = useState<string | null>(null);
  const [code, setCode] = useState("");

  // El enlace /e/… lleva a la dirección propia de la empresa, si ya abre (lo normal es que ya lo haya
  // hecho el servidor; esto cubre cuando la API no le respondió a tiempo).
  const ownUrl = brand?.url;
  useEffect(() => {
    if (ownUrl && window.location.pathname.startsWith("/e/")) window.location.replace(`${ownUrl}/ingresar`);
  }, [ownUrl]);

  // Viene de la dirección general con la contraseña ya validada: su correo llega puesto (tras el «#»).
  const [arrived, setArrived] = useState(false);
  useEffect(() => {
    const value = new URLSearchParams(window.location.hash.slice(1)).get("correo");
    if (!value) return;
    window.history.replaceState(null, "", window.location.pathname + window.location.search);
    // eslint-disable-next-line react-hooks/set-state-in-effect -- solo el navegador conoce lo que va tras el «#»
    setEmail(value);
    setArrived(true);
    document.getElementById("password")?.focus();
  }, []);

  function finishLogin(data: LoginResponse) {
    if (!data.token) throw new Error("No se pudo iniciar sesión.");

    startSession(data.user?.is_super_admin ? "platform" : data.user?.portal ? "portal" : "tenant", remember);
    // Entró por el enlace de su empresa: al salir vuelve ahí (la consola de la plataforma, no).
    rememberLoginCompany(data.user?.is_super_admin ? null : company);
    // Cada cuenta a su consola: plataforma, portal de clientes o el sistema de la empresa.
    if (data.user?.is_super_admin) {
      router.push("/superadmin/dashboard");
    } else if (data.user?.portal) {
      router.push("/portal");
    } else {
      router.push("/dashboard");
    }
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError("");
    setLoading(true);

    try {
      const data = await postJson("/v1/login", { email, password, remember });

      if (data.redirect) {
        window.location.href = data.redirect;
        return;
      }

      if (data.mfa_required && data.mfa_token) {
        setMfaToken(data.mfa_token);
        setCode("");
        return;
      }

      finishLogin(data);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Ocurrió un error. Intenta de nuevo.");
    } finally {
      setLoading(false);
    }
  }

  async function handleVerify(e: FormEvent) {
    e.preventDefault();
    setError("");
    setLoading(true);

    try {
      finishLogin(await postJson("/v1/login/mfa", { mfa_token: mfaToken, code }));
    } catch (err) {
      setError(err instanceof Error ? err.message : "Ocurrió un error. Intenta de nuevo.");
    } finally {
      setLoading(false);
    }
  }

  function backToLogin() {
    setMfaToken(null);
    setCode("");
    setPassword("");
    setError("");
  }

  const errorBox = error && (
    <motion.div
      initial={{ opacity: 0, height: 0 }}
      animate={{ opacity: 1, height: "auto" }}
      role="alert"
      className="rounded-md border border-[#D93A40]/25 bg-[var(--p-danger-soft)] px-3 py-2.5 text-[13px] text-[color:var(--p-danger-strong-text)]"
    >
      {error}
    </motion.div>
  );

  if (mfaToken) {
    return (
      <AuthShell
        key="mfa"
        brand={brand}
        title="Verificación en dos pasos"
        subtitle={
          <>
            Ingrese el código de 6 dígitos que enviamos a <strong className="app-text">{email}</strong>.
          </>
        }
      >
        <form onSubmit={handleVerify} noValidate className="grid gap-3.5">
          <motion.div variants={item}>
            <label htmlFor="code" className={authLabel}>
              Código de verificación
            </label>
            <input
              id="code"
              inputMode="numeric"
              maxLength={6}
              autoComplete="one-time-code"
              autoFocus
              required
              placeholder="••••••"
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))}
              className={`${authInput} !pr-3 text-center !text-[20px] font-semibold tracking-[0.6em]`}
            />
          </motion.div>

          {errorBox}

          <motion.button
            variants={item}
            type="submit"
            disabled={loading || code.length !== 6}
            aria-busy={loading}
            className={authButton}
          >
            {loading ? (
              <>
                <Loader2 size={16} className="animate-spin" />
                Verificando…
              </>
            ) : (
              "Verificar"
            )}
          </motion.button>
          <motion.button variants={item} type="button" onClick={backToLogin} className={authGhostButton}>
            Volver
          </motion.button>
        </form>
      </AuthShell>
    );
  }

  return (
    <AuthShell
      key="login"
      brand={brand}
      pending={!ready}
      title={company ? ACCESS_TEXT.general.title : ACCESS_TEXT[access].title}
      subtitle={company ? ACCESS_TEXT.general.subtitle : ACCESS_TEXT[access].subtitle}
      back={company || !ready ? undefined : { href: homeUrl, label: "Volver al inicio" }}
      footer={
        access === "consola" && !company ? undefined : access === "clientes" && !company ? (
          <>
            ¿Lo invitaron al portal?{" "}
            <a href="/portal/activate" className={linkClass}>Activar mi acceso</a>
            <span className="mt-1.5 block">
              ¿Trabaja en una empresa que usa el sistema?{" "}
              <a href="/ingresar" className={linkClass}>Ingresar a mi empresa</a>
            </span>
          </>
        ) : access === "empresa" && !company ? (
          <>
            {ready && (
              <>
                ¿Aún no tiene cuenta?{" "}
                <a href={plansUrl} className={linkClass}>Ver planes</a>
              </>
            )}
            <span className="mt-1.5 block">
              ¿Es cliente de una empresa?{" "}
              <a href="/clientes" className={linkClass}>Portal de clientes</a>
            </span>
          </>
        ) : (
        <>
          {!company && ready && (
            <>
              ¿Aún no tiene cuenta?{" "}
              <a href={plansUrl} className="font-medium text-[color:var(--p-brand-text)] hover:underline">
                Ver planes
              </a>
            </>
          )}
          <span className={company ? "block" : "mt-1.5 block"}>
            ¿Lo invitaron al portal de clientes?{" "}
            <a href={withCompany("/portal/activate", company)} className="font-medium text-[color:var(--p-brand-text)] hover:underline">
              Activar mi acceso
            </a>
          </span>
        </>
        )
      }
    >
      <form onSubmit={handleSubmit} noValidate className="grid gap-3.5">
        {arrived && (
          <motion.p variants={item} className="rounded-md bg-[var(--p-brand-soft)] px-3 py-2.5 text-[13px] text-[color:var(--p-brand-text)]">
            Esta es la dirección de su empresa. Guárdela y escriba su contraseña para entrar.
          </motion.p>
        )}
        <motion.div variants={item}>
          <label htmlFor="email" className={authLabel}>
            Usuario (correo)
          </label>
          <div className="relative">
            <input
              id="email"
              type="email"
              required
              autoComplete="username"
              placeholder={company ? ACCESS_TEXT.general.placeholder : ACCESS_TEXT[access].placeholder}
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className={authInput}
            />
            <Users size={17} className={authInputIcon} />
          </div>
        </motion.div>

        <motion.div variants={item}>
          <label htmlFor="password" className={authLabel}>
            Contraseña
          </label>
          <div className="relative">
            <input
              id="password"
              type={showPassword ? "text" : "password"}
              required
              autoComplete="current-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className={authInput}
            />
            <button
              type="button"
              onClick={() => setShowPassword((s) => !s)}
              aria-label={showPassword ? "Ocultar contraseña" : "Mostrar contraseña"}
              className="absolute right-1 top-1/2 flex h-[34px] w-[34px] -translate-y-1/2 items-center justify-center rounded-md text-[#8A93A3] transition-colors hover:text-[color:var(--app-text)]"
            >
              {showPassword ? <EyeOff size={17} /> : <Eye size={17} />}
            </button>
          </div>
        </motion.div>

        <motion.div variants={item} className="flex flex-wrap items-center justify-between gap-2.5 text-[12.5px]">
          <button
            type="button"
            role="checkbox"
            aria-checked={remember}
            onClick={() => setRemember((r) => !r)}
            className="flex items-center gap-2"
          >
            <span
              className="flex h-4 w-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors"
              style={{
                borderColor: remember ? `var(--p-accent, ${BRAND})` : "var(--p-field-border)",
                backgroundColor: remember ? `var(--p-accent, ${BRAND})` : "transparent",
              }}
            >
              {remember && <Check size={12} color="#fff" strokeWidth={3} />}
            </span>
            <span className="app-muted">Recordarme</span>
          </button>
          <a href={withCompany("/forgot-password", company)} className="font-medium text-[color:var(--p-brand-text)] hover:underline">
            ¿Olvidó su contraseña?
          </a>
        </motion.div>

        {errorBox}

        <motion.button
          variants={item}
          type="submit"
          disabled={loading}
          aria-busy={loading}
          className={authButton}
        >
          {loading ? (
            <>
              <Loader2 size={16} className="animate-spin" />
              Ingresando…
            </>
          ) : (
            "Ingresar"
          )}
        </motion.button>
      </form>
    </AuthShell>
  );
}
