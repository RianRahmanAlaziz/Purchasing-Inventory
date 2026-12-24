"use client";

import { useEffect, useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { canAccessModule } from "@/features/dashboard/constants/navigation";
import { VehicleMeters } from "./VehicleMeters";
import { VehicleServicePlans, planViewPermissions } from "./VehicleServicePlans";
import { api } from "@/lib/api";
import { OpeningAssetRegistration } from "./OpeningAssetActions";
import { canContinueVehicleProfile, openingAccess } from "./opening-asset-data";
import type { MaintenanceCompany } from "./dashboard-data";
import { Icon } from "@/components/ui/Icon";
import "./maintenance.css";
import "./opening-asset.css";

type VehicleAsset = {
    id: number;
    asset_code: string;
    asset_name: string;
    asset_type: string;
    is_active: boolean;
    company: MaintenanceCompany | null;
};

type Vehicle = {
    id: number;
    asset_id: number;
    asset: VehicleAsset | null;
    fleet_number: string | null;
    registration_number: string | null;
    brand: string | null;
    model: string | null;
    manufacture_year: number | null;
    chassis_number: string | null;
    engine_number: string | null;
    meter_mode: string;
    notes: string | null;
};

const meterModes = {
    odometer_km: "Odometer (KM)",
    hourmeter_hours: "Hourmeter (Jam)",
    both: "KM dan Hourmeter",
};

function meterLabel(mode: string) {
    return meterModes[mode as keyof typeof meterModes] ?? mode;
}

export function MaintenanceVehicles() {
    const user = useSession();

    if (!canAccessModule(user, "maintenance-vehicles")) {
        return <p className="form-error">Anda tidak memiliki akses Manajemen Kendaraan.</p>;
    }

    return <VehicleList />;
}

function VehicleList() {
    const user = useSession();
    const [creating, setCreating] = useState(false);
    const canCreate = [
        "maintenance.assets.view",
        "maintenance.assets.view-all-companies",
        "maintenance.vehicles.manage",
        "maintenance.vehicles.manage-all-companies",
    ].every(permission => user.permissions.includes(permission));

    const [company, setCompany] = useState("all");
    const [assetType, setAssetType] = useState("");
    const [input, setInput] = useState("");
    const [search, setSearch] = useState("");
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [selected, setSelected] = useState<number | null>(null);

    const lookup = useApiData<MaintenanceCompany[]>(
        "maintenance/ga-dashboard/companies",
        revision
    );

    const companies = !lookup.loading && !lookup.error
        ? lookup.data ?? []
        : [];

    const valid = companies.length > 0 && (
        company === "all" ||
        companies.some(item => String(item.id) === company)
    );

    const params = new URLSearchParams({
        page: String(page),
        per_page: "15",
    });

    if (company !== "all") params.set("company_id", company);
    if (assetType) params.set("asset_type", assetType);
    if (search) params.set("search", search);

    const result = useApiData<Vehicle[]>(
        valid ? `maintenance/vehicle-profiles?${params}` : null,
        revision
    );

    const rows = !result.loading && !result.error
        ? result.data ?? []
        : [];

    const lastPage = result.lastPage ?? 1;

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setSearch(input.trim());
            setPage(1);
        }, 300);

        return () => window.clearTimeout(timer);
    }, [input]);

    return (
        <div className="ga-dashboard maintenance-assets ma-list-page">
            <section className="panel">
                <div className="panel-header">
                    <h2>Manajemen Kendaraan</h2>
                    {canCreate && (
                        <Button disabled={!valid} onClick={() => setCreating(true)}>
                            <Icon name="plus" size={16} />
                            Tambah Kendaraan
                        </Button>
                    )}
                </div>

                <div className="ga-filters ma-three-filters">
                    <label>
                        Perusahaan
                        <select
                            value={company}
                            onChange={event => {
                                setCompany(event.target.value);
                                setPage(1);
                            }}
                        >
                            <option value="all">Seluruh PT yang diizinkan</option>
                            {companies.map(item => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </select>
                    </label>

                    <label>
                        Jenis aset
                        <select
                            value={assetType}
                            onChange={event => {
                                setAssetType(event.target.value);
                                setPage(1);
                            }}
                        >
                            <option value="">Semua jenis</option>
                            <option value="vehicle">Kendaraan</option>
                            <option value="heavy_equipment">Alat Berat</option>
                        </select>
                    </label>

                    <label>
                        Pencarian
                        <input
                            type="search"
                            maxLength={100}
                            placeholder="No. polisi, armada, merek..."
                            value={input}
                            onChange={event => setInput(event.target.value)}
                        />
                    </label>

                </div>
            </section>

            {(lookup.loading || result.loading) && (
                <p className="loading-state">Memuat data...</p>
            )}

            {(lookup.error || result.error) && (
                <p className="form-error" role="alert">
                    {lookup.error || result.error}
                </p>
            )}

            {!lookup.loading && !lookup.error && !valid && (
                <section className="panel ga-message">
                    <p>Belum ada akses PT atau PT yang dipilih tidak tersedia.</p>
                </section>
            )}

            {valid && (
                <section className="panel module-panel">
                    <div className="panel-header">
                        <h2>Daftar Kendaraan & Alat Berat</h2>
                    </div>

                    {!result.loading && !result.error && (
                        <div className="table-scroll">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Kode Aset</th>
                                        <th>Kendaraan</th>
                                        <th>No. Polisi</th>
                                        <th>PT Pemilik</th>
                                        <th>Meter</th>
                                        <th>Status</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map(vehicle => (
                                        <tr key={vehicle.id}>
                                            <td>{vehicle.asset?.asset_code ?? "—"}</td>
                                            <td>{vehicle.asset?.asset_name ?? "—"}</td>
                                            <td>{vehicle.registration_number ?? "—"}</td>
                                            <td>{vehicle.asset?.company?.name ?? "—"}</td>
                                            <td>{meterLabel(vehicle.meter_mode)}</td>
                                            <td>
                                                {vehicle.asset
                                                    ? vehicle.asset.is_active ? "Aktif" : "Nonaktif"
                                                    : "—"}
                                            </td>
                                            <td>
                                                <Button
                                                    variant="secondary"
                                                    onClick={() => setSelected(vehicle.id)}
                                                >
                                                    Rincian
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}

                                    {!rows.length && (
                                        <tr>
                                            <td colSpan={7} className="ma-empty">
                                                Belum ada profil kendaraan.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <div className="ma-pagination">
                        <span>{result.paginationTotal ?? "—"} kendaraan</span>
                        <div className="ma-page-actions">
                            <Button
                                variant="secondary"
                                disabled={page <= 1 || result.loading}
                                onClick={() => setPage(value => value - 1)}
                            >
                                Sebelumnya
                            </Button>
                            <span>{page} / {lastPage}</span>
                            <Button
                                variant="secondary"
                                disabled={page >= lastPage || result.loading || !!result.error}
                                onClick={() => setPage(value => value + 1)}
                            >
                                Berikutnya
                            </Button>
                        </div>
                    </div>
                </section>
            )}

            {creating && valid && canCreate && (
                <VehicleAssetPicker
                    company={company}
                    companies={companies}
                    onClose={() => setCreating(false)}
                    onSaved={() => {
                        setCreating(false);
                        setAssetType("");
                        setInput("");
                        setSearch("");
                        setPage(1);
                        setRevision(value => value + 1);
                    }}
                />
            )}

            {selected !== null && valid && (
                <VehicleDetail
                    key={selected}
                    id={selected}
                    onClose={() => setSelected(null)}
                    onSaved={() => {
                        setSelected(null);
                        setRevision(value => value + 1);
                    }}
                />
            )}
        </div>
    );
}

function VehicleDetail({
    id,
    onClose,
    onSaved,
}: {
    id: number;
    onClose: () => void;
    onSaved: () => void;
}) {
    const user = useSession();
    const [editing, setEditing] = useState(false);
    const [showMeters, setShowMeters] = useState(false);
    const [showPlans, setShowPlans] = useState(false);
    const canViewPlans = planViewPermissions.every(permission => user.permissions.includes(permission));
    const canViewMeters = user.permissions.includes(
        "maintenance.meters.view"
    );
    const result = useApiData<Vehicle>(
        `maintenance/vehicle-profiles/${id}`
    );

    const vehicle = !result.loading && !result.error
        ? result.data
        : null;

    const canManage = [
        "maintenance.vehicles.manage",
        "maintenance.vehicles.manage-all-companies",
    ].every(permission => user.permissions.includes(permission));
    if (showPlans && vehicle?.asset && canViewPlans) {
        return (
            <VehicleServicePlans
                profileId={vehicle.id}
                assetName={vehicle.asset.asset_name}
                assetType={vehicle.asset.asset_type}
                meterMode={vehicle.meter_mode}
                isActive={vehicle.asset.is_active}
                onClose={() => setShowPlans(false)}
            />
        );
    }
    if (showMeters && vehicle?.asset && canViewMeters) {
        return (
            <VehicleMeters
                profileId={vehicle.id}
                assetName={vehicle.asset.asset_name}
                meterMode={vehicle.meter_mode}
                isActive={vehicle.asset.is_active}
                onClose={() => setShowMeters(false)}
            />
        );
    }
    if (editing && vehicle?.asset && canManage) {
        return (
            <VehicleProfileForm
                asset={vehicle.asset}
                vehicle={vehicle}
                onClose={() => setEditing(false)}
                onSaved={onSaved}
            />
        );
    }

    return (
        <Modal className="maintenance-modal" title="Rincian Kendaraan" onClose={onClose}>
            <div className="po-form-body">
                {result.loading && <p>Memuat rincian...</p>}
                {result.error && <p className="form-error">{result.error}</p>}

                {vehicle && (
                    <dl className="ma-detail">
                        {[
                            ["Nama Aset", vehicle.asset?.asset_name],
                            ["PT Pemilik", vehicle.asset?.company?.name],
                            ["Nomor Armada", vehicle.fleet_number],
                            ["Nomor Polisi", vehicle.registration_number],
                            ["Merek", vehicle.brand],
                            ["Model", vehicle.model],
                            ["Tahun Pembuatan", vehicle.manufacture_year],
                            ["Nomor Rangka", vehicle.chassis_number],
                            ["Nomor Mesin", vehicle.engine_number],
                            ["Meter", meterLabel(vehicle.meter_mode)],
                            ["Catatan", vehicle.notes],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt>{label}</dt>
                                <dd>{value ?? "—"}</dd>
                            </div>
                        ))}
                    </dl>
                )}

                {vehicle?.asset?.is_active && canManage && (
                    <div className="modal-actions">
                        <Button onClick={() => setEditing(true)}>
                            Edit Profil
                        </Button>
                    </div>
                )}
                {vehicle?.asset && canViewPlans && (
                    <div className="modal-actions">
                        <Button variant="secondary" onClick={() => setShowPlans(true)}>
                            Rencana Servis
                        </Button>
                    </div>
                )}
                {vehicle && canViewMeters && (
                    <div className="modal-actions">
                        <Button
                            variant="secondary"
                            onClick={() => setShowMeters(true)}
                        >
                            KM & Hourmeter
                        </Button>
                    </div>
                )}
            </div>
        </Modal>
    );
}

const fields = [
    ["fleet_number", "Nomor Armada", 60],
    ["registration_number", "Nomor Polisi", 30],
    ["brand", "Merek", 100],
    ["model", "Model", 120],
    ["chassis_number", "Nomor Rangka", 120],
    ["engine_number", "Nomor Mesin", 120],
] as const;

export function VehicleProfileForm({
    asset,
    vehicle,
    onClose,
    onSaved,
}: {
    asset: VehicleAsset;
    vehicle?: Vehicle;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [form, setForm] = useState({
        fleet_number: vehicle?.fleet_number ?? "",
        registration_number: vehicle?.registration_number ?? "",
        brand: vehicle?.brand ?? "",
        model: vehicle?.model ?? "",
        manufacture_year: String(vehicle?.manufacture_year ?? ""),
        chassis_number: vehicle?.chassis_number ?? "",
        engine_number: vehicle?.engine_number ?? "",
        meter_mode: vehicle?.meter_mode ?? (
            asset.asset_type === "heavy_equipment"
                ? "hourmeter_hours"
                : "odometer_km"
        ),
        notes: vehicle?.notes ?? "",
        reason: "",
    });

    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const pending = useRef(false);

    function change(name: keyof typeof form, value: string) {
        setForm(previous => ({ ...previous, [name]: value }));
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (pending.current) return;

        pending.current = true;
        setSaving(true);
        setError("");

        try {
            await api(
                vehicle
                    ? `maintenance/vehicle-profiles/${vehicle.id}`
                    : "maintenance/vehicle-profiles",
                {
                    method: vehicle ? "PATCH" : "POST",
                    body: {
                        ...Object.fromEntries(
                            fields.map(([name]) => [
                                name,
                                form[name].trim() || null,
                            ])
                        ),
                        manufacture_year: form.manufacture_year
                            ? Number(form.manufacture_year)
                            : null,
                        meter_mode: form.meter_mode,
                        notes: form.notes.trim() || null,
                        reason: form.reason.trim(),
                        ...(vehicle ? {} : { asset_id: asset.id }),
                    },
                }
            );

            onSaved();
        } catch (cause) {
            setError(
                cause instanceof Error
                    ? cause.message
                    : "Profil gagal disimpan."
            );
        } finally {
            pending.current = false;
            setSaving(false);
        }
    }

    return (
        <Modal className="maintenance-modal"
            title={vehicle ? "Edit Profil Kendaraan" : "Buat Profil Kendaraan"}
            description={`${asset.asset_code} — ${asset.asset_name}`}
            onClose={() => {
                if (!pending.current) onClose();
            }}
        >
            <form className="ma-form" onSubmit={submit}>
                <div className="po-form-body">
                    {fields.map(([name, label, max]) => (
                        <label className="ma-field" key={name}>
                            {label}
                            <input
                                value={form[name]}
                                maxLength={max}
                                disabled={saving}
                                onChange={event => change(name, event.target.value)}
                            />
                        </label>
                    ))}

                    <label className="ma-field">
                        Tahun Pembuatan
                        <input
                            type="number"
                            min={1900}
                            max={2100}
                            value={form.manufacture_year}
                            disabled={saving}
                            onChange={event => change("manufacture_year", event.target.value)}
                        />
                    </label>

                    <label className="ma-field">
                        Jenis Meter
                        <select
                            value={form.meter_mode}
                            disabled={saving}
                            onChange={event => change("meter_mode", event.target.value)}
                        >
                            {Object.entries(meterModes).map(([value, label]) => (
                                <option key={value} value={value}>{label}</option>
                            ))}
                        </select>
                    </label>

                    <label className="ma-field">
                        Catatan
                        <textarea
                            value={form.notes}
                            maxLength={5000}
                            disabled={saving}
                            onChange={event => change("notes", event.target.value)}
                        />
                    </label>

                    <label className="ma-field">
                        Alasan {vehicle ? "perubahan" : "registrasi"}
                        <textarea
                            required
                            minLength={10}
                            maxLength={1000}
                            value={form.reason}
                            disabled={saving}
                            onChange={event => change("reason", event.target.value)}
                        />
                    </label>

                    {error && <p className="form-error" role="alert">{error}</p>}
                </div>

                <div className="modal-actions">
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={saving}
                        onClick={onClose}
                    >
                        Batal
                    </Button>
                    <Button type="submit" disabled={saving}>
                        {saving ? "Menyimpan..." : "Simpan Profil"}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}

function VehicleAssetPicker({
    company,
    companies,
    onClose,
    onSaved,
}: {
    company: string;
    companies: MaintenanceCompany[];
    onClose: () => void;
    onSaved: () => void;
}) {
    const user = useSession();
    const canRegister = openingAccess(user).register;
    const scopedCompanies = companies.filter(item => company === "all" || String(item.id) === company);
    const [opening, setOpening] = useState(false);
    const [registeredId, setRegisteredId] = useState<number | null>(null);
    const [notice, setNotice] = useState("");
    const [revision, setRevision] = useState(0);
    const [type, setType] = useState<"vehicle" | "heavy_equipment">("vehicle");
    const [input, setInput] = useState("");
    const [search, setSearch] = useState("");
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState<VehicleAsset | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setSearch(input.trim());
            setPage(1);
        }, 300);
        return () => window.clearTimeout(timer);
    }, [input]);

    const params = new URLSearchParams({
        asset_type: type,
        is_active: "1",
        without_vehicle_profile: "1",
        page: String(page),
        per_page: "15",
    });

    if (company !== "all") params.set("company_id", company);
    if (search) params.set("search", search);

    const result = useApiData<VehicleAsset[]>(opening || registeredId !== null || selected ? null : `maintenance/assets?${params}`, revision);
    const rows = !result.loading && !result.error ? result.data ?? [] : [];
    const lastPage = result.lastPage ?? 1;

    function returnToPicker() {
        setOpening(false);
        setRegisteredId(null);
        setSelected(null);
        setInput("");
        setSearch("");
        setPage(1);
        setRevision(value => value + 1);
    }

    if (opening && canRegister) {
        return <OpeningAssetRegistration
            companies={scopedCompanies}
            initialCompany={company}
            vehicleType={type}
            onClose={() => setOpening(false)}
            onSaved={(message, assetId) => {
                setNotice(message + " Lanjutkan pembuatan profil kendaraan.");
                setOpening(false);
                setInput("");
                setSearch("");
                setPage(1);
                setRevision(value => value + 1);
                if (assetId !== undefined) setRegisteredId(assetId);
            }}
        />;
    }

    if (registeredId !== null) {
        return <RegisteredVehicleProfile
            id={registeredId}
            type={type}
            companies={scopedCompanies}
            onClose={returnToPicker}
            onSaved={onSaved}
        />;
    }

    if (selected) {
        return (
            <VehicleProfileForm
                asset={selected}
                onClose={() => setSelected(null)}
                onSaved={onSaved}
            />
        );
    }

    return (
        <Modal className="maintenance-modal maintenance-modal-wide"
            title="Tambah Kendaraan"
            description="Pilih aset aktif yang belum memiliki profil kendaraan."
            onClose={onClose}
        >
            <div className="po-form-body maintenance-assets">
                <label className="ma-field">
                    Jenis Aset
                    <select value={type} onChange={event => {
                        setType(event.target.value as "vehicle" | "heavy_equipment");
                        setPage(1);
                        setNotice("");
                    }}>
                        <option value="vehicle">Kendaraan</option>
                        <option value="heavy_equipment">Alat Berat</option>
                    </select>
                </label>

                <label className="ma-field">
                    Cari Aset
                    <input type="search" maxLength={100}
                        placeholder="Nama atau kode aset..."
                        value={input}
                        onChange={event => setInput(event.target.value)}
                    />
                </label>

                {notice && <p role="status">{notice}</p>}

                {canRegister && scopedCompanies.length > 0 && (
                    <div className="ga-actions">
                        <Button onClick={() => setOpening(true)}>
                            <Icon name="plus" size={16} />
                            Registrasi Aset Existing
                        </Button>
                    </div>
                )}

                {result.loading && <p className="loading-state">Memuat aset...</p>}
                {result.error && <p className="form-error" role="alert">{result.error}</p>}

                {!result.loading && !result.error && (
                    <div className="table-scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Kode Aset</th>
                                    <th>Nama Aset</th>
                                    <th>PT Pemilik</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map(asset => (
                                    <tr key={asset.id}>
                                        <td>{asset.asset_code}</td>
                                        <td>{asset.asset_name}</td>
                                        <td>{asset.company?.name ?? "—"}</td>
                                        <td>
                                            <Button variant="secondary" onClick={() => setSelected(asset)}>
                                                Pilih
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                                {!rows.length && (
                                    <tr>
                                        <td colSpan={4} className="ma-empty">
                                            Tidak ada aset kendaraan tanpa profil yang tersedia.
                                            {canRegister ? " Gunakan Registrasi Aset Existing jika kendaraan belum terdaftar." : " Hubungi pengelola aset untuk registrasi."}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="ma-pagination">
                    <Button variant="secondary"
                        disabled={page <= 1 || result.loading}
                        onClick={() => setPage(value => value - 1)}>
                        Sebelumnya
                    </Button>
                    <span>{page} / {lastPage}</span>
                    <Button variant="secondary"
                        disabled={page >= lastPage || result.loading || !!result.error}
                        onClick={() => setPage(value => value + 1)}>
                        Berikutnya
                    </Button>
                </div>
            </div>
        </Modal>
    );
}


function RegisteredVehicleProfile({
    id, type, companies, onClose, onSaved,
}: {
    id: number;
    type: "vehicle" | "heavy_equipment";
    companies: MaintenanceCompany[];
    onClose: () => void;
    onSaved: () => void;
}) {
    const [revision, setRevision] = useState(0);
    const result = useApiData<VehicleAsset>(`maintenance/assets/${id}`, revision);
    const asset = !result.loading && !result.error ? result.data : null;
    const allowed = canContinueVehicleProfile(asset, id, type, companies);

    if (asset && allowed) {
        return <VehicleProfileForm asset={asset} onClose={onClose} onSaved={onSaved} />;
    }

    return (
        <Modal className="maintenance-modal" title="Lanjutkan Profil Kendaraan"
            description="Aset telah tersimpan. Anda dapat kembali ke daftar kandidat tanpa mendaftarkan aset ulang."
            onClose={onClose}>
            <div className="po-form-body ma-form">
                {result.loading ? <p className="loading-state" role="status">Memuat data aset...</p> :
                    <p className="form-error" role="alert">{result.error || "Aset tidak aktif, berbeda jenis, atau tidak berada dalam cakupan PT."}</p>}
                <div className="modal-actions">
                    <Button variant="secondary" onClick={onClose}>Kembali ke Daftar Aset</Button>
                    <Button disabled={result.loading} onClick={() => setRevision(value => value + 1)}>Coba Lagi</Button>
                </div>
            </div>
        </Modal>
    );
}
