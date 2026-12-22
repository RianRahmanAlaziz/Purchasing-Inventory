"use client";

import { useState, type CSSProperties } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { useSession } from "@/features/auth/Session";
import { canAccessModule, purchaseOrderHref } from "@/features/dashboard/constants/navigation";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { get, type Row } from "@/features/modules/api-types";
import { CompanySelect } from "@/features/inventory/components/CompanySelect";
import { InventoryOverview } from "@/features/inventory/components/InventoryOverview";
import type { WorkspaceApp } from "./catalog";
import { outstandingOrders, overviewActions, overviewRequests, overviewStatuses, statusCounts } from "./overview-data";

type Summary = { total: number; by_status: Record<string, number> };
type Report = { sections?: { distributions?: Summary; inventory?: { movement_by_type: Record<string, number> } } };

function dateLabel(value: unknown) {
  if (typeof value !== "string" || !value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.valueOf()) ? "—" : date.toLocaleDateString("id-ID", { timeZone: "Asia/Bangkok" });
}

export function ModuleOverview({ app }: { app: WorkspaceApp }) {
  const user = useSession();
  const [revision, setRevision] = useState(0);
  const [companyId, setCompanyId] = useState("");
  const requests = overviewRequests(app, user, companyId);
  const first = useApiData<Row[]>(requests[0]?.path ?? null, revision);
  const second = useApiData<Row[]>(requests[1]?.path ?? null, revision);
  const third = useApiData<Row[]>(requests[2]?.path ?? null, revision);
  const fourth = useApiData<Row[]>(requests[3]?.path ?? null, revision);
  const results = [first, second, third, fourth];
  const orderSummary = useApiData<Summary>(app.key === "purchasing" && user.permissions.includes("orders.view") ? "orders/summary" : null, revision);
  const globalReport = user.roles.includes("super_admin") && user.permissions.includes("reports.view") && !companyId
    && ["inventory", "distribution"].includes(app.key);
  const report = useApiData<Report>(globalReport ? "dashboard/overview" : null, revision);
  const chart = app.key === "purchasing" ? statusCounts(orderSummary.data?.by_status)
    : app.key === "inventory" ? statusCounts(report.data?.sections?.inventory?.movement_by_type)
      : statusCounts(report.data?.sections?.distributions?.by_status);
  const chartTotal = chart.reduce((sum, [, count]) => sum + count, 0);
  const chartError = app.key === "purchasing" ? orderSummary.error : report.error;
  const chartLoading = app.key === "purchasing" ? orderSummary.loading : report.loading;
  const hasChart = app.key === "purchasing" ? user.permissions.includes("orders.view") : globalReport;
  const actions = overviewActions(app, user, companyId);
  const loading = results.some((result, index) => requests[index] && result.loading) || chartLoading;
  const outstanding = outstandingOrders(orderSummary.data?.by_status);

  return <div className="module-overview" style={{ "--overview-accent": app.color } as CSSProperties}>
    <div className="page-heading"><div><div className="eyebrow"><span className="status-dot"/> OVERVIEW</div>
      <h1>{app.name}</h1><p>Ringkasan operasional dan pekerjaan yang perlu ditindaklanjuti.</p></div>
      <Button variant="secondary" disabled={loading} onClick={() => setRevision(value => value + 1)}>Muat ulang</Button>
    </div>
    <div className="table-toolbar">
      <p className="form-hint">Semua waktu · {companyId ? "PT yang dipilih" : "Seluruh PT sesuai akses akun"}.{app.key === "inventory" ? " Stok menunjukkan kondisi saat ini." : ""}</p>
      {app.key === "inventory" && <CompanySelect compact label="Filter PT overview" value={companyId} onChange={setCompanyId}/>}
    </div>
    <div className="stats-grid">{requests.map((request, index) => {
      const result = results[index];
      const count = result.paginationTotal;
      const content = <>
        <div className="stat-top"><span>{request.label}</span><span className="stat-icon blue"><Icon name={request.icon} size={19}/></span></div>
        <strong className="stat-value">{result.loading ? "…" : result.error ? "—" : count == null ? "—" : count.toLocaleString("id-ID")}</strong>
        <small>{result.loading ? "Memuat ringkasan…" : result.status === 403 ? "Akses tidak tersedia" : result.error ? "Ringkasan gagal dimuat" : count == null ? "Ringkasan belum tersedia" : "Jumlah dokumen / jenis barang"}</small>
      </>;
      return canAccessModule(user, request.href.split("?")[0].slice(1))
        ? <Link key={request.key} className="stat-card" href={request.href} title={request.label}>{content}</Link>
        : <div key={request.key} className="stat-card">{content}</div>;
    })}{app.key === "purchasing" && user.permissions.includes("orders.view") && <div className="stat-card">
      <div className="stat-top"><span>Order belum selesai</span><span className="stat-icon blue"><Icon name="order" size={19}/></span></div>
      <strong className="stat-value">{orderSummary.loading ? "…" : orderSummary.error || outstanding == null ? "—" : outstanding.toLocaleString("id-ID")}</strong>
      <small>{orderSummary.loading ? "Memuat ringkasan…" : orderSummary.status === 403 ? "Akses tidak tersedia" : orderSummary.error ? "Ringkasan gagal dimuat" : outstanding == null ? "Ringkasan belum tersedia" : "Menunggu, dikonfirmasi, atau diterima sebagian"}</small>
    </div>}</div>
    {app.key === "inventory" && <InventoryOverview key={companyId + ":" + revision} companyId={companyId} revision={revision}/>}
    <div className="bottom-grid">
      {hasChart && <section className="panel"><div className="panel-header"><div><h2>{app.key === "inventory" ? "Jenis mutasi stok" : app.key === "distribution" ? "Status distribusi" : "Status order"}</h2><p>Jumlah transaksi · semua waktu{app.key === "purchasing" ? "" : " · seluruh PT"}</p></div></div>
        <div className="stock-list">
          {chartLoading && <p className="loading-state" role="status">Memuat ringkasan status…</p>}
          {chartError && <p className="form-error" role="alert">{chartError}</p>}
          {!chartLoading && !chartError && chart.map(([status, count]) => <div className="stock-row" key={status}>
            <span>{overviewStatuses[status] ?? status.replaceAll("_", " ")}</span>
            <progress aria-label={overviewStatuses[status] ?? status} value={count} max={Math.max(chartTotal, 1)}/><strong>{count.toLocaleString("id-ID")}</strong>
          </div>)}
          {!chartLoading && !chartError && chart.length === 0 && <p className="form-hint">Ringkasan status belum tersedia.</p>}
          {!chartLoading && !chartError && chart.length > 0 && chartTotal === 0 && <p className="form-hint">Belum ada transaksi dalam ringkasan.</p>}
        </div>
      </section>}
      <section className="panel"><div className="panel-header"><h2>Perlu ditindaklanjuti</h2></div>
        <div className="activity-list">{actions.map(action => <Link className="activity" key={action.href} href={action.href}>
          <span className="activity-icon peach"><Icon name="alert" size={16}/></span><span>{action.label}</span><Icon name="chevron" size={16}/>
        </Link>)}{actions.length === 0 && <p className="form-hint">Tidak ada tindakan yang tersedia untuk akses akun ini.</p>}</div>
      </section>
    </div>
    {requests.map((request, index) => {
      if (!request.recent) return null;
      const result = results[index];
      return <section className="panel module-panel" key={request.key}>
        <div className="panel-header"><div><h2>{request.label} terbaru</h2><p>Maksimal lima dokumen terbaru berdasarkan urutan pencatatan.</p></div></div>
        {result.loading && <p className="loading-state" role="status">Memuat dokumen…</p>}
        {result.error && <p className="form-error" role="alert">{result.error}</p>}
        {!result.loading && !result.error && result.data?.length === 0 && <p className="form-hint">Belum ada dokumen.</p>}
        {!result.loading && !result.error && !!result.data?.length && <div className="table-scroll"><table><thead><tr><th>Referensi</th><th>Tanggal</th><th>Status / aktivitas</th></tr></thead>
          <tbody>{result.data.map(row => {
            const reference = String(get(row, request.reference) ?? "#" + row.id);
            const slug = request.href.split("?")[0].slice(1);
            const href = request.key === "po" ? purchaseOrderHref(user, { slug: "purchase-orders", id: row.id })
              : canAccessModule(user, slug) ? request.href + (request.href.includes("?") ? "&" : "?") + "q=" + encodeURIComponent(reference) : null;
            const state = String(row.status ?? row.movement_type ?? "");
            return <tr key={row.id}><td>{href ? <Link className="text-link" href={href}>{reference}</Link> : reference}</td>
              <td>{dateLabel(get(row, request.date))}</td><td>{overviewStatuses[state] ?? (state ? state.replaceAll("_", " ") : "—")}</td></tr>;
          })}</tbody></table></div>}
      </section>;
    })}
  </div>;
}
