<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';

type Discount = {
    id: string; kind: 'nominal' | 'percent_bps'; value: number; starts_on: string;
    cycle_limit: number | null; cycles_used: number; reason: string;
    closed_at: string | null; close_reason: string | null;
};
const props = defineProps<{ organization: { id: number; permissions: string[] }; subscriptionId: string; disabled: boolean }>();
const path = '/organizations/' + props.organization.id + '/subscriptions/' + props.subscriptionId + '/discounts';
const rows = ref<Page<Discount> | null>(null);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const kind = ref<Discount['kind']>('nominal');
const value = ref(0);
const starts = ref('');
const duration = ref<'once' | 'limited' | 'permanent'>('once');
const cycles = ref(2);
const reason = ref('');
const attempt = ref<{ key: string; signature: string } | null>(null);
const closing = ref<Discount | null>(null);
const closeReason = ref('');
const busy = computed(() => props.disabled || loading.value);
const manage = computed(() => props.organization.permissions.includes('billing.discounts'));
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan diskon gagal.'; }
function label(row: Discount) { return row.kind === 'nominal' ? rupiah(row.value) : String(row.value / 100) + '%'; }
async function load(page = 1) {
    loading.value = true; error.value = '';
    try { rows.value = await request<Page<Discount>>(path + '?page=' + page); }
    catch (e) { fail(e); }
    finally { loading.value = false; }
}
async function grant() {
    if (busy.value || !manage.value) return;
    const body = {
        kind: kind.value, value: kind.value === 'percent_bps' ? Math.round(value.value * 100) : value.value,
        starts_on: starts.value, cycle_limit: duration.value === 'permanent' ? null : duration.value === 'once' ? 1 : cycles.value,
        reason: reason.value.trim(),
    };
    const signature = JSON.stringify(body);
    if (attempt.value?.signature !== signature) attempt.value = { key: crypto.randomUUID(), signature };
    loading.value = true; error.value = ''; notice.value = '';
    try {
        await request(path, 'POST', { ...body, request_id: attempt.value.key });
        attempt.value = null; value.value = 0; reason.value = '';
        notice.value = 'Diskon tercatat untuk periode berikutnya yang memenuhi syarat.';
        await load();
    } catch (e) { fail(e); }
    finally { loading.value = false; }
}
async function close() {
    if (!closing.value || busy.value || !manage.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        await request(path + '/' + closing.value.id + '/close', 'POST', { reason: closeReason.value.trim() });
        closing.value = null; notice.value = 'Diskon dihentikan untuk tagihan yang belum diterbitkan.';
        await load();
    } catch (e) { fail(e); }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Diskon layanan</h3><button type="button" class="secondary-button" :disabled="busy" @click="load()">Muat ulang</button></div>
        <p>Satu diskon aktif per layanan. Berlaku pada periode yang mulai pada atau sesudah tanggal pilihan dan belum ditagih. Invoice lama tidak berubah.</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <form v-if="manage" class="identity-form admin-editor" @submit.prevent="grant">
            <div class="catalog-pair">
                <label>Jenis diskon<select v-model="kind" :disabled="busy" @change="value=0"><option value="nominal">Nominal (Rp)</option><option value="percent_bps">Persentase</option></select></label>
                <label>Nilai {{kind==='nominal'?'(Rp)':'(%)'}}<input v-model.number="value" type="number" :min="kind==='nominal'?1:0.01" :max="kind==='nominal'?1000000000000:100" :step="kind==='nominal'?1:0.01" required :disabled="busy"></label>
            </div>
            <label>Mulai periode tanggal<input v-model="starts" type="date" required :disabled="busy"></label>
            <div class="catalog-pair">
                <label>Durasi<select v-model="duration" :disabled="busy"><option value="once">Satu kali</option><option value="limited">Beberapa periode</option><option value="permanent">Permanen sampai dihentikan</option></select></label>
                <label v-if="duration==='limited'">Jumlah periode<input v-model.number="cycles" type="number" min="2" max="120" step="1" required :disabled="busy"></label>
            </div>
            <label>Alasan / promo<textarea v-model="reason" required maxlength="500" :disabled="busy"></textarea></label>
            <button type="submit" :disabled="busy">Simpan diskon</button>
        </form>
        <p v-if="loading" aria-live="polite">Memuat diskon…</p>
        <ul v-if="rows" class="admin-records">
            <li v-for="row in rows.data" :key="row.id">
                <div><strong>{{label(row)}} · {{row.closed_at?'Berakhir':'Aktif'}}</strong><p>Mulai {{row.starts_on}} · {{row.cycles_used}} / {{row.cycle_limit ?? 'tanpa batas'}} periode</p><p>{{row.reason}}</p><p v-if="row.close_reason">{{row.close_reason}}</p></div>
                <button v-if="manage && !row.closed_at" type="button" class="secondary-button" :disabled="busy" @click="closing=row;closeReason=''">Hentikan</button>
            </li>
            <li v-if="!rows.data.length">Belum ada diskon.</li>
        </ul>
        <div v-if="rows && rows.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button></div>
        <form v-if="closing" class="identity-form admin-editor" @submit.prevent="close">
            <h4>Hentikan diskon {{label(closing)}}</h4>
            <label>Alasan<textarea v-model="closeReason" maxlength="500" required :disabled="busy"></textarea></label>
            <div class="security-actions"><button type="submit" :disabled="busy">Konfirmasi penghentian</button><button type="button" class="secondary-button" :disabled="busy" @click="closing=null">Batal</button></div>
        </form>
    </section>
</template>
