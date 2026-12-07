"use client";

import { useEffect, useId, useState } from "react";
import { api } from "@/lib/api";

type Check = { key: string; status: "clear" | "duplicate" | "error" };

export function TransactionNumberField({ value, onChange, companyId, excludeId, error, busy = false }: {
  value: string; onChange: (value: string) => void; companyId: string; excludeId?: number; error?: string; busy?: boolean;
}) {
  const id = useId();
  const number = value.trim();
  const eligible = /^[1-9][0-9]*$/.test(companyId) && number.length > 0 && number.length <= 100;
  const key = eligible ? JSON.stringify([companyId, number, excludeId ?? null]) : "";
  const [check, setCheck] = useState<Check>({ key: "", status: "clear" });

  useEffect(() => {
    if (!key) return;
    const controller = new AbortController();
    const timer = setTimeout(async () => {
      const params = new URLSearchParams({ company_id: companyId, transaction_number: number, per_page: excludeId == null ? "1" : "2" });
      try {
        const result = await api<{ id: number }[]>(`distributions?${params}`, { signal: controller.signal });
        if (!controller.signal.aborted) setCheck({ key, status: result.data.some(row => row.id !== excludeId) ? "duplicate" : "clear" });
      } catch {
        if (!controller.signal.aborted) setCheck({ key, status: "error" });
      }
    }, 350);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [key, companyId, number, excludeId]);

  const status = key ? check.key === key ? check.status : "checking" : "clear";
  const message = status === "duplicate" ? "Nomor ini sudah digunakan pada distribusi lain di PT yang sama. Periksa kembali sebelum menyimpan."
    : status === "error" ? "Nomor belum dapat diperiksa. Anda tetap dapat menyimpan."
      : status === "checking" ? "Memeriksa nomor transaksi…" : "";
  const describedBy = [id + "-hint", error ? id + "-error" : "", message ? id + "-check" : ""].filter(Boolean).join(" ");

  return <div className="editor-field">
    <label className="editor-label" htmlFor={id}>No. Transaksi <span className="editor-optional">Opsional</span></label>
    <input id={id} name="transaction_number" type="text" maxLength={100} value={value} disabled={busy}
      placeholder="Contoh: SJ/GA/XII/2026/001" aria-invalid={!!error || undefined} aria-describedby={describedBy}
      onChange={event => onChange(event.target.value)}/>
    <small id={id + "-hint"} className="form-hint">Isi sesuai penomoran internal. Kosongkan jika tidak ada.</small>
    {error && <small id={id + "-error"} className="form-error" role="alert">{error}</small>}
    {message && <small id={id + "-check"} className={status === "duplicate" ? "editor-tax-warning" : "form-hint"} role="status">{message}</small>}
  </div>;
}
