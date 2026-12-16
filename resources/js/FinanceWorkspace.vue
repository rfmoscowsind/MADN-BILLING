<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';
type Invoice = { id: string; customer_id: string; customer_name: string; subscription_id: string; amount_idr: number; due_on: string; paid_at: string | null };
type Payment = { id: string; amount_idr: number; reference: string; method: string; verified_at: string };
type Summary = { as_of_wib: string; invoiced_idr: number; received_idr: number; outstanding_idr: number; overdue_idr: number; due_today_idr: number; open_count: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const base = '/organizations/' + props.organization.id;
const canVerify = computed(() => ['payments.read','payments.verify'].every(p => props.organization.permissions.includes(p)));
const canReadPayments = computed(() => props.organization.permissions.includes('payments.read'));
const summary = ref<Summary | null>(null);
const invoices = ref<Page<Invoice> | null>(null);
const receipts = ref<Page<Payment> | null>(null);
const selected = ref<Invoice[]>([]);
const amount = computed(() => selected.value.reduce((n, row) => n + row.amount_idr, 0));
const loading = ref(false);
const error = ref('');
const notice = ref('');
const method = ref<'cash' | 'transfer'>('cash');
const reference = ref('');
const received = ref(0);
const confirmed = ref(false);
const requestId = ref('');
const busy = computed(() => props.disabled || loading.value);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load(page = 1) {
    loading.value = true; error.value = ''; invoices.value = null;
    try {
        invoices.value = await request<Page<Invoice>>(base + '/invoices?page=' + page);
        if (canReadPayments.value) {
            summary.value = await request<Summary>(base + '/finance/summary');
            receipts.value = await request<Page<Payment>>(base + '/payments');
        }
    } catch (e) { fail(e); } finally { loading.value = false; }
}
function choose(row: Invoice) {
    if (selected.value.some(x => x.id === row.id)) selected.value = selected.value.filter(x => x.id !== row.id);
    else if (selected.value.length < 50 && (!selected.value.length || selected.value[0]?.customer_id === row.customer_id)) selected.value.push(row);
    confirmed.value = false; requestId.value = '';
}
async function verify() {
    if (busy.value || !confirmed.value || received.value !== amount.value || !selected.value.length) return;
    if (!requestId.value) requestId.value = crypto.randomUUID();
    loading.value = true; error.value = ''; notice.value = '';
    try {
        await request(base + '/payments/verify', 'POST', { request_id: requestId.value, invoice_ids: selected.value.map(x => x.id), amount_idr: received.value, method: method.value, reference: reference.value, confirmed: true });
        selected.value = []; received.value = 0; reference.value = ''; confirmed.value = false; requestId.value = '';
        notice.value = 'Penerimaan terverifikasi dicatat. Akses jaringan belum diaktifkan.';
        await load();
    } catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <div>
        <div class="admin-heading"><h3>Tagihan & penerimaan pemasangan</h3><button type="button" class="secondary-button" :disabled="busy" @click="load(invoices?.current_page ?? 1)">Muat ulang</button></div>
        <p>Hanya invoice pemasangan yang telah disetujui. Belum ada tagihan rutin atau gateway online.</p>
        <dl v-if="summary" class="finance-totals"><div><dt>Total ditagih</dt><dd>{{ rupiah(summary.invoiced_idr) }}</dd></div><div><dt>Diterima</dt><dd>{{ rupiah(summary.received_idr) }}</dd></div><div><dt>Belum lunas ({{ summary.open_count }})</dt><dd>{{ rupiah(summary.outstanding_idr) }}</dd></div><div><dt>Lewat jatuh tempo</dt><dd>{{ rupiah(summary.overdue_idr) }}</dd></div><div><dt>Jatuh tempo hari ini</dt><dd>{{ rupiah(summary.due_today_idr) }}</dd></div></dl>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" aria-live="polite">Memuat transaksi…</p>
        <ul v-if="invoices" class="admin-records"><li v-for="row in invoices.data" :key="row.id"><div><strong>{{ row.customer_name }} · {{ rupiah(row.amount_idr) }}</strong><p>{{ row.paid_at ? 'Lunas' : 'Belum lunas' }} · Jatuh tempo {{ row.due_on }}</p><p class="account-id">{{ row.id }}</p></div><button v-if="canVerify && !row.paid_at" class="secondary-button" type="button" :aria-pressed="selected.some(x => x.id === row.id)" :disabled="busy || (!!selected.length && selected[0]?.customer_id !== row.customer_id)" @click="choose(row)">{{ selected.some(x => x.id === row.id) ? 'Lepas' : 'Pilih' }}</button></li><li v-if="!invoices.data.length">Belum ada invoice.</li></ul>
        <div v-if="invoices" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || invoices.current_page <= 1" @click="load(invoices.current_page - 1)">Sebelumnya</button><span>{{ invoices.current_page }} / {{ invoices.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || invoices.current_page >= invoices.last_page" @click="load(invoices.current_page + 1)">Berikutnya</button></div>
        <form v-if="canVerify && selected.length" class="identity-form admin-editor" @submit.prevent="verify">
            <h4>Verifikasi penerimaan manual</h4><p>{{ selected.length }} invoice utuh · {{ rupiah(amount) }} · {{ selected[0]?.customer_name }}</p>
            <ul><li v-for="item in selected" :key="item.id">{{ item.id.slice(0,8) }} · {{ rupiah(item.amount_idr) }} <button class="secondary-button" type="button" :disabled="busy" @click="choose(item)">Lepas</button></li></ul>
            <label>Metode<select v-model="method" :disabled="busy"><option value="cash">Tunai</option><option value="transfer">Transfer</option></select></label>
            <label>Referensi bukti<input v-model="reference" required maxlength="120" :disabled="busy" placeholder="Nomor kuitansi atau transaksi"></label>
            <label>Jumlah diterima (Rp)<input v-model.number="received" type="number" required min="1" step="1" :disabled="busy"></label>
            <label class="check-row"><input v-model="confirmed" type="checkbox" required :disabled="busy"> Saya sudah memeriksa penerimaan aktual dan bukti pembayaran.</label>
            <p>Jumlah harus sama persis. Pembayaran kurang/lebih tidak dialokasikan otomatis.</p>
            <button type="submit" :disabled="busy || !confirmed || received !== amount">Verifikasi pembayaran</button>
        </form>
        <section v-if="receipts" class="admin-section"><h3>Penerimaan terbaru</h3><ul class="admin-records"><li v-for="row in receipts.data" :key="row.id"><div><strong>{{ rupiah(row.amount_idr) }} · {{ row.method }}</strong><p>{{ row.reference }} · {{ row.verified_at }}</p></div></li><li v-if="!receipts.data.length">Belum ada penerimaan.</li></ul><p>Menampilkan hingga 50 penerimaan terakhir.</p></section>
    </div>
</template>
