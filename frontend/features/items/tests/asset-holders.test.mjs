import test from "node:test";
import assert from "node:assert/strict";
import { assetHolderSummary } from "../utils/asset-holders.ts";

test("PIC menunjukkan jumlah unit dan PT tanpa menggabungkan pemegang antar-PT", () => {
  assert.equal(assetHolderSummary([
    { holder_name: "Budi", company_name: "PT Radian", quantity: 2 },
    { holder_name: "Budi", company_name: "PT Samoto", quantity: 1 },
    { holder_name: "Aida", company_name: "PT Samoto", quantity: 3 },
  ]), "Budi · PT Radian (2 unit); Budi · PT Samoto (1 unit); Aida · PT Samoto (3 unit)");
});

test("PIC yang tidak tersedia dibedakan dari aset yang belum ditugaskan", () => {
  assert.equal(assetHolderSummary(undefined), "—");
  assert.equal(assetHolderSummary(null), "—");
  assert.equal(assetHolderSummary([]), "Belum ada pemegang");
  assert.equal(assetHolderSummary([null, { holder_name: "", quantity: 1 }, { holder_name: "Budi", quantity: 0 }]), "Belum ada pemegang");
});
