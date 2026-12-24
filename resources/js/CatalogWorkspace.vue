<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, timingLabel, type Terms, type Product, type Revision, type Page } from './catalog';

const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const base = '/organizations/' + props.organization.id + '/products';
const manage = computed(() => props.organization.permissions.includes('catalog.manage'));
const rows = ref<Product[]>([]);
const history = ref<Page<Revision> | null>(null);
const historyProduct = ref<Product | null>(null);
const page = ref(1);
const last = ref(1);
const q = ref('');
const query = ref('');
const loading = ref(false);
const error = ref('');
const notice = ref('');
const editor = ref(false);
const editing = ref<Product | null>(null);
const code = ref('');
const blank = (): Terms => ({ name: '', billing_mode: 'prepaid', access_type: 'pppoe', monthly_price_idr: 0, download_kbps: 10000, upload_kbps: 10000, installation_fee_idr: 0, installation_timing: 'free', available: true, resume_mode: null, postpaid_issuance: null, upgrade_mode: 'pay_first' });
const terms = ref<Terms>(blank());
const busy = computed(() => props.disabled || loading.value);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load(next = 1) {
    loading.value = true; error.value = ''; rows.value = [];
    try {
        const result = await request<Page<Product>>(base + '?' + new URLSearchParams({ page: String(next), q: query.value }));
        if (!result) throw new Error('Katalog tidak tersedia.');
        rows.value = result.data; page.value = result.current_page; last.value = result.last_page;
    } catch (e) { fail(e); } finally { loading.value = false; }
}
function open(product?: Product) {
    history.value = null; historyProduct.value = null; error.value = ''; notice.value = '';
    editing.value = product ?? null; code.value = product?.code ?? '';
    terms.value = product ? { ...product } : blank(); editor.value = true;
}
async function save() {
    if (busy.value || !manage.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    const old = editing.value;
    try {
        await request(base + (old ? '/' + old.id + '/revisions' : ''), 'POST',
            { ...terms.value, ...(old ? { expected_revision: old.revision } : { code: code.value.trim() }) });
        editor.value = false; notice.value = old ? 'Revisi baru diterbitkan; layanan lama tetap menggunakan revisinya.' : 'Paket dibuat.';
        await load(page.value);
    } catch (e) { fail(e); } finally { loading.value = false; }
}
async function showHistory(product: Product, next = 1) {
    editor.value = false; historyProduct.value = product; history.value = null; error.value = ''; loading.value = true;
    try { history.value = await request<Page<Revision>>(base + '/' + product.id + '/revisions?page=' + next); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <div>
        <div class="admin-heading"><h3>Katalog paket internet</h3><button v-if="manage" :disabled="busy" type="button" @click="open()">Tambah paket</button></div>
        <form class="customer-filter" @submit.prevent="query = q.trim(); load()">
            <label>Pencarian<input v-model="q" maxlength="120" :disabled="busy" placeholder="Kode atau nama paket"></label>
            <button type="submit" class="secondary-button" :disabled="busy">Cari</button>
        </form>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <form v-if="editor && manage" class="identity-form admin-editor" @submit.prevent="save">
            <h4>{{ editing ? 'Terbitkan revisi baru' : 'Paket baru' }}</h4>
            <label>Kode paket<input v-model="code" :disabled="busy || !!editing" required maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_-]*"></label>
            <label>Nama<input v-model="terms.name" required maxlength="160" :disabled="busy"></label>
            <label>Penagihan<select v-model="terms.billing_mode" :disabled="busy"><option value="prepaid">Prabayar</option><option value="postpaid">Pascabayar</option></select></label>
            <label>Jenis akses<select v-model="terms.access_type" :disabled="busy"><option value="pppoe">PPPoE</option><option value="ipoe">IPoE</option><option value="static">IP statis</option></select></label>
            <label>Harga bulanan (Rp)<input v-model.number="terms.monthly_price_idr" type="number" min="0" max="1000000000000" step="1" required :disabled="busy"></label>
            <div class="catalog-pair">
                <label>Download (kbps)<input v-model.number="terms.download_kbps" type="number" min="1" max="10000000" step="1" required :disabled="busy"></label>
                <label>Upload (kbps)<input v-model.number="terms.upload_kbps" type="number" min="1" max="10000000" step="1" required :disabled="busy"></label>
            </div>
            <label>Biaya pemasangan (Rp)<input v-model.number="terms.installation_fee_idr" type="number" min="0" max="1000000000000" step="1" required :disabled="busy"></label>
            <label>Waktu bayar pemasangan<select v-model="terms.installation_timing" :disabled="busy"><option value="free">Gratis</option><option value="before_install">Sebelum pemasangan</option><option value="after_install">Sesudah pemasangan</option></select></label>
            <label>Kebijakan reaktivasi paket<select v-model="terms.resume_mode" :disabled="busy"><option :value="null">Ikuti organisasi</option><option value="fixed_prorata">Tanggal tetap, prorata</option><option value="fixed_free">Tanggal tetap, sisa periode gratis</option><option value="rolling">Siklus baru saat reaktivasi</option></select></label>
            <label>Kebijakan pascabayar paket<select v-model="terms.postpaid_issuance" :disabled="busy"><option :value="null">Ikuti organisasi</option><option value="earned">Estimasi H-7, invoice akhir periode</option><option value="lead">Invoice awal dapat dibayar H-7</option></select></label>
            <label>Default upgrade dari paket ini<select v-model="terms.upgrade_mode" :disabled="busy"><option value="pay_first">Bayar selisih prorata dahulu</option><option value="next_bill">Terapkan, selisih jatuh tempo berikutnya</option><option value="next_period">Periode berikutnya</option></select></label>
            <p>Kebijakan pelanggan didahulukan untuk reaktivasi. Ketentuan yang telah dipin pada layanan aktif tetap tercatat.</p>
            <label class="check-row"><input v-model="terms.available" type="checkbox" :disabled="busy"> Tersedia untuk layanan baru</label>
            <p>Revisi lama tidak diubah. Pengaturan jaringan dan invoice belum dijalankan.</p>
            <div class="security-actions"><button type="submit" :disabled="busy">Simpan revisi</button><button type="button" class="secondary-button" :disabled="busy" @click="editor = false">Batal</button></div>
        </form>
        <p v-if="loading" aria-live="polite">Memuat katalog…</p>
        <ul v-else class="admin-records">
            <li v-for="product in rows" :key="product.id">
                <div><strong>{{ product.name }}</strong><p>{{ product.code }} · revisi {{ product.revision }} · {{ product.available ? 'Tersedia' : 'Tidak ditawarkan' }}</p><p>{{ rupiah(product.monthly_price_idr) }}/bulan · {{ product.download_kbps }}/{{ product.upload_kbps }} kbps · {{ product.billing_mode }} · {{ product.access_type }}</p><p>Pemasangan: {{ rupiah(product.installation_fee_idr) }} ({{ timingLabel(product.installation_timing) }})</p></div>
                <div class="record-actions"><button type="button" class="secondary-button" :disabled="busy" @click="showHistory(product)">Riwayat</button><button v-if="manage" type="button" class="secondary-button" :disabled="busy" @click="open(product)">Revisi</button></div>
            </li><li v-if="!rows.length && !error">Belum ada paket yang cocok.</li>
        </ul>
        <div class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || page <= 1" @click="load(page - 1)">Sebelumnya</button><span>{{ page }} / {{ last }}</span><button type="button" class="secondary-button" :disabled="busy || page >= last" @click="load(page + 1)">Berikutnya</button><button type="button" class="secondary-button" :disabled="busy" @click="load(page)">Muat ulang</button></div>
        <section v-if="historyProduct" class="admin-section"><div class="admin-heading"><h3>Riwayat {{ historyProduct.code }}</h3><button class="secondary-button" type="button" :disabled="busy" @click="historyProduct = null; history = null">Tutup</button></div>
            <ul v-if="history" class="admin-records"><li v-for="row in history.data" :key="row.revision"><div><strong>Revisi {{ row.revision }} · {{ row.name }}</strong><p>{{ rupiah(row.monthly_price_idr) }} · {{ row.billing_mode }} · {{ row.access_type }} · {{ row.download_kbps }}/{{ row.upload_kbps }} kbps</p><p>Pemasangan {{ rupiah(row.installation_fee_idr) }} · {{ timingLabel(row.installation_timing) }}</p></div></li></ul>
            <div v-if="history" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || history.current_page <= 1" @click="showHistory(historyProduct, history.current_page - 1)">Sebelumnya</button><span>{{ history.current_page }} / {{ history.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || history.current_page >= history.last_page" @click="showHistory(historyProduct, history.current_page + 1)">Berikutnya</button></div>
        </section>
    </div>
</template>
