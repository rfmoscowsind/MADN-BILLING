<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api, pendingWrites, request } from './api';
import CustomerWorkspace from './CustomerWorkspace.vue';
import CatalogWorkspace from './CatalogWorkspace.vue';
import InstallationQueue from './InstallationQueue.vue';
import WorkOrderWorkspace from './WorkOrderWorkspace.vue';
import AssetWorkspace from './AssetWorkspace.vue';
import FinanceWorkspace from './FinanceWorkspace.vue';
import NetworkWorkspace from './NetworkWorkspace.vue';
import DnsWorkspace from './DnsWorkspace.vue';
import NocWorkspace from './NocWorkspace.vue';
import OpticalWorkspace from './OpticalWorkspace.vue';
import TopologyWorkspace from './TopologyWorkspace.vue';
import OverviewWorkspace from './OverviewWorkspace.vue';
import AccessScopesWorkspace from './AccessScopesWorkspace.vue';
import AccessScopeEditor from './AccessScopeEditor.vue';
import CompensationWorkspace from './CompensationWorkspace.vue';
import TelemetryRetentionPanel from './TelemetryRetentionPanel.vue';
import HelpdeskWorkspace from './HelpdeskWorkspace.vue';
import NotificationWorkspace from './NotificationWorkspace.vue';
import HotspotWorkspace from './HotspotWorkspace.vue';
import { copyScope, unrestrictedScope, type AccessScope } from './access';
import type { TopologyOpenRequest } from './topology';

type Role = { id: number; name: string; version: number; permissions: string[] };
type RoleRef = { id: number; name: string };
type Member = { id: number; user_id: string; name: string; is_owner: boolean; version: number; access_scope: AccessScope; roles: RoleRef[] };
type AuditEvent = { id: number; event: string; actor_id: string | null; subject_id: string | null; details: unknown; created_at: string };
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
type Tab = 'overview' | 'access-scopes' | 'compensations' | 'retention' | 'roles' | 'members' | 'audit-events' | 'customers' | 'products' | 'installation-orders' | 'finance' | 'network' | 'dns' | 'noc' | 'optical' | 'topology' | 'helpdesk' | 'notifications' | 'hotspot' | 'work-orders' | 'assets';
const props = defineProps<{ organization: { id: number; is_owner: boolean; permissions: string[]; access_scope?: AccessScope }; disabled: boolean }>();
const tab = ref<Tab>('overview');
const permitted = (permission: string) => props.organization.permissions.includes(permission);
const canRole = (operation: string) => permitted('roles.manage') || permitted('roles.' + operation);
const canMember = (operation: string) => permitted('members.manage') || permitted('members.' + operation);
const topologyWorkspace = ref<{ canLeave: () => boolean } | null>(null);
const topologyRequest = ref<TopologyOpenRequest | null>(null);
const tabs = computed(() => ([
    { id: 'overview', label: 'Ringkasan', permission: 'billing.read' },
    { id: 'noc', label: 'NOC', permission: 'telemetry.read' },
    { id: 'network', label: 'Jaringan', permission: 'network.read' },
    { id: 'dns', label: 'DNS', permission: 'dns.read' },
    { id: 'topology', label: 'Topologi', permission: 'network.read' },
    { id: 'optical', label: 'Optik', permission: 'network.read' },
    { id: 'finance', label: 'Keuangan', permission: 'billing.read' },
    { id: 'helpdesk', label: 'Tiket', permission: 'helpdesk.read' },
    { id: 'notifications', label: 'Notifikasi', permission: 'notifications.read' },
    { id: 'installation-orders', label: 'Pemasangan', permission: 'orders.read' },
    { id: 'work-orders', label: 'Work Order', permission: 'workorders.read' },
    { id: 'assets', label: 'Aset', permission: 'assets.read' },
    { id: 'products', label: 'Paket', permission: 'catalog.read' },
    { id: 'customers', label: 'Pelanggan', permission: 'customers.read' },
    { id: 'compensations', label: 'Kompensasi', permission: 'billing.read' },
    { id: 'access-scopes', label: 'Area & POP', permission: 'organization.read' },
    { id: 'retention', label: 'Penyimpanan telemetry', permission: 'telemetry.read' },
    { id: 'hotspot', label: 'Hotspot', permission: 'hotspot.read' },
    { id: 'roles', label: 'Role', permission: 'roles.read' },
    { id: 'members', label: 'Anggota', permission: 'members.read' },
    { id: 'audit-events', label: 'Audit log', permission: 'audit.read' },
] as const).filter(item => {
    const hasPermission = item.id === 'hotspot' ? permitted('hotspot.read') || permitted('hotspot.manage') : props.organization.permissions.includes(item.permission);
    return hasPermission
        && (item.id !== 'installation-orders' || ['customers.read', 'subscriptions.read'].every(p => props.organization.permissions.includes(p)))
        && (item.id !== 'noc' || ['network.read', 'subscriptions.read'].every(p => props.organization.permissions.includes(p)))
        && (item.id !== 'topology' || props.organization.permissions.includes('subscriptions.read'))
        && (item.id !== 'overview' || ['payments.read','subscriptions.read'].every(permitted))
        && (item.id !== 'compensations' || props.organization.permissions.includes('subscriptions.read'))
        && (!['audit-events','retention','optical','topology'].includes(item.id) || props.organization.access_scope?.all || props.organization.is_owner);
}));
const tabGroupOrder = [
    { id: 'operasional', label: 'Operasional', ids: ['overview', 'helpdesk', 'notifications', 'installation-orders', 'work-orders', 'assets'] },
    { id: 'jaringan', label: 'Jaringan', ids: ['noc', 'network', 'dns', 'topology', 'optical', 'hotspot', 'retention'] },
    { id: 'pelanggan', label: 'Pelanggan & keuangan', ids: ['customers', 'products', 'finance', 'compensations'] },
    { id: 'admin', label: 'Administrasi', ids: ['access-scopes', 'roles', 'members', 'audit-events'] },
];
const tabGroups = computed(() => {
    const assigned = new Set(tabGroupOrder.flatMap(group => group.ids));
    return tabGroupOrder.map(group => ({
        ...group,
        items: tabs.value.filter(item => group.ids.includes(item.id)),
    })).map(group => group.id === 'operasional'
        ? { ...group, items: [...group.items, ...tabs.value.filter(item => !assigned.has(item.id))] }
        : group).filter(group => group.items.length);
});
const roles = ref<Role[]>([]);
const members = ref<Member[]>([]);
const events = ref<AuditEvent[]>([]);
const grants = ref<string[]>([]);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const notice = ref('');
const busy = computed(() => props.disabled || loading.value || saving.value || pendingWrites.value > 0);
const roleEditor = ref(false);
const editingRole = ref<number | null>(null);
const roleName = ref('');
const roleVersion = ref(1);
const memberScope = ref<AccessScope>(unrestrictedScope());
const rolePermissions = ref<string[]>([]);
const memberEditor = ref(false);
const editingMember = ref<Member | null>(null);
const memberId = ref('');
const verified = ref(false);
const selectedRoles = ref<RoleRef[]>([]);
const pickerRoles = ref<Role[]>([]);
const pickerPage = ref(1);
const pickerLast = ref(1);
const pickerLoading = ref(false);
const pickerError = ref('');
let loadVersion = 0;
let pickerVersion = 0;

const base = computed(() => '/organizations/' + props.organization.id);
function errorMessage(e: unknown) { return e instanceof Error ? e.message : 'Permintaan gagal.'; }
function clearRows() {
    roles.value = []; members.value = []; events.value = [];
    page.value = 1; lastPage.value = 1; total.value = 0;
}
function closeEditors() {
    roleEditor.value = false;
    memberEditor.value = false;
    roleName.value = '';
    rolePermissions.value = [];
    memberId.value = '';
    selectedRoles.value = [];
    verified.value = false;
    pickerVersion++;
    pickerLoading.value = false;
    pickerRoles.value = [];
    pickerError.value = '';
}

async function load(nextPage = 1) {
    const version = ++loadVersion;
    const currentTab = tab.value;
    error.value = '';
    loading.value = true;
    clearRows();
    if (['overview','access-scopes','compensations','retention'].includes(currentTab) || currentTab === 'customers' || currentTab === 'products' || currentTab === 'installation-orders' || currentTab === 'finance' || currentTab === 'network' || currentTab === 'dns' || currentTab === 'noc' || currentTab === 'optical' || currentTab === 'topology' || currentTab === 'helpdesk' || currentTab === 'notifications' || currentTab === 'hotspot' || currentTab === 'work-orders' || currentTab === 'assets') { loading.value = false; return; }
    try {
        const path = base.value + '/' + currentTab + '?page=' + nextPage;
        let result: Page<Role | Member | AuditEvent> | null;
        if (currentTab === 'roles') {
            const payload = await api<Page<Role>, { grantable_permissions: string[] }>(path);
            if (version !== loadVersion) return;
            result = payload.data ?? null;
            roles.value = payload.data?.data ?? [];
            grants.value = payload.meta?.grantable_permissions ?? [];
        } else if (currentTab === 'members') {
            const data = await request<Page<Member>>(path);
            if (version !== loadVersion) return;
            result = data;
            members.value = data?.data ?? [];
        } else {
            const data = await request<Page<AuditEvent>>(path);
            if (version !== loadVersion) return;
            result = data;
            events.value = data?.data ?? [];
        }
        if (!result) throw new Error('Data tidak tersedia.');
        if (nextPage > result.last_page) { await load(Math.max(1, result.last_page)); return; }
        page.value = result.current_page; lastPage.value = result.last_page; total.value = result.total;
    } catch (e) {
        if (version === loadVersion) { clearRows(); error.value = errorMessage(e); }
    } finally {
        if (version === loadVersion) loading.value = false;
    }
}
function canLeave(): boolean {
    return !busy.value && (tab.value !== 'topology' || !!topologyWorkspace.value?.canLeave());
}
defineExpose({ canLeave });
function chooseTab(next: Tab, openRequest: TopologyOpenRequest | null = null) {
    if (busy.value || (next !== tab.value && !canLeave())) return;
    closeEditors(); notice.value = ''; topologyRequest.value = next === 'topology' ? openRequest : null; tab.value = next; void load();
}
function openTopology(openRequest: TopologyOpenRequest): void {
    if (openRequest.organization_id !== props.organization.id || !tabs.value.some(item => item.id === 'topology')) return;
    chooseTab('topology', openRequest);
}
watch(() => props.organization.id, () => { topologyRequest.value = null; });
watch(tabs, list => {
    if (!list.some(item => item.id === tab.value)) tab.value = list[0]?.id ?? 'roles';
    closeEditors();
    if (list.length) void load();
    else { loadVersion++; clearRows(); loading.value = false; }
}, { immediate: true });

function openRole(role?: Role) {
    closeEditors(); error.value = ''; notice.value = '';
    editingRole.value = role?.id ?? null;
    roleName.value = role?.name ?? '';
    roleVersion.value = role?.version ?? 1;
    rolePermissions.value = [...(role?.permissions ?? [])];
    roleEditor.value = true;
}
async function mutate(action: () => Promise<unknown>, message: string) {
    if (busy.value) return;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await action();
        closeEditors();
        notice.value = message;
        await load(page.value);
    } catch (e) { error.value = errorMessage(e); }
    finally { saving.value = false; }
}
async function saveRole() {
    const id = editingRole.value;
    await mutate(() => request(base.value + '/roles' + (id === null ? '' : '/' + id), id === null ? 'POST' : 'PATCH', {
        name: roleName.value.trim(), permissions: rolePermissions.value, ...(id === null ? {} : { expected_version: roleVersion.value }),
    }), id === null ? 'Role dibuat.' : 'Role diperbarui.');
}
async function deleteRole(role: Role) {
    if (!window.confirm('Hapus role "' + role.name + '"? Semua assignment role ini ikut dilepas.')) return;
    await mutate(() => request(base.value + '/roles/' + role.id, 'DELETE'), 'Role dihapus.');
}

async function loadPicker(next = 1) {
    const version = ++pickerVersion;
    pickerLoading.value = true; pickerError.value = ''; pickerRoles.value = [];
    try {
        const result = await request<Page<Role>>(base.value + '/roles?page=' + next);
        if (version !== pickerVersion) return;
        if (!result) throw new Error('Daftar role tidak tersedia.');
        pickerRoles.value = result.data; pickerPage.value = result.current_page; pickerLast.value = result.last_page;
    } catch (e) {
        if (version === pickerVersion) pickerError.value = errorMessage(e);
    } finally {
        if (version === pickerVersion) pickerLoading.value = false;
    }
}
function openMember(member?: Member) {
    closeEditors(); error.value = ''; notice.value = '';
    editingMember.value = member ?? null;
    memberId.value = member?.user_id ?? '';
    selectedRoles.value = [...(member?.roles ?? [])];
    memberScope.value = copyScope(member?.access_scope ?? props.organization.access_scope ?? {all:props.organization.is_owner,area_ids:[],pop_ids:[],nas_ids:[],assignee_ids:[]});
    memberEditor.value = true;
    void loadPicker();
}
function hasRole(id: number) { return selectedRoles.value.some(role => role.id === id); }
function toggleRole(role: RoleRef) {
    if (hasRole(role.id)) selectedRoles.value = selectedRoles.value.filter(item => item.id !== role.id);
    else if (selectedRoles.value.length < 50) selectedRoles.value.push({ id: role.id, name: role.name });
}
async function saveMember() {
    const member = editingMember.value;
    if (!member && !verified.value) return;
    const role_ids = selectedRoles.value.map(role => role.id);
    await mutate(() => member
        ? request(base.value + '/members/' + member.id + '/roles', 'PUT', { role_ids, access_scope: memberScope.value, expected_version: member.version })
        : request(base.value + '/members', 'POST', { user_id: memberId.value.trim(), role_ids, access_scope: memberScope.value }),
    member ? 'Assignment role diperbarui.' : 'Anggota ditambahkan.');
}
async function removeMember(member: Member) {
    if (!window.confirm('Lepas akses organisasi untuk "' + member.name + '"? Akun global tidak dihapus.')) return;
    await mutate(() => request(base.value + '/members/' + member.id, 'DELETE'), 'Akses anggota dilepas.');
}
function displayTime(value: string) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) + ' WIB';
}
</script>

<template>
    <div class="workspace-shell">
        <aside class="workspace-sidebar">
            <div v-for="group in tabGroups" :key="group.id" class="sidebar-group">
                <p class="sidebar-label">{{ group.label }}</p>
                <nav class="admin-tabs" aria-label="Menu administrasi organisasi">
                    <button v-for="item in group.items" :key="item.id" type="button" class="secondary-button"
                        :aria-pressed="tab === item.id" :disabled="busy" @click="chooseTab(item.id)">{{ item.label }}</button>
                </nav>
            </div>
        </aside>
        <section class="workspace-content">
        <OverviewWorkspace v-if="tab === 'overview'" :organization="organization" :disabled="disabled" />
        <AccessScopesWorkspace v-else-if="tab === 'access-scopes'" :organization="organization" :disabled="disabled" />
        <CompensationWorkspace v-else-if="tab === 'compensations'" :organization="organization" :disabled="disabled" />
        <TelemetryRetentionPanel v-else-if="tab === 'retention'" :organization="organization" :disabled="disabled" />
        <HotspotWorkspace v-else-if="tab === 'hotspot'" :organization="organization" :disabled="disabled" />
        <CustomerWorkspace v-else-if="tab === 'customers'" :organization="organization" :disabled="disabled" />
        <CatalogWorkspace v-else-if="tab === 'products'" :organization="organization" :disabled="disabled" />
        <InstallationQueue v-else-if="tab === 'installation-orders'" :organization="organization" :disabled="disabled" />
        <WorkOrderWorkspace v-else-if="tab === 'work-orders'" :organization="organization" :disabled="disabled" />
        <AssetWorkspace v-else-if="tab === 'assets'" :organization="organization" :disabled="disabled" />
        <FinanceWorkspace v-else-if="tab === 'finance'" :organization="organization" :disabled="disabled" />
        <HelpdeskWorkspace v-else-if="tab === 'helpdesk'" :organization="organization" :disabled="disabled" />
        <NotificationWorkspace v-else-if="tab === 'notifications'" :organization="organization" :disabled="disabled" />
        <NetworkWorkspace v-else-if="tab === 'network'" :organization="organization" :disabled="disabled" />
        <DnsWorkspace v-else-if="tab === 'dns'" :organization="organization" :disabled="disabled" />
        <NocWorkspace v-else-if="tab === 'noc'" :organization="organization" :disabled="disabled" @open-topology="openTopology" />
        <OpticalWorkspace v-else-if="tab === 'optical'" :organization="organization" :disabled="disabled" />
        <TopologyWorkspace v-else-if="tab === 'topology'" ref="topologyWorkspace" :organization="organization" :disabled="disabled" :open-request="topologyRequest" @open-handled="topologyRequest = null" />
        <template v-else>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <div class="admin-toolbar">
            <p aria-live="polite">{{ loading ? 'Memuat data…' : total + ' record' }}</p>
            <div class="security-actions">
                <button v-if="canRole('create') && tab === 'roles' && !error && !loading" type="button" :disabled="busy" @click="openRole()">Tambah role</button>
                <button v-if="canMember('create') && tab === 'members' && !error && !loading" type="button" :disabled="busy" @click="openMember()">Tambah anggota</button>
                <button type="button" class="secondary-button" :disabled="busy" @click="load(page)">Muat ulang</button>
            </div>
        </div>

        <form v-if="roleEditor && (editingRole === null ? canRole('create') : canRole('edit')) && tab === 'roles'" class="identity-form admin-editor" @submit.prevent="saveRole">
            <h4>{{ editingRole === null ? 'Role baru' : 'Edit role' }}</h4>
            <label>Nama role<input v-model="roleName" required maxlength="100" :disabled="busy"></label>
            <fieldset :disabled="busy">
                <legend>Permission</legend>
                <label v-for="permission in grants" :key="permission" class="check-row">
                    <input v-model="rolePermissions" type="checkbox" :value="permission"> {{ permission }}
                </label>
                <p v-if="!grants.length">Permission belum tersedia. Muat ulang daftar role.</p>
            </fieldset>
            <p>Permission yang dapat diberikan mengikuti hak Anda. Hak owner tetap terlindungi.</p>
            <div class="security-actions">
                <button type="submit" :disabled="busy || !grants.length">Simpan role</button>
                <button type="button" class="secondary-button" :disabled="busy" @click="closeEditors">Batal</button>
            </div>
        </form>

        <form v-if="memberEditor && (editingMember ? canMember('edit') : canMember('create')) && tab === 'members'" class="identity-form admin-editor" @submit.prevent="saveMember">
            <h4>{{ editingMember ? 'Edit role: ' + editingMember.name : 'Tambah anggota' }}</h4>
            <template v-if="!editingMember">
                <label>ID akun terverifikasi<input v-model="memberId" required maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label>
                <p>Minta ID dari akun yang sudah terverifikasi. Ini memberi akses staf organisasi, bukan binding pelanggan.</p>
                <label class="check-row"><input v-model="verified" type="checkbox" required :disabled="busy"> Saya sudah memeriksa identitas dan otorisasi anggota.</label>
            </template>
            <fieldset :disabled="busy || pickerLoading">
                <legend>Role dipilih ({{ selectedRoles.length }}/50)</legend>
                <div v-if="selectedRoles.length" class="selected-role-list">
                    <button v-for="role in selectedRoles" :key="role.id" class="secondary-button" type="button" @click="toggleRole(role)" :aria-label="'Lepas role ' + role.name">{{ role.name }} ×</button>
                </div>
                <p v-else>Tanpa role, anggota tidak memiliki permission.</p>
                <p v-if="pickerError" class="form-error" role="alert">{{ pickerError }}</p>
                <p v-else-if="pickerLoading">Memuat role…</p>
                <p v-else-if="!pickerRoles.length">Belum ada role yang tersedia.</p>
                <label v-for="role in pickerRoles" :key="role.id" class="check-row">
                    <input type="checkbox" :checked="hasRole(role.id)" :disabled="!hasRole(role.id) && selectedRoles.length >= 50" @change="toggleRole(role)"> {{ role.name }}
                </label>
                <div class="admin-pagination">
                    <button type="button" class="secondary-button" :disabled="pickerPage <= 1 || pickerLoading" @click="loadPicker(pickerPage - 1)">Sebelumnya</button>
                    <span>{{ pickerPage }} / {{ pickerLast }}</span>
                    <button type="button" class="secondary-button" :disabled="pickerPage >= pickerLast || pickerLoading" @click="loadPicker(pickerPage + 1)">Berikutnya</button>
                    <button v-if="pickerError" type="button" class="secondary-button" @click="loadPicker(pickerPage)">Coba lagi</button>
                </div>
            </fieldset>
            <AccessScopeEditor v-model="memberScope" :organization="organization" :disabled="busy" />
            <div class="security-actions">
                <button type="submit" :disabled="busy || pickerLoading || !!pickerError || (!editingMember && !verified)">Simpan anggota</button>
                <button type="button" class="secondary-button" :disabled="busy" @click="closeEditors">Batal</button>
            </div>
        </form>

        <template v-if="!loading && !error">
            <ul v-if="tab === 'roles'" class="admin-records">
                <li v-for="role in roles" :key="role.id">
                    <div><strong>{{ role.name }}</strong><p>{{ role.permissions.join(', ') || 'Tanpa permission' }}</p></div>
                    <div v-if="canRole('edit') || canRole('delete')" class="record-actions">
                        <button v-if="canRole('edit')" type="button" class="secondary-button" :disabled="busy" @click="openRole(role)">Edit</button>
                        <button v-if="canRole('delete')" type="button" class="danger-button" :disabled="busy" @click="deleteRole(role)">Hapus</button>
                    </div>
                </li>
                <li v-if="!roles.length">Belum ada role.</li>
            </ul>
            <ul v-else-if="tab === 'members'" class="admin-records">
                <li v-for="member in members" :key="member.id">
                    <div>
                        <strong>{{ member.name }}</strong>
                        <p>{{ member.is_owner ? 'Owner (terlindungi)' : member.roles.map(role => role.name).join(', ') || 'Tanpa role' }}</p>
<p>{{member.access_scope.all ? 'Seluruh organisasi' : 'Cakupan terbatas'}}</p>
                        <p class="account-id">{{ member.user_id }}</p>
                    </div>
                    <div v-if="(canMember('edit') || canMember('delete')) && !member.is_owner" class="record-actions">
                        <button v-if="canMember('edit')" type="button" class="secondary-button" :disabled="busy" @click="openMember(member)">Edit role</button>
                        <button v-if="canMember('delete')" type="button" class="danger-button" :disabled="busy" @click="removeMember(member)">Lepas</button>
                    </div>
                </li>
                <li v-if="!members.length">Belum ada anggota.</li>
            </ul>
            <ol v-else class="admin-records">
                <li v-for="event in events" :key="event.id">
                    <div>
                        <strong>{{ event.event }}</strong><p>{{ displayTime(event.created_at) }} · #{{ event.id }}</p>
                        <details><summary>Detail audit</summary>
                            <p class="account-id">Aktor: {{ event.actor_id ?? 'Sistem/operator' }}</p>
                            <p class="account-id">Subjek: {{ event.subject_id ?? '—' }}</p>
                            <pre>{{ JSON.stringify(event.details, null, 2) }}</pre>
                        </details>
                    </div>
                </li>
                <li v-if="!events.length">Belum ada audit log.</li>
            </ol>
            <div v-if="lastPage > 1" class="admin-pagination">
                <button type="button" class="secondary-button" :disabled="busy || page <= 1" @click="load(page - 1)">Sebelumnya</button>
                <span>Halaman {{ page }} / {{ lastPage }}</span>
                <button type="button" class="secondary-button" :disabled="busy || page >= lastPage" @click="load(page + 1)">Berikutnya</button>
            </div>
        </template>
        </template>
        </section>
    </div>
</template>
