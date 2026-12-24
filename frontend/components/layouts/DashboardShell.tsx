"use client";

import { usePathname } from "next/navigation";
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import { Sidebar } from "./Sidebar";
import { TopNav } from "./TopNav";
import { CompaniesProvider } from "@/features/companies/hooks/useCompanies";
import { Session } from "@/features/auth/Session";
import { Catalog } from "@/features/workspace/Launcher";
import { activeApp, type WorkspaceApp } from "@/features/workspace/catalog";
import { navigation, canAccessModule } from "@/features/dashboard/constants/navigation";
import { operationalFetch } from "@/lib/availability";
import { brand } from "@/lib/brand";
import type { ApiUser } from "@/lib/api";
import "@/features/dashboard/novice-layout.css";

function subscribe(update: () => void) {
  window.addEventListener("storage", update);
  return () => window.removeEventListener("storage", update);
}

export function DashboardShell({ user, apps, copyrightYear, children }: {
  user: ApiUser; apps: WorkspaceApp[] | null; copyrightYear: number; children: React.ReactNode;
}) {
  const path = usePathname();
  // Next retains this layout during client navigation, even on pages without their own API calls.
  const previous = useRef(path);
  useEffect(() => {
    if (path === previous.current) return;
    previous.current = path;
    const controller = new AbortController();
    void operationalFetch("/api/auth/me", { signal: controller.signal, cache: "no-store" })
      .then(async response => {
        if (controller.signal.aborted) return;
        if (response.status === 401) { location.replace("/login"); return; }
        if (response.status === 403) { location.reload(); return; }
        if (!response.ok) return;
        const next = (await response.json()).data?.user as ApiUser | undefined;
        if (!controller.signal.aborted && (next?.id !== user.id ||
          next?.employee_id !== user.employee_id ||
          JSON.stringify(next?.permissions) !== JSON.stringify(user.permissions) ||
          JSON.stringify(next?.roles) !== JSON.stringify(user.roles))) location.reload();
      }).catch(() => { /* The active module handles its own network errors. */ });
    return () => controller.abort();
  }, [path, user]);
  const workspace = path === "/workspace";
  const app = activeApp(apps ?? [], path);
  const [open, setOpen] = useState(false);
  const close = useCallback(() => setOpen(false), []);
  const key = "erp.sidebar." + user.id + "." + (app?.key ?? "shared");
  const collapsed = useSyncExternalStore(subscribe, () => {
    try { return localStorage.getItem(key) === "1"; } catch { return false; }
  }, () => false);
  function toggle() {
    try {
      localStorage.setItem(key, collapsed ? "0" : "1");
      window.dispatchEvent(new Event("storage"));
    } catch { /* Storage can be disabled by browser policy. */ }
  }
  const currentModule = navigation.flatMap(group => group.items).find(item => "/" + item.slug === path);
  const denied = currentModule && !canAccessModule(user, currentModule.slug);
  const shell = <div className={"app-shell " + (workspace ? "erp-workspace" : "erp-internal" + (collapsed ? " erp-compact" : ""))}>
    {!workspace && <Sidebar open={open} close={close} app={app} collapsed={collapsed} toggle={toggle}/>}
    <div className="main-shell">
      <TopNav menuOpen={open} onMenu={() => setOpen(!open)} app={app} workspace={workspace}/>
      <main className="page-content">{denied ? <p role="alert">Anda tidak memiliki akses ke halaman ini.</p> : children}</main>
      <footer className="page-footer">{app?.key === "purchasing" ? <>© {copyrightYear} RIS Purchasing<span>v1.0.0</span></> : brand.footer}</footer>
    </div>
  </div>;
  return <Session value={user}><Catalog value={apps}>
    {workspace ? shell : <CompaniesProvider>{shell}</CompaniesProvider>}
  </Catalog></Session>;
}
