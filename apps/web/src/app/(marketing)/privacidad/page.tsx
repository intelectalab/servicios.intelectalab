import { LegalPage, legalMetadata } from "@/components/legal/LegalPage";

export const generateMetadata = () => legalMetadata("privacidad");

export default function Page() {
  return <LegalPage page="privacidad" />;
}
