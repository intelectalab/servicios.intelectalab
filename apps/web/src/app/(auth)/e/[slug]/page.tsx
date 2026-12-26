import type { Metadata } from "next";
import { headers } from "next/headers";
import { redirect } from "next/navigation";
import LoginForm from "@/components/auth/LoginForm";
import { fetchLoginBrand } from "@/lib/login-brand-server";
import { TENANT_HOST_HEADER } from "@/lib/tenant-host";

type Props = { params: Promise<{ slug: string }> };

/** La pestaña y el marcador llevan el nombre de la empresa. */
export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const brand = await fetchLoginBrand((await params).slug);
  return brand ? { title: `Ingresar · ${brand.name}` } : {};
}

/**
 * Ingreso con la marca de una empresa: /e/{nombre-corto}, y el de su subdominio (el proxy trae aquí
 * su /ingresar). Si el enlace no existe, es el ingreso general.
 */
export default async function CompanyLoginPage({ params }: Props) {
  const { slug } = await params;
  const site = process.env.SITE_URL?.replace(/\/+$/, "") ?? "";
  // La marca llega con la página: sin parpadeo de colores al cargar.
  const brand = await fetchLoginBrand(slug);
  // El enlace /e/… lleva a la dirección propia de la empresa cuando ya abre.
  if (brand?.url && !(await headers()).get(TENANT_HOST_HEADER)) redirect(`${brand.url}/ingresar`);
  return <LoginForm slug={slug.toLowerCase()} initialBrand={brand} homeUrl={`${site}/`} plansUrl={`${site}/#plans`} />;
}
