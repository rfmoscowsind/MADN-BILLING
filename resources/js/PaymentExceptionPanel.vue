<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';
type Receipt = { id: string; customer_id: string; reference: string; method: string; amount_idr: number; unallocated_idr: number; exception_reason: string; refund_id: string | null; refund_reference: string | null; returned_on: string | null };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const base = '/organizations/' + props.organization.id;
const rows = ref<Page<Receipt> | null>(null);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const recording = ref(false);
const selected = ref<Receipt | null>(null);
const customer = ref('');
const method = ref<'cash' | 'transfer'>('transfer');
const reference = ref('');
const amount = ref(0);
const reason = ref('');
const date = ref('');
const confirmed = ref(false);
const key = ref('');
const busy = computed(() => props.disabled || loading.value);
const canRecord = computed(() => props.organization.permissions.includes('payments.verify'));
const canRefund = computed(() => props.organization.permissions.includes('payments.refund'));
async function load(page = 1) {
    loading.value = true; error.value = ''; rows.value = null;
    try { rows.value = await request<Page<Receipt>>(base + '/payments/exceptions?page=' + page); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Penerimaan belum tersedia.'; }
    finally { loading.value = false; }
}
function clear() { reference.value = ''; amount.value = 0; reason.value = ''; date.value = ''; confirmed.value = false; key.value = ''; selected.value = null; recording.value = false; }
function start() { clear(); recording.value = true; }
function choose(row: Receipt) { clear(); selected.value = row; amount.value = row.unallocated_idr; }
async function save() {
    if (busy.value || !confirmed.value) return;
    if (!selected.value && !recording.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    const refund = selected.value !== null;
    try {
        if (selected.value) {
            await request(base + '/payments/' + selected.value.id + '/refund', 'POST', { amount_idr: amount.value, reference: reference.value.trim(), reason: reason.value.trim(), returned_on: date.value, confirmed: true });
        } else {
            if (!key.value) key.value = crypto.randomUUID();
            await request(base + '/payments/exceptions', 'POST', { request_id: key.value, customer_id: customer.value.trim(), method: method.value, reference: reference.value.trim(), amount_idr: amount.value, reason: reason.value.trim(), confirmed: true });
        }
        clear(); notice.value = refund ? 'Pengembalian aktual tercatat.' : 'Penerimaan belum teralokasi tercatat.';
        await load();
        emit('changed');
    } catch (e) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Selisih & refund manual</h3><div class="record-actions"><button v-if="canRecord" type="button" :disabled="busy" @click="start">Catat penerimaan terpisah</button><button class="secondary-button" type="button" :disabled="busy" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div></div>
        <p>Uang lebih atau pembayaran ganda bukan saldo pelanggan. Pengembalian dilakukan di luar aplikasi, lalu dicatat di sini. Invoice yang sudah lunas tidak dibuka ulang.</p>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p><p v-if="notice" class="form-notice" role="status">{{ notice }}</p>
        <form v-if="recording || selected" class="identity-form admin-editor" @submit.prevent="save">
            <h4>{{ selected ? 'Catat refund yang sudah dikembalikan' : 'Penerimaan belum teralokasi' }}</h4>
            <template v-if="!selected"><label>ID pelanggan<input v-model="customer" required maxlength="36" :disabled="busy"></label><label>Metode<select v-model="method" :disabled="busy"><option value="transfer">Transfer</option><option value="cash">Tunai</option></select></label></template>
            <p v-else>Referensi penerimaan: {{ selected.reference }} · {{ rupiah(selected.unallocated_idr) }}</p>
            <label>Jumlah (Rp)<input v-model.number="amount" type="number" min="1" step="1" required :disabled="busy || !!selected"></label>
            <label>Referensi {{ selected ? 'bukti pengembalian' : 'bukti penerimaan' }}<input v-model="reference" required maxlength="120" :disabled="busy"></label>
            <label v-if="selected">Tanggal pengembalian<input v-model="date" type="date" required :disabled="busy"></label>
            <label>Alasan<textarea v-model="reason" required maxlength="500" rows="2" :disabled="busy"></textarea></label>
            <label class="check-row"><input v-model="confirmed" type="checkbox" required :disabled="busy"> {{ selected ? 'Saya sudah mengembalikan uang dan memeriksa bukti.' : 'Saya sudah memeriksa penerimaan uang aktual.' }}</label>
            <div class="security-actions"><button type="submit" :disabled="busy || !confirmed">Simpan catatan</button><button type="button" class="secondary-button" :disabled="busy" @click="clear">Batal</button></div>
        </form>
        <p v-if="loading" aria-live="polite">Memuat…</p>
        <ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{ rupiah(row.unallocated_idr) }} · {{ row.refund_id ? 'Sudah dikembalikan' : 'Belum dikembalikan' }}</strong><p>{{ row.method }} · {{ row.reference }} · {{ row.exception_reason }}</p><p class="account-id">Pelanggan: {{ row.customer_id }}</p><p v-if="row.refund_id">{{ row.returned_on }} · {{ row.refund_reference }}</p></div><button v-if="canRefund && !row.refund_id" class="secondary-button" type="button" :disabled="busy" @click="choose(row)">Catat refund</button></li><li v-if="!rows.data.length">Tidak ada penerimaan bermasalah.</li></ul>
        <div v-if="rows && rows.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
    </section>
</template>
