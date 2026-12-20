<script setup lang="ts">
import { computed } from 'vue';
import { compactBytes, bucketQuality, displayTime, type NocTraffic } from './noc';
const props = defineProps<{ traffic: NocTraffic }>();
const rows = computed(() => props.traffic.buckets.map(row => ({
    ...row,
    download: row.download_bytes === null ? null : Number(row.download_bytes),
    upload: row.upload_bytes === null ? null : Number(row.upload_bytes),
})));
const max = computed(() => Math.max(1, ...rows.value.flatMap(row => [row.download ?? 0, row.upload ?? 0]).filter(Number.isFinite)));
const width = computed(() => 620 / Math.max(1, rows.value.length));
const total = (key: 'download_bytes' | 'upload_bytes') => {
    const valid = props.traffic.buckets.filter(row => row[key] !== null);
    return valid.length ? valid.reduce((n, row) => n + BigInt(row[key]!), 0n).toString() : null;
};
</script>
<template>
    <section class="surface-card section-gap" aria-label="Grafik pemakaian terukur">
        <h2>Pemakaian terukur</h2>
        <p>{{ displayTime(traffic.from) }} — {{ displayTime(traffic.until) }}</p>
        <dl class="finance-totals"><div><dt>Download tercatat</dt><dd>{{ compactBytes(total('download_bytes')) }}</dd></div><div><dt>Upload tercatat</dt><dd>{{ compactBytes(total('upload_bytes')) }}</dd></div></dl>
        <svg v-if="rows.length" class="actual-chart" viewBox="0 0 680 190" role="img" aria-label="Volume download dan upload per interval; celah berarti belum terukur">
            <path class="chart-grid" d="M48 18H668M48 88H668M48 158H668"/>
            <text x="2" y="22">{{ compactBytes(String(Math.floor(max))) }}</text><text x="22" y="162">0</text>
            <g v-for="(row,i) in rows" :key="row.bucket_utc"><title>{{ displayTime(row.bucket_utc) }} · Download {{ compactBytes(row.download_bytes) }} · Upload {{ compactBytes(row.upload_bytes) }} · {{ bucketQuality(row) }}</title>
                <rect v-if="row.download !== null" class="chart-bars" :x="48+i*width" :y="158-140*row.download/max" :width="Math.max(.3,width*.44)" :height="140*row.download/max"/>
                <rect v-if="row.upload !== null" class="chart-bars-secondary" :x="48+i*width+width*.46" :y="158-140*row.upload/max" :width="Math.max(.3,width*.44)" :height="140*row.upload/max"/>
            </g>
            <text x="48" y="181">{{ displayTime(traffic.from,true) }}</text><text x="668" y="181" text-anchor="end">{{ displayTime(traffic.until,true) }}</text>
        </svg>
        <div v-else class="empty-state">Belum ada interval yang dapat ditampilkan.</div>
        <div class="chart-legend"><span><i></i>Download</span><span><i class="secondary"></i>Upload</span></div>
        <p class="timestamp">Interval {{ traffic.interval_seconds === 86400 ? 'harian' : traffic.interval_seconds === 3600 ? 'per jam' : traffic.interval_seconds === 60 ? 'per menit' : 'lima menit' }}. Hanya volume interval valid yang dijumlahkan. Data yang belum tersedia tetap ditampilkan sebagai celah.</p>
        <details class="section-gap"><summary>Rincian interval dan kualitas data</summary><div class="table-scroll"><table class="compact-table"><thead><tr><th>Waktu WIB</th><th>Download</th><th>Upload</th><th>Kualitas</th></tr></thead><tbody><tr v-for="row in rows" :key="row.bucket_utc"><td>{{ displayTime(row.bucket_utc) }}</td><td>{{ compactBytes(row.download_bytes) }}</td><td>{{ compactBytes(row.upload_bytes) }}</td><td>{{ bucketQuality(row) }}</td></tr></tbody></table></div></details>
    </section>
</template>
