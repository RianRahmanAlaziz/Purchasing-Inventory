"use client";

import { useEffect, useRef, useState, useSyncExternalStore } from "react";
import { currentOutage, onOutage, retryDelay } from "@/lib/availability";
import { brand } from "@/lib/brand";
import { Icon } from "@/components/ui/Icon";

export function AvailabilityGuard() {
  const delay = useSyncExternalStore(onOutage, currentOutage, () => null);
  return delay === null ? null : <Maintenance delay={delay} overlay />;
}

export function Maintenance({ delay = 0, overlay = false }: { delay?: number; overlay?: boolean }) {
  const modal = useRef<HTMLDialogElement>(null);
  const checkNow = useRef<() => void>(() => { });
  const [checking, setChecking] = useState(false);
  const [blocked, setBlocked] = useState(delay > 0);
  const [last, setLast] = useState("");
  const [status, setStatus] = useState("Pemeriksaan otomatis aktif");

  useEffect(() => {
    const dialog = modal.current;
    dialog?.showModal();
    let timer: ReturnType<typeof setTimeout>;
    let unlock: ReturnType<typeof setTimeout>;
    let backoff = 5_000;
    let busy = false;
    let earliest = 0;
    const controller = new AbortController();
    function schedule(wait: number) {
      earliest = Date.now() + wait;
      clearTimeout(unlock);
      setBlocked(wait > 0);
      if (wait) unlock = setTimeout(() => setBlocked(false), wait);
      timer = setTimeout(check, Math.max(wait, backoff));
      backoff = Math.min(15_000, backoff * 2);
    }
    async function check() {
      if (busy || Date.now() < earliest || controller.signal.aborted) return;
      clearTimeout(timer);
      busy = true;
      setChecking(true);
      let retry = 0;
      const read = (path: string) => fetch("/api/" + path, {
        cache: "no-store", signal: AbortSignal.any([controller.signal, AbortSignal.timeout(18_000)]),
      });
      try {
        const health = await read("health");
        retry = retryDelay(health.headers.get("Retry-After"));
        if (health.ok && (await health.json()).data?.status === "ok") {
          const me = await read("auth/me");
          retry = retryDelay(me.headers.get("Retry-After"));
          if (me.status === 401) { location.replace(location.pathname === "/login" ? location.href : "/login"); return; }
          if (me.status === 403) { location.replace("/workspace"); return; }
          if (me.ok && (await me.json()).data?.user) {
            // Reload only the current page via GET. No form submission is replayed.
            if (location.pathname === "/system-maintenance") location.replace("/workspace");
            else location.reload();
            return;
          }
        }
        setStatus("Layanan belum siap. Pemeriksaan akan diulang.");
      } catch {
        if (controller.signal.aborted) return;
        setStatus("Koneksi terganggu. Pemeriksaan akan diulang.");
      }
      if (controller.signal.aborted) return;
      setLast(new Date().toLocaleTimeString("id-ID"));
      setChecking(false);
      busy = false;
      schedule(retry);
    }
    checkNow.current = check;
    schedule(delay);
    return () => {
      controller.abort();
      clearTimeout(timer);
      clearTimeout(unlock);
      dialog?.close();
    };
  }, [delay]);

  const content = <section className="erp-status">
    <strong>{brand.name}</strong>
    <Icon name="settings" size={56} />
    <b>SYSTEM MAINTENANCE</b>
    <h1 id="maintenance-title">Sistem Sedang Dalam Pemeliharaan</h1>
    <p>Kami sedang melakukan pemeliharaan dan peningkatan sistem untuk memastikan layanan ERP tetap optimal, aman, dan andal.</p>
    <p>Mohon tunggu beberapa saat. Sistem akan tersedia kembali setelah proses pemeliharaan selesai.</p>
    <span>Maintenance in Progress</span>
    <button disabled={blocked || checking} onClick={() => checkNow.current()}>Coba Lagi</button>
    <small role="status">{checking ? "Memeriksa layanan…" : status}</small>
    {last && <small>Pemeriksaan terakhir {last}</small>}
    {overlay && <small>Setelah pulih, periksa hasil transaksi sebelum mengirim ulang.</small>}
    {brand.support && <small>Dukungan IT · {brand.support}</small>}
    <footer>{brand.footer}</footer>
  </section>;
  return overlay ? <dialog className="erp-outage" ref={modal} aria-labelledby="maintenance-title"
    onCancel={event => event.preventDefault()}>{content}</dialog> : <main>{content}</main>;
}
