import test from "node:test";
import assert from "node:assert/strict";
import { maintenanceDelay, retryDelay, operationalFetch, onOutage } from "../availability.ts";

test("Retry-After menerima detik atau tanggal HTTP", () => {
  assert.equal(retryDelay("90"), 90000);
  assert.equal(retryDelay("Thu, 01 Jan 1970 00:01:00 GMT", 5000), 55000);
  assert.equal(retryDelay("invalid"), 0);
});

test("hanya 503 bertanda menghentikan operasi", async () => {
  for (const status of [401,403,500,502]) {
    assert.equal(await maintenanceDelay(Response.json({code:"SYSTEM_MAINTENANCE"}, {status})), null);
  }
  assert.equal(await maintenanceDelay(new Response("<html>", {status:503})), null);
  assert.equal(await maintenanceDelay(Response.json({code:"storage_write_failed"}, {status:503})), null);
});

test("mutasi saat gangguan tidak dikirim dua kali", async t => {
  const fetch = t.mock.method(globalThis, "fetch", async () =>
    Response.json({code:"SYSTEM_MAINTENANCE"}, {status:503,headers:{"Retry-After":"75"}}));
  const notify = t.mock.fn();
  const stop = onOutage(notify);
  const response = await operationalFetch("/api/items", {method:"POST"});
  assert.equal(response.status, 503);
  assert.equal((await response.json()).code, "SYSTEM_MAINTENANCE");
  assert.equal(notify.mock.callCount(), 1);
  for (const method of ["GET","POST","PATCH","PUT","DELETE"]) {
    await assert.rejects(operationalFetch("/api/items",{method}), /pemeliharaan/);
  }
  assert.equal(fetch.mock.callCount(), 1);
  stop();
});
