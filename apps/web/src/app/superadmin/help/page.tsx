"use client";

import { HelpCenter } from "@/components/help/HelpCenter";
import { CONSOLE_MANUAL } from "@/lib/help";

const ACCESS = { modules: null, permissions: null };

export default function SuperAdminHelpPage() {
  return <HelpCenter manual={CONSOLE_MANUAL} access={ACCESS} brand="platform" />;
}
