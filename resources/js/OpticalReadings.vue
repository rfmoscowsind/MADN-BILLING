<script setup lang="ts">
import {computed} from 'vue'
import {ChevronDown} from 'lucide-vue-next'
type Leaf = {path:string,value:unknown,timestamp?:string}
const props=defineProps<{optical?:{native?:Leaf[],virtual?:Leaf[]}}>()
const rows=computed(()=>[...(props.optical?.native??[]),...(props.optical?.virtual??[])])
const label=(p:string)=>(p.startsWith('VirtualParameters.')?'VP · ':'')+p.split('.').at(-1)
const stamp=(s?:string)=>s?new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta',day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}):'—'
const readings=computed(()=>['RX','TX'].map(key=>{
 const row=rows.value.find(r=>r.path.endsWith('.'+key+'Power') && (typeof r.value==='number'||typeof r.value==='string'&&r.value.trim()!=='') && Number.isFinite(Number(r.value)))
 return {key,at:row?.timestamp,value:row?Number(row.value).toFixed(2)+' dBm':'—'}
}))
</script>
<template>
<div class="acs-reading" v-if="rows.length">
 <div class="powers">
  <div v-for="r in readings" :key="r.key"><small>{{r.key}} optik · ACS</small><b>{{r.value}}</b><small v-if="r.at">{{stamp(r.at)}} WIB</small></div>
 </div>
 <details>
  <summary>Parameter teknis ACS · {{rows.length}} <ChevronDown :size="15" /></summary>
  <div class="params" tabindex="0" aria-label="Parameter optik ACS">
   <div class="param" v-for="r in rows" :key="r.path">
    <span :title="r.path">{{label(r.path)}}</span><b>{{r.value??'—'}}</b>
    <small>{{stamp(r.timestamp)}} WIB</small><code>{{r.path}}</code>
   </div>
  </div>
 </details>
</div>
<small v-else>Data optik ACS belum tersedia.</small>
</template>
<style scoped>
.acs-reading{margin-top:10px}
.powers{display:grid;grid-template-columns:1fr 1fr;background:#edf6f7;border-radius:7px}
.powers div{padding:8px 12px}.powers div+div{border-left:1px solid #d3e5e7}
.powers b{display:block;color:#075d6b;font-size:15px}
summary{display:flex;justify-content:space-between;align-items:center;color:#09637b;font-weight:600;padding:9px 0 1px;cursor:pointer}
details[open] svg{transform:rotate(180deg)}
.params{max-height:235px;overflow:auto;overscroll-behavior:contain;scrollbar-width:thin;margin-top:6px}
.param{display:grid;grid-template-columns:1fr auto;gap:3px 10px;border-top:1px solid var(--l);padding:8px 3px;font-size:12px}
.param small,.param code{grid-column:1/-1;color:#576977;font-size:11px;overflow-wrap:anywhere}
</style>
