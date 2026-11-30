"use client";

import { useEffect, useId, useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { DecimalInput } from "@/components/ui/DecimalInput";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { records, type Row } from "@/features/modules/api-types";
import { api, ApiError } from "@/lib/api";
import { clearFormDraft, keepFormDraft, readFormDraft } from "@/lib/form-draft";
import { formatQuantity, quantityInput } from "@/lib/quantity";
import { usableQuantity } from "../utils/correction-quantities";

type Line = { id: number; received: string; damaged: string };
type Input = { reason: string; lines: Line[] };

export function GoodsReceiptCorrectionModal({ row, close, saved }: { row: Row; close: () => void; saved: () => void }) {
  const user = useSession();
  const fieldsId = useId();
  const form = useRef<HTMLFormElement>(null);
  const source = records(row, "items");
  const [initial] = useState<Input>(() => ({ reason: "", lines: source.map(line => ({
    id: line.id, received: quantityInput(line.qty_received), damaged: quantityInput(line.qty_damaged),
  })) }));
  const signature = JSON.stringify({ company: row.company_id, lines: initial.lines, corrections: records(row, "corrections").map(entry => entry.id) });
  const draftKey = `ris-grn-correction-v1-${user.id}-${row.id}`;
  const [draft] = useState(() => readFormDraft<Input>(draftKey, signature));
  const [input, setInput] = useState<Input>(() => draft?.input ?? initial);
  const [operationKey, setOperationKey] = useState(() => draft?.submissionKey ?? crypto.randomUUID());
  const [recovered, setRecovered] = useState(!!draft);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const changed = input.lines.some((line, index) => quantityInput(line.received) !== initial.lines[index]?.received
    || quantityInput(line.damaged) !== initial.lines[index]?.damaged);

  useEffect(() => {
    if (JSON.stringify(input) === JSON.stringify(initial)) clearFormDraft(draftKey);
    else keepFormDraft(draftKey, signature, operationKey, input);
  }, [draftKey, signature, operationKey, input, initial]);

  function reset() {
    clearFormDraft(draftKey); setInput(initial); setOperationKey(crypto.randomUUID());
    setRecovered(false); setError(""); setErrors({});
  }

  function changeLine(id: number, field: "received" | "damaged", value: string) {
    setInput(current => ({ ...current, lines: current.lines.map(line => line.id === id ? { ...line, [field]: value } : line) }));
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy || !changed) return;
    setBusy(true); setError(""); setErrors({});
    try {
      await api(`goods-receipts/${row.id}/corrections`, {
        method: "POST", headers: { "Idempotency-Key": operationKey },
        body: { reason: input.reason.trim(), items: input.lines.map((line, index) => ({
          goods_receipt_item_id: line.id, qty_received: line.received, qty_damaged: line.damaged,
          expected_qty_received: initial.lines[index].received, expected_qty_damaged: initial.lines[index].damaged,
        })) },
      });
      clearFormDraft(draftKey);
      saved();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Koreksi belum dapat disimpan. Isian tetap tersedia untuk dicoba ulang.");
      if (cause instanceof ApiError) {
        setErrors(cause.errors);
        requestAnimationFrame(() => form.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus());
      }
      setBusy(false);
    }
  }

  return <Modal title={"Koreksi " + String(row.grn_number)} className="order-editor-modal api-record-editor" onClose={() => { if (!busy) close(); }}
    description="Perbaiki jumlah penerimaan yang sudah tercatat. Perubahan stok dan progres pesanan disimpan beserta alasannya.">
    <form ref={form} className="order-form" onSubmit={event => void submit(event)}>
      <div className="po-form-body">
        {recovered && <p className="form-hint" role="status">Isian koreksi sebelumnya dipulihkan. <button type="button" className="text-link" onClick={reset}>Buang isian</button></p>}
        <p className="form-hint">Total diterima mencakup barang baik dan rusak. Stok layak pakai adalah total diterima dikurangi jumlah rusak.</p>
        <p className="form-hint">Untuk Aset Kantor, jumlah unit layak pakai tidak dapat diubah melalui koreksi ini karena setiap unit memiliki kode dan riwayat.</p>
        <div className="line-editors">{input.lines.map((line, index) => {
          const item = source.find(item => item.id === line.id);
          const receivedField = `items.${index}.qty_received`;
          const damagedField = `items.${index}.qty_damaged`;
          const usable = usableQuantity(line.received, line.damaged);
          return <fieldset className="line-editor" key={line.id}>
            <legend>{String(item?.name ?? item?.sku ?? "Barang " + (index + 1))}</legend>
            <p className="form-hint">Tercatat: {formatQuantity(initial.lines[index].received)} {String(item?.unit ?? "")} diterima, {formatQuantity(initial.lines[index].damaged)} {String(item?.unit ?? "")} rusak.</p>
            <div className="form-row">
              <label>Total diterima (termasuk rusak)<DecimalInput required min="0" disabled={busy} value={line.received} onChange={value => changeLine(line.id, "received", value)}
                aria-invalid={!!errors[receivedField]} aria-describedby={errors[receivedField] ? fieldsId + "-received-" + index : undefined}/>
                {errors[receivedField] && <small id={fieldsId + "-received-" + index} className="form-error">{errors[receivedField].join(" ")}</small>}
              </label>
              <label>Jumlah rusak<DecimalInput required min="0" disabled={busy} value={line.damaged} onChange={value => changeLine(line.id, "damaged", value)}
                aria-invalid={!!errors[damagedField]} aria-describedby={errors[damagedField] ? fieldsId + "-damaged-" + index : undefined}/>
                {errors[damagedField] && <small id={fieldsId + "-damaged-" + index} className="form-error">{errors[damagedField].join(" ")}</small>}
              </label>
            </div>
            <p className="form-hint" role="status">{usable === null ? "Periksa jumlah diterima dan rusak. Jumlah rusak tidak boleh lebih besar dari total diterima." : `Layak pakai setelah koreksi: ${formatQuantity(usable)} ${String(item?.unit ?? "")}.`}</p>
          </fieldset>;
        })}</div>
        <label>Alasan koreksi<textarea required minLength={5} maxLength={2000} rows={3} disabled={busy} value={input.reason}
          onChange={event => setInput(current => ({ ...current, reason: event.target.value }))}
          aria-invalid={!!errors.reason} aria-describedby={errors.reason ? fieldsId + "-reason" : undefined}/>
          {errors.reason && <small id={fieldsId + "-reason"} className="form-error">{errors.reason.join(" ")}</small>}
        </label>
        {error && <p className="form-error" role="alert">{error}</p>}
      </div>
      <footer className="editor-footer"><div className="modal-actions">
        <Button type="button" variant="secondary" disabled={busy} onClick={close}>Tutup, simpan isian</Button>
        <Button type="submit" disabled={busy || !changed || input.lines.some(line => usableQuantity(line.received, line.damaged) === null)}>{busy ? "Menyimpan koreksi..." : "Simpan Koreksi"}</Button>
      </div></footer>
    </form>
  </Modal>;
}
