export const openingTypes = {
  vehicle: "Kendaraan",
  heavy_equipment: "Alat Berat",
  office_equipment: "Peralatan Kantor",
  building: "Gedung",
  facility: "Fasilitas",
} as const;

type Account = { roles: string[]; permissions: string[] };
export function openingAccess(user: Account) {
  const view = ["maintenance.assets.view", "maintenance.assets.view-all-companies"].every(p => user.permissions.includes(p));
  const register = view && user.roles.some(r => r === "super_admin" || r === "hr") &&
    ["maintenance.assets.register-existing", "maintenance.assets.manage-all-companies"].every(p => user.permissions.includes(p));
  return { register, importWorkbook: register && user.permissions.includes("maintenance.assets.import-existing"),
    exportWorkbook: view && user.permissions.includes("maintenance.assets.export") };
}

export type Candidate = {
  office_asset_id: number; asset_code: string; serial_number: string | null;
  item_name: string; sku: string; company_id: number; company_name: string;
  location_company_name: string; inventory_status: string;
};
export type OpeningFields = {
  companyId: string; name: string; assetType: string; reference: string;
  serial: string; location: string; notes: string; acquiredOn: string; reason: string;
};
export function openingPayload(method: "manual" | "inventory", input: OpeningFields, candidate: Candidate | null) {
  const company = method === "inventory" ? candidate?.company_id : Number(input.companyId);
  if (!company || !Number.isSafeInteger(company) || company < 1) return null;
  if (input.name.trim().length < 2 || !Object.hasOwn(openingTypes, input.assetType) || input.reason.trim().length < 10) return null;
  if (method === "manual" && !/^[A-Za-z0-9][A-Za-z0-9._/-]{0,79}$/.test(input.reference.trim())) return null;
  if (method === "inventory" && (!candidate || !Number.isSafeInteger(candidate.office_asset_id) || candidate.office_asset_id < 1)) return null;
  return {
    method, company_id: company, asset_name: input.name.trim(), asset_type: input.assetType,
    ...(method === "manual" ? { legacy_reference: input.reference.trim(), serial_number: input.serial.trim() || null }
      : { office_asset_id: candidate!.office_asset_id }),
    location: input.location.trim() || null, notes: input.notes.trim() || null,
    acquired_on: input.acquiredOn || null, reason: input.reason.trim(),
  };
}

export function assetExportPath(params: URLSearchParams) {
  const filters = new URLSearchParams();
  for (const key of ["company_id", "location_company_id", "search", "asset_type", "is_active", "without_vehicle_profile"]) {
    const value = params.get(key);
    if (value !== null && value !== "") filters.set(key, value);
  }
  const query = filters.toString();
  return "maintenance/assets/export" + (query ? "?" + query : "");
}

export function workbookFileError(file: Pick<File, "name" | "size"> | null) {
  if (!file || !/\.xlsx$/i.test(file.name) || file.size <= 0) return "Pilih file Excel .xlsx yang valid.";
  if (file.size > 5 * 1024 * 1024) return "Ukuran file maksimal 5 MB.";
  return "";
}
export type Preview = {
  file_sha256: string; total_count: number; valid_count: number; invalid_count: number;
  rows: { row: number; valid: boolean; source: Record<string, string>; errors: Record<string, string[]> }[];
};
export function canCommitPreview(preview: Preview | null) {
  return !!preview && /^[a-f0-9]{64}$/i.test(preview.file_sha256) && preview.total_count > 0 &&
    preview.total_count <= 200 && preview.valid_count === preview.total_count && preview.invalid_count === 0 &&
    preview.rows.length === preview.total_count && preview.rows.every(row => row.valid && Object.keys(row.errors).length === 0);
}
export function importBody(file: File, preview: Preview, key: string) {
  if (workbookFileError(file) || !canCommitPreview(preview)) throw Error("Preview file belum valid.");
  const body = new FormData();
  body.set("file", file);
  body.set("file_sha256", preview.file_sha256);
  body.set("idempotency_key", key);
  return body;
}

export function registeredAssetId(data: unknown): number | undefined {
  if (!data || typeof data !== "object" || !("id" in data)) return undefined;
  const id = data.id;
  return typeof id === "number" && Number.isSafeInteger(id) && id > 0 ? id : undefined;
}

export function canContinueVehicleProfile(
  asset: { id: number; is_active: boolean; asset_type: string; company?: { id: number } | null } | null,
  id: number,
  type: "vehicle" | "heavy_equipment",
  companies: readonly { id: number }[],
) {
  return !!asset && asset.id === id && asset.is_active === true && asset.asset_type === type
    && companies.some(company => company.id === asset.company?.id);
}
