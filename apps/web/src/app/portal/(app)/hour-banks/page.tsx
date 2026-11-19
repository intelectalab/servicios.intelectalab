"use client";

import { SectionGuard } from "@/components/portal/PortalShell";
import { PortalHourBanks } from "@/components/portal/PortalHourBanks";

export default function PortalHourBanksPage() {
  return <SectionGuard section="services"><PortalHourBanks /></SectionGuard>;
}
