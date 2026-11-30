import test from "node:test";
import assert from "node:assert/strict";
import { inventoryItemCounts } from "../utils/overview-metrics.ts";

const row = (item_id, company_id, quantity, unit = "pcs") => ({ item_id, company_id, quantity, unit, item_name: "Barang", company_name: company_id ? "PT " + company_id : null });

test("ringkasan menghitung jenis barang, bukan menjumlah pcs, kg, dan saldo PT ganda", () => {
  const balances = [row(1, 1, "1000.000"), row(1, 2, "10.000"), row(2, 1, "1.500", "kg"), row(3, 1, "0.000")];
  assert.deepEqual(inventoryItemCounts(balances, [row(1, 1, "0.000"), row(1, 2, "0.000")]), { available: 2, low: 1, unallocated: 0 });
});

test("stok lama tanpa PT tidak dianggap siap didistribusikan", () => {
  const balances = [row(1, null, "100.000"), row(1, 1, "0.000"), row(2, null, "0.000")];
  assert.deepEqual(inventoryItemCounts(balances, [row(1, null, "100.000")]), { available: 0, low: 0, unallocated: 1 });
});
