import test from "node:test";
import assert from "node:assert/strict";
import { permittedOperations } from "../utils/operations.ts";

const config = {
  operations: row => row.status !== "pending_approval" ? [] : row.stage === "hr"
    ? [{ label: "Setuju", suffix: "approvals/hr/approve", permission: "po.approve.hr" }, { label: "Tolak", suffix: "approvals/hr/reject", permission: "po.reject.hr" }]
    : [{ label: "Setuju", suffix: "approvals/gm/approve", permission: "po.approve.gm" }],
};

test("antrean perlu saya proses mengecualikan tahap tanpa izin dan riwayat selesai", () => {
  const user = { permissions: ["po.approve.hr"] };
  const rows = [{ id: 1, status: "pending_approval", stage: "hr" }, { id: 2, status: "pending_approval", stage: "gm" }, { id: 3, status: "approved", stage: "hr" }];
  assert.deepEqual(rows.filter(row => permittedOperations(config, row, user).length).map(row => row.id), [1]);
  assert.deepEqual(permittedOperations(config, rows[0], user).map(operation => operation.suffix), ["approvals/hr/approve"]);
});

test("izin menolak saja tetap menjadi pekerjaan yang dapat diproses", () => {
  const operations = permittedOperations(config, { id: 1, status: "pending_approval", stage: "hr" }, { permissions: ["po.reject.hr"] });
  assert.deepEqual(operations.map(operation => operation.suffix), ["approvals/hr/reject"]);
});
