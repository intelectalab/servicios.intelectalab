import type { Metadata } from "next";
import LoginForm from "@/components/auth/LoginForm";

// La consola no se anuncia: fuera de los buscadores.
export const metadata: Metadata = { title: "Consola · IntelectaERP", robots: { index: false, follow: false } };

/** Ingreso de la consola de la plataforma (superadmin). */
export default function PlatformAccessPage() {
  const site = process.env.SITE_URL?.replace(/\/+$/, "") ?? "";
  return <LoginForm access="consola" homeUrl={`${site}/`} plansUrl={`${site}/#precios`} />;
}
