<script setup lang="ts">
import {ref,onMounted} from 'vue'
const props=defineProps<{admin:boolean,csrf:string}>()
const rows=ref<any[]>([]),page=ref(1),last=ref(1),busy=ref(false),msg=ref(''),selected=ref<any>(),reference=ref(''),amount=ref<number>()
const money=new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:0})
async function request(action:string,body:object){
 const r=await fetch('/billing/'+action,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(body)})
 const data=await r.json()
 if(!r.ok)throw Error(data.message||'Gagal memuat tagihan')
 return data
}
async function load(n=1,action=''){
 if(busy.value)return
 busy.value=true;msg.value=''
 try{
  if(action==='issue')msg.value=(await request(action,{})).issued+' tagihan baru.'
  if(action==='pay'){
   await request(action,{id:selected.value.id,reference:reference.value,amount:amount.value})
   selected.value=null;msg.value='Pembayaran tercatat.'
  }
  const data=await request('list',{page:n})
  if(action)await report();rows.value=data.data;page.value=n;last.value=data.last_page
 }catch(e){msg.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
onMounted(()=>load())
const period=ref(new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit'}).format(new Date()))
const summary=ref<any>(),services=ref<any[]>([]),sid=ref<number>(),items=ref<any[]>([])
function extras(x:any){return typeof x==='string'?JSON.parse(x):x||[]}
function selectService(){items.value=extras(services.value.find(x=>x.id===sid.value)?.extras).map((x:any)=>({...x}))}
async function report(){
 if(!props.admin||!period.value)return
 try{const result=await request('report',{month:period.value});summary.value=result.summary;services.value=result.services}
 catch(e){msg.value=(e as Error).message}
}
async function apply(){
 try{await request('extras',{id:sid.value,items:items.value});await report();msg.value='Add-on tersimpan untuk tagihan baru.'}
 catch(e){msg.value=(e as Error).message}
}
onMounted(report)
</script>
<template><section class="wide">
<div class="row between"><h2>Tagihan bulanan</h2><button v-if="admin" :disabled="busy" @click="load(1,'issue')">Terbitkan sampai H−7</button></div>
<template v-if="admin">
<div class="row summary"><input type="month" aria-label="Bulan laporan" v-model="period" @change="report"><template v-if="summary">
<span>{{summary.total}} tagihan jatuh tempo <b>{{money.format(summary.issued)}}</b></span>
<span>Belum lunas <b>{{money.format(summary.outstanding)}}</b></span>
<span>Penerimaan bulan ini <b>{{money.format(summary.received)}}</b></span></template></div>
<details><summary>Add-on bulanan</summary>
<form @submit.prevent="apply"><select required v-model="sid" @change="selectService"><option disabled :value="undefined">Pilih langganan</option><option v-for="s in services" :key="s.id" :value="s.id">{{s.name}} · {{s.location}}</option></select>
<div class="row" v-for="(item,i) in items" :key="i"><input placeholder="Nama add-on" v-model.trim="item.name" required maxlength="80"><input type="number" min="1" required placeholder="Harga (Rp)" v-model.number="item.amount"><button type="button" @click="items.splice(i,1)">Hapus</button></div>
<div class="row" v-if="sid"><button type="button" @click="items.push({name:'',amount:null})">Tambah add-on</button><button>Simpan untuk tagihan baru</button></div></form></details></template>
<p role="status">{{msg}}</p>
<form v-if="admin&&selected" @submit.prevent="load(page,'pay')">
<strong>#{{selected.id}} · {{selected.name}} · {{selected.location}} · {{money.format(selected.amount)}}</strong>
<label>Referensi transfer<input required maxlength="100" v-model.trim="reference"></label>
<label>Nominal masuk (Rp)<input required type="number" min="1" v-model.number="amount"></label>
<button :disabled="busy||amount!==Number(selected.amount)||!reference">Konfirmasi lunas</button>
<button type="button" :disabled="busy" @click="selected=null">Batal</button>
</form>
<div style="overflow:auto"><table><thead><tr><th>Nomor</th><th>Langganan</th><th>Jatuh tempo</th><th>Jumlah</th><th>Status</th></tr></thead>
<tbody><tr v-for="r in rows" :key="r.id"><td>#{{r.id}}</td><td>{{r.name}} · {{r.location}}<small>{{r.plan}}</small><small v-for="x in extras(r.extras)" :key="x.name">{{x.name}} · {{money.format(x.amount)}}</small></td><td>{{r.due_date}}</td><td>{{money.format(r.amount)}}</td>
<td><span v-if="r.paid_at" class="pill">Lunas</span><button v-else-if="admin" :disabled="busy" @click="selected=r;reference='';amount=undefined">Verifikasi transfer</button><span v-else>Belum lunas</span></td></tr></tbody></table></div>
<p v-if="!busy&&!rows.length">Belum ada tagihan.</p>
<div v-if="last>1" class="row"><button :disabled="busy||page<=1" @click="load(page-1)">Sebelumnya</button>{{page}} / {{last}}<button :disabled="busy||page>=last" @click="load(page+1)">Berikutnya</button></div>
</section></template>
<style scoped>.summary{flex-wrap:wrap;gap:16px;padding:12px 0}.summary b{display:block}details{padding:10px 0}summary{cursor:pointer}form{display:grid;gap:8px}select{max-width:100%}</style>
