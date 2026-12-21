import Link from "next/link";
import { brand } from "@/lib/brand";
export default function NotFound() {
  return <main className="erp-status"><strong>{brand.name}</strong><h1>Halaman tidak ditemukan</h1>
    <Link href="/workspace">Kembali ke workspace</Link><footer>{brand.footer}</footer></main>;
}
