<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';

type Order = { id: string; kind: string; state: string; priority: string; summary: string; subscription_id: string | null; assigned_user_id: string | null; result_note: string | null; evidence: { label: string; kind: string; sha256: string; note: string | null }[]; created_at: string };
type FollowUp = { subscription_id: string; customer_id: string; location_id: string; hold_created_at: string };
type Page<T> = { data: T[]; total: number; current_page: number; last_page: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const canRead = computed(() => props.organization.permissions.includes('workorders.read'));
const canCreate = computed(() => props.organization.permissions.includes('workorders.manage'));
const canEdit = computed(() => props.organization.permissions.includes('workorders.manage'));
const orders = ref<Order[]>([]); const followups = ref<FollowUp[]>([]);
const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const kind = ref('survey'); const subscription = ref(''); const summary = ref(''); const priority = ref('normal');
const assignTo = ref<Record<string, string>>({}); const nextState = ref<Record<string, string>>({}); const resultNote = ref<Record<string, string>>({});
const evidence = ref<Record<string, { label: string; kind: string; sha256: string; note: string }>>({});
const busy = computed(() => props.disabled || loading.value || saving.value);
const base = computed(() => `/organizations/${props.organization.id}`);
function msg(e: unknown) { return e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load() {
  loading.value = true; error.value = ''; orders.value = []; followups.value = [];
  try {
    const [list, due] = await Promise.all([request<Page<Order>>(base.value + '/work-orders'), request<Page<FollowUp>>(base.value + '/work-orders/follow-ups')]);
    orders.value = list?.data ?? []; followups.value = due?.data ?? [];
  } catch (e) { error.value = msg(e); }
  finally { loading.value = false; }
}
async function act(fn: () => Promise<unknown>, text: string) {
  if (busy.value) return; saving.value = true; error.value = ''; notice.value = '';
  try { await fn(); notice.value = text; await load(); } catch (e) { error.value = msg(e); } finally { saving.value = false; }
}
async function createOrder() {
  await act(() => request(base.value + '/work-orders', 'POST', { kind: kind.value, summary: summary.value.trim(), priority: priority.value, ...(subscription.value.trim() ? { subscription_id: subscription.value.trim() } : {}) }), 'Work order dibuat.');
  summary.value = ''; subscription.value = '';
}
async function assign(row: Order) { await act(() => request(base.value + '/work-orders/' + row.id + '/assign', 'POST', { assigned_user_id: assignTo.value[row.id]?.trim() }), 'Work order ditugaskan.'); }
async function transition(row: Order) { const state = nextState.value[row.id]; await act(() => request(base.value + '/work-orders/' + row.id + '/state', 'POST', { state, ...(state === 'completed' ? { result_note: resultNote.value[row.id] ?? '' } : {}) }), 'Status work order diperbarui.'); }
async function addEvidence(row: Order) { const item = evidence.value[row.id]; await act(() => request(base.value + '/work-orders/' + row.id + '/evidence', 'POST', item), 'Metadata bukti ditambahkan.'); }
async function createFollowup(item: FollowUp) { await act(() => request(base.value + '/work-orders/follow-ups/' + item.subscription_id + '/create', 'POST', {}), 'Work order retrieval dibuat.'); }
watch(() => props.organization.id, () => { if (canRead.value) void load(); else { orders.value = []; followups.value = []; error.value = ''; } });
onMounted(() => { if (canRead.value) void load(); });
</script>

<template>
  <section class="admin-editor section-gap" aria-labelledby="workorders-title" :aria-busy="loading">
    <div class="admin-heading"><div><h3 id="workorders-title">Work order lapangan</h3><p>Survey, instalasi, pemeliharaan, relokasi, dan retrieval.</p></div><button type="button" class="secondary-button" :disabled="busy || !canRead" @click="load">Muat ulang</button></div>
    <p v-if="!canRead" role="alert" class="form-error">Akses work order tidak tersedia untuk akun ini.</p>
    <template v-else>
      <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p><p v-if="loading" role="status">Memuat work order…</p>
      <form v-if="canCreate" class="identity-form admin-editor" @submit.prevent="createOrder">
        <h4>Buat work order</h4>
        <label>Jenis<select v-model="kind" :disabled="busy"><option value="survey">Survey</option><option value="install">Instalasi</option><option value="maintenance">Pemeliharaan</option><option value="relocation">Relokasi</option><option value="retrieval">Retrieval</option></select></label>
        <label>Prioritas<select v-model="priority" :disabled="busy"><option value="low">Rendah</option><option value="normal">Normal</option><option value="high">Tinggi</option><option value="urgent">Mendesak</option></select></label>
        <label>Ringkasan<input v-model="summary" maxlength="500" required :disabled="busy"></label>
        <label>ID subscription (opsional)<input v-model="subscription" maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label>
        <button type="submit" :disabled="busy || !summary.trim()">Buat work order</button>
      </form>
      <section v-if="followups.length" class="admin-editor section-gap"><h4>Tindak lanjut isolasi 45 hari</h4><ul class="admin-records"><li v-for="item in followups" :key="item.subscription_id"><div><strong>Layanan {{ item.subscription_id }}</strong><p>Penahanan sejak {{ item.hold_created_at }}</p></div><button v-if="canCreate" type="button" :disabled="busy" @click="createFollowup(item)">Buat retrieval</button></li></ul></section>
      <p v-if="!loading && !error && !orders.length" class="empty-state">Belum ada work order.</p>
      <ul v-if="orders.length" class="admin-records">
        <li v-for="row in orders" :key="row.id" class="work-order-item">
          <div><strong>{{ row.kind }} · {{ row.state }} · {{ row.priority }}</strong><p>{{ row.summary }}</p><p class="account-id">{{ row.id }} · layanan {{ row.subscription_id ?? '—' }}</p><p v-if="row.assigned_user_id">Petugas: {{ row.assigned_user_id }}</p><p v-if="row.result_note">Hasil: {{ row.result_note }}</p><p v-if="row.evidence.length">Metadata bukti: {{ row.evidence.length }}</p></div>
          <div v-if="canEdit && ['open','assigned'].includes(row.state)" class="record-actions"><label>UUID anggota<input v-model="assignTo[row.id]" maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label><button type="button" class="secondary-button" :disabled="busy || !assignTo[row.id]" @click="assign(row)">Tugaskan</button></div>
          <div v-if="canEdit && ['open','assigned','in_progress','waiting'].includes(row.state)" class="record-actions">
            <label>Status<select v-model="nextState[row.id]" :disabled="busy"><option value="" disabled>Pilih status</option><option v-if="row.state === 'open'" value="cancelled">Batalkan</option><option v-if="row.state === 'assigned'" value="in_progress">Mulai</option><option v-if="row.state === 'assigned'" value="cancelled">Batalkan</option><option v-if="row.state === 'in_progress'" value="waiting">Menunggu</option><option v-if="row.state === 'in_progress' || row.state === 'waiting'" value="completed">Selesai</option><option v-if="row.state === 'in_progress' || row.state === 'waiting'" value="cancelled">Batalkan</option></select></label>
            <label v-if="nextState[row.id] === 'completed'">Catatan hasil<input v-model="resultNote[row.id]" maxlength="5000" :disabled="busy"></label><button type="button" class="secondary-button" :disabled="busy || !nextState[row.id] || (nextState[row.id] === 'completed' && !resultNote[row.id]?.trim())" @click="transition(row)">Simpan status</button>
          </div>
          <form v-if="canEdit && ['open','assigned','in_progress','waiting'].includes(row.state)" class="identity-form" @submit.prevent="addEvidence(row)"><strong>Metadata bukti</strong><label>Label<input v-model="(evidence[row.id] ||= {label:'',kind:'photo',sha256:'',note:''}).label" required maxlength="160" :disabled="busy"></label><label>Jenis<select v-model="evidence[row.id].kind" :disabled="busy"><option value="photo">Foto</option><option value="document">Dokumen</option></select></label><label>SHA-256<input v-model="evidence[row.id].sha256" required pattern="[a-fA-F0-9]{64}" maxlength="64" :disabled="busy"></label><label>Catatan<input v-model="evidence[row.id].note" maxlength="500" :disabled="busy"></label><button type="submit" :disabled="busy || !evidence[row.id]?.label || !/^[a-fA-F0-9]{64}$/.test(evidence[row.id]?.sha256 || '')">Tambah metadata</button></form>
        </li>
      </ul>
    </template>
  </section>
</template>
