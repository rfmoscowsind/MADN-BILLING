<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { pendingWrites, request } from './api';
import SubscriptionWorkspace from './SubscriptionWorkspace.vue';
import BillingPolicyPanel from './BillingPolicyPanel.vue';
import PortalBindingPanel from './PortalBindingPanel.vue';
import LocationScopeFields from './LocationScopeFields.vue';
import type { AccessScope } from './access';

type Segment = 'residential' | 'business';
type Customer = { id: string; name: string; segment: Segment; phone: string | null; email: string | null; version: number };
type Location = { id: string; customer_id: string; label: string; address: string; version: number; area_scope_id: string | null; pop_scope_id: string | null };
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: AccessScope }; disabled: boolean }>();
const base = computed(() => '/organizations/' + props.organization.id + '/customers');
const canCreate = computed(() => ['customers.manage', 'customers.create'].some(p => props.organization.permissions.includes(p)) && (props.organization.access_scope?.all || (!props.organization.access_scope?.nas_ids.length && !props.organization.access_scope?.assignee_ids.length)));
const canEdit = computed(() => ['customers.manage', 'customers.edit'].some(p => props.organization.permissions.includes(p)));
const restricted = computed(() => props.organization.access_scope?.all === false);
const customers = ref<Customer[]>([]);
const locations = ref<Location[]>([]);
const drawer = ref<HTMLDialogElement>();
const selected = ref<Customer | null>(null);
const q = ref('');
const segmentFilter = ref<'' | Segment>('');
const activeQuery = ref('');
const activeSegment = ref<'' | Segment>('');
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const locationPage = ref(1);
const locationLast = ref(1);
const locationTotal = ref(0);
const loading = ref(false);
const loadingLocations = ref(false);
const saving = ref(false);
const error = ref('');
const locationError = ref('');
const notice = ref('');
const busy = computed(() => props.disabled || loading.value || loadingLocations.value || saving.value || pendingWrites.value > 0);
const customerForm = ref(false);
const editingCustomer = ref<Customer | null>(null);
const name = ref('');
const segment = ref<Segment>('residential');
const phone = ref('');
const email = ref('');
const locationForm = ref(false);
const serviceLocation = ref<Location | null>(null);
const editingLocation = ref<Location | null>(null);
const label = ref('');
const address = ref('');
const area = ref('');
const pop = ref('');
const portalOpen = ref(false);
let listVersion = 0;
let detailVersion = 0;

function message(e: unknown) { return e instanceof Error ? e.message : 'Permintaan gagal.'; }
function segmentLabel(value: Segment) { return value === 'business' ? 'Bisnis' : 'Residensial'; }
function clearDetail() {
    detailVersion++;
    drawer.value?.close();
    selected.value = null; serviceLocation.value = null; portalOpen.value = false; locations.value = []; locationForm.value = false;
    locationError.value = ''; locationTotal.value = 0; locationPage.value = 1; locationLast.value = 1;
    loadingLocations.value = false;
}
async function load(next = 1) {
    const version = ++listVersion;
    loading.value = true; error.value = ''; customers.value = []; total.value = 0;
    try {
        const params = new URLSearchParams({ page: String(next) });
        if (activeQuery.value) params.set('q', activeQuery.value);
        if (activeSegment.value) params.set('segment', activeSegment.value);
        const result = await request<Page<Customer>>(base.value + '?' + params);
        if (version !== listVersion) return;
        if (!result) throw new Error('Daftar pelanggan tidak tersedia.');
        if (next > result.last_page) { await load(Math.max(1, result.last_page)); return; }
        customers.value = result.data; page.value = result.current_page; lastPage.value = result.last_page; total.value = result.total;
    } catch (e) {
        if (version === listVersion) { error.value = message(e); clearDetail(); }
    } finally {
        if (version === listVersion) loading.value = false;
    }
}
function applyFilter() {
    if (busy.value) return;
    customerForm.value = false; clearDetail(); notice.value = '';
    activeQuery.value = q.value.trim(); activeSegment.value = segmentFilter.value;
    void load();
}

async function loadLocations(customer: Customer, next = 1) {
    const version = ++detailVersion;
    loadingLocations.value = true; locationError.value = ''; locations.value = []; serviceLocation.value = null; locationTotal.value = 0;
    try {
        const result = await request<Page<Location>>(base.value + '/' + customer.id + '/locations?page=' + next);
        if (version !== detailVersion) return;
        if (!result) throw new Error('Daftar lokasi tidak tersedia.');
        if (next > result.last_page) { await loadLocations(customer, Math.max(1, result.last_page)); return; }
        locations.value = result.data; locationPage.value = result.current_page; locationLast.value = result.last_page; locationTotal.value = result.total;
    } catch (e) {
        if (version === detailVersion) locationError.value = message(e);
    } finally {
        if (version === detailVersion) loadingLocations.value = false;
    }
}
async function selectCustomer(customer: Customer) {
    customerForm.value = false; clearDetail(); notice.value = ''; error.value = '';
    selected.value = customer;
    void nextTick(() => drawer.value?.showModal());
    await loadLocations(customer);
}
function openCustomer(customer?: Customer) {
    clearDetail(); notice.value = ''; error.value = '';
    editingCustomer.value = customer ?? null;
    name.value = customer?.name ?? ''; segment.value = customer?.segment ?? 'residential';
    phone.value = customer?.phone ?? ''; email.value = customer?.email ?? '';
    label.value = ''; address.value = ''; area.value = props.organization.access_scope?.area_ids[0] ?? ''; pop.value = props.organization.access_scope?.pop_ids[0] ?? '';
    customerForm.value = true;
}
async function saveCustomer() {
    if (busy.value || (editingCustomer.value ? !canEdit.value : !canCreate.value)) return;
    saving.value = true; error.value = ''; notice.value = '';
    const old = editingCustomer.value;
    try {
        const body = { name: name.value.trim(), segment: segment.value, phone: phone.value.trim() || null, email: email.value.trim() || null, ...(old ? { expected_version: old.version } : restricted.value ? { initial_location: { label: label.value.trim(), address: address.value.trim(), area_scope_id: area.value || null, pop_scope_id: pop.value || null } } : {}) };
        const result = await request<Customer>(base.value + (old ? '/' + old.id : ''), old ? 'PATCH' : 'POST', body);
        if (!result) throw new Error('Respons pelanggan tidak tersedia.');
        customerForm.value = false;
        await load(page.value);
        if (!error.value) await selectCustomer(result);
        notice.value = old ? 'Pelanggan diperbarui.' : 'Akun pelanggan dibuat. Belum ada layanan aktif.';
    } catch (e) { error.value = message(e) + ' Jika data berubah, batalkan dan muat ulang sebelum mencoba lagi.'; }
    finally { saving.value = false; }
}
function openLocation(location?: Location) {
    editingLocation.value = location ?? null;
    label.value = location?.label ?? ''; address.value = location?.address ?? '';
    area.value = location?.area_scope_id ?? props.organization.access_scope?.area_ids[0] ?? ''; pop.value = location?.pop_scope_id ?? props.organization.access_scope?.pop_ids[0] ?? '';
    locationError.value = ''; notice.value = ''; locationForm.value = true;
}
async function saveLocation() {
    if (busy.value || (editingLocation.value ? !canEdit.value : !canCreate.value) || !selected.value) return;
    saving.value = true; locationError.value = ''; notice.value = '';
    const customer = selected.value; const old = editingLocation.value;
    try {
        const input = { label: label.value.trim(), address: address.value.trim(), area_scope_id: area.value || null, pop_scope_id: pop.value || null, ...(old ? { expected_version: old.version } : {}) };
        await request(base.value + '/' + customer.id + '/locations' + (old ? '/' + old.id : ''), old ? 'PATCH' : 'POST', input);
        locationForm.value = false;
        await loadLocations(customer, locationPage.value);
        notice.value = old ? 'Lokasi diperbarui.' : 'Lokasi ditambahkan. Belum ada layanan aktif.';
    } catch (e) { locationError.value = message(e) + ' Muat ulang sebelum mengulang edit yang konflik.'; }
    finally { saving.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <div class="customer-workspace">
        <div class="admin-heading">
            <h3>Pelanggan</h3>
            <button v-if="canCreate" type="button" :disabled="busy" @click="openCustomer()">Tambah pelanggan</button>
        </div>
        <form class="customer-filter" @submit.prevent="applyFilter">
            <label>Pencarian<input v-model="q" placeholder="Nama, nomor HP, email" maxlength="120" :disabled="busy"></label>
            <label>Segmen<select v-model="segmentFilter" :disabled="busy">
                <option value="">Semua</option><option value="residential">Residensial</option><option value="business">Bisnis</option>
            </select></label>
            <button type="submit" class="secondary-button" :disabled="busy">Cari</button>
        </form>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <p v-if="notice" class="form-notice" role="status">{{ notice }}</p>
        <form v-if="customerForm && (editingCustomer ? canEdit : canCreate)" class="identity-form admin-editor" @submit.prevent="saveCustomer">
            <h4>{{ editingCustomer ? 'Edit pelanggan' : 'Pelanggan baru' }}</h4>
            <label>Nama pelanggan<input v-model="name" required maxlength="160" :disabled="busy"></label>
            <label>Segmen<select v-model="segment" :disabled="busy">
                <option value="residential">Residensial</option><option value="business">Bisnis</option>
            </select></label>
            <label>Nomor HP kontak (opsional)<input v-model="phone" type="tel" maxlength="24" :disabled="busy"></label>
            <label>Email kontak (opsional)<input v-model="email" type="email" maxlength="254" :disabled="busy"></label>
            <p>Kontak pelanggan tidak otomatis menghubungkan akun login.</p>
            <template v-if="!editingCustomer && restricted"><h4>Lokasi pertama dalam cakupan</h4><label>Nama lokasi<input v-model="label" required maxlength="100" :disabled="busy"></label><label>Alamat<textarea v-model="address" required maxlength="2000" rows="3" :disabled="busy"></textarea></label><LocationScopeFields :organization="organization" v-model:area="area" v-model:pop="pop" :disabled="busy" /></template>
            <div class="security-actions">
                <button type="submit" :disabled="busy">Simpan pelanggan</button>
                <button type="button" class="secondary-button" :disabled="busy" @click="customerForm = false; error = ''">Batal</button>
            </div>
        </form>
        <div class="admin-toolbar">
            <p aria-live="polite">{{ loading ? 'Memuat pelanggan…' : total + ' pelanggan' }}</p>
            <button type="button" class="secondary-button" :disabled="busy" @click="clearDetail(); customerForm = false; load(page)">Muat ulang</button>
        </div>
        <ul v-if="!loading && !error" class="admin-records">
            <li v-for="customer in customers" :key="customer.id">
                <div><button type="button" class="customer-name" :disabled="busy" @click="selectCustomer(customer)">{{ customer.name }}</button><p>{{ segmentLabel(customer.segment) }} · {{ customer.phone ?? 'Tanpa nomor kontak' }}</p>
                    <p v-if="customer.email">{{ customer.email }}</p></div>
                <div class="record-actions">
                    <button type="button" class="secondary-button" :aria-pressed="selected?.id === customer.id" :disabled="busy" @click="selectCustomer(customer)">Lokasi</button>
                    <button v-if="canEdit" type="button" class="secondary-button" :disabled="busy" @click="openCustomer(customer)">Edit</button>
                </div>
            </li>
            <li v-if="!customers.length">Tidak ada pelanggan yang cocok.</li>
        </ul>
        <div v-if="!error && !loading && lastPage > 1" class="admin-pagination">
            <button class="secondary-button" type="button" :disabled="busy || page <= 1" @click="clearDetail(); load(page - 1)">Sebelumnya</button>
            <span>Halaman {{ page }} / {{ lastPage }}</span>
            <button class="secondary-button" type="button" :disabled="busy || page >= lastPage" @click="clearDetail(); load(page + 1)">Berikutnya</button>
        </div>
        <dialog v-if="selected" ref="drawer" class="customer-drawer" @cancel.prevent="!busy && clearDetail()" :aria-label="selected.name">
          <section aria-labelledby="customer-locations-heading">
            <div class="admin-heading">
                <div><h3>{{ selected.name }}</h3><p>{{ selected.phone ?? selected.id }}</p></div>
                <div class="record-actions">
                    <button v-if="canCreate" type="button" :disabled="busy" @click="openLocation()">Tambah lokasi</button>
                    <button type="button" class="secondary-button" :disabled="busy" @click="clearDetail">Tutup</button>
                </div>
            </div>
            <div class="admin-toolbar"><h4 id="customer-locations-heading">Lokasi pemasangan</h4><span>{{locationTotal}}</span></div>
            <p v-if="locationError" class="form-error" role="alert">{{ locationError }}</p>
            <p v-if="error" role="alert" class="form-error">{{error}}</p><p v-if="notice" role="status" class="form-notice">{{notice}}</p>
            <form v-if="locationForm && (editingLocation ? canEdit : canCreate)" class="identity-form admin-editor" @submit.prevent="saveLocation">
                <h4>{{ editingLocation ? 'Edit lokasi' : 'Lokasi baru' }}</h4>
                <label>Nama lokasi<input v-model="label" required maxlength="100" placeholder="Rumah, kantor, cabang" :disabled="busy"></label>
                <label>Alamat<textarea v-model="address" required maxlength="2000" rows="3" :disabled="busy"></textarea></label>
                <LocationScopeFields :organization="organization" v-model:area="area" v-model:pop="pop" :disabled="busy" />
                <div class="security-actions">
                    <button type="submit" :disabled="busy">Simpan lokasi</button>
                    <button type="button" class="secondary-button" :disabled="busy" @click="locationForm = false; locationError = ''">Batal</button>
                </div>
            </form>
            <p v-if="loadingLocations" aria-live="polite">Memuat lokasi…</p>
            <button v-else-if="locationError" class="secondary-button" type="button" :disabled="busy" @click="locationForm = false; loadLocations(selected, locationPage)">Muat ulang lokasi</button>
            <ul v-else class="admin-records">
                <li v-for="location in locations" :key="location.id">
                    <div><strong>{{ location.label }}</strong><p class="location-address">{{ location.address }}</p></div>
                    <div class="record-actions"><button v-if="organization.permissions.includes('subscriptions.read')" type="button" class="secondary-button" :disabled="busy" :aria-pressed="serviceLocation?.id === location.id" @click="serviceLocation = location">Layanan</button><button v-if="canEdit" type="button" class="secondary-button" :disabled="busy" @click="openLocation(location)">Edit</button></div>
                </li>
                <li v-if="!locations.length">Belum ada lokasi pemasangan.</li>
            </ul>
            <div v-if="!locationError && locationLast > 1 && !loadingLocations" class="admin-pagination">
                <button class="secondary-button" type="button" :disabled="busy || locationPage <= 1" @click="locationForm = false; loadLocations(selected, locationPage - 1)">Sebelumnya</button>
                <span>{{ locationPage }} / {{ locationLast }}</span>
                <button class="secondary-button" type="button" :disabled="busy || locationPage >= locationLast" @click="locationForm = false; loadLocations(selected, locationPage + 1)">Berikutnya</button>
            </div>
            <div v-if="organization.permissions.includes('customers.bind')" class="admin-section"><button type="button" class="secondary-button" :aria-expanded="portalOpen" :disabled="busy" @click="portalOpen = !portalOpen">{{ portalOpen ? 'Tutup akses portal' : 'Kelola akses portal' }}</button><PortalBindingPanel v-if="portalOpen" :key="selected.id" :organization="organization" :customer-id="selected.id" :customer-version="selected.version" :disabled="busy" /></div>
            <BillingPolicyPanel v-if="organization.permissions.includes('billing.read')" :key="selected.id" :organization="organization" :customer-id="selected.id" :disabled="busy" />
            <div v-if="serviceLocation && organization.permissions.includes('subscriptions.read')" class="admin-section">
                <div class="admin-heading"><h3>{{ serviceLocation.label }}</h3><button type="button" class="secondary-button" :disabled="busy" @click="serviceLocation = null">Tutup layanan</button></div>
                <SubscriptionWorkspace :key="serviceLocation.id" :organization="organization" :customer="selected.id" :location="serviceLocation.id" :disabled="busy" />
            </div>
          </section>
        </dialog>
    </div>
</template>
