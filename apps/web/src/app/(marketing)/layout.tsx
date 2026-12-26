import type { Metadata } from "next";
import { Libre_Franklin } from "next/font/google";
import "./landing.css";

/** Tipografía de las páginas públicas: se descarga al compilar y la sirve el propio sitio. */
const franklin = Libre_Franklin({ subsets: ["latin"], display: "swap", variable: "--font-franklin" });

export const metadata: Metadata = {
  title: "IntelectaERP · ERP para empresas de servicios en Perú",
  description:
    "Órdenes de trabajo, facturación, cobranza y contabilidad en un solo sistema, para consultoras, ingenierías, integradores y empresas de mantenimiento del Perú.",
};

export default function MarketingLayout({ children }: { children: React.ReactNode }) {
  return <div className={`marketing-scope ${franklin.variable}`}>{children}</div>;
}
