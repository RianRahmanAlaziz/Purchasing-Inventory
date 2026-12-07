"use client";

import { useEffect, useId, useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { api, apiList, ApiError } from "@/lib/api";
import { quantityInput } from "@/lib/quantity";
import { DecimalInput } from "@/components/ui/DecimalInput";
import { SearchableSelect } from "@/components/ui/SearchableSelect";
import { useSession } from "@/features/auth/Session";
import { TransactionNumberField } from "@/features/distributions/components/TransactionNumberField";
import { clearFormDraft, keepFormDraft, readFormDraft } from "@/lib/form-draft";
import { datePart, get, records, type ApiModule, type Field, type FormValue, type FormValues, type Row } from "../api-types";

function initialValues(fields: Field[], row?: Row): FormValues {
  return Object.fromEntries(fields.map((field): [string, FormValue] => {
    if (field.type === "file") return [field.key, null];
    const value = row && (typeof field.from === "function" ? field.from(row) : get(row, field.from ?? field.key));
    if (field.type === "boolean") return [field.key, value !== false];
    if (field.type === "multiple") return [field.key, Array.isArray(value) ? value.map(String) : []];
    const initial = typeof field.initial === "function" ? field.initial() : field.initial;
    return [field.key, value != null ? (field.type === "date" ? datePart(value) : field.type === "quantity" ? quantityInput(value) : String(value)) : initial ?? ""];
  }));
}

function payload(fields: Field[], values: FormValues) {
  const body: Record<string, unknown> = {};
  for (const field of fields) {
    const value = values[field.key];
    if (value instanceof File) { body[field.key] = value; continue; }
    if (Array.isArray(value)) body[field.key] = value.map(Number);
    else if (typeof value === "boolean") body[field.key] = value;
    else {
      const text = value?.trim() ?? "";
      if (text) body[field.key] = field.type === "id" ? Number(text) : text;
      else if (!field.omitEmpty) body[field.key] = null;
    }
  }
  return body;
}

function sourcePath(field: Field, values: FormValues, row?: Row) {
  const path = field.source?.path;
  return typeof path === "function" ? path(values, row) : path;
}

type Lookup = { rows: Row[]; error?: string };

function useLookups(fields: Field[], values: FormValues, row?: Row, lineValues: FormValues[] = [], revision = 0) {
  const sources: Record<string, boolean> = {};
  for (const field of fields) {
    for (const context of [values, ...lineValues.map(line => ({ ...values, ...line }))]) {
      const path = sourcePath(field, context, row);
      if (path) sources[path] = !!field.source?.single;
    }
  }
  const key = JSON.stringify(sources);
  const [result, setResult] = useState<Record<string, Lookup>>({});

  useEffect(() => {
    const controller = new AbortController();
    const paths: [string, boolean][] = Object.entries(JSON.parse(key));
    paths.forEach(async ([path, single]) => {
      let entry: Lookup;
      try {
        const rows = single
          ? [(await api<Row>(path, { signal: controller.signal })).data]
          : await apiList<Row>(path, controller.signal);
        entry = { rows };
      } catch (cause) {
        entry = { rows: [], error: cause instanceof Error ? cause.message : "Pilihan gagal dimuat." };
      }
      if (!controller.signal.aborted) setResult(current => ({ ...current, [path]: entry }));
    });
    return () => controller.abort();
  }, [key, revision]);

  return result;
}

function Input({ field, value, lookup, path, change, name, error, retry, readOnly = false, whole = false, searchable = false }: {
  field: Field; value: FormValue; lookup?: Lookup; path?: string | null; change: (value: FormValue) => void;
  name: string; error?: string; retry: () => void; readOnly?: boolean; whole?: boolean; searchable?: boolean;
}) {
  const { label, required, type, maxLength } = field;
  const id = useId();
  const caption = <span className="editor-label">{label}{required && <span aria-hidden="true"> *</span>}{error && <small id={id + "-error"} className="form-error" role="alert">{error}</small>}</span>;
  const accessible = { name, "aria-invalid": !!error || undefined, "aria-describedby": error ? id + "-error" : undefined };
  const options = field.choices ?? (lookup && field.source ? field.source.options(lookup.rows) : []);

  if (type === "file") return <label className="editor-field editor-field-notes">{caption}
    <input {...accessible} type="file" required={required} accept={field.accept} onChange={event => change(event.target.files?.[0] ?? null)}/>
    <small className="form-hint">PDF, PNG, JPG, atau WebP. Maksimal 5 MB. Kosongkan untuk mempertahankan berkas yang sudah ada.</small>
  </label>;

  if (type === "boolean") return <label className="editor-field">{caption}<select {...accessible} value={String(value)} onChange={event => change(event.target.value === "true")}>
    <option value="true">Ya</option><option value="false">Tidak</option>
  </select></label>;

  if (type === "multiple") {
    const assets = field.key === "asset_ids";
    const selected = Array.isArray(value) ? value : [];
    const available = options.filter(option => !selected.includes(option.value));
    const chosen = selected.map(value => {
      const option = options.find(option => option.value === value);
      return { value, label: option?.label ?? (assets ? "Aset #" : "Tarif #") + value, unavailable: !!lookup && !lookup.error && !option };
    });
    const unavailable = chosen.some(option => option.unavailable);
    const placeholder = assets
      ? !path ? "Pilih PT dan barang terlebih dahulu" : !lookup ? "Memuat unit aset..."
        : lookup.error ? "Unit aset gagal dimuat" : !options.length ? "Tidak ada unit aset tersedia"
          : !available.length ? "Semua unit aset sudah dipilih" : "Pilih kode aset"
      : !path ? "Pilih tanggal pemesanan" : !lookup ? "Memuat tarif pajak…"
        : lookup.error ? "Tarif pajak gagal dimuat" : !options.length ? "Belum ada tarif aktif pada tanggal ini"
          : !available.length ? "Semua tarif sudah dipilih" : "Pilih tarif pajak";

    return <div className="editor-field">
      <label htmlFor={id}>{caption}{!required && <span className="editor-optional">Opsional</span>}</label>
      <select {...accessible} id={id} value="" disabled={!available.length} required={required && selected.length === 0}
        aria-describedby={[accessible["aria-describedby"], unavailable ? id + "-warning" : ""].filter(Boolean).join(" ") || undefined}
        onChange={event => { if (event.target.value) change([...selected, event.target.value]); }}>
        <option value="" disabled>{placeholder}</option>
        {available.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
      </select>
      {chosen.length > 0 && <ul className="editor-tax-list" aria-label={assets ? "Unit aset terpilih" : "Tarif pajak terpilih"}>
        {chosen.map(option => <li key={option.value} className={option.unavailable ? "editor-tax-unavailable" : undefined}>
          <span>{option.label}</span>
          <button type="button" aria-label={"Hapus " + option.label} onClick={() => change(selected.filter(value => value !== option.value))}>
            <Icon name="close" size={13}/>
          </button>
        </li>)}
      </ul>}
      {required && selected.length === 0 && <small className="form-hint">Pilih setiap unit aset yang akan diserahkan.</small>}
      {lookup?.error && <small className="form-error" role="alert">{lookup.error} <button type="button" className="text-link" onClick={retry}>Muat ulang pilihan</button></small>}
      {unavailable && <small id={id + "-warning"} className="editor-tax-warning">{assets ? "Unit aset tidak lagi tersedia di PT ini. Hapus lalu pilih ulang." : "Hapus tarif yang sudah tidak berlaku untuk tanggal pemesanan ini."}</small>}
    </div>;
  }

  const text = String(value);
  if (field.choices || field.source) {
    if (searchable) return <div className="editor-field"><label htmlFor={id}>{caption}</label>
      <SearchableSelect id={id} name={name} label={label} value={text} options={options} onChange={change}
        required={required} disabled={readOnly || (!field.choices && (!path || !lookup || !!lookup.error))}
        invalid={!!error} describedBy={accessible["aria-describedby"]}
        placeholder={lookup?.error ? "Pilihan gagal dimuat" : !path ? "Pilih PT asal terlebih dahulu" : !lookup ? "Memuat barang..." : options.length ? "Cari nama, SKU, atau spesifikasi..." : "Tidak ada stok tersedia di PT ini"}/>
      {lookup?.error && <small className="form-error" role="alert">{lookup.error} <button type="button" className="text-link" onClick={retry}>Muat ulang pilihan</button></small>}
    </div>;
    return <label className="editor-field">{caption}<select {...accessible} value={text} required={required} disabled={readOnly || (!field.choices && (!path || !lookup || !!lookup.error))}
      onChange={event => change(event.target.value)}>
      <option value="">{field.choices ? "Pilih " + label.toLowerCase() : lookup?.error ? "Pilihan gagal dimuat" : !path ? "Isi pilihan terkait terlebih dahulu" : !lookup ? "Memuat pilihan..." : options.length ? "Pilih " + label.toLowerCase() : "Tidak ada pilihan tersedia"}</option>
      {text && !options.some(option => option.value === text) && <option value={text}>{field.choices ? text : "Pilihan tersimpan — muat ulang untuk memeriksa"}</option>}
      {options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
    </select>{lookup?.error && <small className="form-error">{lookup.error} <button type="button" className="text-link" onClick={retry}>Muat ulang pilihan</button></small>}</label>;
  }

  const decimal = type === "quantity" || type === "money";
  const pattern = type === "id" ? "[1-9][0-9]*" : undefined;

  return <label className={type === "textarea" ? "editor-field editor-field-notes" : "editor-field"}>{caption}{type === "textarea"
    ? <textarea {...accessible} rows={2} required={required} maxLength={maxLength} value={text} onChange={event => change(event.target.value)}/>
    : decimal ? <DecimalInput {...accessible} required={required} readOnly={readOnly} whole={whole} places={type === "money" ? 2 : 3}
      min={String(field.min ?? 0)} value={text} onChange={change}/>
    : <input {...accessible} type={type === "date" || type === "email" ? type : "text"} value={text}
      required={required} maxLength={maxLength} pattern={pattern}
      inputMode={decimal ? "decimal" : type === "id" ? "numeric" : undefined}
      onChange={event => change(event.target.value)}/>}
  </label>;
}

type Line = { key: string; values: FormValues };
const EMPTY_FIELDS: Field[] = [];
type Props = { config: ApiModule; row?: Row; close: () => void; saved: () => void; importItems?: () => void; initialItemType?: "" | "consumable" | "office_asset" };

export function ApiRecordEditor({ config, row, close, saved, importItems, initialItemType }: Props) {
  const user = useSession();
  const formRef = useRef<HTMLFormElement>(null);
  const fields = (config.fields ?? []).filter(field => !row || !field.createOnly).map(field =>
    row && config.endpoint === "items" && field.key === "sku" ? { ...field, label: "Kode barang", required: true } : field);
  const lineFields = config.lines?.fields ?? EMPTY_FIELDS;
  const [initial] = useState<{ values: FormValues; lines: Line[] }>(() => {
    const existing = records(row, "items");
    return { values: { ...initialValues(fields, row), ...(!row && config.endpoint === "items" && initialItemType ? { item_type: initialItemType } : {}) }, lines: existing.length
      ? existing.map(line => ({ key: String(line.id), values: initialValues(lineFields, line) }))
      : config.lines ? [{ key: "first", values: initialValues(lineFields) }] : [] };
  });
  const signature = JSON.stringify({ initial, fields: fields.map(field => field.key), lines: lineFields.map(field => field.key) });
  const draftKey = `ris-form-v1-${user.id}-${config.endpoint}-${row?.id ?? "new"}${!row && config.endpoint === "items" && initialItemType ? "-" + initialItemType : ""}`;
  const [draft] = useState(() => readFormDraft<{ values: FormValues; lines: Line[] }>(draftKey, signature));
  const [values, setValues] = useState(() => draft?.input.values ?? initial.values);
  const [lines, setLines] = useState<Line[]>(() => draft?.input.lines ?? initial.lines);
  const [recovered, setRecovered] = useState(!!draft);
  const [resetVersion, setResetVersion] = useState(0);
  const [submissionKey, setSubmissionKey] = useState(() => draft?.submissionKey ?? crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [lookupRevision, setLookupRevision] = useState(0);
  const lookups = useLookups([...fields, ...lineFields], values, row, lines.map(line => line.values), lookupRevision);
  const isReceipt = config.endpoint === "goods-receipts";
  const receiptField = fields.find(field => field.key === "purchase_order_id");
  const receiptPath = receiptField ? sourcePath(receiptField, values, row) : null;
  const noReceivablePo = isReceipt && !!receiptPath && !!lookups[receiptPath] && !lookups[receiptPath].error && !lookups[receiptPath].rows.length;

  useEffect(() => {
    if (JSON.stringify({ values, lines }) === JSON.stringify(initial)) { clearFormDraft(draftKey); return; }
    const safeValues = (input: FormValues) => Object.fromEntries(Object.entries(input).filter(([, value]) => !(value instanceof File)));
    keepFormDraft(draftKey, signature, submissionKey, { values: safeValues(values), lines: lines.map(line => ({ ...line, values: safeValues(line.values) })) });
  }, [draftKey, signature, submissionKey, initial, values, lines]);

  function resetDraft() {
    clearFormDraft(draftKey);
    setValues(initial.values); setLines(initial.lines); setSubmissionKey(crypto.randomUUID());
    setResetVersion(current => current + 1);
    setRecovered(false); setError(""); setFieldErrors({});
  }

  function updateField(field: Field, value: FormValue) {
    const poChanged = config.endpoint === "goods-receipts" && field.key === "purchase_order_id";
    setValues(current => ({ ...current, [field.key]: value, ...(poChanged ? { company_id: "" } : {}) }));
    if (field.resetLines) setLines([{ key: "first", values: initialValues(lineFields) }]);
  }

  const poId = isReceipt ? String(values.purchase_order_id ?? "") : "";
  useEffect(() => {
    if (!poId) return;
    const controller = new AbortController();
    api<Row>("goods-receipts/purchase-orders/" + poId, { signal: controller.signal }).then(({ data: po }) => {
        if (controller.signal.aborted) return;
        const value = poId;
        setValues(current => current.purchase_order_id === value && !current.company_id
          ? { ...current, company_id: po.company_id == null ? "" : String(po.company_id) } : current);
        setLines(current => current.length === 1 && !current[0].values.purchase_order_item_id
          ? records(po, "items").filter(line => Number(line.remaining_quantity) > 0).map(line => ({ key: String(line.id), values: {
            ...initialValues(lineFields), purchase_order_item_id: String(line.id), qty_received: quantityInput(line.remaining_quantity), qty_damaged: "0",
          } })) : current);
      }, cause => {
        if (!controller.signal.aborted) setError(cause instanceof Error ? cause.message : "PT pada PO gagal dimuat. Pilih PT tujuan penerimaan.");
      });
    return () => controller.abort();
  }, [poId, lineFields]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    setFieldErrors({});
    try {
      const localErrors: Record<string, string[]> = {};
      for (const [index, line] of lines.entries()) {
        const itemField = lineFields.find(field => field.key === "item_id");
        const itemPath = itemField ? sourcePath(itemField, { ...values, ...line.values }, row) : null;
        const selectedItem = itemPath ? lookups[itemPath]?.rows.find(item => String(item.id) === line.values.item_id) : undefined;
        if (selectedItem?.item_type === "office_asset" && (!Array.isArray(line.values.asset_ids) || !line.values.asset_ids.length)) {
          localErrors[`items.${index}.asset_ids`] = ["Pilih setidaknya satu unit aset yang akan diserahkan."];
        }
      }
      if (Object.keys(localErrors).length) throw new ApiError("Lengkapi unit aset pada rincian barang.", 422, localErrors);
      const body = payload(fields, values);
      if (config.lines) body.items = lines.map(line => payload(lineFields, line.values));
      const multipart = Object.values(body).some(value => value instanceof File);
      const form = new FormData();
      if (multipart) {
        for (const [key, value] of Object.entries(body)) form.set(key, value instanceof File ? value : value == null ? "" : String(value));
        if (row) form.set("_method", "PATCH");
      }
      await api(row ? config.endpoint + "/" + row.id : config.endpoint, { method: row && !multipart ? "PATCH" : "POST", body: multipart ? form : body,
        headers: ["goods-receipts", "distributions"].includes(config.endpoint) ? { "Idempotency-Key": submissionKey } : undefined,
      });
      clearFormDraft(draftKey);
      saved();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Perubahan gagal disimpan.");
      if (cause instanceof ApiError) {
        setFieldErrors(cause.errors);
        const name = Object.keys(cause.errors)[0];
        if (name) formRef.current?.querySelector<HTMLElement>(`[name="${CSS.escape(name)}"]`)?.focus();
      }
      setBusy(false);
    }
  }

  function render(field: Field, value: FormValue, change: (value: FormValue) => void, context = values, name = field.key) {
    if (config.endpoint === "distributions" && field.key === "transaction_number") return <TransactionNumberField
      key={resetVersion + "-" + field.key} value={String(value ?? "")} onChange={change}
      companyId={String(values.company_id ?? "")} excludeId={row?.id} error={fieldErrors[name]?.join(" ")} busy={busy}/>;
    const path = sourcePath(field, context, row);
    const itemField = lineFields.find(entry => entry.key === "item_id");
    const itemPath = itemField ? sourcePath(itemField, context, row) : null;
    const selectedItem = itemPath ? lookups[itemPath]?.rows.find(item => String(item.id) === context.item_id) : undefined;
    const asset = selectedItem?.item_type === "office_asset";
    if (field.key === "asset_ids" && !asset) return null;
    return <Input key={resetVersion + "-" + field.key} name={name} field={field.key === "asset_ids" ? { ...field, required: asset } : field}
      value={value} path={path} lookup={path ? lookups[path] : undefined} change={change}
      error={fieldErrors[name]?.join(" ")} retry={() => setLookupRevision(current => current + 1)}
      readOnly={(field.key === "quantity" && asset) || (field.key === "unit" && row?.unit_locked === true)} whole={field.key === "quantity" && asset}
      searchable={config.endpoint === "distributions" && field.key === "item_id"}/>;
  }

  return <Modal title={(row ? "Edit " : "Tambah ") + (config.endpoint === "items" ? "Barang" : config.title)}
    description={config.endpoint === "purchase-orders" ? "Lengkapi informasi pemesanan dan rincian barang." : undefined}
    className="order-editor-modal api-record-editor" onClose={() => { if (!busy) close(); }}>
    <form ref={formRef} className="order-form" aria-busy={busy} onSubmit={event => void submit(event)}>
      <div className="po-form-body" inert={busy}>
        {recovered && <p className="form-hint">Isian sebelumnya dipulihkan. Berkas unggahan perlu dipilih ulang. <button type="button" className="text-link" onClick={resetDraft}>Buang isian sementara</button></p>}
        {noReceivablePo && <p className="form-hint" role="status">Belum ada PO dengan sisa barang yang dapat diterima. Pastikan PO sudah disetujui dan dikirim ke supplier.</p>}
        <p className="form-hint">Angka memakai format Indonesia: 1.000 berarti seribu; 1,5 berarti satu setengah.</p>
        {config.endpoint === "items" && <p className="form-hint">{row ? "Perubahan data barang tidak mengubah jumlah stok. Kode barang harus tetap unik." : "Kode barang dibuat otomatis jika dikosongkan. Barang baru dimulai dengan stok 0; gunakan penerimaan atau penyesuaian stok untuk mencatat jumlah fisik."}{row?.unit_locked === true ? " Satuan dikunci karena barang sudah memiliki transaksi." : ""}</p>}
        {config.endpoint === "items" && values.item_type === "office_asset" && <p className="form-hint">PIC dicatat pada setiap kode aset setelah barang tersedia. {user.permissions.includes("assets.view") ? <a className="text-link" href="/assets">Lihat pemegang di Aset Kantor.</a> : "Petugas aset dapat mengatur penugasan dan pengembalian."}</p>}
        {config.endpoint === "items" && !row && importItems && <div className="line-editor-heading">
          <p className="form-hint">Tambah banyak barang sekaligus menggunakan template Excel.</p>
          <Button type="button" variant="secondary" disabled={busy} onClick={importItems}><Icon name="file" size={16}/> Impor Excel</Button>
        </div>}
        {["goods-receipts", "distributions"].includes(config.endpoint) && <p className="form-hint" role="note">
          {config.endpoint === "goods-receipts" ? "Simpan langsung mencatat penerimaan dan menambah stok layak pakai ke PT tujuan."
            : "Simpan langsung menyelesaikan distribusi dan mengurangi stok PT asal. Aset dicatat pada pemegangnya."}
        </p>}
        <div className="form-row editor-fields">{fields.map(field => render(field, values[field.key], value => void updateField(field, value)))}</div>
        {config.endpoint === "goods-receipts" && <p className="form-hint">Tujuan penerimaan mengikuti PT penerbit PO. Pilih PT lain jika lokasi penerimaan berbeda. Jumlah awal mengikuti sisa PO; sesuaikan dengan barang yang benar-benar datang. Hapus baris barang yang belum datang.</p>}
        {["distributions", "inventory-transfers"].includes(config.endpoint) && <p className="form-hint">Untuk Aset Kantor, pilih setiap kode aset yang diserahkan. Jumlah unit harus utuh dan sesuai pilihan aset.</p>}
        {config.lines && <>
          <div className="line-editor-heading"><h3>Rincian barang</h3><Button type="button" variant="secondary" disabled={busy || lines.length >= config.lines.limit}
            onClick={() => setLines(current => [...current, { key: crypto.randomUUID(), values: initialValues(lineFields) }])}><Icon name="plus" size={16}/> Tambah barang</Button></div>
          <div className="line-editors">{lines.map((line, index) => <fieldset className="line-editor" key={line.key}>
            <legend>Barang {index + 1}</legend>
            <div className="form-row">{lineFields.map(field => render(field, line.values[field.key], value => {
              setLines(current => current.map(entry => entry.key === line.key
                ? { ...entry, values: { ...entry.values, [field.key]: value,
                  ...(field.key === "item_id" ? { asset_ids: [] } : {}),
                  ...(field.key === "asset_ids" && Array.isArray(value) ? { quantity: value.length ? String(value.length) : "" } : {}),
                } } : entry));
            }, { ...values, ...line.values }, `items.${index}.${field.key}`))}</div>
            {lines.length > 1 && <button type="button" className="remove-line" disabled={busy} onClick={() => setLines(current => current.filter(entry => entry.key !== line.key))}>Hapus barang {index + 1}</button>}
          </fieldset>)}</div>
        </>}
      </div>
      <footer className="editor-footer">
        {error && <p className="form-error" role="alert">{error}</p>}
        <div className="modal-actions">
          <Button type="button" variant="secondary" disabled={busy} onClick={close}>Batal</Button>
          <Button type="submit" disabled={busy || noReceivablePo || (isReceipt && !values.purchase_order_id)}>{busy ? "Menyimpan..."
            : isReceipt ? "Catat Penerimaan" : config.endpoint === "distributions" ? "Serahkan Barang" : config.endpoint === "inventory-transfers" ? "Simpan Draft Transfer" : "Simpan"}</Button>
        </div>
      </footer>
    </form>
  </Modal>;
}
