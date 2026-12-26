import type { Metadata } from "next";
import InstallApp from "@/components/auth/InstallApp";

const title = "Instala IntelectaERP en tu celular";
const description = "Ábrelo y toca «Instalar la app»: queda en tu pantalla de inicio.";
const image = "/brand/intelectaerp-app-512.png";

export const metadata: Metadata = {
  title: "Instalar la app · IntelectaERP",
  description,
  // Lo que se ve al mandar el enlace por WhatsApp.
  openGraph: { type: "website", siteName: "IntelectaERP", locale: "es_PE", title, description, images: [{ url: image, width: 512, height: 512 }] },
  twitter: { card: "summary", title, description, images: [image] },
};

/** El enlace que se manda para instalar la app: abre con o sin sesión. */
export default function InstallPage() {
  return <InstallApp />;
}
