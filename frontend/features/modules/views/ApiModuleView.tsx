"use client";

import { useState, type FormEvent } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useSession } from "@/features/auth/Session";
import { canAccessModule, isSuperAdmin } from "@/features/dashboard/constants/navigation";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { ExportButton } from "@/components/ui/ExportButton";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { Pagination } from "@/components/ui/Pagination";
import { usePagination } from "@/components/ui/hooks/usePagination";
import { api, apiList } from "@/lib/api";
import { useServerPagination } from "../hooks/useServerPagination";
import { useDebouncedValue } from "../hooks/useDebouncedValue";
import { formatQuantity } from "@/lib/quantity";
import { DecimalInput } from "@/components/ui/DecimalInput";
import { formatEffectiveTaxRate } from "@/lib/tax-rate";
import { documentMoney } from "@/features/purchase-orders/utils/totals";
import { ApiRecordEditor } from "../components/ApiRecordEditor";
import { ApiPurchaseOrderPreview } from "@/features/purchase-orders/components/ApiPurchaseOrderPreview";
import { CreateOrderModal } from "@/features/purchase-orders/components/CreateOrderModal";
import { PoInvoiceDocument } from "@/features/purchase-orders/components/PoInvoiceDocument";
import { DistributionLetter } from "@/features/distributions/components/DistributionLetter";
import { DistributionTransactionNumberDialog } from "@/features/distributions/components/DistributionTransactionNumberDialog";
import { apiModules } from "../constants/apiModules";
import { useApiData } from "../hooks/useApiData";
import { datePart, get, records, type ApiModule, type Column, type Operation, type Row } from "../api-types";
import { CompanySelect } from "@/features/inventory/components/CompanySelect";
import { ItemImportDialog } from "@/features/items/components/ItemImportDialog";
import { InventoryOverview } from "@/features/inventory/components/InventoryOverview";
import { ItemTypeTabs } from "@/features/inventory/components/ItemTypeTabs";
import { inventoryItemType, inventoryListPath, type InventoryItemType } from "@/features/inventory/utils/item-type";
import { permittedOperations } from "../utils/operations";
import { GoodsReceiptCorrectionModal } from "@/features/goods-receipts/components/GoodsReceiptCorrectionModal";
import { assetHolderSummary } from "@/features/items/utils/asset-holders";

const statuses: Record<string, string> = {
  true: "Aktif", false: "Nonaktif",
  draft: "Draft", pending_approval: "Menunggu persetujuan", approved: "Disetujui", sent: "Dikirim",
  received_by_supplier: "Diterima supplier", rejected: "Ditolak", cancelled: "Dibatalkan",
  pending: "Menunggu", confirmed: "Dikonfirmasi", partially_received: "Diterima sebagian", completed: "Selesai",
  fully_received: "Diterima penuh", discrepancy: "Ada selisih",
  requested: "Diminta", preparing: "Disiapkan", received_by_employee: "Diterima karyawan",
  adjustment: "Penyesuaian", grn_in: "Stok masuk", grn_correction: "Koreksi penerimaan", distribution_out: "Stok keluar",
  unpaid: "Belum dibayar", partially_paid: "Dibayar sebagian", paid: "Lunas", overdue: "Jatuh tempo",
  pending_verification: "Menunggu verifikasi", verified: "Terverifikasi", not_uploaded: "Belum diunggah", uploaded: "Sudah diunggah", received: "Diterima",
  addition: "Tambahan", withholding: "Potongan",
  low_stock: "Stok menipis", normal_stock: "Tersedia", overstock: "Melebihi maksimum",
  consumable: "Barang Habis Pakai", office_asset: "Aset Kantor", available: "Tersedia", in_use: "Digunakan", in_transit: "Dalam perjalanan", damaged: "Rusak",
  good: "Baik", fair: "Cukup baik", transfer_out: "Transfer keluar", transfer_in: "Transfer masuk", legacy_allocation: "Pemetaan stok lama",
  allocation_in: "Stok lama ditetapkan ke PT", allocation_out: "Stok lama dipetakan", asset_assign: "Aset diserahkan", asset_return: "Aset dikembalikan", asset_condition: "Kondisi aset diperbarui",
  assign: "Penugasan", reassign: "Ganti pemegang", return: "Pengembalian", condition: "Pemeriksaan kondisi", transfer_sent: "Transfer dikirim", transfer_received: "Transfer diterima", registered: "Registrasi aset",
};


const serverTableStatuses: Record<string, string[]> = {
  "purchase-orders": [
    "draft", "pending_approval", "approved", "sent",
    "received_by_supplier", "rejected", "cancelled",
  ],

  approvals: [
    "draft", "pending_approval", "approved", "sent",
    "received_by_supplier", "rejected", "cancelled",
  ],

  orders: [
    "pending", "confirmed", "partially_received",
    "completed", "cancelled",
  ],

  "goods-receipts": [
    "pending", "fully_received",
    "partially_received", "discrepancy",
  ],

  invoices: [
    "unpaid", "partially_paid", "pending_verification",
    "paid", "overdue",
  ],

  payments: [
    "pending_verification", "verified", "rejected",
  ],

  receipts: [
    "not_uploaded", "uploaded", "sent",
    "received", "verified",
  ],

  distributions: [
    "requested", "approved", "preparing", "sent",
    "completed", "received_by_employee", "cancelled",
  ],

  "stock-movements": [
    "adjustment", "grn_in", "distribution_out",
    "transfer_out", "transfer_in", "asset_assign",
    "asset_return", "asset_condition",
    "allocation_out", "allocation_in",
  ],

  "inventory-transfers": [
    "draft", "sent", "received", "cancelled",
  ],

  items: [
    "low_stock", "normal_stock", "overstock",
  ],

  assets: [
    "available", "in_transit", "in_use", "damaged",
  ],
};


function statusText(value: unknown, field: string, labels?: Column["statusLabels"]) {
  if (value == null) return "—";
  if (labels?.[String(value)]) return labels[String(value)];
  if (field === "is_low_stock") return value ? "Stok menipis" : "Tersedia";
  if (field === "cancellation.status" && value === "pending") return "Menunggu HR";
  return statuses[String(value)] ?? String(value).replaceAll("_", " ");
}

function text(row: Row, column: Column) {
  const value = get(row, column.key);
  if (column.key === "asset_holders") return row.item_type === "office_asset" ? assetHolderSummary(value) : "—";
  if ((value == null || value === "") && column.key === "company.name") return "Belum dipetakan";
  if (value == null || value === "") return "—";
  switch (column.format) {
    case "date": return datePart(value).split("-").reverse().join("/");
    case "datetime": {
      const date = new Date(String(value));
      return Number.isNaN(date.valueOf()) ? String(value) : date.toLocaleString("id-ID", { timeZone: "Asia/Bangkok" });
    }
    case "money": return documentMoney(String(value));
    case "quantity": {
      const unit = ["quantity_change", "balance_before", "balance_after"].includes(column.key) ? get(row, "item.unit") : undefined;
      return formatQuantity(value) + (typeof unit === "string" && unit ? " " + unit : "");
    }
    case "effective-tax-rate": return formatEffectiveTaxRate(value, get(row, "taxable_base_factor"));
    case "status": return statusText(value, column.key, column.statusLabels);
    default: return String(value);
  }
}

function Cell({ row, column }: { row: Row; column: Column }) {
  const value = get(row, column.key);
  if (["specification", "item.specification", "asset_holders", "transaction_number"].includes(column.key)) {
    const content = text(row, column);
    return <span className="record-metadata" title={content}>{content}</span>;
  }
  if (column.key === "quantity_change" && value != null && value !== "") {
    const amount = Number(value);
    const tone = amount > 0 ? "positive" : amount < 0 ? "negative" : "neutral";
    return <span className={"quantity-change " + tone}>{amount > 0 ? "+" : ""}{text(row, column)}</span>;
  }
  if (column.format !== "status" || value == null) return <>{text(row, column)}</>;
  const tone = column.key === "is_low_stock" ? (value ? "amber" : "green")
    : ["rejected", "cancelled", "discrepancy", "overstock", false].includes(value as string | boolean) ? "red"
      : ["pending", "pending_approval", "pending_verification", "requested", "preparing", "overdue", "unpaid", "low_stock", "not_uploaded"].includes(String(value)) ? "amber"
        : ["approved", "completed", "fully_received", "received_by_employee", "verified", "paid", "normal_stock", "uploaded", true].includes(value as string | boolean) ? "green" : "blue";
  return <Badge tone={tone}>{text(row, column)}</Badge>;
}

function Details({ row: summary, config, close, edit, act, preview, revision, refresh, companyId, busy, actionError }: {
  row: Row; config: ApiModule; close: () => void; edit: (row: Row) => void;
  act: (operation: Operation, row: Row) => void; preview: (row: Row) => void;
  revision: number; refresh: () => void;
  companyId: string; busy: boolean; actionError: string;
}) {
  const user = useSession();
  const detail = useApiData<Row>(config.loadDetail ? config.endpoint + "/" + summary.id
    + (config.endpoint === "items" && companyId ? "?company_id=" + companyId : "") : null, revision);
  const row = detail.data ?? summary;
  const detailReady =
    !config.loadDetail
    || (
      !!detail.data
      && !detail.loading
      && !detail.error
    );
  const operations = permittedOperations(config, row, user);
  const canManage = !config.adminEditAndRemoveOnly || isSuperAdmin(user);
  const canEdit = canManage && config.mutations?.edit && user.permissions.includes(config.mutations.edit) && config.edit?.(row);
  const canRemove = canManage && config.mutations?.remove && user.permissions.includes(config.mutations.remove) && config.remove?.(row);
  const cancellation = config.endpoint === "purchase-orders" ? get(row, "cancellation") : null;
  const [correcting, setCorrecting] = useState(false);
  const [correctionNotice, setCorrectionNotice] = useState("");
  const [editingTransactionNumber, setEditingTransactionNumber] = useState(false);
  const [transactionNumberNotice, setTransactionNumberNotice] = useState("");
  const canEditTransactionNumber = config.endpoint === "distributions" && user.permissions.includes("distribution.create");
  const transactionNumberEvents = config.endpoint === "distributions"
    ? records(row, "events").filter(event => event.action === "transaction_number_updated") : [];
  const canCorrect = config.endpoint === "goods-receipts" && Boolean(row.confirmed_at)
    && user.permissions.includes("grn.create") && user.permissions.includes("inventory.adjust");
  if (correcting && canCorrect && detail.data) return <GoodsReceiptCorrectionModal row={row} close={() => setCorrecting(false)}
    saved={() => { setCorrecting(false); setCorrectionNotice("Koreksi tersimpan. Stok dan progres pesanan diperbarui dengan riwayat audit."); refresh(); }} />;
  if (editingTransactionNumber && canEditTransactionNumber && detail.data) return <DistributionTransactionNumberDialog
    row={row} close={() => setEditingTransactionNumber(false)}
    saved={() => { setEditingTransactionNumber(false); setTransactionNumberNotice("No. Transaksi tersimpan. Perubahan tercatat dalam riwayat."); refresh(); }} />;
  return (
    <Modal title={"Detail " + config.title} className="order-editor-modal" onClose={() => { if (!busy) close(); }}>
      <div className="po-form-body">
        {detail.loading && <p className="form-hint" role="status">Memuat detail...</p>}
        {detail.error && <p className="form-error" role="alert">{detail.error}</p>}
        {actionError && <p className="form-error" role="alert">{actionError}</p>}
        {correctionNotice && <p className="form-hint" role="status">{correctionNotice}</p>}
        {transactionNumberNotice && <p className="form-hint" role="status">{transactionNumberNotice}</p>}
        <div className="detail-grid">
          {[...config.columns, ...(config.details ?? [])].map(column =>
            <p key={column.key}>{column.label}
              <strong><Cell row={row} column={column} /></strong></p>
          )}
        </div>
        {config.endpoint === "items" && row.item_type === "office_asset" && user.permissions.includes("assets.view") &&
          <p className="form-hint">
            PIC mengikuti pemegang setiap kode aset.
            <Link className="text-link" href={"/assets?item_id=" + row.id + (companyId ? "&company_id=" + companyId : "")}>
              Lihat unit dan kelola pemegang aset
            </Link>
          </p>}
        {transactionNumberEvents.length > 0 &&
          <section className="distribution-number-history">
            <h3>Riwayat No. Transaksi</h3>
            {transactionNumberEvents.map(event => <p key={event.id}>
              <strong>{text(event, { key: "created_at", label: "Waktu", format: "datetime" })}</strong><br />{String(event.notes ?? "No. Transaksi diperbarui.")}
            </p>)}
          </section>
        }
        {Boolean(cancellation) &&
          <section>
            <h3>Permintaan pembatalan</h3>
            <div className="detail-grid">
              {([
                { key: "cancellation.requested_by_name", label: "Pemohon pembatalan" },
                { key: "cancellation.requested_at", label: "Waktu pengajuan", format: "datetime" },
                { key: "cancellation.reason", label: "Alasan pembatalan" },
                { key: "cancellation.decided_by_name", label: "Nama pemeriksa" },
                { key: "cancellation.decided_at", label: "Waktu keputusan", format: "datetime" },
                { key: "cancellation.rejection_reason", label: "Alasan penolakan" },
              ] satisfies Column[]).filter(column => get(row, column.key) != null).map(column =>
                <p key={column.key}>{column.label}<strong><Cell row={row} column={column} /></strong></p>
              )}
            </div>
          </section>}
        {config.groups?.map(group => {
          const rows = records(row, group.key);
          return rows.length > 0 &&
            <section key={group.key}>
              <h3>{group.title}</h3>
              <div className="table-scroll"><table>
                <thead>
                  <tr>
                    {group.columns.map(column => <th key={column.key}>{column.label}</th>)}
                  </tr>
                </thead>
                <tbody>
                  {rows.map((line, index) =>
                    <tr key={line.id ?? index}>
                      {group.columns.map(column =>
                        <td key={column.key}><Cell row={line} column={column} /></td>
                      )}
                    </tr>
                  )}
                </tbody>
              </table>
              </div>
            </section>;
        })}
        {config.endpoint === "goods-receipts" && Boolean(row.confirmed_at) && <section>
          <h3>Riwayat koreksi penerimaan</h3>
          {records(row, "corrections").length === 0 && <p className="form-hint">Belum ada koreksi yang tercatat.</p>}
          {records(row, "corrections").map(correction =>
            <details key={correction.id}>
              <summary>
                {text(correction, { key: "created_at", label: "Waktu", format: "datetime" })} · {String(correction.actor_name ?? "Petugas")}
              </summary>
              <p>Alasan: {String(correction.reason ?? "—")}</p>
              <p>Status penerimaan: {statusText(correction.status_before, "status")} menjadi {statusText(correction.status_after, "status")}.</p>
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Barang</th>
                      <th>Diterima sebelumnya</th>
                      <th>Rusak sebelumnya</th>
                      <th>Diterima setelah koreksi</th>
                      <th>Rusak setelah koreksi</th>
                      <th>Perubahan stok</th>
                    </tr>
                  </thead>
                  <tbody>{records(correction, "items").map(line =>
                    <tr key={line.id}>
                      <td>{String(line.name ?? line.sku ?? "Barang")}</td>
                      {["qty_received_before", "qty_damaged_before", "qty_received_after", "qty_damaged_after", "quantity_change"].map(field =>
                        <td key={field}>{formatQuantity(line[field])} {String(line.unit ?? "")}</td>
                      )}
                    </tr>
                  )}
                  </tbody>
                </table>
              </div>
            </details>
          )}
        </section>
        }
        {config.endpoint === "purchase-orders" && !detail.error && detail.data &&
          <PoInvoiceDocument
            purchaseOrderId={row.id}
            fileName={typeof row.invoice_file_name === "string" ? row.invoice_file_name : null}
            canUpload={!!config.mutations?.edit && user.permissions.includes("po.update")}
            loading={detail.loading}
            saved={refresh} />}
      </div>
      <div className="modal-actions api-actions">
        {config.endpoint === "documents" && Boolean(row.file_name) &&
          <a className="button secondary" href={`/api/${config.endpoint}/${row.id}/download`}>Unduh berkas</a>
        }
        {config.endpoint === "orders" && Boolean(get(row, "purchase_order.invoice_file_name")) &&
          <a className="button secondary" href={`/api/orders/${row.id}/invoice-document`}>Unduh invoice</a>
        }
        {config.print && !detail.loading && !detail.error && config.print.available(row) &&
          <Button variant="secondary" onClick={() => preview(row)}>{config.print.label}</Button>
        }
        {canCorrect &&
          <Button
            variant="secondary"
            disabled={detail.loading || !!detail.error || !detail.data}
            onClick={() => setCorrecting(true)}>Koreksi Jumlah Penerimaan
          </Button>
        }
        {canEditTransactionNumber &&
          <Button
            variant="secondary"
            disabled={busy || detail.loading || !!detail.error || !detail.data}
            onClick={() => setEditingTransactionNumber(true)}>Ubah No. Transaksi</Button>
        }

        {canEdit && (
          <Button
            variant="secondary"
            disabled={busy || !detailReady}
            onClick={() => edit(row)}
          >
            Edit
          </Button>
        )}

        {canRemove && (
          <Button
            variant="secondary"
            disabled={busy || !detailReady}
            onClick={() =>
              act({
                label: "Hapus",
                method: "DELETE",
              }, row)
            }
          >
            Hapus
          </Button>
        )}

        {operations.map(operation => (
          <Button
            key={operation.suffix}
            disabled={busy || !detailReady}
            variant={operation.variant ?? "secondary"}
            onClick={() => act(operation, row)}
          >
            {operation.label}
          </Button>
        ))}
      </div>
    </Modal>
  );
}

function OperationDialog({ row, config, operation, close, done, companyId: initialCompanyId }: {
  row: Row; config: ApiModule; operation: Operation; close: () => void; done: (updated?: Row) => void;
  companyId: string;
}) {
  const [reason, setReason] = useState("");
  const [target, setTarget] = useState("");
  const [companyId, setCompanyId] = useState(initialCompanyId);
  const [holderName, setHolderName] = useState("");
  const [condition, setCondition] = useState(String(row.condition ?? "good"));
  const [serialNumber, setSerialNumber] = useState(String(row.serial_number ?? ""));
  const [idempotencyKey] = useState(() => operation.adjustment || operation.reconcile || operation.assetAction ? crypto.randomUUID() : "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const balance = useApiData<Row>(operation.adjustment && companyId ? `items/${row.id}?company_id=${companyId}` : null);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy || (operation.adjustment && (!companyId || balance.loading || !balance.data)) || (operation.location && !companyId)) return;
    setBusy(true);
    setError("");
    try {
      const path = operation.reconcile ? "inventory/reconcile" : [config.endpoint, row.id, operation.suffix].filter(Boolean).join("/");
      const body = operation.location ? { company_id: Number(companyId) } : operation.adjustment
        ? { company_id: Number(companyId), expected_quantity: String(balance.data?.stock_quantity), target_quantity: target.trim(), reason: reason.trim() }
        : operation.reconcile ? { item_id: row.id, company_id: Number(companyId), quantity: target.trim(), reason: reason.trim(), idempotency_key: idempotencyKey }
          : operation.assetAction ? {
            holder_name: holderName.trim(), condition, reason: reason.trim(), operation_key: idempotencyKey,
            ...(operation.assetAction === "condition" ? { serial_number: serialNumber.trim() || null } : {})
          }
            : operation.reason ? { reason: reason.trim() } : undefined;
      const { data: updated } = await api<Row>(path, {
        method: operation.method ?? "POST", body,
        headers: idempotencyKey ? { "Idempotency-Key": idempotencyKey } : undefined,
      });
      done(updated);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Aksi gagal diproses.");
      setBusy(false);
    }
  }

  return <Modal title={operation.label} onClose={() => { if (!busy) close(); }}>
    <form className="order-form company-form" onSubmit={event => void submit(event)}>
      <p>{operation.location ? "Pilih PT asal untuk " : operation.method === "DELETE" ? "Hapus data " : "Konfirmasi aksi untuk "}{text(row, config.columns[0])}?</p>
      {operation.location && <CompanySelect required value={companyId} onChange={setCompanyId} label="PT asal distribusi" disabled={busy} />}
      {operation.adjustment && <>
        <CompanySelect required value={companyId} onChange={value => { setCompanyId(value); setTarget(""); }} label="PT penyesuaian stok" disabled={busy} />
        {balance.loading && <p role="status">Memuat saldo PT...</p>}
        {balance.error && <p className="form-error" role="alert">{balance.error}</p>}
        {balance.data && <p>Saldo PT saat ini {formatQuantity(balance.data.stock_quantity)} {String(row.unit)}</p>}
        <label>Saldo yang benar<DecimalInput required min="0" whole={row.item_type === "office_asset"} value={target} onChange={setTarget} /></label>
        <p className="form-hint">Format Indonesia: 1.000 berarti seribu; 1,5 berarti satu setengah.</p>
      </>}
      {operation.reconcile && <>
        <p>Stok lama belum dipetakan: {formatQuantity(row.unallocated_quantity)} {String(row.unit)}. Tetapkan lokasi berdasarkan pemeriksaan fisik.</p>
        <CompanySelect required value={companyId} onChange={setCompanyId} label="PT pemilik stok lama" disabled={busy} />
        <label>Jumlah dipetakan<DecimalInput required min="0.001" value={target} onChange={setTarget} /></label>
      </>}
      {operation.assetAction && <>
        {["assign", "reassign"].includes(operation.assetAction) && <label>Nama pemegang<input required maxLength={200} value={holderName} onChange={event => setHolderName(event.target.value)} /></label>}
        {["return", "condition"].includes(operation.assetAction) && <label>Kondisi setelah pemeriksaan<select value={condition} onChange={event => setCondition(event.target.value)}>
          <option value="good">Baik</option><option value="fair">Cukup baik</option><option value="damaged">Rusak</option>
        </select></label>}
        {operation.assetAction === "condition" && <label>Serial number pabrik (opsional)<input maxLength={120} value={serialNumber} onChange={event => setSerialNumber(event.target.value)} /></label>}
      </>}
      {(operation.reason || operation.adjustment || operation.reconcile || operation.assetAction) && <label>Alasan<textarea required minLength={5} maxLength={operation.adjustment || operation.reconcile || operation.assetAction ? 1000 : 2000}
        value={reason} onChange={event => setReason(event.target.value)} /></label>}
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="modal-actions"><Button type="button" variant="secondary" disabled={busy} onClick={close}>Kembali</Button><Button type="submit" variant={operation.variant} disabled={busy || (!!operation.adjustment && (!companyId || balance.loading || !balance.data))}>{busy ? "Memproses..." : operation.label}</Button></div>
    </form>
  </Modal>;
}

type Selection = { mode: "create" | "import" }
  | { mode: "detail" | "edit" | "preview"; row: Row }
  | { mode: "operation"; row: Row; operation: Operation };

export function ApiModuleView({ slug }: { slug: string }) {
  const config = apiModules[slug];
  const user = useSession();
  const create = config.mutations?.create;
  const canCreate = !!config.fields && (typeof create === "function" ? create(user) : !!create && user.permissions.includes(create));
  const params = useSearchParams();
  const companyId = /^[1-9]\d*$/.test(params.get("company_id") ?? "") ? params.get("company_id")! : "";
  const assetItemId = slug === "assets" && /^[1-9]\d*$/.test(params.get("item_id") ?? "") ? params.get("item_id")! : "";
  const companyScoped = [
    "items",
    "stock-movements",
    "assets",
    "purchase-orders",
  ].includes(slug);
  const typeFilter = slug === "items" ? inventoryItemType(params.get("item_type")) : "";
  const [typeState, setType] = useState({ filter: typeFilter, value: typeFilter });
  const itemType = slug === "items" ? (typeState.filter === typeFilter ? typeState.value : typeFilter) : "";
  const [approvalScope, setApprovalScope] = useState<"mine" | "all">(() => params.get("view") === "history"
    || (params.get("status") && params.get("status") !== "pending_approval") ? "all" : "mine");
  const [revision, setRevision] = useState(0);
  const search = params.get("q") ?? "";
  const filter = params.get("status") ?? "";
  const [queryState, setQuery] = useState({ search, value: search });
  const [statusState, setStatus] = useState({ filter, value: filter });
  const query = queryState.search === search ? queryState.value : search;
  const status = statusState.filter === filter ? statusState.value : filter;
  const linkedPo = params.get("po") ?? "";
  const linkedId = (slug === "purchase-orders" || slug === "approvals") && /^[1-9]\d{0,14}$/.test(linkedPo)
    ? Number(linkedPo) : null;
  const [manualSelection, setSelection] = useState<Selection | null>(null);
  const selection: Selection | null = manualSelection ?? (linkedId ? { mode: "detail", row: { id: linkedId } } : null);
  const [notice, setNotice] = useState("");
  const [actionBusy, setActionBusy] = useState(false);
  const [actionError, setActionError] = useState("");
  const [importingPpn, setImportingPpn] = useState(false);
  const [importError, setImportError] = useState("");

  const isPurchaseOrderList = slug === "purchase-orders" || slug === "approvals";

  const serverPaged = Object.hasOwn(
    serverTableStatuses,
    slug,
  );

  const debouncedQuery = useDebouncedValue(
    query.trim(),
    300,
  );

  const basePath =
    (config.listEndpoint ?? config.endpoint)
    + (assetItemId ? "?item_id=" + assetItemId : "");

  const scopedPath = companyScoped
    ? inventoryListPath(basePath, companyId, itemType)
    : basePath;

  const [resource, rawParams] = scopedPath.split("?", 2);
  const listParams = new URLSearchParams(rawParams);


  if (serverPaged) {
    if (isPurchaseOrderList) {
      listParams.set("view", "summary");
    }

    if (debouncedQuery) {
      listParams.set("table_q", debouncedQuery);
    }

    if (status) {
      listParams.set(
        isPurchaseOrderList ? "status" : "table_status",
        status,
      );
    }

    if (slug === "approvals") {
      listParams.set("scope", approvalScope);
    }
  }


  const filteredListPath = resource
    + (listParams.size ? "?" + listParams.toString() : "");

  const serverPagination = useServerPagination(
    JSON.stringify([slug, filteredListPath]),
  );

  // Pagination untuk halaman aktif saja.
  const pageParams = new URLSearchParams(listParams);

  if (serverPaged) {
    pageParams.set(
      "page",
      String(serverPagination.page),
    );

    pageParams.set(
      "per_page",
      String(serverPagination.pageSize),
    );
  }

  const listPath = serverPaged
    ? `${resource}?${pageParams}`
    : scopedPath;

  const list = useApiData<Row[]>(
    listPath,
    revision,
    !serverPaged,
  );

  const searchPending =
    serverPaged &&
    query.trim() !== debouncedQuery;

  const loading = list.loading || searchPending;
  const error = list.error;
  const rows = list.data ?? [];

  const actionable = slug === "approvals"
    ? rows.filter(
      row => permittedOperations(config, row, user).length > 0,
    )
    : [];

  const scopedRows =
    !serverPaged
      && slug === "approvals"
      && approvalScope === "mine"
      ? actionable
      : rows;

  const statusKey = config.status;

  const statusValue = config.statusValue
    ?? (row => String(get(row, statusKey ?? "")));

  const statusLabels = config.columns.find(
    column => column.key === statusKey,
  )?.statusLabels;

  const choices = serverPaged
    ? serverTableStatuses[slug]
    : statusKey
      ? [
        ...new Set(
          scopedRows.map(statusValue)
            .concat(status ? [status] : []),
        ),
      ]
      : [];

  // Modul lama masih menggunakan pencarian lokal.
  // PO dan Approval menggunakan hasil filter backend.
  const filtered = serverPaged
    ? rows
    : scopedRows.filter(row =>
      (!status || statusValue(row) === status)
      && config.columns.some(column =>
        text(row, column)
          .toLowerCase()
          .includes(query.trim().toLowerCase()),
      ),
    );

  const tableColumns = config.listColumns
    ? config.columns.filter(
      column => config.listColumns!.includes(column.key),
    )
    : config.columns;

  const localPagination = usePagination(
    filtered,
    JSON.stringify([
      slug,
      query,
      status,
      companyId,
      itemType,
      approvalScope,
      assetItemId,
    ]),
  );

  const total = list.paginationTotal ?? filtered.length;

  const pagination = serverPaged
    ? serverPagination.result(filtered, total)
    : localPagination;

  // Kembali ke halaman terakhir yang valid jika data berkurang
  // setelah penghapusan atau persetujuan.
  if (
    serverPaged &&
    !loading &&
    !error &&
    list.lastPage !== undefined &&
    serverPagination.page > Math.max(1, list.lastPage)
  ) {
    serverPagination.setPage(Math.max(1, list.lastPage));
  }

  const createLabel = ({ items: "Tambah Barang", "goods-receipts": "Catat Penerimaan", distributions: "Distribusikan Barang", "inventory-transfers": "Buat Transfer", "purchase-orders": "Buat Purchase Order" } as Record<string, string>)[slug] ?? "Tambah " + config.title;
  const hasFilters = !!(query.trim() || status || companyId || itemType || assetItemId);

  function changeCompanyId(value: string) {
    setSelection(null);
    const url = new URL(window.location.href);
    if (value) url.searchParams.set("company_id", value);
    else url.searchParams.delete("company_id");
    window.history.replaceState(null, "", url);
  }

  function clearFilters() {
    setQuery({ search, value: "" });
    setStatus({ filter, value: "" });
    setType({ filter: typeFilter, value: "" });
    const url = new URL(window.location.href);
    for (const key of ["q", "status", "company_id", "item_type", "item_id"]) url.searchParams.delete(key);
    window.history.replaceState(null, "", url);
  }

  function changeItemType(value: InventoryItemType) {
    setType({ filter: typeFilter, value });
    setSelection(null);
    const url = new URL(window.location.href);
    if (value) url.searchParams.set("item_type", value);
    else url.searchParams.delete("item_type");
    window.history.replaceState(null, "", url);
  }

  function changeApprovalScope(next: "mine" | "all") {
    setApprovalScope(next);
    setStatus({ filter, value: "" });
  }

  function refresh() { setRevision(current => current + 1); }
  function closeSelection() {
    setSelection(null);
    if (linkedId) {
      const url = new URL(window.location.href);
      url.searchParams.delete("po");
      window.history.replaceState(null, "", url);
    }
  }
  function saved() {
    const newItem = slug === "items" && selection?.mode === "create";
    if (newItem) clearFilters();
    setNotice(newItem ? "Barang baru tersimpan dengan stok 0. Buka rincian barang lalu pilih Sesuaikan stok PT untuk mencatat jumlah dan lokasi stok."
      : slug === "goods-receipts" ? "Penerimaan tersimpan dan stok PT tujuan diperbarui."
        : slug === "distributions" ? "Distribusi selesai dan stok PT asal diperbarui." : "Perubahan berhasil disimpan.");
    closeSelection();
    refresh();
  }


  function operationSaved(updated?: Row) {
    if (
      slug !== "approvals"
      || !updated
      || selection?.mode !== "operation"
      || updated.id !== selection.row.id
    ) {
      saved();
      return;
    }

    setNotice("Keputusan PO berhasil disimpan.");
    closeSelection();

    // Refresh hanya halaman aktif, bukan seluruh histori PO.
    // Backend menentukan ulang scope, status dan total data.
    refresh();
  }


  async function act(operation: Operation, row: Row) {
    if (actionBusy) return;
    setActionError("");
    if (slug !== "distributions" || operation.suffix !== "send" || operation.location) {
      setSelection({ mode: "operation", row, operation });
      return;
    }
    setActionBusy(true);
    try {
      await api(`${config.endpoint}/${row.id}/send`, { method: "POST" });
      saved();
    } catch (cause) {
      setActionError(cause instanceof Error ? cause.message : "Distribusi gagal disimpan.");
    } finally {
      setActionBusy(false);
    }
  }

  async function importPpn() {
    if (importingPpn) return;
    setImportingPpn(true);
    setImportError("");
    setNotice("");
    try {
      const { data } = await api<{ imported: number; skipped: number }>("tax-rates/import/refnusa", { method: "POST" });
      const added = data.imported > 0
        ? `${data.imported} tarif PPN disimpan sebagai nonaktif. Tinjau lalu aktifkan jenis pajak dan tarifnya.`
        : "";
      const skipped = data.skipped > 0 ? `${data.skipped} tarif dengan tanggal mulai yang sama sudah ada.` : "";
      setNotice([added, skipped].filter(Boolean).join(" "));
      refresh();
    } catch (cause) {
      setImportError(cause instanceof Error ? cause.message : "Impor tarif PPN gagal.");
    } finally {
      setImportingPpn(false);
    }
  }

  function toExportRecords(source: Row[]) {
    return source.map(row => ({
      date: datePart(get(row, config.date)),
      cells: config.columns.map(column => {
        const value = get(row, column.key);

        return typeof value === "string"
          && column.format === "money"
          ? value
          : text(row, column);
      }),
    }));
  }

  return (
    <>
      <div className="page-heading">
        <div>
          <div className="eyebrow">
            <span className="status-dot" /> WORKSPACE / OPERASIONAL
          </div>
          <h1>{config.title}</h1><p>{config.description}</p>
        </div>
        <div className="heading-actions">
          {slug === "items" && canAccessModule(user, "categories") &&
            <Link className="button secondary" href="/categories">Kelola Kategori Produk</Link>
          }
          <ExportButton
            disabled={loading || !!error}
            filename={slug + ".csv"}
            columns={config.columns.map(column => column.label)}
            records={serverPaged ? [] : toExportRecords(filtered)}
            loadRecords={
              serverPaged
                ? async () => {
                  const allRows = await apiList<Row>(
                    filteredListPath,
                  );

                  return toExportRecords(allRows);
                }
                : undefined
            }
          />

          {slug === "tax-rates" && canCreate &&
            <Button variant="secondary" disabled={importingPpn} onClick={() => void importPpn()}>
              {importingPpn ? "Mengimpor PPN..." : "Impor PPN Nonmewah"}
            </Button>
          }
          {slug === "items" && canCreate && <>
            <a className="button secondary" href="/api/items/import/template" download>Template Excel</a>
            <Button variant="secondary" onClick={() => setSelection({ mode: "import" })}>
              <Icon name="file" size={17} /> Impor Excel
            </Button>
          </>}
          {canCreate &&
            <Button
              disabled={slug !== "purchase-orders" && (loading || !!error)}
              onClick={() => { setNotice(""); setSelection({ mode: "create" }); }}>
              <Icon name="plus" size={17} />{createLabel}
            </Button>}
        </div></div>
      {notice && <p className="form-hint" role="status">{notice}</p>}
      {importError && <p className="form-error" role="alert">{importError}</p>}
      {slug === "items" && <ItemTypeTabs value={itemType} onChange={changeItemType} />}
      {slug === "items" && itemType === "office_asset" && canAccessModule(user, "assets") && <p className="form-hint">
        <Link className="text-link" href={"/assets" + (companyId ? "?company_id=" + companyId : "")}>Lihat kode, kondisi, dan pemegang unit aset</Link>
      </p>}
      {slug === "items" && user.permissions.includes("inventory.view") && <InventoryOverview companyId={companyId} itemType={itemType} revision={revision} />}
      <section className="panel module-panel" id={slug === "items" ? "stock-items-panel" : undefined}
        role={slug === "items" ? "tabpanel" : undefined} tabIndex={slug === "items" ? 0 : undefined}
        aria-labelledby={slug === "items" ? "stock-type-" + (itemType || "all") : undefined} aria-busy={loading}>
        <div className="panel-header"><div><h2>Daftar {config.title} <span className="count-pill">{pagination.total}</span></h2></div>
          <Button variant="secondary" disabled={loading} onClick={refresh}>Muat ulang</Button></div>
        {slug === "items" && companyId && <p className="form-hint" style={{ marginInline: 21 }}>Daftar hanya menampilkan barang yang sudah tercatat di PT pilihan, termasuk stok yang sudah habis. Barang dari PT lain tidak ikut ditampilkan.</p>}
        {assetItemId && <p className="form-hint" style={{ marginInline: 21 }}>Menampilkan kode aset untuk barang yang dipilih. Gunakan Hapus filter untuk melihat barang lainnya.</p>}
        {slug === "approvals" && <div className="table-toolbar" role="group" aria-label="Tampilan persetujuan">
          <Button variant={approvalScope === "mine" ? "primary" : "secondary"} aria-pressed={approvalScope === "mine"} onClick={() => changeApprovalScope("mine")}>Perlu saya proses
            {approvalScope === "mine"
              && !query.trim()
              && !status
              && !loading
              && !error
              && list.paginationTotal !== undefined
              ? ` (${list.paginationTotal})`
              : ""}</Button>
          <Button variant={approvalScope === "all" ? "primary" : "secondary"} aria-pressed={approvalScope === "all"} onClick={() => changeApprovalScope("all")}>Semua pengajuan &amp; riwayat</Button>
        </div>}
        <div className="table-toolbar">
          <label className="table-search"><Icon name="search" size={18} /><input aria-label={"Cari " + config.title} placeholder="Cari data..." value={query} onChange={event => setQuery({ search, value: event.target.value })} /></label>
          {companyScoped &&
            (slug !== "purchase-orders" ||
              user.permissions.includes("companies.view")) && (
              <CompanySelect
                compact
                value={companyId}
                onChange={changeCompanyId}
                label="Filter PT"
                source={
                  slug === "purchase-orders"
                    ? "purchase-orders/suggestions/companies"
                    : "inventory/companies"
                }
              />
            )}
          {statusKey && <select aria-label="Filter status" value={status} onChange={event => setStatus({ filter, value: event.target.value })}>
            <option value="">Semua status</option>{choices.map(value => <option key={value} value={value}>{statusText(value === "true" ? true : value === "false" ? false : value, statusKey, statusLabels)}</option>)}
          </select>}
          {hasFilters && <Button variant="secondary" onClick={clearFilters}>Hapus filter</Button>}
        </div>
        {loading ? <p className="loading-state" role="status">Memuat data...</p> : error ? <div className="empty-state"><p className="form-error" role="alert">{error}</p><Button variant="secondary" onClick={refresh}>Coba muat ulang</Button></div> : filtered.length ? <>
          <div className="table-scroll"><table>
            <thead><tr>{tableColumns.map(column => <th key={column.key}>{column.label}</th>)}<th>Aksi</th></tr></thead>
            <tbody>{pagination.items.map(row => <tr key={row.id}>{tableColumns.map(column => <td key={column.key}><Cell row={row} column={column} /></td>)}
              <td><div className="access-row-actions">
                {slug !== "approvals" && permittedOperations(config, row, user).slice(0, 1).map(operation => <Button key={operation.suffix ?? operation.label} variant="secondary" disabled={actionBusy}
                  onClick={() => void act(operation, row)}>{operation.label}</Button>)}
                <Button variant="secondary" aria-label={"Lihat rincian " + text(row, config.columns[0])} onClick={() => { setNotice(""); setActionError(""); setSelection({ mode: "detail", row }); }}>{slug === "approvals" && permittedOperations(config, row, user).length ? "Periksa PO" : "Rincian"}</Button>
              </div></td>
            </tr>)}</tbody>
          </table></div>
          <Pagination {...pagination} label={config.title} />
        </> : <div className="empty-state"><Icon name="file" size={32} />
          <h3>{hasFilters ? "Tidak ada hasil untuk filter ini" : slug === "approvals" && approvalScope === "mine" ? "Tidak ada persetujuan yang perlu Anda proses" : "Belum ada " + (slug === "items" ? "barang" : config.title.toLowerCase())}</h3>
          <p>{hasFilters ? "Ubah pencarian atau hapus filter untuk melihat data lainnya."
            : slug === "approvals" && approvalScope === "mine" ? "Pengajuan pada tahap lain dan keputusan sebelumnya dapat dilihat pada Semua pengajuan & riwayat."
              : canCreate ? "Mulai dengan " + createLabel.toLowerCase() + "." : "Data akan muncul setelah petugas menyimpannya. Menu dan tindakan mengikuti akses akun Anda."}</p>
          {hasFilters ? <Button variant="secondary" onClick={clearFilters}>Hapus filter</Button>
            : slug === "approvals" && approvalScope === "mine" ? <Button variant="secondary" onClick={() => changeApprovalScope("all")}>Lihat semua pengajuan</Button>
              : canCreate && <Button onClick={() => setSelection({ mode: "create" })}>{createLabel}</Button>}
        </div>}
      </section>
      {canCreate && selection?.mode === "create" && (slug === "purchase-orders"
        ? <CreateOrderModal onClose={() => setSelection(null)} onSaved={saved} />
        : <ApiRecordEditor config={config} close={() => setSelection(null)} saved={saved} initialItemType={slug === "items" ? itemType : undefined}
          importItems={slug === "items" ? () => setSelection({ mode: "import" }) : undefined} />)}
      {slug === "items" && canCreate && selection?.mode === "import" && <ItemImportDialog close={closeSelection} initialCompanyId={companyId}
        onImported={(count, importedCompanyId) => {
          clearFilters(); changeCompanyId(importedCompanyId);
          setNotice(`${count} barang berhasil diimpor. ${importedCompanyId ? "Daftar menampilkan PT tujuan impor." : "Barang tersimpan di daftar Semua PT."}`);
          closeSelection(); refresh();
        }} />}
      {selection?.mode === "edit" && (slug === "purchase-orders"
        ? <CreateOrderModal row={selection.row} onClose={() => setSelection({ mode: "detail", row: selection.row })} onSaved={saved} />
        : <ApiRecordEditor config={config} row={selection.row}
          close={() => setSelection({ mode: "detail", row: selection.row })} saved={saved} />)}
      {selection?.mode === "detail" && <Details row={selection.row} config={config} close={closeSelection} revision={revision} refresh={refresh} companyId={companyId} busy={actionBusy} actionError={actionError}
        edit={row => setSelection({ mode: "edit", row })}
        act={(operation, row) => void act(operation, row)}
        preview={row => setSelection({ mode: "preview", row })} />}
      {selection?.mode === "operation" && <OperationDialog row={selection.row} config={config} operation={selection.operation} companyId={companyId}
        close={() => setSelection({ mode: "detail", row: selection.row })} done={operationSaved} />}
      {selection?.mode === "preview" && (slug === "distributions"
        ? <DistributionLetter row={selection.row} close={() => setSelection({ mode: "detail", row: selection.row })} />
        : <ApiPurchaseOrderPreview row={selection.row} close={() => setSelection({ mode: "detail", row: selection.row })} />)}
    </>
  );
}
