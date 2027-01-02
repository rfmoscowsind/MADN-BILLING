<script setup lang="ts">
import {ref,computed,onMounted} from 'vue'
const props=defineProps<{csrf:string}>()
type Row={target:string,profile:string,id:number,name:string,location:string,billing_mode:string,scheduled:string,due:string|null,bills:number,amount:number,action:string,hold:string[],cutoff:string|null}
const rows=ref<Row[]>([]),date=ref(''),filter=ref('Semua'),error=ref(false),busy=ref(false)
const groups=computed(()=>({
 Semua:rows.value,
 'DNS perlu diperiksa':rows.value.filter(r=>!r.target.endsWith('/32')),
 'Perlu diperiksa':rows.value.filter(r=>r.hold.length),
 'Isolir tanpa kendala data':rows.value.filter(r=>!r.hold.length && r.action==='Isolir')
}))
const shown=computed(()=>groups.value[filter.value as keyof typeof groups.value])
const rupiah=new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:0})
async function refresh(){
 busy.value=true
 error.value=false
 try{
  const res=await fetch('/admin/trial',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':props.csrf}})
  if(!res.ok) throw Error()
  const data=await res.json()
  rows.value=data.rows
  date.value=data.date
 }catch{error.value=true;rows.value=[];date.value=''}
 finally{busy.value=false}
}
onMounted(refresh)
</script>
<template>
<section class="wide shadow-preview">
<header><h1>Pratinjau billing</h1><button :disabled="busy" @click="refresh">{{busy?'Memuat…':'Perbarui'}}</button></header>
<p v-if="error" role="alert">Gagal memuat. Periksa sesi admin.</p>
<template v-if="date">
<p>{{date}} WIB · Tidak ada pesan atau perintah isolir yang dikirim.</p>
<div class="filters"><button v-for="(list,key) in groups" :key="key" :aria-pressed="filter===key" @click="filter=key">{{key}} · {{list.length}}</button></div>
<div class="scroll"><table>
<thead><tr><th>Langganan</th><th>Belum lunas</th><th>Tempo tertua</th><th>Isolir 00.00 WIB</th><th>Jadwal</th><th>Smart DNS · pratinjau</th><th>Pemeriksaan</th></tr></thead>
<tbody><tr v-for="r in shown" :key="r.id">
<td><b>{{r.name}}</b><small>#{{r.id}} · {{r.location}} · {{r.billing_mode}}</small></td>
<td>{{rupiah.format(r.amount)}}<small>{{r.bills}} tagihan</small></td>
<td>{{r.due||'—'}}<small v-if="!r.due">Berikutnya {{r.scheduled}}</small></td>
<td>{{r.cutoff||'—'}}</td><td>{{r.action}}</td>
<td>{{r.target}}<small>{{r.profile}}</small></td><td><strong v-if="r.hold.length">{{r.hold.join(' · ')}}</strong><span v-else>—</span></td>
</tr></tbody></table></div>
<p v-if="!shown.length">Tidak ada langganan di kelompok ini.</p>
</template></section>
</template>
<style scoped>
.shadow-preview{min-width:0;max-width:100%;padding:16px;background:white;color:#172d41;border-radius:12px}
header,.filters{display:flex;align-items:center;gap:8px;flex-wrap:wrap}header{justify-content:space-between}
h1{font-size:18px;margin:0}p,small{color:#526678}small{display:block;margin-top:4px}
button{border:1px solid #ccd8df;background:white;color:#244962;padding:7px 10px;border-radius:7px;cursor:pointer}
button[aria-pressed=true]{background:#125a61;color:white}
.scroll{overflow:auto;margin-top:12px}table{width:100%;border-collapse:collapse}
th,td{text-align:left;padding:10px;border-bottom:1px solid #e4ecef;white-space:nowrap;font-size:13px}
th{background:#eff5f7}strong{color:#92440c;white-space:normal;display:block;min-width:155px}
</style>
