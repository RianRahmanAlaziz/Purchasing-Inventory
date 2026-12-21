"use client";
import { brand } from "@/lib/brand";
export default function ErrorPage({ reset }: { reset: () => void }) {
  return <main className="erp-status"><strong>{brand.name}</strong><h1>Halaman gagal dimuat</h1>
    <button onClick={reset}>Coba Lagi</button><footer>{brand.footer}</footer></main>;
}
