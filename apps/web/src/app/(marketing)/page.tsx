import { fetchLandingContent } from "@/lib/blog-server";
import { LandingPage } from "./LandingPage";

/** La landing llega con lo publicado desde la consola (Modificar Landing): sin textos que cambian al cargar. */
export default async function MarketingPage() {
  return <LandingPage initial={await fetchLandingContent()} />;
}
