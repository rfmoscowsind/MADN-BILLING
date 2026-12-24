<script setup lang="ts">
import { computed,onMounted,ref } from 'vue';
import { request } from './api';
import type {Page} from './catalog';
import type {AccessScope} from './access';
type Row={id:string;name:string;kind:'area'|'pop'};
const props=defineProps<{organization:{id:number;permissions:string[];access_scope?:AccessScope};disabled:boolean}>();
const rows=ref<Page<Row>|null>(null);const kind=ref<'area'|'pop'>('area');const name=ref('');const loading=ref(false);const error=ref('');const notice=ref('');
const busy=computed(()=>props.disabled||loading.value);const manage=computed(()=>props.organization.permissions.includes('scopes.manage')&&props.organization.access_scope?.all);
const path='/organizations/'+props.organization.id+'/access-scopes';
async function load(page=1){loading.value=true;error.value='';try{rows.value=await request<Page<Row>>(path+'?page='+page);}catch(e){error.value=e instanceof Error?e.message:'Cakupan belum dapat dimuat.';}finally{loading.value=false;}}
async function save(){if(busy.value||!manage.value)return;loading.value=true;error.value='';notice.value='';try{await request(path,'POST',{kind:kind.value,name:name.value.trim()});name.value='';notice.value='Cakupan tersimpan. Pilih area atau POP ini pada lokasi layanan dan delegasi anggota.';await load();}catch(e){error.value=e instanceof Error?e.message:'Cakupan belum tersimpan.';}finally{loading.value=false;}}
onMounted(()=>void load());
</script>
<template><div><div class="admin-heading"><div class="workspace-heading"><h1>Area & POP</h1></div><button type="button" class="secondary-button" :disabled="busy" @click="load(rows?.current_page??1)">Muat ulang</button></div><p v-if="error" class="form-error" role="alert">{{error}}</p><p v-if="notice" class="form-notice" role="status">{{notice}}</p><p v-if="loading" role="status">Memuat cakupan…</p><form v-if="manage" class="customer-filter" @submit.prevent="save"><label>Jenis<select v-model="kind" :disabled="busy"><option value="area">Area</option><option value="pop">POP</option></select></label><label>Nama<input v-model="name" required maxlength="100" :disabled="busy"></label><button type="submit" :disabled="busy">Tambah cakupan</button></form><div v-if="rows" class="table-wrap section-gap"><table><thead><tr><th>Nama</th><th>Jenis</th></tr></thead><tbody><tr v-for="row in rows.data" :key="row.id"><td>{{row.name}}</td><td>{{row.kind==='area'?'Area':'POP'}}</td></tr><tr v-if="!rows.data.length"><td colspan="2">Belum ada cakupan yang tersedia.</td></tr></tbody></table><div class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button></div></div></div></template>
