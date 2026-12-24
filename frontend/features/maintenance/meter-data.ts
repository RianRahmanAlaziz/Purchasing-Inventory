export const meterLabels = {
    odometer_km: "Odometer (KM)",
    hourmeter_hours: "Hourmeter (Jam)",
} as const;

export type MeterType = keyof typeof meterLabels;

export function supportedMeters(mode: string): MeterType[] {
    if (mode === "both") {
        return ["odometer_km", "hourmeter_hours"];
    }

    if (mode === "odometer_km" || mode === "hourmeter_hours") {
        return [mode];
    }

    return [];
}

export function validMeterValue(value: string): boolean {
    return /^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/.test(value);
}

export function meterTimestamp(value: string): string {
    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(value)) {
        throw new Error("Waktu pengukuran tidak valid.");
    }

    return `${value.length === 16 ? `${value}:00` : value}+07:00`;
}