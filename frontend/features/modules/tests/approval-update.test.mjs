import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import * as itemTypeUtils from "../../inventory/utils/item-type.ts";

const code = ts.transpileModule(readFileSync(new URL("../views/ApiModuleView.tsx", import.meta.url), "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;
const get = (row, path) => path.split(".").reduce((value, key) => value?.[key], row);
function nodes(node) {
  if (Array.isArray(node)) return node.flatMap(nodes);
  return node && typeof node === "object" ? [node, ...nodes(node.props?.children)] : [];
}
function text(node) {
  if (Array.isArray(node)) return node.map(text).join("");
  return node && typeof node === "object" ? text(node.props?.children) : typeof node === "string" || typeof node === "number" ? String(node) : "";
}

function screen(slug = "approvals") {
  const slots = new Map();
  const loads = [];
  const calls = [];
  let active;
  let cursor;
  let finish;
  let fail;
  let listed;
  let rows = [1, 2].map(id => ({ id, po_number: `SMT-00000${id}`, status: "pending_approval", approvals: [{ step: "hr", status: "pending" }] }));
  const config = {
    endpoint: "purchase-orders", listEndpoint: "purchase-orders/approvals", title: "Persetujuan PO", description: "",
    columns: [{ key: "po_number", label: "No. PO" }, { key: "status", label: "Status", format: "status" }], status: "status", date: "order_date"
  };
  const exports = {};
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(code, {
    exports, Error, URL, crypto: globalThis.crypto,
    window: { location: { href: "https://erp.test/approvals" }, history: { replaceState() { } } },
    require(name) {
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx, Fragment: "Fragment" };
      if (name === "react") return {
        useState(initial) {
          const bucket = active;
          const index = cursor++;
          if (!(index in bucket)) bucket[index] = typeof initial === "function" ? initial() : initial;
          return [bucket[index], value => { bucket[index] = typeof value === "function" ? value(bucket[index]) : value; }];
        }
      };
      if (name === "next/navigation") return { useSearchParams: () => new URLSearchParams() };
      if (name === "@/features/inventory/utils/item-type") return itemTypeUtils;
      if (name === "@/features/auth/Session") return { useSession: () => ({ id: 50, roles: ["hr"], permissions: ["po.view", "po.approve.hr"] }) };
      if (name === "@/features/dashboard/constants/navigation") return { canAccessModule: () => true, isSuperAdmin: () => false };
      if (name === "../constants/apiModules") return { apiModules: { [slug]: config } };
      if (name === "../hooks/useApiData") return {
        useApiData(path, revision = 0) {
          loads.push({ path, revision });
          return { data: rows, loading: false, error: "", updateData(update) { rows = update(rows); } };
        }
      };
      if (name === "@/components/ui/hooks/usePagination") return { usePagination(items) { listed = items; return { items }; } };
      if (name === "../api-types") return { get, records: (row, key) => row?.[key] ?? [], datePart: value => value ?? "" };
      if (name === "../utils/operations") return {
        permittedOperations: (_config, row) => row.status === "pending_approval"
          && row.approvals[0]?.step === "hr" ? [{ label: "Setuju", suffix: "approvals/hr/approve" }] : []
      };
      if (name === "@/lib/api") return { api(path, options) { calls.push({ path, ...options }); return new Promise((resolve, reject) => { finish = resolve; fail = reject; }); } };
      return new Proxy({}, { get: (_target, property) => property });
    },
  });
  function renderComponent(component, props) {
    active = slots.get(component) ?? [];
    slots.set(component, active);
    cursor = 0;
    return component(props);
  }
  const render = () => renderComponent(exports.ApiModuleView, { slug });
  return {
    loads, calls, render,
    get rows() { return rows; }, get listed() { return listed; },
    resolve(row) { finish({ data: row }); }, reject(error) { fail(error); },
    openDecision() {
      const tree = render();
      nodes(tree).find(node => node.type === "Button" && node.props["aria-label"] === "Lihat rincian SMT-000001").props.onClick();
      const detail = nodes(render()).find(node => typeof node.type === "function" && node.type.name === "Details");
      detail.props.act({ label: "Setuju", suffix: "approvals/hr/approve" }, rows[0]);
      const operation = nodes(render()).find(node => typeof node.type === "function" && node.type.name === "OperationDialog");
      return { operation, render: () => renderComponent(operation.type, operation.props) };
    },
  };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test("approval memperbarui PO dari respons server tanpa mengambil ulang seluruh daftar", async () => {
  const view = screen();
  const dialog = view.openDecision();
  nodes(dialog.render()).find(node => node.type === "form").props.onSubmit({ preventDefault() { } });
  assert.equal(view.rows[0].status, "pending_approval");
  assert.equal(view.calls[0].path, "purchase-orders/1/approvals/hr/approve");
  const approved = { ...view.rows[0], status: "approved", approvals: [{ step: "hr", status: "approved" }] };
  view.resolve(approved);
  await settle();
  let tree = view.render();
  assert.equal(view.rows[0], approved);
  assert.equal(view.listed.length, 1);
  assert.ok(view.loads.every(load => load.revision === 0));
  assert.ok(!nodes(tree).some(node => typeof node.type === "function" && node.type.name === "OperationDialog"));
  nodes(tree).find(node => node.type === "Button" && text(node).includes("Semua pengajuan")).props.onClick();
  tree = view.render();
  assert.equal(view.listed.length, 2);
  assert.equal(view.listed[0].status, "approved");
  nodes(tree).find(node => node.type === "Button" && text(node) === "Muat ulang").props.onClick();
  view.render();
  assert.equal(view.loads.at(-1).revision, 1);
});

test("respons tahap GM menghapus PO dari pekerjaan HR tanpa mengubah PO lain", async () => {
  const view = screen();
  const dialog = view.openDecision();
  const unchanged = view.rows[1];
  nodes(dialog.render()).find(node => node.type === "form").props.onSubmit({ preventDefault() { } });
  view.resolve({ ...view.rows[0], approvals: [{ step: "gm", status: "pending" }] });
  await settle();
  view.render();
  assert.equal(view.listed.length, 1);
  assert.equal(view.listed[0], unchanged);
  assert.equal(view.rows[1], unchanged);
});

test("approval gagal mempertahankan status dan modal untuk dicoba ulang", async () => {
  const view = screen();
  const dialog = view.openDecision();
  nodes(dialog.render()).find(node => node.type === "form").props.onSubmit({ preventDefault() { } });
  view.reject(new Error("Keputusan belum tersimpan."));
  await settle();
  assert.match(text(dialog.render()), /Keputusan belum tersimpan/);
  view.render();
  assert.equal(view.listed.length, 2);
  assert.equal(view.rows[0].status, "pending_approval");
  assert.ok(view.loads.every(load => load.revision === 0));
});

test("operasi modul PO biasa tetap memakai refresh setelah perubahan", async () => {
  const view = screen("purchase-orders");
  const dialog = view.openDecision();
  nodes(dialog.render()).find(node => node.type === "form").props.onSubmit({ preventDefault() { } });
  view.resolve({ ...view.rows[0], status: "approved" });
  await settle();
  view.render();
  assert.equal(view.loads.at(-1).revision, 1);
});
