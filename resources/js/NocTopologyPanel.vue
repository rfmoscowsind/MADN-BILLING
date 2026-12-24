<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { api, ApiError } from './api';
import type { NocTopologyMapping, TelemetrySource, TopologyOpenRequest } from './topology';

const props = defineProps<{
    organization: { id: number; permissions: string[] }; nasId: string; bindingId: string;
    subscriptionId: string; source: TelemetrySource; disabled: boolean;
}>();
const emit = defineEmits<{ 'open-topology': [value: TopologyOpenRequest] }>();
const canRead = computed(() => ['network.read', 'subscriptions.read', 'telemetry.read']
    .every(permission => props.organization.permissions.includes(permission)));
const hasContext = computed(() => Boolean(props.nasId && props.bindingId && props.subscriptionId));
const contextKey = computed(() => [props.organization.id, props.nasId, props.bindingId, props.subscriptionId,
    props.source, [...props.organization.permissions].sort().join(',')].join(':'));
const mapping = ref<NocTopologyMapping | null>(null);
const loaded = ref(false); const loading = ref(false); const error = ref('');
let version = 0; let disposed = false;

function clear(): void { version++; mapping.value = null; loaded.value = false; loading.value = false; error.value = ''; }
function current(activeVersion: number, context: string): boolean {
    return !disposed && canRead.value && hasContext.value && !props.disabled
        && version === activeVersion && contextKey.value === context;
}
function errorMessage(failure: unknown): string {
    if (failure instanceof ApiError) {
        if (failure.status === 401 || failure.status === 419) return 'Sesi kedaluwarsa. Muat ulang halaman untuk melanjutkan.';
        if (failure.status === 403) return 'Akses pemetaan topologi tidak tersedia untuk akun ini.';
        if (failure.status === 404) return 'Identitas layanan tidak lagi tersedia. Pilih ulang layanan untuk memeriksa pemetaannya.';
        if (failure.status === 409) return 'Pemetaan atau identitas layanan berubah. Muat ulang pemetaan sebelum membuka topologi.';
        if (failure.status === 429) return 'Batas pembacaan tercapai. Tunggu sebentar sebelum memuat pemetaan kembali.';
    }
    return 'Pemetaan belum dapat dimuat. Coba muat kembali.';
}
async function load(openTopology = false): Promise<void> {
    if (!canRead.value || !hasContext.value || props.disabled || loading.value) return;
    clear();
    const activeVersion = version; const context = contextKey.value;
    loading.value = true;
    try {
        const response = await api<NocTopologyMapping>('/organizations/' + props.organization.id + '/noc/nas/'
            + encodeURIComponent(props.nasId) + '/bindings/' + encodeURIComponent(props.bindingId) + '/topology');
        if (!current(activeVersion, context)) return;
        if (response.data === undefined) throw new Error('Topology mapping unavailable.');
        mapping.value = response.data; loaded.value = true;
        if (openTopology && response.data) emit('open-topology', {
            ...response.data, organization_id: props.organization.id, nas_id: props.nasId,
            binding_id: props.bindingId, subscription_id: props.subscriptionId, source: props.source,
        });
    } catch (failure) {
        if (current(activeVersion, context)) { mapping.value = null; error.value = errorMessage(failure); }
    } finally { if (current(activeVersion, context)) loading.value = false; }
}
watch(contextKey, () => { clear(); void load(); }, { immediate: true });
watch(() => props.disabled, disabled => {
    if (disabled) clear();
    else if (!loaded.value && !error.value && !loading.value) void load();
});
onBeforeUnmount(() => { disposed = true; clear(); });
</script>

<template>
    <section class="noc-topology" data-test="noc-topology" aria-labelledby="noc-topology-heading" :aria-busy="loading">
        <div class="noc-topology-heading"><h4 id="noc-topology-heading">Pemetaan ke topologi</h4><button type="button" class="secondary-button" data-test="noc-topology-refresh" :disabled="disabled || loading || !canRead || !hasContext" @click="load(false)">Muat pemetaan</button></div>
        <p v-if="!canRead" role="alert" class="form-error">Akses pemetaan topologi tidak tersedia untuk akun ini.</p>
        <p v-else-if="loading" role="status" class="noc-topology-note">Memeriksa pemetaan layanan…</p>
        <p v-else-if="error" role="alert" class="form-error" data-test="noc-topology-error">{{ error }}</p>
        <template v-else-if="mapping">
            <div class="noc-topology-result"><div><strong>{{ mapping.topology_name }}</strong><p>Terminal {{ mapping.component_id }} · versi {{ mapping.version }}</p></div><button type="button" class="secondary-button" data-test="noc-open-topology" :disabled="disabled || !hasContext" @click="load(true)">Buka topologi</button></div>
            <p class="noc-topology-note">Buka jalur tersimpan dan bukti sesi dari {{ source === 'radius' ? 'RADIUS' : 'RouterOS' }}. Pemetaan diperiksa kembali saat dibuka.</p>
        </template>
        <p v-else-if="loaded" class="noc-topology-note" data-test="noc-topology-unmapped">Layanan ini belum dipetakan ke topologi aktif.</p>
        <p v-else class="noc-topology-note">Pilih layanan untuk memeriksa pemetaannya.</p>
    </section>
</template>

<style scoped>
.noc-topology { margin-top: 18px; padding: 12px; border: 1px solid var(--line); border-radius: 6px; min-width: 0; }
.noc-topology-heading, .noc-topology-result { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 9px; }
.noc-topology-heading h4 { margin: 0; font-size: 14px; }
.noc-topology button { min-height: 36px; padding: 6px 10px; font-size: 12px; }
.noc-topology-result { margin-top: 12px; }
.noc-topology-result > div { min-width: 0; overflow-wrap: anywhere; }
.noc-topology-result strong { font-size: 13px; }
.noc-topology-note, .noc-topology-result p { margin: 7px 0 0; color: var(--sub); font-size: 12px; line-height: 1.6; }
.noc-topology > .form-error { margin-top: 12px; }
</style>
