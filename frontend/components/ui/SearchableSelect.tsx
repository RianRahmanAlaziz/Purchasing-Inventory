"use client";

import { useEffect, useId, useLayoutEffect, useRef, useState, type KeyboardEvent } from "react";
import { Icon } from "./Icon";
import "./searchable-select.css";

type Option = { value: string; label: string };
type Props = {
  id: string; name: string; label: string; value: string; options: Option[];
  onChange: (value: string) => void; required?: boolean; disabled?: boolean;
  placeholder?: string; invalid?: boolean; describedBy?: string;
};

export function SearchableSelect({ id, name, label, value, options, onChange, required = false,
  disabled = false, placeholder = "Ketik nama, SKU, atau spesifikasi", invalid, describedBy }: Props) {
  const listId = useId() + "-options";
  const input = useRef<HTMLInputElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const [expanded, setExpanded] = useState(false);
  const [query, setQuery] = useState("");
  const [selection, setSelection] = useState({ query: "", index: -1 });
  const selected = options.find(option => option.value === value);
  const terms = query.trim().toLocaleLowerCase("id-ID").split(/\s+/).filter(Boolean);
  const matches = options.filter(option => terms.every(term => option.label.toLocaleLowerCase("id-ID").includes(term)));
  const open = expanded && !disabled;
  const active = selection.query === query && selection.index < matches.length ? selection.index : -1;

  useEffect(() => {
    input.current?.setCustomValidity(required && !selected ? "Pilih barang dari daftar yang tersedia di PT ini." : "");
  }, [required, selected]);

  useLayoutEffect(() => {
    const control = input.current;
    const list = panel.current;
    if (!open || !control || !list) return;
    if (typeof list.showPopover === "function" && !list.matches(":popover-open")) list.showPopover();
    function place() {
      if (!control || !list) return;
      const rect = control.getBoundingClientRect();
      const width = Math.min(rect.width, window.innerWidth - 16);
      list.style.width = width + "px";
      const below = window.innerHeight - rect.bottom - 8;
      const above = rect.top - 8;
      const desired = Math.min(list.scrollHeight, 288);
      const flip = below < desired && above > below;
      const height = Math.min(288, Math.max(40, flip ? above : below));
      Object.assign(list.style, {
        width: width + "px", left: Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + "px",
        top: (flip ? Math.max(8, rect.top - Math.min(height, desired) - 4) : rect.bottom + 4) + "px",
        maxHeight: height + "px",
      });
    }
    place();
    window.addEventListener("resize", place);
    document.addEventListener("scroll", place, true);
    return () => {
      window.removeEventListener("resize", place);
      document.removeEventListener("scroll", place, true);
      if (list.isConnected && typeof list.hidePopover === "function" && list.matches(":popover-open")) list.hidePopover();
    };
  }, [open, matches.length]);

  function show() {
    if (disabled || open) return;
    setExpanded(true); setQuery("");
    setSelection({ query: "", index: options.findIndex(option => option.value === value) });
  }

  function choose(option: Option) {
    onChange(option.value); setExpanded(false); setQuery(""); setSelection({ query: "", index: -1 });
  }

  function keyDown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key === "Escape" && open) {
      event.preventDefault(); event.stopPropagation(); setExpanded(false); setQuery("");
    } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      if (!open) { show(); return; }
      if (!matches.length) return;
      const index = event.key === "ArrowDown" ? (active + 1) % matches.length : active <= 0 ? matches.length - 1 : active - 1;
      setSelection({ query, index });
      panel.current?.querySelectorAll<HTMLButtonElement>("[role=option]")[index]?.scrollIntoView({ block: "nearest" });
    } else if ((event.key === "Home" || event.key === "End") && open) {
      event.preventDefault();
      const index = event.key === "Home" ? 0 : matches.length - 1;
      setSelection({ query, index });
      panel.current?.querySelectorAll<HTMLButtonElement>("[role=option]")[index]?.scrollIntoView({ block: "nearest" });
    } else if (event.key === "Enter" && open) {
      event.preventDefault();
      if (active >= 0) choose(matches[active]);
    }
  }

  return <div className="searchable-select">
    <input id={id} ref={input} className="searchable-select-input" type="text" name={name} role="combobox"
      aria-autocomplete="list" aria-expanded={open} aria-controls={open ? listId : undefined}
      aria-activedescendant={open && active >= 0 ? listId + "-" + active : undefined}
      aria-invalid={invalid || (!!value && !selected) || undefined} aria-describedby={describedBy}
      required={required} disabled={disabled} autoComplete="off"
      value={open ? query : selected?.label ?? (value ? "Pilihan tersimpan tidak tersedia; pilih ulang" : "")}
      placeholder={open ? "Cari nama, SKU, atau spesifikasi..." : placeholder}
      onFocus={show} onClick={show} onBlur={() => { setExpanded(false); setQuery(""); }}
      onInvalid={() => { show(); input.current?.focus(); }} onKeyDown={keyDown}
      onChange={event => { setQuery(event.target.value); setExpanded(true); setSelection({ query: event.target.value, index: 0 }); }}/>
    {value && !disabled && <button type="button" className="searchable-select-clear" aria-label={"Hapus pilihan " + label.toLowerCase()}
      onPointerDown={event => event.preventDefault()} onClick={() => {
        onChange(""); setQuery(""); setExpanded(true); setSelection({ query: "", index: -1 }); input.current?.focus();
      }}><Icon name="close" size={13}/></button>}
    <span className="searchable-select-arrow" aria-hidden="true"><Icon name="chevron" size={13}/></span>
    {open && <div id={listId} ref={panel} className="searchable-select-panel" role="listbox" popover="manual" aria-label={"Pilihan " + label.toLowerCase()}>
      <p className="searchable-select-count" role="status">{matches.length ? `${matches.length} pilihan ditemukan` : "Tidak ada barang yang cocok. Coba nama atau SKU lain."}</p>
      {matches.map((option, index) => <button type="button" role="option" tabIndex={-1} key={option.value}
        id={listId + "-" + index} title={option.label} aria-selected={option.value === value} data-active={index === active || undefined}
        className="searchable-select-option" onPointerDown={event => event.preventDefault()} onClick={() => choose(option)}>
        {option.value === value && <span aria-hidden="true">✓ </span>}{option.label}
      </button>)}
    </div>}
  </div>;
}
