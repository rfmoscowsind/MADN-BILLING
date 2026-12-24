<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, timingLabel, orderLabels, type InstallationOrder, type Subscription, type Terms } from './catalog';
import InstallationCancellationPanel from './InstallationCancellationPanel.vue';
const props = defineProps<{ organization: { id: number; permissions: string[] }; subscriptionId: string; subscription?: Subscription; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const base = '/organizations/' + props.organization.id;
const path = base + '/subscriptions/' + props.subscriptionId + '/installation-order';
const manage = computed(() => ['orders.manage', 'orders.edit'].some(p => props.organization.permissions.includes(p)));
const create = computed(() => ['orders.manage', 'orders.create'].some(p => props.organization.permissions.includes(p)));
const approve = computed(() => props.organization.permissions.includes('orders.approve'));
const order = ref<InstallationOrder | null>(null);
const loaded = ref(false);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const fee = ref(props.subscription?.installation_fee_idr ?? 0);
const timing = ref<Terms['installation_timing']>(props.subscription?.installation_timing ?? 'free');
const reason = ref('');
const cancelReason = ref('');
const dueOn = ref('');
const invoiceId = ref('');
const cancelling = ref(false);
const override = computed(() => props.subscription && (fee.value !== props.subscription.installation_fee_idr || timing.value !== props.subscription.installation_timing));
const busy = computed(() => props.disabled || loading.value);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load() {
    loading.value = true; error.value = ''; loaded.value = false; order.value = null;
    try { order.value = await request<InstallationOrder>(path); loaded.value = true; }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function submit() {
    if (busy.value || !create.value || !props.subscription) return;
    loading.value = true; error.value = '';
    try {
        const result = await request<InstallationOrder>(path, 'POST', { installation_fee_idr: fee.value, installation_timing: timing.value, override_reason: override.value ? reason.value.trim() : null });
        if (!result) throw new Error('Respons order tidak tersedia.');
        order.value = result; notice.value = 'Order tersimpan, menunggu persetujuan.'; emit('changed');
    } catch (e) { fail(e); } finally { loading.value = false; }
}
async function issueInvoice() {
    if (!order.value || busy.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const invoice = await request<{ id: string }>(base + '/installation-orders/' + order.value.id + '/invoice', 'POST', { due_on: dueOn.value });
        if (!invoice) throw new Error('Invoice tidak tersedia.');
        invoiceId.value = invoice.id;
        notice.value = 'Invoice tersedia di menu Keuangan.';
    } catch (e) { fail(e); } finally { loading.value = false; }
}
async function transition(action: 'approve' | 'cancel') {
    if (busy.value || !order.value || order.value.status !== 'pending_approval') return;
    if (action === 'approve' && (!approve.value || !window.confirm('Setujui biaya dan waktu pembayaran order ini? Layanan belum akan aktif.'))) return;
    if (action === 'cancel' && !manage.value) return;
    const current = order.value;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const result = await request<InstallationOrder>(base + '/installation-orders/' + current.id + '/' + action, 'POST', { expected_version: current.version, ...(action === 'cancel' ? { reason: cancelReason.value.trim() } : {}) });
        if (!result) throw new Error('Respons order tidak tersedia.');
        order.value = result; cancelling.value = false; notice.value = action === 'cancel' ? 'Order dan permintaan layanan dibatalkan.' : 'Persetujuan dicatat. Layanan masih belum aktif.'; emit('changed');
    } catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Order pemasangan</h3><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang</button></div>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" aria-live="polite">Memproses order…</p>
        <template v-if="order">
            <ul class="admin-records"><li><div><strong>{{ orderLabels[order.status] }}</strong><p>{{ order.customer_name }} · {{ order.location_label }} · {{ order.product_name }} (revisi {{ order.product_revision }})</p><p>Biaya pemasangan {{ rupiah(order.installation_fee_idr) }} · {{ timingLabel(order.installation_timing) }}</p><p v-if="order.override_reason">Alasan khusus: {{ order.override_reason }}</p><p v-if="order.cancel_reason">Alasan batal: {{ order.cancel_reason }}</p><p class="account-id">{{ order.id }}</p></div></li></ul>
            <template v-if="order.status === 'awaiting_installation_payment' || (order.status==='ready_for_provisioning' && order.subscription_status==='active' && order.installation_timing==='after_install')">
                <p>Terbitkan tagihan, lalu verifikasi penerimaan aktual di menu Keuangan. Tidak tersedia bypass pembayaran.</p>
                <form v-if="['billing.read', 'billing.issue'].every(p => organization.permissions.includes(p))" class="identity-form admin-editor" @submit.prevent="issueInvoice">
                    <label>Jatuh tempo pemasangan<input v-model="dueOn" type="date" required :disabled="busy"></label>
                    <button type="submit" :disabled="busy">Terbitkan invoice</button>
                    <p v-if="invoiceId" class="account-id">{{ invoiceId }}</p>
                </form>
            </template>
            <p v-else-if="order.status === 'ready_for_provisioning'">Gate biaya lolos. Kelola provisioning di menu Jaringan. Aktivasi hanya dicatat setelah verifikasi sesi.</p>
            <div v-if="order.status === 'pending_approval'" class="security-actions">
                <button v-if="approve" type="button" :disabled="busy" @click="transition('approve')">Setujui order</button>
                <button v-if="manage" type="button" class="danger-button" :disabled="busy" @click="cancelling = true">Batalkan order</button>
            </div>
            <form v-if="cancelling && order.status === 'pending_approval' && manage" class="identity-form admin-editor" @submit.prevent="transition('cancel')">
                <label>Alasan pembatalan<textarea v-model="cancelReason" required maxlength="500" rows="2" :disabled="busy"></textarea></label>
                <p>Permintaan subscription juga akan dibatalkan, histori tetap tersimpan.</p>
                <div class="security-actions"><button class="danger-button" type="submit" :disabled="busy">Konfirmasi batal</button><button type="button" class="secondary-button" :disabled="busy" @click="cancelling = false">Kembali</button></div>
            </form>
        </template>
        <template v-else-if="loaded">
            <p>Belum ada order untuk layanan ini.</p>
            <form v-if="create && subscription?.status === 'pending_installation'" class="identity-form admin-editor" @submit.prevent="submit">
                <p>Default mengikuti revisi paket {{ subscription.product_revision }}: {{ rupiah(subscription.installation_fee_idr) }} · {{ timingLabel(subscription.installation_timing) }}.</p>
                <label>Biaya pemasangan (Rp)<input v-model.number="fee" type="number" min="0" max="1000000000000" step="1" required :disabled="busy"></label>
                <label>Waktu pembayaran<select v-model="timing" :disabled="busy"><option value="free">Gratis</option><option value="before_install">Sebelum pemasangan</option><option value="after_install">Sesudah pemasangan</option></select></label>
                <label v-if="override">Alasan biaya khusus<textarea v-model="reason" required maxlength="500" rows="2" :disabled="busy"></textarea></label>
                <p>Setelah dibuat, quote tidak diedit diam-diam. Order pending dapat dibatalkan dan dibuat sebagai permintaan baru.</p>
                <button type="submit" :disabled="busy">Buat order pemasangan</button>
            </form>
        </template>
        <InstallationCancellationPanel v-if="order && order.approved_at && (order.subscription_status === 'pending_installation' || order.status === 'cancelled')" :key="order.id" :organization="organization" :order="order" :disabled="busy" @changed="load(); emit('changed')" />
    </section>
</template>
