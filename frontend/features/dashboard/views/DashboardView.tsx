"use client";

import { useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { useSession } from "@/features/auth/Session";
import { canAccessModule } from "@/features/dashboard/constants/navigation";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { documentMoney } from "@/features/purchase-orders/utils/totals";
import { formatQuantity } from "@/lib/quantity";
import { InventoryOverview } from "@/features/inventory/components/InventoryOverview";

type Overview = { sections: {
  purchase_orders?: { total: number; by_status: Record<string, number>; approved_or_later_amount: string };
  orders?: { total: number };
  goods_receipts?: { total: number; confirmed_count: number };
  inventory?: { low_stock_items: number; movement_count: number };
  distributions?: { total: number };
} };
type Activity = { event_id: number; source: string; action: string; reference_id: number; occurred_at: string };
type LowStock = { id: number; sku: string; name: string; unit: string; stock_quantity: string; minimum_stock: string };

const sourceLabels: Record<string, string> = {
  purchase_order: "Purchase Order", goods_receipt: "Penerimaan", distribution: "Distribusi", stock_movement: "Mutasi stok",
};
const actionLabels: Record<string, string> = {
  created: "Dibuat", updated: "Diperbarui", submitted: "Diajukan untuk persetujuan", approved: "Disetujui", rejected: "Ditolak",
  hr_approved: "Disetujui HR", gm_approved: "Disetujui GM", hr_rejected: "Ditolak HR", gm_rejected: "Ditolak GM",
  fully_approved: "Persetujuan selesai", sent: "Dikirim", supplier_confirmed: "Dikonfirmasi supplier", cancelled: "Dibatalkan",
  cancellation_requested: "Pembatalan diajukan", cancellation_approved: "Pembatalan disetujui", cancellation_rejected: "Pembatalan ditolak",
  pending: "Menunggu", confirmed: "Dicatat", fully_received: "Diterima lengkap", partially_received: "Diterima sebagian",
  discrepancy: "Penerimaan dengan barang rusak atau selisih", completed: "Selesai", requested: "Dicatat", preparing: "Disiapkan",
  received_by_employee: "Diserahkan kepada penerima", grn_in: "Stok masuk dari penerimaan", grn_correction: "Koreksi penerimaan",
  distribution_out: "Stok keluar untuk distribusi", adjustment: "Penyesuaian stok", transfer_out: "Transfer keluar", transfer_in: "Transfer masuk",
  legacy_allocation: "Lokasi stok lama ditetapkan",
};

function activityTime(value: string) {
  // Dashboard SQL timestamps use the backend's UTC timezone.
  const timestamp = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value) ? value.replace(" ", "T") + "Z" : value;
  const date = new Date(timestamp);
  return Number.isNaN(date.valueOf()) ? "Waktu belum tersedia" : date.toLocaleString("id-ID", { timeZone: "Asia/Bangkok" });
}

export function DashboardView() {
  const user = useSession();
  const [revision, setRevision] = useState(0);
  const [moreStats, setMoreStats] = useState(false);
  const overview = useApiData<Overview>("dashboard/overview", revision);
  const activity = useApiData<Activity[]>(overview.data ? "dashboard/activity?per_page=5" : null, revision);
  const lowStock = useApiData<LowStock[]>(overview.data?.sections.inventory ? "dashboard/low-stock?per_page=5" : null, revision);
  const section = overview.data?.sections ?? {};
  const stats = [
    section.purchase_orders && { title: "Menunggu Persetujuan", value: section.purchase_orders.by_status.pending_approval ?? 0, icon: "clock", tone: "peach", href: "/approvals?status=pending_approval" },
    section.inventory && { title: "Stok Menipis Seluruh PT", value: section.inventory.low_stock_items, icon: "alert", tone: "lavender", href: "/items" },
    section.orders && { title: "Order", value: section.orders.total, icon: "order", tone: "mint", href: "/orders" },
    section.goods_receipts && { title: "Penerimaan Tercatat", value: section.goods_receipts.confirmed_count, icon: "receiving", tone: "blue", href: "/goods-receipts" },
    section.distributions && { title: "Distribusi", value: section.distributions.total, icon: "truck", tone: "peach", href: "/distributions" },
    section.purchase_orders && { title: "Total Purchase Order", value: section.purchase_orders.total, icon: "cart", tone: "mint", href: "/purchase-orders" },
    section.purchase_orders && { title: "Nilai PO Disetujui atau Lanjut", value: documentMoney(section.purchase_orders.approved_or_later_amount), icon: "wallet", tone: "blue", href: "/purchase-orders" },
    section.inventory && { title: "Mutasi Stok", value: section.inventory.movement_count, icon: "arrows", tone: "mint", href: "/stock-movements" },
  ].filter(Boolean);
  return <>
    <div className="page-heading"><div><div className="eyebrow"><span className="status-dot"/> WORKSPACE OVERVIEW</div><h1>Dashboard</h1><p>Selamat datang, {user.name}.</p></div>
      <Button variant="secondary" disabled={overview.loading} onClick={() => setRevision(current => current + 1)}>Muat ulang</Button>
    </div>
    {overview.loading && <p className="loading-state" role="status">Memuat ringkasan...</p>}
    {overview.error && <p className="form-error" role="alert">{overview.error}</p>}
    {overview.status === 403 && user.employee_id && <Link className="text-link" href="/distributions">Buka distribusi barang</Link>}
    {overview.data && <>
      <div id="dashboard-statistics" className={"stats-grid dashboard-stats" + (moreStats ? " expanded" : "")}>{stats.map((stat, index) => {
        if (!stat) return null;
        const content = <>
          <div className="stat-top"><span>{stat.title}</span><span className={"stat-icon " + stat.tone}><Icon name={stat.icon} size={19}/></span></div>
          <strong className="stat-value">{stat.value}</strong>
        </>;
        return canAccessModule(user, stat.href.split("?")[0].slice(1))
          ? <Link className={"stat-card" + (index >= 4 ? " dashboard-stat-secondary" : "")} href={stat.href} key={stat.title}>{content}</Link>
          : <div className={"stat-card" + (index >= 4 ? " dashboard-stat-secondary" : "")} key={stat.title}>{content}</div>;
      })}</div>
      {stats.length > 4 && <Button className="dashboard-stats-toggle" variant="secondary" aria-expanded={moreStats} aria-controls="dashboard-statistics" onClick={() => setMoreStats(value => !value)}>{moreStats ? "Ringkas tampilan" : "Lihat ringkasan lainnya"}</Button>}
      {!Object.keys(section).length && <p className="form-hint">Belum ada ringkasan yang tersedia untuk akun ini.</p>}
      {user.permissions.includes("inventory.view") && <InventoryOverview revision={revision} showCompanyFilter/>}
      <div className="bottom-grid">
        {section.inventory && <section className="panel low-stock-panel">
          <div className="panel-header"><div><h2>Stok Menipis Seluruh PT</h2><p>Total stok barang dibandingkan dengan stok minimum. Rincian lokasi tersedia pada Persediaan per PT.</p></div><Link className="text-link" href="/items">Lihat stok</Link></div>
          <div className="stock-list">
            {lowStock.loading && <p className="form-hint">Memuat stok...</p>}
            {lowStock.error && <p className="form-error" role="alert">{lowStock.error}</p>}
            {lowStock.data?.map(item => <div className="stock-row" key={item.id}><div><strong>{item.name}</strong><small>{item.sku} · Min. {formatQuantity(item.minimum_stock)} {item.unit}</small></div><div className="stock-quantity">{formatQuantity(item.stock_quantity)} {item.unit}</div></div>)}
            {lowStock.data?.length === 0 && <p className="form-hint">Tidak ada stok menipis.</p>}
          </div>
        </section>}
        <section className="panel activity-panel">
          <div className="panel-header"><div><h2>Aktivitas Terbaru</h2></div></div>
          <div className="activity-list">
            {activity.loading && <p className="form-hint">Memuat aktivitas...</p>}
            {activity.error && <p className="form-error" role="alert">{activity.error}</p>}
            {activity.data?.map(event => <div className="activity" key={event.source + "-" + event.event_id}>
              <span className="activity-icon mint"><Icon name="file" size={16}/></span>
              <div><strong>{sourceLabels[event.source] ?? "Dokumen"} #{event.reference_id}</strong><p>{actionLabels[event.action] ?? "Perubahan dicatat"}</p><small>{activityTime(event.occurred_at)}</small></div>
            </div>)}
            {activity.data?.length === 0 && <p className="form-hint">Belum ada aktivitas.</p>}
          </div>
        </section>
      </div>
    </>}
  </>;
}
