
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(
    new URL("../api.ts", import.meta.url),
    "utf8",
);

const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;

function setup() {
    const calls = [];
    const pending = [];
    const exports = {};

    const fetchMock = (url, options) => {
        calls.push({ url, options });

        return new Promise(resolve => {
            pending.push(resolve);
        });
    };

    vm.runInNewContext(code, {
        exports,
        fetch: fetchMock,
        Headers,
        FormData,
        URLSearchParams,
        AbortController,
        DOMException,
        Error,
        window: {
            location: {
                replace() { },
            },
        },
        require(name) {
            if (name === "./availability") {
                return { operationalFetch: fetchMock };
            }

            throw new Error(`Unexpected dependency: ${name}`);
        },
    });

    return {
        api: exports,
        calls,
        resolveNext() {
            pending.shift()({
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{ id: 1, name: "PT Uji" }],
                    meta: {
                        pagination: {
                            last_page: 1,
                        },
                    },
                }),
            });
        },
    };
}

test("request identik dalam satu sesi hanya dikirim sekali", async () => {
    const { api, calls, resolveNext } = setup();

    const first = api.apiListShared("companies", 10);
    const second = api.apiListShared("companies", 10);

    assert.equal(calls.length, 1);

    resolveNext();

    const [left, right] = await Promise.all([
        first,
        second,
    ]);

    assert.equal(left[0].id, 1);
    assert.equal(right[0].id, 1);
    assert.equal(calls.length, 1);
});

test("request pengguna berbeda tidak digabungkan", async () => {
    const { api, calls, resolveNext } = setup();

    const first = api.apiListShared("companies", 10);
    const second = api.apiListShared("companies", 20);

    assert.equal(calls.length, 2);

    resolveNext();
    resolveNext();

    await Promise.all([first, second]);
});

test("pembatalan satu pemanggil tidak membatalkan pemanggil lain", async () => {
    const { api, calls, resolveNext } = setup();

    const controller = new AbortController();

    const first = api.apiListShared(
        "companies",
        10,
        controller.signal,
    );

    const second = api.apiListShared("companies", 10);

    const rejected = assert.rejects(first, {
        name: "AbortError",
    });

    controller.abort();

    resolveNext();

    await rejected;

    const result = await second;

    assert.equal(result[0].id, 1);
    assert.equal(calls.length, 1);
});

test("request baru setelah selesai tidak memakai cache permanen", async () => {
    const { api, calls, resolveNext } = setup();

    const first = api.apiListShared("companies", 10);

    resolveNext();

    await first;

    const second = api.apiListShared("companies", 10);

    assert.equal(calls.length, 2);

    resolveNext();

    await second;
});
