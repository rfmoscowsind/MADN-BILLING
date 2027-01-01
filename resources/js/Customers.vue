<script setup lang="ts">
import {confirmAction} from "./confirm"
import ConnectionDetail from './ConnectionDetail.vue'
import Modal from "./Modal.vue"
import {ref,computed,onMounted,onUnmounted} from 'vue'
const props=defineProps<{csrf:string}>()
const plans=ref<any[]>([]), customers=ref<any[]>([]), services=ref<any[]>([]), options=ref<any[]>([])
const selectedPlan=ref<number>()
const postpaid=computed(()=>plans.value.find(p=>p.id===selectedPlan.value)?.billing_mode==='postpaid')
const current=ref(0), target=ref(0), search=ref(''), serial=ref(''), mode=ref(''), busy=ref(false), error=ref(''), note=ref('')
const choice=ref<any>(null)
const selected=computed(()=>customers.value.find(c=>c.id===current.value))
const owned=computed(()=>services.value.filter(s=>s.user_id===current.value))
const medium=(value:string|null|undefined)=>({gpon:'GPON/ONT',ethernet:'Media converter/Active Ethernet',wireless:'Wireless/AP',other:'Lainnya'} as Record<string,string>)[value||'']||'Belum diketahui'
let timer: ReturnType<typeof setTimeout>
onUnmounted(()=>clearTimeout(timer))
function changed(event:Event) {
 clearTimeout(timer)
 serial.value=(event.target as HTMLInputElement).value.trim().toUpperCase()
 options.value=[];choice.value=null;error.value=''
 if(/^[A-Z0-9_.:-]{8,64}$/.test(serial.value))timer=setTimeout(()=>run('lookup'),650)
}
function open(view='',id=0) {
 if(view==='subscribe')selectedPlan.value=undefined
 clearTimeout(timer);mode.value=view; target.value=id; serial.value=''; options.value=[]; choice.value=null; error.value=''; note.value=''
}
async function api(action:string,body:any={}) {
 const res=await fetch('/admin/customers/'+action,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(body)})
 const data=await res.json()
 if(!res.ok){
  const message=data.message || 'Permintaan gagal'
  if(res.status===409 && action==='due-date')throw Error(`Jatuh tempo tidak dapat diubah karena invoice langganan sudah ada. ${message}`)
  throw Error(message)
 }
 return data
}
async function run(action:string,event?:Event) {
 clearTimeout(timer)
 if(busy.value)return
 busy.value=true; error.value=''; note.value=''
 try {
  if(action==='lookup'){
   const query=serial.value
   options.value=[];choice.value=null
   const result=await api(action,{serial:query})
   if(query!==serial.value)return
   options.value=result.options
   const valid=options.value.filter(o=>o.ok)
   if(valid.length===1)choice.value=valid[0]
   if(!valid.length)error.value='Belum ada WAN yang cocok. Periksa serial, status koneksi dan waktu inform.'
   return
  }
  if(action==='bind'){
   await api(action,{subscription:target.value,choice:choice.value,serial:serial.value.trim()})
   open();note.value='Perangkat berhasil diikat.'
  } else if(action==='due-date'&&event){
   const payload:any=Object.fromEntries(new FormData(event.target as HTMLFormElement))
   if(!await confirmAction('Ubah jatuh tempo?',selected.value.name+' · '+owned.value.find(s=>s.id===target.value)?.location+' menjadi '+payload.due_date,'Ubah tanggal'))return
   await api('due-date',{id:target.value,due_date:payload.due_date})
   open();note.value='Jatuh tempo langganan berhasil diperbarui.'
  } else if(event){
   const payload:any=Object.fromEntries(new FormData(event.target as HTMLFormElement))
   if(action==='subscribe'&&!payload.access_medium)payload.access_medium=null
   const result=await api(action,{...payload,user_id:current.value})
   if(result.customer){current.value=result.customer;search.value=''}
   open(result.subscription?'bind':'subscribe',result.subscription)
   note.value=result.subscription?'Langganan tersimpan.':'Profil tersimpan.'
  }
  const data=await api('list')
  customers.value=data.customers;services.value=data.services;plans.value=data.plans
  if(!current.value)current.value=customers.value[0]?.id || 0
 }catch(e){error.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
const mapped=ref<any[]>([]),source=ref('billing'),detail=ref<any>(),archiveError=ref(false)
const directory=computed(()=>{
 const records=source.value==='billing'?customers.value.flatMap(c=>{
  const linked=services.value.filter(s=>s.user_id===c.id)
  return (linked.length?linked:[{}]).map(s=>({...s,customer:c.name,phone:c.phone,email:c.email,user_id:c.id,subscription_id:s.id}))
 }):mapped.value
 const q=search.value.trim().toLowerCase()
 return records.filter(r=>[r.customer,r.phone,r.email,r.code,r.identity,r.location,r.serial,r.plan,r.wan_ip].join(' ').toLowerCase().includes(q))
})
function manage(r:any,action:string){
 current.value=r.user_id
 open(action,r.subscription_id)
}
async function archive(){
 archiveError.value=false
 try{
  const res=await fetch('/workspace/gis-directory',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':props.csrf}})
  if(!res.ok)throw Error()
  mapped.value=(await res.json()).rows.map((r:any)=>({...r,legacy_id:r.id,customer:r.name||r.code,identity:r.method==='pppoe'?r.username:r.ip,method:r.method.toUpperCase()}))
 }catch{archiveError.value=true}
}
onMounted(()=>{run('list');archive()})
</script>
<template>
<section class="directory wide stacked">
<div class="row between">
<div class="switcher"><button :aria-pressed="source==='billing'" @click="source='billing';search=''">Pelanggan · {{customers.length}}</button><button :aria-pressed="source==='gis'" @click="source='gis';search=''">Arsip GIS · {{mapped.length}}</button></div>
<div class="row directory-tools"><input type="search" aria-label="Cari pelanggan" placeholder="Nama, HP, paket, IP, serial…" v-model="search"><button class="primary" :disabled="busy" @click="source='billing';open('create')">+ Pelanggan</button></div></div>
<p v-if="source==='gis'&&archiveError" role="alert">Arsip belum tersedia. <button @click="archive">Coba lagi</button></p>
<div class="scroll"><table><thead><tr><th>Pelanggan</th><th>Layanan</th><th>Akses</th><th>Serial ONT</th><th>{{source==='billing'?'Jatuh tempo':'Berakhir'}}</th><th v-if="source==='billing'">Kelola</th></tr></thead>
<tbody><tr v-for="r in directory" :key="source+'-'+(r.legacy_id||r.subscription_id||'u'+r.user_id)" class="inspectable" @click="r.subscription_id||r.legacy_id?detail=r:manage(r,'subscribe')">
<td><div class="subscriber"><span aria-hidden="true">{{String(r.customer||'–').slice(0,1).toUpperCase()}}</span><div><button class="inspect" :aria-label="(r.location?r.customer+' · '+r.location:r.customer)">{{r.customer}}</button><small>{{r.phone||r.code}}</small></div></div></td>
<td><b>{{r.plan||'Belum berlangganan'}}</b><small>{{r.location}} {{r.speed?'· '+r.speed+' Mbps':''}}</small></td>
<td data-label="Akses">{{r.identity||'—'}}<small>{{r.method||''}} {{r.access_medium?'· '+medium(r.access_medium):''}}</small></td>
<td data-label="ONT">{{r.conflict?'Perlu verifikasi':r.serial||'—'}}<small>{{r.model}}</small></td>
<td :data-label="source==='billing'?'Jatuh tempo':'Berakhir'">{{r.due_date||r.expiry||'—'}}</td>
<td class="actions" v-if="source==='billing'" @click.stop><div class="row">
<button @click="manage(r,'subscribe')">+ Langganan</button>
<button v-if="r.subscription_id&&!r.device" @click="manage(r,'bind')">Ikat ONT</button>
<button v-if="r.subscription_id" @click="manage(r,'due-date')">Ubah jatuh tempo</button>
</div></td></tr></tbody></table></div>
<p v-if="!directory.length&&!busy&&!archiveError">Tidak ada pelanggan yang cocok.</p>
<ConnectionDetail v-if="detail" :record="detail" :csrf="csrf" @close="detail=null"/>
<Modal v-if="mode" :key="mode" :title="mode==='create'?'Tambah pelanggan':mode==='subscribe'?'Tambah langganan':mode==='bind'?'Ikat perangkat':'Ubah jatuh tempo'" :busy="busy" @close="open()">
<b v-if="mode!=='create'">{{selected?.name}}</b>
<form v-if="mode==='create'" @submit.prevent="run('create',$event)">
<label>Nama<input required name="name"></label><label>Nomor HP<input type="tel" required name="phone"></label><label>Email (opsional)<input type="email" name="email"></label>
<button :disabled="busy" class="primary">Simpan profil</button></form>
<form v-else-if="mode==='subscribe'" @submit.prevent="run('subscribe',$event)">
<label>Lokasi<input required name="location" placeholder="Rumah atau toko"></label><label>Paket<select required v-model.number="selectedPlan" name="plan_id" style="display:block;width:100%"><option value="">{{plans.length?'Pilih paket':'Buat paket aktif di menu Paket'}}</option><option v-for="p in plans" :key="p.id" :value="p.id">{{p.name}} · {{p.billing_mode==='postpaid'?'Pascabayar':'Prabayar'}} · Unduh {{p.speed}} Mbps · Unggah {{p.upload_speed==null?'belum diketahui':p.upload_speed+' Mbps'}} · Rp{{Number(p.price).toLocaleString('id-ID')}}</option></select></label><label>{{postpaid?'Mulai layanan pascabayar':'Jatuh tempo'}}<input :required="postpaid" type="date" name="due_date"></label><label>Media akses (opsional)<select name="access_medium" style="display:block;width:100%"><option value="">Belum diketahui</option><option value="gpon">GPON/ONT</option><option value="ethernet">Media converter/Active Ethernet</option><option value="wireless">Wireless/AP</option><option value="other">Lainnya</option></select></label>
<button class="primary" :disabled="busy">Simpan langganan</button></form>
<form v-else-if="mode==='due-date'" @submit.prevent="run('due-date',$event)">
<small>Jatuh tempo saat ini {{owned.find(s=>s.id===target)?.due_date || 'belum diatur'}}</small>
<label>Jatuh tempo baru<input type="date" name="due_date" required></label>
<button class="primary" :disabled="busy">Simpan jatuh tempo</button></form>
<form v-else-if="mode==='bind'" @submit.prevent="run('lookup')">
<h3>{{owned.find(s=>s.id===target)?.location}} · Perangkat</h3>
<label>Serial ONT<input required :disabled="busy" :value="serial" @input="changed" autocapitalize="characters"></label>
<button :disabled="busy" type="submit">Cari WAN</button>
<label v-for="o in options" :key="o.path" class="candidate">
<input type="radio" v-model="choice" :value="o" :disabled="!o.ok || busy">
<span>{{o.method}} · {{o.ip}}<small>{{o.model}} · {{o.name}}</small><small>{{o.identity}} · {{o.ok?o.evidence:'Belum terverifikasi'}}</small></span></label>
<button v-if="choice" type="button" class="primary" :disabled="busy" @click="run('bind')">Ikat ke {{selected.name}} · {{owned.find(s=>s.id===target)?.location}}</button>
</form>
<p v-if="error||note" role="status" :class="error?'red':'green'">{{error||note}}</p></Modal>
<p v-if="!mode" role="status" :class="error?'red':'green'">{{busy?'Memproses…':error||note}}</p>
</section>
</template>
<style scoped>
.directory .scroll{margin-top:12px;max-height:calc(100dvh - 185px)}
.directory th{position:sticky;top:0;white-space:nowrap}
.directory td{min-width:110px}.directory td:last-child .row{gap:4px}
.directory td button:not(.inspect){font-size:12px;padding:4px 7px}
.directory input[type=search]{width:min(270px,100%)}
.directory form{width:100%}.candidate{display:flex;align-items:center;gap:12px;padding:12px;background:#f2f6f7;border-radius:8px;overflow-wrap:anywhere}
.candidate input{width:18px;height:18px}.directory dialog form label{margin-top:12px}
@media(max-width:650px){.directory .row{width:100%}.directory input[type=search]{flex:1}.directory td:last-child .row{min-width:130px}}

.directory .directory-tools{gap:8px}
.directory .directory-tools input[type=search]{width:254px}
.directory .subscriber{display:flex;align-items:center;gap:10px}
.subscriber>span{display:grid;place-items:center;border-radius:50%;width:31px;height:31px;background:#e7f2f5;color:#12637a;font-weight:700;flex:none}
.directory .actions .row{flex-wrap:nowrap}
.directory td .actions{white-space:nowrap}
.directory .actions button{color:#2d5267}
.directory td .inspect{font-size:13px}
.directory form>button:not(.primary){margin-top:4px}
.directory .candidate input{flex:none}
@media(max-width:700px){.directory .actions .row{flex-wrap:wrap}.directory .subscriber{gap:5px}.subscriber>span{display:none}.directory .directory-tools input[type=search]{width:auto;flex:1;min-width:120px}}
</style>
