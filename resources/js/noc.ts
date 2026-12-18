export type NocPage<T> = { data: T[]; current_page: number; last_page: number; total: number };
export type NocNas = { id: string; name: string };
export type NocBinding = {
    id: string; subscription_id: string; product_name: string;
    ownership_start: string; verified_at: string;
};
export type NocHealth = {
    state: string; reason: string; freshness: string; observation_status: string;
    observed_at: string | null; received_at: string | null; reported_rows: number | null;
};
export type NocBucket = {
    bucket_utc: string; samples: number; valid_intervals: number; repeated: number;
    first: number; gap: number; reset: number; unknown: number; boundary_excluded: number;
    download_bytes: string | null; upload_bytes: string | null;
};
export type NocWindow = { from: string; until: string };
export type NocTraffic = NocWindow & {
    buckets: NocBucket[]; interval_seconds: number; ownership_start: string;
};
export type NocHistoryItem = {
    record_key: string; last_reported_stop: string; quality: string; evidence_versions: number;
    started_at: string | null; stopped_at: string | null; duration_seconds: number | null;
    download_bytes: string | null; upload_bytes: string | null; terminate_cause: string | null;
};
export type NocHistory = NocWindow & {
    items: NocHistoryItem[]; next: string | null; ownership_start: string;
};

export function byteValue(value: string | null): bigint | null {
    return value !== null && /^[0-9]{1,80}$/.test(value) ? BigInt(value) : null;
}

export function exactBytes(value: string | null): string {
    const parsed = byteValue(value);
    return parsed === null ? 'Belum terukur' : parsed.toLocaleString('id-ID') + ' byte';
}

export function compactBytes(value: string | null): string {
    const parsed = byteValue(value);
    if (parsed === null) return '—';
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
    let divisor = 1n;
    let unit = 0;
    while (unit < units.length - 1 && parsed >= divisor * 1024n) { divisor *= 1024n; unit++; }
    if (!unit) return parsed.toLocaleString('id-ID') + ' B';
    const hundredths = parsed * 100n / divisor;
    return (hundredths / 100n).toLocaleString('id-ID') + ',' + (hundredths % 100n).toString().padStart(2, '0') + ' ' + units[unit];
}

export function displayTime(value: string | null, timeOnly = false): string {
    if (value === null) return 'Belum ada';
    const date = new Date(value);
    if (!Number.isFinite(date.getTime())) return 'Waktu tidak tersedia';
    const options: Intl.DateTimeFormatOptions = {
        timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    };
    if (!timeOnly) { options.day = '2-digit'; options.month = 'short'; options.second = '2-digit'; }
    return new Intl.DateTimeFormat('id-ID', options).format(date) + ' WIB';
}

export function relativeWindow(hours: number): NocWindow {
    const until = new Date();
    return { from: new Date(until.getTime() - hours * 3600000).toISOString(), until: until.toISOString() };
}

export function bucketQuality(row: NocBucket): string {
    const notes: string[] = [];
    if (row.valid_intervals) notes.push(row.valid_intervals + ' valid');
    if (row.gap) notes.push(row.gap + ' jeda');
    if (row.reset) notes.push(row.reset + ' reset');
    if (row.unknown) notes.push(row.unknown + ' belum pasti');
    if (row.first) notes.push(row.first + ' sampel awal');
    if (row.repeated) notes.push(row.repeated + ' berulang');
    if (row.boundary_excluded) notes.push(row.boundary_excluded + ' di luar batas');
    return notes.join(' · ') || 'Belum ada interval valid';
}
