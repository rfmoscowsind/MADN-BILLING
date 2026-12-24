<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { request } from './api';
import { displayTime } from './noc';

type FieldName = 'manufacturer' | 'model' | 'firmware' | 'uptime_seconds' | 'wan_mode' | 'wan_status';
type FieldQuality = 'fresh' | 'stale' | 'missing' | 'unsupported' | 'invalid' | 'unverified';
type CpeField = { value: string | number | null; observed_at: string | null; quality: FieldQuality };
type CpeSnapshot = {
    source: 'genieacs_cache'; read_at: string; last_inform_at: string | null;
    freshness: 'fresh' | 'stale' | 'unknown';
    state: 'observed' | 'stale' | 'unknown' | 'missing' | 'identity_mismatch';
    correlation: 'matched' | 'unknown' | 'mismatch';
    fields: Record<FieldName, CpeField>;
};
const props = defineProps<{
    organization: { id: number; permissions: string[] };
    nasId: string;
    bindingId: string;
    disabled: boolean;
}>();
const canRead = computed(() => ['telemetry.read', 'network.read', 'subscriptions.read']
    .every(permission => props.organization.permissions.includes(permission)));
const hasContext = computed(() => Boolean(props.nasId && props.bindingId));
const snapshot = ref<CpeSnapshot | null>(null);
const loading = ref(false);
const error = ref('');
let version = 0;
let disposed = false;
const contextKey = computed(() => [props.organization.id, props.nasId, props.bindingId,
    [...props.organization.permissions].sort().join(',')].join(':'));
const labels: Record<FieldName, string> = {
    manufacturer: 'Produsen', model: 'Model', firmware: 'Versi perangkat lunak',
    uptime_seconds: 'Waktu berjalan (laporan)', wan_mode: 'Mode WAN', wan_status: 'Status WAN (laporan)',
};
const qualityLabels: Record<FieldQuality, string> = {
    fresh: 'Segar saat dibaca', stale: 'Data lama', missing: 'Belum ada data',
    unsupported: 'Belum didukung', invalid: 'Nilai tidak valid', unverified: 'Belum terverifikasi',
};
const stateLabel = computed(() => {
    const row = snapshot.value;
    if (!row) return '';
    if (row.correlation === 'mismatch' || row.state === 'identity_mismatch') return 'Identitas perangkat tidak sesuai';
    if (row.state === 'missing') return 'Belum ada snapshot CPE';
    if (row.state === 'stale' || row.freshness === 'stale') return 'Snapshot CPE lama';
    if (row.correlation !== 'matched' || row.state === 'unknown') return 'Kondisi CPE belum diketahui';
    return 'Snapshot CPE tersedia';
});
const safeToDisplay = computed(() => snapshot.value?.correlation === 'matched'
    && snapshot.value.state !== 'identity_mismatch' && snapshot.value.state !== 'missing');
const fields = computed(() => (Object.keys(labels) as FieldName[]).map(name => ({
    name, label: labels[name],
    field: snapshot.value?.fields?.[name] ?? { value: null, observed_at: null, quality: 'missing' as FieldQuality },
})));

function valueLabel(name: FieldName, field: CpeField): string {
    if (!safeToDisplay.value || field.value === null || field.quality !== 'fresh') return '—';
    if (name === 'uptime_seconds') {
        if (typeof field.value !== 'number' || !Number.isSafeInteger(field.value) || field.value < 0) return '—';
        if (field.value < 60) return field.value + ' detik';
        const days = Math.floor(field.value / 86400);
        const hours = Math.floor(field.value % 86400 / 3600);
        const minutes = Math.floor(field.value % 3600 / 60);
        return (days ? days.toLocaleString('id-ID') + ' hari ' : '') + hours + ' jam ' + minutes + ' mnt';
    }
    if (name === 'wan_mode') return field.value === 'routed_pppoe' ? 'PPPoE routed' : field.value === 'bridge' ? 'Bridge' : '—';
    if (name === 'wan_status') {
        return field.value === 'connected' ? 'Terhubung' : field.value === 'disconnected' ? 'Terputus'
            : field.value === 'connecting' ? 'Sedang menghubungkan' : '—';
    }
    return typeof field.value === 'string' ? field.value : '—';
}
function clear(): void { version++; snapshot.value = null; error.value = ''; loading.value = false; }
async function load(): Promise<void> {
    if (!canRead.value || !hasContext.value || props.disabled || loading.value) return;
    clear();
    const activeVersion = version;
    const activeContext = contextKey.value;
    loading.value = true;
    try {
        const result = await request<CpeSnapshot>('/organizations/' + props.organization.id + '/noc/nas/'
            + encodeURIComponent(props.nasId) + '/bindings/' + encodeURIComponent(props.bindingId) + '/cpe');
        if (disposed || version !== activeVersion || contextKey.value !== activeContext || !canRead.value) return;
        if (!result || result.source !== 'genieacs_cache') throw new Error('Snapshot unavailable.');
        snapshot.value = result;
    } catch (reason) {
        if (disposed || version !== activeVersion || contextKey.value !== activeContext || !canRead.value) return;
        const message = reason instanceof Error ? reason.message : '';
        error.value = message === 'Access denied.' ? 'Akses pengamatan CPE tidak tersedia untuk akun ini.'
            : message === 'Not found.' ? 'Layanan atau identitas perangkat tidak tersedia. Pilih ulang layanan.'
                : 'Snapshot CPE belum dapat dibaca. Coba baca kembali.';
    } finally {
        if (!disposed && version === activeVersion && contextKey.value === activeContext) loading.value = false;
    }
}
watch(contextKey, () => { clear(); if (canRead.value && hasContext.value && !props.disabled) void load(); }, { immediate: true });
watch(() => props.disabled, disabled => {
    if (!disabled && canRead.value && hasContext.value && !snapshot.value && !error.value && !loading.value) void load();
});
onBeforeUnmount(() => { disposed = true; clear(); });
</script>

<template>
    <section class="cpe-panel" aria-labelledby="cpe-snapshot-heading" :aria-busy="loading">
        <div class="cpe-heading">
            <h4 id="cpe-snapshot-heading">Perangkat pelanggan · CPE</h4>
            <button type="button" class="secondary-button" :disabled="disabled || loading || !canRead || !hasContext" @click="load">Baca snapshot</button>
        </div>
        <p class="cpe-note">Data dari laporan ACS terakhir. Pembacaan ini tidak meminta laporan baru dari perangkat.</p>
        <p v-if="!canRead" role="alert" class="form-error">Akses pengamatan CPE tidak tersedia untuk akun ini.</p>
        <p v-else-if="!hasContext" class="cpe-empty">Pilih layanan untuk melihat snapshot perangkat.</p>
        <p v-else-if="loading" role="status" class="cpe-empty">Memuat snapshot perangkat…</p>
        <p v-else-if="error" role="alert" class="form-error">{{ error }}</p>
        <template v-else-if="snapshot">
            <div class="cpe-state" :class="safeToDisplay && snapshot.freshness === 'fresh' ? 'fresh' : 'uncertain'">
                <strong>{{ stateLabel }}</strong>
                <span>{{ snapshot.freshness === 'fresh' ? 'Inform segar saat dibaca' : snapshot.freshness === 'stale' ? 'Inform lama' : 'Waktu inform belum diketahui' }}</span>
            </div>
            <dl class="cpe-times">
                <div><dt>Snapshot dibaca</dt><dd>{{ displayTime(snapshot.read_at) }}</dd></div>
                <div><dt>Inform terakhir ke ACS</dt><dd>{{ displayTime(snapshot.last_inform_at) }}</dd></div>
            </dl>
            <p v-if="snapshot.correlation === 'mismatch' || snapshot.state === 'identity_mismatch'" class="cpe-message" role="status">Identitas pada snapshot tidak cocok dengan layanan ini. Nilai perangkat disembunyikan sampai keterkaitannya diperiksa.</p>
            <p v-else-if="snapshot.state === 'missing'" class="cpe-message">ACS belum memiliki snapshot untuk identitas layanan ini. Status perangkat belum diketahui.</p>
            <p v-else-if="!safeToDisplay" class="cpe-message">Kecocokan identitas belum dapat dipastikan. Nilai perangkat belum ditampilkan.</p>
            <dl v-else class="cpe-fields">
                <div v-for="item in fields" :key="item.name" :data-cpe-field="item.name">
                    <dt>{{ item.label }}</dt><dd>{{ valueLabel(item.name, item.field) }}</dd>
                    <p class="cpe-quality" :class="item.field.quality === 'fresh' ? 'fresh' : 'uncertain'">{{ qualityLabels[item.field.quality] ?? 'Belum diketahui' }}</p>
                    <p class="cpe-field-time">{{ item.field.observed_at ? displayTime(item.field.observed_at) : 'Waktu data belum tersedia' }}</p>
                </div>
            </dl>
            <p class="cpe-note">Waktu inform dan umur setiap nilai dapat berbeda. Snapshot lama atau data yang hilang tidak membuktikan perangkat offline.</p>
        </template>
        <p v-else class="cpe-empty">Baca snapshot untuk melihat laporan perangkat yang tersedia.</p>
    </section>
</template>

<style scoped>
.cpe-panel { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--line); font-size: 13px; }
.cpe-heading { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
.cpe-heading h4 { margin: 0; font-size: 15px; }
.cpe-heading button { min-height: 38px; padding: 6px 10px; font-size: 13px; }
.cpe-note { font-size: 12px; color: var(--sub); margin-top: 6px; }
.cpe-empty, .cpe-message, .cpe-panel > .form-error { margin-top: 12px; }
.cpe-state { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; border-left: 3px solid var(--warning); padding-left: 9px; margin-top: 14px; }
.cpe-state.fresh { border-color: var(--good); }
.cpe-state span { color: var(--sub); font-size: 12px; }
.cpe-times { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin: 12px 0; }
.cpe-times dt, .cpe-fields dt { color: var(--sub); font-size: 12px; }
.cpe-times dd { margin: 2px 0 0; font-variant-numeric: tabular-nums; }
.cpe-fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 12px 0; }
.cpe-fields > div { padding: 9px 0; border-top: 1px solid var(--line); min-width: 0; }
.cpe-fields dd { margin: 3px 0; font-size: 14px; font-weight: 600; overflow-wrap: anywhere; }
.cpe-quality { font-size: 11px; color: var(--sub); }
.cpe-quality.uncertain { color: var(--warning); }
.cpe-field-time { font-size: 11px; color: var(--sub); margin-top: 2px; }
@media (max-width: 560px) { .cpe-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); } .cpe-times { grid-template-columns: 1fr; } }
</style>
