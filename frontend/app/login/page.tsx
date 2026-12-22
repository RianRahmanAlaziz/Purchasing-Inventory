import type { Metadata } from "next";
import { Suspense } from "react";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { LoginView } from "@/features/auth/views/LoginView";
import { purchaseOrderHref, type PurchaseOrderDestination } from "@/features/dashboard/constants/navigation";
import type { ApiUser } from "@/lib/api";
import { backendRequest, sessionCookie } from "@/lib/backend";
import { brand } from "@/lib/brand";
import { Maintenance } from "@/features/workspace/Maintenance";
import { maintenanceDelay } from "@/lib/availability";

export const metadata: Metadata = { title: "Masuk | " + brand.name };

type LoginProps = { searchParams: Promise<{ next?: string | string[] }> };

async function LoginScreen({ searchParams }: LoginProps) {
  const next = (await searchParams).next;
  const link = typeof next === "string" ? /^\/(purchase-orders|approvals)\?po=([1-9]\d{0,14})$/.exec(next) : null;

  const destination: PurchaseOrderDestination | undefined = link ? { slug: link[1] === "approvals" ? "approvals" : "purchase-orders", id: link[2] } : undefined;
  const token = (await cookies()).get(sessionCookie)?.value;
  const response = await backendRequest(token ? "auth/me" : "health", {}, token).catch(() => null);
  const delay = await maintenanceDelay(response);
  if (delay !== null) return <Maintenance delay={delay} />;
  if (token) {
    const payload = response?.ok ? await response.json().catch(() => null) : null;
    const user: ApiUser | undefined = payload?.data?.user;
    if (user) redirect((destination && purchaseOrderHref(user, destination)) || "/workspace");
  }

  return <LoginView destination={destination} />;
}

export default function LoginPage(props: LoginProps) {
  return (
    <Suspense fallback={
      <main className="workspace-loading">
        <p className="loading-state" role="status">Memeriksa sesi…</p>
      </main>
    }>
      <LoginScreen {...props} />
    </Suspense>
  );
}

