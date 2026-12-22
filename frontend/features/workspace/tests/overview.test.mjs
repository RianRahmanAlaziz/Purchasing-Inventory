import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { canAccessModule, purchaseOrderHref } from "../../dashboard/constants/navigation.ts";

const compile = filename => ts.transpileModule(readFileSync(new URL(filename, import.meta.url), "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;
const navigation = { canAccessModule, purchaseOrderHref };
const helpers = {};
vm.runInNewContext(compile("../overview-data.ts"), { exports: helpers, require(name) {
  if (name === "@/features/dashboard/constants/navigation") return navigation;
  throw new Error(name);
} });
const { supportsOverview, overviewRequests, overviewActions, statusCounts, outstandingOrders } = helpers;
const plain = value => JSON.parse(JSON.stringify(value));
const account = (permissions = [], roles = []) => ({ id: 1, name: "Penguji", roles, permissions, employee_id: null });
const app = key => ({ key, name: key, color: "#2563EB", links: [], href: "/apps/" + key });
const permissions = ["po.view", "po.create", "orders.view", "items.view", "inventory.view", "grn.view", "distribution.view", "invoices.view", "payments.view", "inventory.transfer.view", "reports.view"];
const admin = account(permissions, ["super_admin"]);
const nodes = node => Array.isArray(node) ? node.flatMap(nodes) : node && typeof node === "object" ? [node, ...nodes(node.props?.children)] : [];
const text = node => Array.isArray(node) ? node.map(text).join(" ") : node && typeof node === "object" ? text(node.props?.children) : typeof node === "string" || typeof node === "number" ? String(node) : "";
const ready = data => ({ data, error: "", loading: false });

function render(key, { user = admin, responses = {}, companyId = "" } = {}) {
  const exports = {};
  const calls = [];
  let stateIndex = 0;
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(compile("../ModuleOverview.tsx"), { exports, require(name) {
    if (name === "react/jsx-runtime") return { jsx, jsxs: jsx, Fragment: "Fragment" };
    if (name === "react") return { useState: () => [stateIndex++ === 0 ? 0 : companyId, () => {}] };
    if (name === "next/link") return { default: "Link", __esModule: true };
    if (name === "@/features/auth/Session") return { useSession: () => user };
    if (name === "@/features/dashboard/constants/navigation") return navigation;
    if (name === "./overview-data") return helpers;
    if (name === "@/features/modules/api-types") return { get: (row, path) => path.split(".").reduce((value, part) => value?.[part], row) };
    if (name === "@/features/modules/hooks/useApiData") return { useApiData(path, revision, list) {
      if (path) calls.push({ path, revision, list });
      return responses[path] ?? { ...ready(path === "dashboard/overview" ? { sections: {} } : path ? [] : null), paginationTotal: path ? 0 : undefined };
    } };
    for (const component of ["Button", "Icon", "CompanySelect", "InventoryOverview"]) {
      if (name.endsWith("/" + component)) return { [component]: component };
    }
    throw new Error(name);
  } });
  const tree = exports.ModuleOverview({ app: app(key) });
  return { tree, nodes: nodes(tree), text: text(tree), calls };
}

test("overview requires actual read permissions and never expands unrelated application access", () => {
  for (const [key, required] of [["purchasing", ["po.view"]], ["purchasing", ["orders.view"]], ["inventory", ["items.view", "inventory.view"]], ["distribution", ["distribution.view"]], ["finance", ["payments.view"]], ["finance", ["invoices.view"]]]) {
    assert.equal(supportsOverview(app(key), account(required)), true);
    assert.equal(supportsOverview(app(key), account([])), false);
  }
  assert.equal(supportsOverview(app("inventory"), account(["items.view"])), false);
  assert.equal(supportsOverview(app("inventory"), account(["inventory.view"])), false);
  assert.equal(supportsOverview(app("distribution"), { ...account(), employee_id: 7 }), false);
  assert.equal(supportsOverview(app("documents"), admin), false);
});

test("operational requests are bounded, retain backend status filters, and omit unauthorized lists", () => {
  for (const key of ["purchasing", "inventory", "distribution", "finance"]) {
    const requests = overviewRequests(app(key), admin);
    assert.ok(requests.length > 0 && requests.length <= 4);
    for (const request of requests) {
      const url = new URL(request.path, "https://test.invalid/");
      assert.equal(Number(url.searchParams.get("per_page")), request.recent ? 5 : 1);
    }
    assert.equal(overviewRequests(app(key), account()).length, 0);
  }
  const distribution = overviewRequests(app("distribution"), admin);
  assert.deepEqual(plain(distribution.slice(1).map(request => new URL(request.path, "https://test.invalid").searchParams.get("status"))), ["preparing", "sent", "completed"]);
  assert.deepEqual(plain(overviewRequests(app("finance"), account(["payments.view"])).map(request => request.path)), ["payments?per_page=5"]);
});

test("selected PT scopes supported inventory APIs and hides unsupported GRN and transfer summaries", () => {
  const requests = overviewRequests(app("inventory"), admin, "23");
  assert.deepEqual(plain(requests.map(request => request.key)), ["sku", "movements"]);
  for (const request of requests) {
    assert.equal(new URL(request.path, "https://test.invalid").searchParams.get("company_id"), "23");
    assert.equal(new URL(request.href, "https://test.invalid").searchParams.get("company_id"), "23");
  }
  assert.deepEqual(plain(overviewActions(app("inventory"), admin, "23")), [{ label: "Periksa stok minimum", href: "/items?status=low_stock&company_id=23" }]);
  const view = render("inventory", { companyId: "23" });
  assert.ok(!view.calls.some(call => /dashboard|goods-receipts/.test(call.path)));
  const inventory = view.nodes.find(node => node.type === "InventoryOverview");
  assert.equal(inventory.props.companyId, "23");
  assert.equal(inventory.props.showCompanyFilter, undefined);
});

test("GM PO reference falls back to approvals and never links to a disallowed PO page", () => {
  const user = account(["po.view", "orders.view", "reports.view"], ["general_manager"]);
  assert.equal(overviewRequests(app("purchasing"), user)[0].href, "/approvals");
  const view = render("purchasing", { user, responses: {
    "purchase-orders?per_page=5": { ...ready([{ id: 42, po_number: "PO-GM-42", status: "pending_approval", order_date: "2026-12-01" }]), paginationTotal: 26 },
  } });
  const links = view.nodes.filter(node => node.type === "Link").map(node => node.props.href);
  assert.ok(links.includes("/approvals?po=42"));
  assert.ok(!links.some(href => href.startsWith("/purchase-orders")));
  assert.ok(!view.calls.some(call => call.path === "dashboard/overview"));
});

test("global report charts are admin-only and finance does not invent aggregate endpoints", () => {
  for (const key of ["inventory", "distribution"]) {
    assert.ok(render(key).calls.some(call => call.path === "dashboard/overview"));
    assert.ok(!render(key, { user: account(permissions, ["general_manager"]) }).calls.some(call => call.path === "dashboard/overview"));
    assert.ok(!render(key, { user: account(permissions.filter(permission => permission !== "reports.view"), ["super_admin"]) }).calls.some(call => call.path === "dashboard/overview"));
  }
  const finance = render("finance");
  assert.deepEqual(finance.calls.map(call => call.path), ["invoices?per_page=5", "payments?per_page=5"]);
  assert.ok(finance.calls.every(call => call.list !== true));
  assert.ok(!finance.text.includes("Rp"));
  for (const key of ["inventory", "distribution"]) {
    const missingSections = render(key, { responses: { "dashboard/overview": ready({}) } });
    assert.ok(missingSections.text.includes("Ringkasan status belum tersedia."));
  }
});

test("status counts retain real zeros, reject invalid quantities, and outstanding excludes completed/cancelled", () => {
  assert.deepEqual(plain(statusCounts({ pending: 0, confirmed: 3, unknown_status: 2, negative: -1, decimalText: "4", infinite: Infinity, missing: null })), [["pending", 0], ["confirmed", 3], ["unknown_status", 2]]);
  for (const value of [undefined, null, [], "invalid"]) assert.equal(statusCounts(value).length, 0);
  assert.equal(outstandingOrders({ pending: 2, confirmed: 3, partially_received: 4, completed: 99, cancelled: 100 }), 9);
  assert.equal(outstandingOrders({ pending: 0, confirmed: 0, partially_received: 0 }), 0);
  assert.equal(outstandingOrders({ pending: 2, confirmed: 3 }), undefined);
  assert.equal(outstandingOrders({ pending: 2, confirmed: 3, partially_received: "4" }), undefined);
});

test("KPI uses pagination metadata rather than five recent rows and preserves a genuine zero", () => {
  const path = "invoices?per_page=5";
  const row = { id: 1, invoice_number: "INV-1", invoice_date: "2026-12-01", status: "paid" };
  const user = account(["invoices.view"]);
  let view = render("finance", { user, responses: { [path]: { ...ready([row]), paginationTotal: 120 } } });
  assert.equal(text(view.nodes.find(node => node.props?.className === "stat-value")), "120");
  view = render("finance", { user, responses: { [path]: { ...ready([]), paginationTotal: 0 } } });
  assert.equal(text(view.nodes.find(node => node.props?.className === "stat-value")), "0");
  assert.ok(view.text.includes("Belum ada dokumen."));
  assert.ok(!view.text.includes("Ringkasan belum tersedia"));
});

test("loading, forbidden, API error, and unavailable metadata remain distinct and hide stale rows", () => {
  const path = "invoices?per_page=5";
  const stale = [{ id: 1, invoice_number: "STALE-INVOICE" }];
  for (const [result, message, value] of [
    [{ data: stale, loading: true, error: "", paginationTotal: 50 }, "Memuat ringkasan", "…"],
    [{ data: stale, loading: false, error: "Tidak berwenang", status: 403 }, "Akses tidak tersedia", "—"],
    [{ data: stale, loading: false, error: "Koneksi gagal", status: 500 }, "Ringkasan gagal dimuat", "—"],
    [{ ...ready([]) }, "Ringkasan belum tersedia", "—"],
  ]) {
    const view = render("finance", { user: account(["invoices.view"]), responses: { [path]: result } });
    assert.ok(view.text.includes(message));
    assert.equal(text(view.nodes.find(node => node.props?.className === "stat-value")), value);
    assert.ok(!view.text.includes("STALE-INVOICE"));
    if (result.error) assert.ok(view.nodes.some(node => node.props?.role === "alert"));
  }
});

test("status chart distinguishes unavailable summary, empty transactions, and actual outstanding counts", () => {
  const user = account(["orders.view"]);
  const unavailable = render("purchasing", { user, responses: { "orders/summary": ready({}) } });
  assert.ok(unavailable.text.includes("Ringkasan status belum tersedia."));
  assert.ok(!unavailable.text.includes("Belum ada transaksi dalam ringkasan."));
  const empty = render("purchasing", { user, responses: { "orders/summary": ready({ total: 0, by_status: { pending: 0, confirmed: 0, partially_received: 0, completed: 0, cancelled: 0 } }) } });
  assert.ok(empty.text.includes("Belum ada transaksi dalam ringkasan."));
  const actual = render("purchasing", { user, responses: { "orders/summary": ready({ total: 30, by_status: { pending: 2, confirmed: 3, partially_received: 4, completed: 20, cancelled: 1 } }) } });
  const card = actual.nodes.find(node => node.props?.className === "stat-card" && text(node).includes("Order belum selesai"));
  assert.equal(text(nodes(card).find(node => node.props?.className === "stat-value")), "9");
  assert.deepEqual(actual.nodes.filter(node => node.type === "progress").map(node => node.props.value), [2, 3, 4, 20, 1]);
});
