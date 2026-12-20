<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';

type IsolationException = {
    subscription_id: string; enabled: boolean; expires_on: string | null; reason: string | null;
    version: number; active: boolean; as_of_wib: string; updated_at: string | null;
};
const props = defineProps<{ organization: { id: number; permissions: string[] }; subscriptionId: string; disabled: boolean }>();
const path = '/organizations/' + props.organization.id + '/subscriptions/' + props.subscriptionId + '/isolation-exception';
const record = ref<IsolationException | null>(null);
const loading = ref(false);
const error = ref('');
const notice = ref('');
const enabled = ref(false);
const expires = ref('');
const reason = ref('');
const busy = computed(() => props.disabled || loading.value);
const manage = computed(() => props.organization.permissions.includes('billing.configure'));
function apply(row: IsolationException) {
    record.value = row; enabled.value = row.enabled; expires.value = row.expires_on ?? ''; reason.value = row.reason ?? '';
}
async function load() {
    loading.value = true; error.value = '';
    try {
        const response = await request<IsolationException>(path);
        if (!response) throw new Error('Data pengecualian isolir tidak tersedia.');
        apply(response);
    }
    catch (e) { error.value = e instanceof Error ? e.message : 'Pengecualian isolir belum dapat dimuat.'; }
    finally { loading.value = false; }
}
async function save() {
    if (busy.value || !manage.value || !record.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const response = await request<IsolationException>(path, 'PUT', {
            enabled: enabled.value, expires_on: enabled.value && expires.value ? expires.value : null,
            reason: reason.value.trim(), expected_version: record.value.version,
        });
        if (!response) throw new Error('Data pengecualian isolir tidak tersedia.');
        apply(response);
        notice.value = 'Pengecualian isolir tersimpan. Status hold yang sudah ada tetap mengikuti penyelesaiannya.';
    } catch (e) { error.value = e instanceof Error ? e.message : 'Pengecualian isolir belum tersimpan.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Pengecualian isolir otomatis</h3><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang</button></div>
        <p>Tagihan tetap berjalan selama akses layanan masih aktif. Pengecualian hanya menahan isolir otomatis baru akibat tunggakan; hold yang sudah ada tetap berlaku.</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" aria-live="polite">Memuat pengecualian isolir…</p>
        <p v-if="record" role="status">{{ record.active ? 'Pengecualian aktif' : record.enabled ? 'Pengecualian kedaluwarsa' : 'Isolir otomatis mengikuti aturan billing' }}<template v-if="record.active && record.expires_on"> sampai akhir {{ record.expires_on }} WIB</template><template v-else-if="record.active"> sampai dihentikan</template>.</p>
        <form v-if="record && manage" class="identity-form admin-editor" @submit.prevent="save">
            <label class="check-row"><input v-model="enabled" type="checkbox" :disabled="busy"> Beri pengecualian isolir otomatis untuk layanan ini</label>
            <label v-if="enabled">Berlaku sampai (WIB, opsional)<input v-model="expires" type="date" :min="record.as_of_wib" :disabled="busy"></label>
            <p v-if="enabled">Kosongkan tanggal untuk berlaku sampai dihentikan. Tanggal akhir masih termasuk masa pengecualian.</p>
            <label>Alasan keputusan<textarea v-model="reason" required maxlength="500" :disabled="busy"></textarea></label>
            <button type="submit" :disabled="busy || !reason.trim()">Simpan pengecualian</button>
        </form>
        <p v-else-if="record?.reason">{{ record.reason }}</p>
    </section>
</template>
