<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
import type { Page } from './catalog';
type Binding = { id: string; user_id: string; verified_at: string; verification_reference: string; released_at: string | null; release_reason: string | null };
const props = defineProps<{ organization: { id: number; permissions: string[] }; customerId: string; customerVersion: number; disabled: boolean }>();
const path = computed(() => '/organizations/' + props.organization.id + '/customers/' + props.customerId + '/portal-bindings');
const rows = ref<Page<Binding> | null>(null);
const userId = ref('');
const proof = ref('');
const verified = ref(false);
const requestId = ref('');
const releaseId = ref('');
const releaseReason = ref('');
const releaseConfirmed = ref(false);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const busy = computed(() => props.disabled || loading.value);
const active = computed(() => rows.value?.data.find(row => row.released_at === null));
const date = (value: string) => new Date(value).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' });
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Akses portal belum dapat dimuat.'; }
async function load(page = 1) {
    loading.value = true; error.value = ''; rows.value = null;
    try { rows.value = await request<Page<Binding>>(path.value + '?page=' + page); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function bind() {
    if (busy.value || !verified.value) return;
    loading.value = true; error.value = ''; notice.value = ''; if (!requestId.value) requestId.value = crypto.randomUUID();
    try { await request(path.value, 'POST', { request_id: requestId.value, user_id: userId.value.trim(), expected_customer_version: props.customerVersion, verification_reference: proof.value.trim(), identity_and_ownership_verified: true }); notice.value = 'Akun login terhubung ke portal pelanggan.'; verified.value = false; userId.value = ''; proof.value = ''; await load(); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function release() {
    if (busy.value || !releaseId.value || !releaseConfirmed.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try { await request(path.value + '/' + releaseId.value + '/release', 'POST', { reason: releaseReason.value.trim(), confirmed: true }); notice.value = 'Akses portal dicabut. Histori penghubungan tetap tersimpan.'; releaseId.value = ''; releaseConfirmed.value = false; await load(); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
watch([userId, proof], () => { requestId.value = ''; verified.value = false; });
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h4>Akses portal pelanggan</h4><button type="button" class="secondary-button" :disabled="busy" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div>
        <p>Hubungkan akun login yang nomor HP dan kepemilikannya sudah diverifikasi. Nomor kontak pelanggan tidak otomatis memberikan akses.</p>
        <p v-if="loading" aria-live="polite">Memuat akses portal…</p><p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{ row.released_at ? 'Akses dicabut' : 'Akses aktif' }}</strong><p class="account-id">Akun {{ row.user_id }}</p><p>Diverifikasi {{ date(row.verified_at) }} · {{ row.verification_reference }}</p><p v-if="row.released_at">Dicabut {{ date(row.released_at) }} · {{ row.release_reason }}</p></div><button v-if="!row.released_at" type="button" class="danger-button" :disabled="busy" @click="releaseId = row.id; releaseReason = ''; releaseConfirmed = false">Cabut akses</button></li><li v-if="!rows.data.length">Belum ada akun login terhubung.</li></ul>
        <div v-if="rows && rows.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        <form v-if="releaseId" class="identity-form admin-editor" @submit.prevent="release"><label>Alasan pencabutan<textarea v-model="releaseReason" required maxlength="500" :disabled="busy"></textarea></label><label class="check-label"><input v-model="releaseConfirmed" type="checkbox" required :disabled="busy"> Cabut akses portal akun ini.</label><div class="security-actions"><button type="submit" class="danger-button" :disabled="busy || !releaseConfirmed">Konfirmasi pencabutan</button><button type="button" class="secondary-button" :disabled="busy" @click="releaseId = ''">Batal</button></div></form>
        <form v-if="rows && !active && rows.current_page === 1" class="identity-form admin-editor" @submit.prevent="bind"><h4>Hubungkan akun terverifikasi</h4><label>ID akun login<input v-model="userId" required maxlength="36" placeholder="ID akun dari profil pelanggan" :disabled="busy"></label><label>Nomor bukti verifikasi<input v-model="proof" required maxlength="120" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" :disabled="busy"></label><label class="check-label"><input v-model="verified" type="checkbox" required :disabled="busy"> Identitas pengguna dan kepemilikan akun pelanggan sudah diverifikasi.</label><button type="submit" :disabled="busy || !verified">Hubungkan portal</button></form>
    </section>
</template>
