import type { visibleNavigation } from "@/features/dashboard/constants/navigation";

export type AppEntry = { key: string; name: string; description: string; icon: string };
const modules = {
  purchasing: ["cart", "#2563EB", "purchase-orders", "approvals", "orders"],
  inventory: ["box", "#0D9488", "items", "stock-movements", "inventory-transfers", "assets", "goods-receipts"],
  distribution: ["truck", "#7C3AED", "distributions"],
  finance: ["wallet", "#059669", "invoices", "payments"],
  documents: ["file", "#0284C7", "receipts"],
  reporting: ["trend", "#4F46E5", "dashboard"],
  maintenance: [
    "settings",
    "#0891B2",
    "maintenance-dashboard",
    "maintenance-assets",
    "maintenance-vehicles",
  ],
  administration: ["shield", "#475569", "users", "access"],
};

export function appList(entries: AppEntry[], groups: ReturnType<typeof visibleNavigation>) {
  const allowed = groups.flatMap(group => group.items);
  return entries.flatMap(entry => {
    if (!entry || typeof entry.key !== "string" || !Object.hasOwn(modules, entry.key) || typeof entry.name !== "string" || typeof entry.description !== "string") return [];
    const [icon, color, ...slugs] = modules[entry.key as keyof typeof modules];
    const links = allowed.filter(item => slugs.includes(item.slug));
    if (!links.length) return [];
    const href = entry.key === "reporting" ? "/dashboard" : ["documents", "administration", "maintenance"].includes(entry.key) ? "/" + links[0].slug : "/apps/" + entry.key;
    return [{ ...entry, icon, color, links, href }];
  });
}

export type WorkspaceApp = ReturnType<typeof appList>[number];
export function activeApp(apps: WorkspaceApp[], path: string) {
  return apps.find(app => app.href === path || "/apps/" + app.key === path || app.links.some(item => "/" + item.slug === path));
}
