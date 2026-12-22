import Image from "next/image";
import Link from "next/link";
import { brand } from "@/lib/brand";

export function Brand() {
  return (
    <Link href="/workspace" className="erp-brand" aria-label={brand.name}>
      <Image src={brand.logo} alt="" width={34} height={34} unoptimized /><span>{brand.name}</span>
    </Link>
  );
}
