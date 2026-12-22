import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(
    new URL("../api.ts", import.meta.url),
    "utf8"
);

const code = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2022,
    },
}).outputText;

test("export loads every filtered page instead of the active page only", async () => {
    const requests = [];
    const exports = {};

    vm.runInNewContext(code, {
        exports,
        Headers,
        FormData,
        URLSearchParams,
        AbortController,
        DOMException,

        async fetch(url) {
            const path = new URL(url, "https://erp.test");

            const page = Number(
                path.searchParams.get("page")
            );

            requests.push({
                pathname: path.pathname,
                page,
                perPage: path.searchParams.get("per_page"),
                companyId: path.searchParams.get("company_id"),
                status: path.searchParams.get("status"),
                query: path.searchParams.get("table_q"),
                view: path.searchParams.get("view"),
            });

            const count = page === 3 ? 5 : 100;

            return {
                ok: true,
                status: 200,

                async json() {
                    return {
                        data: Array.from(
                            { length: count },
                            (_, index) => ({
                                id: (page - 1) * 100 + index + 1,
                            })
                        ),

                        meta: {
                            pagination: {
                                current_page: page,
                                last_page: 3,
                                per_page: 100,
                                total: 205,
                            },
                        },
                    };
                },
            };
        },
    });

    const records = await exports.apiList(
        "purchase-orders"
        + "?view=summary"
        + "&company_id=5"
        + "&status=approved"
        + "&table_q=Supplier"
        + "&page=2"
        + "&per_page=10"
    );

    assert.equal(records.length, 205);

    assert.equal(
        new Set(records.map(row => row.id)).size,
        205
    );

    assert.deepEqual(
        requests.map(request => request.page),
        [1, 2, 3]
    );

    for (const request of requests) {
        assert.equal(
            request.pathname,
            "/api/purchase-orders"
        );

        assert.equal(request.perPage, "100");
        assert.equal(request.companyId, "5");
        assert.equal(request.status, "approved");
        assert.equal(request.query, "Supplier");
        assert.equal(request.view, "summary");
    }
});