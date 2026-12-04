import type { Metadata } from "next";
import "./landing.css";

export const metadata: Metadata = {
  title: "IntelectaERP · ERP para empresas de servicios en Perú",
  description:
    "Controle cada orden, cada hora y cada comprobante SUNAT en un solo sistema. Hecho para consultoras, ingenierías, integradores y empresas de mantenimiento.",
};

export default function MarketingLayout({ children }: { children: React.ReactNode }) {
  return <div className="marketing-scope">{children}</div>;
}
