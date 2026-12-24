"use client";

import { useRef, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useSession } from "@/features/auth/Session";
import { useApiData } from "@/features/modules/hooks/useApiData";
import { api, ApiError } from "@/lib/api";
import {
    meterLabels,
    supportedMeters,
    validMeterValue,
    meterTimestamp,
    type MeterType,
} from "./meter-data";

import "./maintenance.css";

type MeterEvent = {
    id: number;
    action: string;
    changed_by: number;
    before_value: string | null;
    after_value: string;
    reason: string | null;
    created_at: string;
};

type Reading = {
    id: number;
    meter_type: MeterType;
    reading_value: string;
    measured_at: string;
    notes: string | null;
    source: string;
    recorded_by: number;
    events?: MeterEvent[];
};

type Props = {
    profileId: number;
    assetName: string;
    meterMode: string;
    isActive: boolean;
    onClose: () => void;
};

function formatTime(value: string) {
    return new Date(value).toLocaleString("id-ID", {
        timeZone: "Asia/Jakarta",
    });
}

export function VehicleMeters(props: Props) {
    const user = useSession();

    const canView = [
        "maintenance.vehicles.view",
        "maintenance.vehicles.view-all-companies",
        "maintenance.meters.view",
    ].every(permission => user.permissions.includes(permission));

    if (!canView) {
        return (
            <Modal className="maintenance-modal" title="Akses ditolak" onClose={props.onClose}>
                <p className="form-error">
                    Anda tidak memiliki akses pembacaan meter.
                </p>
            </Modal>
        );
    }

    return <MeterHistory {...props} />;
}

function MeterHistory({
    profileId,
    assetName,
    meterMode,
    isActive,
    onClose,
}: Props) {
    const user = useSession();

    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [filter, setFilter] = useState("");
    const [recording, setRecording] = useState(false);
    const [selected, setSelected] = useState<number | null>(null);

    const base = `maintenance/vehicle-profiles/${profileId}/meter-readings`;
    const types = supportedMeters(meterMode);

    const canManage = isActive && [
        "maintenance.vehicles.manage",
        "maintenance.vehicles.manage-all-companies",
    ].every(permission => user.permissions.includes(permission));

    const canRecord = canManage &&
        user.permissions.includes("maintenance.meters.record");

    const canCorrect = canManage &&
        user.permissions.includes("maintenance.meters.correct");

    const params = new URLSearchParams({
        page: String(page),
        per_page: "15",
    });

    if (filter) params.set("meter_type", filter);

    const latest = useApiData<Record<MeterType, Reading | null>>(
        `${base}/latest`,
        revision
    );

    const history = useApiData<Reading[]>(
        `${base}?${params}`,
        revision
    );

    const rows = !history.loading && !history.error
        ? history.data ?? []
        : [];

    const lastPage = history.lastPage ?? 1;

    function reload() {
        setRecording(false);
        setSelected(null);
        setPage(1);
        setRevision(value => value + 1);
    }

    if (recording && canRecord) {
        return (
            <MeterForm
                base={base}
                types={types}
                onClose={() => setRecording(false)}
                onSaved={reload}
            />
        );
    }

    if (selected !== null) {
        return (
            <MeterDetail
                key={selected}
                base={base}
                id={selected}
                canCorrect={canCorrect}
                onClose={() => setSelected(null)}
                onSaved={reload}
            />
        );
    }

    return (
        <Modal className="maintenance-modal maintenance-modal-wide"
            title="KM & Hourmeter"
            description={assetName}
            onClose={onClose}
        >
            <div className="po-form-body ga-dashboard maintenance-assets">
                <dl className="ma-detail">
                    {types.map(type => (
                        <div key={type}>
                            <dt>{meterLabels[type]} terakhir</dt>
                            <dd>
                                {latest.loading
                                    ? "Memuat..."
                                    : latest.error
                                        ? "Gagal dimuat"
                                        : latest.data?.[type]?.reading_value ?? "Belum ada data"}
                            </dd>
                        </div>
                    ))}
                </dl>

                {latest.error && (
                    <p className="form-error">{latest.error}</p>
                )}

                <div className="modal-actions">
                    <Button variant="secondary" onClick={reload}>
                        Muat Ulang
                    </Button>

                    {canRecord && types.length > 0 && (
                        <Button onClick={() => setRecording(true)}>
                            Catat Meter
                        </Button>
                    )}
                </div>

                <label className="ma-field">
                    Jenis Meter
                    <select
                        value={filter}
                        onChange={event => {
                            setFilter(event.target.value);
                            setPage(1);
                        }}
                    >
                        <option value="">Semua Meter</option>

                        {types.map(type => (
                            <option key={type} value={type}>
                                {meterLabels[type]}
                            </option>
                        ))}
                    </select>
                </label>

                {history.loading && (
                    <p className="loading-state">Memuat riwayat...</p>
                )}

                {history.error && (
                    <p className="form-error" role="alert">
                        {history.error}
                    </p>
                )}

                {!history.loading && !history.error && (
                    <div className="table-scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Waktu (WIB)</th>
                                    <th>Meter</th>
                                    <th>Nilai</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                                {rows.map(row => (
                                    <tr key={row.id}>
                                        <td>{formatTime(row.measured_at)}</td>
                                        <td>{meterLabels[row.meter_type]}</td>
                                        <td>{row.reading_value}</td>
                                        <td>
                                            <Button
                                                variant="secondary"
                                                onClick={() => setSelected(row.id)}
                                            >
                                                Rincian
                                            </Button>
                                        </td>
                                    </tr>
                                ))}

                                {!rows.length && (
                                    <tr>
                                        <td colSpan={4} className="ma-empty">
                                            Belum ada pembacaan meter.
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
                        disabled={page <= 1 || history.loading}
                        onClick={() => setPage(value => value - 1)}
                    >
                        Sebelumnya
                    </Button>

                    <span>{page} / {lastPage}</span>

                    <Button
                        variant="secondary"
                        disabled={
                            page >= lastPage ||
                            history.loading ||
                            !!history.error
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

function MeterDetail({
    base,
    id,
    canCorrect,
    onClose,
    onSaved,
}: {
    base: string;
    id: number;
    canCorrect: boolean;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [correcting, setCorrecting] = useState(false);

    const result = useApiData<Reading>(`${base}/${id}`);

    const reading = !result.loading && !result.error
        ? result.data
        : null;

    if (correcting && reading && canCorrect) {
        return (
            <MeterForm
                base={base}
                types={[reading.meter_type]}
                reading={reading}
                onClose={onClose}
                onSaved={onSaved}
            />
        );
    }

    return (
        <Modal className="maintenance-modal" title="Rincian Pembacaan Meter" onClose={onClose}>
            <div className="po-form-body">
                {result.loading && <p>Memuat rincian...</p>}

                {result.error && (
                    <p className="form-error">{result.error}</p>
                )}

                {reading && (
                    <>
                        <dl className="ma-detail">
                            <div>
                                <dt>Jenis Meter</dt>
                                <dd>{meterLabels[reading.meter_type]}</dd>
                            </div>
                            <div>
                                <dt>Nilai</dt>
                                <dd>{reading.reading_value}</dd>
                            </div>
                            <div>
                                <dt>Waktu (WIB)</dt>
                                <dd>{formatTime(reading.measured_at)}</dd>
                            </div>
                            <div>
                                <dt>Catatan</dt>
                                <dd>{reading.notes ?? "—"}</dd>
                            </div>
                        </dl>

                        <h3>Histori Audit</h3>

                        {(reading.events ?? []).map(event => (
                            <section className="panel" key={event.id}>
                                <p>
                                    <strong>
                                        {event.action === "recorded"
                                            ? "Pencatatan"
                                            : event.action === "corrected"
                                                ? "Koreksi"
                                                : event.action}
                                    </strong>
                                </p>

                                <p>
                                    {event.before_value ?? "—"}
                                    {" → "}
                                    {event.after_value}
                                </p>

                                <p>{event.reason ?? "—"}</p>

                                <small>
                                    {formatTime(event.created_at)}
                                    {" · User #"}{event.changed_by}
                                </small>
                            </section>
                        ))}

                        {canCorrect && (
                            <div className="modal-actions">
                                <Button onClick={() => setCorrecting(true)}>
                                    Koreksi Meter
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </Modal>
    );
}

function MeterForm({
    base,
    types,
    reading,
    onClose,
    onSaved,
}: {
    base: string;
    types: MeterType[];
    reading?: Reading;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [type, setType] = useState<MeterType>(
        reading?.meter_type ?? types[0]
    );

    const [value, setValue] = useState(reading?.reading_value ?? "");
    const [measuredAt, setMeasuredAt] = useState("");
    const [notes, setNotes] = useState("");
    const [reason, setReason] = useState("");
    const [saving, setSaving] = useState(false);
    const [conflict, setConflict] = useState(false);
    const [error, setError] = useState("");

    const pending = useRef(false);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (pending.current || conflict) return;

        if (!validMeterValue(value.trim())) {
            setError("Masukkan nilai nonnegatif dengan maksimal 3 desimal.");
            return;
        }

        if (reading && reason.trim().length < 10) {
            setError("Alasan koreksi minimal 10 karakter.");
            return;
        }

        pending.current = true;
        setSaving(true);
        setError("");

        try {
            const body = reading
                ? {
                    reading_value: value.trim(),
                    expected_reading_value: reading.reading_value,
                    reason: reason.trim(),
                }
                : {
                    meter_type: type,
                    reading_value: value.trim(),
                    measured_at: meterTimestamp(measuredAt),
                    notes: notes.trim() || null,
                };

            await api(
                reading ? `${base}/${reading.id}/corrections` : base,
                {
                    method: "POST",
                    body,
                }
            );

            onSaved();
        } catch (cause) {
            if (cause instanceof ApiError && cause.status === 409) {
                setConflict(true);
            }

            setError(
                cause instanceof Error
                    ? cause.message
                    : "Pembacaan gagal disimpan."
            );
        } finally {
            pending.current = false;
            setSaving(false);
        }
    }

    return (
        <Modal className="maintenance-modal"
            title={reading ? "Koreksi Meter" : "Catat Pembacaan Meter"}
            onClose={() => {
                if (!pending.current) onClose();
            }}
        >
            <form className="ma-form" onSubmit={submit}>
                <div className="po-form-body">
                    <label className="ma-field">
                        Jenis Meter
                        <select
                            value={type}
                            disabled={!!reading || saving}
                            onChange={event =>
                                setType(event.target.value as MeterType)
                            }
                        >
                            {types.map(item => (
                                <option key={item} value={item}>
                                    {meterLabels[item]}
                                </option>
                            ))}
                        </select>
                    </label>

                    {reading && (
                        <p>
                            Nilai sebelumnya: {reading.reading_value}
                        </p>
                    )}

                    <label className="ma-field">
                        Nilai Pembacaan
                        <input
                            inputMode="decimal"
                            required
                            maxLength={19}
                            value={value}
                            disabled={saving}
                            placeholder="Contoh: 25450.125"
                            onChange={event => setValue(event.target.value)}
                        />
                    </label>

                    {!reading && (
                        <>
                            <label className="ma-field">
                                Waktu Pengukuran (WIB)
                                <input
                                    type="datetime-local"
                                    step={1}
                                    required
                                    value={measuredAt}
                                    disabled={saving}
                                    onChange={event =>
                                        setMeasuredAt(event.target.value)
                                    }
                                />
                            </label>

                            <label className="ma-field">
                                Catatan
                                <textarea
                                    maxLength={5000}
                                    value={notes}
                                    disabled={saving}
                                    onChange={event => setNotes(event.target.value)}
                                />
                            </label>
                        </>
                    )}

                    {reading && (
                        <label className="ma-field">
                            Alasan Koreksi
                            <textarea
                                required
                                minLength={10}
                                maxLength={1000}
                                value={reason}
                                disabled={saving}
                                onChange={event => setReason(event.target.value)}
                            />
                        </label>
                    )}

                    {error && (
                        <p className="form-error" role="alert">{error}</p>
                    )}

                    {conflict && (
                        <p role="alert">
                            Tutup formulir dan muat ulang riwayat sebelum
                            mencoba kembali.
                        </p>
                    )}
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

                    <Button type="submit" disabled={saving || conflict}>
                        {saving ? "Menyimpan..." : "Simpan"}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}