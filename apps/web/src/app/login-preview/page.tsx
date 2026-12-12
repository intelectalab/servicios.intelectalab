"use client";

import { useEffect, useState } from "react";
import { Eye, Lock, Mail } from "lucide-react";
import AuthShell, { authButton, authInput, authInputIcon, authLabel } from "@/components/auth/AuthShell";
import type { LoginBrand } from "@/lib/login-brand";

/**
 * Vista previa de la página de ingreso (Configuración → Página de ingreso). Se abre dentro de un
 * marco de esa pantalla, que le manda la marca del formulario aún sin guardar; dibuja la misma
 * pantalla con un formulario de muestra que no envía nada. Solo para sesiones del sistema (proxy.ts)
 * y solo acepta mensajes de la página que la contiene, del mismo origen.
 */
export default function LoginPreviewPage() {
  const [brand, setBrand] = useState<LoginBrand | null>(null);

  useEffect(() => {
    function onMessage(event: MessageEvent) {
      if (event.origin !== window.location.origin || event.source !== window.parent) return;
      const data = event.data as { type?: string; brand?: LoginBrand };
      if (data?.type === "login-preview" && data.brand) setBrand(data.brand);
    }
    window.addEventListener("message", onMessage);
    // Avisa que está lista: la pantalla de Configuración le manda la marca.
    if (window.parent !== window) window.parent.postMessage({ type: "login-preview-ready" }, window.location.origin);
    return () => window.removeEventListener("message", onMessage);
  }, []);

  return (
    <AuthShell title="Iniciar sesión" subtitle="Ingresa con tu correo y tu contraseña." brand={brand} pending={!brand} preview>
      <div className="grid gap-3.5" aria-label="Formulario de muestra">
        <div>
          <span className={authLabel}>Correo</span>
          <div className="relative">
            <input className={authInput} placeholder="usuario@empresa.pe" readOnly tabIndex={-1} />
            <Mail size={17} className={authInputIcon} aria-hidden="true" />
          </div>
        </div>
        <div>
          <span className={authLabel}>Contraseña</span>
          <div className="relative">
            <input className={authInput} type="password" value="contrasena" readOnly tabIndex={-1} />
            <Eye size={17} className={authInputIcon} aria-hidden="true" />
          </div>
        </div>
        <button type="button" className={authButton} tabIndex={-1}>
          <Lock size={16} aria-hidden="true" />
          Ingresar
        </button>
      </div>
    </AuthShell>
  );
}
