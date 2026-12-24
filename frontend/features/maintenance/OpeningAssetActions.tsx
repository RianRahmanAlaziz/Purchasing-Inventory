"use client";

import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { api } from "@/lib/api";
import { useApiData } from "@/features/modules/hooks/useApiData";
import type { MaintenanceCompany } from "./dashboard-data";
import { canCommitPreview, importBody, openingPayload, openingTypes, registeredAssetId, workbookFileError, type Candidate, type OpeningFields, type Preview } from "./opening-asset-data";
import { downloadOpeningWorkbook } from "./opening-asset-download";

type Props = {
  companies: MaintenanceCompany[];
  initialCompany: string;
  onClose: () => void;
  onSaved: (message: string, assetId?: number) => void;
  vehicleType?: "vehicle" | "heavy_equipment";
};
const errorMessage = (cause: unknown) => cause instanceof Error ? cause.message : "Permintaan gagal. Silakan coba kembali.";

export function OpeningAssetRegistration({ companies, initialCompany, onClose, onSaved, vehicleType }: Props) {
  const [method, setMethod] = useState<"manual" | "inventory">("manual");
  const [fields, setFields] = useState<OpeningFields>({
    companyId: companies.some(c => String(c.id) === initialCompany) ? initialCompany : companies.length === 1 ? String(companies[0].id) : "",
    name: "", assetType: vehicleType ?? "", reference: "", serial: "", location: "", notes: "", acquiredOn: "", reason: "",
  });
  const [candidate, setCandidate] = useState<Candidate | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const saving = useRef(false);
  const submission = useRef<{ signature: string; key: string } | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => { setSearch(searchInput.trim()); setPage(1); }, 300);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const params = new URLSearchParams({ page: String(page), per_page: "15" });
  if (fields.companyId) params.set("company_id", fields.companyId);
  if (search) params.set("search", search);
  const result = useApiData<Candidate[]>(method === "inventory" && !candidate ? "maintenance/opening-asset-candidates?" + params : null);
  const rows = !result.loading && !result.error ? result.data ?? [] : [];
  const payload = openingPayload(method, fields, candidate);
  const allowed = !!payload && companies.some(c => c.id === payload.company_id)
    && (!vehicleType || payload.asset_type === vehicleType);
  const availableTypes = Object.entries(openingTypes).filter(([value]) => !vehicleType || value === vehicleType);
  function change<K extends keyof OpeningFields>(key: K, value: OpeningFields[K]) {
    setFields(current => ({ ...current, [key]: value }));
  }
  function choose(row: Candidate) {
    setCandidate(row);
    setFields(current => ({ ...current, companyId: String(row.company_id), name: row.item_name }));
    setError("");
  }
  async function save() {
    if (saving.current || !payload || !allowed) return;
    saving.current = true; setBusy(true); setError("");
    try {
      const signature = JSON.stringify(payload);
      if (submission.current?.signature !== signature) submission.current = { signature, key: crypto.randomUUID() };
      const { data } = await api<{ id: number }>("maintenance/asset-registrations/opening", { method: "POST", body: { ...payload, idempotency_key: submission.current.key } });
      onSaved("Aset existing berhasil diregistrasi.", registeredAssetId(data));
    } catch (cause) { setError(errorMessage(cause)); }
    finally { saving.current = false; setBusy(false); }
  }
  return (
    <Modal className="maintenance-modal maintenance-modal-wide ma-opening-registration" title="Registrasi Aset Existing"
      description="Daftarkan aset yang sudah dimiliki perusahaan tanpa membuat PO, GRN, atau mutasi stok baru."
      onClose={() => { if (!saving.current) onClose(); }}>
      <form className="po-form-body ma-form" onSubmit={event => { event.preventDefault(); void save(); }}>
        <div className="ma-opening-grid">
          <label className="ma-field">Metode registrasi
            <select disabled={busy} value={method} onChange={event => {
              setMethod(event.target.value as "manual" | "inventory"); setCandidate(null); setPage(1);
              setFields(current => ({ ...current, name: "", reference: "", serial: "" })); setError("");
            }}>
              <option value="manual">Manual — belum ada di Inventory</option>
              <option value="inventory">Kaitkan aset Inventory existing</option>
            </select>
          </label>
          <label className="ma-field">PT pemilik
            <select required={method === "manual"} disabled={busy || !!candidate} value={fields.companyId} onChange={event => {
              change("companyId", event.target.value); setPage(1); setError("");
            }}>
              <option value="">{method === "inventory" ? "Seluruh PT yang diizinkan" : "Pilih PT pemilik"}</option>
              {companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </label>
        </div>
        {method === "inventory" && !candidate ? <>
          <p className="form-hint">Kandidat berasal dari saldo awal atau penyesuaian stok yang tervalidasi. Aset dari penerimaan barang tetap menggunakan registrasi GRN.</p>
          <label className="ma-field">Cari aset Inventory
            <input type="search" maxLength={100} value={searchInput} onChange={event => setSearchInput(event.target.value)} placeholder="Kode, nama, atau nomor seri" />
          </label>
          {result.loading && <p className="loading-state" role="status">Memuat kandidat aset...</p>}
          {result.error && <p className="form-error" role="alert">{result.error}</p>}
          {!result.loading && !result.error && <div className="table-scroll"><table><thead><tr><th>Kode / Barang</th><th>Nomor seri</th><th>PT pemilik</th><th>PT lokasi</th><th>Aksi</th></tr></thead>
            <tbody>{rows.map(row => <tr key={row.office_asset_id}><td>{row.asset_code}<small className="ma-opening-sub">{row.item_name}</small></td><td>{row.serial_number ?? "—"}</td><td>{row.company_name}</td><td>{row.location_company_name}</td><td><Button type="button" variant="secondary" onClick={() => choose(row)}>Pilih</Button></td></tr>)}
              {!rows.length && <tr><td colSpan={5} className="ma-empty">Tidak ada kandidat aset Inventory yang tersedia.</td></tr>}</tbody></table></div>}
          <div className="modal-actions">
            <Button type="button" variant="secondary" disabled={page <= 1 || result.loading} onClick={() => setPage(p => p - 1)}>Sebelumnya</Button>
            <span>{page} / {result.lastPage ?? 1}</span>
            <Button type="button" variant="secondary" disabled={result.loading || !!result.error || page >= (result.lastPage ?? 1)} onClick={() => setPage(p => p + 1)}>Berikutnya</Button>
          </div>
        </> : <>
          {candidate && <>
            <dl className="ma-detail">
              <div><dt>Kode aset Inventory</dt><dd>{candidate.asset_code}</dd></div>
              <div><dt>Nomor seri Inventory</dt><dd>{candidate.serial_number ?? "—"}</dd></div>
              <div><dt>PT pemilik</dt><dd>{candidate.company_name}</dd></div>
              <div><dt>PT lokasi</dt><dd>{candidate.location_company_name}</dd></div>
            </dl>
            <div><Button type="button" variant="secondary" disabled={busy} onClick={() => { setCandidate(null); setError(""); }}>Ganti aset Inventory</Button></div>
          </>}
          <div className="ma-opening-grid">
            <label className="ma-field">Nama aset
              <input required minLength={2} maxLength={200} disabled={busy} value={fields.name} onChange={event => change("name", event.target.value)} />
            </label>
            <label className="ma-field">Jenis aset
              <select required disabled={busy || !!vehicleType} value={fields.assetType} onChange={event => change("assetType", event.target.value)}>
                <option value="">Pilih jenis aset</option>
                {availableTypes.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
            </label>
            {method === "manual" && <>
              <label className="ma-field">Referensi aset lama / tag fisik
                <input required maxLength={80} disabled={busy} value={fields.reference} onChange={event => change("reference", event.target.value)} placeholder="Contoh: GA-OLD-001" />
                <small className="form-hint">Huruf, angka, titik, garis miring, strip, atau underscore.</small>
              </label>
              <label className="ma-field">Nomor seri (opsional)
                <input maxLength={120} disabled={busy} value={fields.serial} onChange={event => change("serial", event.target.value)} />
              </label>
            </>}
            <label className="ma-field">Lokasi fisik (opsional)
              <input maxLength={200} disabled={busy} value={fields.location} onChange={event => change("location", event.target.value)} />
            </label>
            <label className="ma-field">Tanggal perolehan (opsional)
              <input type="date" disabled={busy} value={fields.acquiredOn} onChange={event => change("acquiredOn", event.target.value)} />
            </label>
          </div>
          <label className="ma-field">Catatan (opsional)
            <textarea rows={2} maxLength={5000} disabled={busy} value={fields.notes} onChange={event => change("notes", event.target.value)} />
          </label>
          <label className="ma-field">Alasan registrasi
            <textarea required rows={3} minLength={10} maxLength={1000} disabled={busy} value={fields.reason} onChange={event => change("reason", event.target.value)} placeholder="Sumber pendataan fisik aset (minimal 10 karakter)" />
          </label>
          {error && <p className="form-error" role="alert">{error}</p>}
          <div className="modal-actions">
            <Button type="button" variant="secondary" disabled={busy} onClick={onClose}>Batal</Button>
            <Button type="submit" disabled={busy || !allowed}>{busy ? "Menyimpan..." : vehicleType ? "Simpan & Lanjut Profil" : "Registrasikan Aset"}</Button>
          </div>
        </>}
      </form>
    </Modal>
  );
}

export function OpeningAssetImport({ onClose, onSaved }: Pick<Props, "onClose" | "onSaved">) {
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [busy, setBusy] = useState<"template" | "preview" | "import" | null>(null);
  const [error, setError] = useState("");
  const lock = useRef(false);
  const key = useRef<string | null>(null);
  const ready = !!file && canCommitPreview(preview);

  async function run(action: "template" | "preview" | "import") {
    if (lock.current) return;
    lock.current = true; setBusy(action); setError("");
    try {
      if (action === "template") {
        await downloadOpeningWorkbook("maintenance/opening-assets/import/template", "template-opening-asset.xlsx");
      } else {
        const invalid = workbookFileError(file);
        if (!file || invalid) throw new Error(invalid);
        if (action === "preview") {
          setPreview(null);
          const body = new FormData(); body.set("file", file);
          const { data } = await api<Preview>("maintenance/opening-assets/import/preview", { method: "POST", body });
          setPreview(data);
        } else {
          if (!preview || !ready) throw new Error("Lakukan preview yang valid terlebih dahulu.");
          key.current ??= crypto.randomUUID();
          const { data } = await api<{ created_count: number }>("maintenance/opening-assets/import", { method: "POST", body: importBody(file, preview, key.current) });
          onSaved(`${data.created_count} aset berhasil diimpor.`);
        }
      }
    } catch (cause) { setError(errorMessage(cause)); }
    finally { lock.current = false; setBusy(null); }
  }

  return (
    <Modal className="maintenance-modal maintenance-modal-wide" title="Import Aset Existing"
      description="Isi template, preview semua baris, lalu konfirmasi penyimpanan."
      onClose={() => { if (!lock.current) onClose(); }}>
      <div className="po-form-body ma-form">
        <div><Button type="button" variant="secondary" disabled={!!busy} onClick={() => void run("template")}>{busy === "template" ? "Mengunduh..." : "Download Template Excel"}</Button></div>
        <p className="form-hint">Format .xlsx, maksimal 200 baris dan 5 MB. Satu baris gagal membatalkan seluruh import.</p>
        <label className="ma-field">File Excel
          <input type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" disabled={!!busy} onChange={event => {
            const selected = event.target.files?.[0] ?? null;
            setFile(selected); setPreview(null); key.current = null; setError(selected ? workbookFileError(selected) : "");
          }} />
        </label>
        <div><Button type="button" variant="secondary" disabled={!!busy || !!workbookFileError(file)} onClick={() => void run("preview")}>{busy === "preview" ? "Memvalidasi..." : "Preview Data"}</Button></div>
        {preview && <>
          <p role="status"><strong>{preview.total_count} baris</strong> · {preview.valid_count} valid · {preview.invalid_count} tidak valid</p>
          {!canCommitPreview(preview) && <p className="form-error">Perbaiki seluruh kesalahan pada file Excel dan lakukan preview ulang.</p>}
          <div className="table-scroll ma-opening-preview"><table><thead><tr><th>Baris</th><th>PT pemilik</th><th>Nama aset</th><th>Metode</th><th>Validasi</th></tr></thead><tbody>
            {preview.rows.map(row => <tr key={row.row}><td>{row.row}</td><td>{row.source.company}</td><td>{row.source.asset_name}</td><td>{row.source.method}</td>
              <td>{row.valid ? "Valid" : <ul>{Object.entries(row.errors).flatMap(([field, messages]) => messages.map((message, index) => <li key={field + index}>{message}</li>))}</ul>}</td></tr>)}
          </tbody></table></div>
        </>}
        {error && <p className="form-error" role="alert">{error}</p>}
        <div className="modal-actions">
          <Button type="button" variant="secondary" disabled={!!busy} onClick={onClose}>Tutup</Button>
          <Button type="button" disabled={!!busy || !ready} onClick={() => void run("import")}>{busy === "import" ? "Mengimpor..." : "Konfirmasi Import"}</Button>
        </div>
      </div>
    </Modal>
  );
}
