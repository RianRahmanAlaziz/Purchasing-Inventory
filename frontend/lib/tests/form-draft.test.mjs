import test from "node:test";
import assert from "node:assert/strict";
import { readFormDraft, keepFormDraft, clearFormDraft } from "../form-draft.ts";

test("isian sementara mengembalikan teks dan kunci retry untuk pengguna/dokumen yang sama", () => {
  const entries = new Map();
  globalThis.sessionStorage = { getItem: key => entries.get(key) ?? null, setItem: (key, value) => entries.set(key, value), removeItem: key => entries.delete(key) };
  const key = "user-1-new-grn";
  const token = "a5476f44-066d-452e-a72a-afcc504ab063";
  const input = { values: { notes: "Barang untuk kantor" }, lines: [{ quantity: "1000" }] };
  keepFormDraft(key, "server-version-1", token, input);
  assert.deepEqual(readFormDraft(key, "server-version-1").input, input);
  assert.equal(readFormDraft(key, "server-version-1").submissionKey, token);
  assert.equal(readFormDraft("user-2-new-grn", "server-version-1"), undefined);
  assert.equal(readFormDraft(key, "server-version-2"), undefined);
  clearFormDraft(key);
  assert.equal(readFormDraft(key, "server-version-1"), undefined);
});

test("cache rusak, kedaluwarsa, atau storage diblokir tidak menggagalkan form", () => {
  globalThis.sessionStorage = { getItem: () => "{invalid", setItem() { throw new Error("blocked"); }, removeItem() { throw new Error("blocked"); } };
  assert.equal(readFormDraft("key", "version"), undefined);
  assert.doesNotThrow(() => keepFormDraft("key", "version", crypto.randomUUID(), {}));
  assert.doesNotThrow(() => clearFormDraft("key"));
  globalThis.sessionStorage.getItem = () => JSON.stringify({ signature: "version", savedAt: Date.now() - 86_400_001, submissionKey: crypto.randomUUID(), input: {} });
  assert.equal(readFormDraft("key", "version"), undefined);
});
