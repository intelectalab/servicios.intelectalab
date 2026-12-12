import { LegalPage, legalMetadata } from "@/components/legal/LegalPage";

export const generateMetadata = () => legalMetadata("nivel-de-servicio");

export default function Page() {
  return <LegalPage page="nivel-de-servicio" />;
}
