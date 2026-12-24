<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ApiError, request } from './api';
import { displayTime } from './noc';
import {
    type TelemetryReason, type TelemetrySignal, type TelemetrySource, type TopologyDetail,
    type TopologyTelemetryCorrelation, type TopologyTelemetryPoll, type TopologyTelemetryService,
} from './topology';

const props = defineProps<{
    organization: { id: number; permissions: string[] }; detail: TopologyDetail;
    source: TelemetrySource; active: boolean; disabled: boolean; draftDirty: boolean; selectedComponent: string | null;
}>();
const emit = defineEmits<{ 'update:source': [value: TelemetrySource]; select: [component: string] }>();
const canRead = computed(() => ['network.read', 'subscriptions.read', 'telemetry.read']
    .every(permission => props.organization.permissions.includes(permission)));
const activeTopology = computed(() => props.detail.state === 'active');
const sourceLabel = computed(() => props.source === 'radius' ? 'RADIUS' : 'RouterOS');
const correlation = ref<TopologyTelemetryCorrelation | null>(null);
const loading = ref(false); const error = ref('');
const filter = ref<TelemetrySignal | 'all'>('all');
const services = computed(() => (correlation.value?.services ?? [])
    .filter(row => filter.value === 'all' || row.signal === filter.value));
const contextKey = computed(() => [props.organization.id, props.detail.id, props.detail.version,
    props.detail.state, props.source, [...props.organization.permissions].sort().join(',')].join(':'));
let version = 0; let disposed = false;
const signalLabels: Record<TelemetrySignal, string> = {
    session_observed: 'Sesi teramati', session_end_reported: 'Sesi selesai dilaporkan', unknown: 'Kondisi belum diketahui',
};
const reasonLabels: Record<TelemetryReason, string> = {
    session_observed: 'Sampel sesi tersedia dari sumber ini.',
    session_end_reported: 'RADIUS melaporkan sesi selesai.',
    inactive_service: 'Layanan tidak berstatus aktif secara administratif.',
    unbound_service: 'Belum ada ikatan identitas jaringan yang terkonfirmasi.',
    missing_poll: 'Belum ada pengamatan sumber.',
    stale_poll: 'Pengamatan sumber sudah lama.',
    incomplete_poll: 'Pengamatan sumber belum lengkap.',
    error_poll: 'Pengambilan data sumber gagal.',
    invalid_poll: 'Pengamatan sumber tidak valid.',
    missing_session_evidence: 'Belum ada bukti sesi yang dapat digunakan.',
    stale_session_evidence: 'Bukti sesi sudah lama.',
    invalid_session_evidence: 'Bukti sesi tidak valid.',
    pre_identity_evidence: 'Bukti mendahului versi atau identitas layanan ini.',
    conflicting_session_evidence: 'Laporan sumber berbeda; keadaan sesi belum pasti.',
    evidence_limit_exceeded: 'Riwayat sumber melebihi batas pembacaan; keadaan sesi belum pasti.',
};
const freshnessLabels: Record<TopologyTelemetryService['freshness'], string> = {
    fresh: 'Segar saat dimuat', stale: 'Data lama', missing: 'Belum ada data', invalid: 'Tidak dapat dinilai',
};
const qualityLabels: Record<TopologyTelemetryService['quality'], string> = {
    observed: 'Teramati', reported: 'Dilaporkan sumber', unknown: 'Belum pasti', conflict: 'Laporan berbeda',
};
const applicabilityLabels: Record<TopologyTelemetryService['applicability'], string> = {
    current: 'Identitas saat ini', unbound: 'Belum terikat', inactive: 'Layanan tidak aktif administratif',
};
const pollLabels: Record<TopologyTelemetryPoll['state'], string> = {
    missing: 'Belum ada pengamatan', complete: 'Pengamatan lengkap', partial: 'Pengamatan parsial', error: 'Pengambilan gagal',
};
const pollReasons: Record<TopologyTelemetryPoll['reason'], string> = {
    '': '', timeout: 'Batas waktu terlewati', unavailable: 'Sumber tidak tersedia', invalid: 'Data tidak valid', incomplete: 'Data belum lengkap',
};

function clear(): void { version++; correlation.value = null; loading.value = false; error.value = ''; }
function current(activeVersion: number, context: string): boolean {
    return !disposed && canRead.value && !props.disabled && activeTopology.value
        && version === activeVersion && contextKey.value === context;
}
function errorMessage(failure: unknown): string {
    if (failure instanceof ApiError) {
        if (failure.status === 401 || failure.status === 419) return 'Sesi kedaluwarsa. Muat ulang halaman untuk melanjutkan.';
        if (failure.status === 403) return 'Akses telemetri topologi tidak tersedia untuk akun ini.';
        if (failure.status === 404) return 'Topologi tidak tersedia dalam organisasi ini. Muat ulang daftar topologi.';
        if (failure.status === 409) return 'Versi topologi atau identitas layanan berubah. Muat ulang versi tersimpan, lalu perbarui telemetri.';
        if (failure.status === 429) return 'Batas pembacaan tercapai. Tunggu sebentar sebelum memperbarui telemetri.';
        if (failure.status === 503) return 'Sumber telemetri belum dapat dibaca. Kondisi layanan belum diketahui.';
    }
    return 'Telemetri belum dapat dimuat. Perbarui kembali untuk membaca bukti saat ini.';
}
async function load(): Promise<void> {
    if (!canRead.value || !activeTopology.value || props.disabled || loading.value || !props.active) return;
    clear();
    const activeVersion = version; const context = contextKey.value;
    loading.value = true;
    try {
        const result = await request<TopologyTelemetryCorrelation>('/organizations/' + props.organization.id
            + '/network/topologies/' + encodeURIComponent(props.detail.id) + '/telemetry-correlation?source=' + props.source);
        if (!current(activeVersion, context)) return;
        if (!result) throw new Error('Telemetry unavailable.');
        if (result.topology_id !== props.detail.id || result.version !== props.detail.version || result.source !== props.source) {
            throw new ApiError(409, 'Topology observation context changed.');
        }
        correlation.value = result;
    } catch (failure) {
        if (current(activeVersion, context)) { correlation.value = null; error.value = errorMessage(failure); }
    } finally { if (current(activeVersion, context)) loading.value = false; }
}
function changeSource(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;
    if (value === 'radius' || value === 'routeros') emit('update:source', value);
}
function componentLabel(id: string): string {
    const node = props.detail.document.nodes.find(row => row.id === id);
    return node ? node.label + ' · ' + node.id : id;
}
function serviceLabel(id: string): string {
    const service = props.detail.services.find(row => row.subscription_id === id);
    return service ? service.product_name + ' · ' + id : id;
}
function select(component: string): void {
    if (!props.disabled && !props.draftDirty && props.detail.document.nodes.some(row => row.id === component)) emit('select', component);
}
watch(contextKey, () => { clear(); filter.value = 'all'; if (props.active) void load(); }, { immediate: true });
watch(() => props.active, active => { if (active && !correlation.value && !error.value && !loading.value) void load(); });
watch(() => props.disabled, disabled => {
    if (disabled) clear();
    else if (props.active && !correlation.value && !error.value && !loading.value) void load();
});
onBeforeUnmount(() => { disposed = true; clear(); });
</script>

<template>
    <section class="topology-telemetry" data-test="topology-telemetry" aria-labelledby="gis-telemetry-heading" :aria-busy="loading">
        <div class="telemetry-heading">
            <div><h4 id="gis-telemetry-heading">Telemetri pada topologi</h4><p>Pengamatan sesi {{ sourceLabel }} · topologi tersimpan versi {{ detail.version }}.</p></div>
            <button type="button" class="secondary-button" data-test="telemetry-refresh" :disabled="disabled || loading || !canRead || !activeTopology" @click="load">{{ loading ? 'Memuat telemetri…' : 'Perbarui telemetri' }}</button>
        </div>
        <label class="telemetry-source">Sumber sesi<select :value="source" aria-label="Sumber telemetri topologi" data-test="telemetry-source" :disabled="disabled || !canRead || !activeTopology" @change="changeSource"><option value="radius">RADIUS</option><option value="routeros">RouterOS</option></select></label>
        <p class="telemetry-note">Sesi teramati dan laporan sesi selesai membantu pemeriksaan. Keduanya tidak memastikan koneksi saat ini atau lokasi gangguan fisik. Data yang hilang tetap belum diketahui.</p>
        <p v-if="draftDirty" class="telemetry-warning" data-test="telemetry-draft-warning">Ada perubahan topologi yang belum disimpan. Bukti memakai versi {{ detail.version }}; simpan atau muat ulang sebelum memilih jalur pada denah.</p>
        <p v-if="!canRead" role="alert" class="form-error">Akses ini memerlukan izin jaringan, layanan, dan telemetri.</p>
        <p v-else-if="!activeTopology" class="telemetry-empty">Topologi arsip tidak dinilai sebagai keadaan saat ini.</p>
        <p v-else-if="loading" role="status" class="telemetry-empty">Memuat pengamatan {{ sourceLabel }} dan pemetaan layanan…</p>
        <p v-else-if="error" role="alert" class="form-error" data-test="telemetry-error">{{ error }}</p>
        <template v-else-if="correlation">
            <p class="telemetry-note" data-test="telemetry-context">Dihitung {{ displayTime(correlation.as_of) }} · batas kesegaran {{ correlation.freshness_seconds / 60 }} menit · jendela laporan bersama {{ correlation.coincidence_seconds / 60 }} menit. Perbarui untuk membaca keadaan berikutnya.</p>
            <dl class="telemetry-counts" data-test="telemetry-counts">
                <div><dt>Layanan dipetakan</dt><dd>{{ correlation.counts.mapped_services }}</dd></div>
                <div><dt>Sesi teramati</dt><dd>{{ correlation.counts.session_observed_services }}</dd></div>
                <div><dt>Sesi selesai dilaporkan</dt><dd>{{ correlation.counts.session_end_reported_services }}</dd></div>
                <div><dt>Kondisi belum diketahui</dt><dd>{{ correlation.counts.unknown_services }}</dd></div>
            </dl>
            <p class="telemetry-note">{{ correlation.counts.active_services }} layanan berstatus aktif administratif · {{ correlation.counts.queried_services }} memiliki identitas terkonfirmasi yang dibaca. Jumlah ini bukan jumlah pelanggan online.</p>
            <p v-if="!correlation.counts.mapped_services" class="telemetry-empty" data-test="telemetry-unmapped">Belum ada layanan yang dipetakan ke terminal pada topologi ini.</p>

            <details v-if="correlation.polls.length" class="telemetry-details" data-test="telemetry-polls">
                <summary>Pengamatan sumber · {{ sourceLabel }} ({{ correlation.polls.length }} NAS)</summary>
                <div class="telemetry-table" tabindex="0" aria-label="Kualitas pengamatan sumber telemetri">
                    <table><thead><tr><th scope="col">NAS</th><th scope="col">Pengamatan</th><th scope="col">Waktu</th><th scope="col">Baris sumber</th></tr></thead><tbody>
                        <tr v-for="poll in correlation.polls" :key="poll.nas_id"><td>{{ poll.nas_id }}</td><td><strong>{{ pollLabels[poll.state] }}</strong><small>{{ freshnessLabels[poll.freshness] }}</small><small v-if="poll.reason">{{ pollReasons[poll.reason] }}</small></td><td>{{ displayTime(poll.observed_at) }}<small>Diterima {{ displayTime(poll.received_at) }}</small></td><td>{{ poll.reported_rows === null ? 'Belum diketahui' : poll.reported_rows.toLocaleString('id-ID') }}</td></tr>
                    </tbody></table>
                </div>
                <p class="telemetry-note">Baris sumber menunjukkan isi pengamatan. Pengamatan lengkap maupun jumlah baris tidak memastikan pelanggan online.</p>
            </details>

            <section class="telemetry-indications" aria-labelledby="telemetry-indications-heading">
                <h5 id="telemetry-indications-heading">Indikasi dari telemetri sesi</h5>
                <p v-if="source === 'routeros'" class="telemetry-note">RouterOS menyediakan sampel sesi. Laporan sesi selesai tersedia dari RADIUS; tidak dibuat dari ketidakhadiran sampel RouterOS.</p>
                <p v-if="!correlation.candidates.length" class="telemetry-empty" data-test="telemetry-no-candidates">Belum ada indikasi yang memenuhi bukti dari sumber ini. Ini tidak memastikan seluruh jaringan normal.</p>
                <p v-if="correlation.candidates_truncated" class="telemetry-warning">Menampilkan {{ correlation.candidates.length }} dari {{ correlation.candidate_count }} indikasi. Periksa bukti layanan untuk cakupan lainnya.</p>
                <article v-for="candidate in correlation.candidates" :key="candidate.id" class="telemetry-candidate" data-test="telemetry-candidate" :data-component-id="candidate.component_id" :data-kind="candidate.kind">
                    <div class="telemetry-heading"><div><strong>{{ candidate.kind === 'shared_session_end_indication' ? 'Laporan sesi selesai pada jalur bersama' : 'Laporan sesi selesai pada terminal' }}</strong><p>{{ componentLabel(candidate.component_id) }}</p></div><button type="button" class="secondary-button" data-test="telemetry-select-candidate" :disabled="disabled || draftDirty" :aria-pressed="selectedComponent === candidate.component_id" :aria-label="'Pilih jalur telemetri ' + componentLabel(candidate.component_id)" @click="select(candidate.component_id)">Pilih pada denah</button></div>
                    <p class="telemetry-note">{{ displayTime(candidate.first_observed_at) }} sampai {{ displayTime(candidate.last_observed_at) }} · sumber {{ sourceLabel }}. Kesimpulan berupa indikasi yang perlu diperiksa.</p>
                    <p class="telemetry-breakdown">{{ candidate.mapped_service_ids.length }} layanan aktif terpetakan · {{ candidate.reported_service_ids.length }} sesi selesai dilaporkan · {{ candidate.observed_service_ids.length }} sesi teramati · {{ candidate.unknown_service_ids.length }} belum diketahui.</p>
                    <details class="telemetry-details"><summary>Layanan dan bukti pendukung</summary><div class="telemetry-groups">
                        <section><h6>Sesi selesai dilaporkan</h6><ul v-if="candidate.reported_service_ids.length"><li v-for="id in candidate.reported_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Belum ada.</p></section>
                        <section><h6>Sesi teramati · bukti pembanding</h6><ul v-if="candidate.observed_service_ids.length"><li v-for="id in candidate.observed_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Belum ada.</p></section>
                        <section><h6>Kondisi belum diketahui</h6><ul v-if="candidate.unknown_service_ids.length"><li v-for="id in candidate.unknown_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Tidak ada.</p></section>
                    </div><p class="telemetry-ids">ID bukti: {{ candidate.evidence_ids.join(', ') }}</p></details>
                </article>
            </section>

            <details v-if="correlation.services.length" class="telemetry-details" data-test="telemetry-services">
                <summary>Bukti per layanan ({{ correlation.services.length }})</summary>
                <label class="telemetry-source">Tampilkan<select v-model="filter" aria-label="Filter bukti telemetri"><option value="all">Semua layanan</option><option value="session_observed">Sesi teramati</option><option value="session_end_reported">Sesi selesai dilaporkan</option><option value="unknown">Kondisi belum diketahui</option></select></label>
                <p v-if="!services.length" class="telemetry-empty">Tidak ada layanan pada pilihan ini.</p>
                <div v-else class="telemetry-table" tabindex="0" aria-label="Bukti sesi pada layanan yang dipetakan">
                    <table><thead><tr><th scope="col">Terminal / layanan</th><th scope="col">Bukti sesi</th><th scope="col">Waktu / sumber</th></tr></thead><tbody>
                        <tr v-for="service in services" :key="service.subscription_id" data-test="telemetry-service" :data-service-id="service.subscription_id" :data-signal="service.signal" :class="{ selected: selectedComponent === service.component_id }">
                            <td><button type="button" class="secondary-button" :disabled="disabled || draftDirty" :aria-label="'Pilih terminal telemetri ' + componentLabel(service.component_id)" @click="select(service.component_id)">{{ componentLabel(service.component_id) }}</button><small>{{ serviceLabel(service.subscription_id) }}</small><small>{{ applicabilityLabels[service.applicability] }}</small></td>
                            <td><strong :class="'telemetry-signal ' + service.signal">{{ signalLabels[service.signal] }}</strong><p>{{ reasonLabels[service.reason] }}</p><small>{{ qualityLabels[service.quality] }} · {{ freshnessLabels[service.freshness] }}</small><small v-if="service.terminate_cause">Alasan dari sumber: {{ service.terminate_cause }}</small></td>
                            <td>{{ displayTime(service.observed_at) }}<small>Diterima {{ displayTime(service.received_at) }}</small><small>{{ sourceLabel }} · NAS {{ service.nas_id ?? 'belum terikat' }}</small><details v-if="service.evidence_id" class="telemetry-details"><summary>ID bukti</summary><p class="telemetry-ids">{{ service.evidence_id }}</p></details></td>
                        </tr>
                    </tbody></table>
                </div>
            </details>
        </template>
    </section>
</template>

<style scoped>
.topology-telemetry { min-width: 0; font-size: 13px; }
.telemetry-heading { display: flex; align-items: start; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
.telemetry-heading h4, .telemetry-heading p { margin: 0 0 5px; }
.telemetry-heading p, .telemetry-note, .telemetry-empty { color: var(--sub); font-size: 12px; line-height: 1.6; }
.topology-telemetry button { min-height: 36px; padding: 6px 10px; font-size: 12px; }
.telemetry-source { display: grid; gap: 4px; font-size: 12px; font-weight: 600; max-width: 300px; margin: 12px 0; }
.telemetry-source select { width: 100%; min-width: 0; min-height: 39px; border: 1px solid #81968d; border-radius: 6px; padding: 7px 9px; background: var(--surface); color: var(--ink); font: inherit; }
.telemetry-source select:focus-visible, .telemetry-table:focus-visible, .telemetry-details > summary:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
.telemetry-note, .telemetry-empty, .telemetry-warning { margin: 10px 0; }
.telemetry-warning { border-left: 3px solid #ac7a24; padding-left: 9px; color: var(--warning); font-size: 12px; line-height: 1.6; }
.telemetry-counts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 14px 0; }
.telemetry-counts dt { color: var(--sub); font-size: 12px; line-height: 1.5; }
.telemetry-counts dd { margin: 4px 0 0; font-size: 18px; font-weight: 650; font-variant-numeric: tabular-nums; }
.telemetry-details { margin: 12px 0; min-width: 0; }
.telemetry-details > summary { cursor: pointer; padding: 6px 0; color: var(--accent); font-weight: 600; font-size: 12px; }
.telemetry-indications { border-top: 1px solid var(--line); margin-top: 14px; padding-top: 12px; }
.telemetry-indications h5 { margin: 0 0 10px; font-size: 14px; }
.telemetry-candidate { margin: 10px 0; border: 1px solid var(--line); border-left: 3px solid #ac7a24; border-radius: 6px; padding: 12px; }
.telemetry-breakdown { font-size: 12px; line-height: 1.6; }
.telemetry-groups { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.telemetry-groups h6 { margin: 8px 0; font-size: 12px; }
.telemetry-groups ul { margin: 5px 0; padding-left: 17px; }
.telemetry-groups li, .telemetry-groups p { font-size: 12px; line-height: 1.6; overflow-wrap: anywhere; }
.telemetry-ids { font-size: 11px; color: var(--sub); overflow-wrap: anywhere; }
.telemetry-table { overflow-x: auto; min-width: 0; max-width: 100%; margin: 10px 0; }
.telemetry-table table { border-collapse: collapse; text-align: left; width: 100%; font-size: 12px; }
.telemetry-table th, .telemetry-table td { border-bottom: 1px solid var(--line); padding: 9px; vertical-align: top; }
.telemetry-table th { color: var(--sub); background: var(--soft); font-weight: 600; }
.telemetry-table td { min-width: 145px; max-width: 320px; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
.telemetry-table td p { margin: 6px 0; line-height: 1.6; }
.telemetry-table small { display: block; margin-top: 5px; color: var(--sub); font-size: 11px; line-height: 1.5; }
.telemetry-table tr.selected { background: var(--soft); }
.telemetry-signal.session_observed { color: var(--accent); }
.telemetry-signal.session_end_reported, .telemetry-signal.unknown { color: var(--warning); }
@media (max-width: 540px) { .telemetry-counts { grid-template-columns: repeat(2, minmax(0, 1fr)); } .telemetry-groups { grid-template-columns: 1fr; gap: 3px; } .telemetry-candidate { padding: 10px; } .telemetry-source { max-width: none; } }
</style>
