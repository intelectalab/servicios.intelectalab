"use client";

import { useMemo } from "react";
import { HelpCenter } from "@/components/help/HelpCenter";
import { useAccess } from "@/lib/access-context";
import { TENANT_MANUAL } from "@/lib/help";

export default function HelpPage() {
  const { permissions, modules, modulesOff, loading } = useAccess();
  const access = useMemo(() => ({ permissions, modules: modules ?? [], modulesOff }), [permissions, modules, modulesOff]);
  if (loading) return <div className="h-64 animate-pulse rounded-xl bg-[var(--app-surface-muted)]" aria-busy="true" />;
  return <HelpCenter manual={TENANT_MANUAL} access={access} brand="tenant" />;
}
