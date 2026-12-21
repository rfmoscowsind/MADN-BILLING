<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
import { rupiah, type InstallationOrder } from './catalog';
type Cancellation = { id: string; approved_refund_idr: number; installation_cost_idr: number; refunded_idr: number; refund_remaining_idr: number; reason: string; approved_at: string; payment_id: string | null; network_intent: { version: number; desired_state: string; applied_state: string | null; released_at: string | null } | null };
const props = defineProps<{ organization: { id: number; permissions: string[] }; order: InstallationOrder; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const base = computed(() => '/organizations/' + props.organization.id);
const canApprove = computed(() => props.organization.permissions.includes('orders.cancel_approved'));
const canRefund = computed(() => props.organization.permissions.includes('payments.refund'));
const canRelease = computed(() => canApprove.value && props.organization.permissions.includes('network.provision'));
const row = ref<Cancellation | null>(null);
const loaded = ref(false);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const cost = ref(0);
const refund = ref(0);
const reason = ref('');
const requestId = ref('');
const confirmed = ref(false);
const amount = ref(0);
const returnedOn = ref('');
const reference = ref('');
const refundReason = ref('');
const returned = ref(false);
const releaseConfirmed = ref(false);
const busy = computed(() => props.disabled || loading.value);
const eligible = computed(() => canApprove.value && props.order.subscription_status === 'pending_installation' && ['awaiting_installation_payment', 'ready_for_provisioning'].includes(props.order.status));
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Pembatalan belum dapat diproses.'; }
async function load() {
    loading.value = true; error.value = ''; loaded.value = false;
    try { row.value = await request<Cancellation>(base.value + '/installation-orders/' + props.order.id + '/cancellation'); loaded.value = true; }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function approve() {
    if (busy.value || !eligible.value || !confirmed.value) return;
    loading.value = true; error.value = ''; notice.value = ''; if (!requestId.value) requestId.value = crypto.randomUUID();
    try { await request(base.value + '/installation-orders/' + props.order.id + '/cancel-approved', 'POST', { request_id: requestId.value, expected_version: props.order.version, approved_refund_idr: refund.value, installation_cost_idr: cost.value, reason: reason.value.trim(), confirmed: true }); notice.value = 'Pembatalan disetujui. Catat refund setelah pengembalian manual benar-benar dilakukan.'; confirmed.value = false; await load(); emit('changed'); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function recordRefund() {
    if (busy.value || !row.value || !canRefund.value || !returned.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try { await request(base.value + '/installation-cancellations/' + row.value.id + '/refunds', 'POST', { amount_idr: amount.value, reference: reference.value.trim(), returned_on: returnedOn.value, reason: refundReason.value.trim(), funds_returned_manually: true }); notice.value = 'Bukti pengembalian tercatat pada ledger pembatalan.'; returned.value = false; reference.value = ''; amount.value = 0; await load(); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function releaseNetwork() {
    if (busy.value || !row.value || !canRelease.value || !releaseConfirmed.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try { await request(base.value + '/installation-cancellations/' + row.value.id + '/release-network', 'POST', { expected_intent_version: row.value.network_intent?.version ?? 0, confirmed: true }); notice.value = 'Pelepasan reservasi jaringan terverifikasi.'; releaseConfirmed.value = false; await load(); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
watch([cost, refund, reason], () => { requestId.value = ''; confirmed.value = false; });
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h4>Pembatalan setelah persetujuan</h4><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang</button></div>
        <p v-if="loading" aria-live="polite">Memuat pembatalan…</p><p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <template v-if="loaded">
            <template v-if="row">
                <p>{{ row.reason }}</p><dl class="summary-list"><div><dt>Biaya pemasangan tercatat</dt><dd>{{ rupiah(row.installation_cost_idr) }}</dd></div><div><dt>Refund disetujui</dt><dd>{{ rupiah(row.approved_refund_idr) }}</dd></div><div><dt>Refund tercatat</dt><dd>{{ rupiah(row.refunded_idr) }}</dd></div><div><dt>Batas persetujuan tersisa</dt><dd>{{ rupiah(row.refund_remaining_idr) }}</dd></div></dl>
                <form v-if="canRefund && row.refund_remaining_idr > 0" class="identity-form admin-editor" @submit.prevent="recordRefund">
                    <h4>Catat pengembalian manual</h4><label>Jumlah yang telah dikembalikan (Rp)<input v-model.number="amount" type="number" required min="1" :max="row.refund_remaining_idr" step="1" :disabled="busy"></label>
                    <label>Tanggal pengembalian<input v-model="returnedOn" type="date" required :disabled="busy"></label><label>Nomor bukti<input v-model="reference" required maxlength="120" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" :disabled="busy"></label>
                    <label>Keterangan pengembalian<textarea v-model="refundReason" required maxlength="500" :disabled="busy"></textarea></label>
                    <label class="check-label"><input v-model="returned" type="checkbox" required :disabled="busy"> Dana sudah dikembalikan secara manual sesuai bukti.</label><button type="submit" :disabled="busy || !returned">Catat refund</button>
                </form>
                <p v-if="row.network_intent?.released_at">Reservasi jaringan telah dilepas setelah verifikasi.</p>
                <form v-else-if="row.network_intent && canRelease" class="identity-form admin-editor" @submit.prevent="releaseNetwork">
                    <p>Jaringan target {{ row.network_intent.desired_state }} · terverifikasi {{ row.network_intent.applied_state ?? 'belum tersedia' }}. IP tetap direservasi sampai pelepasan diverifikasi.</p>
                    <label class="check-label"><input v-model="releaseConfirmed" type="checkbox" required :disabled="busy"> Verifikasi deprovision dan lepaskan reservasi pembatalan ini.</label><button type="submit" :disabled="busy || !releaseConfirmed">Verifikasi pelepasan jaringan</button>
                </form>
            </template>
            <form v-else-if="eligible" class="identity-form admin-editor" @submit.prevent="approve">
                <p>Batalkan instalasi sebelum aktivasi. Tentukan biaya aktual dan refund penuh, sebagian, atau nol. Persetujuan ini tidak mengirim uang.</p>
                <label>Biaya pemasangan aktual yang dipertahankan (Rp)<input v-model.number="cost" type="number" required min="0" max="1000000000000" step="1" :disabled="busy"></label>
                <label>Refund yang disetujui (Rp)<input v-model.number="refund" type="number" required min="0" max="1000000000000" step="1" :disabled="busy || !canRefund"></label>
                <p v-if="!canRefund">Persetujuan refund memerlukan izin pembayaran. Nilai pada tindakan ini adalah nol.</p>
                <label>Alasan dan dasar biaya<textarea v-model="reason" required maxlength="500" rows="3" :disabled="busy"></textarea></label>
                <label class="check-label"><input v-model="confirmed" type="checkbox" required :disabled="busy"> Saya menyetujui pembatalan, biaya, dan nilai refund di atas.</label><button type="submit" class="danger-button" :disabled="busy || !confirmed">Setujui pembatalan</button>
            </form>
            <p v-else>Belum ada pembatalan setelah persetujuan untuk order ini.</p>
        </template>
    </section>
</template>
