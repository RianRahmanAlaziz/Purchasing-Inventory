import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const routeCode = ts.transpileModule(readFileSync(new URL("../../app/api/[...path]/route.ts", import.meta.url), "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText;

function route(upstream = () => new Response("metric,value\nassets.total,2", {headers:{"Content-Type":"text/csv; charset=UTF-8","Content-Disposition":"attachment; filename=ga-dashboard.csv"}})) {
  const calls = [];
  class ProxyResponse extends Response {
    cookies = { set() {}, delete() {} };
    static json(value, options) {
      return new ProxyResponse(JSON.stringify(value), { ...options, headers: { ...options?.headers, "Content-Type": "application/json" } });
    }
  }
  const exports = {};
  vm.runInNewContext(routeCode, {
    exports,
    Headers,
    Date,
    process: { env: { APP_ORIGIN: "http://localhost:3000" } },
    require(name) {
      if (name === "next/server") return { NextResponse: ProxyResponse };
      if (name === "@/lib/backend") return {
        sessionCookie: "ris_session",
        backendRequest(...args) { calls.push(args); return upstream(...args); },
      };
      throw new Error("Unexpected route dependency: " + name);
    },
  });
  return { post: exports.POST, get: exports.GET, calls };
}


const context=path=>({params:Promise.resolve({path:path.split("/")})});
const path="maintenance/ga-dashboard/export";
function request({token="test-token",method="GET",origin="http://localhost:3000",contentType="application/json",query="?company_id=2&date_from=2026-12-01&date_to=2026-12-31&km_date=2026-12-20"}={}){
 return {method,headers:new Headers({origin,host:"localhost:3000","Content-Type":contentType}),nextUrl:new URL("http://localhost:3000/api/"+path+query),cookies:{get:()=>token?{value:token}:undefined},arrayBuffer:async()=>new Uint8Array([1]).buffer};
}
test("GA CSV export forwards filters and authentication with private download headers",async()=>{
 const r=route(),response=await r.get(request(),context(path));
 assert.equal(response.status,200);assert.match(await response.text(),/assets.total,2/);
 assert.equal(r.calls[0][0],path+request().nextUrl.search);assert.equal(r.calls[0][2],"test-token");
 assert.equal(response.headers.get("cache-control"),"private, no-store");assert.equal(response.headers.get("x-content-type-options"),"nosniff");assert.match(response.headers.get("content-disposition"),/^attachment/);
});
test("GA export keeps unauthorized and forbidden responses as JSON",async()=>{
 const guest=route();assert.equal((await guest.get(request({token:null}),context(path))).status,401);assert.equal(guest.calls.length,0);
 for(const status of [401,403]){const r=route(()=>Response.json({message:"Akses ditolak"},{status}));const response=await r.get(request(),context(path));assert.equal(response.status,status);assert.match(response.headers.get("content-type"),/json/);}
});
test("GA export passes system maintenance and Retry-After without leaking upstream payload",async()=>{
 const r=route(()=>Response.json({code:"SYSTEM_MAINTENANCE",trace:"private"},{status:503,headers:{"Retry-After":"30"}}));const response=await r.get(request(),context(path));
 assert.equal(response.status,503);assert.equal(response.headers.get("retry-after"),"30");const data=await response.json();assert.equal(data.code,"SYSTEM_MAINTENANCE");assert.equal(data.trace,undefined);
});
test("Maintenance binary allowlist is exact and validates CSV MIME and attachment",async()=>{
 for(const routePath of ["maintenance/ga-reports/audit/export","maintenance/ga-dashboard/export/extra","maintenance/leases/1/files/1/download"]){assert.equal((await route().get(request(),context(routePath))).status,502);}
 for(const headers of [{"Content-Type":"text/html","Content-Disposition":"attachment"},{"Content-Type":"text/csv"},{"Content-Type":"text/csv","Content-Disposition":"inline"}]){
 const r=route(()=>new Response("private",{headers}));assert.equal((await r.get(request(),context(path))).status,502);}
});
test("Maintenance multipart stays closed and mutating origin validation remains enforced",async()=>{
 const r=route();assert.equal((await r.post(request({method:"POST",contentType:"multipart/form-data; boundary=qa"}),context("maintenance/leases/1/files"))).status,415);
 assert.equal((await r.post(request({method:"POST",origin:"https://evil.test"}),context(path))).status,403);assert.equal(r.calls.length,0);
});
