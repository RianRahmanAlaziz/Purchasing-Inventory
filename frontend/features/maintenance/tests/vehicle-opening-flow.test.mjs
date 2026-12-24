import test from "node:test";
import assert from "node:assert/strict";
import { canContinueVehicleProfile, registeredAssetId, openingAccess } from "../opening-asset-data.ts";

const asset = { id: 42, is_active: true, asset_type: "vehicle", company: { id: 2 } };
test("new vehicle profile uses the persisted asset ID from the registration response", () => {
  assert.equal(registeredAssetId({id: 42, asset_code:"OA-2-000001"}), 42);
  for (const invalid of [null, {}, {id: "42"}, {id: 0}, {id: -1}, {id: NaN}, {id: 1.5}]) {
    assert.equal(registeredAssetId(invalid), undefined);
  }
});
test("profile continuation requires matching identity, active status, allowed company and type", () => {
  assert.equal(canContinueVehicleProfile(asset, 42, "vehicle", [{id:2}]), true);
  for (const invalid of [null, {...asset,id:41}, {...asset,is_active:false}, {...asset,asset_type:"office_equipment"}, {...asset,company:null}, {...asset,company:{id:3}}]) {
    assert.equal(canContinueVehicleProfile(invalid, 42, "vehicle", [{id:2}]), false);
  }
  assert.equal(canContinueVehicleProfile(asset, 42, "heavy_equipment", [{id:2}]), false);
  assert.equal(canContinueVehicleProfile({...asset, asset_type:"heavy_equipment"}, 42, "heavy_equipment", [{id:2}]), true);
  assert.equal(canContinueVehicleProfile(asset, 42, "vehicle", []), false);
});
test("vehicle users with read or profile permissions alone cannot register opening assets", () => {
  assert.equal(openingAccess({
    roles:["hr"],
    permissions:["maintenance.assets.view","maintenance.assets.view-all-companies","maintenance.vehicles.manage","maintenance.vehicles.manage-all-companies"]
  }).register, false);
});
