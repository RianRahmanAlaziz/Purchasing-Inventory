"use client";

import { startTransition, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { useSession } from "@/features/auth/Session";
import { canAccessModule } from "@/features/dashboard/constants/navigation";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { operationalFetch } from "@/lib/availability";
import type { ApiUser } from "@/lib/api";
import { countEntries, countLabel, dashboardQuery, defaultCompany, initialFilters, jakartaToday, statusLabels, type GaDashboardData, type MaintenanceCompany } from "./dashboard-data";
import "./maintenance.css";

function StatusList({value}: {value:unknown}) {
  const entries=countEntries(value);
  return entries.length ? <dl className="ga-counts">{entries.map(([status,count])=><div key={status}><dt>{statusLabels[status]??status.replaceAll("_"," ")}</dt><dd>{countLabel(count)}</dd></div>)}</dl> : <p className="form-hint ga-empty">Belum ada data status.</p>;
}
function Panel({title,note,children}: {title:string;note:string;children:React.ReactNode}) {
  return <section className="panel"><div className="panel-header"><div><h2>{title}</h2><p>{note}</p></div></div><div className="ga-panel-body">{children}</div></section>;
}
export function GaDashboard() {
  const user=useSession();
  const [today,setToday]=useState("");
  useEffect(()=>{
    const tick=()=>startTransition(()=>setToday(jakartaToday(new Date())));
    tick();
    const timer=window.setInterval(tick,60000);
    document.addEventListener("visibilitychange",tick);
    return ()=>{window.clearInterval(timer);document.removeEventListener("visibilitychange",tick);};
  },[]);
  if(!canAccessModule(user,"maintenance-dashboard")) return <p className="form-error" role="alert">Anda tidak memiliki izin membuka Dashboard Maintenance &amp; GA.</p>;
  return today ? <ScopedDashboard today={today} user={user}/> : <div className="ga-dashboard"><div className="page-heading"><h1>Dashboard Maintenance &amp; GA</h1></div><p className="loading-state" role="status">Menyiapkan filter tanggal WIB…</p></div>;
}
export function ScopedDashboard({today,user}: {today:string;user:ApiUser}) {
  const [revision,setRevision]=useState(0);
  const [selection,setSelection]=useState<string|null>(null);
  const [chosenFilters,setFilters]=useState<ReturnType<typeof initialFilters>|null>(null);
  const filters=chosenFilters??initialFilters(today);
  const lookup=useApiData<MaintenanceCompany[]>("maintenance/ga-dashboard/companies",revision);
  const companies=!lookup.loading&&!lookup.error&&Array.isArray(lookup.data)?lookup.data:[];
  const companyId=selection===null ? lookup.meta?.maintenance_scope_mode==="all"&&companies.length?"all":defaultCompany(companies) : selection==="all"&&companies.length>0?"all":companies.some(company=>String(company.id)===selection)?selection:"";
  const query=dashboardQuery(companyId,filters,today);
  const summary=useApiData<GaDashboardData>(query.path,revision);
  const report=!summary.loading&&!summary.error&&(companyId==="all"?summary.data?.company_id===null:summary.data?.company_id===Number(companyId))?summary.data:null;
  const [exportState,setExportState]=useState<{path:string;error:string;busy:boolean}|null>(null);
  const exportController=useRef<AbortController|null>(null);
  useEffect(()=>()=>{exportController.current?.abort();},[query.path]);
  const exportBusy=exportState?.path===query.path&&exportState.busy;
  async function exportCsv() {
    if(!query.path||!report||exportBusy) return;
    const path=query.path;
    const controller=new AbortController();exportController.current=controller;
    setExportState({path,error:"",busy:true});
    try {
      const response=await operationalFetch("/api/"+path.replace("ga-dashboard?","ga-dashboard/export?"),{signal:controller.signal,cache:"no-store"});
      if(response.status===401){window.location.replace("/login");return;}
      if(response.status===403)setRevision(value=>value+1);
      if(!response.ok){const payload:unknown=await response.json().catch(()=>null);throw new Error(response.status===403?"Izin ekspor atau akses PT sudah tidak tersedia.":payload&&typeof payload==="object"&&"message" in payload&&typeof payload.message==="string"?payload.message:"Ekspor gagal. Coba lagi.");}
      if(response.headers.get("content-type")?.split(";")[0].trim().toLowerCase()!=="text/csv")throw new Error("Server tidak mengembalikan berkas CSV yang valid.");
      const blob=await response.blob();if(controller.signal.aborted)return;
      const url=URL.createObjectURL(blob);const link=document.createElement("a");link.href=url;link.download="ga-dashboard.csv";link.click();URL.revokeObjectURL(url);
      setExportState({path,error:"",busy:false});
    } catch(cause){if(!controller.signal.aborted)setExportState({path,error:cause instanceof Error?cause.message:"Ekspor gagal. Periksa koneksi Anda.",busy:false});}
  }
  const kpis=report?[
    ["Total aset",report.assets?.total,"box"],["Aset aktif",report.assets?.active,"check"],
    ["Aset perlu servis",report.service?.assets_due_or_overdue,"settings"],["SKU ATK menipis",report.atk?.low_stock_skus,"alert"],
  ] as const:[];
  const emptyScope=!lookup.loading&&!lookup.error&&companies.length===0;
  return <div className="ga-dashboard">
    <div className="page-heading"><div><div className="eyebrow"><span className="status-dot"/> MAINTENANCE &amp; GA</div><h1>Dashboard Maintenance &amp; GA</h1><p>Ringkasan operasional berdasarkan PT yang dapat Anda akses.</p></div><div className="ga-actions">
      <Button variant="secondary" onClick={()=>setRevision(value=>value+1)} disabled={lookup.loading||summary.loading}>Muat ulang</Button>
      {user.permissions.includes("maintenance.ga-reports.export")&&<Button variant="secondary" disabled={!report||exportBusy} onClick={()=>void exportCsv()}><Icon name="download" size={16}/>{exportBusy?"Menyiapkan CSV…":"Ekspor CSV"}</Button>}
    </div></div>
    <section className="panel ga-filters" aria-label="Filter dashboard GA">
      <label>PT<select aria-label="PT Maintenance" value={companyId} disabled={lookup.loading||!!lookup.error||!companies.length} onChange={event=>setSelection(event.target.value)}>
        {companies.length>0&&<option value="all">Semua PT</option>}{!companyId&&<option value="">{lookup.loading?"Memuat PT…":"Pilih PT"}</option>}{companies.map(company=><option key={company.id} value={String(company.id)}>{company.name}</option>)}</select></label>
      <label>Periode mulai<input aria-label="Periode mulai" type="date" min="1970-01-01" value={filters.from} onChange={event=>setFilters({...filters,from:event.target.value})}/></label>
      <label>Periode hingga<input aria-label="Periode hingga" type="date" min={filters.from||"1970-01-01"} value={filters.to} onChange={event=>setFilters({...filters,to:event.target.value})}/></label>
      <label>Tanggal KM (WIB)<input aria-label="Tanggal KM" type="date" min="1970-01-01" max={today} value={filters.kmDate} onChange={event=>setFilters({...filters,kmDate:event.target.value})}/></label>
    </section>
    {lookup.loading&&<p role="status" className="loading-state">Memuat PT sesuai akses Maintenance…</p>}
    {lookup.error&&<p className="form-error" role="alert">{lookup.status===403?"Anda tidak memiliki akses Maintenance yang diperlukan.":lookup.error}</p>}
    {emptyScope&&<section className="panel ga-message"><Icon name="company"/><h2>Belum ada akses PT Maintenance</h2><p>Minta administrator menetapkan scope PT Maintenance untuk akun Anda, lalu muat ulang. Mode PT tertentu tanpa pilihan tidak memberikan akses.</p></section>}
    {!lookup.loading&&!lookup.error&&companies.length>0&&!companyId&&<p className="form-error" role="alert">PT yang dipilih tidak lagi tersedia. Pilih PT lain yang dapat Anda akses.</p>}
    {query.error&&<p className="form-error" role="alert">{query.error}</p>}
    {summary.loading&&<p role="status" className="loading-state">Memuat ringkasan PT…</p>}
    {summary.error&&<p className="form-error" role="alert">{summary.status===403?"Akses PT atau izin dashboard tidak tersedia. Muat ulang daftar PT untuk memeriksa akses terbaru.":summary.error}</p>}
    {!summary.loading&&!summary.error&&summary.data&&!report&&<p className="form-error" role="alert">Respons ringkasan tidak sesuai PT yang dipilih.</p>}
    {exportState?.path===query.path&&exportState.error&&<p className="form-error" role="alert">{exportState.error}</p>}
    {report&&<>
      <p className="form-hint ga-basis">Snapshot saat ini · {report.as_of_utc ? new Date(report.as_of_utc).toLocaleString("id-ID",{timeZone:"Asia/Jakarta"}) : "—"} WIB. Filter periode berlaku untuk inspeksi fasilitas dan termin sewa; tanggal KM berlaku untuk kepatuhan KM.</p>
      <div className="stats-grid">{kpis.map(([label,value,icon])=><div className="stat-card" key={label}><div className="stat-top"><span>{label}</span><span className="stat-icon blue"><Icon name={icon} size={19}/></span></div><strong className="stat-value">{countLabel(value)}</strong></div>)}</div>
      <div className="ga-grid">
        <Panel title="Kepatuhan KM kendaraan" note={"Tanggal kewajiban "+report.km_compliance?.date+" · bukan transaksi dalam periode"}>
          <p className="ga-percent"><strong>{report.km_compliance?.on_time_percent==null?"—":report.km_compliance.on_time_percent.toLocaleString("id-ID")+"%"}</strong> tepat waktu</p>
          <p className="form-hint">{report.km_compliance?.on_time_percent==null?"Belum ada kewajiban yang terevaluasi.":countLabel(report.km_compliance.evaluated_obligations)+" kewajiban terevaluasi oleh backend."}</p><StatusList value={report.km_compliance?.statuses}/>
        </Panel>
        <Panel title="Jadwal servis" note="Snapshot status rencana servis aset aktif"><StatusList value={report.service?.plan_statuses}/></Panel>
        <Panel title="Masa berlaku dokumen" note="Snapshot validitas dokumen aset aktif"><StatusList value={report.documents?.validity_statuses}/></Panel>
        <Panel title="Pemeriksaan dokumen" note="Snapshot jadwal pemeriksaan, berbeda dari masa berlaku"><StatusList value={report.documents?.check_statuses}/></Panel>
        <Panel title="Maintenance Request" note="Snapshot status pada PT terverifikasi"><StatusList value={report.requests?.statuses}/></Panel>
        <Panel title="Work Order" note={countLabel(report.work_orders?.open)+" WO masih terbuka menurut backend"}><StatusList value={report.work_orders?.statuses}/></Panel>
        <Panel title="Peminjaman kendaraan" note="Snapshot status peminjaman"><StatusList value={report.vehicle_loans?.statuses}/></Panel>
        <Panel title="Asset Disposal" note="Snapshot; scope PT pemilik dan lokasi harus terpenuhi"><StatusList value={report.disposals?.statuses}/></Panel>
        <Panel title="Jenis aset aktif" note="Snapshot register aset Maintenance"><StatusList value={report.assets?.active_by_type}/></Panel>
        <Panel title="Persediaan ATK" note="Snapshot stok per PT; mengikuti batas minimum backend"><dl className="ga-counts"><div><dt>SKU ATK terdaftar</dt><dd>{countLabel(report.atk?.total_skus)}</dd></div></dl></Panel>
        <Panel title="Inspeksi fasilitas" note={"Tanggal jadwal "+report.period.from+" sampai "+report.period.to}><dl className="ga-counts">{[["Terjadwal",report.facility?.scheduled],["Selesai",report.facility?.completed],["Dibatalkan",report.facility?.cancelled],["Jadwal terlewati",report.facility?.overdue]].map(([label,value])=><div key={label}><dt>{label}</dt><dd>{countLabel(value)}</dd></div>)}</dl></Panel>
        <Panel title="Monitoring termin sewa gedung" note={"Tanggal jatuh tempo "+report.period.from+" sampai "+report.period.to}><dl className="ga-counts">{[["Termin dalam periode",report.leases?.terms_in_period],["Jatuh tempo hari ini",report.leases?.due_today],["Tanggal jatuh tempo terlewati",report.leases?.date_passed],["Termin diperiksa dalam periode",report.leases?.checked_in_period]].map(([label,value])=><div key={label}><dt>{label}</dt><dd>{countLabel(value)}</dd></div>)}</dl><p className="form-hint">Tanggal jatuh tempo terlewati tidak menunjukkan status pembayaran atau tagihan belum lunas.</p></Panel>
      </div>
    </>}
  </div>;
}
