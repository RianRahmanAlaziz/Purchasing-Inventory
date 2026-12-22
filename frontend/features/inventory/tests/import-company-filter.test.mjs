import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { inventoryItemType, inventoryListPath } from "../utils/item-type.ts";

const modulePath = new URL("../../modules/views/ApiModuleView.tsx", import.meta.url);
const dialogPath = new URL("../../items/components/ItemImportDialog.tsx", import.meta.url);

function component(source, href, permissions = ["items.create", "items.view", "inventory.view"]) {
  const state = [];
  const loads = [];
  const resets = [];
  const location = { href };
  let cursor = 0;
  const exports = {};
  const jsx = (type, props) => ({ type, props });
  const config = {
    endpoint: "items", title: "Stok Barang", description: "", fields: [],
    mutations: { create: "items.create" }, columns: [{ key: "name", label: "Nama" }], status: "stock_level"
  };
  const code = ts.transpileModule(readFileSync(source, "utf8"), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
  }).outputText;
  vm.runInNewContext(code, {
    exports,
    URL,
    URLSearchParams,
    FormData,
    crypto: globalThis.crypto,
    window: { location, history: { replaceState(_state, _unused, url) { location.href = String(url); } } },
    require(name) {
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx, Fragment: "Fragment" };
      if (name === "react") return {
        useState(initial) {
          const index = cursor++;
          if (!(index in state)) state[index] = typeof initial === "function" ? initial() : initial;
          return [state[index], value => { state[index] = typeof value === "function" ? value(state[index]) : value; }];
        }
      };
      if (name === "next/navigation") return { useSearchParams: () => new URL(location.href).searchParams, useRouter: () => ({ replace() { } }) };
      if (name === "@/features/auth/Session") return { useSession: () => ({ permissions, roles: ["staff_hr_ga"] }) };
      if (name === "@/features/dashboard/constants/navigation") return { canAccessModule: () => false, isSuperAdmin: () => false };
      if (name === "../constants/apiModules") return { apiModules: { items: config } };
      if (name === "../hooks/useApiData") return { useApiData(path, revision) { loads.push({ path, revision }); return { data: [], loading: false, error: "" }; } };
      if (name === "@/components/ui/hooks/usePagination") return { usePagination(items, reset) { resets.push(reset); return { items }; } };
      if (name === "@/features/inventory/utils/item-type") return { inventoryItemType, inventoryListPath };
      if (name === "../api-types") return { get: (row, field) => row[field], records: value => value, datePart: value => value };
      if (name === "../utils/operations") return { permittedOperations: () => [] };
      if (name === "../hooks/useDebouncedValue") {
        return {
          useDebouncedValue: value => value,
        };
      }

      if (name === "../hooks/useServerPagination") {
        return {
          useServerPagination() {
            return {
              page: 1,
              pageSize: 10,
              setPage() { },
              setPageSize() { },
              result(items, total) {
                return {
                  items,
                  total,
                  page: 1,
                  pageSize: 10,
                  pageCount: Math.max(1, Math.ceil(total / 10)),
                };
              },
            };
          },
        };
      }
      return new Proxy({}, { get: (_target, property) => property });
    },
  });
  return {
    location, loads, resets, render(props) {
      cursor = 0;
      return (exports.ApiModuleView ?? exports.ItemImportDialog)(props);
    }
  };
}

function nodes(node) {
  if (!node || typeof node !== "object") return [];
  if (Array.isArray(node)) return node.flatMap(nodes);
  return [node, ...nodes(node.props?.children)];
}

function text(node) {
  if (node === null || node === undefined || typeof node === "boolean") return "";
  if (Array.isArray(node)) return node.map(text).join("");
  return typeof node === "object" ? text(node.props?.children) : String(node);
}

for (const destination of ["2", ""]) {
  test(`hasil impor memilih ${destination ? "PT tujuan" : "Semua PT"} dan membuang filter yang menyembunyikan barang`, () => {
    const view = component(modulePath, "https://erp.test/items?company_id=1&q=barang-lama&status=low_stock&item_type=office_asset");
    let tree = view.render({ slug: "items" });
    nodes(tree).find(node => node.type === "Button" && text(node).includes("Impor Excel")).props.onClick();
    tree = view.render({ slug: "items" });
    const dialog = nodes(tree).find(node => node.type === "ItemImportDialog");
    assert.equal(dialog.props.initialCompanyId, "1");
    dialog.props.onImported(3, destination);
    tree = view.render({ slug: "items" });
    const url = new URL(view.location.href);
    assert.equal(url.searchParams.get("company_id"), destination || null);
    for (const field of ["q", "status", "item_type"]) assert.equal(url.searchParams.has(field), false);
    assert.equal(nodes(tree).find(node => node.type === "CompanySelect").props.value, destination);
    assert.equal(nodes(tree).find(node => node.type === "ItemTypeTabs").props.value, "");
    assert.equal(nodes(tree).find(node => node.type === "input" && node.props["aria-label"] === "Cari Stok Barang").props.value, "");
    assert.equal(nodes(tree).find(node => node.type === "select" && node.props["aria-label"] === "Filter status").props.value, "");
    const loadedUrl = new URL(
      view.loads.at(-1).path,
      "https://erp.test/",
    );

    assert.equal(
      loadedUrl.searchParams.get("company_id"),
      destination || null,
    );

    assert.equal(loadedUrl.searchParams.get("page"), "1");
    assert.equal(loadedUrl.searchParams.get("per_page"), "10");

    assert.equal(loadedUrl.searchParams.has("table_q"), false);
    assert.equal(loadedUrl.searchParams.has("table_status"), false);
    assert.equal(view.loads.at(-1).revision, 1);
    assert.equal(JSON.parse(view.resets.at(-1))[3], destination);
    assert.equal(nodes(tree).some(node => node.type === "ItemImportDialog"), false);
    const reloaded = component(modulePath, view.location.href);
    assert.equal(nodes(reloaded.render({ slug: "items" })).find(node => node.type === "CompanySelect").props.value, destination);
  });
}

test("mengganti filter PT memperbarui URL tanpa menghapus pilihan jenis barang", () => {
  const view = component(modulePath, "https://erp.test/items?company_id=1&item_type=consumable");
  let tree = view.render({ slug: "items" });
  nodes(tree).find(node => node.type === "CompanySelect").props.onChange("3");
  tree = view.render({ slug: "items" });
  assert.equal(new URL(view.location.href).searchParams.get("company_id"), "3");
  assert.equal(new URL(view.location.href).searchParams.get("item_type"), "consumable");
  assert.equal(nodes(tree).find(node => node.type === "CompanySelect").props.value, "3");
  const loadedUrl = new URL(
    view.loads.at(-1).path,
    "https://erp.test/",
  );

  assert.equal(loadedUrl.searchParams.get("company_id"), "3");
  assert.equal(loadedUrl.searchParams.get("item_type"), "consumable");
  assert.equal(loadedUrl.searchParams.get("page"), "1");
  assert.equal(loadedUrl.searchParams.get("per_page"), "10");
});

test("pengimpor tanpa izin penyesuaian tetap dapat memilih PT untuk stok nol", () => {
  const dialog = component(dialogPath, "https://erp.test/items", ["items.create", "items.view"]);
  const tree = dialog.render({ initialCompanyId: "3", close() { }, onImported() { } });
  const company = nodes(tree).find(node => node.type === "CompanySelect");
  assert.equal(company.props.value, "3");
  assert.notEqual(company.props.disabled, true);
  assert.match(text(tree), /stok awal 0/);
  assert.match(text(tree), /memerlukan izin penyesuaian stok/);
});
