<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import type { Page } from './catalog';
import { copyScope, unrestrictedScope, type AccessScope } from './access';
type Dimension = 'area_ids'|'pop_ids'|'nas_ids'|'assignee_ids';
type Choice = {id:string;name:string};
const props=defineProps<{modelValue:AccessScope;organization:{id:number;permissions:string[];access_scope?:AccessScope};disabled:boolean}>();
const emit=defineEmits<{ 'update:modelValue':[AccessScope] }>();
const options=ref<Record<Dimension,Choice[]>>({area_ids:[],pop_ids:[],nas_ids:[],assignee_ids:[]});
const loading=ref(false);const error=ref('');
const labels:Record<Dimension,string>={area_ids:'Area',pop_ids:'POP',nas_ids:'NAS',assignee_ids:'Penanggung jawab layanan'};
const ownScope=computed(()=>props.organization.access_scope??{all:false,area_ids:[],pop_ids:[],nas_ids:[],assignee_ids:[]});
function setAll(event:Event){const all=(event.target as HTMLInputElement).checked;emit('update:modelValue',all?unrestrictedScope():{...copyScope(props.modelValue),all:false});}
function toggle(key:Dimension,id:string){const scope=copyScope(props.modelValue);scope.all=false;scope[key]=scope[key].includes(id)?scope[key].filter(x=>x!==id):[...scope[key],id];emit('update:modelValue',scope);}
function choices(key:Dimension){return [...options.value[key],...props.modelValue[key].filter(id=>!options.value[key].some(x=>x.id===id)).map(id=>({id,name:'Pilihan tersimpan · '+id.slice(0,8)}))];}
async function pages<T>(path:string):Promise<T[]>{let rows:T[]=[];for(let page=1;page<=100;page++){const result=await request<Page<T>>(path+'?page='+page);if(!result)throw new Error('Pilihan cakupan tidak tersedia.');rows.push(...result.data);if(page>=result.last_page)return rows;}throw new Error('Pilihan cakupan terlalu banyak. Persempit hak delegasi terlebih dahulu.');}
async function load(){loading.value=true;error.value='';const base='/organizations/'+props.organization.id;
    const jobs=[
        pages<{id:string;name:string;kind:string}>(base+'/access-scopes').then(rows=>{options.value.area_ids=rows.filter(x=>x.kind==='area');options.value.pop_ids=rows.filter(x=>x.kind==='pop');}),
        props.organization.permissions.includes('network.read')?pages<{id:string;name:string}>(base+'/network/nas').then(rows=>{options.value.nas_ids=rows;}):Promise.resolve(),
        props.organization.permissions.includes('members.read')?pages<{user_id:string;name:string}>(base+'/members').then(rows=>{options.value.assignee_ids=rows.map(x=>({id:x.user_id,name:x.name}));}):Promise.resolve(),
    ];
    const results=await Promise.allSettled(jobs);if(results.some(row=>row.status==='rejected'))error.value='Sebagian pilihan belum dapat dimuat. Pilihan tersimpan tetap dipertahankan; muat ulang untuk mengganti cakupan.';loading.value=false;
}
onMounted(()=>void load());
</script>
<template><fieldset class="scope-editor" :disabled="disabled||loading"><legend>Cakupan data & layanan</legend><label v-if="ownScope.all" class="check-row"><input type="checkbox" :checked="modelValue.all" @change="setAll">Seluruh organisasi</label><p v-if="!modelValue.all" class="timestamp">Dimensi yang diisi harus dipenuhi bersamaan. Pilih sedikitnya satu pembatas; akses baru tetap dibatasi cakupan pemberi izin.</p><p v-if="loading" role="status">Memuat pilihan cakupan…</p><p v-if="error" role="alert" class="form-error">{{error}} <button type="button" class="secondary-button" @click="load">Muat ulang pilihan</button></p><div v-if="!modelValue.all" class="scope-grid"><div v-for="(label,key) in labels" :key="key"><strong>{{label}}</strong><div class="scope-options"><label v-for="row in choices(key)" :key="row.id" class="check-row"><input type="checkbox" :checked="modelValue[key].includes(row.id)" @change="toggle(key,row.id)">{{row.name}}</label><p v-if="!choices(key).length" class="timestamp">Tidak ada pilihan tersedia.</p></div></div></div></fieldset></template>
