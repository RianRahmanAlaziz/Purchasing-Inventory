import test from "node:test";
import assert from "node:assert/strict";
import { activeApp, appList } from "../catalog.ts";
import { visibleNavigation } from "../../dashboard/constants/navigation.ts";

const catalog = ["inventory", "purchasing", "maintenance", "distribution", "finance", "reporting"]
  .map(key => ({key, name:key, description:key}));
const groups = (permissions, employee_id = null) => visibleNavigation({roles:[],permissions,employee_id});

test("katalog menyaring tujuan tanpa izin dan fitur yang belum tersedia", () => {
  const apps = appList(catalog, groups(["grn.view","payments.view","maintenance.ga-dashboard.view"]));
  assert.deepEqual(apps.map(app => app.key), ["inventory","finance"]);
  assert.equal(activeApp(apps,"/goods-receipts").key,"inventory");
  assert.equal(activeApp(apps,"/apps/finance").key,"finance");
  assert.equal(activeApp(apps,"/invoices"),undefined);
  assert.deepEqual(appList([],groups(["reports.view"])),[]);
});

test("karyawan mandiri hanya mendapat distribusi jika disertakan server", () => {
  assert.deepEqual(appList(catalog,groups([],42)).map(app => app.key),["distribution"]);
  assert.deepEqual(appList([],groups([],42)),[]);
});

test("laporan tetap memakai bookmark dashboard dan hak tulis saja tidak membuka menu", () => {
  const apps = appList(catalog,groups(["reports.view","inventory.transfer.send"]));
  assert.deepEqual(apps.map(app => app.href),["/dashboard"]);
});
