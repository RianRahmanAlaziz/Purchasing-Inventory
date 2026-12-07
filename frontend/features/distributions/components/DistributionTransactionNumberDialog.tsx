"use client";

import { useEffect, useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { get, type Row } from "@/features/modules/api-types";
import { api, ApiError } from "@/lib/api";
import { clearFormDraft, keepFormDraft, readFormDraft } from "@/lib/form-draft";
import { TransactionNumberField } from "./TransactionNumberField";

export function DistributionTransactionNumberDialog({ row, close, saved }: { row: Row; close: () => void; saved: () => void }) {
  const user = useSession();
  const form = useRef<HTMLFormElement>(null);
  const original = String(row.transaction_number ?? "");
  const signature = JSON.stringify({ companyId: row.company_id, transactionNumber: original });
  const draftKey = `ris-distribution-number-v1-${user.id}-${row.id}`;
  const [draft] = useState(() => readFormDraft<{ number: string }>(draftKey, signature));
  const [value, setValue] = useState(() => typeof draft?.input.number === "string" ? draft.input.number : original);
  const [submissionKey] = useState(() => draft?.submissionKey ?? crypto.randomUUID());
  const [recovered, setRecovered] = useState(!!draft);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [fieldError, setFieldError] = useState("");
  const changed = value.trim() !== original.trim();

  useEffect(() => {
    if (value === original) clearFormDraft(draftKey);
    else keepFormDraft(draftKey, signature, submissionKey, { number: value });
  }, [draftKey, signature, submissionKey, value, original]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy || !changed) return;
    setBusy(true); setError(""); setFieldError("");
    try {
      await api(`distributions/${row.id}/transaction-number`, {
        method: "PATCH", body: { transaction_number: value.trim() || null },
      });
      clearFormDraft(draftKey);
      saved();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "No. Transaksi belum dapat disimpan. Coba lagi.");
      if (cause instanceof ApiError) setFieldError(cause.errors.transaction_number?.join(" ") ?? "");
      setBusy(false);
      requestAnimationFrame(() => form.current?.querySelector<HTMLInputElement>('[name="transaction_number"]')?.focus());
    }
  }

  return <Modal title="Ubah No. Transaksi" className="order-editor-modal api-record-editor" onClose={() => { if (!busy) close(); }}
    description="Lengkapi nomor referensi surat jalan. Perubahan nomor dicatat dalam riwayat distribusi.">
    <form ref={form} className="order-form" aria-busy={busy} onSubmit={event => void submit(event)}>
      <div className="po-form-body" inert={busy}>
        <div className="detail-grid">
          <p>No. Distribusi<strong>{String(row.distribution_number)}</strong></p>
          <p>PT asal<strong>{String(get(row, "company.name") ?? "Belum dipilih")}</strong></p>
        </div>
        {recovered && <p className="form-hint" role="status">Isian sebelumnya dipulihkan. <button type="button" className="text-link"
          onClick={() => { clearFormDraft(draftKey); setValue(original); setRecovered(false); setError(""); setFieldError(""); }}>Buang isian sementara</button></p>}
        <TransactionNumberField value={value} companyId={row.company_id == null ? "" : String(row.company_id)} excludeId={row.id}
          error={fieldError} busy={busy} onChange={number => { setValue(number); setFieldError(""); setError(""); }}/>
        {error && <p className="form-error" role="alert">{error}</p>}
      </div>
      <footer className="editor-footer"><div className="modal-actions">
        <Button type="button" variant="secondary" disabled={busy} onClick={close}>Tutup, simpan isian</Button>
        <Button type="submit" disabled={busy || !changed}>{busy ? "Menyimpan..." : "Simpan No. Transaksi"}</Button>
      </div></footer>
    </form>
  </Modal>;
}
