"use client";

import Link from "next/link";
import { redirect, usePathname } from "next/navigation";
import { createContext, useContext, useEffect, useRef, useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { useSession } from "@/features/auth/Session";
import { visibleNavigation } from "@/features/dashboard/constants/navigation";
import { activeApp, type WorkspaceApp } from "./catalog";
import { ModuleOverview } from "./ModuleOverview";
import { supportsOverview } from "./overview-data";
import type { ReactNode } from "react";

export const Catalog = createContext<WorkspaceApp[] | null>(null);

function Apps({ close }: { close?: () => void }) {
  const apps = useContext(Catalog);
  const path = usePathname();
  const [query, setQuery] = useState("");
  const current = activeApp(apps ?? [], path);
  const matches = apps?.filter(app => (app.name + " " + app.description).toLowerCase().includes(query.trim().toLowerCase()));
  if (!matches) return <p role="alert">Katalog belum tersedia. <button onClick={() => location.reload()}>Muat ulang</button></p>;
  return (
    <>
      <label className="erp-search erp-app-search">
        <Icon name="search" size={18} />
        <input
          type="search"
          placeholder="Cari aplikasi…"
          aria-label="Cari aplikasi"
          value={query}
          onChange={e => setQuery(e.target.value)} />
      </label>
      {!matches.length &&
        <p className="erp-app-empty" role="status">
          {apps?.length ? "Tidak ada aplikasi yang cocok." : "Belum ada aplikasi yang dapat Anda buka."}
        </p>
      }
      <div className="erp-app-grid">
        {matches.map(app =>
          <Link
            key={app.key}
            href={app.href}
            className="erp-app-tile"
            title={app.description}
            onClick={close}
            aria-current={current === app ? "true" : undefined}>
            <span className="erp-app-icon" style={{ color: app.color }}><Icon name={app.icon} size={40} /></span>
            <span className="erp-app-label">{app.name}</span>
          </Link>)}</div>
    </>
  );
}

export function Switcher() {
  const dialog = useRef<HTMLDialogElement>(null);
  const [open, setOpen] = useState(false);
  useEffect(() => { if (open) dialog.current?.querySelector("input")?.focus(); }, [open]);
  function close() { dialog.current?.close(); }
  return (
    <>
      <button
        className="erp-switch"
        aria-label="Buka aplikasi"
        title="Aplikasi"
        aria-haspopup="dialog"
        onClick={() => { setOpen(true); dialog.current?.showModal(); }}>
        <Icon name="grid" />
      </button>
      <dialog
        ref={dialog}
        className="erp-dialog"
        aria-label="Pilih aplikasi"
        onClose={() => setOpen(false)}
        onClick={event => { if (event.target === dialog.current) close(); }}>
        <section>
          <header>
            <Link href="/workspace" onClick={close}>Semua aplikasi</Link>
            <button aria-label="Tutup" onClick={close}><Icon name="close" /></button>
          </header>
          {open && <Apps close={close} />}
        </section>
      </dialog>
    </>
  );
}

export function Launcher({ date }: { date: ReactNode }) {
  const user = useSession();
  const shared = visibleNavigation(user).find(group => group.masterData);
  return (
    <div className="erp-home erp-launcher">
      <header className="erp-welcome"><span className="erp-date">{date}</span>
        <h1>Selamat datang, {user.name}.</h1>
        <p>Pilih aplikasi untuk memulai pekerjaan Anda.</p></header>
      <Apps />
      {shared &&
        <nav className="erp-shared erp-master-shortcuts" aria-label="Master data"><strong>Master data</strong>
          <div className="erp-app-grid erp-shortcut-grid">
            {shared.items.map(item =>
              <Link className="erp-app-tile" href={"/" + item.slug} key={item.slug}>
                <span className="erp-app-icon"><Icon name={item.icon} size={24} /></span>
                <span className="erp-app-label">{item.name}</span>
              </Link>
            )}
          </div>
        </nav>}
    </div>
  );
}

export function AppHome() {
  const app = activeApp(useContext(Catalog) ?? [], usePathname());
  const user = useSession();
  if (!app) return <p>Aplikasi tidak tersedia. <Link href="/workspace">Kembali ke workspace</Link></p>;
  if (supportsOverview(app, user)) return <ModuleOverview key={app.key} app={app}/>;
  const destination = app.links[0];
  if (destination) redirect("/" + destination.slug);
  return <p>Tidak ada halaman yang dapat Anda buka. <Link href="/workspace">Kembali ke workspace</Link></p>;
}
