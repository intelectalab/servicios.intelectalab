import type { Metadata, Viewport } from "next";
import PortalShell from "@/components/portal/PortalShell";

export const metadata: Metadata = {
  title: "Portal del Cliente",
  description: "Portal de autoservicio para clientes: servicios, proyectos, comprobantes y soporte.",
  manifest: "/portal/manifest.webmanifest",
  appleWebApp: {
    capable: true,
    statusBarStyle: "default",
    title: "Portal Clientes",
  },
  icons: {
    icon: "/brand/intelectaerp-app-192.png",
    apple: "/brand/intelectaerp-app-192.png",
  },
};

export const viewport: Viewport = {
  themeColor: "#1B8FC9",
  width: "device-width",
  initialScale: 1,
  maximumScale: 1,
  userScalable: false,
};

export default function PortalLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return <PortalShell>{children}</PortalShell>;
}
