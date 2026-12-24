<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { pendingWrites, request } from './api';
import type { Page } from './catalog';
import ObservedBindingPanel from './ObservedBindingPanel.vue';
import LegacyImportPanel from './LegacyImportPanel.vue';
import NetworkPlanEditor from './NetworkPlanEditor.vue';
import NetworkProfilePanel from './NetworkProfilePanel.vue';
import NasInventoryPanel from './NasInventoryPanel.vue';
import NetworkCapabilityPanel from './NetworkCapabilityPanel.vue';
type Resource = 'domains' | 'nas' | 'pools' | 'mappings' | 'intents' | 'outbox' | 'exclusions' | 'ipv6-pools' | 'ipv6-reservations';
type RecordRow = { nas_id?:string; ipv6_pd_prefix?:string|null; ipv6_observed_at?:string|null; released_at?:string|null; delegation_length?:number; kind?:string; pool_id?:string; id: string; created_at: string; name?: string; domain_id?: string; network?: string; auth_authority?: string; local_profile?: string; radius_group?: string; pppoe_username?: string; ip_address?: string|null; access_mode?:string; dynamic_pool?:string|null; dynamic_network?:string|null; mac_address?:string|null; circuit_id?:string|null; allocation_mode?:string; external_pool_name?:string|null; desired_state?: string; status?: string; target?: string; reason?: string; intent_id?: string; product_revision?: number; version?:number; applied_version?:number; applied_state?:string|null; activation_verified_at?:string|null };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: { all: boolean } }; disabled: boolean }>();
const options: { value: Resource; label: string }[] = [{ value: 'domains', label: 'Routing domain' }, { value: 'nas', label: 'NAS' }, { value: 'pools', label: 'Pool IP' }, { value: 'mappings', label: 'Mapping profil' }, { value: 'intents', label: 'Reservasi / rencana' }, { value: 'outbox', label: 'Outbox' }, { value: 'exclusions', label: 'IP dikecualikan' }, {value:'ipv6-pools',label:'Pool IPv6'}, {value:'ipv6-reservations',label:'Reservasi IPv6'}];
const resource = ref<Resource>('nas');
const inventoryNas = ref<RecordRow | null>(null);
const rows = ref<Page<RecordRow> | null>(null);
const loading = ref(false);
const navigationBusy = computed(() => props.disabled || loading.value || pendingWrites.value > 0);
const error = ref('');
const notice = ref('');
const poolId = ref('');
const exclusion = ref('');
const reason = ref('');
const manifest = ref<unknown>(null);
const availability = ref<{capacity:number;known_used:number|null;remaining:number|null;next_ip:string|null;inventory_only:boolean}|null>(null);
const availabilityPool = ref('');
async function showAvailability(row:RecordRow){
    if(loading.value||props.disabled)return;
    loading.value=true;error.value='';availability.value=null;availabilityPool.value=row.name??row.id;
    try{availability.value=await request('/organizations/'+props.organization.id+'/network/pools/'+row.id+'/availability');}
    catch(e){error.value=e instanceof Error?e.message:'Ketersediaan IP belum dapat dimuat.';}
    finally{loading.value=false;}
}
const chosen=ref<RecordRow|null>(null); const note=ref(''); const firstPeriod=ref(''); const credentials=ref<{username:string;password:string}|null>(null);
function can(p:string){return props.organization.permissions.includes(p);}
async function provision(action:'queue'|'confirm-installation'|'credentials'){
    if(!chosen.value||loading.value||props.disabled)return;
    if(action==='confirm-installation'&& !window.confirm('Konfirmasi pemasangan dan antrekan aktivasi jaringan?'))return;
    loading.value=true;error.value='';notice.value='';credentials.value=null;
    const id=chosen.value.id;
    try{const data=await request<RecordRow & {username:string;password:string}>('/organizations/'+props.organization.id+'/network/intents/'+id+'/'+action,'POST',action==='queue'?{expected_version:1}:action==='confirm-installation'?{expected_version:1,note:note.value.trim(),first_period:firstPeriod.value}:{});
        if(action==='credentials'){if(data)credentials.value={username:data.username,password:data.password};}
        else{notice.value='Perintah dicatat. Hasil aktual mengikuti worker jaringan.';await load();}
    }catch(e){error.value=e instanceof Error?e.message:'Permintaan gagal.';}finally{loading.value=false;}
}
const canManage = computed(() => props.organization.permissions.includes('network.manage'));
const allScope = computed(() => props.organization.access_scope?.all !== false);
async function addExclusion() {
    if (loading.value || props.disabled || !canManage.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        await request('/organizations/' + props.organization.id + '/network/exclusions', 'POST', { pool_id: poolId.value.trim(), network: exclusion.value.trim(), reason: reason.value.trim() });
        exclusion.value = ''; reason.value = ''; notice.value = 'Exclusion tersimpan.';
        await load();
    } catch (e) { error.value = e instanceof Error ? e.message : 'Gagal menyimpan.'; }
    finally { loading.value = false; }
}
async function showManifest(id: string) {
    loading.value = true; error.value = ''; manifest.value = null;
    try { manifest.value = await request('/organizations/' + props.organization.id + '/network/intents/' + id + '/manifest'); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Manifest belum tersedia.'; }
    finally { loading.value = false; }
}
async function load(page = 1) {
    loading.value = true; rows.value = null; manifest.value = null; availability.value=null; chosen.value=null;credentials.value=null;error.value = '';
    try { rows.value = await request<Page<RecordRow>>('/organizations/' + props.organization.id + '/network/' + resource.value + '?page=' + page); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Data jaringan tidak tersedia.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <div>
        <div class="admin-heading"><h3>Inventaris dan rencana jaringan</h3><button type="button" class="secondary-button" :disabled="navigationBusy" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div>
        <p>Data inventaris dan status sinkronisasi. Perubahan perangkat hanya berjalan jika adapter dan organisasi diaktifkan di konfigurasi server.</p>
        <div class="customer-filter"><label>Tampilkan<select v-model="resource" :disabled="navigationBusy" @change="load()"><option v-for="item in options" :key="item.value" :value="item.value">{{ item.label }}</option></select></label></div>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <NetworkPlanEditor v-if="canManage && (allScope || resource==='intents') && (resource==='domains'||resource==='nas'||resource==='pools'||resource==='mappings'||resource==='ipv6-pools'||resource==='ipv6-reservations'||(resource==='intents'&&can('subscriptions.read')))" :key="resource" :resource="resource" :organization-id="organization.id" :disabled="navigationBusy" @changed="load()" />
        <form v-if="resource === 'exclusions' && canManage && allScope" class="identity-form admin-editor" @submit.prevent="addExclusion">
            <label>ID pool (lihat menu Pool IP)<input v-model="poolId" required maxlength="36" :disabled="navigationBusy"></label>
            <label>Rentang CIDR (IPv4 /8–/32)<input v-model="exclusion" required maxlength="18" placeholder="192.168.100.1/32" :disabled="navigationBusy"></label>
            <label>Alasan<input v-model="reason" required maxlength="250" placeholder="Gateway / alamat terpakai" :disabled="navigationBusy"></label>
            <button type="submit" :disabled="navigationBusy">Tambah exclusion</button>
        </form>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="loading" aria-live="polite">Memuat data…</p>
        <template v-if="rows">
            <p>{{ rows.total }} record</p>
            <ul class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{ row.name ?? row.pppoe_username ?? row.local_profile ?? row.target ?? row.id }}</strong><p v-if="row.network">{{ row.network }} · {{row.allocation_mode??''}} {{row.external_pool_name??''}}</p><p v-if="row.delegation_length">Delegasi /{{row.delegation_length}}</p><p v-if="row.kind">{{row.kind}} · rencana saja</p><p v-if="row.pool_id">Pool: {{row.pool_id}}</p><p v-if="row.intent_id">Intent: {{row.intent_id}}</p><p v-if="row.dynamic_pool">Dynamic {{row.dynamic_pool}} · {{row.dynamic_network}}</p><p v-if="row.mac_address">{{row.access_mode}} · {{row.mac_address}} · {{row.circuit_id}}</p><p v-if="row.ip_address">{{ row.ip_address }} · {{ row.desired_state }}</p><p v-if="row.version">Versi rencana {{row.version}} · diterapkan {{row.applied_version??0}} · {{row.applied_state??'Belum diterapkan'}}</p><p v-if="row.activation_verified_at">Aktivasi terverifikasi: {{row.activation_verified_at}}</p><p v-if="row.auth_authority">Authority rencana: {{ row.auth_authority }}</p><p v-if="row.radius_group">RADIUS group: {{ row.radius_group }} · revisi {{ row.product_revision }}</p><p v-if="row.status || row.reason">{{ row.status }} {{ row.reason }}</p><p v-if="row.domain_id" class="account-id">Domain: {{ row.domain_id }}</p><p class="account-id">{{ row.id }}</p></div><button v-if="resource === 'pools'" type="button" class="secondary-button" :disabled="navigationBusy" @click="showAvailability(row)">Cek kapasitas</button><button v-if="resource === 'intents'" class="secondary-button" type="button" :disabled="navigationBusy" @click="chosen=row;credentials=null;note='';firstPeriod='';showManifest(row.id)">Kelola</button><button v-if="resource==='nas' && allScope && canManage" type="button" class="secondary-button" :disabled="navigationBusy" @click="inventoryNas=row">Inventaris perangkat</button></li><li v-if="!rows.data.length">Belum ada record.</li></ul>
            <div class="admin-pagination"><button class="secondary-button" type="button" :disabled="navigationBusy || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button class="secondary-button" type="button" :disabled="navigationBusy || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        </template>
        <section v-if="availability" class="admin-section"><div class="admin-heading"><h3>{{availabilityPool}} — kapasitas IPv4</h3><button class="secondary-button" type="button" :disabled="navigationBusy" @click="availability=null">Tutup</button></div><p>{{availability.capacity}} host usable</p><template v-if="availability.remaining!==null"><p>{{availability.known_used}} tercatat terpakai/dikecualikan · {{availability.remaining}} sisa inventaris</p><p>Saran alamat: {{availability.next_ip??'Tidak tersedia'}}</p></template><p v-else>Pool dinamis: okupansi aktual harus dibaca dari NAS.</p><p>Ini bukan pemeriksaan perangkat aktif atau reservasi. Pastikan IP bebas di jaringan; validasi ulang ketika reservasi.</p></section>
        <section v-if="manifest" class="admin-section"><div class="admin-heading"><h3>Rencana dan hasil provisioning</h3><button class="secondary-button" type="button" :disabled="navigationBusy" @click="manifest = null;chosen=null;credentials=null">Tutup</button></div><pre class="manifest-json">{{ JSON.stringify(manifest, null, 2) }}</pre><template v-if="chosen"><NetworkCapabilityPanel :organization="organization" :intent="chosen" :disabled="navigationBusy" @changed="load()" /><div class="security-actions"><button v-if="can('network.provision')&&!chosen.released_at&&chosen.version===1&&!chosen.applied_version" type="button" :disabled="navigationBusy" @click="provision('queue')">Antrekan provisioning nonaktif</button><button v-if="can('network.credentials')&&(chosen.access_mode==='pppoe_fixed'||chosen.access_mode==='pppoe_dynamic')&&chosen.applied_version===chosen.version&&chosen.applied_version" class="secondary-button" type="button" :disabled="navigationBusy" @click="credentials?credentials=null:provision('credentials')">{{credentials?'Sembunyikan kredensial':'Lihat kredensial'}}</button></div><p v-if="credentials">Username: {{credentials.username}} · Password: {{credentials.password}}</p><form v-if="can('network.activate')&&chosen.version===1&&chosen.applied_version===1&&chosen.applied_state==='disabled'" class="identity-form admin-editor" @submit.prevent="provision('confirm-installation')"><label>Catatan pemasangan<textarea v-model="note" required maxlength="500" :disabled="navigationBusy"></textarea></label><label>Periode pertama<select v-model="firstPeriod" required :disabled="navigationBusy"><option value="">Pilih kebijakan</option><option value="prorata">Prorata</option><option value="free_until_anchor">Gratis sampai anchor</option></select></label><button type="submit" :disabled="navigationBusy">Konfirmasi pemasangan</button></form></template></section>
        <NasInventoryPanel v-if="inventoryNas && allScope && canManage" :key="inventoryNas.id" :organization-id="organization.id" :nas="inventoryNas" :disabled="navigationBusy" />
        <NetworkProfilePanel v-if="allScope" :organization="organization" :disabled="navigationBusy" />
        <ObservedBindingPanel v-if="can('subscriptions.read')" :organization="organization" :disabled="navigationBusy" />
        <LegacyImportPanel v-if="allScope && ['customers.read','subscriptions.read','catalog.read','billing.read','network.read'].every(can)" :organization="organization" :disabled="navigationBusy" />
    </div>
</template>
