import type { Metadata } from "next";
import "@flaticon/flaticon-uicons/css/regular/rounded.css";
import "@flaticon/flaticon-uicons/css/solid/rounded.css";
import "./globals.css";
import "./theme.css";
import "./workspace.css";
import { brand } from "@/lib/brand";
import { AvailabilityGuard } from "@/features/workspace/Maintenance";

export const metadata: Metadata = { title: brand.name, description: brand.footer, icons: { icon: brand.favicon } };
export default function RootLayout({ children }: { children: React.ReactNode }) { return <html lang="id"><body style={{ "--erp-blue": brand.primary, "--erp-navy": brand.navy } as React.CSSProperties}><AvailabilityGuard/>{children}</body></html>; }
