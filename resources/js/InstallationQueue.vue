<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { pendingWrites, request } from './api';
import { rupiah, timingLabel, orderLabels, type OrderStatus, type InstallationOrder, type Page } from './catalog';
import InstallationOrderPanel from './InstallationOrderPanel.vue';
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const rows = ref<Page<InstallationOrder> | null>(null);
const selected = ref<string | null>(null);
const filter = ref<'' | OrderStatus>('');
const loading = ref(false);
const navigationBusy = computed(() => props.disabled || loading.value || pendingWrites.value > 0);
const error = ref('');
async function load(page = 1, keepSelection = false) {
    loading.value = true; error.value = ''; rows.value = null;
    if (!keepSelection) selected.value = null;
    try {
        const params = new URLSearchParams({ page: String(page) });
        if (filter.value) params.set('status', filter.value);
        rows.value = await request<Page<InstallationOrder>>('/organizations/' + props.organization.id + '/installation-orders?' + params);
        if (rows.value && page > rows.value.last_page) await load(Math.max(1, rows.value.last_page), keepSelection);
    } catch (e) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <div>
        <div class="admin-heading"><h3>Antrean pemasangan</h3><button class="secondary-button" type="button" :disabled="navigationBusy" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div>
        <div class="customer-filter"><label>Status<select v-model="filter" :disabled="navigationBusy" @change="load()"><option value="">Semua</option><option v-for="(label, status) in orderLabels" :key="status" :value="status">{{ label }}</option></select></label></div>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="loading" aria-live="polite">Memuat antrean…</p>
        <template v-if="rows">
            <p>{{ rows.total }} order</p>
            <ul class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{ row.customer_name }} · {{ row.location_label }}</strong><p>{{ row.product_name }} · {{ orderLabels[row.status] }}</p><p>{{ rupiah(row.installation_fee_idr) }} · {{ timingLabel(row.installation_timing) }}</p></div><button class="secondary-button" type="button" :disabled="navigationBusy" @click="selected = row.subscription_id">Detail</button></li><li v-if="!rows.data.length">Tidak ada order yang cocok.</li></ul>
            <div class="admin-pagination"><button type="button" class="secondary-button" :disabled="navigationBusy || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" class="secondary-button" :disabled="navigationBusy || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        </template>
        <InstallationOrderPanel v-if="selected" :key="selected" :organization="organization" :subscription-id="selected" :disabled="disabled" @changed="load(1, true)" />
    </div>
</template>
