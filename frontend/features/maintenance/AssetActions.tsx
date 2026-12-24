"use client";

import { useRef, useState } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { api } from "@/lib/api";
import { useApiData } from "@/features/modules/hooks/useApiData";
import type { MaintenanceCompany } from "./dashboard-data";

type Candidate = {
    office_asset_id: number;
    asset_code: string;
    goods_receipt_item_id: number;
    receipt_unit_ordinal: number;
    grn_number: string;
    po_number: string;
    company_id: number;
    location_company_id: number;
    sku: string;
    item_name: string;
    inventory_status: string;
};

type EditableAsset = {
    id: number;
    asset_code: string;
    asset_name: string;
    office_asset_id: number | null;
    serial_number: string | null;
    location: string | null;
    notes: string | null;
};

const assetTypes = [
    ["vehicle", "Kendaraan"],
    ["heavy_equipment", "Alat Berat"],
    ["office_equipment", "Peralatan Kantor"],
    ["building", "Gedung"],
    ["facility", "Fasilitas"],
];

export function AssetRegistration({
    companies,
    initialCompany,
    onClose,
    onSaved,
}: {
    companies: MaintenanceCompany[];
    initialCompany: string;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [companyId, setCompanyId] = useState(initialCompany);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [selected, setSelected] = useState<Candidate | null>(null);

    const params = new URLSearchParams({
        page: String(page),
        per_page: "15",
    });

    if (companyId !== "all") {
        params.set("company_id", companyId);
    }

    const result = useApiData<Candidate[]>(
        `maintenance/asset-candidates?${params.toString()}`,
        revision
    );

    const candidates =
        !result.loading && !result.error
            ? result.data ?? []
            : [];

    function companyName(id: number) {
        return companies.find(company => company.id === id)?.name
            ?? `PT #${id}`;
    }

    if (selected) {
        return (
            <RegistrationForm
                candidate={selected}
                owner={companyName(selected.company_id)}
                onClose={() => {
                    setSelected(null);
                    setRevision(value => value + 1);
                }}
                onSaved={onSaved}
            />
        );
    }

    return (
        <Modal className="maintenance-modal maintenance-modal-wide"
            title="Registrasi Aset dari GRN"
            description="Pilih unit aset Inventory yang telah diterima dan belum terdaftar di Maintenance."
            onClose={onClose}
        >
            <div className="po-form-body">
                <label className="ma-field">
                    PT pemilik
                    <select
                        value={companyId}
                        onChange={event => {
                            setCompanyId(event.target.value);
                            setPage(1);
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

                {result.loading && (
                    <p className="loading-state">
                        Memuat kandidat aset...
                    </p>
                )}

                {result.error && (
                    <p className="form-error" role="alert">
                        {result.error}
                    </p>
                )}

                {!result.loading && !result.error && (
                    <div className="table-scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Kandidat Aset</th>
                                    <th>GRN</th>
                                    <th>PT Pemilik</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {candidates.map(candidate => (
                                    <tr key={candidate.office_asset_id}>
                                        <td>
                                            <strong>{candidate.item_name}</strong>
                                            <small className="ma-serial">
                                                {candidate.asset_code}
                                            </small>
                                        </td>
                                        <td>{candidate.grn_number}</td>
                                        <td>{companyName(candidate.company_id)}</td>
                                        <td>
                                            <Button
                                                variant="secondary"
                                                onClick={() => setSelected(candidate)}
                                            >
                                                Pilih
                                            </Button>
                                        </td>
                                    </tr>
                                ))}

                                {!candidates.length && (
                                    <tr>
                                        <td colSpan={4}>
                                            Belum ada kandidat aset yang tersedia.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="ma-pagination">
                    <Button
                        variant="secondary"
                        disabled={page <= 1 || result.loading}
                        onClick={() => setPage(value => value - 1)}
                    >
                        Sebelumnya
                    </Button>

                    <span>{page} / {result.lastPage ?? 1}</span>

                    <Button
                        variant="secondary"
                        disabled={
                            result.loading ||
                            !!result.error ||
                            page >= (result.lastPage ?? 1)
                        }
                        onClick={() => setPage(value => value + 1)}
                    >
                        Berikutnya
                    </Button>
                </div>
            </div>
        </Modal>
    );
}

function RegistrationForm({
    candidate,
    owner,
    onClose,
    onSaved,
}: {
    candidate: Candidate;
    owner: string;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [name, setName] = useState(candidate.item_name);
    const [type, setType] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");

    const saving = useRef(false);

    const submission = useRef<{
        signature: string;
        key: string;
    } | null>(null);

    async function save() {
        if (saving.current || name.trim().length < 2 || !type) {
            return;
        }

        saving.current = true;
        setBusy(true);
        setError("");

        const payload = {
            goods_receipt_item_id: candidate.goods_receipt_item_id,
            units: [
                {
                    office_asset_id: candidate.office_asset_id,
                    asset_name: name.trim(),
                    asset_type: type,
                },
            ],
        };

        try {
            const signature = JSON.stringify(payload);

            if (submission.current?.signature !== signature) {
                submission.current = {
                    signature,
                    key: crypto.randomUUID(),
                };
            }

            await api("maintenance/asset-registrations/from-grn", {
                method: "POST",
                body: {
                    ...payload,
                    idempotency_key: submission.current.key,
                },
            });

            onSaved();
        } catch (cause) {
            setError(
                cause instanceof Error
                    ? cause.message
                    : "Registrasi aset gagal."
            );
        } finally {
            saving.current = false;
            setBusy(false);
        }
    }

    return (
        <Modal className="maintenance-modal"
            title="Registrasi Aset"
            onClose={() => {
                if (!saving.current) onClose();
            }}
        >
            <form
                className="po-form-body ma-form"
                onSubmit={event => {
                    event.preventDefault();
                    void save();
                }}
            >
                <dl className="ma-detail">
                    <div>
                        <dt>Kode Aset Inventory</dt>
                        <dd>{candidate.asset_code}</dd>
                    </div>
                    <div>
                        <dt>PT Pemilik</dt>
                        <dd>{owner}</dd>
                    </div>
                    <div>
                        <dt>Nomor PO</dt>
                        <dd>{candidate.po_number}</dd>
                    </div>
                    <div>
                        <dt>Nomor GRN</dt>
                        <dd>{candidate.grn_number}</dd>
                    </div>
                </dl>

                <label className="ma-field">
                    Nama aset
                    <input
                        required
                        minLength={2}
                        maxLength={200}
                        disabled={busy}
                        value={name}
                        onChange={event => setName(event.target.value)}
                    />
                </label>

                <label className="ma-field">
                    Jenis aset
                    <select
                        required
                        disabled={busy}
                        value={type}
                        onChange={event => setType(event.target.value)}
                    >
                        <option value="">Pilih jenis aset</option>

                        {assetTypes.map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>

                <p className="form-hint">
                    Kode aset, kepemilikan PT, dan nomor seri mengikuti
                    identitas Inventory yang sudah terdaftar.
                </p>

                {error && (
                    <p className="form-error" role="alert">{error}</p>
                )}

                <div className="modal-actions">
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Kembali
                    </Button>

                    <Button
                        type="submit"
                        disabled={busy || !type || name.trim().length < 2}
                    >
                        {busy ? "Menyimpan..." : "Registrasikan Aset"}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}

export function AssetMetadataEditor({
    asset,
    onClose,
    onSaved,
}: {
    asset: EditableAsset;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [name, setName] = useState(asset.asset_name);
    const [serial, setSerial] = useState(asset.serial_number ?? "");
    const [location, setLocation] = useState(asset.location ?? "");
    const [notes, setNotes] = useState(asset.notes ?? "");
    const [reason, setReason] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");

    const saving = useRef(false);

    const linked = asset.office_asset_id !== null;

    const changes: Record<string, string | null> = {};

    if (name.trim() !== asset.asset_name) {
        changes.asset_name = name.trim();
    }

    if (!linked && (serial.trim() || null) !== asset.serial_number) {
        changes.serial_number = serial.trim() || null;
    }

    if ((location.trim() || null) !== asset.location) {
        changes.location = location.trim() || null;
    }

    if ((notes.trim() || null) !== asset.notes) {
        changes.notes = notes.trim() || null;
    }

    const canSave =
        Object.keys(changes).length > 0 &&
        name.trim().length > 0 &&
        reason.trim().length >= 10;

    async function save() {
        if (saving.current || !canSave) return;

        saving.current = true;
        setBusy(true);
        setError("");

        try {
            await api(`maintenance/assets/${asset.id}`, {
                method: "PATCH",
                body: {
                    ...changes,
                    reason: reason.trim(),
                },
            });

            onSaved();
        } catch (cause) {
            setError(
                cause instanceof Error
                    ? cause.message
                    : "Perubahan aset gagal disimpan."
            );
        } finally {
            saving.current = false;
            setBusy(false);
        }
    }

    return (
        <Modal className="maintenance-modal"
            title={`Edit Aset — ${asset.asset_code}`}
            onClose={() => {
                if (!saving.current) onClose();
            }}
        >
            <form
                className="po-form-body ma-form"
                onSubmit={event => {
                    event.preventDefault();
                    void save();
                }}
            >
                <label className="ma-field">
                    Nama aset
                    <input
                        required
                        maxLength={200}
                        disabled={busy}
                        value={name}
                        onChange={event => setName(event.target.value)}
                    />
                </label>

                <label className="ma-field">
                    Serial number
                    <input
                        maxLength={120}
                        disabled={busy || linked}
                        value={serial}
                        onChange={event => setSerial(event.target.value)}
                    />
                    {linked && (
                        <small className="form-hint">
                            Mengikuti identitas aset Inventory.
                        </small>
                    )}
                </label>

                <label className="ma-field">
                    Deskripsi lokasi
                    <input
                        maxLength={200}
                        disabled={busy}
                        value={location}
                        onChange={event => setLocation(event.target.value)}
                    />
                </label>

                <label className="ma-field">
                    Catatan
                    <textarea
                        rows={3}
                        maxLength={5000}
                        disabled={busy}
                        value={notes}
                        onChange={event => setNotes(event.target.value)}
                    />
                </label>

                <label className="ma-field">
                    Alasan perubahan
                    <textarea
                        required
                        minLength={10}
                        maxLength={1000}
                        rows={3}
                        disabled={busy}
                        placeholder="Jelaskan alasan perubahan metadata..."
                        value={reason}
                        onChange={event => setReason(event.target.value)}
                    />
                </label>

                {error && (
                    <p className="form-error" role="alert">{error}</p>
                )}

                <div className="modal-actions">
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Batal
                    </Button>

                    <Button
                        type="submit"
                        disabled={!canSave || busy}
                    >
                        {busy ? "Menyimpan..." : "Simpan Perubahan"}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}