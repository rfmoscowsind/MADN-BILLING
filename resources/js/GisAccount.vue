<script setup lang="ts">
import {computed,ref,onMounted,onUnmounted} from 'vue'
import {Activity,Router,RefreshCw,History,ReceiptText,UserRound} from 'lucide-vue-next'
import OpticalReadings from './OpticalReadings.vue'
const props=defineProps<{id:number,native?:boolean,call:(action:string,data?:any)=>Promise<any>,rx:string}>()
const data=ref<any>(),busy=ref(false),failed=ref(false)
async function refresh(){
 if(busy.value)return
 busy.value=true;failed.value=false
 try{data.value=await props.call(props.native?'subscription-detail':'gis-account',{id:props.id})}
 catch{failed.value=true}
 finally{busy.value=false}
}
let timer:number
function updateVisible(){
 if(!document.hidden && !previous.value)void refresh()
}
onMounted(()=>{
 void refresh()
 timer=window.setInterval(updateVisible,10000)
 document.addEventListener('visibilitychange',updateVisible)
})
onUnmounted(()=>{
 window.clearInterval(timer)
 document.removeEventListener('visibilitychange',updateVisible)
})
const a=computed(()=>data.value?.account)
const previous=ref(false),focusDay=ref('')
const activeDay=computed(()=>d.value.find((r:any)=>r.day===focusDay.value)??d.value.at(-1))
const month=computed(()=>previous.value?data.value?.previous:data.value?.month)
const d=computed(()=>data.value?.daily.filter((r:any)=>r.day.startsWith(month.value+'-'))??[])
const sum=(k:string)=>d.value.reduce((n:number,r:any)=>n+Number(r[k]),0)
const peak=computed(()=>Math.max(0,...d.value.flatMap((r:any)=>[Number(r.down),Number(r.up)])))
const calendar=computed(()=>{
 const [year,m]=String(month.value).split('-').map(Number)
 const samples=new Map<string,any>(d.value.map((r:any)=>[r.day,r]))
 return Array.from({length:new Date(year,m,0).getDate()},(_,i)=>{
  const day=String(i+1).padStart(2,'0')
  return {day,r:samples.get(month.value+'-'+day)}
 })
})
const height=(n:number)=>peak.value>0?100*Number(n)/peak.value+'%':'0%'
const monthText=(m:string)=>new Date(m+'-01T00:00:00+07:00').toLocaleDateString('id-ID',{month:'short',year:'numeric',timeZone:'Asia/Jakarta'})
const fmt=(n:number)=>n.toLocaleString('id-ID',{maximumFractionDigits:2})
const bytes=(v:number)=>{
 const n=Number(v)
 return n>=1e9?fmt(n/1e9)+' GB':n>=1e6?fmt(n/1e6)+' MB':n>=1e3?fmt(n/1e3)+' KB':fmt(n)+' B'
}
const rate=(n:number)=>n==null?'—':n>=1e6?fmt(n/1e6)+' Mbps':n>=1e3?fmt(n/1000)+' Kbps':fmt(Number(n))+' bps'
const money=(n:number)=>n==null?'—':'Rp'+fmt(Number(n))
const time=(t:number)=>t?new Date(t*1000).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):'—'
const info=computed(()=>data.value?.ont)
const session=computed(()=>data.value?.session)
const sessionDuration=(value:unknown)=>{
 const raw=String(value??'').trim()
 if(!raw)return String.fromCharCode(8212)
 const m=raw.match(/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/i)
 if(!m||!m[0])return raw
 const weeks=Number(m[1]||0),days=Number(m[2]||0),hours=Number(m[3]||0),minutes=Number(m[4]||0),seconds=Number(m[5]||0)
 const calendar=[]
 if(weeks)calendar.push(String(weeks)+' minggu')
 if(days)calendar.push(String(days)+' hari')
 if(calendar.length){
  if(hours||minutes||seconds)calendar.push([hours,minutes,seconds].map(n=>String(n).padStart(2,'0')).join(':'))
  return calendar.join(' ')
 }
 const parts=[]
 if(hours)parts.push(String(hours)+' jam')
 if(minutes)parts.push(String(minutes)+' menit')
 if(seconds||parts.length===0)parts.push(String(seconds)+' detik')
 return parts.join(' ')
}
const status=computed(()=>session.value?'Online':data.value.lease==='verified'?'DHCP terikat':a.value.method==='pppoe'?(data.value.sample?.online===false?'Offline':'Belum terkonfirmasi'):data.value.sample?'Queue terpantau':'Belum terpantau')
</script>
<template>
<div class="account">
<div class="tools"><small>{{data?'Diperbarui '+time(data.read_at)+' WIB':busy?'Memuat detail koneksi…':''}}</small><button :disabled="busy" @click="refresh"><RefreshCw :size="14"/>{{busy?'Memuat…':'Segarkan'}}</button></div>
<p role="alert" v-if="failed">{{data?'Pembaruan gagal. Data terakhir masih ditampilkan.':'Detail akun tidak tersedia. Coba lagi.'}}</p>
<template v-if="data">
<p class="warning" role="status" v-if="data.errors.length">{{data.errors.join(' · ')}}</p>
<div class="strip">
<div><small>Status koneksi</small><b :class="{ok:session}">{{status}}</b><small>{{session?.uptime?sessionDuration(session.uptime):a.method.toUpperCase()}}</small></div>
<div><small>Paket</small><b>{{a.plan||'—'}}</b><small>{{money(a.price)}}</small></div>
<div><small>IP</small><b>{{session?.ip||a.ip||'—'}}</b><small>{{a.method.toUpperCase()}}</small></div>
<div><small>MAC</small><b>{{session?.mac||a.mac||'—'}}</b><small>{{session?.mac?'Sesi':'Terdaftar'}}</small></div>
<div><small>↓ Unduh</small><b class="blue">{{rate(data.sample?.rx_bps)}}</b></div>
<div><small>↑ Unggah</small><b class="gold">{{rate(data.sample?.tx_bps)}}</b></div>
</div>
<div class="columns"><div>
<section class="usage"><div class="title"><Activity :size="16"/>Pemakaian harian
<select aria-label="Bulan pemakaian" v-model="previous" @change="focusDay=''"><option :value="false">{{monthText(data.month)}}</option><option :value="true">{{monthText(data.previous)}}</option></select></div>
<template v-if="d.length">
<div class="legend"><b class="blue">↓ {{bytes(sum('down'))}}</b><b class="gold">↑ {{bytes(sum('up'))}}</b><b>Total {{bytes(sum('down')+sum('up'))}}</b></div>
<div class="plot" v-if="peak>0"><div class="axis"><span>{{bytes(peak)}}</span><span>{{bytes(peak/2)}}</span><span>0</span></div>
<div class="bars" aria-label="Pemakaian harian" role="list">
<div v-for="{day,r} in calendar" :key="day" role="listitem" :aria-label="r?r.day+', unduh '+bytes(r.down)+', unggah '+bytes(r.up):day+', tanpa sampel'" :tabindex="r?0:undefined" :class="{chosen:r&&activeDay?.day===r.day, recorded:r}"
 @mouseenter="r&&(focusDay=r.day)" @click="r&&(focusDay=r.day)" @focus="r&&(focusDay=r.day)"
 :title="r?r.day+' · '+r.source+' ↓ '+bytes(r.down)+' ↑ '+bytes(r.up):day+' · Tidak ada sampel'">
 <template v-if="r"><i :style="{height:height(r.down)}"></i><i :style="{height:height(r.up)}"></i></template><span v-if="Number(day)===1||Number(day)%5===0">{{day}}</span>
</div></div></div>
<p v-else class="zero">Tidak ada trafik pada interval yang tercatat.</p>
<div class="tip" v-if="activeDay"><b>{{activeDay.day}}</b><span class="blue">↓ {{bytes(activeDay.down)}}</span><span class="gold">↑ {{bytes(activeDay.up)}}</span></div>
<small v-if="activeDay?.source==='Collector'">{{activeDay.samples}} sampel · {{fmt(Number(activeDay.down)+Number(activeDay.up))}} byte</small>
<details><summary>Rincian harian · {{d.length}} hari tercatat</summary>
<table><thead><tr><th>Hari</th><th>Unduh</th><th>Unggah</th><th>Sumber</th></tr></thead><tbody><tr v-for="r in d" :key="r.day"><td>{{r.day.slice(5)}}</td><td>{{bytes(r.down)}}</td><td>{{bytes(r.up)}}</td><td>{{r.source}}</td></tr></tbody></table></details>
<small><span v-if="a.method==='ipoe'">Histori berdasarkan IP terdaftar, kepemilikan lampau belum diverifikasi. </span></small>
</template><p v-else>Belum ada sampel untuk bulan ini.</p></section>
<section class="events">
<div class="title"><History :size="16"/>3 diskoneksi terakhir <small>30 hari · WIB</small></div>
<div v-for="e in data.disconnects" :key="e.sampled_at" class="event"><time>{{time(Date.parse(e.sampled_at)/1000)}}</time><span>{{e.olt}} {{e.pon_id}}/{{e.onu_id}}</span><strong>{{e.reason||'Penyebab tidak tercatat'}}</strong></div>
<small v-if="!data.disconnects?.length">{{data.disconnects==null?'Riwayat ONU belum tersedia.':'Tidak ada diskoneksi ONU yang tercatat.'}}</small>
<template v-if="data.history"><div class="history-label"><b>Sesi PPPoE berakhir</b><small>Arsip {{time(data.history.asof)}}</small></div>
<div class="event" v-for="end in data.history.ends" :key="end"><time>{{time(end)}}</time><span>{{a.username}}</span></div>
<small v-if="!data.history.ends.length">Tidak ada sesi berakhir dalam arsip.</small></template>
</section>
<section class="profile"><div class="title"><UserRound :size="16"/>Profil layanan</div><dl>
<dt>ID pelanggan</dt><dd>{{a.code}}</dd><dt>Nama</dt><dd>{{a.name}}</dd><dt>Akun</dt><dd>{{a.username||'—'}}</dd><template v-if="a.native"><dt>Lokasi</dt><dd>{{a.location}}</dd></template><dt>{{a.native?'Jatuh tempo':'Berakhir'}}</dt><dd>{{a.expiry||'—'}}</dd>
</dl></section>
</div><div>
<section><div class="title"><Router :size="16"/>ONT / Modem</div>
<p v-if="a.conflict">Serial tidak unik atau berbeda. Perlu verifikasi ONT.</p>
<dl v-else>
<dt>Serial ACS</dt><dd>{{a.acs_serial||a.serial||'—'}}</dd>
<dt>Serial GPON</dt><dd>{{data.olt_note?.startsWith('Serial tidak ditemukan')?'Belum cocok':a.gpon_serial||'—'}}</dd>
<template v-if="info"><dt>Vendor / Model</dt><dd>{{info.vendor}} {{info.model}}</dd>
<dt>HW / Firmware</dt><dd>{{info.hardware||'—'}} / {{info.firmware||'—'}}</dd>
<dt>SSID 1 / Klien</dt><dd>{{info.ssid||'—'}} · {{info.clients??'—'}}</dd>
<dt>Uptime ONT</dt><dd>{{info.uptime!=null?Math.floor(info.uptime/3600)+' jam':'—'}}</dd>
</template>
<template v-else><dt>ACS</dt><dd>Belum tersedia</dd></template></dl>
<div v-if="!a.conflict" class="olt-reading">
<strong>Optik ONU dari OLT</strong>
<template v-if="data.optical && (data.optical.rx_onu_dbm!=null || data.optical.tx_onu_dbm!=null)">
<div>RX {{data.optical.rx_onu_dbm!=null?Number(data.optical.rx_onu_dbm).toFixed(2).replace('.',',')+' dBm':'—'}} · TX {{data.optical.tx_onu_dbm!=null?Number(data.optical.tx_onu_dbm).toFixed(2).replace('.',',')+' dBm':'—'}}</div>
<small v-if="data.optical.sampled_at">{{time(Date.parse(data.optical.sampled_at)/1000)}} WIB</small></template>
<div v-else>{{data.olt_note||'Belum ada sampel valid'}}</div></div>
<OpticalReadings :inform="info?.inform" v-if="!a.conflict && info"  :optical="info.optical"/></section>
<section><div class="title">{{a.method==='pppoe'?'Sesi PPPoE':a.method==='ipoe'?'Queue IPoE':'Queue IP statik'}}</div>
<dl v-if="session"><dt>NAS</dt><dd>{{session.nas}}</dd><dt>Durasi sesi</dt><dd>{{sessionDuration(session.uptime)}}</dd></dl>
<p v-else-if="a.method==='pppoe'">Tidak ada sesi tunggal yang terkonfirmasi.</p>
<dl v-else-if="data.sample">
<dt>Target</dt><dd>{{data.sample.target||a.ip||'—'}}</dd>
<dt>Kualitas sampel</dt><dd>{{({ok:'Valid',gap:'Jeda data',counter_reset:'Counter direset',baseline:'Sampel awal'} as Record<string,string>)[data.sample.quality]||'Belum diketahui'}}</dd></dl>
<p v-else>Belum ada sampel queue dalam 30 detik terakhir.</p>
<small v-if="data.sample">{{time(Date.parse(data.sample.sampled_at)/1000)}} WIB{{a.method==='pppoe'&&data.sample.quality!=='ok'?' · '+data.sample.quality:''}}</small></section>
<section class="history"><div class="title"><ReceiptText :size="16"/>Pembayaran terakhir <span>{{a.payments?.length||0}}</span></div>
<div v-for="(pay,i) in a.payments" :key="i" class="pay"><b>{{money(pay.amount)}} · {{pay.status}}</b><small>{{time(pay.date)}} · {{pay.method||'—'}}</small></div>
<p v-if="!a.payments?.length">Belum ada riwayat pembayaran.</p>
<small v-if="!a.native">Billing lama · {{time(a.at)}} WIB</small></section>
</div></div></template></div>
</template>
<style scoped>
.account{margin:10px 15px 14px;font-size:13px;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.tools,.title,.legend,.tip,.event,.history-label{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:space-between}
.tools button{display:inline-flex;align-items:center;gap:6px}
.tools,.strip{margin-bottom:10px}
.strip,.columns{display:grid;gap:12px;min-width:0}
.strip{grid-template-columns:1.1fr 1.4fr 1fr 1.3fr 1fr 1fr;gap:0;background:#fff;border:1px solid var(--l);border-radius:9px}
.strip>div{padding:11px 13px;min-width:0;border-right:1px solid #e6ebee}
.strip>div:last-child{border:0}.strip b{display:block;margin:2px 0;font-size:14px}
.columns{grid-template-columns:minmax(0,1.3fr) minmax(0,1fr)}
.columns>div{display:flex;flex-direction:column;gap:11px;min-width:0}
.account .columns section{background:white;border:1px solid var(--l);padding:11px 14px;border-radius:9px;box-shadow:none}
.title{border-bottom:1px solid #e4e9ec;padding-bottom:9px;margin-bottom:9px;font-weight:650;justify-content:flex-start;font-size:14px}
.title svg{color:#196d7c}.title>:last-child:not(svg){margin-left:auto}.title small{font-weight:400}
dl{display:grid;grid-template-columns:35% 1fr;gap:6px;margin:0}dt{color:#526675}dd{text-align:right;font-weight:550;margin:0;min-width:0}
.blue{color:#096a80}.gold{color:#975316}.ok{color:#087253}
.legend{justify-content:start;gap:15px}.legend b:last-child{margin-left:auto}
.plot{display:grid;grid-template-columns:58px minmax(0,1fr);gap:8px}
.axis{display:flex;flex-direction:column;justify-content:space-between;font-size:11px;text-align:right;color:#526675;margin:9px 0 19px}
.bars{display:flex;height:148px;margin:16px 0 26px;border-bottom:1px solid #bacbd5;background:repeating-linear-gradient(#dfebee 0 1px,transparent 1px 25%)}
.bars div{position:relative;display:flex;align-items:end;justify-content:center;flex:1;min-width:0;gap:1px}
.bars i{background:#107289;width:40%;border-radius:2px 2px 0 0}.bars i+i{background:#cb854b}
.bars span{white-space:nowrap;position:absolute;bottom:-19px;font-size:10px;color:#536976}
.bars .recorded{cursor:pointer}.bars .chosen{background:#0a758014}
.tip{border-radius:6px;background:#eff5f8;padding:7px 10px;margin:5px 0 8px;font-size:12px}
.history-label{margin-top:12px}.event,.pay{border-bottom:1px solid #e3eaf0;padding:7px 0;font-size:12px}.event strong{color:#963f22}
.account p{padding:5px 0;color:#526675}.account .warning{background:#fff3dd;color:#7e4100;padding:8px 12px;margin-bottom:10px;border-radius:6px}
.account .zero{padding:28px 0;text-align:center}.account details{overflow:auto}.account summary{color:#075f7c;font-weight:550}
@media(max-width:940px){.strip{grid-template-columns:repeat(3,minmax(0,1fr))}.strip>div{padding:8px 10px}.columns{grid-template-columns:1fr 1fr}}
@media(max-width:780px){.columns{grid-template-columns:minmax(0,1fr)}.account{margin:8px}.account .columns section{padding:10px}.strip{grid-template-columns:repeat(2,minmax(0,1fr))}.account .strip b{font-size:13px}.account .tools{gap:4px}.account .tools small{font-size:11px}.legend{gap:8px;font-size:12px}.bars{height:112px}.plot{grid-template-columns:46px minmax(0,1fr)}.axis{font-size:10px}.tip{gap:4px}.account section table :is(th,td){padding:4px}}

.account .usage .title select{width:auto;font-size:12px;font-weight:550;min-height:30px;padding:4px 6px}
@media(min-width:941px){
.profile dl{grid-template-columns:auto minmax(0,1fr) auto minmax(0,1fr);gap:7px 12px}
.profile dd{text-align:left}
}
@media(min-width:781px) and (max-height:850px){
.account .columns section{padding:8px 11px}.title{padding-bottom:6px;margin-bottom:6px}
.columns>div{gap:8px}.bars{height:112px}.strip>div{padding:7px 10px}
.account dl{row-gap:4px}.account .tools{margin-bottom:6px}
}
@media(max-width:460px){.account .title{font-size:13px;gap:5px}.account .usage .title select{max-width:99px}.account .tip{font-size:11px}}
.olt-reading{padding:8px 10px;margin-top:10px;border:1px solid #dbe4eb;border-radius:7px;font-size:12px;line-height:1.55;color:#405565}
</style>
