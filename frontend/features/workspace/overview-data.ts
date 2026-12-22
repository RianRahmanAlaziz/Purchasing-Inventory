import type { ApiUser } from "@/lib/api";
import type { WorkspaceApp } from "./catalog";
import { canAccessModule } from "@/features/dashboard/constants/navigation";

export type OverviewRequest = { key: string; label: string; path: string; href: string; icon: string; recent: boolean; reference: string; date: string };
export function supportsOverview(app: WorkspaceApp, user: ApiUser) {
  const has = (permission: string) => user.permissions.includes(permission);
  return app.key === "purchasing" ? has("po.view") || has("orders.view")
    : app.key === "inventory" ? has("inventory.view") && has("items.view")
      : app.key === "distribution" ? has("distribution.view")
        : app.key === "finance" && (has("invoices.view") || has("payments.view"));
}

export function overviewRequests(app: WorkspaceApp, user: ApiUser, companyId = ""): OverviewRequest[] {
  const requests: OverviewRequest[] = [];
  function add(permission: string, key: string, label: string, path: string, href: string, icon: string, recent: boolean, reference: string, date: string) {
    if (user.permissions.includes(permission)) requests.push({ key, label, path, href, icon, recent, reference, date });
  }
  if (app.key === "purchasing") {
    add("po.view", "po", "Purchase Order", "purchase-orders?per_page=5", canAccessModule(user, "purchase-orders") ? "/purchase-orders" : "/approvals", "cart", true, "po_number", "order_date");
    add("po.view", "approval", "Menunggu persetujuan", "purchase-orders?status=pending_approval&per_page=1", "/approvals?status=pending_approval", "approval", false, "po_number", "order_date");
    add("po.view", "supplier", "Menunggu konfirmasi supplier", "purchase-orders?status=sent&per_page=1", "/purchase-orders?status=sent", "supplier", false, "po_number", "order_date");
    add("orders.view", "orders", "Order", "orders?per_page=5", "/orders", "order", true, "purchase_order.po_number", "created_at");
  } else if (app.key === "inventory") {
    const scope = companyId ? "&company_id=" + encodeURIComponent(companyId) : "";
    add("items.view", "sku", "SKU aktif", "items?is_active=1&per_page=1" + scope, "/items" + (companyId ? "?company_id=" + companyId : ""), "stock", false, "sku", "created_at");
    add("inventory.view", "movements", "Mutasi stok", "stock-movements?per_page=5" + scope, "/stock-movements" + (companyId ? "?company_id=" + companyId : ""), "arrows", true, "item.sku", "created_at");
    if (!companyId) add("grn.view", "grn", "Penerimaan barang", "goods-receipts?per_page=5", "/goods-receipts", "receiving", true, "grn_number", "received_date");
  } else if (app.key === "distribution") {
    add("distribution.view", "distribution", "Distribusi tercatat", "distributions?per_page=5", "/distributions", "truck", true, "distribution_number", "requested_at");
    add("distribution.view", "preparing", "Dalam persiapan", "distributions?status=preparing&per_page=1", "/distributions?status=preparing", "box", false, "distribution_number", "requested_at");
    add("distribution.view", "sent", "Dikirim", "distributions?status=sent&per_page=1", "/distributions?status=sent", "truck", false, "distribution_number", "sent_at");
    add("distribution.view", "completed", "Selesai", "distributions?status=completed&per_page=1", "/distributions?status=completed", "check", false, "distribution_number", "received_at");
  } else if (app.key === "finance") {
    add("invoices.view", "invoices", "Tagihan tercatat", "invoices?per_page=5", "/invoices", "invoice", true, "invoice_number", "invoice_date");
    add("payments.view", "payments", "Pembayaran tercatat", "payments?per_page=5", "/payments", "payment", true, "payment_number", "payment_date");
  }
  return requests;
}

export function overviewActions(app: WorkspaceApp, user: ApiUser, companyId = "") {
  const candidates = app.key === "purchasing" ? [
    ["approvals", "PO menunggu keputusan", "/approvals?status=pending_approval"],
    ["purchase-orders", "PO menunggu konfirmasi supplier", "/purchase-orders?status=sent"],
    ["orders", "Order menunggu proses", "/orders?status=pending"],
  ] : app.key === "inventory" ? [
    ["items", "Periksa stok minimum", "/items?status=low_stock" + (companyId ? "&company_id=" + companyId : "")],
    ...(!companyId ? [["goods-receipts", "Penerimaan belum dikonfirmasi", "/goods-receipts?status=pending"]] : []),
    ...(!companyId ? [["inventory-transfers", "Transfer dalam perjalanan", "/inventory-transfers?status=sent"]] : []),
  ] : app.key === "distribution" ? [
    ["distributions", "Permintaan perlu diproses", "/distributions?status=requested"],
    ["distributions", "Distribusi dalam persiapan", "/distributions?status=preparing"],
    ["distributions", "Distribusi sudah dikirim", "/distributions?status=sent"],
  ] : app.key === "finance" ? [
    ["invoices", "Tagihan belum dibayar", "/invoices?status=unpaid"],
    ["invoices", "Tagihan jatuh tempo", "/invoices?status=overdue"],
    ["payments", "Pembayaran menunggu verifikasi", "/payments?status=pending_verification"],
  ] : [];
  return candidates.filter(([slug]) => canAccessModule(user, slug)).map(([, label, href]) => ({ label, href }));
}

export const overviewStatuses: Record<string, string> = {
  draft: "Draft", pending_approval: "Menunggu persetujuan", approved: "Disetujui", sent: "Dikirim", received_by_supplier: "Dikonfirmasi supplier",
  rejected: "Ditolak", cancelled: "Dibatalkan", pending: "Menunggu", confirmed: "Dikonfirmasi", partially_received: "Diterima sebagian", completed: "Selesai",
  fully_received: "Diterima lengkap", discrepancy: "Ada selisih", requested: "Permintaan tercatat", preparing: "Disiapkan", received_by_employee: "Diterima karyawan",
  unpaid: "Belum dibayar", partially_paid: "Dibayar sebagian", pending_verification: "Menunggu verifikasi", paid: "Lunas", overdue: "Jatuh tempo", verified: "Terverifikasi",
  adjustment: "Penyesuaian", grn_in: "Barang masuk", distribution_out: "Distribusi keluar", transfer_out: "Transfer keluar", transfer_in: "Transfer masuk",
};

export function statusCounts(value: unknown): [string, number][] {
  if (!value || typeof value !== "object" || Array.isArray(value)) return [];
  return Object.entries(value).filter((entry): entry is [string, number] => typeof entry[1] === "number" && Number.isFinite(entry[1]) && entry[1] >= 0);
}

export function outstandingOrders(value: unknown): number | undefined {
  const counts = new Map(statusCounts(value));
  const statuses = ["pending", "confirmed", "partially_received"];
  return statuses.every(status => counts.has(status)) ? statuses.reduce((sum, status) => sum + counts.get(status)!, 0) : undefined;
}
