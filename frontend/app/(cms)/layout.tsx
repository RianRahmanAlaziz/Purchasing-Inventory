import { Suspense } from "react";
import { cacheLife } from "next/cache";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { DashboardShell } from "@/components/layouts/DashboardShell";
import { backendRequest, sessionCookie } from "@/lib/backend";
import type { ApiUser } from "@/lib/api";

import { visibleNavigation } from "@/features/dashboard/constants/navigation";
import { appList } from "@/features/workspace/catalog";
import { Maintenance } from "@/features/workspace/Maintenance";
import { maintenanceDelay } from "@/lib/availability";
import { brand } from "@/lib/brand";

async function getCurrentYear() {
  "use cache";
  cacheLife("days");
  return new Date().getFullYear();
}

async function Workspace({ children }: { children: React.ReactNode }) {
  const token = (await cookies()).get(sessionCookie)?.value;
  if (!token) redirect("/login");
  const response = await backendRequest("auth/me", {}, token).catch(() => null);
  if (response?.status === 401) redirect("/login");
  if (response?.status === 403) return <main className="erp-status"><h1>Akses ditolak</h1><a href="/login">Masuk dengan akun lain</a><footer>{brand.footer}</footer></main>;
  const delay = await maintenanceDelay(response);
  if (delay !== null) return <Maintenance delay={delay}/>;
  const payload = response?.ok ? await response.json().catch(() => null) : null;
  const user: ApiUser | undefined = payload?.data?.user;
  if (!user) return <main className="erp-status"><strong>{brand.name}</strong><h1>Workspace belum dapat dibuka</h1>
    <p>{!response ? "Koneksi ke server terputus." : response.status === 503 ? "Layanan sementara tidak tersedia." : "Server gagal memuat sesi."}</p>
    <a href="/workspace">Coba Lagi</a><footer>{brand.footer}</footer></main>;
  const catalog = await backendRequest("erp/apps", {}, token).catch(() => null);
  const retry = await maintenanceDelay(catalog);
  if (retry !== null) return <Maintenance delay={retry}/>;
  if (catalog?.status === 401) redirect("/login");
  const entries = catalog?.ok ? (await catalog.json().catch(() => null))?.data : null;
  const apps = Array.isArray(entries) ? appList(entries, visibleNavigation(user)) : null;
  const copyrightYear = await getCurrentYear();
  return <DashboardShell user={user} apps={apps} copyrightYear={copyrightYear}>{children}</DashboardShell>;
}

export default function CmsLayout({ children }: { children: React.ReactNode }) {
  return (
    <Suspense fallback={
      <main className="workspace-loading">
        <p className="loading-state" role="status">Memeriksa sesi…</p>
      </main>
    }>
      <Workspace>{children}</Workspace>
    </Suspense>
  );
}
