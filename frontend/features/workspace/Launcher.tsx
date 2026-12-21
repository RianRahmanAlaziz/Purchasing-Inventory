"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { createContext, useContext, useEffect, useRef, useState } from "react";
import { Icon } from "@/components/ui/Icon";
import { useSession } from "@/features/auth/Session";
import { visibleNavigation } from "@/features/dashboard/constants/navigation";
import { activeApp, type WorkspaceApp } from "./catalog";

export const Catalog = createContext<WorkspaceApp[] | null>(null);

function Apps({ close }: { close?: () => void }) {
  const apps = useContext(Catalog);
  const path = usePathname();
  const [query, setQuery] = useState("");
  const current = activeApp(apps ?? [], path);
  const matches = apps?.filter(app => (app.name + " " + app.description).toLowerCase().includes(query.trim().toLowerCase()));
  if (!matches) return <p role="alert">Katalog belum tersedia. <button onClick={() => location.reload()}>Muat ulang</button></p>;
  return <>
    <label className="erp-search"><Icon name="search" size={18}/>
      <input type="search" placeholder="Cari aplikasi…" aria-label="Cari aplikasi" value={query} onChange={e => setQuery(e.target.value)}/>
    </label>
    {!matches.length && <p role="status">{apps?.length ? "Tidak ada aplikasi yang cocok." : "Belum ada aplikasi yang dapat Anda buka."}</p>}
    <div className="erp-grid">{matches.map(app =>
      <Link key={app.key} href={app.href} className="erp-card" onClick={close} aria-current={current === app ? "true" : undefined}>
        <span className="erp-glyph" style={{color:app.color,background:app.color+"12"}}><Icon name={app.icon} size={24}/></span>
        <strong>{app.name}</strong><small>{app.description}</small>
        <Icon name={current === app ? "check" : "arrow"} size={17}/>
      </Link>)}</div>
  </>;
}

export function Switcher() {
  const dialog = useRef<HTMLDialogElement>(null);
  const [open, setOpen] = useState(false);
  useEffect(() => { if (open) dialog.current?.querySelector("input")?.focus(); }, [open]);
  function close() { dialog.current?.close(); }
  return <>
    <button className="erp-switch" aria-label="Buka aplikasi" title="Aplikasi" aria-haspopup="dialog"
      onClick={() => { setOpen(true); dialog.current?.showModal(); }}><Icon name="grid"/></button>
    <dialog ref={dialog} className="erp-dialog" aria-label="Pilih aplikasi" onClose={() => setOpen(false)}
      onClick={event => { if (event.target === dialog.current) close(); }}>
      <section>
        <header><Link href="/workspace" onClick={close}>Semua aplikasi</Link>
          <button aria-label="Tutup" onClick={close}><Icon name="close"/></button></header>
        {open && <Apps close={close}/>}
      </section>
    </dialog>
  </>;
}

export function Launcher({ date }: { date: string }) {
  const user = useSession();
  const shared = visibleNavigation(user).find(group => group.masterData);
  return <div className="erp-home">
    <span className="erp-date">{date}</span>
    <h1>Selamat datang, {user.name}.</h1>
    <p>Pilih aplikasi untuk memulai pekerjaan Anda.</p>
    <Apps/>
    {shared && <nav className="erp-shared" aria-label="Master data"><strong>Master data</strong>
      {shared.items.map(item => <Link href={"/"+item.slug} key={item.slug}>{item.name}</Link>)}</nav>}
  </div>;
}

export function AppHome() {
  const app = activeApp(useContext(Catalog) ?? [], usePathname());
  if (!app) return <p>Aplikasi tidak tersedia. <Link href="/workspace">Kembali ke workspace</Link></p>;
  return <div className="erp-home">
    <h1>{app.name}</h1><p>{app.description}</p>
    <div className="erp-grid">{app.links.map(item => <Link className="erp-card" href={"/"+item.slug} key={item.slug}>
      <span className="erp-glyph" style={{color:app.color,background:app.color+"12"}}><Icon name={item.icon}/></span>
      <strong>{item.name}</strong><Icon name="arrow" size={17}/>
    </Link>)}</div>
  </div>;
}
