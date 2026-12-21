import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const routeCode = ts.transpileModule(readFileSync(new URL("../../app/api/[...path]/route.ts", import.meta.url), "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText;

function route(upstream = () => Response.json({ data: { created_count: 1 } }, { status: 201 })) {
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

function request({ origin = "http://localhost:3000", token = "qa-token", size = 30 } = {}) {
  const bytes = new Uint8Array(size);
  return {
    method: "POST",
    headers: new Headers({ origin, host: "localhost:3000", "Content-Type": "multipart/form-data; boundary=qa", "Idempotency-Key": "726447f8-3a01-4629-b988-5f5d1719ad65" }),
    nextUrl: new URL("http://localhost:3000/api/items/import"),
    cookies: { get: () => token ? { value: token } : undefined },
    arrayBuffer: async () => bytes.buffer,
  };
}

const context = path => ({ params: Promise.resolve({ path: path.split("/") }) });

test("impor Excel melewati proxy dengan multipart dan kunci retry yang utuh", async () => {
  const { post, calls } = route();
  const response = await post(request(), context("items/import"));
  assert.equal(response.status, 201);
  assert.equal((await response.json()).data.created_count, 1);
  assert.equal(calls.length, 1);
  const [path, options, token, timeout] = calls[0];
  assert.equal(path, "items/import");
  assert.equal(token, "qa-token");
  assert.equal(timeout, 60_000);
  assert.equal(options.headers.get("Content-Type"), "multipart/form-data; boundary=qa");
  assert.equal(options.headers.get("Idempotency-Key"), "726447f8-3a01-4629-b988-5f5d1719ad65");
  assert.equal(options.body.byteLength, 30);
});

test("impor tetap menolak origin lain dan sesi yang tidak tersedia", async () => {
  const { post, calls } = route();
  assert.equal((await post(request({ origin: "https://outside.test" }), context("items/import"))).status, 403);
  assert.equal((await post(request({ token: null }), context("items/import"))).status, 401);
  assert.equal(calls.length, 0);
});

test("multipart tidak membuka endpoint JSON lain menjadi endpoint upload", async () => {
  const { post, calls } = route();
  assert.equal((await post(request(), context("items"))).status, 415);
  assert.equal((await post(request(), context("distributions"))).status, 415);
  assert.equal(calls.length, 0);
});

test("permintaan impor yang melebihi batas proxy ditolak sebelum diteruskan", async () => {
  const { post, calls } = route();
  assert.equal((await post(request({ size: 6 * 1024 * 1024 + 1 }), context("items/import"))).status, 413);
  assert.equal(calls.length, 0);
});

test("kesalahan baris Excel tetap tersedia untuk ditampilkan pada formulir impor", async () => {
  const errors = { "rows.3.kode_kategori": ["Baris 3: kode kategori tidak tersedia."] };
  const { post } = route(() => Response.json({ message: "Impor dibatalkan.", errors }, { status: 422 }));
  const response = await post(request(), context("items/import"));
  assert.equal(response.status, 422);
  assert.deepEqual((await response.json()).errors, errors);
});

test("preview memakai batas upload dan sesi yang sama tanpa membuka endpoint upload lain", async () => {
  const { post, calls } = route(() => Response.json({ data: { can_import: true, rows: [] } }));
  const response = await post(request(), context("items/import/preview"));
  assert.equal(response.status, 200);
  assert.equal(calls[0][0], "items/import/preview");
  assert.equal(calls[0][3], 60_000);
});

test("template dinamis diteruskan sebagai unduhan dengan sesi yang berizin", async () => {
  const { get } = route(() => new Response("xlsx-bytes", { headers: { "Content-Type": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "Content-Disposition": "attachment; filename=template.xlsx" } }));
  const input = request(); input.method = "GET";
  const response = await get(input, context("items/import/template"));
  assert.equal(response.status, 200);
  assert.equal(response.headers.get("Content-Disposition"), "attachment; filename=template.xlsx");
  assert.equal(await response.text(), "xlsx-bytes");
});

test("proxy meneruskan sinyal pemeliharaan tanpa membocorkan detail server", async () => {
  const { post, calls } = route(() => Response.json({code:"SYSTEM_MAINTENANCE", trace:"private"}, {
    status:503, headers:{"Retry-After":"60"},
  }));
  const response = await post(request(), context("items/import"));
  assert.equal(response.status,503);
  assert.equal(response.headers.get("Retry-After"),"60");
  const data = await response.json();
  assert.equal(data.code,"SYSTEM_MAINTENANCE");
  assert.equal(data.trace, undefined);
  assert.equal(calls.length,1);
});

test("halaman 503 HTML tidak dikirim ke browser sebagai maintenance", async () => {
  const { get } = route(() => new Response("<html>private</html>", {status:503}));
  const input = request(); input.method = "GET";
  const response = await get(input, context("health"));
  assert.equal(response.status,503);
  const data = await response.json();
  assert.equal(data.code,undefined);
  assert.doesNotMatch(data.message,/private/);
});
