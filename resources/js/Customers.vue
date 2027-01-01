<script setup lang="ts">
import {confirmAction} from "./confirm"
import Modal from "./Modal.vue"
import {ref,computed,onMounted,onUnmounted} from 'vue'
const props=defineProps<{csrf:string}>()
const plans=ref<any[]>([]), customers=ref<any[]>([]), services=ref<any[]>([]), options=ref<any[]>([])
const selectedPlan=ref<number>()
const postpaid=computed(()=>plans.value.find(p=>p.id===selectedPlan.value)?.billing_mode==='postpaid')
const current=ref(0), target=ref(0), search=ref(''), serial=ref(''), mode=ref(''), busy=ref(false), error=ref(''), note=ref('')
const choice=ref<any>(null)
const selected=computed(()=>customers.value.find(c=>c.id===current.value))
const list=computed(()=>customers.value.filter(c=>(c.name+' '+c.phone+' '+(c.email||'')).toLowerCase().includes(search.value.trim().toLowerCase())))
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
onMounted(()=>run('list'))
</script>
<template>
<div class="directory">
<section>
<button class="primary" :disabled="busy" @click="open('create')">+ Pelanggan</button>
<input type="search" placeholder="Cari nama atau nomor HP" aria-label="Cari pelanggan" v-model="search">
<button class="person" v-for="c in list" :key="c.id" :disabled="busy" :aria-pressed="current===c.id" @click="current=c.id;open()"><b>{{c.name}}</b><small>{{c.phone}}</small></button>
<small v-if="!list.length && !busy">Tidak ada pelanggan.</small>
</section>
<section>
<div class="row between"><h2>{{mode==='create'?'Pelanggan baru':selected?.name || 'Pilih pelanggan'}}</h2>
<button v-if="selected" class="primary" @click="open('subscribe')">+ Langganan</button></div>
<small v-if="selected && mode!=='create'">{{selected.phone}} {{selected.email}}</small>
<Modal v-if="mode" :key="mode" :title="mode==='create'?'Tambah pelanggan':mode==='subscribe'?'Tambah langganan':mode==='bind'?'Ikat perangkat':'Ubah jatuh tempo'" :busy="busy" @close="open()">
<b v-if="mode!=='create'">{{selected?.name}}</b>
<form v-if="mode==='create'" @submit.prevent="run('create',$event)">
<label>Nama<input required name="name"></label><label>Nomor HP<input type="tel" required name="phone"></label><label>Email (opsional)<input type="email" name="email"></label>
<button :disabled="busy" class="primary">Simpan profil</button></form>
<form v-else-if="mode==='subscribe'" @submit.prevent="run('subscribe',$event)">
<label>Lokasi<input required name="location" placeholder="Rumah atau toko"></label><label>Paket<select required v-model.number="selectedPlan" name="plan_id" style="display:block;width:100%"><option value="">{{plans.length?'Pilih paket':'Buat paket aktif di menu Paket'}}</option><option v-for="p in plans" :key="p.id" :value="p.id">{{p.name}} · {{p.billing_mode==='postpaid'?'Pascabayar':'Prabayar'}} · Unduh {{p.speed}} Mbps · Unggah {{p.upload_speed==null?'belum diketahui':p.upload_speed+' Mbps'}} · Rp{{Number(p.price).toLocaleString('id-ID')}}</option></select></label><label>{{postpaid?'Mulai layanan pascabayar':'Jatuh tempo'}}<input :required="postpaid" type="date" name="due_date"></label><label>Media akses (opsional)<select name="access_medium" style="display:block;width:100%"><option value="">Belum diketahui</option><option value="gpon">GPON/ONT</option><option value="ethernet">Media converter/Active Ethernet</option><option value="wireless">Wireless/AP</option><option value="other">Lainnya</option></select></label>
<button class="primary" :disabled="busy">Simpan langganan</button></form>
<form v-else-if="mode==='due-date'" @submit.prevent="run('due-date',$event)">
<h3>Ubah jatuh tempo</h3><small>Jatuh tempo saat ini {{owned.find(s=>s.id===target)?.due_date || 'belum diatur'}}</small>
<label>Jatuh tempo baru<input type="date" name="due_date" required></label>
<button class="primary" :disabled="busy">Simpan jatuh tempo</button></form>
<form v-else-if="mode==='bind'" @submit.prevent="run('lookup')">
<h3>{{owned.find(s=>s.id===target)?.location}} · Binding ONT</h3>
<label>Serial ONT<input required :disabled="busy" :value="serial" @input="changed" autocapitalize="characters"></label>
<button :disabled="busy" type="submit">Cari WAN</button>
<label v-for="o in options" :key="o.path" class="candidate">
<input type="radio" v-model="choice" :value="o" :disabled="!o.ok || busy">
<span>{{o.method}} · {{o.ip}}<small>{{o.model}} · {{o.name}}</small><small>{{o.identity}} · {{o.ok?o.evidence:'Belum terverifikasi'}}</small></span></label>
<button v-if="choice" type="button" class="primary" :disabled="busy" @click="run('bind')">Ikat ke {{selected.name}} · {{owned.find(s=>s.id===target)?.location}}</button>
</form>
<p v-if="error||note" role="status" :class="error?'red':'green'">{{error||note}}</p></Modal>
<template v-else>
<div v-for="s in owned" :key="s.id" class="line service"><div><b>{{s.location}} · {{s.plan}}</b><small v-if="s.plan_id">Unduh {{s.speed}} Mbps · Unggah {{s.upload_speed==null?'belum diketahui':s.upload_speed+' Mbps'}} · Rp{{Number(s.price).toLocaleString('id-ID')}} · {{s.profile}}</small><small>Media akses · {{medium(s.access_medium)}}</small></div><div><small>Jatuh tempo {{s.due_date || 'belum diatur'}}</small><button type="button" :disabled="busy" :aria-label="'Ubah jatuh tempo '+s.location" @click="open('due-date',s.id)">Ubah jatuh tempo</button>
</div><div><p v-if="s.device">{{s.model}} · {{s.serial}}</p><small v-if="s.method">Metode perangkat · {{s.method}} · {{s.identity}} · {{s.wan_ip}}</small></div>
<button v-if="!s.device" @click="open('bind',s.id)">Ikat ONT</button><span class="pill" v-else>Terikat</span></div>
<p v-if="selected && !owned.length" class="muted">Belum ada langganan.</p></template>
<p :role="error?'alert':'status'" :class="error?'red':'green'">{{busy?'Memproses…':error || note}}</p>
</section></div>
</template>
<style scoped>
.directory{display:grid;grid-template-columns:290px 1fr;gap:16px;margin-top:18px;align-items:start}
section:first-child{max-height:74vh;overflow:auto;padding:14px}
.person,input[type=search]{display:block;width:100%;text-align:left}
input[type=search],h3,p{margin:14px 0}
.person{border:none}.person[aria-pressed=true]{background:#def5ee;color:#006452}
form{width:min(100%,480px)}.candidate{display:flex;align-items:center;gap:12px;padding:12px;background:#f2f6f7;border-radius:10px;overflow-wrap:anywhere}
.candidate input{width:18px;height:18px}
button:disabled{opacity:.6;cursor:default}
@media(max-width:760px){.directory{grid-template-columns:1fr}section:first-child{max-height:245px}}
.service{display:grid;grid-template-columns:1fr 155px 1fr auto;gap:12px;align-items:center;overflow-wrap:anywhere}.service p{margin:0}.service button{margin-top:5px}.directory{margin:0;gap:12px;grid-template-columns:260px minmax(0,1fr)}@media(max-width:1150px){.service{grid-template-columns:1fr 1fr}}@media(max-width:760px){.directory,.service{grid-template-columns:minmax(0,1fr)}.service{gap:6px}}.directory dialog form{width:100%}.directory dialog form label{margin-top:12px}.directory dialog form .primary{margin-bottom:0}</style>