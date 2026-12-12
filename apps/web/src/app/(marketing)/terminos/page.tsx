import { LegalPage, legalMetadata } from "@/components/legal/LegalPage";

export const generateMetadata = () => legalMetadata("terminos");

export default function Page() {
  return <LegalPage page="terminos" />;
}
