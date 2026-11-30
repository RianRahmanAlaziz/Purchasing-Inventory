import test from "node:test";
import assert from "node:assert/strict";
import { canAccessModule } from "../../dashboard/constants/navigation.ts";

const user = (roles, permissions) => ({ id: 1, name: "Petugas", email: "qa@example.test", roles, permissions, employee_id: null });

test("role saja tidak otomatis membuka transfer atau aset kantor", () => {
  for (const role of ["super_admin", "staff_hr", "staff_hr_ga", "hr", "general_manager"]) {
    assert.equal(canAccessModule(user([role], []), "inventory-transfers"), false);
    assert.equal(canAccessModule(user([role], []), "assets"), false);
  }
});

test("menu transfer dan aset mengikuti permission masing-masing", () => {
  assert.equal(canAccessModule(user(["petugas_kustom"], ["inventory.transfer.view"]), "inventory-transfers"), true);
  assert.equal(canAccessModule(user(["petugas_kustom"], ["inventory.transfer.view"]), "assets"), false);
  assert.equal(canAccessModule(user(["staff_hr_ga"], ["assets.view"]), "assets"), true);
  assert.equal(canAccessModule(user(["staff_hr_ga"], ["assets.view"]), "inventory-transfers"), false);
});

test("permission mutasi saja tidak membuka daftar persediaan yang belum diizinkan", () => {
  assert.equal(canAccessModule(user(["staff_hr_ga"], ["inventory.transfer.send"]), "inventory-transfers"), false);
  assert.equal(canAccessModule(user(["staff_hr_ga"], ["assets.manage"]), "assets"), false);
});

test("menu kategori mengikuti categories.view, bukan nama role atau categories.manage saja", () => {
  for (const role of ["super_admin", "staff_hr_ga", "staff_hr", "hr", "general_manager", "petugas_kustom"]) {
    assert.equal(canAccessModule(user([role], []), "categories"), false);
    assert.equal(canAccessModule(user([role], ["categories.manage"]), "categories"), false);
    assert.equal(canAccessModule(user([role], ["categories.view"]), "categories"), true);
    assert.equal(canAccessModule(user([role], ["categories.view", "categories.manage"]), "categories"), true);
  }
});

test("delegasi kategori tidak membuka master data lainnya untuk non-super-admin", () => {
  const permissions = ["categories.view", "categories.manage", "companies.view", "suppliers.view", "taxes.view", "departments.view", "employees.view"];
  const restricted = ["companies", "suppliers", "tax-types", "tax-rates", "departments", "employees"];
  for (const role of ["staff_hr_ga", "staff_hr", "hr", "general_manager", "petugas_kustom"]) {
    const actor = user([role], permissions);
    assert.equal(canAccessModule(actor, "categories"), true);
    for (const slug of restricted) assert.equal(canAccessModule(actor, slug), false);
  }
  for (const slug of restricted) assert.equal(canAccessModule(user(["super_admin"], permissions), slug), true);
});
