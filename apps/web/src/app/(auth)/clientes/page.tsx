import type { Metadata } from "next";
import LoginForm from "@/components/auth/LoginForm";

export const metadata: Metadata = { title: "Portal de clientes · IntelectaERP" };

/** Ingreso del portal de clientes. Entra cualquier cuenta y cada una va a lo suyo. */
export default function CustomerAccessPage() {
  const site = process.env.SITE_URL?.replace(/\/+$/, "") ?? "";
  return <LoginForm access="clientes" homeUrl={`${site}/`} plansUrl={`${site}/#precios`} />;
}
