import test from "node:test";
import assert from "node:assert/strict";
import { parseDecimalInput, decimalInputText } from "../decimal-input.ts";

test("format Indonesia input dan tampilan memberi jumlah yang sama", () => {
  for (const [text, expected] of [["1.000", "1000"], ["1,000", "1"], ["1.000,5", "1000.5"], ["0,001", "0.001"], ["001", "1"]]) {
    assert.deepEqual(parseDecimalInput(text), { value: expected, error: "" });
  }
  assert.equal(decimalInputText("1000.5"), "1.000,5");
  assert.equal(parseDecimalInput("999.999.999.999.999,999").value, "999999999999999.999");
});

test("format ambigu dan batas jumlah tidak menyimpan angka lain secara diam-diam", () => {
  for (const value of ["1.5", "1.00", "1,2,3", "-1", "abc"]) assert.ok(parseDecimalInput(value).error);
  assert.ok(parseDecimalInput("0", { min: "0.001" }).error);
  assert.ok(parseDecimalInput("100,01", { max: "100", places: 2 }).error);
  assert.ok(parseDecimalInput("1,5", { whole: true }).error);
  assert.equal(parseDecimalInput("1.000", { whole: true }).value, "1000");
  assert.equal(parseDecimalInput("", { min: "1" }).error, "");
});
