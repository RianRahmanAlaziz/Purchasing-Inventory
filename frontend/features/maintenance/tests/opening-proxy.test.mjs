import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const code = ts.transpileModule(readFileSync(new URL("../../../app/api/[...path]/route.ts", import.meta.url), "utf8"), {
  compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.CommonJS }
}).outputText;
const mime = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
function mockProxy(upstream) {
  const exports = {};
  const calls = [];
  vm.runInNewContext(code, { exports, Headers, Response, process: {env: {}}, require(name) {
    if (name === "next/server") return { NextResponse: Response };
    if (name === "@/lib/backend") return { sessionCookie:"session", backendRequest: async (...args) => { calls.push(args); return upstream(); } };
    throw new Error(name);
  } });
  async function request(path, method = "GET", { token = true, origin = "http://localhost", contentType = "multipart/form-data; boundary=boundary" } = {}) {
    const request = new Request("http://localhost/api/" + path, {
      method, headers: {host:"localhost", origin, "content-type":contentType},
      ...(method === "POST" ? {body:"test"} : {})
    });
    Object.defineProperties(request, {
      nextUrl: {value:new URL(request.url)},
      cookies: {value:{get: () => token ? {value:"token"} : undefined}}
    });
    return exports[method](request, {params:Promise.resolve({path:path.split("/")})});
  }
  return {request,calls};
}
test("proxy allows only exact maintenance workbook multipart routes", async () => {
  const proxy = mockProxy(() => Response.json({data:[]}));
  for (const path of ["maintenance/opening-assets/import", "maintenance/opening-assets/import/preview"]) {
    assert.equal((await proxy.request(path,"POST")).status,200);
    assert.equal(proxy.calls.at(-1)[3],60000);
    assert.match(proxy.calls.at(-1)[1].headers.get("content-type"),/multipart\/form-data; boundary=/);
  }
  assert.equal((await proxy.request("maintenance/opening-assets/import/unknown","POST")).status,415);
  assert.equal(proxy.calls.length,2);
});
test("proxy keeps auth and origin guards for Excel", async () => {
  const proxy = mockProxy(() => Response.json({data:[]}));
  assert.equal((await proxy.request("maintenance/opening-assets/import","POST",{token:false})).status,401);
  assert.equal((await proxy.request("maintenance/opening-assets/import","POST",{origin:"http://other"})).status,403);
  assert.equal(proxy.calls.length,0);
});
test("proxy accepts workbook attachment only on exact download endpoints", async () => {
  const proxy = mockProxy(() => new Response("zip-bytes",{headers:{"content-type":mime,"content-disposition":'attachment; filename="data.xlsx"'}}));
  for (const path of ["maintenance/opening-assets/import/template","maintenance/assets/export"]) {
    const response = await proxy.request(path);
    assert.equal(response.status,200);
    assert.equal(response.headers.get("cache-control"),"private, no-store");
    assert.equal(await response.text(),"zip-bytes");
  }
  assert.equal((await proxy.request("maintenance/assets/unknown")).status,502);
});
test("proxy rejects unexpected content type and disposition", async () => {
  for (const headers of [{"content-type":"text/html","content-disposition":"attachment"},{"content-type":mime,"content-disposition":"inline"}]) {
    const proxy = mockProxy(() => new Response("invalid",{headers}));
    assert.equal((await proxy.request("maintenance/assets/export")).status,502);
  }
});
