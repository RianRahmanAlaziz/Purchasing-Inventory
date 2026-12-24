import test from "node:test";
import assert from "node:assert/strict";
import {
    supportedMeters,
    validMeterValue,
    meterTimestamp,
} from "../meter-data.ts";

test("meter mengikuti mode kendaraan", () => {
    assert.deepEqual(supportedMeters("odometer_km"), ["odometer_km"]);
    assert.deepEqual(supportedMeters("hourmeter_hours"), ["hourmeter_hours"]);
    assert.deepEqual(supportedMeters("both"), [
        "odometer_km",
        "hourmeter_hours",
    ]);
    assert.deepEqual(supportedMeters("invalid"), []);
});

test("nilai meter mempertahankan presisi desimal", () => {
    for (const value of [
        "0",
        "100",
        "100.125",
        "999999999999999.999",
    ]) {
        assert.equal(validMeterValue(value), true);
    }

    for (const value of [
        "-1",
        "1.1234",
        "01",
        "1e5",
        "1000000000000000",
        "",
    ]) {
        assert.equal(validMeterValue(value), false);
    }
});

test("waktu pengukuran menggunakan WIB", () => {
    assert.equal(
        meterTimestamp("2026-12-24T08:00"),
        "2026-12-24T08:00:00+07:00"
    );

    assert.equal(
        meterTimestamp("2026-12-24T08:00:30"),
        "2026-12-24T08:00:30+07:00"
    );

    assert.throws(() => meterTimestamp(""));
});