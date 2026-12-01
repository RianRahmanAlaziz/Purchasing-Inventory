import test from "node:test";
import assert from "node:assert/strict";
import { inventoryItemType, inventoryListPath } from "../utils/item-type.ts";

test("tab jenis barang mempertahankan filter PT dan parameter daftar", () => {
  const path = inventoryListPath("items?low_stock=1&per_page=5", "7", "office_asset");
  const url = new URL(path, "http://localhost/");
  assert.equal(url.searchParams.get("company_id"), "7");
  assert.equal(url.searchParams.get("item_type"), "office_asset");
  assert.equal(url.searchParams.get("low_stock"), "1");
  assert.equal(url.searchParams.get("per_page"), "5");
  assert.equal(inventoryListPath("items", "7", "consumable"), "items?company_id=7&item_type=consumable");
  assert.equal(inventoryListPath("items", "7"), "items?company_id=7");
  assert.equal(inventoryListPath("items", ""), "items");
});

test("tautan jenis barang hanya menerima klasifikasi yang tersedia", () => {
  assert.equal(inventoryItemType("office_asset"), "office_asset");
  assert.equal(inventoryItemType("consumable"), "consumable");
  for (const value of [null, undefined, "", "asset", "other"]) assert.equal(inventoryItemType(value), "");
});
