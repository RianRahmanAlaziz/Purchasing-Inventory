import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = new URL("../components/TransactionNumberField.tsx", import.meta.url);
const code = ts.transpileModule(readFileSync(source, "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function nodes(node) {
  if (!node || typeof node !== "object") return [];
  if (Array.isArray(node)) return node.flatMap(nodes);
  return [node, ...nodes(node.props?.children)];
}

function text(node) {
  if (node == null || typeof node === "boolean") return "";
  if (Array.isArray(node)) return node.map(text).join("");
  return typeof node === "object" ? text(node.props?.children) : String(node);
}

function field(initial = {}) {
  const state = [], effects = [], pending = [], timers = new Map(), requests = [], changes = [];
  let cursor = 0, timerId = 0;
  let props = { value: "", companyId: "1", onChange(value) { props.value = value; changes.push(value); }, ...initial };
  const exports = {};
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(code, {
    exports, URLSearchParams, AbortController,
    setTimeout(callback) { timers.set(++timerId, callback); return timerId; },
    clearTimeout(id) { timers.delete(id); },
    require(name) {
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "react") return {
        useId: () => "transaction-number",
        useState(initial) {
          const index = cursor++;
          if (!(index in state)) state[index] = typeof initial === "function" ? initial() : initial;
          return [state[index], value => { state[index] = typeof value === "function" ? value(state[index]) : value; }];
        },
        useEffect(callback, dependencies) {
          const index = cursor++;
          const previous = effects[index];
          if (!previous || dependencies.some((value, key) => value !== previous.dependencies[key])) {
            pending.push(() => {
              previous?.cleanup?.();
              effects[index] = { dependencies, cleanup: callback() };
            });
          }
        },
      };
      if (name === "@/lib/api") return { api(path, options) {
        return new Promise((resolve, reject) => requests.push({ path, signal: options.signal, resolve, reject }));
      } };
      throw new Error("Unexpected dependency " + name);
    },
  });
  return {
    requests, changes,
    render(next = {}) {
      cursor = 0; props = { ...props, ...next };
      const tree = exports.TransactionNumberField(props);
      while (pending.length) pending.shift()();
      return { tree, text: text(tree), input: nodes(tree).find(node => node.type === "input").props };
    },
    startTimers() {
      const callbacks = [...timers.values()]; timers.clear();
      return callbacks.map(callback => callback());
    },
  };
}

test("nomor opsional mempertahankan isian dan tidak memeriksa nomor kosong atau PT belum dipilih", () => {
  const control = field();
  let view = control.render();
  assert.equal(view.input.name, "transaction_number");
  assert.equal(view.input.maxLength, 100);
  assert.notEqual(view.input.required, true);
  view.input.onChange({ target: { value: " SJ/GA/001 " } });
  view = control.render({ companyId: "" });
  assert.equal(view.input.value, " SJ/GA/001 ");
  assert.deepEqual(control.changes, [" SJ/GA/001 "]);
  assert.equal(control.startTimers().length, 0);
  control.render({ companyId: "1", value: "   " });
  assert.equal(control.startTimers().length, 0);
  control.render({ value: "A".repeat(101) });
  assert.equal(control.startTimers().length, 0);
});

test("pemeriksaan nomor dibatasi PT dan memberi peringatan tanpa memblokir input", async () => {
  const control = field({ value: " SJ/GA?No=1&2 " });
  assert.match(control.render().text, /Memeriksa nomor transaksi/);
  const pending = control.startTimers();
  assert.equal(control.requests.length, 1);
  const query = new URLSearchParams(control.requests[0].path.split("?")[1]);
  assert.equal(query.get("company_id"), "1");
  assert.equal(query.get("transaction_number"), "SJ/GA?No=1&2");
  assert.equal(query.get("per_page"), "1");
  control.requests[0].resolve({ data: [{ id: 9 }] });
  await Promise.all(pending);
  const view = control.render();
  assert.match(view.text, /sudah digunakan.*PT yang sama/);
  assert.notEqual(view.input.disabled, true);
  assert.notEqual(view.input["aria-invalid"], true);
});

test("edit mengecualikan dokumen sendiri dan tetap menemukan distribusi lain", async () => {
  for (const rows of [[{ id: 5 }], [{ id: 5 }, { id: 7 }], [{ id: 7 }, { id: 8 }]]) {
    const control = field({ value: "SJ-001", excludeId: 5 });
    control.render();
    const pending = control.startTimers();
    assert.equal(new URLSearchParams(control.requests[0].path.split("?")[1]).get("per_page"), "2");
    control.requests[0].resolve({ data: rows });
    await Promise.all(pending);
    assert.equal(control.render().text.includes("sudah digunakan"), rows.some(row => row.id !== 5));
  }
});

test("respons lama tidak menampilkan duplikat setelah PT atau nomor berubah", async () => {
  const control = field({ value: "SJ-001" });
  control.render();
  const first = control.startTimers();
  control.render({ companyId: "2", value: "SJ-002" });
  assert.equal(control.requests[0].signal.aborted, true);
  const second = control.startTimers();
  control.requests[0].resolve({ data: [{ id: 90 }] });
  await Promise.all(first);
  assert.doesNotMatch(control.render().text, /sudah digunakan/);
  control.requests[1].resolve({ data: [] });
  await Promise.all(second);
  assert.doesNotMatch(control.render().text, /sudah digunakan|Memeriksa/);
});

test("pemeriksaan gagal tetap memberi informasi dan tidak dianggap nomor bebas duplikat", async () => {
  const control = field({ value: "SJ-001" });
  control.render();
  const pending = control.startTimers();
  control.requests[0].reject(new Error("API unavailable"));
  await Promise.all(pending);
  const view = control.render();
  assert.match(view.text, /Nomor belum dapat diperiksa/);
  assert.match(view.text, /tetap dapat menyimpan/);
  assert.notEqual(view.input.disabled, true);
});

test("mengosongkan nomor langsung menghapus peringatan lama", async () => {
  const control = field({ value: "SJ-001" });
  control.render();
  const pending = control.startTimers();
  control.requests[0].resolve({ data: [{ id: 9 }] });
  await Promise.all(pending);
  assert.match(control.render().text, /sudah digunakan/);
  assert.doesNotMatch(control.render({ value: "" }).text, /sudah digunakan|Memeriksa/);
  assert.equal(control.startTimers().length, 0);
});

test("error validasi dapat dibaca dan input dikunci selama penyimpanan", () => {
  const control = field({ error: "Maksimal 100 karakter.", busy: true });
  const view = control.render();
  assert.equal(view.input.disabled, true);
  assert.equal(view.input["aria-invalid"], true);
  assert.match(view.input["aria-describedby"], /transaction-number-error/);
  assert.match(view.text, /Maksimal 100 karakter/);
});
