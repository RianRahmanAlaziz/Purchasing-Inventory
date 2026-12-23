export type Counts = Record<string, number> | [];
export type MaintenanceCompany = { id: number; name: string };
export type GaDashboardData = {
  company_id: number | null; company_ids?: number[]; timezone: string; as_of_utc: string; period: { from: string; to: string };
  km_compliance: { date: string; statuses: Counts; evaluated_obligations: number; on_time_percent: number | null };
  service: { plan_statuses: Counts; assets_due_or_overdue: number };
  documents: { validity_statuses: Counts; check_statuses: Counts };
  requests: { statuses: Counts }; work_orders: { statuses: Counts; open: number };
  assets: { total: number; active: number; active_by_type: Counts };
  vehicle_loans: { statuses: Counts }; disposals: { statuses: Counts };
  atk: { total_skus: number; low_stock_skus: number };
  facility: { scheduled: number; completed: number; cancelled: number; overdue: number };
  leases: { terms_in_period: number; due_today: number; date_passed: number; checked_in_period: number };
  basis: { km: string; other_statuses: string; facility: string; leases: string; requests: string };
};
export type GaFilters = { from: string; to: string; kmDate: string };
export function initialFilters(today: string): GaFilters {
  const [year,month]=today.split("-").map(Number);
  return { from:today.slice(0,7)+"-01", to:new Date(Date.UTC(year,month,0)).toISOString().slice(0,10),kmDate:today };
}
function day(value: string) {
  if(!/^\d{4}-\d{2}-\d{2}$/.test(value)) return NaN;
  const parsed=new Date(value+"T00:00:00Z");
  return Number.isFinite(parsed.valueOf()) && parsed.toISOString().slice(0,10)===value ? parsed.valueOf() : NaN;
}
export function dashboardQuery(companyId: string, filters: GaFilters, today: string) {
  const from=day(filters.from),to=day(filters.to),km=day(filters.kmDate);
  const error=!Number.isFinite(from)||!Number.isFinite(to)||filters.from<"1970-01-01"||filters.to>"9998-12-31"||to<from||to-from>365*86400000
    ? "Pilih periode yang valid, maksimal 366 hari." : !Number.isFinite(km)||filters.kmDate<"1970-01-01"||filters.kmDate>today ? "Tanggal KM harus valid dan tidak boleh melewati hari ini (WIB)." : "";
  const params=new URLSearchParams({date_from:filters.from,date_to:filters.to,km_date:filters.kmDate});
  if(companyId!=="all") params.set("company_id",companyId);
  return {error,path:(companyId==="all"||/^[1-9]\d*$/.test(companyId))&&!error?"maintenance/ga-dashboard?"+params.toString():null};
}
export function countEntries(value: unknown): [string,number][] {
  if(!value||typeof value!=="object"||Array.isArray(value)) return [];
  return Object.entries(value).filter((entry):entry is [string,number]=>typeof entry[1]==="number"&&Number.isSafeInteger(entry[1])&&entry[1]>=0);
}
export function countLabel(value: unknown) { return typeof value==="number"&&Number.isSafeInteger(value)&&value>=0 ? value.toLocaleString("id-ID") : "—"; }
export const statusLabels: Record<string,string> = {
  on_time:"Tepat waktu",late:"Terlambat",overdue:"Lewat tenggat",due:"Jatuh tempo",upcoming:"Mendatang",not_due:"Belum jatuh tempo",not_required:"Tidak diwajibkan",not_recorded:"Belum dicatat",recorded:"Tercatat",pending:"Menunggu",not_yet_due:"Belum jatuh tempo",exempt:"Dikecualikan",unknown:"Belum dapat ditentukan",not_enrolled:"Belum terdaftar",
  closed_without_wo:"Ditutup tanpa Work Order",converted_to_work_order:"Diteruskan ke Work Order",draft:"Draft",submitted:"Diajukan",requested:"Diajukan",reviewed:"Ditinjau",approved:"Disetujui",rejected:"Ditolak",cancelled:"Dibatalkan",assigned:"Ditugaskan",in_progress:"Dikerjakan",completed:"Pekerjaan selesai",closed:"Ditutup",handed_over:"Diserahkan",returned:"Dikembalikan",valid:"Berlaku",expired:"Kedaluwarsa",expiring:"Segera berakhir",missing:"Belum tersedia",scheduled:"Terjadwal",not_applicable:"Tidak berlaku",active:"Aktif",inactive:"Nonaktif",vehicle:"Kendaraan",heavy_equipment:"Alat berat",office_asset:"Aset kantor",facility:"Fasilitas",building:"Gedung",
};

/** Pure date conversion; callers obtain the current clock only after hydration. */
export function jakartaToday(now: Date): string {
  const parts = new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Jakarta", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(now);
  const part = (type: string) => parts.find(entry => entry.type === type)!.value;
  return `${part("year")}-${part("month")}-${part("day")}`;
}
export function defaultCompany(companies: MaintenanceCompany[]): string {
  return companies.length > 1 ? "all" : String(companies[0]?.id ?? "");
}
