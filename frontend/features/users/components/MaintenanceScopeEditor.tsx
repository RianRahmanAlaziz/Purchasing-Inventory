"use client";

import { useRef, useState } from "react";
import { api } from "@/lib/api";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { AccessForm } from "./AccessForm";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import type { Account } from "../types";

type Scope = {
  mode: "all" | "selected" | "none"; version: number; company_ids: number[]; editable: boolean;
  companies: {id: number; name: string}[];
  history: {id: number; before_mode: string; mode: string; reason: string; actor_id: number; created_at: string}[];
  company_history: {id: number; company_id: number; is_granted: boolean; reason: string; actor_id: number; created_at: string}[];
};
export function MaintenanceScopeEditor({account,close,saved}: {account:Account;close:()=>void;saved:(message:string)=>void}) {
  const [revision,setRevision]=useState(0);
  const result=useApiData<Scope>(`users/${account.id}/maintenance-scope`,revision);
  const scope=!result.loading&&!result.error?result.data:null;
  if(!scope) return <Modal title="Akses Perusahaan Maintenance & GA" onClose={close}>
    <div className="po-form-body">{result.loading?<p role="status">Memuat akses PT…</p>:<p className="form-error" role="alert">{result.error||"Data akses belum tersedia."}</p>}
    <Button variant="secondary" disabled={result.loading} onClick={()=>setRevision(value=>value+1)}>Muat ulang</Button></div>
  </Modal>;
  return <ScopeForm key={scope.version} scope={scope} account={account} close={close} saved={saved} reload={()=>setRevision(value=>value+1)}/>;
}
function ScopeForm({scope,account,close,saved,reload}: {scope:Scope;account:Account;close:()=>void;saved:(message:string)=>void;reload:()=>void}) {
  const [mode,setMode]=useState(scope.mode==="all"?"all":"selected");
  const [selected,setSelected]=useState(scope.company_ids);
  const [reason,setReason]=useState("");
  const [query,setQuery]=useState("");
  const submission=useRef<{signature:string;key:string}|null>(null);
  async function save() {
    const body={mode,company_ids:mode==="all"?[]:selected,reason:reason.trim(),version:scope.version};
    const signature=JSON.stringify(body);
    if(submission.current?.signature!==signature)submission.current={signature,key:crypto.randomUUID()};
    await api(`users/${account.id}/maintenance-scope`,{method:"PUT",body:{...body,idempotency_key:submission.current!.key}});
    saved("Akses perusahaan Maintenance & GA diperbarui. Berlaku pada request berikutnya.");
  }
  return <AccessForm title={"Akses Perusahaan Maintenance & GA · "+account.name} close={close} save={save} disabled={!scope.editable||reason.trim().length<5}>
    <p className="access-hint">Mode saat ini: {scope.mode==="all"?"Seluruh PT":scope.mode==="selected"?"PT tertentu":"Akses ditolak (histori tidak valid)"}. Pengaturan ini tidak menambah izin tindakan.</p>
    {!scope.editable&&<p role="status">Akun sendiri, akun nonaktif, dan cakupan bawaan Super Admin tidak dapat diubah di sini.</p>}
    <label className="editor-field"><span className="editor-label">Cakupan PT</span><select aria-label="Cakupan PT" value={mode} disabled={!scope.editable} onChange={event=>setMode(event.target.value)}>
      <option value="all">Seluruh PT</option><option value="selected">PT tertentu</option>
    </select></label>
    {mode==="all"?<p className="access-hint">Mencakup seluruh PT aktif, termasuk PT baru yang aktif.</p>:<fieldset className="access-choices"><legend>PT yang diizinkan</legend>
      <input aria-label="Cari PT" placeholder="Cari nama PT…" value={query} onChange={event=>setQuery(event.target.value)}/>
      <div className="access-choice-list">{scope.companies.filter(company=>company.name.toLowerCase().includes(query.trim().toLowerCase())).map(company=><label className="access-choice" key={company.id}>
        <input type="checkbox" disabled={!scope.editable} checked={selected.includes(company.id)} onChange={()=>setSelected(values=>values.includes(company.id)?values.filter(id=>id!==company.id):[...values,company.id])}/><span>{company.name}</span>
      </label>)}</div><p className="access-hint">Tanpa pilihan PT berarti tidak ada akses perusahaan.</p></fieldset>}
    <label className="editor-field"><span className="editor-label">Alasan perubahan</span><textarea required minLength={5} maxLength={1000} disabled={!scope.editable} value={reason} onChange={event=>setReason(event.target.value)}/></label>
    <Button type="button" variant="secondary" onClick={reload}>Muat ulang akses terbaru</Button>
    <details><summary>Riwayat perubahan akses (30 terakhir per jenis)</summary>
      {scope.history.map(event=><p key={event.id}>{event.created_at} · #{event.actor_id} · {event.before_mode} → {event.mode} · {event.reason}</p>)}
      {scope.company_history.map(event=><p key={"pt"+event.id}>{event.created_at} · #{event.actor_id} · PT #{event.company_id} · {event.is_granted?"Diberikan":"Dicabut"} · {event.reason}</p>)}
      {!scope.history.length&&!scope.company_history.length&&<p>Belum ada perubahan akses.</p>}
    </details>
  </AccessForm>;
}
