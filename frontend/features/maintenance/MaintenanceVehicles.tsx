"use client";

import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { canAccessModule } from "@/features/dashboard/constants/navigation";
import { api } from "@/lib/api";
import type { MaintenanceCompany } from "./dashboard-data";
import "./maintenance.css";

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

    return (
        <div className="ga-dashboard maintenance-assets">
            <section className="panel">
                <div className="panel-header">
                    <h2>Manajemen Kendaraan</h2>
                </div>

                <form
                    className="ga-filters"
                    onSubmit={event => {
                        event.preventDefault();
                        setSearch(input.trim());
                        setPage(1);
                    }}
                >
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

                    <div className="ma-search-action">
                        <Button type="submit" disabled={!valid}>Cari</Button>
                    </div>
                </form>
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
        <Modal title="Rincian Kendaraan" onClose={onClose}>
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
        <Modal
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