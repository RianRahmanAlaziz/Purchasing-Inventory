import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { createElement } from "react";
import * as jsxRuntime from "react/jsx-runtime";
import { renderToStaticMarkup } from "react-dom/server";

function compile(path, require, tail = "") {
  const exports = {};
  const code = ts.transpileModule(readFileSync(new URL(path, import.meta.url), "utf8"), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
  }).outputText;
  vm.runInNewContext(code + tail, { exports, require });
  return exports;
}

const { CompanyPoNumberHint } = compile("../components/CompanyPoNumberHint.tsx", name => {
  if (name === "react/jsx-runtime") return jsxRuntime;
  if (name === "next/link") return { default: ({ children, ...props }) => createElement("a", props, children) };
  throw new Error("Unexpected dependency " + name);
});

test("contoh nomor mengikuti kode PT dan tidak menampilkan tautan pengelolaan tanpa izin", () => {
  for (const prefix of ["SMT", "RJP", "URS"]) {
    const html = renderToStaticMarkup(createElement(CompanyPoNumberHint, { prefix, canConfigure: false }));
    assert.ok(html.includes(prefix + "-000123"));
    assert.ok(!html.includes('href="/companies"'));
  }
  for (const prefix of [undefined, null, ""]) {
    const html = renderToStaticMarkup(createElement(CompanyPoNumberHint, { prefix, canConfigure: false }));
    assert.ok(html.includes("PO baru tetap memakai awalan PO"));
    assert.ok(!html.includes('href="/companies"'));
  }
  const admin = renderToStaticMarkup(createElement(CompanyPoNumberHint, { canConfigure: true }));
  assert.ok(admin.includes('href="/companies"'));
});

test("tautan pengaturan menjalankan penyimpanan isian PO sebelum pindah halaman", () => {
  let kept = 0;
  const tree = CompanyPoNumberHint({ canConfigure: true, onConfigure: () => { kept++; } });
  const link = nodes(tree).find(node => node.props?.href === "/companies");
  link.props.onClick();
  assert.equal(kept, 1);
});

function nodes(node) {
  if (Array.isArray(node)) return node.flatMap(nodes);
  if (!node || typeof node !== "object") return [];
  return [node, ...nodes(node.props?.children)];
}

function form(initial) {
  const slots = [];
  const saves = [];
  let cursor = 0;
  const jsx = (type, props) => ({ type, props });
  const component = compile("../views/CompaniesView.tsx", name => {
    if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
    if (name === "react") return { useState(value) {
      const index = cursor++;
      if (!(index in slots)) slots[index] = typeof value === "function" ? value() : value;
      return [slots[index], next => { slots[index] = typeof next === "function" ? next(slots[index]) : next; }];
    } };
    if (name === "@/components/ui/Button") return { Button: "Button" };
    if (name === "@/components/ui/Icon") return { Icon: "Icon" };
    if (name === "@/components/ui/Modal") return { Modal: "Modal" };
    if (name === "@/features/auth/Session") return { useSession() {} };
    if (name === "../hooks/useCompanies") return { useCompanies: () => ({ saveCompany: async value => { saves.push(value); return true; }, error: "", busy: false }) };
    throw new Error("Unexpected dependency " + name);
  }, "\nexports.CompanyForm = CompanyForm;");
  return { saves, render() {
    cursor = 0;
    const all = nodes(component.CompanyForm({ initial, close() {} }));
    return { inputs: all.filter(node => node.type === "input").map(node => node.props), submit: all.find(node => node.type === "form").props.onSubmit };
  } };
}

test("form profil lama menerima kode baru yang dinormalisasi tanpa mengubah identitas lainnya", async () => {
  const initial = { id: "12", name: "PT Samoto", address: "Alamat", phone: "021", email: "a@example.test", logo: "" };
  const view = form(initial);
  let current = view.render();
  const input = current.inputs.find(input => input.placeholder === "Contoh: SMT");
  assert.equal(input.value, "");
  assert.equal(input.maxLength, 8);
  assert.equal(input.required, undefined);
  input.onChange({ target: { value: " smt " } });
  current = view.render();
  await current.submit({ preventDefault() {} });
  assert.equal(view.saves[0].po_prefix, "SMT");
  assert.equal(view.saves[0].name, initial.name);
  assert.equal(view.saves[0].address, initial.address);
  assert.ok(!Object.hasOwn(initial, "po_prefix"));
});

test("menyimpan nama/alamat saja tidak menghapus kode PO yang sudah ada", async () => {
  const view = form({ id: "12", name: "PT Samoto", address: "Alamat", phone: "021", email: "a@example.test", logo: "", po_prefix: "SMT" });
  let current = view.render();
  current.inputs.find(input => input.placeholder === "PT Nama Perusahaan").onChange({ target: { value: "PT Samoto Baru" } });
  current = view.render();
  await current.submit({ preventDefault() {} });
  assert.equal(view.saves[0].po_prefix, "SMT");
  assert.equal(view.saves[0].name, "PT Samoto Baru");
});
