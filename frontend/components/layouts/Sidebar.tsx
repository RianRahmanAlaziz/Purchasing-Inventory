"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useSyncExternalStore } from "react";
import { Icon } from "@/components/ui/Icon";
import { visibleNavigation } from "@/features/dashboard/constants/navigation";
import { useSession } from "@/features/auth/Session";

import type { WorkspaceApp } from "@/features/workspace/catalog";
import { supportsOverview } from "@/features/workspace/overview-data";
import { Brand } from "./Brand";

function subscribeMobile(change: () => void) {
  const media = window.matchMedia("(max-width: 760px)");
  media.addEventListener("change", change);
  return () => media.removeEventListener("change", change);
}

function isMobile() { return window.matchMedia("(max-width: 760px)").matches; }
function serverMobile() { return false; }

export function Sidebar({ open, close, app, collapsed, toggle }: { open: boolean; close: () => void; app?: WorkspaceApp; collapsed: boolean; toggle: () => void }) {
  const path = usePathname();
  const user = useSession();
  const groups = app ? [{ title: app.name, items: app.links }] : visibleNavigation(user).filter(group => group.masterData);
  const sidebar = useRef<HTMLElement>(null);
  const mobile = useSyncExternalStore(subscribeMobile, isMobile, serverMobile);

  useEffect(() => {
    if (!mobile || !open) return;
    const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const main = document.querySelector<HTMLElement>(".main-shell");
    const previousInert = main?.inert ?? false;
    const previousOverflow = document.body.style.overflow;
    if (main) main.inert = true;
    document.body.style.overflow = "hidden";
    const focusable = () => Array.from(sidebar.current?.querySelectorAll<HTMLElement>('a[href],summary,button:not([disabled])') ?? [])
      .filter(element => element.getClientRects().length > 0);
    focusable()[0]?.focus();

    function keyDown(event: KeyboardEvent) {
      if (event.key === "Escape") { event.preventDefault(); close(); return; }
      if (event.key !== "Tab") return;
      const elements = focusable();
      const first = elements[0];
      const last = elements.at(-1);
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    }

    document.addEventListener("keydown", keyDown);
    return () => {
      document.removeEventListener("keydown", keyDown);
      if (main) main.inert = previousInert;
      document.body.style.overflow = previousOverflow;
      if (previousFocus?.isConnected) previousFocus.focus();
    };
  }, [mobile, open, close]);

  useEffect(() => {
    const group = sidebar.current?.querySelector<HTMLDetailsElement>('[aria-current="page"]')?.closest("details");
    if (group) group.open = true;
  }, [path]);

  return <>
    <button className={"sidebar-overlay " + (open ? "visible" : "")} tabIndex={-1} aria-hidden={!mobile || !open} aria-label="Tutup navigasi" onClick={close}/>
    <aside id="workspace-navigation" ref={sidebar} className={"sidebar " + (open ? "open" : "")} inert={mobile && !open}
      aria-hidden={mobile && !open ? true : undefined} role={mobile && open ? "dialog" : undefined}
      aria-modal={mobile && open ? true : undefined} aria-label="Navigasi utama">
      {app?.key === "purchasing" ? <Link href={app.href} className="brand" aria-label="RIS Purchasing"><span className="brand-mark"><Icon name="box" size={25}/></span><span className="brand-name"><strong>RIS</strong><small>Purchasing</small></span></Link> : <Brand/>}
      <button className="erp-collapse" onClick={toggle} aria-expanded={!collapsed} aria-label={collapsed ? "Perluas navigasi" : "Ciutkan navigasi"}><Icon name="menu" size={17}/></button>
      <button type="button" className="button secondary mobile-menu sidebar-close" onClick={close}><Icon name="close" size={16}/>Tutup menu</button>
      <nav>{app && supportsOverview(app, user) && <Link onClick={close} className={"nav-link " + (path === "/apps/" + app.key ? "active" : "")} aria-current={path === "/apps/" + app.key ? "page" : undefined} title="Overview" aria-label="Overview" href={"/apps/" + app.key}><Icon name="dashboard" size={18}/><span>Overview</span></Link>}{groups.map(group => <details open className="nav-group" key={group.title}><summary>{group.title}</summary>
        {group.items.map(item => {
          const active = path === "/" + item.slug;
          return <Link onClick={close} aria-current={active ? "page" : undefined} className={"nav-link " + (active ? "active" : "")}
            title={item.name} aria-label={item.name} href={"/" + item.slug} key={item.slug}><Icon name={item.icon} size={18} solid={active}/><span>{item.name}</span></Link>;
        })}
      </details>)}</nav>
      <div className="sidebar-bottom">
        <Link href="/profile" title="Profil Saya" aria-label="Profil Saya" className={"nav-link " + (path === "/profile" ? "active" : "")} onClick={close}><Icon name="user-gear" size={18} solid={path === "/profile"}/>Profil Saya</Link>
        <Link href="/help" title="Pusat Bantuan" aria-label="Pusat Bantuan" className={"nav-link " + (path === "/help" ? "active" : "")} onClick={close}><Icon name="help" size={18} solid={path === "/help"}/>Pusat Bantuan</Link>
      </div>
    </aside>
  </>;
}
