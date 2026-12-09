import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { createElement } from "react";
import * as jsxRuntime from "react/jsx-runtime";
import { renderToStaticMarkup } from "react-dom/server";
import { formatQuantity } from "../../../lib/quantity.ts";

const source = new URL("../components/DistributionLetter.tsx", import.meta.url);
const exports = {};
const code = ts.transpileModule(readFileSync(source, "utf8"), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;
vm.runInNewContext(code, {
  exports,
  require(name) {
    if (name === "react/jsx-runtime") return jsxRuntime;
    if (name === "@/components/ui/PrintPreview") return {
      PrintPreview: ({ children, title }) => createElement("section", { "aria-label": title }, children),
    };
    if (name === "@/features/modules/api-types") return {
      get: (row, path) => path.split(".").reduce((value, key) => value?.[key], row),
      records: (row, key) => row[key] ?? [],
      datePart: value => typeof value === "string" ? value.slice(0, 10) : "",
    };
    if (name === "@/lib/quantity") return { formatQuantity };
    throw new Error("Unexpected dependency " + name);
  },
});

function letter(values = {}) {
  return renderToStaticMarkup(createElement(exports.DistributionLetter, {
    row: { id: 1, distribution_number: "DIST-00125", recipient_name: "Budi", sender_name: "Farhan", sent_at: "2026-12-07",
      purpose: "Kebutuhan kantor", items: [{ id: 1, sku: "SKU-00001", name: "Pulpen", quantity: "10.000", unit: "pcs" }], ...values },
    close() {},
  }));
}

test("surat jalan mencetak dua nomor yang sejajar dan mempertahankan isi dokumen", () => {
  const html = letter({ transaction_number: " SJ/GA/XII/2026/001 " });
  assert.match(html, /aria-label="Surat Jalan - DIST-00125"/);
  assert.match(html, /<dt>No\. Distribusi<\/dt><dd>DIST-00125<\/dd>/);
  assert.match(html, /<dt>No\. Transaksi<\/dt><dd>SJ\/GA\/XII\/2026\/001<\/dd>/);
  for (const value of ["Budi", "Farhan", "07/12/2026", "SKU-00001", "Pulpen", "10 pcs", "Diserahkan oleh", "Diterima oleh"]) assert.ok(html.includes(value));
});

test("dokumen lama tanpa nomor transaksi tetap dapat dicetak", () => {
  for (const value of [undefined, null, "", "   "]) {
    const html = letter({ transaction_number: value });
    assert.match(html, /<dt>No\. Transaksi<\/dt><dd>—<\/dd>/);
    assert.match(html, /<dd>DIST-00125<\/dd>/);
  }
});

test("nomor panjang tetap lengkap dan teks HTML dicetak sebagai teks", () => {
  const number = "S".repeat(100);
  assert.ok(letter({ transaction_number: number }).includes(`<dd>${number}</dd>`));
  const html = letter({ transaction_number: '<script>alert("test")</script>' });
  assert.ok(html.includes("&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt;"));
  assert.ok(!html.includes("<script>"));
});
