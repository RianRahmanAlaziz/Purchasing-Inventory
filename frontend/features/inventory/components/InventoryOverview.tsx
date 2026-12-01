"use client";

import { useState } from "react";
import Link from "next/link";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { Icon } from "@/components/ui/Icon";
import { formatQuantity } from "@/lib/quantity";
import { CompanySelect } from "./CompanySelect";
import { inventoryItemCounts, type InventoryBalanceRow } from "../utils/overview-metrics";
import { useSession } from "@/features/auth/Session";
import type { InventoryItemType } from "../utils/item-type";

type Overview = {
  balances: InventoryBalanceRow[];
  totals: { available: string; in_transit: string; assets_available: number; assets_in_use: number; unallocated: string };
  low_stock: InventoryBalanceRow[];
  counts?: ReturnType<typeof inventoryItemCounts>;
};

export function InventoryOverview({ companyId = "", itemType = "", revision = 0, showCompanyFilter = false }: {
  companyId?: string; itemType?: InventoryItemType; revision?: number; showCompanyFilter?: boolean;
}) {
  const [selection, setSelection] = useState("");
  const user = useSession();
  const selected = showCompanyFilter ? selection : companyId;
  const params = new URLSearchParams();
  if (selected) params.set("company_id", selected);
  if (itemType) params.set("item_type", itemType);
  if (!showCompanyFilter) params.set("summary_only", "1");
  const overview = useApiData<Overview>("inventory/overview" + (params.size ? "?" + params.toString() : ""), revision);
  const totals = overview.data?.totals;
  const balances = overview.data?.balances.filter(balance => balance.company_id !== null || Number(balance.quantity) > 0) ?? [];
  const lowStock = overview.data?.low_stock.filter(balance => balance.company_id !== null) ?? [];
  const counts = overview.data?.counts ?? inventoryItemCounts(overview.data?.balances ?? [], overview.data?.low_stock ?? []);
  const metrics = totals ? [
    { label: "Jenis barang tersedia", value: counts.available, icon: "stock", tone: "mint" },
    { label: "Jenis barang menipis", value: counts.low, icon: "alert", tone: "peach" },
    ...(itemType === "consumable" ? [] : [
      { label: "Unit aset tersedia", value: totals.assets_available, icon: "box", tone: "lavender" },
      { label: "Unit aset digunakan", value: totals.assets_in_use, icon: "employee", tone: "blue" },
    ]),
  ] : [];

  return <section className="panel module-panel inventory-overview">
    <div className="panel-header"><div><h2>{itemType === "consumable" ? "Persediaan Habis Pakai" : itemType === "office_asset" ? "Persediaan Aset Kantor" : "Persediaan per PT"}</h2><p>{selected ? "Ringkasan PT yang dipilih." : "Ringkasan seluruh PT. Jumlah stok dilihat per barang beserta satuannya."}</p></div>
      {showCompanyFilter && <CompanySelect compact value={selection} onChange={setSelection} label="Filter PT persediaan"/>}
    </div>
    {overview.loading && <p className="loading-state" role="status">Memuat persediaan...</p>}
    {overview.error && <p className="form-error" role="alert">{overview.error}</p>}
    {totals && <>
      <div className={"inventory-metrics" + (itemType === "consumable" ? " consumables" : "")}>{metrics.map(metric => <div className="inventory-metric" key={metric.label}>
        <span className={"stat-icon " + metric.tone}><Icon name={metric.icon} size={17}/></span>
        <div><small>{metric.label}</small><strong>{formatQuantity(metric.value)}</strong></div>
      </div>)}</div>
      {Number(totals.in_transit) > 0 && <p className="form-hint">Ada barang dalam perjalanan antar-PT. {user.permissions.includes("inventory.transfer.view") ? <Link className="text-link" href="/inventory-transfers?status=sent">Lihat transfer yang perlu diterima</Link> : "Petugas penerima dapat memeriksa rincian transfer."}</p>}
      {Number(totals.unallocated) > 0 && <p className="form-hint">{!selected && counts.unallocated ? counts.unallocated + " jenis barang memiliki stok lama" : "Ada stok lama"} yang belum ditetapkan ke PT. Periksa lokasi fisiknya, lalu buka rincian barang untuk memetakan stok.</p>}
      {showCompanyFilter && <>
        <div className="table-scroll"><table>
          <thead><tr><th>Barang</th><th>PT</th><th>Stok tersedia</th></tr></thead>
          <tbody>{balances.slice(0, 20).map(balance => <tr key={`${balance.item_id}-${balance.company_id ?? "unallocated"}`}>
            <td>{balance.item_name}</td><td>{balance.company_name ?? "Belum dipetakan"}</td><td>{formatQuantity(balance.quantity)} {balance.unit ?? ""}</td>
          </tr>)}</tbody>
        </table></div>
        {balances.length === 0 && <p className="form-hint">Belum ada saldo persediaan.</p>}
        <Link className="text-link" href={"/items" + (selected ? "?company_id=" + selected : "")}>Lihat seluruh stok</Link>
        <h3>Stok menipis per PT</h3>
        {lowStock.map(balance => <p key={`${balance.item_id}-${balance.company_id}`}>
          {balance.item_name} · {balance.company_name ?? "Belum dipetakan"} · {formatQuantity(balance.quantity)} {balance.unit ?? ""}
        </p>)}
        {lowStock.length === 0 && <p className="form-hint">Tidak ada stok menipis di PT yang terdaftar.</p>}
      </>}
    </>}
  </section>;
}
