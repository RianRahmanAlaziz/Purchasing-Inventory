import { operationalFetch } from "@/lib/availability";

const MIME = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";

export async function downloadOpeningWorkbook(path: string, filename: string) {
  const response = await operationalFetch("/api/" + path, { method: "GET", cache: "no-store" });
  if (!response.ok) {
    if (response.status === 401) window.location.replace("/login");
    const payload = await response.json().catch(() => null);
    const fields = Object.values(payload?.errors ?? {}).flat().filter(value => typeof value === "string");
    throw new Error(fields.join(" ") || payload?.message || `Unduhan gagal (${response.status}).`);
  }
  if (response.headers.get("content-type")?.split(";")[0].trim().toLowerCase() !== MIME ||
      !/^attachment(?:;|$)/i.test(response.headers.get("content-disposition") ?? "")) {
    throw new Error("Respons file Excel tidak valid.");
  }
  const blob = await response.blob();
  if (!blob.size) throw new Error("File Excel kosong.");
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 30_000);
}
