"use client";

import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Icon } from "@/components/ui/Icon";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { canAccessModule } from "@/features/dashboard/constants/navigation";
import { useApiData } from "@/features/modules/hooks/useApiData";
import type { MaintenanceCompany } from "./dashboard-data";
import {
    AssetRegistration,
    AssetMetadataEditor,
} from "./AssetActions";
import { VehicleProfileForm } from "./MaintenanceVehicles";
import { OpeningAssetRegistration, OpeningAssetImport } from "./OpeningAssetActions";
import { assetExportPath, openingAccess, openingTypes } from "./opening-asset-data";
import { downloadOpeningWorkbook } from "./opening-asset-download";
import "./maintenance.css";
import "./opening-asset.css";

type Asset = {
    id: number;
    asset_code: string;
    asset_name: string;
    asset_type: string;
    serial_number: string | null;
    company_id: number;
    company: MaintenanceCompany | null;
    location_company: MaintenanceCompany | null;
    location: string | null;
    location_source: string;
    inventory_status: string | null;
    notes: string | null;
    is_active: boolean;
    registration_source: string;
    registered_at: string | null;
    registrar: {
        id: number;
        name: string;
    } | null;
    item: {
        id: number;
        sku: string;
        name: string;
    } | null;
    office_asset_id: number | null;
};

const assetTypes: Record<string, string> = {
    vehicle: "Kendaraan",
    heavy_equipment: "Alat Berat",
    office_asset: "Aset Kantor",
    office_equipment: "Peralatan Kantor",
    facility: "Fasilitas",
    building: "Gedung",
};

function typeLabel(value: string) {
    return assetTypes[value] ?? value.replaceAll("_", " ");
}

function dateLabel(value: string | null) {
    if (!value) return "—";

    const date = new Date(value);

    return Number.isNaN(date.valueOf())
        ? "—"
        : date.toLocaleDateString("id-ID", {
            timeZone: "Asia/Jakarta",
        });
}

export function MaintenanceAssets() {
    const user = useSession();

    if (!canAccessModule(user, "maintenance-assets")) {
        return (
            <p className="form-error" role="alert">
                Anda tidak memiliki akses Manajemen Aset.
            </p>
        );
    }

    return <AssetList />;
}

function AssetList() {
    const user = useSession();
    const [registering, setRegistering] = useState<"grn" | "opening" | "import" | null>(null);
    const access = openingAccess(user);
    const [downloadBusy, setDownloadBusy] = useState(false);
    const downloadLock = useRef(false);
    const [actionError, setActionError] = useState("");
    const [actionMessage, setActionMessage] = useState("");
    const canRegister = user.roles.some(role =>
        ["super_admin", "hr"].includes(role)
    ) &&
        [
            "maintenance.assets.candidates.view",
            "maintenance.assets.view-all-companies",
            "maintenance.assets.register-from-receipt",
            "maintenance.assets.manage-all-companies",
        ].every(permission => user.permissions.includes(permission));

    const [revision, setRevision] = useState(0);
    const [companyId, setCompanyId] = useState("all");
    const [searchInput, setSearchInput] = useState("");
    const [search, setSearch] = useState("");
    const [status, setStatus] = useState("");
    const [assetType, setAssetType] = useState("");
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const [selected, setSelected] = useState<number | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setSearch(searchInput.trim());
            setPage(1);
            setSelected(null);
        }, 300);
        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const lookup = useApiData<MaintenanceCompany[]>(
        "maintenance/ga-dashboard/companies",
        revision,
    );

    const companies =
        !lookup.loading && !lookup.error
            ? lookup.data ?? []
            : [];

    const validCompany =
        companies.length > 0 &&
        (
            companyId === "all" ||
            companies.some(
                company => String(company.id) === companyId
            )
        );

    const params = new URLSearchParams({
        page: String(page),
        per_page: String(perPage),
    });

    if (companyId !== "all") {
        params.set("company_id", companyId);
    }

    if (search.trim()) {
        params.set("search", search.trim());
    }

    if (status !== "") {
        params.set("is_active", status);
    }

    if (assetType) params.set("asset_type", assetType);

    const result = useApiData<Asset[]>(
        validCompany
            ? `maintenance/assets?${params.toString()}`
            : null,
        revision,
    );

    const rows =
        !result.loading && !result.error
            ? result.data ?? []
            : [];

    const total = result.paginationTotal;
    const lastPage = result.lastPage ?? 1;

    function resetPage() {
        setPage(1);
        setSelected(null);
    }

    function reload() {
        setSelected(null);
        setRevision(value => value + 1);
    }

    function finishRegistration(message: string) {
        setRegistering(null);
        setActionMessage(message);
        setPage(1);
        reload();
    }

    async function exportAssets() {
        if (!access.exportWorkbook || !validCompany || downloadLock.current || search !== searchInput.trim()) return;
        downloadLock.current = true;
        setDownloadBusy(true);
        setActionError("");
        setActionMessage("");
        try {
            await downloadOpeningWorkbook(assetExportPath(params), "master-aset.xlsx");
        } catch (cause) {
            setActionError(cause instanceof Error ? cause.message : "Export aset gagal.");
        } finally {
            downloadLock.current = false;
            setDownloadBusy(false);
        }
    }

    return (
        <div className="ga-dashboard maintenance-assets ma-list-page">
            <div className="page-heading">
                <div>
                    <div className="eyebrow">
                        <span className="status-dot" />
                        MAINTENANCE &amp; GA
                    </div>

                    <h1>Manajemen Aset</h1>

                    <p>
                        Daftar aset berdasarkan perusahaan pemilik
                        dan cakupan akses Anda.
                    </p>
                </div>

                <div className="ga-actions">
                    <Button
                        variant="secondary"
                        onClick={reload}
                        disabled={lookup.loading || result.loading}
                    >
                        Muat ulang
                    </Button>

                    {canRegister && (
                        <Button
                            disabled={!validCompany}
                            onClick={() => setRegistering("grn")}
                        >
                            <Icon name="plus" size={16} />
                            Registrasi dari GRN
                        </Button>
                    )}
                    {access.register && (
                        <Button disabled={!validCompany} onClick={() => setRegistering("opening")}>
                            <Icon name="plus" size={16} />
                            Registrasi Aset Existing
                        </Button>
                    )}
                    {access.importWorkbook && (
                        <Button variant="secondary" disabled={!validCompany} onClick={() => setRegistering("import")}>Import Excel</Button>
                    )}
                    {access.exportWorkbook && (
                        <Button variant="secondary" disabled={!validCompany || downloadBusy || result.loading || !!result.error || search !== searchInput.trim()}
                            onClick={() => void exportAssets()}>
                            {downloadBusy ? "Mengunduh..." : "Export Excel"}
                        </Button>
                    )}
                </div>
            </div>

            {actionError && <p className="form-error" role="alert">{actionError}</p>}
            {actionMessage && <p role="status">{actionMessage}</p>}

            <div className="panel ga-filters ma-opening-filters">
                <label>
                    PT pemilik

                    <select
                        value={companyId}
                        disabled={lookup.loading || !companies.length}
                        onChange={event => {
                            resetPage();
                            setCompanyId(event.target.value);
                        }}
                    >
                        <option value="all">Semua PT</option>

                        {companies.map(company => (
                            <option key={company.id} value={company.id}>
                                {company.name}
                            </option>
                        ))}
                    </select>
                </label>

                <label>
                    Status

                    <select
                        value={status}
                        onChange={event => {
                            resetPage();
                            setStatus(event.target.value);
                        }}
                    >
                        <option value="">Semua status</option>
                        <option value="1">Aktif</option>
                        <option value="0">Nonaktif</option>
                    </select>
                </label>

                <label>
                    Jenis aset
                    <select value={assetType} onChange={event => {
                        resetPage();
                        setAssetType(event.target.value);
                    }}>
                        <option value="">Semua jenis</option>
                        {Object.entries(openingTypes).map(([value, label]) =>
                            <option key={value} value={value}>{label}</option>
                        )}
                    </select>
                </label>

                <label>
                    Cari aset

                    <input
                        type="search"
                        maxLength={100}
                        placeholder="Nama, kode, atau serial number"
                        value={searchInput}
                        onChange={event => {
                            setSearchInput(event.target.value);
                        }}
                    />
                </label>

            </div>

            {lookup.loading && (
                <p className="loading-state" role="status">
                    Memuat perusahaan...
                </p>
            )}

            {lookup.error && (
                <p className="form-error" role="alert">
                    {lookup.error}
                </p>
            )}

            {!lookup.loading &&
                !lookup.error &&
                !companies.length && (
                    <section className="panel ga-message">
                        <h2>Belum ada akses PT Maintenance</h2>
                        <p>Hubungi administrator untuk pengaturan akses.</p>
                    </section>
                )}

            {companies.length > 0 && !validCompany && (
                <p className="form-error" role="alert">
                    PT yang dipilih sudah tidak tersedia. Pilih PT lain.
                </p>
            )}

            {result.error && (
                <p className="form-error" role="alert">
                    {result.error}
                </p>
            )}

            {validCompany && (
                <section className="panel module-panel">
                    <div className="panel-header">
                        <div>
                            <h2>Daftar Aset</h2>
                            <p>
                                {result.loading
                                    ? "Memuat data..."
                                    : typeof total === "number"
                                        ? `${total.toLocaleString("id-ID")} aset`
                                        : "Daftar aset Maintenance"}
                            </p>
                        </div>
                    </div>

                    {result.loading && (
                        <p className="loading-state" role="status">
                            Memuat aset...
                        </p>
                    )}

                    {!result.loading && !result.error && (
                        <div className="table-scroll">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Kode Aset</th>
                                        <th>Nama Aset</th>
                                        <th>Jenis Aset</th>
                                        <th>PT Pemilik</th>
                                        <th>PT Lokasi</th>
                                        <th>Status</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    {rows.map(asset => (
                                        <tr key={asset.id}>
                                            <td>{asset.asset_code}</td>
                                            <td>
                                                <strong>{asset.asset_name}</strong>
                                                <small className="ma-serial">
                                                    {asset.serial_number ?? "—"}
                                                </small>
                                            </td>
                                            <td>{typeLabel(asset.asset_type)}</td>
                                            <td>{asset.company?.name ?? "—"}</td>
                                            <td>
                                                {asset.location_company?.name ?? "—"}
                                            </td>
                                            <td>
                                                <span
                                                    className={
                                                        "ma-status " +
                                                        (asset.is_active
                                                            ? "ma-active"
                                                            : "ma-inactive")
                                                    }
                                                >
                                                    {asset.is_active ? "Aktif" : "Nonaktif"}
                                                </span>
                                            </td>
                                            <td>
                                                <Button
                                                    variant="secondary"
                                                    onClick={() => setSelected(asset.id)}
                                                >
                                                    Rincian
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}

                                    {!rows.length && (
                                        <tr>
                                            <td colSpan={7} className="ma-empty">
                                                Tidak ada aset yang ditemukan.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <div className="ma-pagination">
                        <label>
                            Tampilkan{" "}
                            <select
                                value={perPage}
                                onChange={event => {
                                    resetPage();
                                    setPerPage(Number(event.target.value));
                                }}
                            >
                                {[15, 25, 50, 100].map(size => (
                                    <option key={size} value={size}>
                                        {size}
                                    </option>
                                ))}
                            </select>
                        </label>

                        <div className="ma-page-actions">
                            <Button
                                variant="secondary"
                                disabled={page <= 1 || result.loading}
                                onClick={() => setPage(value => value - 1)}
                            >
                                Sebelumnya
                            </Button>

                            <span>
                                {page} / {lastPage}
                            </span>

                            <Button
                                variant="secondary"
                                disabled={
                                    page >= lastPage ||
                                    result.loading ||
                                    !!result.error
                                }
                                onClick={() => setPage(value => value + 1)}
                            >
                                Berikutnya
                            </Button>
                        </div>
                    </div>
                </section>
            )}

            {selected !== null && validCompany && (
                <AssetDetail
                    key={selected}
                    id={selected}
                    onClose={() => setSelected(null)}
                    onSaved={reload}
                />
            )}

            {registering === "grn" && canRegister && validCompany && (
                <AssetRegistration companies={companies} initialCompany={companyId}
                    onClose={() => setRegistering(null)}
                    onSaved={() => finishRegistration("Aset dari GRN berhasil diregistrasi.")} />
            )}
            {registering === "opening" && access.register && validCompany && (
                <OpeningAssetRegistration companies={companies} initialCompany={companyId}
                    onClose={() => setRegistering(null)} onSaved={finishRegistration} />
            )}
            {registering === "import" && access.importWorkbook && validCompany && (
                <OpeningAssetImport onClose={() => setRegistering(null)} onSaved={finishRegistration} />
            )}
        </div>
    );
}

function AssetDetail({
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

    const canEdit = [
        "maintenance.assets.manage",
        "maintenance.assets.manage-all-companies",
    ].every(permission => user.permissions.includes(permission));

    const [creatingProfile, setCreatingProfile] = useState(false);

    const canCreateProfile = [
        "maintenance.vehicles.view",
        "maintenance.vehicles.view-all-companies",
        "maintenance.vehicles.manage",
        "maintenance.vehicles.manage-all-companies",
    ].every(permission => user.permissions.includes(permission));

    const result = useApiData<Asset>(
        `maintenance/assets/${id}`
    );

    const asset = !result.loading && !result.error
        ? result.data
        : null;

    if (asset && creatingProfile && canCreateProfile) {
        return (
            <VehicleProfileForm
                asset={asset}
                onClose={() => setCreatingProfile(false)}
                onSaved={() => {
                    onSaved();
                    onClose();
                }}
            />
        );
    }

    if (asset && editing && canEdit) {
        return (
            <AssetMetadataEditor
                asset={asset}
                onClose={() => setEditing(false)}
                onSaved={onSaved}
            />
        );
    }

    return (
        <Modal className="maintenance-modal" title="Rincian Aset" onClose={onClose}>
            <div className="po-form-body">
                {result.loading && (
                    <p className="loading-state">Memuat rincian...</p>
                )}

                {result.error && (
                    <p className="form-error" role="alert">
                        {result.error}
                    </p>
                )}

                {asset && (
                    <dl className="ma-detail">
                        {[
                            ["Kode Aset", asset.asset_code],
                            ["Nama Aset", asset.asset_name],
                            ["Jenis", typeLabel(asset.asset_type)],
                            ["Serial Number", asset.serial_number],
                            ["PT Pemilik", asset.company?.name],
                            ["PT Lokasi", asset.location_company?.name],
                            ["Deskripsi Lokasi", asset.location],
                            ["Status Inventaris", asset.inventory_status],
                            ["Status Aset", asset.is_active ? "Aktif" : "Nonaktif"],
                            ["SKU", asset.item?.sku],
                            ["Barang", asset.item?.name],
                            ["Sumber Registrasi", asset.registration_source],
                            ["Didaftarkan Oleh", asset.registrar?.name],
                            ["Tanggal Registrasi", dateLabel(asset.registered_at)],
                            ["Catatan", asset.notes],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt>{label}</dt>
                                <dd>{value ?? "—"}</dd>
                            </div>
                        ))}
                        {asset && canEdit && (
                            <div className="modal-actions">
                                <Button onClick={() => setEditing(true)}>
                                    <Icon name="edit" size={16} />
                                    Edit Metadata
                                </Button>
                            </div>
                        )}
                        {asset?.is_active &&
                            canCreateProfile &&
                            ["vehicle", "heavy_equipment"].includes(asset.asset_type) && (
                                <div className="modal-actions">
                                    <Button
                                        variant="secondary"
                                        onClick={() => setCreatingProfile(true)}
                                    >
                                        Buat Profil Kendaraan
                                    </Button>
                                </div>
                            )}
                    </dl>
                )}
            </div>
        </Modal>
    );
}