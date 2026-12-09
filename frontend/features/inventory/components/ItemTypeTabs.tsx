"use client";

import { Button } from "@/components/ui/Button";
import { inventoryItemTypes, type InventoryItemType } from "../utils/item-type";

export function ItemTypeTabs({ value, onChange }: { value: InventoryItemType; onChange: (value: InventoryItemType) => void }) {
  return <div className="inventory-type-tabs" role="tablist" aria-label="Jenis barang">
    {inventoryItemTypes.map((type, index) => <Button type="button" role="tab" key={type.value}
      id={"stock-type-" + (type.value || "all")} aria-controls="stock-items-panel"
      aria-selected={value === type.value} tabIndex={value === type.value ? 0 : -1}
      variant={value === type.value ? "primary" : "ghost"} onClick={() => onChange(type.value)}
      onKeyDown={event => {
        const offset = event.key === "ArrowRight" ? 1 : event.key === "ArrowLeft" ? -1 : 0;
        const next = event.key === "Home" ? 0 : event.key === "End" ? inventoryItemTypes.length - 1
          : offset ? (index + offset + inventoryItemTypes.length) % inventoryItemTypes.length : null;
        if (next === null) return;
        event.preventDefault();
        const tabs = event.currentTarget.parentElement?.querySelectorAll<HTMLButtonElement>('[role="tab"]');
        tabs?.[next]?.focus();
        onChange(inventoryItemTypes[next].value);
      }}>{type.label}</Button>)}
  </div>;
}
