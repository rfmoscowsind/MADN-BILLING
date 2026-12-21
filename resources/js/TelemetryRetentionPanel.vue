<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
type Preset = 'hemat' | 'standard' | 'extended';
type Durations = { raw_days: number; minute_days: number; hour_months: number; day_years: number };
type Settings = Durations & { preset: Preset; version: number; automatic_purge: false; presets: Record<Preset, Durations> };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: { all: boolean } }; disabled: boolean }>();
const settings = ref<Settings | null>(null);
const selected = ref<Preset>('standard');
const reason = ref('');
const loading = ref(false);
const error = ref('');
const notice = ref('');
const labels: Record<Preset, string> = { hemat: 'Hemat', standard: 'Standard', extended: 'Extended' };
const canManage = computed(() => props.organization.permissions.includes('network.manage') && props.organization.access_scope?.all !== false);
const chosen = computed(() => settings.value?.presets[selected.value]);
async function load() {
    if (loading.value || props.disabled) return;
    loading.value = true; error.value = ''; settings.value = null;
    try {
        const data = await request<Settings>(`/organizations/${props.organization.id}/telemetry/retention`);
        if (!data) throw new Error('Pengaturan retensi belum tersedia.');
        settings.value = data; selected.value = data.preset;
    } catch (e) { error.value = e instanceof Error ? e.message : 'Pengaturan retensi gagal dimuat.'; }
    finally { loading.value = false; }
}
async function save() {
    if (!settings.value || loading.value || props.disabled || !canManage.value || !reason.value.trim()) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const data = await request<Settings>(`/organizations/${props.organization.id}/telemetry/retention`, 'PUT', {
            preset: selected.value, expected_version: settings.value.version, reason: reason.value.trim(),
        });
        if (!data) throw new Error('Hasil pembaruan retensi belum tersedia.');
        settings.value = data; selected.value = data.preset; reason.value = '';
        notice.value = 'Kebijakan retensi tersimpan. Penghapusan data memerlukan verifikasi kapasitas, agregasi dan pemulihan backup oleh operator.';
    } catch (e) { error.value = e instanceof Error ? e.message : 'Kebijakan retensi gagal disimpan.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
watch(() => props.organization.id, () => { notice.value = ''; void load(); });
</script>

<template>
    <section class="admin-panel" aria-labelledby="telemetry-retention-title" :aria-busy="loading">
        <div class="admin-heading">
            <h3 id="telemetry-retention-title">Retensi telemetry</h3>
            <button type="button" class="secondary-button" :disabled="disabled || loading" @click="load">Muat ulang</button>
        </div>
        <p>Simpan pengamatan dan ringkasan pemakaian sesuai kebutuhan organisasi. Riwayat sesi tertutup, pelanggan, audit dan keuangan memiliki kebijakan terpisah.</p>
        <p v-if="loading" role="status">Memuat kebijakan retensi…</p>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <p v-if="notice" class="notice" role="status">{{ notice }}</p>
        <form v-if="settings" class="admin-form" @submit.prevent="save">
            <label>Preset
                <select v-model="selected" :disabled="disabled || loading || !canManage">
                    <option v-for="(_, key) in settings.presets" :key="key" :value="key">{{ labels[key] }}</option>
                </select>
            </label>
            <div v-if="chosen" class="table-wrap">
                <table>
                    <caption>Durasi penyimpanan {{ labels[selected] }}</caption>
                    <thead><tr><th scope="col">Jenis data</th><th scope="col">Retensi</th></tr></thead>
                    <tbody>
                        <tr><th scope="row">Pengamatan mentah</th><td>{{ chosen.raw_days }} hari</td></tr>
                        <tr><th scope="row">Ringkasan per menit</th><td>{{ chosen.minute_days }} hari</td></tr>
                        <tr><th scope="row">Ringkasan per jam</th><td>{{ chosen.hour_months }} bulan</td></tr>
                        <tr><th scope="row">Ringkasan per hari</th><td>{{ chosen.day_years }} tahun</td></tr>
                    </tbody>
                </table>
            </div>
            <p>Versi kebijakan: {{ settings.version }}. Penghapusan otomatis belum diaktifkan; penyimpanan baru dibersihkan setelah backup benar-benar dipulihkan dan dibandingkan.</p>
            <template v-if="canManage">
                <label>Alasan perubahan<textarea v-model="reason" required maxlength="500" rows="2" :disabled="disabled || loading" /></label>
                <button type="submit" :disabled="disabled || loading || !reason.trim()">Simpan kebijakan</button>
            </template>
        </form>
        <p v-else-if="!loading && !error">Pengaturan retensi belum tersedia.</p>
    </section>
</template>
