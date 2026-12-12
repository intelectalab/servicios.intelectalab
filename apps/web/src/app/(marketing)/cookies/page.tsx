import { LegalPage, legalMetadata } from "@/components/legal/LegalPage";

export const generateMetadata = () => legalMetadata("cookies");

export default function Page() {
  return <LegalPage page="cookies" />;
}
