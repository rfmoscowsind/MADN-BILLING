<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { request } from './api';
import { displayTime } from './noc';

type Observation<T> = { status: 'observed' | 'unavailable' } & T;
type Profile = {
    remote_id: string; name: string; rate_limit: string; local_address: string;
    parent_queue: string; has_scripts: boolean; ownership_tag: string | null;
    local_references: number | null; fingerprint: string;
};
type Snapshot = {
    id: string; nas_id: string; observed_at: string; expires_at: string; stale: boolean; digest: string;
    capabilities: {
        routeros_version: string; board_name: string; architecture: string;
        ppp_profiles: 'observed'; local_reference_counts: 'observed' | 'unavailable';
        radius: Observation<{ use_radius: boolean | null }>;
        dhcp: Observation<{ servers: number | null }>;
        ipv6: Observation<{ disabled: boolean | null }>;
    };
    profiles: Profile[];
};
const props = defineProps<{ organizationId: number; nas: { id: string; name?: string }; disabled: boolean }>();
const snapshot = ref<Snapshot | null>(null);
const loading = ref(false);
const error = ref('');
const nowMs = ref(Date.now());
const stale = computed(() => !!snapshot.value && (snapshot.value.stale || Date.parse(snapshot.value.expires_at) <= nowMs.value));
const busy = computed(() => props.disabled || loading.value);
let generation = 0;
let clock: number | undefined;

async function load(discover = false) {
    if (discover && busy.value) return;
    const current = ++generation;
    const nas = props.nas.id;
    loading.value = true; error.value = '';
    try {
        const data = await request<Snapshot>(`/organizations/${props.organizationId}/network/nas/${nas}/${discover ? 'discovery' : 'inventory'}`, discover ? 'POST' : 'GET', discover ? {} : undefined);
        if (generation === current && props.nas.id === nas) snapshot.value = data;
    } catch (e) {
        if (generation === current) error.value = e instanceof Error ? e.message : 'Inventaris NAS belum dapat dibaca.';
    } finally {
        if (generation === current) { loading.value = false; nowMs.value = Date.now(); }
    }
}
watch(() => props.nas.id, () => { snapshot.value = null; void load(); });
onMounted(() => { void load(); clock = window.setInterval(() => { nowMs.value = Date.now(); }, 30000); });
onUnmounted(() => { generation++; if (clock !== undefined) window.clearInterval(clock); });
</script>

<template>
    <section class="admin-editor section-gap" aria-labelledby="nas-inventory-heading" :aria-busy="loading">
        <div class="admin-heading">
            <div><h3 id="nas-inventory-heading">{{ nas.name || 'NAS' }} · inventaris perangkat</h3><p>Pembacaan profil dan kapabilitas yang teramati.</p></div>
            <button type="button" :disabled="busy" @click="load(true)">Baca dari NAS</button>
        </div>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="loading" role="status">Membaca inventaris…</p>
        <template v-if="snapshot">
            <p class="timestamp">Pembacaan {{ displayTime(snapshot.observed_at) }} · {{ stale ? 'Perlu pembacaan ulang' : 'Snapshot masih berlaku' }}</p>
            <dl class="finance-totals">
                <div><dt>RouterOS</dt><dd>{{ snapshot.capabilities.routeros_version }}</dd></div>
                <div><dt>Perangkat</dt><dd>{{ snapshot.capabilities.board_name }} · {{ snapshot.capabilities.architecture }}</dd></div>
                <div><dt>RADIUS untuk PPP</dt><dd>{{ snapshot.capabilities.radius.status === 'unavailable' || snapshot.capabilities.radius.use_radius === null ? 'Belum dapat dibaca' : snapshot.capabilities.radius.use_radius ? 'Aktif' : 'Nonaktif' }}</dd></div>
                <div><dt>Server DHCP</dt><dd>{{ snapshot.capabilities.dhcp.servers ?? 'Belum dapat dibaca' }}</dd></div>
                <div><dt>IPv6 pada perangkat</dt><dd>{{ snapshot.capabilities.ipv6.status === 'unavailable' || snapshot.capabilities.ipv6.disabled === null ? 'Belum dapat dibaca' : snapshot.capabilities.ipv6.disabled ? 'Nonaktif' : 'Aktif' }}</dd></div>
            </dl>
            <div v-if="snapshot.profiles.length" class="table-wrap section-gap">
                <table><thead><tr><th>Profil PPP</th><th>Batas rate</th><th>Alamat lokal</th><th>Referensi lokal</th><th>Kepemilikan</th><th>Skrip</th></tr></thead>
                    <tbody><tr v-for="profile in snapshot.profiles" :key="profile.remote_id"><td>{{ profile.name }}</td><td>{{ profile.rate_limit || 'Tidak diatur' }}</td><td>{{ profile.local_address || 'Tidak diatur' }}</td><td>{{ profile.local_references ?? 'Belum dapat dibaca' }}</td><td>{{ profile.ownership_tag ? 'Tertanda aplikasi' : 'Eksternal' }}</td><td>{{ profile.has_scripts ? 'Ada' : 'Tidak ada' }}</td></tr></tbody>
                </table>
            </div>
            <p v-else class="empty-state">NAS tidak melaporkan profil PPP pada pembacaan ini.</p>
            <p class="timestamp section-gap">Snapshot tidak mengubah konfigurasi perangkat. Kapabilitas teramati belum menjadi persetujuan penerapan layanan; pemetaan dan pemeriksaan provisioning tetap diperlukan.</p>
        </template>
        <p v-else-if="!loading && !error" class="empty-state">Belum ada snapshot inventaris. Pilih “Baca dari NAS” untuk memeriksa perangkat yang dikonfigurasi.</p>
    </section>
</template>
