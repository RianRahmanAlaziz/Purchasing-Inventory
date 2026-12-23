import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { retryDelay } from "../../../lib/availability.ts";

const source = readFileSync(new URL("../Maintenance.tsx", import.meta.url), "utf8");
const { outputText } = ts.transpileModule(source, {
  compilerOptions: {
    module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX,
  }
});

function mount(responses, pathname = "/orders") {
  const pending = new Set();
  const calls = [];
  const navigation = [];
  const exports = {};
  let dispose;
  const react = {
    useRef: current => ({ current }),
    useState: initial => [initial, () => { }],
    useEffect: setup => { dispose = setup(); },
  };
  vm.runInNewContext(outputText, {
    exports, AbortController, AbortSignal,
    require(name) {
      if (name === "react") return react;
      if (name === "react/jsx-runtime") return { jsx: () => null, jsxs: () => null };
      if (name === "@/lib/availability") return { retryDelay };
      if (name === "@/lib/brand") return { brand: {} };
      if (name === "@/components/ui/Icon") return {};
      throw new Error(name);
    },
    location: { pathname, reload: () => navigation.push(pathname), replace: path => navigation.push(path) },
    setTimeout(fn, ms) {
      const timer = { fn, ms };
      pending.add(timer);
      return timer;
    },
    clearTimeout: timer => pending.delete(timer),
    fetch: async (url, options) => {
      calls.push([url, options.method ?? "GET"]);
      return responses.shift();
    },
  });
  exports.Maintenance({});
  return { pending, calls, navigation, dispose, probe: () => [...pending].find(t => t.fn.name === "check") };
}

const healthy = () => Response.json({ data: { status: "ok" } });
const session = () => Response.json({ data: { user: { id: 1 } } });

test("pemulihan mematuhi Retry-After, backoff, dan pembersihan timer", async () => {
  const app = mount([new Response(null, { status: 503, headers: { "Retry-After": "85" } })]);
  assert.equal(app.probe().ms, 5000);
  const first = app.probe().fn();
  await app.probe()?.fn();
  await first;
  assert.deepEqual(app.calls, [["/api/health", "GET"]]);
  assert.equal(app.probe().ms, 85000);
  app.dispose();
  assert.equal(app.pending.size, 0);
});

for (const [status, path] of [[200, "/orders"], [401, "/login"], [403, "/workspace"]]) {
  test("setelah health pulih, sesi " + status + " menuju " + path, async () => {
    const app = mount([healthy(), status === 200 ? session() : new Response(null, { status })]);
    const check = app.probe().fn;
    await Promise.all([check(), check()]);
    assert.deepEqual(app.calls, [["/api/health", "GET"], ["/api/auth/me", "GET"]]);
    assert.deepEqual(app.navigation, [path]);
    app.dispose();
  });
}
