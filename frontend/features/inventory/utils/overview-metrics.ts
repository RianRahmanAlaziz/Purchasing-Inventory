export type InventoryBalanceRow = {
  item_id: number; item_name: string; company_id: number | null; company_name: string | null; quantity: string; unit?: string;
};

export function inventoryItemCounts(balances: InventoryBalanceRow[], lowStock: InventoryBalanceRow[]) {
  const available = new Set(balances.filter(row => row.company_id !== null && Number(row.quantity) > 0).map(row => row.item_id));
  const low = new Set(lowStock.filter(row => row.company_id !== null).map(row => row.item_id));
  const unallocated = new Set(balances.filter(row => row.company_id === null && Number(row.quantity) > 0).map(row => row.item_id));
  return { available: available.size, low: low.size, unallocated: unallocated.size };
}
