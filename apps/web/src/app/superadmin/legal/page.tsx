import { Suspense } from "react";
import { LegalListView } from "@/components/superadmin/legal/LegalListView";

export default function LegalPage() {
  return <Suspense><LegalListView /></Suspense>;
}
