<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ApiError, request } from './api';

type Resolver = { id: string; name: string; endpoint: string; role: 'primary' | 'secondary'; enabled: boolean };
type Profile = { id: string; subscription_id: string; mode: Mode; enabled: boolean; version: number; sync_state: 'pending' | 'synced' | 'drift' | 'failed'; source_identity: string; reason?: string };
type Mode = 'nonblocking_forwarding' | 'adblock' | 'security_adblock' | 'security_only' | 'nonblocking_recursion';
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const modes: { value: Mode; label: string }[] = [
    { value: 'nonblocking_forwarding', label: 'Forwarding tanpa pemblokiran' }, { value: 'adblock', label: 'Pemblokiran iklan' },
    { value: 'security_adblock', label: 'Keamanan + pemblokiran iklan' }, { value: 'security_only', label: 'Keamanan saja' },
    { value: 'nonblocking_recursion', label: 'Rekursi penuh tanpa pemblokiran' },
];
const canRead = computed(() => props.organization.permissions.includes('dns.read'));
const canManage = computed(() => props.organization.permissions.includes('dns.manage'));
const resolvers = ref<Resolver[]>([]); const profiles = ref<Profile[]>([]);
const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const resolverName = ref(''); const endpoint = ref(''); const role = ref<'primary' | 'secondary'>('primary');
const subscriptionId = ref(''); const mode = ref<Mode>('nonblocking_forwarding'); const enabled = ref(true);
const current = ref<Profile | null>(null); const lookupError = ref('');
const base = `/organizations/${props.organization.id}`;
const busy = computed(() => props.disabled || loading.value || saving.value);
function message(e: unknown) { return e instanceof ApiError && e.status === 403 ? 'Akses DNS tidak diizinkan (403).' : e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load() {
    loading.value = true; error.value = ''; resolvers.value = []; profiles.value = [];
    try {
        const [r, p] = await Promise.all([request<Resolver[]>(base + '/dns/resolvers'), request<{ data: Profile[] }>(base + '/dns/profiles')]);
        resolvers.value = r ?? []; profiles.value = p?.data ?? [];
    } catch (e) { error.value = message(e); }
    finally { loading.value = false; }
}
async function lookup() {
    if (!subscriptionId.value.trim()) return;
    lookupError.value = ''; current.value = null;
    try {
        const result = await request<Profile | null>(base + '/subscriptions/' + encodeURIComponent(subscriptionId.value.trim()) + '/dns-profile');
        current.value = result;
        if (result) { mode.value = result.mode; enabled.value = result.enabled; }
    } catch (e) { lookupError.value = message(e); }
}
async function save() {
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(base + '/subscriptions/' + encodeURIComponent(subscriptionId.value.trim()) + '/dns-profile', 'PUT', { mode: mode.value, enabled: enabled.value });
        notice.value = 'Profil DNS tersimpan. Sesi PPPoE tidak dihentikan atau dimulai ulang.';
        await lookup(); await load();
    } catch (e) { error.value = message(e); }
    finally { saving.value = false; }
}
async function reconcile() {
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(base + '/subscriptions/' + encodeURIComponent(subscriptionId.value.trim()) + '/dns-profile/reconcile', 'POST', {});
        notice.value = 'Identitas sumber direkonsiliasi.'; await lookup(); await load();
    } catch (e) { error.value = message(e); }
    finally { saving.value = false; }
}
async function addResolver() {
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(base + '/dns/resolvers', 'POST', { name: resolverName.value.trim(), endpoint: endpoint.value.trim(), role: role.value, enabled: true });
        resolverName.value = ''; endpoint.value = ''; notice.value = 'Resolver ditambahkan.'; await load();
    } catch (e) { error.value = message(e); }
    finally { saving.value = false; }
}
function statusLabel(state: Profile['sync_state']) { return ({ pending: 'Menunggu sync', synced: 'Tersinkron', drift: 'Drift', failed: 'Gagal' })[state]; }
onMounted(() => { if (canRead.value) void load(); });
</script>

<template>
    <section class="admin-editor section-gap" aria-labelledby="dns-heading" :aria-busy="loading">
        <div class="admin-heading"><div><h3 id="dns-heading">Smart DNS</h3><p>Kebijakan per layanan dan status kesepakatan resolver.</p></div>
            <button type="button" class="secondary-button" :disabled="busy || !canRead" @click="load">Muat ulang</button></div>
        <p v-if="!canRead" role="alert" class="form-error">Akses DNS tidak diizinkan.</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" role="status">Memuat profil dan resolver…</p>
        <template v-if="canRead && !loading && !error">
            <section class="section-gap" aria-labelledby="dns-resolvers-heading">
                <h4 id="dns-resolvers-heading">Resolver</h4>
                <p v-if="!resolvers.length" class="empty-state">Belum ada resolver. Profil tetap berstatus pending sampai resolver ditambahkan.</p>
                <ul v-else><li v-for="resolver in resolvers" :key="resolver.id">{{ resolver.name }} · {{ resolver.endpoint }} · {{ resolver.role }} · {{ resolver.enabled ? 'aktif' : 'nonaktif' }}</li></ul>
                <form v-if="canManage" class="identity-form" @submit.prevent="addResolver">
                    <label>Nama resolver<input v-model="resolverName" required maxlength="100" :disabled="busy"></label>
                    <label>Endpoint host:port<input v-model="endpoint" required maxlength="255" placeholder="dns.example.test:53" :disabled="busy"></label>
                    <label>Peran<select v-model="role" :disabled="busy"><option value="primary">Primary</option><option value="secondary">Secondary</option></select></label>
                    <button type="submit" :disabled="busy">Tambah resolver</button>
                </form>
            </section>
            <section class="section-gap" aria-labelledby="dns-profiles-heading">
                <h4 id="dns-profiles-heading">Profil per langganan</h4>
                <p v-if="!profiles.length" class="empty-state">Belum ada profil DNS.</p>
                <div v-else class="table-wrap"><table><thead><tr><th>Langganan</th><th>Mode</th><th>Versi</th><th>Status</th><th>Identitas sumber</th></tr></thead>
                    <tbody><tr v-for="profile in profiles" :key="profile.id"><td><button type="button" class="secondary-button" @click="subscriptionId = profile.subscription_id; void lookup()">{{ profile.subscription_id }}</button></td><td>{{ profile.mode }}</td><td>{{ profile.version }}</td><td><span class="status-badge">{{ statusLabel(profile.sync_state) }}<template v-if="profile.reason"> · {{ profile.reason }}</template></span></td><td>{{ profile.source_identity }}</td></tr></tbody></table></div>
            </section>
            <section class="section-gap" aria-labelledby="dns-subscription-heading"><h4 id="dns-subscription-heading">Atur profil langganan</h4>
                <form class="identity-form" @submit.prevent="lookup"><label>ID langganan<input v-model="subscriptionId" required maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label><button type="submit" class="secondary-button" :disabled="busy">Muat profil</button></form>
                <p v-if="lookupError" role="alert" class="form-error">{{ lookupError }}</p>
                <form v-if="subscriptionId && canManage" class="identity-form" @submit.prevent="save"><label>Mode<select v-model="mode" :disabled="busy"><option v-for="item in modes" :key="item.value" :value="item.value">{{ item.label }}</option></select></label>
                    <label class="check-row"><input v-model="enabled" type="checkbox" :disabled="busy"> Profil aktif</label><button type="submit" :disabled="busy">Simpan profil</button>
                    <button v-if="current" type="button" class="secondary-button" :disabled="busy" @click="reconcile">Rekonsiliasi identitas sumber</button></form>
            </section>
        </template>
    </section>
</template>
