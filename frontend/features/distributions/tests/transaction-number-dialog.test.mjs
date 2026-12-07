import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { randomUUID } from "node:crypto";
import vm from "node:vm";
import ts from "typescript";

const source = new URL("../components/DistributionTransactionNumberDialog.tsx", import.meta.url);
const code = ts.transpileModule(readFileSync(source, "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function nodes(node) {
  if (Array.isArray(node)) return node.flatMap(nodes);
  if (!node || typeof node !== "object") return [];
  return [node, ...nodes(node.props?.children)];
}

class ApiError extends Error {
  constructor(message, status, errors) { super(message); this.status = status; this.errors = errors; }
}

function dialog({ number = null, failure, drafts = new Map() } = {}) {
  const slots = [];
  const effects = [];
  const calls = [];
  let cursor = 0;
  let saved = 0;
  let closed = 0;
  const exports = {};
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(code, {
    exports, Error, crypto: { randomUUID }, requestAnimationFrame: callback => callback(),
    require(name) {
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "react") return {
        useState(initial) {
          const index = cursor++;
          if (!(index in slots)) slots[index] = typeof initial === "function" ? initial() : initial;
          return [slots[index], value => { slots[index] = typeof value === "function" ? value(slots[index]) : value; }];
        },
        useRef(initial) { const index = cursor++; return slots[index] ??= { current: initial }; },
        useEffect(effect) { effects.push(effect); },
      };
      if (name === "@/components/ui/Button") return { Button: "Button" };
      if (name === "@/components/ui/Modal") return { Modal: "Modal" };
      if (name === "./TransactionNumberField") return { TransactionNumberField: "TransactionNumberField" };
      if (name === "@/features/auth/Session") return { useSession: () => ({ id: 4 }) };
      if (name === "@/features/modules/api-types") return { get: (row, path) => path.split(".").reduce((value, key) => value?.[key], row) };
      if (name === "@/lib/api") return { ApiError, api: async (path, options) => {
        calls.push({ path, ...options });
        if (failure) throw failure;
        return { data: { id: 17, transaction_number: options.body.transaction_number } };
      } };
      if (name === "@/lib/form-draft") return {
        readFormDraft(key, signature) { const draft = drafts.get(key); return draft?.signature === signature ? draft : undefined; },
        keepFormDraft(key, signature, submissionKey, input) { drafts.set(key, { signature, submissionKey, input }); },
        clearFormDraft(key) { drafts.delete(key); },
      };
      throw new Error("Unexpected dependency " + name);
    },
  });
  return {
    calls, drafts,
    get saved() { return saved; },
    get closed() { return closed; },
    render() {
      cursor = 0; effects.length = 0;
      const tree = exports.DistributionTransactionNumberDialog({ row: {
        id: 17, transaction_number: number, distribution_number: "DIST-00017", company_id: 3, company: { name: "PT QA" },
      }, close: () => { closed++; }, saved: () => { saved++; } });
      for (const effect of effects) effect();
      const all = nodes(tree);
      return {
        tree,
        field: all.find(node => node.type === "TransactionNumberField").props,
        submit: all.find(node => node.type === "form").props.onSubmit,
        save: all.find(node => node.type === "Button" && node.props.type === "submit").props,
        text: all.flatMap(node => Array.isArray(node.props?.children) ? node.props.children : [node.props?.children]).filter(child => typeof child === "string").join(" "),
      };
    },
  };
}

async function submitAndSettle(form) {
  form.submit({ preventDefault() {} });
  await new Promise(resolve => setImmediate(resolve));
}

test("melengkapi nomor lama mengirim PATCH metadata saja, tanpa barang atau kuantitas", async () => {
  const view = dialog();
  let form = view.render();
  assert.equal(form.field.excludeId, 17);
  assert.equal(form.field.companyId, "3");
  form.field.onChange("  SJ/GA/XII/2026/001  ");
  form = view.render();
  await submitAndSettle(form);
  assert.equal(view.calls.length, 1);
  assert.equal(view.calls[0].path, "distributions/17/transaction-number");
  assert.equal(view.calls[0].method, "PATCH");
  assert.equal(JSON.stringify(view.calls[0].body), '{"transaction_number":"SJ/GA/XII/2026/001"}');
  assert.equal(view.saved, 1);
  assert.equal(view.drafts.size, 0);
});

test("nomor dapat dikosongkan; nilai yang sama tidak menulis ulang dokumen", async () => {
  const view = dialog({ number: "SJ-001" });
  let form = view.render();
  assert.equal(form.save.disabled, true);
  await submitAndSettle(form);
  assert.equal(view.calls.length, 0);
  form.field.onChange("   ");
  form = view.render();
  await submitAndSettle(form);
  assert.equal(JSON.stringify(view.calls[0].body), '{"transaction_number":null}');
  assert.equal(view.saved, 1);
});

test("gagal menyimpan mempertahankan isian dan menampilkan kesalahan server", async () => {
  const view = dialog({ failure: new ApiError("Nomor belum dapat disimpan.", 422, { transaction_number: ["Maksimal 100 karakter."] }) });
  let form = view.render();
  form.field.onChange("SJ-TETAP-TERSIMPAN");
  form = view.render();
  await submitAndSettle(form);
  form = view.render();
  assert.equal(form.field.value, "SJ-TETAP-TERSIMPAN");
  assert.equal(form.field.error, "Maksimal 100 karakter.");
  assert.match(form.text, /Nomor belum dapat disimpan/);
  assert.equal(form.save.disabled, false);
  assert.equal(view.saved, 0);
  assert.equal(view.drafts.size, 1);
});

test("modal yang tertutup memulihkan isian nomor untuk distribusi yang sama", () => {
  const drafts = new Map();
  const first = dialog({ drafts });
  first.render().field.onChange("SJ-DRAFT-019");
  const form = first.render();
  form.tree.props.onClose();
  assert.equal(first.closed, 1);
  const restored = dialog({ drafts }).render();
  assert.equal(restored.field.value, "SJ-DRAFT-019");
  assert.match(restored.text, /Isian sebelumnya dipulihkan/);
  assert.equal(dialog({ drafts, number: "SUDAH-DIUBAH-PETUGAS-LAIN" }).render().field.value, "SUDAH-DIUBAH-PETUGAS-LAIN");
});
