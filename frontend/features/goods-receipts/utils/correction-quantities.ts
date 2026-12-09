export function usableQuantity(received: string, damaged: string): string | null {
  const valid = /^\d+(?:\.\d{1,3})?$/;
  if (!valid.test(received) || !valid.test(damaged)) return null;
  const scaled = (value: string) => {
    const [integer, fraction = ""] = value.split(".");
    return BigInt(integer) * BigInt(1000) + BigInt(fraction.padEnd(3, "0"));
  };
  const usable = scaled(received) - scaled(damaged);
  return usable < 0 ? null : `${usable / BigInt(1000)}.${String(usable % BigInt(1000)).padStart(3, "0")}`;
}
