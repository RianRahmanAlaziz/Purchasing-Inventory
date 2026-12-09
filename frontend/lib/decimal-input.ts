import { formatQuantity } from "./quantity.ts";

export type DecimalRules = { places?: number; min?: string; max?: string; whole?: boolean };

/** User input uses Indonesian separators; API values always use an ungrouped decimal point. */
export function parseDecimalInput(text: string, rules: DecimalRules = {}): { value: string; error: string } {
  const trimmed = text.trim();
  if (!trimmed) return { value: "", error: "" };
  const places = rules.whole ? 0 : rules.places ?? 3;
  const match = /^(\d+|\d{1,3}(?:\.\d{3})+)(?:,(\d*))?$/.exec(trimmed);
  if (!match || (match[2]?.length ?? 0) > places) return {
    value: "", error: rules.whole ? "Masukkan jumlah unit utuh, misalnya 10 atau 1.000."
      : `Gunakan format Indonesia: titik untuk ribuan dan koma untuk pecahan (maksimal ${places} angka).`,
  };
  const integer = match[1].replaceAll(".", "").replace(/^0+(?=\d)/, "");
  const fraction = (match[2] ?? "").replace(/0+$/, "");
  const value = integer + (fraction ? "." + fraction : "");
  const scale = Math.max(places, ...( [rules.min, rules.max].map(v => v?.split(".")[1]?.length ?? 0)));
  const scaled = (v: string) => { const [i, f = ""] = v.split("."); return BigInt(i) * BigInt(10) ** BigInt(scale) + BigInt(f.padEnd(scale, "0") || "0"); };
  if (rules.min !== undefined && scaled(value) < scaled(rules.min)) return { value: "", error: `Nilai minimum ${formatQuantity(rules.min)}.` };
  if (rules.max !== undefined && scaled(value) > scaled(rules.max)) return { value: "", error: `Nilai maksimum ${formatQuantity(rules.max)}.` };
  return { value, error: "" };
}

export function decimalInputText(value: string): string {
  return value === "" ? "" : formatQuantity(value);
}
