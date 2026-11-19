"use client";

import { useParams } from "next/navigation";
import { SectionGuard } from "@/components/portal/PortalShell";
import { PortalProjectDetail } from "@/components/portal/PortalProjects";

export default function PortalProjectPage() {
  const { id } = useParams<{ id: string }>();
  return <SectionGuard section="projects"><PortalProjectDetail id={id} /></SectionGuard>;
}
