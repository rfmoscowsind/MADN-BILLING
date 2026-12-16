<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { request } from './api';
import type { Page } from './catalog';
type Resource = 'domains' | 'nas' | 'pools' | 'mappings' | 'intents' | 'outbox';
type RecordRow = { id: string; created_at: string; name?: string; domain_id?: string; network?: string; auth_authority?: string; local_profile?: string; radius_group?: string; pppoe_username?: string; ip_address?: string; desired_state?: string; status?: string; target?: string; reason?: string; intent_id?: string; product_revision?: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const options: { value: Resource; label: string }[] = [{ value: 'domains', label: 'Routing domain' }, { value: 'nas', label: 'NAS' }, { value: 'pools', label: 'Pool IP' }, { value: 'mappings', label: 'Mapping profil' }, { value: 'intents', label: 'Reservasi / rencana' }, { value: 'outbox', label: 'Outbox' }];
const resource = ref<Resource>('nas');
const rows = ref<Page<RecordRow> | null>(null);
const loading = ref(false);
const error = ref('');
async function load(page = 1) {
    loading.value = true; rows.value = null; error.value = '';
    try { rows.value = await request<Page<RecordRow>>('/organizations/' + props.organization.id + '/network/' + resource.value + '?page=' + page); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Data jaringan tidak tersedia.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <div>
        <div class="admin-heading"><h3>Inventaris dan rencana jaringan</h3><button type="button" class="secondary-button" :disabled="disabled || loading" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div>
        <p>Data rencana internal, bukan hasil discovery router. Semua outbox masih diblokir; tidak ada konfigurasi yang dikirim. Pembuatan data sementara melalui API berizin.</p>
        <div class="customer-filter"><label>Tampilkan<select v-model="resource" :disabled="disabled || loading" @change="load()"><option v-for="item in options" :key="item.value" :value="item.value">{{ item.label }}</option></select></label></div>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="loading" aria-live="polite">Memuat data…</p>
        <template v-if="rows">
            <p>{{ rows.total }} record</p>
            <ul class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{ row.name ?? row.pppoe_username ?? row.local_profile ?? row.target ?? row.id }}</strong><p v-if="row.network">{{ row.network }}</p><p v-if="row.ip_address">{{ row.ip_address }} · {{ row.desired_state }}</p><p v-if="row.auth_authority">Authority rencana: {{ row.auth_authority }}</p><p v-if="row.radius_group">RADIUS group: {{ row.radius_group }} · revisi {{ row.product_revision }}</p><p v-if="row.status">{{ row.status }} · {{ row.reason }}</p><p v-if="row.domain_id" class="account-id">Domain: {{ row.domain_id }}</p><p class="account-id">{{ row.id }}</p></div></li><li v-if="!rows.data.length">Belum ada record.</li></ul>
            <div class="admin-pagination"><button class="secondary-button" type="button" :disabled="disabled || loading || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button class="secondary-button" type="button" :disabled="disabled || loading || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        </template>
    </div>
</template>
