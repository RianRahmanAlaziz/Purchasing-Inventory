export const inventoryItemTypes = [
  { value: "", label: "Semua" },
  { value: "consumable", label: "Habis Pakai" },
  { value: "office_asset", label: "Aset Kantor" },
] as const;

export type InventoryItemType = typeof inventoryItemTypes[number]["value"];

export function inventoryItemType(value: string | null | undefined): InventoryItemType {
  return value === "consumable" || value === "office_asset" ? value : "";
}

export function inventoryListPath(path: string, companyId: string, itemType: InventoryItemType = "") {
  const [resource, query] = path.split("?", 2);
  const params = new URLSearchParams(query);
  if (companyId) params.set("company_id", companyId);
  if (itemType) params.set("item_type", itemType);
  return resource + (params.size ? "?" + params.toString() : "");
}
