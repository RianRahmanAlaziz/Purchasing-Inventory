import test from "node:test";
import assert from "node:assert/strict";
import { companyPayload, normalizeCompany, removeCompany } from "../utils/mutations.ts";

const first = { id: "pt-1", name: "PT Pertama", address: "", phone: "", email: "", logo: "" };
const second = { ...first, id: "pt-2", name: "PT Kedua" };

test("hapus PT aktif memilih pengganti tanpa mengubah snapshot PO", () => {
  const companies = [first, second];
  const order = { companyId: first.id, company: { ...first } };
  const result = removeCompany(companies, first.id, first.id);
  assert.deepEqual(result, { companies: [second], activeId: second.id });
  assert.equal(companies.length, 2);
  assert.deepEqual(order.company, first);
});

test("hapus PT nonaktif mempertahankan PT aktif, dan hapus terakhir menghasilkan daftar kosong", () => {
  assert.deepEqual(removeCompany([first, second], first.id, second.id), { companies: [first], activeId: first.id });
  const empty = removeCompany([first], first.id, first.id);
  assert.deepEqual(JSON.parse(JSON.stringify(empty)), { companies: [], activeId: "" });
  assert.throws(() => removeCompany([], "", "missing"), /tidak ditemukan/);
});

test("kode PO tetap tersimpan saat profil dimuat, diedit, dan disiapkan untuk API", () => {
  const company = normalizeCompany({ ...first, id: 12, po_prefix: " smt " });
  assert.equal(company.id, "12");
  assert.equal(company.po_prefix, "SMT");
  const payload = companyPayload({ ...company, address: "Alamat baru" });
  assert.equal(payload.po_prefix, "SMT");
  assert.equal(payload.address, "Alamat baru");
  assert.ok(!Object.hasOwn(payload, "id"));
  assert.equal(companyPayload({ ...company, po_prefix: "" }).po_prefix, null);
});

test("profil lama tanpa kode PO tetap kompatibel dan tidak mengirim penghapusan kode tanpa sengaja", () => {
  const old = normalizeCompany(first);
  assert.ok(!Object.hasOwn(old, "po_prefix"));
  assert.ok(!Object.hasOwn(companyPayload({ ...old, name: "PT Nama Baru" }), "po_prefix"));
  assert.equal(companyPayload({ ...first, po_prefix: null }).po_prefix, null);
  const before = { ...first, po_prefix: "RJP" };
  const snapshot = { ...before };
  const changed = companyPayload({ ...before, name: "PT Nama Terbaru", po_prefix: "URS" });
  assert.equal(changed.po_prefix, "URS");
  assert.equal(snapshot.po_prefix, "RJP");
});
