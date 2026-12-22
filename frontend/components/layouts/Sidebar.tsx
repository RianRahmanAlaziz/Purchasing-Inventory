"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useSyncExternalStore } from "react";
import { Icon } from "@/components/ui/Icon";
import { visibleNavigation, workspaceHome } from "@/features/dashboard/constants/navigation";
import { useSession } from "@/features/auth/Session";

const heavyModules = new Set([
  "purchase-orders",
  "approvals",
  "orders",
  "goods-receipts",
  "invoices",
  "payments",
  "receipts",
  "items",
  "stock-movements",
  "inventory-transfers",
  "distributions",
  "assets",
]);

function subscribeMobile(change: () => void) {
  const media = window.matchMedia("(max-width: 760px)");
  media.addEventListener("change", change);
  return () => media.removeEventListener("change", change);
}

function isMobile() { return window.matchMedia("(max-width: 760px)").matches; }
function serverMobile() { return false; }

export function Sidebar({ open, close }: { open: boolean; close: () => void }) {
  const path = usePathname();
  const user = useSession();
  const groups = visibleNavigation(user);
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
    const focusable = () => Array.from(sidebar.current?.querySelectorAll<HTMLElement>('a[href],button:not([disabled])') ?? [])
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

  return <>
    <button className={"sidebar-overlay " + (open ? "visible" : "")} tabIndex={-1} aria-hidden={!mobile || !open} aria-label="Tutup navigasi" onClick={close} />
    <aside id="workspace-navigation" ref={sidebar} className={"sidebar " + (open ? "open" : "")} inert={mobile && !open}
      aria-hidden={mobile && !open ? true : undefined} role={mobile && open ? "dialog" : undefined}
      aria-modal={mobile && open ? true : undefined} aria-label="Navigasi utama">
      <Link href={workspaceHome(user)} className="brand" aria-label="RIS Purchasing">
        <span className="brand-mark"><Icon name="box" size={25} /></span><span className="brand-name"><strong>RIS</strong><small>Purchasing</small></span>
      </Link>
      <button type="button" className="button secondary mobile-menu sidebar-close" onClick={close}><Icon name="close" size={16} />Tutup menu</button>
      <nav>{groups.map(group => <div className="nav-group" key={group.title}><p>{group.title}</p>
        {group.items.map(item => {
          const active = path === "/" + item.slug;
          return (
            <Link
              onClick={close}
              aria-current={active ? "page" : undefined}
              className={"nav-link " + (active ? "active" : "")}
              prefetch={!heavyModules.has(item.slug)}
              href={"/" + item.slug} key={item.slug}>
              <Icon name={item.icon} size={18} solid={active} /><span>{item.name}</span>
            </Link>
          );
        })}
      </div>)}</nav>
      <div className="sidebar-bottom">
        <Link href="/profile" className={"nav-link " + (path === "/profile" ? "active" : "")} onClick={close}><Icon name="user-gear" size={18} solid={path === "/profile"} />Profil Saya</Link>
        <Link href="/help" className={"nav-link " + (path === "/help" ? "active" : "")} onClick={close}><Icon name="help" size={18} solid={path === "/help"} />Pusat Bantuan</Link>
        <div className="sidebar-foot"><small>RIS Purchasing © 2026</small></div>
      </div>
    </aside>
  </>;
}
