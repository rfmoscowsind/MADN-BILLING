<script setup lang="ts">
import {RefreshCw,Plus} from 'lucide-vue-next'
import {confirmAction} from "./confirm"
import OnuDetail from './OnuDetail.vue'
import ConnectionDetail from './ConnectionDetail.vue'
const detail=ref<any>()
import Modal from "./Modal.vue"
import {ref,computed,onMounted,onUnmounted} from 'vue'
const props=defineProps<{csrf:string,page:string}>()
const plans=props.page==='Paket', olt=props.page==='OLT'
const rows=ref<any[]>([]),profiles=ref<string[]>([]),state=ref<any>(),draft=ref<any>(null)
const query=ref(''),filter=ref(''),busy=ref(false),error=ref(''),notice=ref('')
const sources=ref<Record<string,any>>({})
function health(name:string,limit:number){
 const s=sources.value[name]
 if(!s)return 'Belum ada data'
 if(s.last_error_code)return 'Gagal mengambil data'
 if(stale(s.last_success_at,limit))return 'Data lama'
 return s.row_count+' · '+date(s.last_success_at)
}
const status=ref('')
function condition(r:any){
 return stale(r.time,900000)||r.reconciliation==='stale'?'Data lama':r.reconciliation==='duplicate_registration'?'Duplikat':r.reconciliation==='identity_conflict'?'Konflik':r.status||'Unknown'
}
function matches(r:any){
 return !status.value||(status.value==='weak'?condition(r)==='Online'&&r.rx!=null&&Number(r.rx)<-27:condition(r)===status.value)
}
const filtered=computed(()=>rows.value.filter(r=>matches(r)&&(!filter.value||(olt?r.olt===filter.value:filter.value==='archive'?!!r.legacy_id:filter.value==='linked'?r.linked:!r.legacy_id&&!r.linked))&&Object.values(r).join(' ').toLowerCase().includes(query.value.toLowerCase().trim())))
const peaks=computed(()=>Object.fromEntries(['up_bps','down_bps'].map(k=>[k,rows.value.reduce((n,r)=>Math.max(n,Number(r[k])||0),1)])))
const order=ref('down_bps'),desc=ref(true)
const visible=computed(()=>plans||olt?filtered.value:[...filtered.value].sort((a,b)=>{
 const x=a[order.value],y=b[order.value]
 if(x==null||y==null)return Number(x==null)-Number(y==null)
 return (desc.value?-1:1)*(Number(x)-Number(y))
}))
function sort(key:string){desc.value=order.value!==key||!desc.value;order.value=key}
function rate(n:number){return n==null?'—':n>=1e6?(n/1e6).toFixed(2)+' Mbps':n>=1e3?(n/1000).toFixed(1)+' Kbps':n+' bps'}
function bytes(n:number){return n==null?'—':n>=1e9?(n/1e9).toFixed(2)+' GB':n>=1e6?(n/1e6).toFixed(2)+' MB':n>=1000?(n/1000).toFixed(1)+' KB':n+' B'}
const stale=(s:string|number,limit:number)=>!s || Date.now()-new Date(s).getTime()>limit
const date=(s:string)=>s?new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):'—'
const number=(v:number)=>v==null?'—':Number(v).toLocaleString('id-ID')
async function call(action:string,data={}){
 const res=await fetch('/admin/operations/'+action,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(data)})
 const result=await res.json()
 if(!res.ok)throw Error(result.message || 'Permintaan gagal')
 return result
}
async function refresh(action='',data:any={}){
 if(busy.value)return
 busy.value=true;error.value='';notice.value=''
 try{
  if(action){const payload=action==='save'?{...data,upload_speed:data.upload_speed===''||data.upload_speed==null?null:Number(data.upload_speed)}:data;await call(action,payload);draft.value=null;notice.value='Perubahan tersimpan.';query.value=''}
  const result=await call(plans?'plans':olt?'olt':'traffic')
  sources.value=result.sources||{};profiles.value=result.profiles||[];rows.value=result.rows;state.value=result.state
 }catch(e){error.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
async function toggle(r:any){
 const verb=r.active?'Nonaktifkan':'Aktifkan'
 if(await confirmAction(verb+' paket?',r.name+(r.active?' tidak akan tersedia untuk langganan baru. Langganan saat ini tetap berjalan.':' akan tersedia untuk langganan baru.'),verb,r.active))
  await refresh('toggle',{id:r.id,active:!r.active})
}
let timer:number
onMounted(()=>{refresh();if(!plans)timer=window.setInterval(()=>{if(!document.hidden&&!detail.value)refresh()},olt?60000:10000)})
onUnmounted(()=>clearInterval(timer))
</script>
<template>
<section class="wide ops stacked" :class="{catalog:plans}">
<OnuDetail v-if="detail&&olt" :record="detail" :csrf="csrf" @close="detail=null"/>
<ConnectionDetail v-else-if="detail" :record="detail" :csrf="csrf" @close="detail=null"/>
<div class="row between">
<div><h2>{{plans?'Katalog paket':olt?'Status ONU':'Monitor trafik MikroTik'}} · {{visible.length}}</h2>
<small v-if="plans">{{profiles.length}} profil PPPoE dari MikroTik</small>
<small v-else-if="olt">Global · {{health('olt_global',900000)}} / HSGQ SNMP · {{health('olt_hsgq',900000)}}</small>
<small v-else-if="state" :class="{red:Date.now()-Date.parse(state.time)>30000}">{{date(state.time)}} WIB · {{state.queues}} queue · {{state.matched}} dari {{state.bound}} terikat terbaca · ACS {{health('acs',180000)}}</small></div>
<div class="row ops-controls"><select v-if="!olt && !plans" v-model="filter" aria-label="Filter binding"><option value="">Semua queue</option><option value="linked">Terikat</option><option value="archive">Arsip GIS</option><option value="free">Tanpa pelanggan</option></select><select v-if="olt" v-model="filter" aria-label="Filter OLT"><option value="">Semua OLT</option><option v-for="o in [...new Set(rows.map(r=>r.olt))]" :key="o">{{o}}</option></select>
<input type="search" v-model="query" :placeholder="plans?'Cari paket atau profil':olt?'Cari serial atau ONU':'Nama, IP, akun, paket…'" aria-label="Cari">
<button class="refresh" aria-label="Muat ulang" title="Muat ulang" :disabled="busy" @click="refresh()"><RefreshCw :size="16"/></button>
<button v-if="plans" class="primary" :disabled="busy || !profiles.length" @click="draft={billing_mode:'prepaid',terms_days:0,name:'',speed:'',upload_speed:null,price:'',profile:''}"><Plus :size="15"/> Paket</button></div></div>
<div v-if="olt" class="switcher onu-states"><button v-for="[key,label] in [['','Semua'],['Online','Online'],['Offline','Offline'],['weak','RX < −27 dBm'],['Unknown','Unknown'],['Duplikat','Duplikat'],['Konflik','Konflik'],['Data lama','Data lama']]" :key="key" :aria-pressed="status===key" @click="status=key">{{label}} · {{rows.filter(r=>(!filter||r.olt===filter)&&(!key||(key==='weak'?condition(r)==='Online'&&r.rx!=null&&Number(r.rx)<-27:condition(r)===key))).length}}</button></div>
<p role="status" :class="error?'red':'green'">{{error||notice||(busy?'Memuat…':'')}}</p>
<p v-if="plans && !busy && !profiles.length" class="red">Profil belum terbaca. Periksa koneksi MikroTik di Pengaturan.</p>
<Modal v-if="draft" :title="draft.id?'Edit paket':'Tambah paket'" :busy="busy" @close="draft=null;error=''">
<form class="plan-fields" @submit.prevent="refresh('save',draft)">
<label>Nama paket<input autofocus v-model.trim="draft.name" maxlength="100" required></label>
<label>Unduh (Mbps)<input type="number" min="1" v-model.number="draft.speed" required></label>
<label>Unggah (Mbps, opsional)<input type="number" min="1" max="100000" step="1" v-model.number="draft.upload_speed"></label>
<label>Harga (Rp)<input type="number" min="0" v-model.number="draft.price" required></label>
<label>Siklus<select v-model="draft.billing_mode"><option value="prepaid">Prabayar</option><option value="postpaid">Pascabayar</option></select></label>
<label v-if="draft.billing_mode==='postpaid'">Jeda setelah akhir periode (hari)<input type="number" required min="0" max="90" v-model.number="draft.terms_days"></label>
<label>Profil PPPoE<select v-model="draft.profile" required><option value="">Pilih profil</option><option v-for="p in profiles" :key="p">{{p}}</option></select></label>
<p v-if="error" role="alert" class="red">{{error}}</p><div class="row"><button type="button" :disabled="busy" @click="draft=null">Batal</button><button class="primary" :disabled="busy">{{busy?'Menyimpan…':'Simpan paket'}}</button></div>
</form></Modal>
<div class="traffic-strip" v-if="!olt&&!plans"><b>{{visible.length}} queue</b><span class="down">↓ {{rate(visible.reduce((n,r)=>n+Number(r.down_bps||0),0))}}</span><span class="up">↑ {{rate(visible.reduce((n,r)=>n+Number(r.up_bps||0),0))}}</span><small>Interval 10 detik · Total sejak reset</small>
<select class="mobile-sort" aria-label="Urutkan trafik" v-model="order"><option value="down_bps">Unduh</option><option value="up_bps">Unggah</option><option value="down_bytes">Total unduh</option><option value="up_bytes">Total unggah</option></select><button class="mobile-sort" @click="desc=!desc">{{desc?'Terbesar':'Terkecil'}}</button></div><div class="scroll"><table>
<thead v-if="!plans&&!olt"><tr><th>Identitas</th><th>Pelanggan / Paket</th>
<th v-for="[key,label] in [['down_bps','↓ Download'],['up_bps','↑ Upload'],['down_bytes','Total turun'],['up_bytes','Total naik']]" :key="key" :aria-sort="order===key?(desc?'descending':'ascending'):'none'"><button class="sort" @click="sort(key)">{{label}} {{order===key?(desc?'▾':'▴'):'↕'}}</button></th>
<th>Uptime</th><th>Sampel WIB</th></tr></thead>
<thead v-else><tr><th v-for="h in plans?['Nama paket','Unduh','Unggah','Harga','Profil PPPoE','Status','Aksi']:olt?['OLT','PON / ONU','Serial','Status','RX ONU','TX ONU','Alasan OLT','Sampel WIB']:['Identitas','Upload','Download','Δ naik / turun (B)','Uptime','Dibaca']" :key="h">{{h}}</th></tr></thead>
<tbody><tr v-for="r in visible" :class="{inspectable:olt?r.serial:r.subscription_id||r.legacy_id}" @click="(olt?r.serial:r.subscription_id||r.legacy_id)&&(detail=r)" :key="r.source_key||r.id||r.device_id||r.olt+'-'+r.pon+'-'+r.onu+'-'+r.serial">
<template v-if="plans"><td><b>{{r.name}}</b><small>{{r.billing_mode==='postpaid'?`Pascabayar +${r.terms_days} hari`:'Prabayar'}}</small></td><td data-label="Unduh" class="down">↓ {{r.speed}} Mbps</td><td data-label="Unggah" class="up">{{r.upload_speed==null?'—':'↑ '+r.upload_speed+' Mbps'}}</td><td data-label="Harga"><b>Rp{{number(r.price)}}</b></td><td data-label="Profil PPPoE">{{r.profile}}</td><td><span class="pill" :class="{warn:!r.active}">{{r.active?'Aktif':'Nonaktif'}}</span></td>
<td class="actions"><button class="link" @click="draft={...r}">Edit</button><button :disabled="busy" @click="toggle(r)">{{r.active?'Nonaktifkan':'Aktifkan'}}</button></td></template>
<template v-else-if="olt">
<td><b>{{r.olt}}</b></td><td data-label="PON / ONU">{{r.pon}} / {{r.onu}}</td>
<td><button v-if="r.serial" class="inspect">{{r.serial}}</button><span v-else>—</span></td>
<td><span class="pill" :class="{offline:condition(r)==='Offline',warn:condition(r)==='Data lama'}">{{condition(r)}}</span></td>
<td data-label="RX ONU" :class="{red:r.rx!=null&&r.rx<-27}">{{r.rx==null?'—':Number(r.rx).toFixed(2)+' dBm'}}</td>
<td data-label="TX ONU">{{r.tx==null?'—':Number(r.tx).toFixed(2)+' dBm'}}</td>
<td data-label="Alasan OLT">{{r.reason||'—'}}</td><td data-label="Sampel WIB">{{date(r.time)}}</td></template>
<template v-else>
<td><b>{{r.identity}}</b><small>{{r.method}} · {{r.target||'—'}}</small></td>
<td><button v-if="r.subscription_id||r.legacy_id" class="inspect">{{r.customer||r.identity}}</button><span v-else>—</span><small>{{r.legacy_id?'GIS · ':''}}{{r.plan||'Belum terikat'}}</small></td>
<td :data-label="key==='down_bps'?'↓ Unduh':'↑ Unggah'" v-for="key in ['down_bps','up_bps']" :key="key" :class="key==='down_bps'?'down':'up'">{{rate(r[key])}}
<progress v-if="r[key]!=null" :value="Number(r[key])" :max="peaks[key]" title="Relatif terhadap trafik tertinggi saat ini"/></td>
<td data-label="Total unduh">{{bytes(r.down_bytes)}}</td><td data-label="Total unggah">{{bytes(r.up_bytes)}}</td><td data-label="Durasi">{{r.uptime||'—'}}</td>
<td data-label="Sampel WIB">{{date(r.sampled_at)}}<small :class="{red:error||stale(r.sampled_at,30000)}">{{error||stale(r.sampled_at,30000)?'Data lama':r.quality==='gap'?'Jeda polling':r.quality==='counter_reset'?'Reset':'Terkini'}}</small></td></template>
</tr></tbody></table></div>
<p v-if="!visible.length && !busy" class="muted">{{query?'Tidak ada hasil.':plans?'Belum ada paket.':olt?'Belum ada snapshot ONU.':'Tidak ada sampel untuk filter ini.'}}</p>
</section></template>
<style scoped>
.ops form{width:100%;display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));align-items:end;gap:12px;background:#f3f7f8;padding:14px;border-radius:10px}
.ops form label,.ops form button{margin:0}.ops form input,.ops select{display:block;width:100%;padding:10px;background:white}
.ops form .primary{background:var(--t)}.ops>.row select{width:auto}.ops p:not(:empty){margin:14px 0}
.ops td{white-space:nowrap;font-variant-numeric:tabular-nums}.ops th{position:sticky;top:0;background:#f3f7f8}.scroll{max-height:65vh;margin-top:16px}
.ops tbody tr:hover{background:#f2faf8}
@media(max-width:850px){.ops>.row,.ops .row{flex-wrap:wrap}.ops input{max-width:100%}.ops{padding:12px}}
.ops .sort{background:none;border:0;padding:0;color:inherit;font-weight:600;white-space:nowrap}.down,.up{font-weight:650;color:#087358}.up{color:#985705}progress{display:block;height:5px;width:98px;accent-color:currentColor;margin-top:4px}.ops th{z-index:1}.ops .scroll{max-height:calc(100dvh - 225px);min-height:230px}.ops form.plan-fields{background:white;padding:0;grid-template-columns:1fr 1fr;gap:16px;align-items:start}
.plan-fields label:first-child,.plan-fields label:last-of-type,.plan-fields .row,.plan-fields p{grid-column:1/-1}
.ops form.plan-fields :is(input,select){margin-top:5px;min-height:38px;font-weight:400}
.plan-fields .row{justify-content:flex-end;border-top:1px solid #dee6ea;padding-top:14px}
.plan-fields .primary{width:auto}
@media(max-width:520px){.ops form.plan-fields{grid-template-columns:1fr;gap:10px}}.traffic-strip{display:flex;align-items:center;gap:14px;flex-wrap:wrap;padding-top:10px;font-variant-numeric:tabular-nums}.traffic-strip small{margin-left:auto}.ops .scroll{margin-top:10px}.onu-states{flex-wrap:wrap;margin:12px 0 0}.ops .inspect{font-family:ui-monospace,monospace}.ops .red{color:#ab3e24}
.ops .traffic-strip{padding:10px 12px;background:#f3f7fa;border-radius:7px;margin-top:12px;font-size:14px}
.ops .pill.offline{color:#ac3043;background:#fcebed}
.ops .ops-controls select{padding:7px 10px}.ops-controls input[type=search]{width:226px}
.ops .ops-controls{align-items:center;gap:7px}.ops .ops-controls .refresh{width:35px;padding:7px}
.ops progress{margin-bottom:0;max-width:100%}.ops td .inspect{font-size:12px}
.ops .scroll{min-height:0;margin-top:14px}
.ops .actions button+button{margin-left:6px}
@media(max-width:700px){.ops .ops-controls{width:100%}.ops .ops-controls input[type=search]{flex:1;min-width:142px}.ops .ops-controls select{max-width:calc(100% - 45px)}.ops .traffic-strip{gap:8px}.ops .traffic-strip small{margin:0;width:100%}.ops .onu-states{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}.ops .onu-states button:last-child{grid-column:span 2}.ops .scroll td{min-width:0}.catalog td:first-child{grid-column:1/-1}}
</style>
