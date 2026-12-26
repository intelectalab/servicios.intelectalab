"use client";

import { useEffect, type ReactNode } from "react";
import { CheckCircle2, Download, EllipsisVertical, Menu, Share, SquarePlus } from "lucide-react";
import AuthShell, { authButton, authGhostButton } from "@/components/auth/AuthShell";
import { useInstallApp, type InstallDevice } from "@/lib/install-app";

const ICON = "inline align-[-3px] text-[color:var(--p-brand-text)]";

function Steps({ title, steps }: { title: string; steps: ReactNode[] }) {
  return (
    <div className="app-surface-muted app-border rounded-md border p-4">
      <p className="app-text text-[14px] font-semibold">{title}</p>
      <ol className="app-text mt-3 grid gap-3 text-[14px]">
        {steps.map((step, i) => (
          <li key={i} className="flex gap-2.5">
            <span className="grid h-[22px] w-[22px] shrink-0 place-items-center rounded-full bg-[var(--p-accent)] text-[12px] font-semibold text-[color:var(--p-on-accent)]">{i + 1}</span>
            <span className="leading-[1.55]">{step}</span>
          </li>
        ))}
      </ol>
    </div>
  );
}

/** Pasos a mano según el navegador: el iPhone y algunos Android no ofrecen el botón de instalar. */
function DeviceSteps({ device }: { device: InstallDevice }) {
  switch (device) {
    case "ios-safari":
      return <Steps title="En el iPhone o iPad (Safari)" steps={[
        <>Toca <Share size={15} aria-hidden="true" className={ICON} /> <b>Compartir</b>.</>,
        <>Baja y elige <SquarePlus size={15} aria-hidden="true" className={ICON} /> <b>Agregar a inicio</b>.</>,
        <>Toca <b>Agregar</b>. El ícono de IntelectaERP queda en tu pantalla de inicio.</>,
      ]} />;
    case "ios-other":
      return <Steps title="En el iPhone o iPad" steps={[
        <>Copia este enlace y ábrelo en <b>Safari</b>.</>,
        <>En Safari toca <Share size={15} aria-hidden="true" className={ICON} /> <b>Compartir</b> y elige <b>Agregar a inicio</b>.</>,
      ]} />;
    case "samsung":
      return <Steps title="En Samsung Internet" steps={[
        <>Toca el menú <Menu size={15} aria-hidden="true" className={ICON} />, abajo a la derecha.</>,
        <>Elige <b>Agregar página a</b> y luego <b>Pantalla de inicio</b>.</>,
        <>Confirma con <b>Agregar</b>.</>,
      ]} />;
    case "android-chrome":
      return <Steps title="En Chrome (Android)" steps={[
        <>Toca el menú <EllipsisVertical size={15} aria-hidden="true" className={ICON} />, arriba a la derecha.</>,
        <>Elige <b>Instalar app</b> o <b>Agregar a la pantalla principal</b>.</>,
        <>Confirma con <b>Instalar</b>.</>,
      ]} />;
    case "android-other":
      return <Steps title="En este navegador" steps={[
        <>Abre este enlace en <b>Chrome</b>.</>,
        <>En Chrome toca <EllipsisVertical size={15} aria-hidden="true" className={ICON} /> y elige <b>Instalar app</b>.</>,
      ]} />;
    default:
      return <Steps title="En la computadora (Chrome o Edge)" steps={[
        <>Busca el ícono <Download size={15} aria-hidden="true" className={ICON} /> al final de la barra de direcciones.</>,
        <>O abre el menú del navegador y elige <b>Instalar IntelectaERP</b>.</>,
      ]} />;
  }
}

/** /instalar: el enlace que se manda para poner la app en el celular. Botón si el navegador lo permite y, si no, los pasos. */
export default function InstallApp() {
  const { canPrompt, installed, standalone, device, install } = useInstallApp();
  const done = standalone || installed;

  useEffect(() => {
    // Mismo archivo que usan la app del técnico y el portal: algunos navegadores lo exigen para instalar.
    if (process.env.NODE_ENV === "production" && "serviceWorker" in navigator) {
      navigator.serviceWorker.register("/sw.js", { scope: "/", updateViaCache: "none" }).catch(() => undefined);
    }
  }, []);

  return (
    <AuthShell
      title={standalone ? "Ya estás en la app" : installed ? "IntelectaERP ya se instaló" : "Instala IntelectaERP"}
      subtitle={standalone ? "Entra directo a tu cuenta." : installed ? "Cierra el navegador y ábrela desde su ícono, en tu pantalla de inicio." : "Queda como una app en tu celular o computadora y se abre con un toque."}
      footer={!done && <>¿Eres cliente de una empresa? Entra a <a href="/clientes" className="font-medium text-[color:var(--p-brand-text)] hover:underline">tu portal</a> e instálalo desde ahí.</>}
    >
      <div className="grid gap-4">
        {done ? (
          <>
            {installed && !standalone && (
              <p role="status" className="app-text flex items-center gap-2.5 text-[14px]">
                <CheckCircle2 size={19} aria-hidden="true" className="shrink-0 text-[color:var(--p-success-text)]" /> Instalación terminada.
              </p>
            )}
            <a href="/ingresar" className={standalone ? authButton : authGhostButton}>{standalone ? "Ingresar" : "Seguir en el navegador"}</a>
          </>
        ) : (
          <>
            {canPrompt ? (
              <button type="button" onClick={() => void install()} className={authButton}>
                <Download size={17} aria-hidden="true" /> Instalar la app
              </button>
            ) : device && <DeviceSteps device={device} />}
            <a href="/ingresar" className={authGhostButton}>Seguir en el navegador</a>
          </>
        )}
      </div>
    </AuthShell>
  );
}
