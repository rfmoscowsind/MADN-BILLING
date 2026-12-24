<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
type Asset = { id: string; asset_type: string; serial: string; label: string; condition: string; state: string; current_subscription_id: string | null; loan: boolean };
type Movement = { id: string; kind: string; from_state: string | null; to_state: string; subscription_id: string | null; work_order_id: string | null; note: string | null; flagged: boolean; created_at: string };
type Page<T> = { data: T[]; total: number; current_page: number; last_page: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const canRead = computed(() => props.organization.permissions.includes('assets.read'));
const canCreate = computed(() => props.organization.permissions.includes('assets.manage'));
const canEdit = computed(() => props.organization.permissions.includes('assets.manage'));
const rows = ref<Asset[]>([]); const movements = ref<Record<string, Movement[]>>({}); const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const type = ref('ont'); const serial = ref(''); const label = ref(''); const condition = ref('new'); const loan = ref(true);
const subFor = ref<Record<string, string>>({}); const orderFor = ref<Record<string, string>>({}); const returnCondition = ref<Record<string, string>>({}); const returnNote = ref<Record<string, string>>({});
const busy = computed(() => props.disabled || loading.value || saving.value); const base = computed(() => `/organizations/${props.organization.id}`);
function msg(e: unknown) { return e instanceof Error ? e.message : 'Permintaan gagal.'; }
async function load() { loading.value=true; error.value=''; rows.value=[]; movements.value={}; try { const result=await request<Page<Asset>>(base.value+'/assets'); rows.value=result?.data ?? []; } catch(e) { error.value=msg(e); } finally { loading.value=false; } }
async function act(fn:()=>Promise<unknown>, text:string) { if(busy.value)return; saving.value=true; error.value=''; notice.value=''; try { await fn(); notice.value=text; await load(); } catch(e) { error.value=msg(e); } finally { saving.value=false; } }
async function createAsset() { await act(()=>request(base.value+'/assets','POST',{asset_type:type.value,serial:serial.value.trim(),label:label.value.trim(),condition:condition.value,loan:loan.value}),'Aset dicatat.'); serial.value=''; label.value=''; }
async function assign(row:Asset) { await act(()=>request(base.value+'/assets/'+row.id+'/assign','POST',{subscription_id:subFor.value[row.id]?.trim(),work_order_id:orderFor.value[row.id]?.trim() || null}),'Aset ditugaskan.'); }
async function returnAsset(row:Asset) { await act(()=>request(base.value+'/assets/'+row.id+'/return','POST',{work_order_id:orderFor.value[row.id]?.trim(),condition:returnCondition.value[row.id] || 'good',note:returnNote.value[row.id]?.trim()}),'Pengembalian aset dicatat; kondisi ditandai tanpa biaya atau terminasi otomatis.'); }
async function showMovements(row:Asset) { if(busy.value)return; loading.value=true; error.value=''; try { const result=await request<Page<Movement>>(base.value+'/assets/'+row.id+'/movements'); movements.value[row.id]=result?.data ?? []; } catch(e) { error.value=msg(e); } finally { loading.value=false; } }
watch(()=>props.organization.id,()=>{if(canRead.value)void load();else rows.value=[];}); onMounted(()=>{if(canRead.value)void load();});
</script>
<template>
  <section class="admin-editor section-gap" aria-labelledby="assets-title" :aria-busy="loading">
    <div class="admin-heading"><div><h3 id="assets-title">Inventaris aset</h3><p>Serial per organisasi, penugasan layanan, kondisi, dan histori perpindahan.</p></div><button type="button" class="secondary-button" :disabled="busy || !canRead" @click="load">Muat ulang</button></div>
    <p v-if="!canRead" role="alert" class="form-error">Akses aset tidak tersedia untuk akun ini.</p>
    <template v-else>
      <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p><p v-if="loading" role="status">Memuat inventaris…</p>
      <form v-if="canCreate" class="identity-form admin-editor" @submit.prevent="createAsset"><h4>Catat aset masuk</h4>
        <label>Jenis<select v-model="type" :disabled="busy"><option value="ont">ONT</option><option value="router">Router</option><option value="other">Lainnya</option></select></label>
        <label>Serial<input v-model="serial" required maxlength="120" :disabled="busy"></label><label>Label<input v-model="label" required maxlength="160" :disabled="busy"></label>
        <label>Kondisi<select v-model="condition" :disabled="busy"><option value="new">Baru</option><option value="good">Baik</option><option value="damaged">Rusak</option><option value="faulty">Cacat</option></select></label>
        <label class="check-row"><input v-model="loan" type="checkbox" :disabled="busy"> Aset pinjaman</label><button type="submit" :disabled="busy || !serial.trim() || !label.trim()">Tambah aset</button>
      </form>
      <p v-if="!loading && !error && !rows.length" class="empty-state">Belum ada aset.</p>
      <ul v-if="rows.length" class="admin-records"><li v-for="row in rows" :key="row.id" class="asset-item"><div><strong>{{ row.label }} · {{ row.serial }}</strong><p>{{ row.asset_type }} · {{ row.condition }} · {{ row.state }} · {{ row.loan ? 'pinjaman' : 'milik organisasi' }}</p><p v-if="row.current_subscription_id" class="account-id">Layanan {{ row.current_subscription_id }}</p></div>
        <div class="record-actions"><button type="button" class="secondary-button" :disabled="busy" @click="showMovements(row)">Riwayat</button></div>
        <form v-if="canEdit && ['stock','returned'].includes(row.state)" class="identity-form" @submit.prevent="assign(row)"><strong>Tugaskan ke layanan</strong><label>UUID subscription<input v-model="subFor[row.id]" required maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label><label>UUID work order (opsional)<input v-model="orderFor[row.id]" maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label><button type="submit" :disabled="busy || !subFor[row.id]">Tugaskan</button></form>
        <form v-if="canEdit && row.state === 'assigned'" class="identity-form" @submit.prevent="returnAsset(row)"><strong>Konfirmasi pengembalian</strong><label>UUID work order retrieval selesai<input v-model="orderFor[row.id]" required maxlength="36" pattern="[0-9a-fA-F-]{36}" :disabled="busy"></label><label>Kondisi saat kembali<select v-model="returnCondition[row.id]" :disabled="busy"><option value="good">Baik</option><option value="damaged">Rusak (ditandai)</option><option value="faulty">Cacat (ditandai)</option></select></label><label>Catatan pemeriksaan<input v-model="returnNote[row.id]" required maxlength="500" :disabled="busy"></label><button type="submit" :disabled="busy || !orderFor[row.id] || !returnNote[row.id]?.trim()">Konfirmasi return</button></form>
        <div v-if="movements[row.id]?.length" class="table-wrap"><table><thead><tr><th>Jenis</th><th>Status</th><th>Layanan</th><th>Work order</th><th>Catatan / flag</th></tr></thead><tbody><tr v-for="move in movements[row.id]" :key="move.id"><td>{{ move.kind }}</td><td>{{ move.from_state ?? '—' }} → {{ move.to_state }}</td><td>{{ move.subscription_id ?? '—' }}</td><td>{{ move.work_order_id ?? '—' }}</td><td>{{ move.note ?? '—' }}{{ move.flagged ? ' · Perlu pemeriksaan' : '' }}</td></tr></tbody></table></div>
        <p v-else-if="movements[row.id]" class="empty-state">Belum ada movement.</p>
      </li></ul>
    </template>
  </section>
</template>
