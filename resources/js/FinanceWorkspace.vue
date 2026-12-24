<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ApiError, pendingWrites, request } from './api';
import { downloadCsv } from './download';
import { rupiah, type Page } from './catalog';
import type { AccessScope } from './access';
import BillingPolicyPanel from './BillingPolicyPanel.vue';
import PaymentExceptionPanel from './PaymentExceptionPanel.vue';
import PaymentCorrectionPanel from './PaymentCorrectionPanel.vue';
import TriPayPanel from './TriPayPanel.vue';
import BillingReviewPanel from './BillingReviewPanel.vue';
type Invoice = { kind: string; id: string; customer_id: string; customer_name: string; subscription_id: string; amount_idr: number; credited_idr: number; net_idr: number; due_on: string; paid_at: string | null; waived_at: string | null };
type Payment = { id: string; amount_idr: number; reference: string; method: string; verified_at: string };
type Summary = { reversed_principal_idr:number; reversed_unallocated_idr:number; effective_allocated_idr:number; recovery_issued_idr:number; as_of_wib: string; invoiced_idr: number; opening_balance_idr: number; new_billed_idr: number; credited_idr: number; net_invoiced_idr: number; allocated_refunded_idr: number; received_idr: number; gateway_fee_idr: number; allocated_idr: number; unallocated_open_idr: number; refunded_idr: number; net_received_idr: number; outstanding_idr: number; overdue_idr: number; due_today_idr: number; open_count: number };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?:AccessScope }; disabled: boolean }>();
const base = '/organizations/' + props.organization.id;
const canVerify = computed(() => ['payments.read','payments.verify'].every(p => props.organization.permissions.includes(p)));
const canReadPayments = computed(() => props.organization.permissions.includes('payments.read'));
const allScope = computed(() => props.organization.access_scope?.all === true);
const summary = ref<Summary | null>(null);
const summaryScoped = ref(false);
const invoices = ref<Page<Invoice> | null>(null);
const receipts = ref<Page<Payment> | null>(null);
const correctionPayment = ref('');
const invoiceKinds:Record<string,string>={installation:'Pemasangan',recurring:'Rutin',legacy_opening:'Saldo migrasi',plan_change:'Perubahan paket',reversal_recovery:'Pengganti reversal provider',manual_recovery:'Pengganti reversal manual'};
const invoiceStatus = ref<'' | 'open' | 'paid' | 'waived'>('');
const dueFrom = ref('');
const dueTo = ref('');
const receiptMethod = ref<'' | 'cash' | 'transfer' | 'tripay'>('');
const verifiedFrom = ref('');
const verifiedTo = ref('');
const invoiceFiltersActive = computed(() => !!(invoiceStatus.value || dueFrom.value || dueTo.value));
const receiptFiltersActive = computed(() => !!(receiptMethod.value || verifiedFrom.value || verifiedTo.value));
const selected = ref<Invoice[]>([]);
const amount = computed(() => selected.value.reduce((n, row) => n + row.net_idr, 0));
const loading = ref(false);
const error = ref('');
const notice = ref('');
const method = ref<'cash' | 'transfer'>('cash');
const reference = ref('');
const received = ref(0);
const excessReason = ref('');
const excess = computed(() => received.value - amount.value);
const confirmed = ref(false);
const requestId = ref('');
const busy = computed(() => props.disabled || loading.value || pendingWrites.value > 0);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
function listQuery(page: number | null, filters: Record<string, string>) {
    const query = new URLSearchParams();
    if (page !== null) query.set('page', String(page));
    for (const [key, value] of Object.entries(filters)) if (value) query.set(key, value);
    return query.toString();
}
function invoiceQuery(page: number | null) {
    return listQuery(page, { status: invoiceStatus.value, due_from: dueFrom.value, due_to: dueTo.value });
}
function receiptQuery(page: number | null) {
    return listQuery(page, { method: receiptMethod.value, verified_from: verifiedFrom.value, verified_to: verifiedTo.value });
}
async function load(page = 1, receiptPage = 1) {
    loading.value = true; error.value = ''; invoices.value = null;
    try {
        invoices.value = await request<Page<Invoice>>(base + '/invoices?' + invoiceQuery(page));
        if (canReadPayments.value) {
            summary.value = null; summaryScoped.value = false;
            try { summary.value = await request<Summary>(base + '/finance/summary'); }
            catch (e) { if (e instanceof ApiError && e.status === 403) summaryScoped.value = true; else throw e; }
            receipts.value = await request<Page<Payment>>(base + '/payments?' + receiptQuery(receiptPage));
        }
    } catch (e) { fail(e); } finally { loading.value = false; }
}
async function loadReceipts(page = 1) {
    if (busy.value || !canReadPayments.value) return;
    loading.value = true; error.value = ''; receipts.value = null;
    try { receipts.value = await request<Page<Payment>>(base + '/payments?' + receiptQuery(page)); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function resetInvoiceFilters() {
    invoiceStatus.value = ''; dueFrom.value = ''; dueTo.value = '';
    await load(1, receipts.value?.current_page ?? 1);
}
async function resetReceiptFilters() {
    receiptMethod.value = ''; verifiedFrom.value = ''; verifiedTo.value = '';
    await loadReceipts();
}
async function exportCsv(resource: 'invoices' | 'payments') {
    if (busy.value || (resource === 'payments' && !canReadPayments.value)) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const query = resource === 'invoices' ? invoiceQuery(null) : receiptQuery(null);
        const filename = resource === 'invoices' ? 'madn-invoices.csv' : 'madn-payments.csv';
        await downloadCsv(base + '/' + resource + '/export' + (query ? '?' + query : ''), filename);
        notice.value = 'Unduhan CSV telah dimulai.';
    } catch (e) { fail(e); } finally { loading.value = false; }
}
function choose(row: Invoice) {
    if (selected.value.some(x => x.id === row.id)) selected.value = selected.value.filter(x => x.id !== row.id);
    else if (selected.value.length < 50 && (!selected.value.length || selected.value[0]?.customer_id === row.customer_id)) selected.value.push(row);
    confirmed.value = false; requestId.value = '';
}
async function verify() {
    if (busy.value || !confirmed.value || excess.value < 0 || (excess.value > 0 && !excessReason.value.trim()) || !selected.value.length) return;
    if (!requestId.value) requestId.value = crypto.randomUUID();
    loading.value = true; error.value = ''; notice.value = '';
    try {
        await request(base + '/payments/verify', 'POST', { request_id: requestId.value, invoice_ids: selected.value.map(x => x.id), amount_idr: received.value, method: method.value, reference: reference.value, confirmed: true, excess_reason: excess.value > 0 ? excessReason.value.trim() : null });
        selected.value = []; received.value = 0; excessReason.value = ''; reference.value = ''; confirmed.value = false; requestId.value = '';
        notice.value = 'Penerimaan terverifikasi dicatat. Perubahan akses mengikuti worker jaringan.';
        await load();
    } catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <div>
        <div class="admin-heading"><h3>Tagihan & penerimaan</h3><button type="button" class="secondary-button" :disabled="busy" @click="load(invoices?.current_page ?? 1, receipts?.current_page ?? 1)">Muat ulang</button></div>

        <template v-if="summary">
            <dl class="finance-totals"><div><dt>Tagihan neto</dt><dd>{{ rupiah(summary.net_invoiced_idr) }}</dd></div><div><dt>Penerimaan neto</dt><dd>{{ rupiah(summary.net_received_idr) }}</dd></div><div><dt>Belum lunas ({{ summary.open_count }})</dt><dd>{{ rupiah(summary.outstanding_idr) }}</dd></div><div><dt>Lewat jatuh tempo</dt><dd>{{ rupiah(summary.overdue_idr) }}</dd></div><div><dt>Jatuh tempo hari ini</dt><dd>{{ rupiah(summary.due_today_idr) }}</dd></div></dl>
            <details><summary>Rincian alokasi, saldo dan koreksi</summary>
                <dl class="finance-totals"><div><dt>Invoice awal (termasuk saldo migrasi)</dt><dd>{{ rupiah(summary.invoiced_idr) }}</dd></div><div><dt>Saldo awal migrasi</dt><dd>{{ rupiah(summary.opening_balance_idr) }}</dd></div><div><dt>Tagihan baru</dt><dd>{{ rupiah(summary.new_billed_idr) }}</dd></div><div><dt>Total koreksi</dt><dd>{{ rupiah(summary.credited_idr) }}</dd></div><div><dt>Penerimaan bruto</dt><dd>{{ rupiah(summary.received_idr) }}</dd></div><div><dt>Alokasi historis</dt><dd>{{ rupiah(summary.allocated_idr) }}</dd></div><div><dt>Alokasi setelah reversal</dt><dd>{{rupiah(summary.effective_allocated_idr)}}</dd></div><div><dt>Pokok reversal provider</dt><dd>{{rupiah(summary.reversed_principal_idr)}}</dd></div><div><dt>Tagihan pengganti (bukan pendapatan baru)</dt><dd>{{rupiah(summary.recovery_issued_idr)}}</dd></div><div><dt>Belum dikembalikan</dt><dd>{{ rupiah(summary.unallocated_open_idr) }}</dd></div><div><dt>Refund</dt><dd>{{ rupiah(summary.refunded_idr) }}</dd></div></dl>
            </details>
        </template>
        <p v-if="summary" class="timestamp">Semua periode · {{ summary.as_of_wib }} WIB · Filter berlaku untuk daftar transaksi.</p>
        <p v-if="summaryScoped" class="timestamp">Daftar transaksi mengikuti cakupan akses Anda. Ringkasan sesuai cakupan tersedia di menu Ringkasan.</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" aria-live="polite">Memuat transaksi…</p>
        <form class="identity-form admin-editor" @submit.prevent="load(1, receipts?.current_page ?? 1)">
            <h4>Filter invoice</h4>
            <label>Status invoice<select v-model="invoiceStatus" :disabled="busy"><option value="">Semua status</option><option value="open">Belum lunas</option><option value="paid">Lunas</option><option value="waived">Dibebaskan</option></select></label>
            <label>Jatuh tempo mulai<input v-model="dueFrom" type="date" :max="dueTo || undefined" :disabled="busy"></label>
            <label>Jatuh tempo sampai<input v-model="dueTo" type="date" :min="dueFrom || undefined" :disabled="busy"></label>
            <div class="admin-actions"><button type="submit" :disabled="busy">Terapkan filter invoice</button><button type="button" class="secondary-button" :disabled="busy" @click="resetInvoiceFilters">Reset filter invoice</button><button type="button" class="secondary-button" :disabled="busy" @click="exportCsv('invoices')">Ekspor invoice CSV</button></div>
            <p>Ekspor seluruh hasil filter, maksimum 10.000 baris.</p>
        </form>
        <ul v-if="invoices" class="admin-records"><li v-for="row in invoices.data" :key="row.id"><div><strong>{{ row.customer_name }} · {{ rupiah(row.net_idr) }}</strong><p>{{ invoiceKinds[row.kind]??row.kind }} · {{ row.paid_at ? 'Lunas' : row.waived_at ? 'Dibebaskan' : 'Belum lunas' }} · Jatuh tempo {{ row.due_on }}</p><p v-if="row.credited_idr">Awal {{rupiah(row.amount_idr)}} · Koreksi {{rupiah(row.credited_idr)}}</p><p class="account-id">{{ row.id }}</p></div><button v-if="canVerify && !row.paid_at && !row.waived_at" class="secondary-button" type="button" :aria-pressed="selected.some(x => x.id === row.id)" :disabled="busy || (!!selected.length && selected[0]?.customer_id !== row.customer_id)" @click="choose(row)">{{ selected.some(x => x.id === row.id) ? 'Lepas' : 'Pilih' }}</button></li><li v-if="!invoices.data.length">{{ invoiceFiltersActive ? 'Tidak ada invoice yang cocok dengan filter.' : 'Belum ada invoice.' }}</li></ul>
        <div v-if="invoices" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || invoices.current_page <= 1" @click="load(invoices.current_page - 1, receipts?.current_page ?? 1)">Sebelumnya</button><span>{{ invoices.current_page }} / {{ invoices.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || invoices.current_page >= invoices.last_page" @click="load(invoices.current_page + 1, receipts?.current_page ?? 1)">Berikutnya</button></div>
        <form v-if="canVerify && selected.length" class="identity-form admin-editor" @submit.prevent="verify">
            <h4>Verifikasi penerimaan manual</h4><p>{{ selected.length }} invoice utuh · {{ rupiah(amount) }} · {{ selected[0]?.customer_name }}</p>
            <ul><li v-for="item in selected" :key="item.id">{{ item.id.slice(0,8) }} · {{ rupiah(item.net_idr) }} <button class="secondary-button" type="button" :disabled="busy" @click="choose(item)">Lepas</button></li></ul>
            <label>Metode<select v-model="method" :disabled="busy"><option value="cash">Tunai</option><option value="transfer">Transfer</option></select></label>
            <label>Referensi bukti<input v-model="reference" required maxlength="120" :disabled="busy" placeholder="Nomor kuitansi atau transaksi"></label>
            <label>Jumlah diterima (Rp)<input v-model.number="received" type="number" required min="1" step="1" :disabled="busy"></label>
            <label class="check-row"><input v-model="confirmed" type="checkbox" required :disabled="busy"> Saya sudah memeriksa penerimaan aktual dan bukti pembayaran.</label>
            <label v-if="excess > 0">Alasan kelebihan {{ rupiah(excess) }}<textarea v-model="excessReason" required maxlength="500" rows="2" :disabled="busy"></textarea></label>
            <p>Bayar kurang ditolak. Kelebihan dicatat terpisah untuk pengembalian manual, bukan alokasi tambahan.</p>
            <button type="submit" :disabled="busy || !confirmed || excess < 0 || (excess > 0 && !excessReason.trim())">Verifikasi pembayaran</button>
        </form>
        <section v-if="canReadPayments" class="admin-section">
            <h3>Penerimaan terbaru</h3>
            <form class="identity-form admin-editor" @submit.prevent="loadReceipts()">
                <h4>Filter penerimaan</h4>
                <label>Metode penerimaan<select v-model="receiptMethod" :disabled="busy"><option value="">Semua metode</option><option value="cash">Tunai</option><option value="transfer">Transfer</option><option value="tripay">TriPay</option></select></label>
                <label>Tanggal verifikasi mulai (WIB)<input v-model="verifiedFrom" type="date" :max="verifiedTo || undefined" :disabled="busy"></label>
                <label>Tanggal verifikasi sampai (WIB)<input v-model="verifiedTo" type="date" :min="verifiedFrom || undefined" :disabled="busy"></label>
                <div class="admin-actions"><button type="submit" :disabled="busy">Terapkan filter penerimaan</button><button type="button" class="secondary-button" :disabled="busy" @click="resetReceiptFilters">Reset filter penerimaan</button><button type="button" class="secondary-button" :disabled="busy" @click="exportCsv('payments')">Ekspor penerimaan CSV</button></div>
                <p>Ekspor seluruh hasil filter, maksimum 10.000 baris.</p>
            </form>
            <ul v-if="receipts" class="admin-records"><li v-for="row in receipts.data" :key="row.id"><div><strong>{{ rupiah(row.amount_idr) }} · {{ row.method }}</strong><p>{{ row.reference }} · {{ row.verified_at }}</p></div><button type="button" class="secondary-button" :disabled="busy" @click="correctionPayment=row.id">Rekonsiliasi</button></li><li v-if="!receipts.data.length">{{ receiptFiltersActive ? 'Tidak ada penerimaan yang cocok dengan filter.' : 'Belum ada penerimaan.' }}</li></ul>
            <div v-if="receipts" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || receipts.current_page <= 1" @click="loadReceipts(receipts.current_page - 1)">Penerimaan sebelumnya</button><span>{{ receipts.current_page }} / {{ receipts.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || receipts.current_page >= receipts.last_page" @click="loadReceipts(receipts.current_page + 1)">Penerimaan berikutnya</button></div>
            <p>Menampilkan hingga 50 penerimaan per halaman.</p>
        </section>
        <PaymentCorrectionPanel v-if="canReadPayments&&correctionPayment" :organization="organization" :payment-id="correctionPayment" :disabled="busy" @close="correctionPayment=''" @changed="load()" />
        <BillingReviewPanel :organization="organization" :disabled="busy" @changed="selected=[];confirmed=false;requestId='';load()" />
        <TriPayPanel v-if="canReadPayments" :organization="organization" :disabled="busy" :invoice-ids="selected.some(x=>['reversal_recovery','manual_recovery'].includes(x.kind))?[]:selected.map(x=>x.id)" :amount="amount" @changed="selected=[];load()" />
        <PaymentExceptionPanel v-if="canReadPayments&&allScope" :organization="organization" :disabled="busy" @changed="load()" @open-correction="correctionPayment=$event" />
        <BillingPolicyPanel v-if="allScope" :organization="organization" :disabled="busy" />
    </div>
</template>
