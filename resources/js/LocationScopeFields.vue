<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import type { AccessScope } from './access';
import type { Page } from './catalog';
type Node = { id: string; kind: 'area' | 'pop'; name: string };
const props = defineProps<{ organization: { id: number; permissions: string[]; access_scope?: AccessScope }; area: string; pop: string; disabled: boolean }>();
const emit = defineEmits<{ 'update:area': [value: string]; 'update:pop': [value: string] }>();
const areas = ref<Page<Node> | null>(null);
const pops = ref<Page<Node> | null>(null);
const pending = ref(0);
const error = ref('');
const busy = computed(() => props.disabled || pending.value > 0);
const areaRequired = computed(() => !props.organization.access_scope?.all && !!props.organization.access_scope?.area_ids.length);
const popRequired = computed(() => !props.organization.access_scope?.all && !!props.organization.access_scope?.pop_ids.length);
async function load(kind: 'area' | 'pop', page = 1) {
    pending.value++; error.value = '';
    try { const rows = await request<Page<Node>>('/organizations/' + props.organization.id + '/access-scopes?' + new URLSearchParams({ kind, page: String(page) })); if (kind === 'area') areas.value = rows; else pops.value = rows; }
    catch (e) { error.value = e instanceof Error ? e.message : 'Pilihan area belum dapat dimuat.'; } finally { pending.value--; }
}
function value(event: Event) { return (event.target as HTMLSelectElement).value; }
onMounted(() => { void load('area'); void load('pop'); });
</script>
<template>
    <div class="scope-fields">
        <p v-if="error" role="alert" class="form-error">{{ error }} <button type="button" class="secondary-button" :disabled="busy" @click="load('area'); load('pop')">Muat ulang pilihan</button></p>
        <p v-if="pending" aria-live="polite">Memuat area & POP…</p>
        <label>Area<select :value="area" :required="areaRequired" :disabled="busy || !areas" @change="emit('update:area', value($event))"><option value="" :disabled="areaRequired">{{ areaRequired ? 'Pilih area dalam cakupan' : 'Tanpa area' }}</option><option v-if="area && !areas?.data.some(row => row.id === area)" :value="area">Area terpilih · {{ area.slice(0, 8) }}</option><option v-for="row in areas?.data ?? []" :key="row.id" :value="row.id">{{ row.name }}</option></select></label>
        <div v-if="areas && areas.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || areas.current_page <= 1" @click="load('area', areas.current_page - 1)">Area sebelumnya</button><span>{{ areas.current_page }} / {{ areas.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || areas.current_page >= areas.last_page" @click="load('area', areas.current_page + 1)">Area berikutnya</button></div>
        <label>POP<select :value="pop" :required="popRequired" :disabled="busy || !pops" @change="emit('update:pop', value($event))"><option value="" :disabled="popRequired">{{ popRequired ? 'Pilih POP dalam cakupan' : 'Tanpa POP' }}</option><option v-if="pop && !pops?.data.some(row => row.id === pop)" :value="pop">POP terpilih · {{ pop.slice(0, 8) }}</option><option v-for="row in pops?.data ?? []" :key="row.id" :value="row.id">{{ row.name }}</option></select></label>
        <div v-if="pops && pops.last_page > 1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy || pops.current_page <= 1" @click="load('pop', pops.current_page - 1)">POP sebelumnya</button><span>{{ pops.current_page }} / {{ pops.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || pops.current_page >= pops.last_page" @click="load('pop', pops.current_page + 1)">POP berikutnya</button></div>
    </div>
</template>
