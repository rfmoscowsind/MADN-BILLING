import { readonly, ref } from 'vue';

export type Envelope<T, M = Record<string, unknown>> = {
    data?: T | null;
    meta?: M & { csrf_token?: string };
    error?: { message: string; fields?: Record<string, string[]> };
};

export class ApiError extends Error {
    constructor(public readonly status: number, message: string) {
        super(message);
        this.name = 'ApiError';
    }
}

let csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
const activeWrites = ref(0);
export const pendingWrites = readonly(activeWrites);

export async function api<T, M = Record<string, unknown>>(path: string, method = 'GET', data?: object): Promise<Envelope<T, M>> {
    const writes = !['GET', 'HEAD', 'OPTIONS'].includes(method.toUpperCase());
    if (writes) activeWrites.value++;
    try {
        const response = await fetch('/api/v1' + path, {
            method, cache: 'no-store', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: data ? JSON.stringify(data) : undefined,
            signal: AbortSignal.timeout(10000),
        });
        const payload = await response.json() as Envelope<T, M>;
        if (payload.meta?.csrf_token) csrf = payload.meta.csrf_token;
        if (response.status === 401 && path === '/me') return { data: null };
        if (!response.ok) {
            if (response.status === 419) throw new ApiError(response.status, 'Sesi kedaluwarsa. Muat ulang halaman.');
            const fields = Object.values(payload.error?.fields ?? {}).flat();
            throw new ApiError(response.status, fields[0] ?? payload.error?.message ?? 'Permintaan gagal.');
        }
        return payload;
    } finally {
        if (writes) activeWrites.value--;
    }
}

export async function request<T>(path: string, method = 'GET', data?: object): Promise<T | null> {
    return (await api<T>(path, method, data)).data ?? null;
}
