<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { request } from './api';
import CpeSnapshotPanel from './CpeSnapshotPanel.vue';
import NocTopologyPanel from './NocTopologyPanel.vue';
import type { TopologyOpenRequest } from './topology';
import {
    bucketQuality, byteValue, compactBytes, displayTime, exactBytes, relativeWindow,
    type NocBinding, type NocBucket, type NocHealth, type NocHistory, type NocNas,
    type NocPage, type NocTraffic, type NocWindow,
} from './noc';

const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const emit = defineEmits<{ 'open-topology': [value: TopologyOpenRequest] }>();
const canRead = computed(() => ['telemetry.read', 'network.read', 'subscriptions.read']
    .every(permission => props.organization.permissions.includes(permission)));
const base = computed(() => '/organizations/' + props.organization.id + '/noc');
const nas = ref<NocPage<NocNas> | null>(null);
const nasId = ref('');
const bindings = ref<NocPage<NocBinding> | null>(null);
const bindingId = ref('');
const search = ref('');
const source = ref<'radius' | 'routeros'>('radius');
const trafficHours = ref(6);
const historyDays = ref(1);
const health = ref<NocHealth | null>(null);
const checkedAt = ref<string | null>(null);
const traffic = ref<NocTraffic | null>(null);
const history = ref<NocHistory | null>(null);
const historyWindow = ref<NocWindow | null>(null);
const historyCursors = ref<(string | null)[]>([null]);
const historyIndex = ref(0);
const loading = ref({ nas: false, bindings: false, health: false, traffic: false, history: false });
const errors = ref({ nas: '', bindings: '', health: '', traffic: '', history: '' });
const versions = { nas: 0, bindings: 0, health: 0, traffic: 0, history: 0 };
let disposed = false;
const anyLoading = computed(() => Object.values(loading.value).some(Boolean));
const selectedBinding = computed(() => bindings.value?.data.find(row => row.id === bindingId.value));
const selectedNas = computed(() => nas.value?.data.find(row => row.id === nasId.value));
const selectedPath = computed(() => base.value + '/nas/' + nasId.value + '/bindings/' + bindingId.value);

function errorMessage(error: unknown): string {
    return error instanceof Error ? error.message : 'Pengamatan belum dapat dimuat. Coba perbarui kembali.';
}
function current(kind: keyof typeof versions, version: number): boolean {
    return !disposed && canRead.value && versions[kind] === version;
}
function clear(kind: keyof typeof versions): void {
    versions[kind]++;
    loading.value[kind] = false;
    errors.value[kind] = '';
    if (kind === 'health') { health.value = null; checkedAt.value = null; }
    if (kind === 'traffic') traffic.value = null;
    if (kind === 'history') {
        history.value = null; historyWindow.value = null; historyCursors.value = [null]; historyIndex.value = 0;
    }
}
function clearUsage(): void { clear('traffic'); clear('history'); }

async function loadNas(page = 1): Promise<void> {
    if (!canRead.value || props.disabled) return;
    const version = ++versions.nas;
    nas.value = null; nasId.value = ''; loading.value.nas = true; errors.value.nas = '';
    try {
        const result = await request<NocPage<NocNas>>(base.value + '/nas?page=' + page);
        if (!current('nas', version)) return;
        if (!result) throw new Error('Daftar NAS tidak tersedia.');
        nas.value = result;
        nasId.value = result.data[0]?.id ?? '';
    } catch (error) {
        if (current('nas', version)) errors.value.nas = errorMessage(error);
    } finally { if (current('nas', version)) loading.value.nas = false; }
}

async function loadBindings(page = 1): Promise<void> {
    clearUsage();
    bindingId.value = ''; bindings.value = null;
    if (!nasId.value || !canRead.value || props.disabled) return;
    const version = ++versions.bindings;
    loading.value.bindings = true; errors.value.bindings = '';
    const query = new URLSearchParams({ page: String(page) });
    if (search.value.trim()) query.set('q', search.value.trim());
    try {
        const result = await request<NocPage<NocBinding>>(base.value + '/nas/' + nasId.value + '/bindings?' + query);
        if (!current('bindings', version)) return;
        if (!result) throw new Error('Daftar layanan tidak tersedia.');
        bindings.value = result;
        bindingId.value = result.data[0]?.id ?? '';
    } catch (error) {
        if (current('bindings', version)) errors.value.bindings = errorMessage(error);
    } finally { if (current('bindings', version)) loading.value.bindings = false; }
}

async function loadHealth(): Promise<void> {
    clear('health');
    if (!nasId.value || !canRead.value || props.disabled) return;
    const version = versions.health;
    loading.value.health = true;
    try {
        const result = await request<NocHealth>(base.value + '/nas/' + nasId.value + '/health?source=' + source.value);
        if (!current('health', version)) return;
        if (!result) throw new Error('Status pengamatan tidak tersedia.');
        health.value = result; checkedAt.value = new Date().toISOString();
    } catch (error) {
        if (current('health', version)) errors.value.health = errorMessage(error);
    } finally { if (current('health', version)) loading.value.health = false; }
}

async function loadTraffic(): Promise<void> {
    clear('traffic');
    if (!nasId.value || !bindingId.value || !canRead.value || props.disabled) return;
    const version = versions.traffic;
    loading.value.traffic = true;
    const query = new URLSearchParams({ source: source.value, ...relativeWindow(trafficHours.value) });
    try {
        const result = await request<NocTraffic>(selectedPath.value + '/traffic?' + query);
        if (!current('traffic', version)) return;
        if (!result) throw new Error('Pemakaian terukur tidak tersedia.');
        traffic.value = result;
    } catch (error) {
        if (current('traffic', version)) errors.value.traffic = errorMessage(error);
    } finally { if (current('traffic', version)) loading.value.traffic = false; }
}

async function loadHistory(cursor: string | null = null, pageIndex = 0, refresh = true): Promise<void> {
    if (refresh) clear('history');
    if (!nasId.value || !bindingId.value || !canRead.value || props.disabled || source.value !== 'radius') return;
    const version = ++versions.history;
    const window = refresh ? relativeWindow(historyDays.value * 24) : historyWindow.value;
    if (!window) return;
    history.value = null; loading.value.history = true; errors.value.history = '';
    const query = new URLSearchParams({ source: 'radius', ...window, limit: '25' });
    if (cursor) query.set('cursor', cursor);
    try {
        const result = await request<NocHistory>(selectedPath.value + '/history?' + query);
        if (!current('history', version)) return;
        if (!result) throw new Error('Riwayat sesi tidak tersedia.');
        history.value = result; historyWindow.value = window; historyIndex.value = pageIndex;
        historyCursors.value = [...historyCursors.value.slice(0, pageIndex), cursor];
    } catch (error) {
        if (current('history', version)) errors.value.history = errorMessage(error);
    } finally { if (current('history', version)) loading.value.history = false; }
}

async function refresh(): Promise<void> {
    if (props.disabled || anyLoading.value || !canRead.value) return;
    if (!nasId.value) { await loadNas(nas.value?.current_page ?? 1); return; }
    await Promise.allSettled([loadHealth(), loadTraffic(), loadHistory()]);
}

watch(() => props.organization.id + ':' + [...props.organization.permissions].sort().join(','), () => {
    (Object.keys(versions) as (keyof typeof versions)[]).forEach(clear);
    nas.value = null; bindings.value = null; nasId.value = ''; bindingId.value = ''; search.value = '';
    if (canRead.value && !props.disabled) void loadNas();
}, { immediate: true });
watch(nasId, () => {
    clear('bindings'); clear('health'); clearUsage();
    bindings.value = null; bindingId.value = ''; search.value = '';
    if (nasId.value) void Promise.allSettled([loadHealth(), loadBindings()]);
});
watch(bindingId, () => { clearUsage(); if (bindingId.value) void Promise.allSettled([loadTraffic(), loadHistory()]); });
watch(source, () => { clear('health'); clearUsage(); if (nasId.value) void Promise.allSettled([loadHealth(), loadTraffic(), loadHistory()]); });
watch(trafficHours, () => { void loadTraffic(); });
watch(historyDays, () => { void loadHistory(); });
watch(() => props.disabled, value => {
    if (!value && canRead.value && !nas.value && !loading.value.nas) void loadNas();
});
onBeforeUnmount(() => { disposed = true; (Object.keys(versions) as (keyof typeof versions)[]).forEach(clear); });

const healthLabel = computed(() => {
    if (!health.value || health.value.state === 'missing') return 'Belum ada pengamatan';
    if (health.value.freshness === 'stale') return 'Data pengamatan lama';
    if (health.value.state === 'complete') return 'Pengamatan lengkap';
    if (health.value.state === 'partial') return 'Pengamatan parsial';
    if (health.value.state === 'error') return 'Pengambilan gagal';
    return 'Status belum diketahui';
});
const qualityTone = computed(() => health.value?.observation_status === 'observed' && health.value.freshness === 'fresh' ? 'good' : 'uncertain');
const measured = computed(() => {
    let download: bigint | null = null;
    let upload: bigint | null = null;
    let valid = 0;
    let excluded = 0;
    for (const row of traffic.value?.buckets ?? []) {
        const down = byteValue(row.download_bytes); const up = byteValue(row.upload_bytes);
        if (down !== null) download = (download ?? 0n) + down;
        if (up !== null) upload = (upload ?? 0n) + up;
        valid += row.valid_intervals;
        excluded += row.first + row.gap + row.reset + row.unknown + row.repeated + row.boundary_excluded;
    }
    return { download: download?.toString() ?? null, upload: upload?.toString() ?? null, valid, excluded };
});
const plotMax = computed(() => {
    let maximum = 0n;
    for (const row of traffic.value?.buckets ?? []) {
        const down = byteValue(row.download_bytes) ?? 0n; const up = byteValue(row.upload_bytes) ?? 0n;
        if (down > maximum) maximum = down;
        if (up > maximum) maximum = up;
    }
    return maximum;
});
const plotSpan = computed(() => Math.max(1, new Date(traffic.value?.until ?? '').getTime() - new Date(traffic.value?.from ?? '').getTime()));
const barWidth = computed(() => Math.max(0.7, Math.min(12, 300000 / plotSpan.value * 740 * 0.36)));
function plotX(row: NocBucket): number {
    if (!traffic.value) return 40;
    return Math.max(40, Math.min(780 - barWidth.value * 2, 40 + (new Date(row.bucket_utc).getTime() + 150000 - new Date(traffic.value.from).getTime()) / plotSpan.value * 740));
}
function barHeight(value: string | null): number {
    const bytes = byteValue(value);
    return bytes === null || plotMax.value === 0n ? 0 : Number(bytes * 120000n / plotMax.value) / 1000;
}
function plotDescription(row: NocBucket): string {
    return displayTime(row.bucket_utc) + ': download ' + exactBytes(row.download_bytes) + ', upload ' + exactBytes(row.upload_bytes) + '. ' + bucketQuality(row);
}
function duration(value: number | null): string {
    if (value === null) return '—';
    if (value < 60) return value.toLocaleString('id-ID') + ' detik';
    return Math.floor(value / 3600).toLocaleString('id-ID') + ' jam ' + Math.floor(value % 3600 / 60) + ' mnt ' + value % 60 + ' dtk';
}
</script>

<template>
    <section class="noc-workspace" aria-labelledby="noc-heading">
        <div class="admin-heading">
            <div><h3 id="noc-heading">NOC</h3></div>
            <button type="button" class="secondary-button" :disabled="disabled || anyLoading || !canRead" @click="refresh">Perbarui</button>
        </div>
        <p v-if="!canRead" role="alert" class="form-error">Akses NOC tidak tersedia untuk akun ini.</p>
        <template v-else>
            <div class="noc-filters">
                <label>NAS<select aria-label="NAS" v-model="nasId" :disabled="disabled || loading.nas || !nas?.data.length"><option v-if="!nas?.data.length" value="">{{ loading.nas ? 'Memuat NAS…' : 'Pilih NAS' }}</option><option v-for="row in nas?.data ?? []" :key="row.id" :value="row.id">{{ row.name }}</option></select></label>
                <label>Sumber<select aria-label="Sumber" v-model="source" :disabled="disabled"><option value="radius">RADIUS</option><option value="routeros">RouterOS</option></select></label>
            </div>
            <p v-if="errors.nas" role="alert" class="form-error">{{ errors.nas }}</p>
            <p v-if="nas && !nas.data.length" class="noc-empty">Belum ada NAS yang dapat ditampilkan.</p>
            <div v-if="nas && nas.last_page > 1" class="admin-pagination" aria-label="Halaman NAS">
                <button type="button" class="secondary-button" :disabled="disabled || loading.nas || nas.current_page <= 1" @click="loadNas(nas.current_page - 1)">NAS sebelumnya</button><span>{{ nas.current_page }} / {{ nas.last_page }} · {{ nas.total }} NAS</span><button type="button" class="secondary-button" :disabled="disabled || loading.nas || nas.current_page >= nas.last_page" @click="loadNas(nas.current_page + 1)">NAS berikutnya</button>
            </div>
            <template v-if="nasId">
                <section class="noc-health" :class="qualityTone" aria-label="Kualitas pengamatan NAS" :aria-busy="loading.health">
                    <p v-if="loading.health" role="status">Memuat pengamatan {{ selectedNas?.name }}…</p>
                    <p v-else-if="errors.health" role="alert" class="form-error">{{ errors.health }}</p>
                    <template v-else-if="health">
                        <div class="noc-health-title"><strong>{{ healthLabel }}</strong><span class="noc-badge">{{ health.freshness === 'fresh' ? 'Segar saat dimuat' : health.freshness === 'stale' ? 'Perlu pengamatan baru' : 'Belum diketahui' }}</span></div>
                        <dl class="noc-metrics"><div><dt>Terakhir diamati</dt><dd>{{ displayTime(health.observed_at) }}</dd></div><div><dt>Baris pada pengamatan terakhir</dt><dd>{{ health.reported_rows === null ? '—' : health.reported_rows.toLocaleString('id-ID') }}</dd></div></dl>
                        <p class="noc-caption">Diperiksa {{ displayTime(checkedAt) }}. Kelengkapan data tidak memastikan perangkat atau pelanggan sedang online.</p>
                    </template>
                </section>
                <form class="noc-search" @submit.prevent="loadBindings()">
                    <label>Cari layanan<input v-model="search" type="search" maxlength="80" :disabled="disabled || loading.bindings" placeholder="Paket atau ID layanan"></label><button type="submit" class="secondary-button" :disabled="disabled || loading.bindings">Cari</button>
                </form>
                <p v-if="errors.bindings" role="alert" class="form-error">{{ errors.bindings }}</p>
                <p v-if="loading.bindings" role="status">Memuat layanan yang sudah dikonfirmasi…</p>
                <p v-if="bindings && !bindings.data.length" class="noc-empty">Tidak ada layanan yang sesuai. Pastikan identitas jaringan layanan sudah dikonfirmasi.</p>
                <div v-if="bindings?.data.length" class="noc-filters noc-service-filter">
                    <label>Layanan<select aria-label="Layanan" v-model="bindingId" :disabled="disabled || loading.bindings"><option v-for="row in bindings.data" :key="row.id" :value="row.id">{{ row.product_name }} · {{ row.subscription_id.slice(0, 8) }}</option></select></label>
                    <p v-if="selectedBinding" class="noc-caption">Identitas layanan dikonfirmasi sejak {{ displayTime(selectedBinding.ownership_start) }}.</p>
                </div>
                <div v-if="bindings && bindings.last_page > 1" class="admin-pagination" aria-label="Halaman layanan">
                    <button type="button" class="secondary-button" :disabled="disabled || loading.bindings || bindings.current_page <= 1" @click="loadBindings(bindings.current_page - 1)">Layanan sebelumnya</button><span>{{ bindings.current_page }} / {{ bindings.last_page }} · {{ bindings.total }} layanan</span><button type="button" class="secondary-button" :disabled="disabled || loading.bindings || bindings.current_page >= bindings.last_page" @click="loadBindings(bindings.current_page + 1)">Layanan berikutnya</button>
                </div>
            </template>
            <template v-if="selectedBinding">
                <NocTopologyPanel :organization="organization" :nas-id="nasId" :binding-id="bindingId" :subscription-id="selectedBinding.subscription_id" :source="source" :disabled="disabled" @open-topology="emit('open-topology', $event)" />
                <CpeSnapshotPanel :organization="organization" :nas-id="nasId" :binding-id="bindingId" :disabled="disabled" />
                <section class="noc-section" aria-labelledby="noc-traffic-heading" :aria-busy="loading.traffic">
                    <div class="admin-heading"><h4 id="noc-traffic-heading">Pemakaian terukur</h4><label class="admin-select">Rentang<select aria-label="Rentang" v-model.number="trafficHours" :disabled="disabled"><option :value="1">1 jam terakhir</option><option :value="6">6 jam terakhir</option><option :value="24">24 jam terakhir</option></select></label></div>
                    <p class="noc-caption">Sumber {{ source === 'radius' ? 'RADIUS' : 'RouterOS' }} · hasil pengamatan, bukan dasar tagihan.</p>
                    <p v-if="loading.traffic" role="status">Memuat pemakaian…</p>
                    <p v-else-if="errors.traffic" role="alert" class="form-error">{{ errors.traffic }}</p>
                    <template v-else-if="traffic">
                        <p class="noc-caption">{{ displayTime(traffic.from) }} — {{ displayTime(traffic.until) }}</p>
                        <p v-if="!traffic.buckets.length" class="noc-empty">Belum ada sampel pada rentang ini. Pemakaian belum diketahui.</p>
                        <template v-else>
                            <dl class="noc-metrics"><div><dt>Download terukur</dt><dd :title="exactBytes(measured.download)">{{ compactBytes(measured.download) }}</dd></div><div><dt>Upload terukur</dt><dd :title="exactBytes(measured.upload)">{{ compactBytes(measured.upload) }}</dd></div><div><dt>Interval valid</dt><dd>{{ measured.valid.toLocaleString('id-ID') }}</dd></div><div><dt>Observasi tidak dijumlahkan</dt><dd>{{ measured.excluded.toLocaleString('id-ID') }}</dd></div></dl>
                            <figure class="noc-chart">
                                <svg viewBox="0 0 820 205" role="img" aria-labelledby="noc-chart-title noc-chart-description">
                                    <title id="noc-chart-title">Volume terukur per kelompok waktu 5 menit</title><desc id="noc-chart-description">Batang hijau adalah download dan biru adalah upload. Ruang tanpa batang tidak berarti nol. Penanda kuning berarti belum ada interval valid. Nilai lengkap tersedia pada tabel setelah grafik.</desc>
                                    <line x1="40" y1="50" x2="780" y2="50" class="noc-grid" /><line x1="40" y1="110" x2="780" y2="110" class="noc-grid" /><line x1="40" y1="170" x2="780" y2="170" class="noc-axis" />
                                    <text x="40" y="30">{{ compactBytes(plotMax.toString()) }}</text>
                                    <g v-for="row in traffic.buckets" :key="row.bucket_utc"><title>{{ plotDescription(row) }}</title>
                                        <rect v-if="row.download_bytes !== null" :x="plotX(row)" :y="170 - barHeight(row.download_bytes)" :width="barWidth" :height="barHeight(row.download_bytes)" class="noc-download" />
                                        <rect v-if="row.upload_bytes !== null" :x="plotX(row) + barWidth" :y="170 - barHeight(row.upload_bytes)" :width="barWidth" :height="barHeight(row.upload_bytes)" class="noc-upload" />
                                        <circle v-if="row.download_bytes === null && row.upload_bytes === null" :cx="plotX(row) + barWidth" cy="177" r="2" class="noc-unknown" />
                                        <circle v-else-if="byteValue(row.download_bytes) === 0n && byteValue(row.upload_bytes) === 0n" :cx="plotX(row) + barWidth" cy="170" r="1.7" class="noc-download" />
                                    </g>
                                    <text x="40" y="198">{{ displayTime(traffic.from, true) }}</text><text x="780" y="198" text-anchor="end">{{ displayTime(traffic.until, true) }}</text>
                                </svg>
                                <figcaption><span class="noc-legend"><i class="noc-download"></i>Download</span><span class="noc-legend"><i class="noc-upload"></i>Upload</span><span class="noc-legend"><i class="noc-unknown"></i>Belum terukur</span><span>Kelompok 5 menit mengikuti waktu pengamatan. Rentang tanpa sampel tetap kosong.</span></figcaption>
                            </figure>
                            <details class="noc-details"><summary>Rincian sampel dan nilai byte tepat ({{ traffic.buckets.length }} kelompok)</summary><div class="noc-table-wrap" tabindex="0" aria-label="Rincian pemakaian terukur"><table><thead><tr><th scope="col">Waktu pengamatan</th><th scope="col">Download</th><th scope="col">Upload</th><th scope="col">Kualitas</th></tr></thead><tbody><tr v-for="row in traffic.buckets" :key="row.bucket_utc"><td>{{ displayTime(row.bucket_utc) }}</td><td>{{ exactBytes(row.download_bytes) }}</td><td>{{ exactBytes(row.upload_bytes) }}</td><td>{{ bucketQuality(row) }}</td></tr></tbody></table></div></details>
                        </template>
                    </template>
                </section>
                <section class="noc-section" aria-labelledby="noc-history-heading" :aria-busy="loading.history">
                    <div class="admin-heading"><h4 id="noc-history-heading">Sesi yang dilaporkan selesai</h4><label v-if="source === 'radius'" class="admin-select">Rentang<select aria-label="Rentang" v-model.number="historyDays" :disabled="disabled"><option :value="1">1 hari terakhir</option><option :value="3">3 hari terakhir</option><option :value="7">7 hari terakhir</option></select></label></div>
                    <p v-if="source !== 'radius'" class="noc-empty">Riwayat sesi selesai tersedia dari RADIUS. Pilih sumber RADIUS untuk membukanya.</p>
                    <template v-else>
                        <p class="noc-caption">Laporan akhir dari RADIUS. Penyebab yang dilaporkan tidak memastikan gangguan fisik.</p>
                        <p v-if="loading.history" role="status">Memuat riwayat sesi…</p>
                        <p v-else-if="errors.history" role="alert" class="form-error">{{ errors.history }}</p>
                        <template v-else-if="history">
                            <p class="noc-caption">{{ displayTime(history.from) }} — {{ displayTime(history.until) }}</p>
                            <p v-if="!history.items.length" class="noc-empty">Belum ada laporan sesi selesai pada rentang ini. Ini tidak menentukan status koneksi saat ini.</p>
                            <div v-else class="noc-table-wrap" tabindex="0" aria-label="Riwayat sesi RADIUS"><table><thead><tr><th scope="col">Mulai / selesai</th><th scope="col">Durasi</th><th scope="col">Download / upload</th><th scope="col">Laporan sumber</th></tr></thead><tbody><tr v-for="row in history.items" :key="row.record_key"><td><template v-if="row.quality === 'conflict'">Waktu belum pasti<br><small>Laporan terakhir: {{ displayTime(row.last_reported_stop) }}</small></template><template v-else>{{ displayTime(row.started_at) }}<br>{{ displayTime(row.stopped_at) }}</template></td><td>{{ duration(row.duration_seconds) }}</td><td><span :title="exactBytes(row.download_bytes)">{{ compactBytes(row.download_bytes) }}</span> / <span :title="exactBytes(row.upload_bytes)">{{ compactBytes(row.upload_bytes) }}</span><details v-if="row.download_bytes !== null || row.upload_bytes !== null"><summary>Byte tepat</summary><p>Download {{ exactBytes(row.download_bytes) }}<br>Upload {{ exactBytes(row.upload_bytes) }}</p></details></td><td><strong v-if="row.quality === 'conflict'" class="noc-conflict">Laporan berbeda</strong><span v-else>{{ row.terminate_cause ?? 'Penyebab tidak tersedia' }}</span><p v-if="row.quality === 'conflict'">{{ row.evidence_versions }} versi · nilai belum pasti</p></td></tr></tbody></table></div>
                            <div v-if="historyIndex > 0 || history.next" class="admin-pagination" aria-label="Halaman riwayat sesi"><button type="button" class="secondary-button" :disabled="disabled || loading.history || historyIndex === 0" @click="loadHistory(historyCursors[historyIndex - 1] ?? null, historyIndex - 1, false)">Sebelumnya</button><span>Halaman {{ historyIndex + 1 }}</span><button type="button" class="secondary-button" :disabled="disabled || loading.history || !history.next" @click="loadHistory(history.next, historyIndex + 1, false)">Berikutnya</button></div>
                            <p class="noc-caption">Riwayat dapat berubah saat laporan sumber diperbarui. Total sesi ditampilkan terpisah dari pemakaian terukur di atas.</p>
                        </template>
                    </template>
                </section>
            </template>
        </template>
    </section>
</template>

<style scoped>
.noc-workspace { font-size: 14px; }
.noc-workspace h4 { font-size: 15px; margin: 0; }
.noc-filters { display: grid; grid-template-columns: minmax(0, 2fr) minmax(140px, 1fr); gap: 12px; margin: 14px 0 10px; align-items: end; }
.noc-filters label, .noc-search label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; min-width: 0; }
.noc-filters select, .noc-search input { width: 100%; min-height: 40px; padding: 7px 9px; border: 1px solid #81968d; border-radius: 6px; background: var(--surface); color: var(--ink); font: inherit; }
.noc-workspace select:focus-visible, .noc-workspace input:focus-visible, .noc-workspace summary:focus-visible, .noc-table-wrap:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
.noc-health { background: var(--surface); border: 1px solid var(--line); border-left: 3px solid var(--warning); border-radius: 6px; padding: 12px 14px; margin: 12px 0; }
.noc-health.good { border-left-color: var(--good); }
.noc-health-title { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px; align-items: center; }
.noc-badge { border: 1px solid #d6ded9; border-radius: 4px; padding: 2px 7px; font-size: 12px; }
.noc-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin: 12px 0; }
.noc-metrics dt { color: var(--sub); font-size: 12px; }
.noc-metrics dd { margin: 3px 0 0; font-size: 15px; font-weight: 650; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.noc-caption { color: var(--sub); font-size: 12px; margin-top: 5px; }
.noc-search { display: flex; align-items: end; gap: 8px; margin-top: 16px; }
.noc-search label { flex: 1; }
.noc-search button { min-height: 40px; padding: 6px 12px; }
.noc-service-filter { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
.noc-empty { padding: 12px 0; color: var(--sub); }
.noc-section { border-top: 1px solid var(--line); padding-top: 16px; margin-top: 18px; }
.noc-section > [role="status"], .noc-section > .form-error { margin-top: 12px; }
.noc-chart { margin: 12px 0; border: 1px solid var(--line); border-radius: 6px; padding: 4px 10px 10px; background: var(--surface); }
.noc-chart svg { display: block; width: 100%; height: auto; }
.noc-chart text { font: 12px system-ui, sans-serif; fill: var(--sub); }
.noc-grid { stroke: var(--line); stroke-dasharray: 3 4; }
.noc-axis { stroke: #81968d; }
.noc-download { fill: var(--good); background: var(--good); }
.noc-upload { fill: #215cb1; background: #215cb1; }
.noc-unknown { fill: var(--warning); background: var(--warning); }
.noc-chart figcaption { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; color: var(--sub); font-size: 12px; }
.noc-legend { display: inline-flex; gap: 5px; align-items: center; }
.noc-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; }
.noc-details > summary { cursor: pointer; color: var(--accent); padding: 8px 0; font-weight: 600; }
.noc-table-wrap { overflow-x: auto; margin: 10px 0; }
.noc-table-wrap table { border-collapse: collapse; width: 100%; text-align: left; font-size: 12px; font-variant-numeric: tabular-nums; }
.noc-table-wrap th, .noc-table-wrap td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
.noc-table-wrap th { color: var(--sub); font-weight: 600; background: var(--soft); white-space: nowrap; }
.noc-table-wrap td { min-width: 120px; overflow-wrap: anywhere; }
.noc-table-wrap small { font-size: 11px; }
.noc-table-wrap details { margin-top: 4px; }
.noc-table-wrap summary { cursor: pointer; color: var(--accent); }
.noc-conflict { color: var(--warning); }
@media (max-width: 540px) { .noc-filters, .noc-service-filter { grid-template-columns: 1fr; } .noc-metrics { grid-template-columns: 1fr 1fr; } .noc-chart { padding: 2px 4px 8px; } .noc-chart figcaption { padding: 0 5px; } }
</style>
