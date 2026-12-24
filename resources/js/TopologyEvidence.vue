<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { request } from './api';
import { displayTopologyTime, nodePorts, numeric, type FieldStatus, type FieldQuality, type FieldApplicability, type NumericInput, type ObservationPage, type TopologyCorrelation, type TopologyDetail, type TopologyIndication, type TopologyObservation } from './topology';

const props = defineProps<{ organization: { id: number; permissions: string[] }; detail: TopologyDetail; disabled: boolean; draftDirty: boolean; selectedComponent: string | null }>();
const emit = defineEmits<{ select: [component: string]; busy: [value: boolean] }>();
const canRead = computed(() => ['network.read', 'subscriptions.read', 'telemetry.read'].every(permission => props.organization.permissions.includes(permission)));
const canWrite = computed(() => canRead.value && props.organization.permissions.includes('network.manage') && props.detail.state === 'active');
const base = computed(() => '/organizations/' + props.organization.id + '/network/topologies/' + props.detail.id);
const observations = ref<ObservationPage | null>(null); const correlation = ref<TopologyCorrelation | null>(null);
const observationLoading = ref(false); const correlationLoading = ref(false); const saving = ref(false);
const observationError = ref(''); const correlationError = ref(''); const formError = ref(''); const notice = ref('');
const observationPage = ref(1);
const componentId = ref(''); const kind = ref<'status' | 'opm'>('status'); const status = ref<FieldStatus>('unknown');
const observedAt = ref(''); const note = ref('');
const measurementPoint = ref<'input' | 'output'>('input'); const port = ref('');
const direction = ref<'downstream' | 'upstream'>('downstream');
const wavelength = ref<NumericInput>(''); const received = ref<NumericInput>('');
const form = ref<HTMLFormElement | null>(null);
defineExpose({ hasDraftChanges: () => note.value.trim() !== '' || wavelength.value !== '' || received.value !== '' || status.value !== 'unknown' });
const component = computed(() => props.detail.document.nodes.find(node => node.id === componentId.value));
const outputs = computed(() => nodePorts(component.value));
const busy = computed(() => props.disabled || saving.value);
const disabledForm = computed(() => busy.value || !canWrite.value || props.draftDirty);
let epoch = 0; let observationVersion = 0; let correlationVersion = 0; let disposed = false;
let serverTime = 0; let clientTime = 0; let submissionId = ''; let submissionContents = '';
const statusLabels: Record<FieldStatus, string> = { normal: 'Normal dilaporkan', fault: 'Gangguan dilaporkan', los: 'LOS dilaporkan', unknown: 'Tidak diketahui' };
const qualityLabels: Record<FieldQuality, string> = { fresh: 'Segar saat dimuat', stale: 'Kedaluwarsa', invalid: 'Waktu tidak valid' };
const indicationLabels: Record<TopologyIndication['kind'], string> = { reported_component_fault: 'Laporan gangguan komponen', shared_path_indication: 'Indikasi jalur bersama', terminal_report: 'Laporan terminal' };
function context(): string { return epoch + ':' + props.organization.id + ':' + props.detail.id + ':' + props.detail.version; }
function current(value: string): boolean { return !disposed && canRead.value && value === context(); }
function message(failure: unknown): string { return failure instanceof Error ? failure.message : 'Permintaan belum dapat diselesaikan.'; }
function rememberTime(value: string): void { const parsed = new Date(value).getTime(); if (Number.isFinite(parsed) && parsed >= serverTime) { serverTime = parsed; clientTime = performance.now(); } }
function useCurrentTime(): void {
    const now = serverTime ? serverTime + performance.now() - clientTime : Date.now();
    observedAt.value = new Date(now + 7 * 60 * 60 * 1000).toISOString().slice(0, -1);
}
function normalizePoint(): void {
    if (component.value?.kind === 'root') measurementPoint.value = 'output';
    else if (component.value?.kind === 'terminal') measurementPoint.value = 'input';
    if (measurementPoint.value === 'input') port.value = '';
    else if (!outputs.value.includes(port.value)) port.value = outputs.value[0] ?? '';
}
watch([componentId, measurementPoint], normalizePoint);
watch([componentId, measurementPoint, port, direction, wavelength], () => { received.value = ''; });
watch(() => props.selectedComponent, value => {
    if (value && props.detail.document.nodes.some(node => node.id === value)) componentId.value = value;
});
watch(saving, value => emit('busy', value));
function reset(): void {
    epoch++; observationVersion++; correlationVersion++;
    observations.value = null; correlation.value = null; observationLoading.value = false; correlationLoading.value = false;
    observationError.value = ''; correlationError.value = ''; formError.value = ''; notice.value = ''; observationPage.value = 1;
    saving.value = false; componentId.value = props.detail.document.nodes.some(node => node.id === props.selectedComponent) ? props.selectedComponent! : props.detail.document.root;
    kind.value = 'status'; status.value = 'unknown'; note.value = ''; wavelength.value = ''; received.value = '';
    direction.value = 'downstream'; measurementPoint.value = 'input'; port.value = ''; observedAt.value = '';
    serverTime = 0; clientTime = 0; submissionId = ''; submissionContents = ''; normalizePoint();
    if (canRead.value) void refresh();
}
watch(() => props.organization.id + ':' + props.detail.id + ':' + props.detail.version + ':' + props.detail.state + ':' + [...props.organization.permissions].sort().join(','), reset, { immediate: true });
onBeforeUnmount(() => { disposed = true; epoch++; observationVersion++; correlationVersion++; emit('busy', false); });

async function loadObservations(cursor: string | null = null): Promise<void> {
    if (!canRead.value) return;
    const active = context(); const version = ++observationVersion; observationLoading.value = true; observationError.value = '';
    try {
        const result = await request<ObservationPage>(base.value + '/observations' + (cursor ? '?cursor=' + encodeURIComponent(cursor) : ''));
        if (!current(active) || version !== observationVersion) return;
        if (!result || result.version !== props.detail.version) throw new Error('Versi topologi berubah. Muat ulang topologi untuk membaca bukti yang sesuai.');
        observations.value = result; observationPage.value = cursor ? observationPage.value + 1 : 1;
        if (!cursor) rememberTime(result.as_of);
        if (!observedAt.value) useCurrentTime();
    } catch (failure) { if (current(active) && version === observationVersion) observationError.value = message(failure); }
    finally { if (current(active) && version === observationVersion) observationLoading.value = false; }
}
async function loadCorrelation(): Promise<void> {
    if (!canRead.value) return;
    const active = context(); const version = ++correlationVersion; correlationLoading.value = true; correlationError.value = '';
    try {
        const result = await request<TopologyCorrelation>(base.value + '/correlation');
        if (!current(active) || version !== correlationVersion) return;
        if (!result || result.version !== props.detail.version) throw new Error('Versi topologi berubah. Muat ulang topologi untuk membaca indikasi yang sesuai.');
        correlation.value = result; rememberTime(result.as_of); if (!observedAt.value) useCurrentTime();
    } catch (failure) { if (current(active) && version === correlationVersion) correlationError.value = message(failure); }
    finally { if (current(active) && version === correlationVersion) correlationLoading.value = false; }
}
async function refresh(): Promise<void> { await Promise.allSettled([loadObservations(), loadCorrelation()]); }
function select(value: string): void { componentId.value = value; emit('select', value); }
function componentLabel(id: string): string { const node = props.detail.document.nodes.find(row => row.id === id); return node ? node.label + ' · ' + node.id : id; }
function serviceLabel(id: string): string { const service = props.detail.services.find(row => row.subscription_id === id); return service ? service.product_name + ' · ' + id : id; }
function applicabilityLabel(value: FieldApplicability): string { return value === 'current' ? 'Identitas masih sesuai' : 'Identitas berubah; atribusi dikecualikan'; }
function measurementLabel(row: TopologyObservation): string {
    if (row.kind === 'status') return row.status ? statusLabels[row.status] : 'Status tidak tersedia';
    const reading = row.measurement;
    return reading ? reading.received_dbm + ' dBm · ' + reading.wavelength_nm + ' nm · ' + reading.direction + ' · ' + reading.point + (reading.port ? ' ' + reading.port : '') : 'Pembacaan tidak tersedia';
}
async function save(): Promise<void> {
    if (disabledForm.value || !form.value?.reportValidity()) return;
    if (!note.value.trim()) { formError.value = 'Isi catatan pemeriksaan lapangan.'; return; }
    const time = new Date(observedAt.value + '+07:00');
    if (!observedAt.value || Number.isNaN(time.getTime())) { formError.value = 'Isi waktu pengamatan dalam WIB.'; return; }
    if (kind.value === 'opm' && (numeric(wavelength.value) === null || numeric(received.value) === null)) { formError.value = 'Isi panjang gelombang dan pembacaan OPM beserta satuan yang ditampilkan.'; return; }
    const contents = {
        expected_version: props.detail.version, component_id: componentId.value, kind: kind.value,
        observed_at: time.toISOString(), note: note.value.trim(),
        ...(kind.value === 'status' ? { status: status.value } : { measurement: {
            point: measurementPoint.value, port: measurementPoint.value === 'output' ? port.value : null,
            direction: direction.value, wavelength_nm: wavelength.value, received_dbm: received.value,
        } }),
    };
    const encoded = JSON.stringify(contents);
    if (!submissionId || encoded !== submissionContents) { submissionId = crypto.randomUUID(); submissionContents = encoded; }
    const active = context(); saving.value = true; formError.value = ''; notice.value = '';
    try {
        const result = await request<TopologyObservation>(base.value + '/observations', 'POST', { request_id: submissionId, ...contents });
        if (!current(active)) return;
        if (!result) throw new Error('Hasil pencatatan belum tersedia. Muat ulang bukti sebelum mencoba lagi.');
        notice.value = 'Laporan manual tercatat pada versi ' + result.version + ' · ' + displayTopologyTime(result.recorded_at) + '.';
        submissionId = ''; submissionContents = ''; note.value = ''; wavelength.value = ''; received.value = ''; status.value = 'unknown';
        await refresh(); if (current(active)) useCurrentTime();
    } catch (failure) { if (current(active)) formError.value = message(failure) + ' Isian tetap tersedia; periksa versi topologi dan waktu pengamatan.'; }
    finally { if (current(active)) saving.value = false; }
}
</script>

<template>
    <section class="field-evidence" aria-label="Bukti lapangan dan indikasi gangguan">
        <div class="evidence-heading"><div><h4>Bukti lapangan & indikasi</h4><p>Laporan operator untuk topologi tersimpan versi {{ detail.version }}. Sumber: laporan lapangan manual.</p></div><button type="button" class="secondary-button" :disabled="busy || observationLoading || correlationLoading" @click="refresh">{{ observationLoading || correlationLoading ? 'Memuat bukti…' : 'Muat ulang bukti' }}</button></div>
        <p class="evidence-explanation">Status dan OPM dicatat oleh operator. Tidak ada pembacaan perangkat langsung. Indikasi jalur membantu pemeriksaan; layanan tanpa laporan tetap berstatus belum diamati.</p>
        <p v-if="draftDirty" class="evidence-warning">Ada perubahan topologi yang belum disimpan. Bukti di bawah tetap milik versi {{ detail.version }}; simpan atau muat ulang topologi sebelum mencatat laporan baru.</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="formError" role="alert" class="form-error">{{ formError }}</p>
        <form v-if="canWrite" ref="form" class="evidence-form" @submit.prevent="save">
            <h5>Catat pemeriksaan</h5>
            <fieldset :disabled="disabledForm">
                <div class="evidence-grid">
                    <label>Komponen diperiksa<select v-model="componentId" required @change="emit('select', componentId)"><option v-for="node in detail.document.nodes" :key="node.id" :value="node.id">{{ node.label }} · {{ node.id }}</option></select></label>
                    <label>Jenis laporan<select v-model="kind"><option value="status">Status lapangan</option><option value="opm">Pengukuran OPM</option></select></label>
                    <label>Waktu pengamatan (WIB)<input v-model="observedAt" type="datetime-local" step="0.001" required></label>
                    <div class="evidence-time"><button type="button" class="secondary-button" @click="useCurrentTime">Isi waktu sekarang</button><span>Catat waktu pemeriksaan, setelah versi topologi dan pemetaan ini dibuat.</span></div>
                    <label v-if="kind === 'status'">Hasil pemeriksaan<select v-model="status"><option value="unknown">Tidak diketahui</option><option value="normal">Normal dilaporkan</option><option value="fault">Gangguan dilaporkan</option><option value="los">LOS dilaporkan</option></select></label>
                    <template v-else>
                        <label>Titik ukur<select v-model="measurementPoint"><option value="input" :disabled="component?.kind === 'root'">Input komponen</option><option value="output" :disabled="component?.kind === 'terminal'">Output komponen</option></select></label>
                        <label v-if="measurementPoint === 'output'">Port output<select v-model="port" required><option v-for="value in outputs" :key="value" :value="value">{{ value }}</option></select></label>
                        <label>Arah kanal<select v-model="direction"><option value="downstream">Downstream</option><option value="upstream">Upstream</option></select></label>
                        <label>Panjang gelombang (nm)<input v-model.number="wavelength" type="number" min="400" max="2000" step="1" required inputmode="numeric"></label>
                        <label>Pembacaan OPM (dBm)<input v-model.number="received" type="number" min="-100" max="50" step="any" required inputmode="decimal"></label>
                    </template>
                    <label class="evidence-wide">Catatan pemeriksaan<textarea v-model="note" rows="2" required maxlength="500" placeholder="Temuan dan lokasi pemeriksaan"></textarea></label>
                </div>
                <p v-if="kind === 'opm'" class="evidence-explanation">Pembacaan OPM disimpan sebagai bukti pengukuran. Nilai ini tidak otomatis menyatakan gangguan atau mengisi simulasi optik.</p>
                <button type="submit">{{ saving ? 'Mencatat…' : 'Simpan laporan manual' }}</button>
            </fieldset>
        </form>
        <p v-else class="evidence-explanation">{{ detail.state === 'archived' ? 'Topologi arsip dapat dibaca; pencatatan laporan baru ditutup.' : 'Akses ini dapat membaca bukti. Pencatatan memerlukan hak mengelola jaringan.' }}</p>

        <div class="evidence-correlation">
            <h5>Indikasi dari laporan</h5>
            <p v-if="correlationError" role="alert" class="form-error">{{ correlationError }} {{ correlation ? 'Data sebelumnya tetap ditampilkan sesuai waktu pemuatannya.' : '' }}</p>
            <p v-if="correlationLoading" role="status" class="evidence-explanation">Memuat indikasi…</p>
            <template v-if="correlation">
                <p class="evidence-explanation">Dihitung {{ displayTopologyTime(correlation.as_of) }} · batas kesegaran {{ correlation.freshness_seconds / 60 }} menit · jendela laporan bersama {{ correlation.coincidence_seconds / 60 }} menit. Jumlah layanan memakai status administratif aktif dan identitas pemetaan yang masih sesuai.</p>
                <dl class="evidence-counts"><div><dt>Layanan dipetakan</dt><dd>{{ correlation.counts.mapped_services }}</dd></div><div><dt>Gangguan dilaporkan</dt><dd>{{ correlation.counts.reported_services }}</dd></div><div><dt>Normal dilaporkan</dt><dd>{{ correlation.counts.normal_services }}</dd></div><div><dt>Belum diamati</dt><dd>{{ correlation.counts.unobserved_services }}</dd></div></dl>
                <p class="evidence-explanation">Status segar {{ correlation.counts.fresh_statuses }} · kedaluwarsa {{ correlation.counts.stale_statuses }} · identitas berubah {{ correlation.counts.inapplicable_statuses }}.</p>
                <p v-if="!correlation.candidates.length" class="evidence-empty">Belum ada indikasi yang memenuhi bukti dan batas waktu. Ini tidak memastikan seluruh jaringan normal.</p>
                <p v-if="correlation.candidates_truncated" class="evidence-warning">Menampilkan {{ correlation.candidates.length }} dari {{ correlation.candidate_count }} indikasi. Periksa laporan komponen untuk cakupan lainnya.</p>
                <article v-for="candidate in correlation.candidates" :key="candidate.id" class="evidence-candidate">
                    <div class="evidence-heading"><div><strong>{{ indicationLabels[candidate.kind] }}</strong><p>{{ componentLabel(candidate.component_id) }}</p></div><button type="button" class="secondary-button" :disabled="busy" @click="select(candidate.component_id)">Pilih komponen</button></div>
                    <p class="evidence-explanation">{{ displayTopologyTime(candidate.first_observed_at) }} sampai {{ displayTopologyTime(candidate.last_observed_at) }}. Kesimpulan: indikasi yang perlu diperiksa.</p>
                    <p v-if="candidate.kind === 'reported_component_fault'" class="evidence-explanation">Laporan pada komponen menunjukkan potensi dampak jalur turunannya. Jumlah terpetakan tidak menyatakan semua layanan mengalami gangguan.</p>
                    <p class="evidence-breakdown">Terpetakan {{ candidate.mapped_service_ids.length }} · gangguan dilaporkan {{ candidate.reported_service_ids.length }} · normal dilaporkan {{ candidate.normal_service_ids.length }} · belum diamati {{ candidate.unobserved_service_ids.length }}</p>
                    <details><summary>Layanan dan bukti pendukung</summary><div class="evidence-service-groups"><section><h6>Gangguan dilaporkan</h6><ul v-if="candidate.reported_service_ids.length"><li v-for="id in candidate.reported_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Belum ada laporan terminal.</p></section><section><h6>Normal dilaporkan (bukti pembanding)</h6><ul v-if="candidate.normal_service_ids.length"><li v-for="id in candidate.normal_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Belum ada laporan normal.</p></section><section><h6>Belum diamati</h6><ul v-if="candidate.unobserved_service_ids.length"><li v-for="id in candidate.unobserved_service_ids" :key="id">{{ serviceLabel(id) }}</li></ul><p v-else>Tidak ada.</p></section></div><p class="evidence-ids">ID bukti: {{ candidate.evidence_ids.join(', ') }}</p></details>
                </article>
                <details v-if="correlation.latest_statuses.length" class="evidence-statuses"><summary>Status manual terakhir per komponen ({{ correlation.latest_statuses.length }})</summary><div class="evidence-table"><table><thead><tr><th>Komponen</th><th>Laporan terakhir</th><th>Waktu & kualitas</th></tr></thead><tbody><tr v-for="row in correlation.latest_statuses" :key="row.component_id"><td><button type="button" class="secondary-button" :disabled="busy" @click="select(row.component_id)">{{ componentLabel(row.component_id) }}</button></td><td>{{ row.status ? statusLabels[row.status] : 'Tidak ada status' }}</td><td>{{ displayTopologyTime(row.observed_at) }}<small>{{ qualityLabels[row.freshness] }} · {{ applicabilityLabel(row.applicability) }}</small></td></tr></tbody></table></div><p class="evidence-explanation">Laporan terbaru yang tidak diketahui atau tidak berlaku menutup laporan sebelumnya. Riwayat OPM tidak dipakai untuk menyimpulkan gangguan.</p></details>
            </template>
        </div>

        <div class="evidence-history">
            <div class="evidence-heading"><h5>Catatan lapangan versi {{ detail.version }}</h5><button type="button" class="secondary-button" :disabled="busy || observationLoading" @click="loadObservations()">Catatan terbaru</button></div>
            <p v-if="observationError" role="alert" class="form-error">{{ observationError }} {{ observations ? 'Halaman sebelumnya tetap ditampilkan.' : '' }}</p>
            <p v-if="observationLoading" role="status" class="evidence-explanation">Memuat catatan…</p>
            <template v-if="observations">
                <p class="evidence-explanation">Halaman {{ observationPage }} · {{ observations.items.length }} catatan · dimuat {{ displayTopologyTime(observations.as_of) }}. Catatan berlaku untuk versi ini; perubahan topologi memulai bukti versi baru.</p>
                <p v-if="!observations.items.length" class="evidence-empty">Belum ada laporan manual pada versi ini.</p>
                <div v-else class="evidence-table"><table><thead><tr><th>Komponen & hasil</th><th>Waktu & kualitas</th><th>Catatan</th></tr></thead><tbody><tr v-for="row in observations.items" :key="row.id"><td><button type="button" class="secondary-button" :disabled="busy" @click="select(row.component_id)">{{ componentLabel(row.component_id) }}</button><p>{{ measurementLabel(row) }}</p><small>Laporan lapangan manual · {{ row.kind === 'opm' ? 'OPM' : 'status' }}</small></td><td>{{ displayTopologyTime(row.observed_at) }}<small>Dicatat {{ displayTopologyTime(row.recorded_at) }}</small><small>{{ qualityLabels[row.freshness] }} · {{ applicabilityLabel(row.applicability) }}</small><small v-if="row.excluded_service_count">{{ row.excluded_service_count }} layanan dikecualikan dari atribusi.</small></td><td>{{ row.note ?? 'Catatan disamarkan karena identitas layanan berubah.' }}<small class="evidence-ids">{{ row.id }}</small></td></tr></tbody></table></div>
                <button v-if="observations.next_cursor" type="button" class="secondary-button" :disabled="busy || observationLoading" @click="loadObservations(observations.next_cursor)">Catatan lebih lama</button>
            </template>
        </div>
    </section>
</template>

<style scoped>
.field-evidence { min-width: 0; }
.evidence-heading { display: flex; align-items: start; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin: 12px 0; }
.evidence-heading h4, .evidence-heading h5, .evidence-heading p { margin: 0 0 5px; }
.field-evidence h4 { font-size: 17px; }
.field-evidence h5 { font-size: 15px; margin: 0 0 12px; }
.field-evidence h6 { font-size: 12px; margin: 10px 0 4px; }
.evidence-explanation, .evidence-heading p, .evidence-time span { color: var(--sub); font-size: 12px; line-height: 1.65; }
.evidence-warning { border-left: 3px solid #ac7a24; padding: 9px 12px; background: var(--warning-bg); color: #775419; font-size: 13px; }
.evidence-form { border: 1px solid var(--line); background: var(--soft); padding: 14px; border-radius: 6px; margin: 16px 0; }
.evidence-form fieldset { margin: 0; border: 0; padding: 0; min-width: 0; }
.evidence-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.evidence-grid label { display: grid; gap: 5px; font-size: 12px; min-width: 0; }
.evidence-grid input, .evidence-grid select, .evidence-grid textarea { width: 100%; min-width: 0; box-sizing: border-box; padding: 9px; border: 1px solid #cbd5ce; border-radius: 4px; color: #23372d; background: var(--surface); font: inherit; }
.evidence-grid textarea { resize: vertical; }
.evidence-wide { grid-column: 1 / -1; }
.evidence-time { display: flex; flex-wrap: wrap; align-items: end; gap: 5px; }
.evidence-time span { width: 100%; }
.evidence-form fieldset > button { margin-top: 12px; }
.evidence-counts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
.evidence-counts > div { background: var(--soft); border: 1px solid #e0e6e2; padding: 10px; border-radius: 4px; }
.evidence-counts dt { font-size: 11px; color: var(--sub); line-height: 1.5; }
.evidence-counts dd { margin: 5px 0 0; font-size: 22px; font-weight: 600; }
.evidence-empty { background: var(--soft); border-radius: 4px; font-size: 13px; padding: 12px; line-height: 1.6; }
.evidence-candidate { border: 1px solid #e5d6b5; border-left: 3px solid #ac7a24; border-radius: 4px; padding: 12px; margin: 12px 0; }
.evidence-candidate .evidence-heading { margin-top: 0; }
.evidence-breakdown { font-size: 12px; line-height: 1.65; }
.evidence-service-groups { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.evidence-service-groups p, .evidence-service-groups li { font-size: 11px; overflow-wrap: anywhere; line-height: 1.6; }
.evidence-service-groups ul { padding-left: 16px; margin: 6px 0; }
.field-evidence summary { font-size: 12px; cursor: pointer; padding: 6px 0; }
.evidence-ids { font-size: 10px; color: #6b786f; overflow-wrap: anywhere; }
.evidence-table { max-width: 100%; overflow-x: auto; margin: 12px 0; }
.evidence-table table { width: 100%; border-collapse: collapse; font-size: 12px; }
.evidence-table th, .evidence-table td { padding: 10px 8px; text-align: left; border-bottom: 1px solid var(--line); vertical-align: top; }
.evidence-table th { background: var(--soft); font-weight: 500; }
.evidence-table td { min-width: 160px; overflow-wrap: anywhere; }
.evidence-table p { margin: 8px 0; }
.evidence-table small { display: block; margin-top: 5px; color: var(--sub); font-size: 11px; line-height: 1.6; }
.evidence-table button { text-align: left; }
.evidence-history { border-top: 1px solid var(--line); margin-top: 18px; padding-top: 6px; }
@media (max-width: 650px) { .evidence-grid, .evidence-service-groups { grid-template-columns: 1fr; } .evidence-counts { grid-template-columns: repeat(2, minmax(0, 1fr)); } .evidence-form { padding: 10px; } }
</style>
