<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ApiError, request } from './api';

type Organization = { id: number; permissions: string[] };
type Product = { id: string; code: string; name: string; mode: 'accumulated' | 'continuous'; rate_kbps: number; quota_mb: number | null; validity_minutes: number; price_idr: number; available: boolean; nas_id: string | null };
type Voucher = { id: string; code: string; state: string; batch_id: string | null; expires_at: string | null; product_name: string };
type Redemption = { id: string; voucher_id: string | null; client_ref: string; nas_id: string | null; trial: boolean; state: string; started_at: string; consumed_seconds: number; consumed_bytes: number };
type Policy = { duration_minutes: number; quota_mb: number; rate_kbps: number; cooldown_hours: number; pool_rate_kbps: number; enabled: boolean };
type Page<T> = { data: T[]; total: number };
type Tab = 'products' | 'vouchers' | 'redemptions' | 'trial';
const props = defineProps<{ organization: Organization; disabled: boolean }>();
const canRead = computed(() => props.organization.permissions.includes('hotspot.read') || props.organization.permissions.includes('hotspot.manage'));
const canManage = computed(() => props.organization.permissions.includes('hotspot.manage'));
const tab = ref<Tab>('products');
const loading = ref(false); const saving = ref(false); const error = ref(''); const forbidden = ref(false); const notice = ref('');
const products = ref<Product[]>([]); const vouchers = ref<Voucher[]>([]); const redemptions = ref<Redemption[]>([]);
const policy = reactive<Policy>({ duration_minutes: 10, quota_mb: 500, rate_kbps: 10000, cooldown_hours: 24, pool_rate_kbps: 50000, enabled: false });
const productForm = reactive({ code: '', name: '', mode: 'accumulated' as 'accumulated' | 'continuous', rate_kbps: 10000, quota_mb: 500, validity_minutes: 1440, price_idr: 0, available: true });
const noQuota = ref(false);
const batchForm = reactive({ product_id: '', quantity: 10 });
const batchCodes = ref<string[]>([]);
const reconcileForm = reactive<Record<string, { delta_seconds: number; delta_bytes: number }>>({});
const busy = computed(() => props.disabled || loading.value || saving.value);
const base = computed(() => `/organizations/${props.organization.id}/hotspot`);
const tabs: { id: Tab; label: string }[] = [{ id: 'products', label: 'Produk' }, { id: 'vouchers', label: 'Voucher' }, { id: 'redemptions', label: 'Redemption' }, { id: 'trial', label: 'Free trial' }];
function message(e: unknown): string { return e instanceof Error ? e.message : 'Permintaan gagal.'; }
function setError(e: unknown) { error.value = message(e); forbidden.value = e instanceof ApiError && e.status === 403; }
async function load() {
    if (!canRead.value) { forbidden.value = true; error.value = 'Akses hotspot tidak tersedia untuk akun ini.'; return; }
    loading.value = true; error.value = ''; forbidden.value = false;
    try {
        if (tab.value === 'products') {
            const result = await request<Page<Product>>(base.value + '/voucher-products');
            products.value = result?.data ?? [];
            if (products.value.length && !batchForm.product_id) batchForm.product_id = products.value[0].id;
        } else if (tab.value === 'vouchers') {
            vouchers.value = (await request<Page<Voucher>>(base.value + '/vouchers'))?.data ?? [];
        } else if (tab.value === 'redemptions') {
            redemptions.value = (await request<Page<Redemption>>(base.value + '/redemptions'))?.data ?? [];
            for (const row of redemptions.value) reconcileForm[row.id] ??= { delta_seconds: 60, delta_bytes: 0 };
        } else {
            const result = await request<Policy>(base.value + '/trial-policy');
            if (result) Object.assign(policy, result);
        }
    } catch (e) { setError(e); }
    finally { loading.value = false; }
}
function choose(next: Tab) { if (busy.value) return; tab.value = next; error.value = ''; notice.value = ''; batchCodes.value = []; void load(); }
async function mutate(action: () => Promise<unknown>, success: string) {
    if (busy.value || !canManage.value) return;
    saving.value = true; error.value = ''; forbidden.value = false; notice.value = '';
    try { await action(); notice.value = success; await load(); }
    catch (e) { setError(e); }
    finally { saving.value = false; }
}
async function createProduct() {
    await mutate(() => request<Product>(base.value + '/voucher-products', 'POST', { ...productForm, quota_mb: noQuota.value ? null : productForm.quota_mb, code: productForm.code.trim(), name: productForm.name.trim() }), 'Produk voucher dibuat.');
}
async function generateBatch() {
    await mutate(async () => {
        const data = await request<{ codes: string[] }>(base.value + '/vouchers/batches', 'POST', batchForm);
        batchCodes.value = data?.codes ?? [];
        tab.value = 'vouchers';
        vouchers.value = (await request<Page<Voucher>>(base.value + '/vouchers'))?.data ?? [];
    }, 'Batch voucher dibuat.');
}
async function revokeVoucher(voucher: Voucher) {
    if (!window.confirm(`Cabut voucher ${voucher.code}?`)) return;
    await mutate(() => request(base.value + `/vouchers/${voucher.id}/revoke`, 'POST', {}), 'Voucher dicabut.');
}
async function reconcile(row: Redemption) {
    const values = reconcileForm[row.id] ?? { delta_seconds: 0, delta_bytes: 0 };
    await mutate(() => request(base.value + `/redemptions/${row.id}/reconcile`, 'POST', values), 'Pemakaian diperbarui.');
}
async function revokeRedemption(row: Redemption) {
    if (!window.confirm('Cabut akses redemption ini?')) return;
    await mutate(() => request(base.value + `/redemptions/${row.id}/revoke`, 'POST', {}), 'Redemption dicabut.');
}
async function savePolicy() { await mutate(() => request(base.value + '/trial-policy', 'PUT', { ...policy }), 'Kebijakan trial disimpan.'); }
function time(value: string) { const date = new Date(value); return Number.isNaN(date.getTime()) ? value : date.toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) + ' WIB'; }
onMounted(() => { void load(); });
</script>

<template>
    <section class="admin-section" aria-labelledby="hotspot-heading" :aria-busy="loading">
        <header class="workspace-heading"><h1 id="hotspot-heading">Hotspot & voucher</h1><p>Kelola produk, batch voucher, pemakaian dan kebijakan trial. Pemberian akses hanya dicatat di aplikasi.</p></header>
        <nav class="admin-tabs" aria-label="Bagian hotspot">
            <button v-for="item in tabs" :key="item.id" class="secondary-button" type="button" :aria-pressed="tab === item.id" :disabled="busy" @click="choose(item.id)">{{ item.label }}</button>
        </nav>
        <p v-if="forbidden" role="alert" class="form-error">Akses ditolak. Minta izin hotspot.read atau hotspot.manage kepada administrator.</p>
        <p v-else-if="error" role="alert" class="form-error">{{ error }} <button type="button" class="secondary-button" :disabled="busy" @click="load">Coba lagi</button></p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" role="status">Memuat data hotspot…</p>
        <template v-if="canRead && !loading && !error">
            <template v-if="tab === 'products'">
                <form v-if="canManage" class="identity-form admin-editor" @submit.prevent="createProduct">
                    <h2>Produk voucher baru</h2>
                    <label>Kode<input v-model="productForm.code" maxlength="40" required :disabled="busy"></label>
                    <label>Nama<input v-model="productForm.name" maxlength="120" required :disabled="busy"></label>
                    <label>Mode<select v-model="productForm.mode" :disabled="busy"><option value="accumulated">Akumulasi waktu aktif</option><option value="continuous">Waktu berkelanjutan</option></select></label>
                    <label>Kecepatan (kbps)<input v-model.number="productForm.rate_kbps" type="number" min="1" required :disabled="busy"></label>
                    <label class="check-row"><input v-model="noQuota" type="checkbox" :disabled="busy"> Tanpa kuota</label>
                    <label>Kuota (MB)<input v-model.number="productForm.quota_mb" type="number" min="1" :disabled="busy || noQuota"></label>
                    <label>Masa berlaku (menit)<input v-model.number="productForm.validity_minutes" type="number" min="1" required :disabled="busy"></label>
                    <label>Harga (IDR)<input v-model.number="productForm.price_idr" type="number" min="0" required :disabled="busy"></label>
                    <label class="check-row"><input v-model="productForm.available" type="checkbox" :disabled="busy"> Tersedia</label>
                    <button type="submit" :disabled="busy">Buat produk</button>
                </form>
                <div v-if="products.length" class="table-scroll section-gap"><table class="compact-table"><thead><tr><th>Kode</th><th>Nama</th><th>Mode</th><th>Rate</th><th>Kuota MB</th><th>Validitas menit</th><th>Harga IDR</th><th>Status</th></tr></thead><tbody>
                    <tr v-for="item in products" :key="item.id"><td>{{ item.code }}</td><td>{{ item.name }}</td><td>{{ item.mode }}</td><td>{{ item.rate_kbps }}</td><td>{{ item.quota_mb ?? '—' }}</td><td>{{ item.validity_minutes }}</td><td>{{ item.price_idr }}</td><td>{{ item.available ? 'Tersedia' : 'Nonaktif' }}</td></tr>
                </tbody></table></div>
                <p v-else class="empty-state">Belum ada produk voucher.</p>
                <form v-if="canManage && products.length" class="identity-form admin-editor section-gap" @submit.prevent="generateBatch">
                    <h2>Buat batch voucher</h2>
                    <label>Produk<select v-model="batchForm.product_id" required :disabled="busy"><option v-for="item in products" :key="item.id" :value="item.id">{{ item.name }} ({{ item.code }})</option></select></label>
                    <label>Jumlah<input v-model.number="batchForm.quantity" type="number" min="1" max="500" required :disabled="busy"></label>
                    <button type="submit" :disabled="busy || !batchForm.product_id">Buat batch</button>
                </form>
            </template>
            <template v-else-if="tab === 'vouchers'">
                <div v-if="batchCodes.length" class="admin-editor"><h2>Kode batch terbaru</h2><p class="account-id">Simpan daftar ini secara aman; kode yang sudah dibuat hanya ditampilkan di respons batch ini.</p><ul><li v-for="code in batchCodes" :key="code"><code>{{ code }}</code></li></ul></div>
                <div v-if="vouchers.length" class="table-scroll section-gap"><table class="compact-table"><thead><tr><th>Kode</th><th>Produk</th><th>Status</th><th>Batch</th><th>Kedaluwarsa</th><th>Aksi</th></tr></thead><tbody>
                    <tr v-for="item in vouchers" :key="item.id"><td><code>{{ item.code }}</code></td><td>{{ item.product_name }}</td><td>{{ item.state }}</td><td>{{ item.batch_id ?? '—' }}</td><td>{{ item.expires_at ? time(item.expires_at) : 'Belum ditebus' }}</td><td><button v-if="canManage && item.state !== 'revoked' && item.state !== 'expired'" type="button" class="danger-button" :disabled="busy" @click="revokeVoucher(item)">Cabut</button></td></tr>
                </tbody></table></div><p v-else class="empty-state">Belum ada voucher.</p>
            </template>
            <template v-else-if="tab === 'redemptions'">
                <div v-if="redemptions.length" class="admin-records"><article v-for="row in redemptions" :key="row.id" class="admin-editor section-gap">
                    <h2>{{ row.trial ? 'Free trial' : 'Voucher' }} · {{ row.state }}</h2><p>Klien: <code>{{ row.client_ref }}</code> · Mulai {{ time(row.started_at) }}</p>
                    <p>Pemakaian: {{ row.consumed_seconds }} detik · {{ row.consumed_bytes }} byte</p>
                    <form v-if="canManage && row.state === 'active'" class="identity-form" @submit.prevent="reconcile(row)">
                        <label>Delta waktu aktif (detik)<input v-model.number="reconcileForm[row.id].delta_seconds" type="number" min="0" max="31536000" required :disabled="busy"></label>
                        <label>Delta data (byte)<input v-model.number="reconcileForm[row.id].delta_bytes" type="number" min="0" max="1000000000000000" required :disabled="busy"></label>
                        <div class="security-actions"><button type="submit" :disabled="busy">Rekonsiliasi</button><button type="button" class="danger-button" :disabled="busy" @click="revokeRedemption(row)">Cabut akses</button></div>
                    </form>
                </article></div><p v-else class="empty-state">Belum ada redemption.</p>
            </template>
            <form v-else class="identity-form admin-editor" @submit.prevent="savePolicy">
                <h2>Kebijakan free trial</h2>
                <label class="check-row"><input v-model="policy.enabled" type="checkbox" :disabled="busy || !canManage"> Aktifkan trial</label>
                <label>Durasi (menit)<input v-model.number="policy.duration_minutes" type="number" min="1" max="1440" required :disabled="busy || !canManage"></label>
                <label>Kuota per klien (MB)<input v-model.number="policy.quota_mb" type="number" min="1" required :disabled="busy || !canManage"></label>
                <label>Rate per klien (kbps)<input v-model.number="policy.rate_kbps" type="number" min="1" required :disabled="busy || !canManage"></label>
                <label>Cooldown (jam)<input v-model.number="policy.cooldown_hours" type="number" min="1" required :disabled="busy || !canManage"></label>
                <label>Pool rate agregat (kbps)<input v-model.number="policy.pool_rate_kbps" type="number" min="1" required :disabled="busy || !canManage"></label>
                <p>Default: 10 menit, 500 MB, 10 Mbps, cooldown 24 jam, pool bersama 50 Mbps.</p>
                <button v-if="canManage" type="submit" :disabled="busy">Simpan kebijakan</button>
                <p v-else class="empty-state">Anda hanya memiliki akses baca.</p>
            </form>
        </template>
        <p class="timestamp section-gap">Akses dan grant hanya dicatat di aplikasi ini. Tidak ada perubahan ke NAS, queue, RADIUS atau perangkat jaringan.</p>
    </section>
</template>
