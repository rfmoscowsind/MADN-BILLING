<script setup lang="ts">
import {computed,ref,onMounted,inject} from 'vue'
import OpticalReadings from './OpticalReadings.vue'
import Modal from './Modal.vue'
const props=defineProps<{record:any,csrf:string,acs?:any[]}>()
defineEmits<{close:[]}>()
const data=ref<any>(),error=ref(''),busy=ref(false),hours=ref(24),cursor=ref<number>()
const inventory=inject<any[]>('acsInventory',[])
const acs=computed(()=>{
 const sn=data.value?.binding?.acs_serial
 if(!sn)return null
 const matches=(props.acs||inventory).filter(r=>r[1]?.toUpperCase()===sn.toUpperCase())
 return matches.length===1?matches[0]:null
})
const acsDetail=computed(()=>data.value?.acs)
const current=computed(()=>data.value?.current)
const binding=computed(()=>data.value?.binding)
const reconcileLabel=(r:string)=>({duplicate_registration:'Registrasi lama/duplikat',identity_conflict:'Konflik serial',stale:'Data lama',unidentified:'Identitas belum tersedia'} as Record<string,string>)[r]||''
const stamp=(s:string)=>s?new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta',day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit',second:'2-digit'}):'—'
const dbm=(v:any)=>v==null?'—':Number(v).toFixed(2).replace('.',',')+' dBm'
async function fetchData(){
 if(busy.value)return
 busy.value=true;error.value='';cursor.value=undefined
 try{
 const {olt,pon,onu,serial}=props.record
 const res=await fetch('/admin/operations/onu',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify({olt,pon,onu,serial}),signal:AbortSignal.timeout(10000)})
 const result=await res.json()
 if(!res.ok)throw Error(result.message)
 data.value=result
 }catch(e){data.value=null;error.value=e instanceof Error?e.message:'Gagal memuat ONU'}
 finally{busy.value=false}
}
onMounted(fetchData)
const end=computed(()=>Date.parse(current.value.time))
const period=computed(()=>hours.value*3600000)
const samples=computed(()=>data.value.samples.filter((p:any)=>end.value-Date.parse(p.time)<=period.value))
const valid=computed(()=>samples.value.filter((p:any)=>p.rx!=null))
const min=computed(()=>Math.min(...valid.value.map((p:any)=>Number(p.rx))))
const max=computed(()=>Math.max(...valid.value.map((p:any)=>Number(p.rx))))
const bottom=computed(()=>Math.floor(min.value)-1),top=computed(()=>Math.ceil(max.value)+1)
const x=(p:any)=>640*(1-(end.value-Date.parse(p.time))/period.value)
const y=(p:any)=>150*(top.value-p.rx)/(top.value-bottom.value)
const path=computed(()=>samples.value.map((p:any,i:number)=>{
 const prev=samples.value[i-1]
 if(p.rx==null)return ''
 const continuous=prev?.rx!=null&&Date.parse(p.time)-Date.parse(prev.time)<=600000
 return (continuous?'L':'M')+x(p)+' '+y(p)
}).join(' '))
const focus=computed(()=>samples.value[cursor.value??samples.value.length-1])
function inspect(e:PointerEvent){
 const box=(e.currentTarget as SVGElement).getBoundingClientRect()
 const pos=(e.clientX-box.left)/box.width*640
 cursor.value=samples.value.reduce((i:number,p:any,j:number)=>Math.abs(x(p)-pos)<Math.abs(x(samples.value[i])-pos)?j:i,0)
}
</script>
<template>
<Modal class="onu-dialog" :title="record.serial+' · '+record.olt+' '+record.pon+'/'+record.onu" :busy="false" @close="$emit('close')">
<div class="onu-body">
<div class="row between"><small>{{current?.vendor}} · {{current?stamp(current.time)+' WIB':'Membaca sampel OLT…'}}</small>
<button :disabled="busy" @click="fetchData">Segarkan</button></div>
<p v-if="error" role="alert">{{error}}</p>
<template v-if="current">
<div class="values"><div><small>Status ONU</small><b>{{Date.now()-end>900000?'Data lama':reconcileLabel(current.reconciliation)||current.status}}</b></div>
<div v-for="[key,label] in [['rx','RX ONU'],['tx','TX ONU'],['upstream','RX di OLT']]" :key="key"><small>{{label}}</small><b>{{dbm(current.status==='Online' && current.quality==='ok'?current[key]:null)}}</b></div></div>
<div class="row between"><small>Optik: {{current.optical_time?stamp(current.optical_time)+' WIB':'—'}} · {{current.details?.model||'Model belum terbaca'}}</small><small>{{current.uptime_seconds!=null?'Uptime '+Math.floor(Number(current.uptime_seconds)/3600)+'j '+Math.floor(Number(current.uptime_seconds)%3600/60)+'m':''}}</small></div>
<div v-if="current.last_reason || current.details?.last_deregister_raw" class="log"><span>Alasan putus terakhir (riwayat)</span><b>{{current.last_reason||'—'}}</b></div>
<small v-if="current.details?.clock_quality==='unverified'">Jam perangkat belum terverifikasi. Register: {{current.details?.last_register_raw||'—'}} · Putus: {{current.details?.last_deregister_raw||'—'}} (mentah OLT).</small>
<div v-if="binding" class="log"><span>PPPoE terikat / sesi</span><b>{{binding.confirmed_pppoe||'Belum terikat'}} · {{binding.session_status==='online'?'Online':binding.session_status==='offline'?'Offline':'Belum terverifikasi'}}</b></div>
<div v-if="binding?.binding_conflict" role="status">Konflik binding. Perlu pemeriksaan admin.</div>
<div v-if="binding?.acs_candidates?.length || binding?.legacy_candidates?.length"><small>Kandidat identitas (bukan binding)</small>
<div class="log" v-for="(c,i) in binding.acs_candidates" :key="'acs-'+i"><span>ACS · {{c.observed_at?stamp(c.observed_at)+' WIB':'Waktu parameter tidak tersedia'}}</span><b>{{c.username}}</b></div>
<div class="log" v-for="c in binding.legacy_candidates" :key="'legacy-'+c"><span>Arsip GIS</span><b>{{c}}</b></div></div>
<div class="row between"><h2>Riwayat RX ONU</h2><div class="switcher"><button v-for="h in [1,6,24]" :key="h" :aria-pressed="hours===h" @click="hours=h;cursor=undefined">{{h}} jam</button></div></div>
<template v-if="valid.length">
<div class="plot"><div><small>{{top}}</small><small>dBm</small><small>{{bottom}}</small></div>
<svg viewBox="0 0 640 150" preserveAspectRatio="none" aria-label="Daya terima optik ONU" role="img" @pointermove="inspect" @pointerdown="inspect">
<path :d="path" fill="none" stroke="#087789" stroke-width="2" vector-effect="non-scaling-stroke"/>
<circle v-for="p in valid" :key="p.time" :cx="x(p)" :cy="y(p)" r="2" fill="#087789"/>
<line v-if="focus" :x1="x(focus)" :x2="x(focus)" y1="0" y2="150" stroke="#6a8a9c" stroke-dasharray="4 3"/>
</svg></div>
<input aria-label="Pilih waktu sampel" type="range" min="0" :max="samples.length-1" :value="cursor??samples.length-1" @input="cursor=Number(($event.target as HTMLInputElement).value)">
<div class="row between"><small>−{{hours}} jam</small><b>{{stamp(focus.time)}} · {{dbm(focus.rx)}}</b><small>Terakhir</small></div>
<small>{{valid.length}} sampel RX · Min {{dbm(min)}} · Maks {{dbm(max)}}</small>
</template>
<p v-else>Tidak ada pembacaan RX valid pada rentang ini.</p>
<div class="pair"><section><h2>3 diskoneksi terakhir</h2><small>30 hari · WIB</small>
<div class="log" v-for="e in data.events" :key="e.time"><span>{{e.window_start?stamp(e.window_start)+' – ':''}}{{stamp(e.time)}}</span><b>{{e.reason||'Alasan tidak tercatat'}}</b></div>
<p v-if="!data.events.length">Tidak ada transisi online ke offline yang tercatat.</p></section>
<section><h2>GenieACS</h2><div class="log"><span>Serial ACS</span><b>{{acsDetail?binding?.acs_serial:'Belum cocok'}}</b></div><div class="log"><span>Model</span><b>{{acsDetail?.vendor}} {{acsDetail?.model||acs?.[0]||'—'}}</b></div><div v-if="!acsDetail" class="log"><span>Kontak terakhir</span><b>{{stamp(acsDetail?.inform||acs?.[2])}}</b></div>
<OpticalReadings :inform="acsDetail?.inform" v-if="acsDetail" :optical="acsDetail.optical"/>
<small v-else-if="!acs">Serial belum cocok atau detail ACS tidak tersedia.</small>
<small v-else>Detail parameter optik belum tersedia dari ACS.</small></section></div>
</template></div></Modal>
</template>
<style>
dialog.editor-modal.onu-dialog{width:min(830px,calc(100vw - 22px));overflow-wrap:anywhere}
.onu-body{display:grid;gap:12px;grid-template-columns:minmax(0,1fr)}
.onu-body .values,.onu-body .pair{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.onu-body .values{padding:12px;background:#f0f6f8;border-radius:7px;font-size:16px}
.onu-body .pair{grid-template-columns:1.3fr 1fr}
.onu-body .log{display:flex;justify-content:space-between;gap:8px;padding:8px 0;border-top:1px solid #e3ebef;flex-wrap:wrap}
.onu-body .plot{display:flex;gap:9px}.onu-body .plot div{display:flex;flex-direction:column;justify-content:space-between}
.onu-body svg{flex:1;min-width:0;height:164px;background:repeating-linear-gradient(#dfe9ee 0 1px,transparent 1px 25%);cursor:crosshair}
.onu-body input[type=range]{width:100%;padding:0;margin:0}.onu-body p{padding:10px 0;color:#526675}
@media(max-width:620px){.onu-body .values{grid-template-columns:1fr 1fr;font-size:14px}.onu-body .pair{grid-template-columns:minmax(0,1fr)}.onu-dialog .modal-body{padding:12px}}</style>
