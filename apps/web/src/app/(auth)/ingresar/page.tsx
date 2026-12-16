import type { Metadata } from "next";
import LoginForm from "@/components/auth/LoginForm";

export const metadata: Metadata = { title: "Ingresar a mi empresa · IntelectaERP" };

/** Ingreso de los equipos de las empresas. Entra cualquier cuenta y cada una va a lo suyo. */
export default function CompanyAccessPage() {
  const site = process.env.SITE_URL?.replace(/\/+$/, "") ?? "";
  return <LoginForm access="empresa" homeUrl={`${site}/`} plansUrl={`${site}/#precios`} />;
}
