<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
import type { Page } from './catalog';
type Operation = { id: string; mapping_id: string; mode: string; status: string; version: number; preview_sha256: string; expires_at: string; desired: Record<string, string>; preview: unknown; last_error: string | null; applied_at: string | null };
type Mapping = { id: string; local_profile: string; radius_group: string; nas_id: string; product_revision: number };
const props = defineProps<{ active:boolean; organization: { id: number; permissions: string[]; access_scope?: { all: boolean } }; disabled: boolean }>();
const rows = ref<Page<Operation> | null>(null);
const selected = ref<Operation | null>(null);
const mapping = ref('');
const mode = ref('create');
const reason = ref('');
const loading = ref(false);
const mappings = ref<Page<Mapping> | null>(null);
const mappingLoading = ref(false);
const mappingError = ref('');
const busy = computed(() => props.disabled || loading.value || mappingLoading.value);
const error = ref('');
const notice = ref('');
const canManage = computed(() => props.organization.access_scope?.all !== false && ['network.manage', 'network.review'].every(p => props.organization.permissions.includes(p)));
async function loadMappings(page = 1) {
    mappingLoading.value = true; mappingError.value = '';
    try { mappings.value = await request<Page<Mapping>>(`/organizations/${props.organization.id}/network/mappings?page=${page}`); }
    catch (e) { mappingError.value = e instanceof Error ? e.message : 'Mapping profil belum dapat dimuat.'; }
    finally { mappingLoading.value = false; }
}
watch([mapping, mode, reason], () => { selected.value = null; notice.value = ''; });
async function load(page = 1) {
    loading.value = true; error.value = '';
    try { rows.value = await request<Page<Operation>>(`/organizations/${props.organization.id}/network/profile-operations?page=${page}`); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Operasi profil gagal dimuat.'; }
    finally { loading.value = false; }
}
async function preview() {
    if (loading.value || props.disabled || !canManage.value) return;
    loading.value = true; error.value = ''; notice.value = ''; selected.value = null;
    try {
        selected.value = await request<Operation>(`/organizations/${props.organization.id}/network/mappings/${mapping.value.trim()}/profile-preview`, 'POST', {
            mode: mode.value, request_id: crypto.randomUUID(), reason: reason.value.trim(),
        });
    } catch (e) { error.value = e instanceof Error ? e.message : 'Preview profil gagal.'; }
    finally { loading.value = false; }
}
async function confirm() {
    if (!selected.value || loading.value || props.disabled || !canManage.value || !window.confirm('Antrekan perubahan profil sesuai preview yang telah diperiksa?')) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        selected.value = await request<Operation>(`/organizations/${props.organization.id}/network/profile-operations/${selected.value.id}/confirm`, 'POST', {
            expected_preview_sha256: selected.value.preview_sha256, confirmed: true,
        });
        notice.value = 'Operasi masuk antrean. Status diterapkan hanya muncul setelah worker memverifikasi MikroTik dan AAA.';
        await load();
    } catch (e) { error.value = e instanceof Error ? e.message : 'Konfirmasi gagal. Buat preview baru jika kondisi profil berubah.'; }
    finally { loading.value = false; }
}
watch(()=>props.active, active=>{ if(active && canManage.value && !mappingLoading.value) void loadMappings(mappings.value?.current_page); });
onMounted(() => { void load(); if (canManage.value) void loadMappings(); });
</script>
<template>
    <section class="admin-panel" aria-labelledby="managed-profile-title" :aria-busy="loading">
        <div class="admin-heading"><h3 id="managed-profile-title">Riwayat operasi</h3><button class="secondary-button" type="button" :disabled="disabled || loading" @click="load()">Muat ulang</button></div>
        <details v-if="canManage && mappings?.data.length"><summary>Aturan profil</summary><p>Profil mengikuti kecepatan revisi produk pada mapping. Adopsi memerlukan profil yang cocok; rekonsiliasi hanya mengubah profil yang sudah dimiliki aplikasi dan dikonfirmasi operator.</p></details>
        <p v-if="error" class="error" role="alert">{{ error }}</p><p v-if="notice" class="notice" role="status">{{ notice }}</p>
        <form v-if="canManage" class="admin-form" @submit.prevent="preview">
            <p v-if="mappingError" class="form-error" role="alert">{{ mappingError }} <button type="button" class="secondary-button" :disabled="busy" @click="loadMappings()">Coba lagi</button></p>
            <template v-if="mappings?.data.length">
            <label>Mapping profil<select v-model="mapping" required :disabled="busy"><option value="">Pilih profil yang sudah dipetakan</option><option v-for="row in mappings?.data" :key="row.id" :value="row.id">{{ row.local_profile }} · {{ row.radius_group }} · revisi {{ row.product_revision }} · NAS {{ row.nas_id.slice(0,8) }}</option></select></label>

            <div v-if="mappings && mappings.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || mappings.current_page <= 1" @click="loadMappings(mappings.current_page-1)">Mapping sebelumnya</button><span>{{ mappings.current_page }} / {{ mappings.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || mappings.current_page >= mappings.last_page" @click="loadMappings(mappings.current_page+1)">Mapping berikutnya</button></div>
            <label>Operasi<select v-model="mode" :disabled="disabled || loading"><option value="create">Buat profil baru</option><option value="adopt">Adopsi profil yang cocok</option><option value="reconcile">Perbaiki profil terkelola</option></select></label>
            <label>Alasan<textarea v-model="reason" required maxlength="500" rows="2" :disabled="disabled || loading" /></label>
            <button type="submit" :disabled="disabled || loading || !mapping.trim() || !reason.trim()">Pratinjau</button>
            </template>
            <p v-else-if="mappings" class="empty-state">Tambahkan mapping profil untuk memulai.</p>
        </form>
        <div v-if="selected" class="admin-panel">
            <h4>Preview versi {{ selected.version }} · {{ selected.status }}</h4>
            <p>Berlaku sampai {{ new Date(selected.expires_at).toLocaleString('id-ID') }}.</p>
            <dl><template v-for="(value, key) in selected.desired" :key="key"><dt>{{ key }}</dt><dd>{{ value }}</dd></template></dl>
            <details><summary>Kondisi profil yang dibaca</summary><pre>{{ JSON.stringify(selected.preview, null, 2) }}</pre></details>
            <button v-if="selected.status === 'preview' && canManage" type="button" :disabled="disabled || loading" @click="confirm">Konfirmasi perubahan profil</button>
        </div>
        <p v-if="loading" role="status">Memuat operasi profil…</p>
        <div v-else-if="rows?.data.length" class="table-wrap">
            <table><thead><tr><th scope="col">Operasi</th><th scope="col">Versi</th><th scope="col">Status</th><th scope="col">Hasil</th><th scope="col">Detail</th></tr></thead>
                <tbody><tr v-for="row in rows.data" :key="row.id"><td>{{ row.mode }}</td><td>{{ row.version }}</td><td>{{ row.status }}</td><td>{{ row.last_error ?? (row.applied_at ? new Date(row.applied_at).toLocaleString('id-ID') : 'Menunggu verifikasi') }}</td><td><button type="button" class="secondary-button" :disabled="disabled || loading" @click="selected = row">Lihat</button></td></tr></tbody>
            </table>
            <div v-if="rows.last_page>1" class="admin-pagination"><button type="button" :disabled="loading || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" :disabled="loading || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        </div>
        <p v-else-if="!error && (!canManage || mappings?.data.length)">Belum ada operasi profil.</p>
    </section>
</template>
