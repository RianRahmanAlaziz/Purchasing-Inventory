import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = new URL("../../../components/ui/SearchableSelect.tsx", import.meta.url);
const options = [
  { value: "573", label: "SKU-000573 · Spons Cuci Piring · tersedia 16 pcs · Kuning, dua sisi" },
  { value: "851", label: "SKU-000851 · Tissue Toilet · tersedia 5 dus · Dua lapis" },
  { value: "814", label: "SKU-000814 · Staplar HD-10 · tersedia 8 pack · Besi, hitam" },
];

function nodes(node) {
  if (!node || typeof node !== "object") return [];
  if (Array.isArray(node)) return node.flatMap(nodes);
  return [node, ...nodes(node.props?.children)];
}

function control({ value = "", disabled = false, choices = options, layout = false } = {}) {
  const slots = [];
  const effects = [];
  const changes = [];
  const validity = [];
  let cursor = 0;
  let current = value;
  const exports = {};
  const jsx = (type, props) => ({ type, props });
  const code = ts.transpileModule(readFileSync(source, "utf8"), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
  }).outputText;
  vm.runInNewContext(code, {
    exports,
    window: { innerWidth: 380, innerHeight: 600, addEventListener() {}, removeEventListener() {} },
    document: { addEventListener() {}, removeEventListener() {} },
    require(name) {
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "react") return {
        useState(initial) {
          const index = cursor++;
          if (!(index in slots)) slots[index] = typeof initial === "function" ? initial() : initial;
          return [slots[index], value => { slots[index] = typeof value === "function" ? value(slots[index]) : value; }];
        },
        useRef(initial) { const index = cursor++; return slots[index] ??= { current: initial }; },
        useId: () => "items-0-item-id",
        useEffect: effect => effects.push(effect),
        useLayoutEffect(effect) { if (layout) effects.push(effect); },
      };
      if (name === "./Icon") return { Icon: "Icon" };
      if (name === "./searchable-select.css") return {};
      throw new Error("Unexpected dependency " + name);
    },
  });
  return {
    changes, validity,
    render(next = {}) {
      cursor = 0; effects.length = 0;
      const tree = exports.SearchableSelect({ id: "item", name: "items.0.item_id", label: "Barang", value: current,
        options: choices, required: true, disabled, onChange(value) { current = value; changes.push(value); }, ...next });
      const all = nodes(tree);
      const input = all.find(node => node.type === "input");
      input.props.ref.current = { setCustomValidity(message) { validity.push(message); }, focus() {},
        getBoundingClientRect: () => ({ width: 200, left: 20, top: 360, bottom: 402 }) };
      const list = all.find(node => node.props?.role === "listbox");
      if (list) {
        const style = {};
        list.props.ref.current = { style, isConnected: true, matches: () => true, querySelectorAll: () => [],
          get scrollHeight() { return style.width === "200px" ? 280 : 40; } };
      }
      for (const effect of effects) effect();
      return {
        tree, input: input.props,
        list: all.find(node => node.props?.role === "listbox")?.props,
        options: all.filter(node => node.props?.role === "option").map(node => node.props),
        clear: all.find(node => node.props?.["aria-label"] === "Hapus pilihan barang")?.props,
      };
    },
  };
}

function key(value) {
  return { key: value, prevented: false, stopped: false,
    preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; } };
}

test("pilihan dicari memakai SKU, nama, dan spesifikasi tanpa mengubah ID sebelum dipilih", () => {
  for (const query of ["000573", "spons piring", "KUNING dua"]) {
    const select = control({ value: "851" });
    let view = select.render();
    view.input.onFocus();
    view = select.render();
    view.input.onChange({ target: { value: query } });
    view = select.render();
    assert.equal(view.options.length, 1);
    assert.equal(view.options[0].children[1], options[0].label);
    assert.equal(view.options[0].title, options[0].label);
    assert.deepEqual(select.changes, []);
    view.options[0].onClick();
    view = select.render();
    assert.deepEqual(select.changes, ["573"]);
    assert.equal(view.input.value, options[0].label);
    assert.equal(view.input["aria-expanded"], false);
  }
});

test("keyboard memilih hasil dan Escape menutup pencarian tanpa menutup modal", () => {
  const select = control();
  let view = select.render();
  view.input.onFocus();
  view = select.render();
  view.input.onKeyDown(key("ArrowDown"));
  view = select.render();
  assert.equal(view.input["aria-activedescendant"], view.options[0].id);
  view.input.onKeyDown(key("End"));
  view = select.render();
  assert.equal(view.input["aria-activedescendant"], view.options[2].id);
  view.input.onKeyDown(key("Home"));
  view = select.render();
  view.input.onKeyDown(key("Enter"));
  view = select.render();
  assert.deepEqual(select.changes, ["573"]);
  view.input.onFocus();
  view = select.render();
  const escape = key("Escape");
  view.input.onKeyDown(escape);
  view = select.render();
  assert.equal(view.input["aria-expanded"], false);
  assert.equal(view.input.value, options[0].label);
  assert.equal(escape.prevented, true);
  assert.equal(escape.stopped, true);
});

test("pencarian kosong dan mengetik bebas tidak menjadi pilihan atau meloloskan validasi wajib", () => {
  const select = control();
  let view = select.render();
  assert.match(select.validity.at(-1), /Pilih barang/);
  view.input.onFocus();
  view = select.render();
  view.input.onChange({ target: { value: "barang yang tidak tersedia" } });
  view = select.render();
  assert.equal(view.options.length, 0);
  assert.equal(view.list.role, "listbox");
  const enter = key("Enter");
  view.input.onKeyDown(enter);
  assert.equal(enter.prevented, true);
  assert.deepEqual(select.changes, []);
  assert.match(select.validity.at(-1), /Pilih barang/);
});

test("menghapus pilihan mengosongkan ID dan pilihan tidak tersedia harus dipilih ulang", () => {
  const select = control({ value: "851" });
  let view = select.render();
  assert.equal(select.validity.at(-1), "");
  view.clear.onClick();
  view = select.render();
  assert.deepEqual(select.changes, [""]);
  assert.match(select.validity.at(-1), /Pilih barang/);
  view = select.render({ value: "851", options: [] });
  assert.equal(view.input["aria-invalid"], true);
  assert.match(select.validity.at(-1), /Pilih barang/);
});

test("pilihan dinonaktifkan ketika PT atau sumber barang belum siap", () => {
  const select = control({ disabled: true });
  let view = select.render();
  view.input.onFocus();
  view = select.render();
  assert.equal(view.input.disabled, true);
  assert.equal(view.input["aria-expanded"], false);
  assert.equal(view.list, undefined);
});

test("popup menghitung tinggi setelah lebar teks ditetapkan agar pilihan panjang tidak menutupi input", () => {
  const select = control({ layout: true });
  let view = select.render();
  view.input.onFocus();
  view = select.render();
  assert.equal(view.list.ref.current.style.width, "200px");
  assert.equal(view.list.ref.current.style.top, "76px");
  assert.equal(view.list.ref.current.style.maxHeight, "288px");
});
