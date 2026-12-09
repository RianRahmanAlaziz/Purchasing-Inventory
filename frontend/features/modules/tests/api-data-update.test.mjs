import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const code = ts.transpileModule(readFileSync(new URL("../hooks/useApiData.ts", import.meta.url), "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText;

function hook() {
  const state = [];
  const reads = [];
  const effects = [];
  let cursor = 0;
  const exports = {};
  const read = (path, options) => new Promise(resolve => reads.push({ path, options, resolve }));
  vm.runInNewContext(code, {
    exports, Error, AbortController,
    require(name) {
      if (name === "@/lib/api") return { api: read, apiList: (path, signal) => read(path, { signal }).then(result => result.data) };
      if (name === "react") return {
        useState(initial) {
          const index = cursor++;
          if (!(index in state)) state[index] = initial;
          return [state[index], value => { state[index] = typeof value === "function" ? value(state[index]) : value; }];
        },
        useEffect(effect, deps) {
          const index = cursor++;
          if (!state[index] || deps.some((value, key) => value !== state[index].deps[key])) {
            state[index]?.cleanup?.();
            effects.push(() => { state[index] = { deps, cleanup: effect() }; });
          }
        },
      };
      throw new Error("Unexpected dependency " + name);
    },
  });
  return { reads, render(path = "purchase-orders/approvals", revision = 0, list = true) {
    cursor = 0; effects.length = 0;
    const result = exports.useApiData(path, revision, list);
    for (const effect of effects) effect();
    return result;
  } };
}
const settle = () => new Promise(resolve => setImmediate(resolve));

test("respons keputusan dapat memperbarui cache tanpa fetch tambahan; refresh tetap mengambil data server", async () => {
  const view = hook();
  assert.equal(view.render().loading, true);
  view.reads[0].resolve({ data: [{ id: 1, status: "pending_approval" }] });
  await settle();
  const loaded = view.render();
  assert.equal(loaded.loading, false);
  loaded.updateData(rows => rows.map(row => ({ ...row, status: "approved" })));
  assert.equal(view.render().data[0].status, "approved");
  assert.equal(view.reads.length, 1);
  assert.equal(view.render("purchase-orders/approvals", 1).loading, true);
  view.reads[1].resolve({ data: [{ id: 1, status: "sent" }] });
  await settle();
  assert.equal(view.render("purchase-orders/approvals", 1).data[0].status, "sent");
  loaded.updateData(() => []);
  assert.equal(view.render("purchase-orders/approvals", 1).data.length, 1);
});

test("callback dari halaman sebelumnya tidak menimpa data path baru", async () => {
  const view = hook();
  view.render();
  view.reads[0].resolve({ data: [{ id: 1 }] });
  await settle();
  const old = view.render();
  view.render("items");
  view.reads[1].resolve({ data: [{ id: 50, name: "Tissue" }] });
  await settle();
  old.updateData(() => [{ id: 1, status: "approved" }]);
  assert.equal(view.render("items").data[0].name, "Tissue");
});

test("update sebelum data tersedia tidak menghapus loading atau hasil request yang sah", async () => {
  const view = hook();
  const pending = view.render();
  pending.updateData(() => []);
  assert.equal(view.render().loading, true);
  view.reads[0].resolve({ data: [{ id: 10 }] });
  await settle();
  assert.equal(view.render().data[0].id, 10);
  assert.equal(view.reads.length, 1);
});
