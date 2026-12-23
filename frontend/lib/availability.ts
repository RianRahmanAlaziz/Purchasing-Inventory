export function retryDelay(value: string | null, now?: number) {
  if (!value) return 0;

  const ms = /^\d+$/.test(value)
    ? Number(value) * 1000
    : Date.parse(value) - (now ?? Date.now());

  return Number.isFinite(ms) ? Math.max(0, ms) : 0;
}

export async function maintenanceDelay(response: Response | null) {
  if (response?.status !== 503) return null;
  const body = await response.json().catch(() => null);
  return body?.code === "SYSTEM_MAINTENANCE" ? retryDelay(response.headers.get("Retry-After")) : null;
}

let outage: number | null = null;
const listeners = new Set<() => void>();
export function currentOutage() { return outage; }
export function onOutage(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

// Only recovery probes bypass this gate. Never enqueue a failed mutation.
export async function operationalFetch(url: string, options: RequestInit) {
  if (outage !== null) throw new Error("Sistem sedang dalam pemeliharaan.");
  const response = await fetch(url, options);
  if (response.status === 503) {
    const delay = await maintenanceDelay(response.clone());
    if (delay !== null && (outage === null || delay > outage)) {
      outage = delay;
      listeners.forEach(notify => notify());
    }
  }
  return response;
}
