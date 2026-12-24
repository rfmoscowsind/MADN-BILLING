<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { api, request } from './api';
type Termination = { id: string; status: 'pending_deprovision' | 'terminated'; reason: string; approved_at: string; terminated_at: string | null; expected_intent_version: number | null; ont_return_status: 'pending' | 'returned' | 'not_applicable'; ont_return_reference: string | null };
type Intent = { id: string; version: number; desired_state: string; applied_version: number; applied_state: string | null; released_at: string | null };
type Meta = { subscription_status: string; network_intent: Intent | null };
const props = defineProps<{ organization: { id: number; permissions: string[] }; subscriptionId: string; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const path = computed(() => '/organizations/' + props.organization.id + '/subscriptions/' + props.subscriptionId + '/termination');
const canTerminate = computed(() => props.organization.permissions.includes('subscriptions.terminate'));
const canComplete = computed(() => canTerminate.value && props.organization.permissions.includes('network.provision'));
const row = ref<Termination | null>(null);
const meta = ref<Meta | null>(null);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const reason = ref('');
const requestId = ref('');
const approved = ref(false);
const completeApproved = ref(false);
const ontStatus = ref<'returned' | 'not_applicable'>('returned');
const ontReference = ref('');
const ontConfirmed = ref(false);
const busy = computed(() => props.disabled || loading.value);
const canStart = computed(() => canTerminate.value && !row.value && ['active', 'legacy_unbound'].includes(meta.value?.subscription_status ?? ''));
const date = (value: string) => new Date(value).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' });
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Status terminasi belum dapat dimuat.'; }
async function load() {
    loading.value = true; error.value = ''; meta.value = null;
    try { const result = await api<Termination, Meta>(path.value); row.value = result.data ?? null; meta.value = result.meta ?? null; }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function terminate() {
    if (busy.value || !canStart.value || !approved.value || !meta.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    if (!requestId.value) requestId.value = crypto.randomUUID();
    try {
        await request(path.value, 'POST', { request_id: requestId.value, expected_status: meta.value.subscription_status, expected_intent_version: meta.value.network_intent?.version ?? null, reason: reason.value.trim(), confirmed: true });
        notice.value = 'Terminasi disetujui. Layanan menunggu bukti deprovision sebelum IP dilepas.';
        approved.value = false; await load(); emit('changed');
    } catch (e) { fail(e); } finally { loading.value = false; }
}
async function complete() {
    if (busy.value || !canComplete.value || !completeApproved.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try { await request(path.value + '/complete', 'POST', { confirmed: true }); notice.value = 'Terminasi selesai dan pelepasan jaringan telah diverifikasi.'; completeApproved.value = false; await load(); emit('changed'); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function returnOnt() {
    if (busy.value || !canTerminate.value || !ontConfirmed.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try { await request(path.value + '/ont-return', 'POST', { status: ontStatus.value, reference: ontReference.value.trim(), confirmed: true }); notice.value = 'Bukti pengembalian perangkat tercatat.'; ontConfirmed.value = false; await load(); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
watch(reason, () => { requestId.value = ''; approved.value = false; });
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h4>Terminasi & perangkat</h4><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang status</button></div>
        <p v-if="loading" aria-live="polite">Memuat status layanan…</p><p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <template v-if="meta">
            <p>Terminasi memerlukan persetujuan petugas. Tagihan lama, akun pelanggan, dan histori tetap tersimpan. Layanan baru dibuat sebagai subscription baru.</p>
            <ul v-if="row" class="admin-records"><li><div><strong>{{ row.status === 'terminated' ? 'Terminasi selesai' : 'Menunggu deprovision' }}</strong><p>{{ row.reason }}</p><p>Disetujui {{ date(row.approved_at) }}<span v-if="row.terminated_at"> · selesai {{ date(row.terminated_at) }}</span></p><p>Perangkat: {{ row.ont_return_status === 'pending' ? 'Belum dicatat' : row.ont_return_status === 'returned' ? 'Sudah dikembalikan' : 'Tidak ada perangkat yang harus dikembalikan' }}</p><p v-if="row.ont_return_reference">Bukti: {{ row.ont_return_reference }}</p></div></li></ul>
            <p v-else-if="!canStart">Belum ada keputusan terminasi untuk layanan ini.</p>
            <p v-if="meta.network_intent">Jaringan revisi {{ meta.network_intent.version }} · target {{ meta.network_intent.desired_state }} · terverifikasi {{ meta.network_intent.applied_state ?? 'belum tersedia' }} (revisi {{ meta.network_intent.applied_version }}).</p>
            <form v-if="canStart" class="identity-form admin-editor" @submit.prevent="terminate">
                <label>Alasan terminasi<textarea v-model="reason" required maxlength="500" rows="3" :disabled="busy"></textarea></label>
                <label class="check-label"><input v-model="approved" type="checkbox" required :disabled="busy"> Saya menyetujui penghentian layanan ini dan memahami tagihan lama tetap dapat ditagih.</label>
                <button type="submit" class="danger-button" :disabled="busy || !approved">Setujui terminasi</button>
            </form>
            <form v-if="row?.status === 'pending_deprovision' && canComplete" class="identity-form admin-editor" @submit.prevent="complete">
                <p>Sistem memeriksa hasil deprovision dan sesi jaringan sebelum menyelesaikan terminasi. Jika verifikasi belum tersedia, IP tetap direservasi.</p>
                <label class="check-label"><input v-model="completeApproved" type="checkbox" required :disabled="busy"> Verifikasi deprovision dan selesaikan terminasi yang telah disetujui.</label>
                <button type="submit" :disabled="busy || !completeApproved">Verifikasi & finalisasi</button>
            </form>
            <form v-if="row?.ont_return_status === 'pending' && canTerminate" class="identity-form admin-editor" @submit.prevent="returnOnt">
                <h4>Pengembalian ONT</h4><label>Hasil pemeriksaan<select v-model="ontStatus" :disabled="busy"><option value="returned">Perangkat sudah dikembalikan</option><option value="not_applicable">Tidak ada perangkat yang harus dikembalikan</option></select></label>
                <label>Nomor bukti<input v-model="ontReference" required maxlength="120" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" :disabled="busy"></label>
                <label class="check-label"><input v-model="ontConfirmed" type="checkbox" required :disabled="busy"> Saya telah memeriksa perangkat dan bukti ini.</label>
                <button type="submit" :disabled="busy || !ontConfirmed">Catat hasil pemeriksaan</button>
            </form>
        </template>
    </section>
</template>
