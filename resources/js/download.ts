import { ApiError, type Envelope } from './api';

export async function downloadCsv(path: string, filename: 'madn-invoices.csv' | 'madn-payments.csv'): Promise<void> {
    const response = await fetch('/api/v1' + path, {
        method: 'GET', cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'text/csv, application/json' }, signal: AbortSignal.timeout(10000),
    });
    if (!response.ok) {
        let payload: Envelope<never> = {};
        try { payload = (await response.json() as Envelope<never> | null) ?? {}; } catch { /* Use the status fallback for non-JSON errors. */ }
        if (response.status === 419) throw new ApiError(response.status, 'Sesi kedaluwarsa. Muat ulang halaman.');
        const fields = Object.values(payload.error?.fields ?? {}).flat();
        throw new ApiError(response.status, fields[0] ?? payload.error?.message ?? 'Ekspor belum dapat diunduh.');
    }
    if (!response.headers.get('Content-Type')?.toLowerCase().startsWith('text/csv')) {
        throw new Error('Respons ekspor bukan CSV yang diharapkan.');
    }
    const url = URL.createObjectURL(await response.blob());
    const anchor = document.createElement('a');
    anchor.href = url; anchor.download = filename; anchor.hidden = true;
    document.body.append(anchor);
    try { anchor.click(); }
    finally {
        anchor.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
}
