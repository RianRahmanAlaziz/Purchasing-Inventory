"use client";

import { operationalFetch } from "@/lib/availability";

import { useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { CompanySelect } from "@/features/inventory/components/CompanySelect";
import { formatQuantity } from "@/lib/quantity";
import { documentMoney } from "@/features/purchase-orders/utils/totals";

type ImportIssue = { field: string; messages: string[] };
type PreviewRow = { row_number: number; sku: string; automatic_sku: boolean; name: string; category_name: string;
  item_type_label: string; unit: string; stock_initial: string; price: string; valid: boolean;
  specification?: string | null; holder_name?: string | null; assigned_asset_units?: number };
type Preview = { can_import: boolean; rows: PreviewRow[]; errors?: Record<string, unknown>;
  company_name?: string | null; warnings?: Record<string, unknown>;
  duplicates?: { row_number: number; sku?: string; kind?: string }[]; totals: { rows: number; valid_rows: number; invalid_rows: number; asset_units: number; assigned_asset_units?: number; available_asset_units?: number } };
type ImportResponse = { message?: string; errors?: Record<string, unknown>; data?: Preview & { created_count?: number } };

function issuesFrom(errors: Record<string, unknown> | undefined): ImportIssue[] {
  return Object.entries(errors ?? {}).map(([field, value]) => ({ field,
    messages: (Array.isArray(value) ? value : [value]).filter((message): message is string => typeof message === "string"),
  })).filter(issue => issue.messages.length > 0);
}

function issueLabel(field: string) {
  const labels: Record<string, string> = { sku: "Kode barang", kode_kategori: "Kategori", kategori: "Kategori", nama_barang: "Nama barang",
    jenis_barang: "Jenis barang", stok_awal: "Stok awal", stok_minimum: "Stok minimum", stok_maksimum: "Stok maksimum", harga: "Harga", satuan: "Satuan",
    specification: "Spesifikasi", spesifikasi: "Spesifikasi", holder_name: "PIC / Pemegang aset", pic: "PIC / Pemegang aset" };
  const match = /^rows\.(\d+)(?:\.(.+))?$/.exec(field);
  if (match) return "Baris " + match[1] + (match[2] ? " · " + (labels[match[2]] ?? "Data barang") : "");
  return field === "company_id" ? "PT tujuan barang" : field === "file" ? "Berkas" : field === "idempotency_key" ? "Kode impor" : "Data impor";
}

export function ItemImportDialog({ close, onImported, initialCompanyId = "" }: {
  close: () => void; onImported: (count: number, companyId: string) => void; initialCompanyId?: string;
}) {
  const user = useSession();
  const router = useRouter();
  const [file, setFile] = useState<File | null>(null);
  const [companyId, setCompanyId] = useState(initialCompanyId);
  const [idempotencyKey, setIdempotencyKey] = useState(() => crypto.randomUUID());
  const [busy, setBusy] = useState<"preview" | "import" | null>(null);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [error, setError] = useState("");
  const [issues, setIssues] = useState<ImportIssue[]>([]);
  const canAdjust = user.permissions.includes("inventory.adjust");
  const canAssignAssets = user.permissions.includes("assets.manage");

  function resetPreview() { setPreview(null); setError(""); setIssues([]); setIdempotencyKey(crypto.randomUUID()); }

  async function send(stage: "preview" | "import") {
    if (busy || !file || (stage === "import" && !preview?.can_import)) return;
    if (file.size > 5 * 1024 * 1024) { setError("Ukuran berkas maksimal 5 MB."); return; }
    setBusy(stage); setError(""); setIssues([]);
    if (stage === "preview") setPreview(null);
    const form = new FormData();
    form.set("file", file); form.set("idempotency_key", idempotencyKey);
    if (companyId) form.set("company_id", companyId);
    try {
      const response = await operationalFetch(stage === "preview" ? "/api/items/import/preview" : "/api/items/import", {
        method: "POST", body: form, headers: { Accept: "application/json", "Idempotency-Key": idempotencyKey },
      });
      const result: ImportResponse | null = await response.json().catch(() => null);
      if (response.status === 401) { router.replace("/login"); return; }
      if (!response.ok) { setIssues(issuesFrom(result?.errors)); throw new Error(result?.message || "Impor gagal (" + response.status + ")."); }
      if (stage === "preview") {
        if (!result?.data || !Array.isArray(result.data.rows)) throw new Error("Hasil pemeriksaan belum dapat dibaca. Periksa berkas kembali.");
        setPreview(result.data); setIssues(issuesFrom(result.data.errors));
      } else {
        if (!Number.isInteger(result?.data?.created_count) || Number(result?.data?.created_count) < 0) throw new Error("Hasil impor belum dapat dikonfirmasi. Coba kirim ulang berkas yang sama.");
        onImported(Number(result?.data?.created_count), companyId); close();
      }
    } catch (cause) { setError(cause instanceof Error ? cause.message : "Koneksi terputus. Coba lagi."); }
    finally { setBusy(null); }
  }

  function submit(event: FormEvent<HTMLFormElement>) { event.preventDefault(); void send("preview"); }

  return <Modal title="Impor Barang dari Excel" className="order-editor-modal api-record-editor item-import-modal" onClose={() => { if (!busy) close(); }}
    description="Unduh template, isi data barang, lalu periksa hasilnya sebelum disimpan.">
    <form className="order-form" aria-busy={!!busy} onSubmit={submit}>
      <div className="po-form-body" inert={!!busy}>
        <a className="button secondary" href="/api/items/import/template" download>Unduh template Excel</a>
        <p className="form-hint">Template berisi pilihan nama kategori, jenis barang, dan satuan, serta kolom opsional Spesifikasi dan PIC. Isi sheet Data Barang mulai baris 2. Maksimal 500 barang dan 5 MB. Template lama tetap dapat digunakan.</p>
        <div className="form-row editor-fields">
          <label className="editor-field editor-field-notes">Berkas Excel (.xlsx)
            <input required type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
              onChange={event => { setFile(event.target.files?.[0] ?? null); resetPreview(); }}/>
          </label>
          <CompanySelect value={companyId} onChange={value => { setCompanyId(value); resetPreview(); }}
            placeholder="Pilih PT tujuan barang" label="PT tujuan barang"/>
        </div>
        <p className="form-hint">Gunakan nama kategori pada dropdown Excel. Kode barang boleh dikosongkan agar dibuat otomatis. Impor menambah barang baru; stok barang lama dikoreksi melalui detail barang.</p>
        <p className="form-hint">Isi angka langsung sebagai angka Excel, misalnya 1000 dan 25000. Pilih PT agar barang tercatat di sana, termasuk jika stok awal 0. Tanpa PT, stok awal harus 0 dan barang hanya masuk daftar Semua PT.</p>
        <p className="form-hint">PIC adalah pengguna Aset Kantor. PIC yang diisi menerima seluruh unit Stok Awal pada baris tersebut, sehingga unitnya tercatat digunakan. Kosongkan PIC agar aset tetap tersedia; pemegang berbeda dapat diatur per kode aset setelah impor.</p>
        {!canAssignAssets && <p className="form-hint">Pengisian PIC saat impor memerlukan izin mengelola aset. Anda tetap dapat mengimpor tanpa PIC sesuai izin stok awal.</p>}
        {!canAdjust && <p className="form-hint">Akun Anda dapat memilih PT dan mengimpor barang dengan stok awal 0. Stok awal di atas 0 memerlukan izin penyesuaian stok.</p>}
        {preview && <section aria-label="Pratinjau impor">
          <h3>Hasil pemeriksaan</h3>
          <p>{preview.totals.rows} barang diperiksa. {preview.totals.valid_rows} baris valid; {preview.totals.invalid_rows} baris perlu diperbaiki.</p>
          <p>PT tujuan barang: <strong>{preview.company_name || "Tidak dipilih; barang tersimpan tanpa lokasi PT"}</strong></p>
          {preview.totals.asset_units > 0 && <p>Aset: <strong>{formatQuantity(preview.totals.available_asset_units ?? preview.totals.asset_units - (preview.totals.assigned_asset_units ?? 0))} unit tersedia</strong> dan <strong>{formatQuantity(preview.totals.assigned_asset_units ?? 0)} unit digunakan oleh PIC</strong> setelah impor.</p>}
          <p className="form-hint">Belum ada barang atau stok yang disimpan.{preview.can_import ? " Periksa nama, PT, jumlah, dan harga sebelum mengimpor." : " Perbaiki Excel atau pilihan PT, lalu periksa kembali."}</p>
          {preview.duplicates?.some(duplicate => duplicate.kind === "name") && <p className="form-error" role="status">Ada nama barang yang mirip dengan data lain. Periksa kembali agar tidak membuat barang ganda.</p>}
          {issuesFrom(preview.warnings).map(issue => <p key={issue.field} className="form-hint">{issueLabel(issue.field)}: {issue.messages.join(" ")}</p>)}
          <div className="table-scroll" style={{ maxHeight: 340, overflow: "auto" }}><table>
            <thead><tr><th>Baris</th><th>Barang</th><th>Spesifikasi</th><th>Kategori</th><th>Jenis</th><th>Stok awal</th><th>PIC / Pemegang</th><th>Unit digunakan</th><th>Harga</th><th>Hasil</th></tr></thead>
            <tbody>{preview.rows.map(row => <tr key={row.row_number}>
              <td>{row.row_number}</td><td>{row.name}<small className="form-hint">{row.automatic_sku ? "Kode dibuat otomatis" : row.sku}</small></td>
              <td><span className="record-metadata" title={row.specification || undefined}>{row.specification || "—"}</span></td>
              <td>{row.category_name || "—"}</td><td>{row.item_type_label}</td><td>{formatQuantity(row.stock_initial)} {row.unit}</td>
              <td>{row.holder_name || "—"}</td><td>{row.assigned_asset_units ? formatQuantity(row.assigned_asset_units) : "—"}</td>
              <td>{/^\d+(?:\.\d+)?$/.test(row.price) ? documentMoney(row.price) : "Perlu diperbaiki"}</td><td>{row.valid ? "Siap diimpor" : "Perlu diperbaiki"}</td>
            </tr>)}</tbody>
          </table></div>
        </section>}
        {issues.length > 0 && <div className="table-scroll" style={{ maxHeight: 240, overflow: "auto" }}>
          <table><thead><tr><th>Lokasi kesalahan</th><th>Perbaikan diperlukan</th></tr></thead>
            <tbody>{issues.map(issue => <tr key={issue.field}><td>{issueLabel(issue.field)}</td><td>{issue.messages.join(" ")}</td></tr>)}</tbody>
          </table>
        </div>}
      </div>
      <footer className="editor-footer">
        {busy && <p className="form-hint" role="status">{busy === "preview" ? "Memeriksa berkas tanpa menyimpan data..." : "Menyimpan barang dan stok awal..."}</p>}
        {error && <p className="form-error" role="alert">{error}</p>}
        <div className="modal-actions">
          <Button type="button" variant="secondary" disabled={!!busy} onClick={close}>Tutup</Button>
          <Button type="submit" variant={preview?.can_import ? "secondary" : "primary"} disabled={!!busy || !file}>Periksa Berkas</Button>
          {preview?.can_import && <Button type="button" disabled={!!busy} onClick={() => void send("import")}>Impor {preview.totals.rows} Barang</Button>}
        </div>
      </footer>
    </form>
  </Modal>;
}
