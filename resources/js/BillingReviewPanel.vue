<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';

type Review = { id: string; invoice_id: string; subscription_id: string; reason: string; created_at: string };
type Correction = {
    resolved: false; invoice_id: string; original_idr: number; credited_idr: number;
    current_net_idr: number; corrected_idr: number; delta_idr: number;
    kind: 'credit' | 'refund' | 'no_change';
    calculation: { period_start: string; period_end_exclusive: string; period_days: number; chargeable_days: number }
        | { plan_change_id: string; applied_on: string | null; termination_cutoff_on: string | null; total_idr: number; components: { period_start: string; period_end: string; amount_idr: number }[] };
};
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const path = '/organizations/' + props.organization.id + '/billing/reviews';
const rows = ref<Page<Review> | null>(null);
const selected = ref<Review | null>(null);
const detail = ref<Correction | null>(null);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const reference = ref('');
const returnedOn = ref('');
const note = ref('');
const confirmed = ref(false);
const busy = computed(() => props.disabled || loading.value);
const manage = computed(() => props.organization.permissions.includes('billing.adjust')
    && (detail.value?.kind !== 'refund' || props.organization.permissions.includes('payments.refund')));
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Gagal memproses koreksi.'; }
function clear() { selected.value = null; detail.value = null; reference.value = ''; returnedOn.value = ''; note.value = ''; confirmed.value = false; }
async function load(page = 1) {
    loading.value = true; error.value = '';
    try { rows.value = await request<Page<Review>>(path + '?page=' + page); }
    catch (e) { fail(e); }
    finally { loading.value = false; }
}
async function preview(row: Review) {
    clear(); selected.value = row; loading.value = true; error.value = ''; notice.value = '';
    try {
        const response = await request<Correction | {resolved: true}>(path + '/' + row.id);
        if (response?.resolved === false) detail.value = response;
        else { clear(); notice.value = 'Koreksi sudah diproses.'; await load(); emit('changed'); }
    } catch (e) { fail(e); }
    finally { loading.value = false; }
}
async function resolve() {
    if (!selected.value || !detail.value || busy.value || !manage.value || !confirmed.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    const refund = detail.value.kind === 'refund';
    try {
        await request(path + '/' + selected.value.id + '/resolve', 'POST', {
            expected_delta_idr: detail.value.delta_idr, note: note.value.trim(), confirmed: true,
            reference: refund ? reference.value.trim() : null, returned_on: refund ? returnedOn.value : null,
        });
        clear(); notice.value = refund ? 'Refund aktual tercatat. Pembayaran dan invoice awal tetap tersimpan.' : 'Hasil koreksi tercatat.';
        await load(); emit('changed');
    } catch (e) { fail(e); }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Koreksi periode tagihan</h3><button class="secondary-button" type="button" :disabled="busy" @click="clear();load()">Muat ulang</button></div>
        <p>Koreksi dihitung ulang dari histori periode dan hari tidak ditagih setelah pemulihan terverifikasi. Refund dilakukan di luar aplikasi, lalu dicatat.</p>
        <p v-if="error" class="form-error" role="alert">{{error}}</p>
        <p v-if="notice" class="form-notice" role="status">{{notice}}</p>
        <p v-if="loading" aria-live="polite">Memuat koreksi…</p>
        <ul v-if="rows" class="admin-records">
            <li v-for="row in rows.data" :key="row.id"><div><strong>{{row.reason.startsWith('plan_change')?'Penyesuaian perubahan paket':row.reason==='postpaid_compensation'?'Kompensasi invoice postpaid':row.reason==='rolling_resume_review'?'Perubahan periode rolling':row.reason==='postpaid_period_interrupted'?'Periode postpaid terputus':'Periode prepaid terputus'}}</strong><p class="account-id">Invoice {{row.invoice_id}}</p><p>{{row.created_at}}</p></div><button type="button" class="secondary-button" :disabled="busy" @click="preview(row)">Periksa</button></li>
            <li v-if="!rows.data.length">Tidak ada koreksi tertunda.</li>
        </ul>
        <div v-if="rows&&rows.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||rows.current_page<=1" @click="clear();load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||rows.current_page>=rows.last_page" @click="clear();load(rows.current_page+1)">Berikutnya</button></div>
        <div v-if="detail" class="admin-editor">
            <div class="admin-heading"><h4>{{detail.kind==='refund'?'Refund koreksi':detail.kind==='credit'?'Pengurangan tagihan':'Tidak ada selisih'}}</h4><button class="secondary-button" type="button" :disabled="busy" @click="clear">Tutup</button></div>
            <template v-if="'plan_change_id' in detail.calculation">
                <p>Penyesuaian perubahan paket berdasarkan penerapan dan penghentian yang sudah terverifikasi.</p>
                <p v-if="detail.calculation.applied_on">Paket diterapkan {{ detail.calculation.applied_on }}.</p>
                <p v-if="detail.calculation.termination_cutoff_on">Batas penghentian {{ detail.calculation.termination_cutoff_on }}.</p>
                <ul v-if="detail.calculation.components.length"><li v-for="part in detail.calculation.components" :key="part.period_start">{{ part.period_start }} — {{ part.period_end }} · {{ rupiah(part.amount_idr) }}</li></ul>
                <p v-else>Tidak ada periode perubahan paket yang dapat ditagih pada koreksi ini.</p>
            </template>
            <p v-else>{{detail.calculation.period_start}} sampai {{detail.calculation.period_end_exclusive}} (eksklusif) · {{detail.calculation.chargeable_days}} dari {{detail.calculation.period_days}} hari ditagih</p>
            <dl class="finance-totals"><div><dt>Invoice awal</dt><dd>{{rupiah(detail.original_idr)}}</dd></div><div><dt>Nilai saat ini</dt><dd>{{rupiah(detail.current_net_idr)}}</dd></div><div><dt>Hasil koreksi</dt><dd>{{rupiah(detail.corrected_idr)}}</dd></div><div><dt>Selisih</dt><dd>{{rupiah(detail.delta_idr)}}</dd></div></dl>
            <form v-if="manage" class="identity-form" @submit.prevent="resolve">
                <template v-if="detail.kind==='refund'"><label>Referensi pengembalian aktual<input v-model="reference" maxlength="120" required :disabled="busy"></label><label>Tanggal uang dikembalikan<input v-model="returnedOn" type="date" required :disabled="busy"></label></template>
                <label>Catatan verifikasi<textarea v-model="note" maxlength="500" required :disabled="busy"></textarea></label>
                <label class="check-row"><input v-model="confirmed" type="checkbox" required :disabled="busy">{{detail.kind==='refund'?'Saya sudah mengembalikan uang sesuai selisih dan memeriksa bukti.':'Saya sudah memeriksa perhitungan dan menyetujui koreksi.'}}</label>
                <button type="submit" :disabled="busy||!confirmed">{{detail.kind==='refund'?'Catat refund aktual':'Simpan koreksi'}}</button>
            </form>
            <p v-else>Anda tidak mempunyai izin untuk menyelesaikan koreksi ini.</p>
        </div>
    </section>
</template>
