import test from "node:test";
import assert from "node:assert/strict";
import { usableQuantity } from "../utils/correction-quantities.ts";

test("pratinjau koreksi mengurangi rusak dari jumlah fisik termasuk pecahannya", () => {
  assert.equal(usableQuantity("10", "2"), "8.000");
  assert.equal(usableQuantity("0.125", "0.025"), "0.100");
  assert.equal(usableQuantity("2", "2"), "0.000");
  assert.equal(usableQuantity("999999999999999.999", "0.001"), "999999999999999.998");
});

test("jumlah kosong, negatif, pecahan berlebih, dan rusak melebihi fisik tidak menjadi stok layak pakai", () => {
  for (const pair of [["", "0"], ["1", "-1"], ["1.0001", "0"], ["1", "2"]]) assert.equal(usableQuantity(...pair), null);
});
