<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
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
type View = Resource | 'profiles' | 'bindings' | 'import';
const view = ref<View>('nas');
const resource = ref<Resource>('nas');
const groups = computed<{label:string; views:View[]}[]>(() => [
    {label:'NAS', views:['nas']},
    {label:'Routing domain', views:['domains']},
    {label:'Alamat IP', views:['pools','exclusions','ipv6-pools','ipv6-reservations']},
    {label:'Profil', views:allScope.value ? ['mappings','profiles'] : ['mappings']},
    {label:'Provisioning', views:['intents','outbox']},
    {label:'Smart Binding', views:can('subscriptions.read') ? ['bindings'] : []},
    {label:'Impor', views:allScope.value && ['customers.read','subscriptions.read','catalog.read','billing.read','network.read'].every(can) ? ['import'] : []},
]);
const names:Record<View,string> = {
    nas:'NAS', domains:'Routing domain', pools:'Pool IPv4', exclusions:'Pengecualian',
    'ipv6-pools':'Pool IPv6', 'ipv6-reservations':'Reservasi IPv6', mappings:'Mapping profil',
    profiles:'Operasi profil', intents:'Reservasi', outbox:'Antrean', bindings:'Smart Binding', import:'Impor'
};
const group = computed(()=>groups.value.find(g=>g.views.includes(view.value)));
const addLabel = computed(()=>resource.value==='intents' ? 'Reservasi layanan' : 'Tambah '+(resource.value==='nas'?'NAS':names[resource.value].replace(/^./,s=>s.toLowerCase())));
const canAdd = computed(()=> canManage.value && (resource.value==='intents'
    ? can('subscriptions.read') : allScope.value && resource.value!=='outbox'));
const domains = ref<RecordRow[]>([]);
const panel = ref<HTMLDialogElement>();
const creating = ref(false);
const detail = ref<RecordRow|null>(null);
const visited = ref(new Set<View>());
const base = '/organizations/'+props.organization.id+'/network/';
function domainName(id?:string) { return domains.value.find(d=>d.id===id)?.name ?? '—'; }
function authority(value?:string) { return value==='local' ? 'MikroTik lokal' : value==='radius' ? 'RADIUS' : value ?? '—'; }
function rowName(row: RecordRow) {
    return row.name || row.pppoe_username || row.local_profile || row.target || row.network || row.ip_address || row.mac_address || names[resource.value];
}
function created(value:string) {
    const date=new Date(value);
    return Number.isNaN(date.valueOf()) ? '—' : date.toLocaleDateString('id-ID',{day:'numeric',month:'short',year:'numeric',timeZone:'Asia/Jakarta'});
}
function switchView(next:View) {
    if(navigationBusy.value || next===view.value || !groups.value.some(g=>g.views.includes(next))) return;
    view.value=next; notice.value=''; error.value=''; credentials.value=null;
    if(next==='profiles'||next==='bindings'||next==='import') {
        visited.value.add(next);
        return;
    }
    resource.value=next;
    void load();
}
function openPanel(row:RecordRow|null) {
    if(navigationBusy.value) return;
    creating.value=!row; detail.value=row; error.value=''; notice.value='';
    void nextTick(()=>panel.value?.showModal());
}
function closePanel() {
    if(navigationBusy.value) return;
    panel.value?.close(); detail.value=null; creating.value=false;
}
function saved() {
    panel.value?.close(); creating.value=false;
    notice.value='Rencana tersimpan.';
    void load();
}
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
        panel.value?.close(); creating.value=false; exclusion.value = ''; reason.value = ''; notice.value = 'Pengecualian tersimpan.';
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
    try {
        const [items, routing] = await Promise.all([
            request<Page<RecordRow>>(base+resource.value+'?page='+page),
            ['nas','pools','ipv6-pools'].includes(resource.value)
                ? request<Page<RecordRow>>(base+'domains?page=1').catch(()=>null)
                : null,
        ]);
        rows.value=items;
        domains.value=routing?.data ?? [];
        if (routing) {
            const ids = new Set(items?.data.map(row=>row.domain_id).filter(Boolean));
            for (let page=2; page<=routing.last_page; page++) {
                if (domains.value.filter(d=>ids.has(d.id)).length===ids.size) break;
                const more=await request<Page<RecordRow>>(base+'domains?page='+page).catch(()=>null);
                if (!more) break;
                domains.value.push(...more.data);
            }
        }
    }
    catch (e) { error.value = e instanceof Error ? e.message : 'Data jaringan tidak tersedia.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <div class="network-page">
        <div class="admin-heading">
            <h1>Jaringan</h1>
            <div v-if="view===resource" class="net-actions">
                <button type="button" class="secondary-button reload" aria-label="Muat ulang" title="Muat ulang"
                    :disabled="navigationBusy" @click="load(rows?.current_page ?? 1)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 4v6h-6M20 10a8.5 8.5 0 1 0-.6 6"/></svg>
                </button>
                <button v-if="canAdd" type="button" :disabled="navigationBusy" @click="openPanel(null)">
                    <svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M8 2v12M2 8h12"/></svg>
                    {{addLabel}}
                </button>
            </div>
        </div>
        <nav class="net-tabs" aria-label="Bagian jaringan">
            <template v-for="item in groups" :key="item.label">
                <button v-if="item.views.length" type="button" :aria-pressed="item.views.includes(view)"
                    :disabled="navigationBusy" @click="switchView(item.views[0])">
                    {{item.label}}<span v-if="item.views.length===1 && view===resource && item.views.includes(view) && rows">{{rows.total}}</span>
                </button>
            </template>
        </nav>
        <div v-if="group && group.views.length>1" class="net-options">
            <button v-for="key in group.views" :key="key" type="button" class="secondary-button"
                :aria-pressed="view===key" :disabled="navigationBusy" @click="switchView(key)">{{ names[key] }}</button>
        </div>
        <NetworkProfilePanel v-if="allScope && visited.has('profiles')" v-show="view==='profiles'"
            :active="view==='profiles'" :organization="organization" :disabled="navigationBusy" />
        <ObservedBindingPanel v-if="can('subscriptions.read') && visited.has('bindings')" v-show="view==='bindings'"
            :organization="organization" :disabled="navigationBusy" />
        <LegacyImportPanel v-if="groups.some(g=>g.views.includes('import')) && visited.has('import')" v-show="view==='import'"
            :organization="organization" :disabled="navigationBusy" />
        <template v-if="view===resource">
            <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
            <p v-if="error && !panel?.open" role="alert" class="form-error">{{error}}</p>
            <p v-if="loading && !rows" role="status">Memuat…</p>
            <template v-if="rows">
                <div v-if="rows.data.length" class="net-table">
                    <table :aria-label="names[resource]">
                        <thead><tr>
                            <th scope="col">{{resource==='nas'?'Nama NAS':names[resource]}}</th>
                            <th v-if="resource==='nas' || resource==='pools' || resource==='ipv6-pools'" scope="col">Routing domain</th>
                            <th v-if="resource==='nas'" scope="col">Autentikasi</th>
                            <th v-else-if="resource!=='domains'" scope="col">{{resource==='mappings'?'Grup RADIUS':resource==='intents'?'Rencana / diterapkan':resource==='outbox'?'Status':'Alokasi'}}</th>
                            <th scope="col" class="created">Ditambahkan</th>
                            <th scope="col" class="right">Aksi</th>
                        </tr></thead>
                        <tbody><tr v-for="row in rows.data" :key="row.id">
                            <td><button type="button" class="net-name" :disabled="navigationBusy" @click="openPanel(row)">
                                <svg v-if="resource==='nas'" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><rect x="2" y="9" width="20" height="10" rx="2"/><path d="M6 9V4m12 5V4M6 14h1m3 0h1m4 0h3"/></svg>
                                {{rowName(row)}}
                            </button>
                            <small v-if="row.network && row.name">{{row.network}}</small>
                            <small v-if="row.ip_address && row.pppoe_username">{{row.ip_address}}</small>
                            </td>
                            <td v-if="resource==='nas' || resource==='pools' || resource==='ipv6-pools'" data-label="Domain">{{domainName(row.domain_id)}}</td>
                            <td v-if="resource==='nas'" data-label="Autentikasi">{{authority(row.auth_authority)}}</td>
                            <td v-else-if="resource==='mappings'" data-label="RADIUS">{{row.radius_group}} · rev. {{row.product_revision}}</td>
                            <td v-else-if="resource==='intents'" data-label="Status">{{row.desired_state ?? '—'}} / {{row.applied_state ?? 'Belum diterapkan'}}</td>
                            <td v-else-if="resource==='outbox'" data-label="Status">{{row.status || '—'}}</td>
                            <td v-else-if="resource!=='domains'" data-label="Alokasi">{{row.delegation_length ? 'Delegasi /'+row.delegation_length : row.allocation_mode ?? row.kind ?? row.reason ?? '—'}}</td>
                            <td class="created">{{created(row.created_at)}}</td>
                            <td><div class="net-actions">
                                <button v-if="resource==='pools'" type="button" class="secondary-button" :disabled="navigationBusy" @click="showAvailability(row)">Kapasitas</button>
                                <button v-if="resource==='intents'" class="secondary-button" type="button" :disabled="navigationBusy" @click="chosen=row;credentials=null;note='';firstPeriod='';showManifest(row.id)">Kelola</button>
                                <button type="button" class="secondary-button" :disabled="navigationBusy" @click="openPanel(row)">{{resource==='nas' && canManage && allScope?'Inventaris':'Detail'}}</button>
                            </div></td>
                        </tr></tbody>
                    </table>
                </div>
                <p v-else class="empty-state">Belum ada data untuk {{names[resource]}}.</p>
                <div v-if="rows.last_page>1" class="admin-pagination">
                    <button class="secondary-button" type="button" :disabled="navigationBusy || rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button>
                    <span>{{ rows.current_page }} / {{ rows.last_page }}</span>
                    <button class="secondary-button" type="button" :disabled="navigationBusy || rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button>
                </div>
            </template>
            <dialog ref="panel" class="customer-drawer net-drawer" :class="{create:!detail}" aria-labelledby="network-detail" @cancel.prevent="closePanel">
                <section>
                    <div class="admin-heading"><h3 id="network-detail">{{detail?rowName(detail):addLabel}}</h3>
                        <button class="secondary-button" type="button" :disabled="navigationBusy" @click="closePanel">Tutup</button>
                    </div>
                    <template v-if="detail">
                        <dl class="net-meta">
                            <template v-if="detail.domain_id"><dt>Domain</dt><dd>{{domainName(detail.domain_id)}}</dd></template>
                            <template v-if="detail.auth_authority"><dt>Autentikasi</dt><dd>{{authority(detail.auth_authority)}}</dd></template>
                            <template v-if="detail.network"><dt>Jaringan</dt><dd>{{detail.network}} {{detail.allocation_mode}} {{detail.external_pool_name}}</dd></template>
                            <template v-if="detail.dynamic_pool"><dt>Pool dinamis</dt><dd>{{detail.dynamic_pool}} · {{detail.dynamic_network}}</dd></template>
                            <template v-if="detail.access_mode"><dt>Akses</dt><dd>{{detail.access_mode}} {{detail.mac_address}} {{detail.circuit_id}}</dd></template>
                            <template v-if="detail.ip_address"><dt>IP</dt><dd>{{detail.ip_address}}</dd></template>
                            <template v-if="detail.version"><dt>Versi</dt><dd>Rencana {{detail.version}} · diterapkan {{detail.applied_version??0}}</dd></template>
                            <template v-if="detail.activation_verified_at"><dt>Aktivasi terverifikasi</dt><dd>{{detail.activation_verified_at}}</dd></template>
                            <template v-if="detail.reason"><dt>Alasan</dt><dd>{{detail.reason}}</dd></template>
                            <dt>Ditambahkan</dt><dd>{{created(detail.created_at)}}</dd>
                        </dl>
                        <details><summary>ID teknis</summary><dl class="net-meta">
                            <dt>ID</dt><dd>{{detail.id}}</dd>
                            <template v-if="detail.domain_id"><dt>Domain</dt><dd>{{detail.domain_id}}</dd></template>
                            <template v-if="detail.nas_id"><dt>NAS</dt><dd>{{detail.nas_id}}</dd></template>
                            <template v-if="detail.intent_id"><dt>Rencana</dt><dd>{{detail.intent_id}}</dd></template>
                            <template v-if="detail.pool_id"><dt>Pool</dt><dd>{{detail.pool_id}}</dd></template>
                        </dl></details>
                        <NasInventoryPanel v-if="resource==='nas' && allScope && canManage" :key="detail.id" :organization-id="organization.id" :nas="detail" :disabled="navigationBusy" />
                    </template>
                    <template v-else-if="canAdd && creating">
                        <p v-if="error" class="form-error" role="alert">{{error}}</p>
                        <NetworkPlanEditor v-if="resource!=='exclusions' && resource!=='outbox'" :key="resource" :resource="resource"
                            :domains="domains" :organization-id="organization.id" :disabled="navigationBusy" @changed="saved" />
                        <form v-if="resource === 'exclusions' && canManage && allScope" class="identity-form" @submit.prevent="addExclusion">
            <label>ID pool (lihat menu Pool IP)<input v-model="poolId" required maxlength="36" :disabled="navigationBusy"></label>
            <label>Rentang CIDR (IPv4 /8–/32)<input v-model="exclusion" required maxlength="18" placeholder="192.168.100.1/32" :disabled="navigationBusy"></label>
            <label>Alasan<input v-model="reason" required maxlength="250" placeholder="Gateway / alamat terpakai" :disabled="navigationBusy"></label>
            <button type="submit" :disabled="navigationBusy">Simpan pengecualian</button>
        </form>
                    </template>
                </section>
            </dialog>
        <section v-if="availability" class="admin-section"><div class="admin-heading"><h3>{{availabilityPool}} — kapasitas IPv4</h3><button class="secondary-button" type="button" :disabled="navigationBusy" @click="availability=null">Tutup</button></div><p>{{availability.capacity}} host usable</p><template v-if="availability.remaining!==null"><p>{{availability.known_used}} tercatat terpakai/dikecualikan · {{availability.remaining}} sisa inventaris</p><p>Saran alamat: {{availability.next_ip??'Tidak tersedia'}}</p></template><p v-else>Pool dinamis: okupansi aktual harus dibaca dari NAS.</p><p>Ini bukan pemeriksaan perangkat aktif atau reservasi. Pastikan IP bebas di jaringan; validasi ulang ketika reservasi.</p></section>
        <section v-if="manifest" class="admin-section"><div class="admin-heading"><h3>Rencana dan hasil provisioning</h3><button class="secondary-button" type="button" :disabled="navigationBusy" @click="manifest = null;chosen=null;credentials=null">Tutup</button></div><details><summary>Manifest teknis</summary><pre class="manifest-json">{{ JSON.stringify(manifest, null, 2) }}</pre></details><template v-if="chosen"><NetworkCapabilityPanel :organization="organization" :intent="chosen" :disabled="navigationBusy" @changed="load()" /><div class="security-actions"><button v-if="can('network.provision')&&!chosen.released_at&&chosen.version===1&&!chosen.applied_version" type="button" :disabled="navigationBusy" @click="provision('queue')">Antrekan provisioning nonaktif</button><button v-if="can('network.credentials')&&(chosen.access_mode==='pppoe_fixed'||chosen.access_mode==='pppoe_dynamic')&&chosen.applied_version===chosen.version&&chosen.applied_version" class="secondary-button" type="button" :disabled="navigationBusy" @click="credentials?credentials=null:provision('credentials')">{{credentials?'Sembunyikan kredensial':'Lihat kredensial'}}</button></div><p v-if="credentials">Username: {{credentials.username}} · Password: {{credentials.password}}</p><form v-if="can('network.activate')&&chosen.version===1&&chosen.applied_version===1&&chosen.applied_state==='disabled'" class="identity-form admin-editor" @submit.prevent="provision('confirm-installation')"><label>Catatan pemasangan<textarea v-model="note" required maxlength="500" :disabled="navigationBusy"></textarea></label><label>Periode pertama<select v-model="firstPeriod" required :disabled="navigationBusy"><option value="">Pilih kebijakan</option><option value="prorata">Prorata</option><option value="free_until_anchor">Gratis sampai anchor</option></select></label><button type="submit" :disabled="navigationBusy">Konfirmasi pemasangan</button></form></template></section>
        </template>
    </div>
</template>
<style scoped>
.network-page { max-width:1320px; margin-inline:auto; }
.network-page h1 { margin:0; font-size:22px; letter-spacing:-.03em; }
.net-actions,.net-options,.net-tabs { display:flex; align-items:center; gap:8px; }
.net-actions { justify-content:flex-end; }
.net-actions .reload { display:grid; place-items:center; }
.admin-heading .net-actions button:not(.reload) { display:inline-flex; align-items:center; gap:6px; }
.net-tabs { border-bottom:1px solid var(--line); gap:20px; margin-bottom:18px; overflow:auto; scrollbar-width:thin; }
.net-tabs button { color:var(--sub); padding:10px 2px; white-space:nowrap; background:transparent; border:0; border-bottom:2px solid transparent; border-radius:0; font-weight:500; }
.net-tabs button[aria-pressed=true] { border-color:var(--accent); color:var(--accent); background:transparent; font-weight:650; }
.net-tabs button:focus-visible { outline-offset:-3px; }
.net-tabs button span { margin-left:6px; padding:2px 6px; background:var(--accent-soft); border-radius:5px; font-size:11px; }
.net-options { margin-bottom:14px; flex-wrap:wrap; }
.net-table { border:1px solid var(--line); border-radius:9px; background:var(--surface); overflow:hidden; }
.net-table th,.net-table td { padding:12px 18px; vertical-align:middle; }
.net-table th { font-weight:550; }
.net-table th.right { text-align:right; }
.net-table tr:last-child td { border-bottom:0; }
.net-table .created,.net-table small { color:var(--sub); }
.net-table small { display:block; font-size:12px; }
.net-table .net-name { padding:0; display:flex; align-items:center; gap:10px; border:0; background:none; color:var(--ink); font-weight:600; cursor:pointer; text-align:left; overflow-wrap:anywhere; }
.net-name svg { color:var(--accent); flex:none; }
.net-name:hover { text-decoration:underline; }
.network-page :deep(.admin-section:first-child),.network-page > :deep(section.admin-section) { padding-top:0; border-top:0; }
.network-page :deep(.admin-section > .admin-heading h3),.network-page :deep(.admin-panel > .admin-heading h3) { font-size:16px; }
.net-drawer.create { width:min(480px,100%); }
.net-drawer :deep(.identity-form) { max-width:none; }
.net-drawer :deep(.manual-id) { padding:0; min-height:24px; margin-top:-6px; justify-self:start; font-weight:500; background:none; border:0; color:var(--accent); }
.net-meta { display:grid; grid-template-columns:max-content minmax(0,1fr); gap:10px 24px; font-size:13px; }
.net-meta dt { color:var(--muted); }
.net-meta dd { margin:0; overflow-wrap:anywhere; user-select:all; }
@media(max-width:1000px) {
    .net-table .created { display:none; }
    .net-table th,.net-table td { padding:10px 12px; }
}
@media(max-width:700px) {
    .net-tabs { gap:16px; }
    .net-table table,.net-table tbody { display:block; }
    .net-table thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
    .net-table tr { display:grid; gap:6px; padding:10px 14px; }
    .net-table tr+tr { border-top:1px solid var(--line); }
    .net-table td { padding:0; border:0; min-width:0; }
    .net-table td[data-label]::before { content:attr(data-label); display:inline-block; width:105px; color:var(--muted); }
    .net-table .net-actions { margin-top:6px; justify-content:flex-start; }
    .net-actions { gap:5px; }
}
</style>
