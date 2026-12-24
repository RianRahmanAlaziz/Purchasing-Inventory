"use client";

import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { api } from "@/lib/api";
import { jakartaToday } from "./dashboard-data";
import "./maintenance.css";

export const planViewPermissions = [
    "maintenance.vehicles.view",
    "maintenance.vehicles.view-all-companies",
    "maintenance.meters.view",
    "maintenance.plans.view",
] as const;

type Props = {
    profileId: number;
    assetName: string;
    assetType: string;
    meterMode: string;
    isActive: boolean;
    onClose: () => void;
};

type Version = {
    id: number;
    service_name: string;
    effective_from: string;
    interval_km: string | null;
    interval_months: number | null;
    interval_hours: string | null;
    warning_km: string | null;
    warning_days: number | null;
    warning_hours: string | null;
    reason: string;
};

type Plan = {
    id: number;
    service_code: string;
    effective_version: Version | null;
    versions_count: number;
    pinned_version_id: number | null;
};

type Schedule = {
    status: string;
    reason_code: string;
    baseline_service_date: string | null;
    triggers: Record<string, { target: string | null; current: string | null; status: string }>;
};

const labels: Record<string, string> = {
    normal: "Normal",
    due_soon: "Mendekati jatuh tempo",
    due: "Jatuh tempo",
    overdue: "Lewat jatuh tempo",
    unknown: "Belum dapat ditentukan",
    no_effective_version: "Belum ada versi yang berlaku",
    baseline_missing: "Baseline servis belum tersedia",
    odometer_km: "Odometer (KM)",
    hourmeter_hours: "Hourmeter (jam)",
    calendar: "Kalender",
};

function label(value: string) {
    return labels[value] ?? value.replaceAll("_", " ");
}

function interval(version: Version | null) {
    if (!version) return "Belum berlaku";
    return [
        version.interval_km && version.interval_km + " KM",
        version.interval_months && version.interval_months + " bulan",
        version.interval_hours && version.interval_hours + " jam",
    ].filter(Boolean).join(" / ");
}

function Pager({ page, last, busy, setPage }: {
    page: number; last: number; busy: boolean; setPage: (value: number) => void;
}) {
    return <div className="ma-pagination">
        <Button variant="secondary" disabled={busy || page <= 1} onClick={() => setPage(page - 1)}>Sebelumnya</Button>
        <span>{page} / {last}</span>
        <Button variant="secondary" disabled={busy || page >= last} onClick={() => setPage(page + 1)}>Berikutnya</Button>
    </div>;
}

export function VehicleServicePlans(props: Props) {
    const user = useSession();
    if (!planViewPermissions.every(permission => user.permissions.includes(permission))) {
        return <Modal className="maintenance-modal" title="Akses ditolak" onClose={props.onClose}>
            <p className="form-error">Anda tidak memiliki izin melihat rencana servis.</p>
        </Modal>;
    }
    const canManage = props.isActive && [
        "maintenance.vehicles.manage",
        "maintenance.vehicles.manage-all-companies",
        "maintenance.plans.manage",
    ].every(permission => user.permissions.includes(permission));
    return <Plans {...props} canManage={canManage} />;
}

function Plans(props: Props & { canManage: boolean }) {
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [selected, setSelected] = useState<Plan | null>(null);
    const [creating, setCreating] = useState(false);
    const base = `maintenance/vehicle-profiles/${props.profileId}/maintenance-plans`;
    const result = useApiData<Plan[]>(`${base}?page=${page}&per_page=15`, revision);
    const saved = () => {
        setCreating(false);
        setSelected(null);
        setPage(1);
        setRevision(value => value + 1);
    };
    if (creating && props.canManage) {
        return <PlanEditor {...props} path={base} onClose={() => setCreating(false)} onSaved={saved} />;
    }
    if (selected) {
        return <PlanDetail {...props} key={selected.id} plan={selected}
            onClose={() => setSelected(null)} onSaved={saved} />;
    }
    return <Modal className="maintenance-modal maintenance-modal-wide" title="Rencana Servis"
        description={props.assetName} onClose={props.onClose}>
        <div className="po-form-body maintenance-assets">
            {props.canManage && <div className="ma-page-actions">
                <Button onClick={() => setCreating(true)}>+ Tambah Rencana Servis</Button>
            </div>}
            {result.loading && <p className="loading-state">Memuat rencana servis...</p>}
            {result.error && <p className="form-error" role="alert">{result.error}</p>}
            {!result.loading && !result.error && <div className="table-scroll">
                <table>
                    <thead><tr><th>Kode servis</th><th>Nama servis</th><th>Interval berlaku</th><th>Versi</th><th>Aksi</th></tr></thead>
                    <tbody>
                        {(result.data ?? []).map(plan => <tr key={plan.id}>
                            <td>{plan.service_code}</td>
                            <td>{plan.effective_version?.service_name ?? "Belum berlaku"}</td>
                            <td>{interval(plan.effective_version)}</td>
                            <td>{plan.versions_count}</td>
                            <td><Button variant="secondary" onClick={() => setSelected(plan)}>Rincian</Button></td>
                        </tr>)}
                        {!result.data?.length && <tr><td colSpan={5} className="ma-empty">Belum ada rencana servis.</td></tr>}
                    </tbody>
                </table>
            </div>}
            <Pager page={page} last={result.lastPage ?? 1} busy={result.loading || !!result.error} setPage={setPage} />
        </div>
    </Modal>;
}

function PlanDetail(props: Props & { plan: Plan; canManage: boolean; onSaved: () => void }) {
    const [page, setPage] = useState(1);
    const [publishing, setPublishing] = useState(false);
    const base = `maintenance/maintenance-plans/${props.plan.id}/versions`;
    const versions = useApiData<Version[]>(`${base}?page=${page}&per_page=15`);
    const schedule = useApiData<Schedule[]>(`maintenance/service-schedules?plan_id=${props.plan.id}&per_page=1`);
    const latest = page === 1 && !versions.loading && !versions.error ? versions.data?.[0] : undefined;
    const row = !schedule.loading && !schedule.error ? schedule.data?.[0] : undefined;
    if (publishing && latest && props.canManage) {
        return <PlanEditor {...props} path={base} previous={latest} onClose={() => setPublishing(false)} />;
    }
    return <Modal className="maintenance-modal maintenance-modal-wide" title="Rincian Rencana Servis"
        description={props.plan.service_code} onClose={props.onClose}>
        <div className="po-form-body maintenance-assets">
            {schedule.loading && <p className="loading-state">Memuat jadwal servis...</p>}
            {schedule.error && <p className="form-error" role="alert">{schedule.error}</p>}
            {!schedule.loading && !schedule.error && !row && <p className="form-hint">Belum ada hasil evaluasi jadwal.</p>}
            {row && <>
                <dl className="ma-detail">
                    <div><dt>Status servis</dt><dd>{label(row.status)}</dd></div>
                    <div><dt>Servis terakhir terverifikasi</dt><dd>{row.baseline_service_date ?? "—"}</dd></div>
                    <div><dt>Keterangan</dt><dd>{label(row.reason_code)}</dd></div>
                </dl>
                {!!Object.keys(row.triggers ?? {}).length && <div className="table-scroll"><table>
                    <thead><tr><th>Trigger</th><th>Saat ini</th><th>Target</th><th>Status</th></tr></thead>
                    <tbody>{Object.entries(row.triggers).map(([type, trigger]) => <tr key={type}>
                        <td>{label(type)}</td><td>{trigger.current ?? "—"}</td><td>{trigger.target ?? "—"}</td><td>{label(trigger.status)}</td>
                    </tr>)}</tbody>
                </table></div>}
            </>}
            <div className="ma-page-actions">
                <h3>Riwayat Versi</h3>
                {props.canManage && latest && <Button onClick={() => setPublishing(true)}>+ Publikasikan Versi Baru</Button>}
            </div>
            {versions.loading && <p className="loading-state">Memuat versi...</p>}
            {versions.error && <p className="form-error" role="alert">{versions.error}</p>}
            {!versions.loading && !versions.error && <div className="table-scroll"><table>
                <thead><tr><th>Nama servis</th><th>Efektif mulai</th><th>Interval</th><th>Keterangan</th><th>Alasan</th></tr></thead>
                <tbody>{(versions.data ?? []).map(version => <tr key={version.id}>
                    <td>{version.service_name}</td><td>{version.effective_from}</td><td>{interval(version)}</td>
                    <td>{version.id === props.plan.pinned_version_id ? "Dipakai siklus aktif" : version.id === props.plan.effective_version?.id ? "Berlaku" : "Versi terpublikasi"}</td><td>{version.reason}</td>
                </tr>)}
                {!versions.data?.length && <tr><td colSpan={5} className="ma-empty">Belum ada versi.</td></tr>}</tbody>
            </table></div>}
            <Pager page={page} last={versions.lastPage ?? 1} busy={versions.loading || !!versions.error} setPage={setPage} />
        </div>
    </Modal>;
}

function PlanEditor({ assetType, meterMode, path, previous, onClose, onSaved }: Props & {
    path: string; previous?: Version; onSaved: () => void;
}) {
    const vehicle = assetType === "vehicle";
    const hourmeter = !vehicle && ["hourmeter_hours", "both"].includes(meterMode);
    const [form, setForm] = useState({
        service_code: "periodic_service",
        service_name: previous?.service_name ?? "Servis Berkala",
        effective_from: "",
        interval_km: previous ? previous.interval_km ?? "" : vehicle ? "10000" : "",
        interval_months: previous ? String(previous.interval_months ?? "") : vehicle ? "" : "2",
        interval_hours: previous?.interval_hours ?? "",
        warning_km: previous ? previous.warning_km ?? "" : vehicle ? "1000" : "",
        warning_days: previous ? String(previous.warning_days ?? "") : vehicle ? "" : "14",
        warning_hours: previous?.warning_hours ?? "",
        reason: "",
    });
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const pending = useRef(false);
    function change(key: keyof typeof form, value: string) {
        setForm(old => ({ ...old, [key]: value }));
    }
    async function submit(event: FormEvent) {
        event.preventDefault();
        if (pending.current || !validMode) return;
        if (form.effective_from <= jakartaToday(new Date()) ||
            (previous && form.effective_from <= previous.effective_from)) {
            setError("Tanggal efektif harus setelah hari ini (WIB) dan setelah versi terakhir.");
            return;
        }
        const decimal = (value: string) => value.trim() || null;
        const integer = (value: string) => value === "" ? null : Number(value);
        const body = {
            ...(!previous ? { service_code: form.service_code.trim() } : {}),
            service_name: form.service_name.trim(),
            effective_from: form.effective_from,
            interval_km: vehicle ? decimal(form.interval_km) : null,
            interval_months: integer(form.interval_months),
            interval_hours: hourmeter ? decimal(form.interval_hours) : null,
            warning_km: vehicle ? decimal(form.warning_km) : null,
            warning_days: form.interval_months ? integer(form.warning_days) : null,
            warning_hours: hourmeter && form.interval_hours ? decimal(form.warning_hours) : null,
            reason: form.reason.trim(),
        };
        pending.current = true;
        setSaving(true);
        setError("");
        try {
            await api<Version>(path, { method: "POST", body });
            onSaved();
        } catch (cause) {
            setError(cause instanceof Error ? cause.message : "Rencana servis gagal disimpan.");
        } finally {
            pending.current = false;
            setSaving(false);
        }
    }
    const validMode = vehicle ? ["odometer_km", "both"].includes(meterMode) : assetType === "heavy_equipment";
    const fields: { key: keyof typeof form; title: string; required?: boolean; integer?: boolean; max?: number; min?: number }[] = [
        ...(vehicle ? [{ key: "interval_km" as const, title: "Interval KM", required: true }, { key: "warning_km" as const, title: "Peringatan KM" }] : []),
        { key: "interval_months", title: "Interval bulan", required: !vehicle, integer: true, min: 1, max: 65535 },
        ...(hourmeter ? [{ key: "interval_hours" as const, title: "Interval hourmeter (jam)" }] : []),
        ...(form.interval_months ? [{ key: "warning_days" as const, title: "Peringatan hari", integer: true, min: 0, max: 65535 }] : []),
        ...(hourmeter && form.interval_hours ? [{ key: "warning_hours" as const, title: "Peringatan hourmeter (jam)" }] : []),
    ];
    return <Modal className="maintenance-modal" title={previous ? "Publikasikan Versi Baru" : "Tambah Rencana Servis"}
        description="Tanggal efektif harus setelah hari ini. Perubahan berlaku untuk siklus berikutnya."
        onClose={() => { if (!pending.current) onClose(); }}>
        <form className="po-form-body ma-form" onSubmit={submit}>
            {!previous && <label className="ma-field">Kode servis<input required pattern="[a-z][a-z0-9_]*" maxLength={80} value={form.service_code} onChange={e => change("service_code", e.target.value)} /></label>}
            <label className="ma-field">Nama servis<input required maxLength={200} value={form.service_name} onChange={e => change("service_name", e.target.value)} /></label>
            <label className="ma-field">Tanggal efektif<input required type="date" value={form.effective_from} onChange={e => change("effective_from", e.target.value)} /></label>
            {fields.map(field => <label className="ma-field" key={field.key}>
                {field.title}
                <input required={field.required} type={field.integer ? "number" : "text"}
                    inputMode={field.integer ? "numeric" : "decimal"}
                    min={field.min} max={field.max} step={field.integer ? 1 : undefined}
                    pattern={field.integer ? undefined : "[0-9]{1,15}([.][0-9]{1,3})?"}
                    value={form[field.key]} onChange={e => change(field.key, e.target.value)} />
            </label>)}
            <label className="ma-field">Alasan<textarea required minLength={10} maxLength={1000} rows={3} value={form.reason} onChange={e => change("reason", e.target.value)} /></label>
            {!validMode && <p className="form-error">Jenis aset atau mode meter tidak mendukung rencana ini.</p>}
            {error && <p className="form-error" role="alert">{error}</p>}
            <div className="po-form-footer">
                <Button type="button" variant="secondary" disabled={saving} onClick={onClose}>Batal</Button>
                <Button type="submit" disabled={saving || !validMode}>{saving ? "Menyimpan..." : "Simpan"}</Button>
            </div>
        </form>
    </Modal>;
}
