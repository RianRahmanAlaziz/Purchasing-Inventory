import test from "node:test";
import assert from "node:assert/strict";
import { openingAccess, openingPayload, assetExportPath, workbookFileError, canCommitPreview, importBody } from "../opening-asset-data.ts";

const view = ["maintenance.assets.view", "maintenance.assets.view-all-companies"];
const register = [...view, "maintenance.assets.register-existing", "maintenance.assets.manage-all-companies"];
const full = [...register, "maintenance.assets.import-existing", "maintenance.assets.export"];
const fields = { companyId: "2", name: " Mobil operasional ", assetType: "vehicle", reference: "GA-001", serial: "001", location: "", notes: "", acquiredOn: "", reason: "Pendataan aset kantor" };
const candidate = { office_asset_id: 123, asset_code: "INV-001", company_id: 3, serial_number: "999" };
const valid = { file_sha256: "a".repeat(64), total_count: 1, valid_count: 1, invalid_count: 0, rows: [{row: 2, valid: true, errors: {}, source: {}}] };

test("asset permissions mirror backend role and cumulative permissions", () => {
  assert.deepEqual(openingAccess({roles:["hr"], permissions:full}), {register:true, importWorkbook:true, exportWorkbook:true});
  assert.deepEqual(openingAccess({roles:["super_admin"], permissions:register}), {register:true, importWorkbook:false, exportWorkbook:false});
  assert.deepEqual(openingAccess({roles:["warehouse"], permissions:full}), {register:false, importWorkbook:false, exportWorkbook:true});
  assert.deepEqual(openingAccess({roles:["super_admin"], permissions:["maintenance.assets.import-existing", "maintenance.assets.export"]}), {register:false, importWorkbook:false, exportWorkbook:false});
});
test("manual registration sends only allowed identity fields", () => {
  assert.deepEqual(openingPayload("manual", fields, null), {
    method:"manual", company_id:2, asset_name:"Mobil operasional", asset_type:"vehicle", legacy_reference:"GA-001",
    serial_number:"001", location:null, notes:null, acquired_on:null, reason:"Pendataan aset kantor"
  });
});
test("inventory uses selected owner and omits prohibited manual attributes", () => {
  const payload = openingPayload("inventory", fields, candidate);
  assert.equal(payload.company_id, 3);
  assert.equal(payload.office_asset_id, 123);
  assert.ok(!("legacy_reference" in payload));
  assert.ok(!("serial_number" in payload));
});
test("invalid reference, type, missing candidate and company prevented", () => {
  for (const next of [{reference:"a b"}, {assetType:"unknown"}, {companyId:""}, {reason:"a"}]) {
    assert.equal(openingPayload("manual", {...fields,...next}, null), null);
  }
  assert.equal(openingPayload("inventory", fields, null), null);
});
test("export excludes pagination and preserves PT, type, status and search", () => {
  const result = assetExportPath(new URLSearchParams({page:"2",per_page:"15",company_id:"3",asset_type:"vehicle",is_active:"0",search:"Mobil & alat"}));
  const params = new URLSearchParams(result.split("?")[1]);
  assert.equal(params.get("company_id"),"3"); assert.equal(params.get("asset_type"),"vehicle");
  assert.equal(params.get("is_active"),"0"); assert.equal(params.get("search"),"Mobil & alat");
  assert.ok(!params.has("page")); assert.ok(!params.has("per_page"));
  assert.equal(assetExportPath(new URLSearchParams({page:"1"})), "maintenance/assets/export");
});
test("file extension and size checks", () => {
  assert.equal(workbookFileError({name:"data.XLSX",size:5*1024*1024}), "");
  for(const file of [null,{name:"data.csv",size:1},{name:"data.xlsx",size:0},{name:"data.xlsx",size:5*1024*1024+1}]) assert.ok(workbookFileError(file));
});
test("preview must have all rows valid, exact count and server hash", () => {
  assert.equal(canCommitPreview(valid), true);
  for(const preview of [null,{...valid,invalid_count:1},{...valid,total_count:2},{...valid,file_sha256:"?"},{...valid,rows:[{...valid.rows[0],valid:false}]},{...valid,rows:[{...valid.rows[0],errors:{name:["Invalid"]}}]}]) assert.equal(canCommitPreview(preview), false);
});
test("import attaches same file, exact preview hash and stable idempotency key", () => {
  const file = new File(["abc"],"data.xlsx");
  const key = "a0000000-0000-4000-8000-000000000000";
  const body = importBody(file, valid, key);
  assert.equal(body.get("file"),file);
  assert.equal(body.get("file_sha256"), valid.file_sha256);
  assert.equal(body.get("idempotency_key"),key);
  assert.throws(() => importBody(file,{...valid,invalid_count:1}, key));
});
