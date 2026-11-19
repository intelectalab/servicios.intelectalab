"use client";

import { SectionGuard } from "@/components/portal/PortalShell";
import { PortalProjects } from "@/components/portal/PortalProjects";

export default function PortalProjectsPage() {
  return <SectionGuard section="projects"><PortalProjects /></SectionGuard>;
}
