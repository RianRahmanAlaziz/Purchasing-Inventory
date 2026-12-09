export function assetHolderSummary(value: unknown): string {
  if (!Array.isArray(value)) return "—";
  const holders = value.flatMap(entry => {
    if (!entry || typeof entry !== "object") return [];
    const holder = entry as Record<string, unknown>;
    const name = typeof holder.holder_name === "string" ? holder.holder_name.trim() : "";
    const quantity = Number(holder.quantity);
    if (!name || !Number.isInteger(quantity) || quantity < 1) return [];
    const company = typeof holder.company_name === "string" && holder.company_name.trim()
      ? " · " + holder.company_name.trim() : "";
    return [`${name}${company} (${quantity.toLocaleString("id-ID")} unit)`];
  });
  return holders.length ? holders.join("; ") : "Belum ada pemegang";
}
