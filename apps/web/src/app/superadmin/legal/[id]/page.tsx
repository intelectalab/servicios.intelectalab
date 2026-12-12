import { LegalEditor } from "@/components/superadmin/legal/LegalEditor";

export default async function LegalVersionPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  return <LegalEditor id={id} />;
}
