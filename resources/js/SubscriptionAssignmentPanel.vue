<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import type { Page, Subscription } from './catalog';
import type { AccessScope } from './access';
type Assignee = { user_id: string; name: string };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: AccessScope }; subscription: Subscription; disabled: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const base = computed(() => '/organizations/' + props.organization.id + '/subscriptions/' + props.subscription.id);
const rows = ref<Page<Assignee> | null>(null);
const q = ref('');
const selected = ref(props.subscription.assigned_user_id ?? '');
const reason = ref('');
const loading = ref(false);
const error = ref('');
const busy = computed(() => props.disabled || loading.value);
const canClear = computed(() => !!props.organization.access_scope?.all || props.organization.access_scope?.assignee_ids.length === 0);
function fail(e: unknown) { error.value = e instanceof Error ? e.message : 'Penugasan belum dapat diproses.'; }
async function load(page = 1) { loading.value = true; error.value = ''; rows.value = null; try { rows.value = await request<Page<Assignee>>(base.value + '/assignment-options?' + new URLSearchParams({ page: String(page), q: q.value.trim() })); } catch (e) { fail(e); } finally { loading.value = false; } }
async function save() {
    if (busy.value || props.subscription.assignment_version === undefined) return;
    loading.value = true; error.value = '';
    try { await request(base.value + '/assignment', 'PUT', { assigned_user_id: selected.value || null, expected_version: props.subscription.assignment_version, reason: reason.value.trim() }); emit('changed'); }
    catch (e) { fail(e); } finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <section class="admin-section"><h4>Penanggung jawab layanan</h4><p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="loading" aria-live="polite">Memuat anggota yang dapat ditugaskan…</p>
        <form class="customer-filter" @submit.prevent="load()"><label>Cari nama anggota<input v-model="q" maxlength="120" :disabled="busy"></label><button type="submit" class="secondary-button" :disabled="busy">Cari</button></form>
        <ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.user_id"><label class="check-label"><input v-model="selected" type="radio" :value="row.user_id" :disabled="busy"> {{ row.name }}</label></li><li v-if="!rows.data.length">Tidak ada anggota yang cocok.</li></ul>
        <div v-if="rows && rows.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || rows.current_page <= 1" @click="load(rows.current_page - 1)">Sebelumnya</button><span>{{ rows.current_page }} / {{ rows.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Berikutnya</button></div>
        <form class="identity-form admin-editor" @submit.prevent="save"><label v-if="canClear" class="check-label"><input v-model="selected" type="radio" value="" :disabled="busy"> Tanpa penanggung jawab</label><p v-if="selected" class="account-id">Akun terpilih: {{ selected }}</p><label>Alasan penugasan<textarea v-model="reason" required maxlength="500" :disabled="busy"></textarea></label><button type="submit" :disabled="busy || subscription.assignment_version === undefined || (!selected && !canClear)">Simpan penugasan</button></form>
    </section>
</template>
