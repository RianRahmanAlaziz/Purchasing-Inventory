import test from "node:test";
import assert from "node:assert/strict";
import { activeApp, appList } from "../catalog.ts";
import { visibleNavigation } from "../../dashboard/constants/navigation.ts";

const catalog = ["inventory", "purchasing", "maintenance", "distribution", "finance", "reporting"]
  .map(key => ({ key, name: key, description: key }));
const groups = (permissions, employee_id = null) => visibleNavigation({ roles: [], permissions, employee_id });

test("katalog menyaring tujuan tanpa izin dan fitur yang belum tersedia", () => {
  const apps = appList(catalog, groups(["grn.view", "payments.view", "maintenance.ga-dashboard.view"]));
  assert.deepEqual(apps.map(app => app.key), ["inventory", "maintenance", "finance"]);
  assert.equal(activeApp(apps, "/goods-receipts").key, "inventory");
  assert.equal(activeApp(apps, "/apps/finance").key, "finance");
  assert.equal(activeApp(apps, "/invoices"), undefined);
  assert.deepEqual(appList([], groups(["reports.view"])), []);
});

test("karyawan mandiri hanya mendapat distribusi jika disertakan server", () => {
  assert.deepEqual(appList(catalog, groups([], 42)).map(app => app.key), ["distribution"]);
  assert.deepEqual(appList([], groups([], 42)), []);
});

test("laporan tetap memakai bookmark dashboard dan hak tulis saja tidak membuka menu", () => {
  const apps = appList(catalog, groups(["reports.view", "inventory.transfer.send"]));
  assert.deepEqual(apps.map(app => app.href), ["/dashboard"]);
});

const shortcuts = ["documents", "administration", "reporting"].map(key => ({ key, name: key, description: key }));
test("non-operational apps land on allowed pages while old bookmarks remain recognized", () => {
  const apps = appList(shortcuts, groups(["documents.view", "users.view", "reports.view"]));
  assert.deepEqual(apps.map(app => app.href), ["/receipts", "/users", "/dashboard"]);
  for (const app of apps) {
    assert.equal(activeApp(apps, "/apps/" + app.key), app);
    assert.equal(activeApp(apps, app.href), app);
  }
  assert.equal(activeApp(apps, "/items"), undefined);
  assert.deepEqual(appList(shortcuts, groups(["documents.manage", "users.create"])), []);
});

test("Maintenance only exposes the implemented permitted dashboard and its old app alias", () => {
  const apps = appList(catalog, groups(["maintenance.ga-dashboard.view"]));
  assert.equal(apps.length, 1); assert.equal(apps[0].icon, "settings"); assert.equal(apps[0].href, "/maintenance-dashboard");
  assert.equal(activeApp(apps, "/apps/maintenance"), apps[0]);
  assert.equal(activeApp(apps, "/maintenance-dashboard"), apps[0]);
  assert.deepEqual(appList(catalog, groups(["maintenance.assets.view", "maintenance.ga-reports.export"])), []);
});

test("Maintenance asset access requires both read permissions", () => {
  const apps = appList(catalog, groups([
    "maintenance.assets.view",
    "maintenance.assets.view-all-companies",
  ]));

  assert.equal(apps.length, 1);
  assert.equal(apps[0].href, "/maintenance-assets");
  assert.equal(
    activeApp(apps, "/maintenance-assets")?.key,
    "maintenance"
  );

  assert.deepEqual(
    appList(catalog, groups(["maintenance.assets.view"])),
    []
  );

  assert.deepEqual(
    appList(catalog, groups([
      "maintenance.assets.view-all-companies",
    ])),
    []
  );
});

test("Maintenance vehicle access requires both read permissions", () => {
  const apps = appList(catalog, groups([
    "maintenance.vehicles.view",
    "maintenance.vehicles.view-all-companies",
  ]));

  assert.equal(apps.length, 1);
  assert.equal(apps[0].href, "/maintenance-vehicles");

  for (const permission of [
    "maintenance.vehicles.view",
    "maintenance.vehicles.view-all-companies",
  ]) {
    assert.deepEqual(appList(catalog, groups([permission])), []);
  }
});
