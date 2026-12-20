<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { pendingWrites, request } from './api';
import { rupiah, type Product, type Page, type Subscription } from './catalog';
import InstallationOrderPanel from './InstallationOrderPanel.vue';
import BillingPreviewPanel from './BillingPreviewPanel.vue';
import ServiceHoldPanel from './ServiceHoldPanel.vue';
import BillingDiscountPanel from './BillingDiscountPanel.vue';
import BillingIsolationExceptionPanel from './BillingIsolationExceptionPanel.vue';
import CustomerLifecyclePanel from './CustomerLifecyclePanel.vue';
import SubscriptionAssignmentPanel from './SubscriptionAssignmentPanel.vue';
import PlanChangePanel from './PlanChangePanel.vue';
import type { AccessScope } from './access';
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: AccessScope }; customer: string; location: string; disabled: boolean }>();
const base = '/organizations/' + props.organization.id;
const path = base + '/customers/' + props.customer + '/locations/' + props.location + '/subscriptions';
const canCreate = computed(() => props.organization.permissions.includes('catalog.read') && ['subscriptions.manage', 'subscriptions.create'].some(p => props.organization.permissions.includes(p)) && (props.organization.access_scope?.all || (!props.organization.access_scope?.nas_ids.length && !props.organization.access_scope?.assignee_ids.length)));
const canPlan = computed(() => ['billing.read', 'subscriptions.read', 'catalog.read', 'network.read'].every(p => props.organization.permissions.includes(p)));
const labels: Record<Subscription['status'], string> = { pending_installation: 'Menunggu pemasangan', active: 'Teraktivasi', cancelled: 'Dibatalkan', legacy_unbound: 'Legacy — belum diadopsi', terminating: 'Menunggu deprovision', terminated: 'Terminasi selesai' };
const rows = ref<Page<Subscription> | null>(null);
const orderSubscription = ref<Subscription | null>(null);
const previewSubscription = ref<Subscription | null>(null);
const holdSubscription = ref<Subscription | null>(null);
const discountSubscription = ref<Subscription | null>(null);
const isolationSubscription = ref<Subscription | null>(null);
const lifecycleSubscription = ref<Subscription | null>(null);
const assignmentSubscription = ref<Subscription | null>(null);
const planSubscription = ref<Subscription | null>(null);
const canReadOrders = computed(() => props.organization.permissions.includes('orders.read'));
const products = ref<Page<Product> | null>(null);
const selected = ref<Product | null>(null);
const creating = ref(false);
const requestId = ref('');
const q = ref('');
const query = ref('');
const loading = ref(false);
const error = ref('');
const notice = ref('');
const busy = computed(() => props.disabled || loading.value || pendingWrites.value > 0);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load(next = 1, keepOrder = false) {
    loading.value = true; error.value = ''; rows.value = null;
    if (!keepOrder) { orderSubscription.value = null; previewSubscription.value = null; holdSubscription.value = null; discountSubscription.value = null; isolationSubscription.value = null; lifecycleSubscription.value = null; assignmentSubscription.value = null; planSubscription.value = null; }
    try { rows.value = await request<Page<Subscription>>(path + '?page=' + next); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
async function loadProducts(next = 1) {
    loading.value = true; error.value = ''; products.value = null;
    try { products.value = await request<Page<Product>>(base + '/products?' + new URLSearchParams({ available: '1', page: String(next), q: query.value })); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
function newSubscription() {
    creating.value = true; selected.value = null; requestId.value = crypto.randomUUID(); notice.value = ''; void loadProducts();
}
function choose(product: Product) {
    if (selected.value?.id === product.id && selected.value.revision === product.revision) return;
    selected.value = product; requestId.value = crypto.randomUUID();
}
async function save() {
    if (!selected.value || busy.value || !canCreate.value) return;
    loading.value = true; error.value = '';
    try {
        await request(path, 'POST', { product_id: selected.value.id, product_revision: selected.value.revision, request_id: requestId.value });
        creating.value = false; selected.value = null; notice.value = 'Permintaan layanan tersimpan. Belum aktif dan belum ditagih.';
        await load();
    } catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>

<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>Layanan lokasi</h3><button v-if="canCreate" type="button" :disabled="busy" @click="newSubscription">Tambah layanan</button></div>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <div v-if="creating && canCreate" class="admin-editor">
            <form class="customer-filter" @submit.prevent="query = q.trim(); loadProducts()"><label>Cari paket<input v-model="q" maxlength="120" :disabled="busy"></label><button type="submit" class="secondary-button" :disabled="busy">Cari</button></form>
            <p v-if="selected">Dipilih: {{ selected.name }} · revisi {{ selected.revision }} · {{ rupiah(selected.monthly_price_idr) }}/bulan</p>
            <ul v-if="products" class="admin-records"><li v-for="product in products.data" :key="product.id"><div><strong>{{ product.name }}</strong><p>{{ rupiah(product.monthly_price_idr) }}/bulan · {{ product.download_kbps }}/{{ product.upload_kbps }} kbps · {{ product.access_type }}</p></div><button type="button" class="secondary-button" :aria-pressed="selected?.id === product.id && selected.revision === product.revision" :disabled="busy" @click="choose(product)">Pilih</button></li><li v-if="!products.data.length">Tidak ada paket tersedia.</li></ul>
            <div v-if="products" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || products.current_page <= 1" @click="loadProducts(products.current_page - 1)">Sebelumnya</button><span>{{ products.current_page }} / {{ products.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || products.current_page >= products.last_page" @click="loadProducts(products.current_page + 1)">Berikutnya</button></div>
            <div class="security-actions"><button type="button" :disabled="busy || !selected" @click="save">Buat layanan pending</button><button type="button" class="secondary-button" :disabled="busy" @click="creating = false">Batal</button></div>
        </div>
        <p v-if="loading" aria-live="polite">Memuat layanan…</p>
        <ul v-if="rows" class="admin-records"><li v-for="sub in rows.data" :key="sub.id"><div><strong>{{ sub.product_name }}</strong><p>Revisi {{ sub.product_revision }} · {{ rupiah(sub.monthly_price_idr) }}/bulan · {{ sub.access_type }}</p><p>{{ labels[sub.status] }}</p><p class="account-id">{{sub.id}}</p></div><div class="record-actions"><button v-if="['active', 'legacy_unbound', 'terminating', 'terminated'].includes(sub.status)" type="button" class="secondary-button" :disabled="busy" @click="lifecycleSubscription = sub">Terminasi & perangkat</button><button v-if="organization.permissions.includes('subscriptions.assign')" type="button" class="secondary-button" :disabled="busy" @click="assignmentSubscription = sub">Penanggung jawab</button><button v-if="canPlan && sub.status === 'active'" type="button" class="secondary-button" :disabled="busy" @click="planSubscription = sub">Ubah paket</button><button v-if="canReadOrders && sub.status!=='legacy_unbound'" type="button" class="secondary-button" :disabled="busy" @click="orderSubscription = sub">Order pemasangan</button><button v-if="organization.permissions.includes('billing.read') && ['active', 'legacy_unbound'].includes(sub.status)" type="button" class="secondary-button" :disabled="busy" @click="previewSubscription = sub">Simulasi billing</button><button v-if="sub.status==='active' && organization.permissions.includes('billing.read')" type="button" class="secondary-button" :disabled="busy" @click="holdSubscription=sub">Hold layanan</button><button v-if="sub.status==='active' && organization.permissions.includes('billing.read')" type="button" class="secondary-button" :disabled="busy" @click="discountSubscription=sub">Diskon</button><button v-if="sub.status==='active' && organization.permissions.includes('billing.read')" type="button" class="secondary-button" :disabled="busy" @click="isolationSubscription=sub">Pengecualian isolir</button></div></li><li v-if="!rows.data.length">Belum ada layanan.</li></ul>
        <div class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || !rows || rows.current_page <= 1" @click="load((rows?.current_page ?? 1) - 1)">Sebelumnya</button><span v-if="rows">{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || !rows || rows.current_page >= rows.last_page" @click="load((rows?.current_page ?? 1) + 1)">Berikutnya</button><button type="button" class="secondary-button" :disabled="busy" @click="load(rows?.current_page ?? 1)">Muat ulang</button></div>
        <CustomerLifecyclePanel v-if="lifecycleSubscription" :key="lifecycleSubscription.id" :organization="organization" :subscription-id="lifecycleSubscription.id" :disabled="disabled" @changed="load(1, true)" />
        <SubscriptionAssignmentPanel v-if="assignmentSubscription" :key="assignmentSubscription.id" :organization="organization" :subscription="assignmentSubscription" :disabled="disabled" @changed="notice = 'Penanggung jawab diperbarui.'; load(1)" />
        <PlanChangePanel v-if="planSubscription && canPlan" :key="planSubscription.id" :organization="organization" :subscription-id="planSubscription.id" :disabled="disabled" @changed="load(1, true)" />
        <BillingIsolationExceptionPanel v-if="isolationSubscription" :key="isolationSubscription.id" :organization="organization" :subscription-id="isolationSubscription.id" :disabled="disabled" />
        <BillingDiscountPanel v-if="discountSubscription" :key="discountSubscription.id" :organization="organization" :subscription-id="discountSubscription.id" :disabled="disabled" />
        <ServiceHoldPanel v-if="holdSubscription" :key="holdSubscription.id" :organization="organization" :subscription-id="holdSubscription.id" :disabled="disabled" />
        <BillingPreviewPanel v-if="previewSubscription && organization.permissions.includes('billing.read')" :key="previewSubscription.id" :organization-id="organization.id" :subscription-id="previewSubscription.id" :disabled="disabled" />
        <InstallationOrderPanel v-if="orderSubscription && canReadOrders" :key="orderSubscription.id" :organization="organization" :subscription-id="orderSubscription.id" :subscription="orderSubscription" :disabled="disabled" @changed="load(1, true)" />
    </section>
</template>
