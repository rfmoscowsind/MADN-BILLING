<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
const props=defineProps<{id:number,native?:boolean,call:(action:string,data?:any)=>Promise<any>,rx:string}>()
const data=ref<any>(),busy=ref(false),failed=ref(false)
async function refresh(){
 if(busy.value)return
 busy.value=true;failed.value=false
 try{data.value=await props.call(props.native?'subscription-detail':'gis-account',{id:props.id})}
 catch{failed.value=true;data.value=null}
 finally{busy.value=false}
}
onMounted(refresh)
const a=computed(()=>data.value?.account)
const previous=ref(false),focusDay=ref('')
const activeDay=computed(()=>d.value.find((r:any)=>r.day===focusDay.value)??d.value.at(-1))
const month=computed(()=>previous.value?data.value?.previous:data.value?.month)
const d=computed(()=>data.value?.daily.filter((r:any)=>r.day.startsWith(month.value+'-'))??[])
const sum=(k:string)=>d.value.reduce((n:number,r:any)=>n+Number(r[k]),0)
const peak=computed(()=>Math.max(1,...d.value.flatMap((r:any)=>[Number(r.down),Number(r.up)])))
const fmt=(n:number)=>n.toLocaleString('id-ID',{maximumFractionDigits:2})
const bytes=(n:number)=>n>=1e9?fmt(n/1e9)+' GB':fmt(n/1e6)+' MB'
const rate=(n:number)=>n==null?'—':n>=1e6?fmt(n/1e6)+' Mbps':fmt(n/1000)+' Kbps'
const money=(n:number)=>n==null?'—':'Rp'+fmt(Number(n))
const time=(t:number)=>t?new Date(t*1000).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):'—'
const info=computed(()=>data.value?.ont)
const session=computed(()=>data.value?.session)
const status=computed(()=>session.value?'Online':data.value.lease==='verified'?'DHCP terikat':a.value.method==='pppoe'?(data.value.sample?.online===false?'Offline':'Belum terkonfirmasi'):data.value.sample?'Queue terpantau':'Belum terpantau')
</script>
<template>
<div class="account">
<div class="tools"><small>{{data?'Sampel dibaca '+time(data.read_at)+' WIB':''}}</small><button :disabled="busy" @click="refresh">{{busy?'Membaca…':'Segarkan sesi'}}</button></div>
<p role="alert" v-if="failed">Detail akun tidak tersedia. Muat ulang atau periksa identitas layanan.</p>
<template v-if="data">
<p class="warning" role="status" v-if="data.errors.length">{{data.errors.join(' · ')}}</p>
<div class="strip">
<div><small>Kondisi</small><b :class="{ok:session}">{{status}}</b><small>{{session?.uptime||a.method.toUpperCase()}}</small></div>
<div><small>Paket</small><b>{{a.plan||'—'}}</b><small>{{money(a.price)}}</small></div>
<div><small>IP</small><b>{{session?.ip||a.ip||'—'}}</b><small>{{a.method.toUpperCase()}}</small></div>
<div><small>MAC</small><b>{{session?.mac||a.mac||'—'}}</b><small>{{session?.mac?'Sesi':'Terdaftar'}}</small></div>
<div><small>↓ Download</small><b class="blue">{{rate(data.sample?.rx_bps)}}</b></div>
<div><small>↑ Upload</small><b class="gold">{{rate(data.sample?.tx_bps)}}</b></div>
</div>
<div class="columns"><div>
<section><div class="title"><b>Grafik pemakaian harian</b><select aria-label="Bulan pemakaian" v-model="previous"><option :value="false">{{data.month}}</option><option :value="true">{{data.previous}}</option></select><span v-if="d.length">{{bytes(sum('down')+sum('up'))}}</span></div>
<template v-if="d.length">
<div class="legend"><b class="blue">↓ {{bytes(sum('down'))}}</b><b class="gold">↑ {{bytes(sum('up'))}}</b></div>
<div class="plot"><div class="axis"><span>{{bytes(peak)}}</span><span>{{bytes(peak/2)}}</span><span>0</span></div><div class="bars" :class="{dense:d.length>15}" aria-label="Pemakaian harian" role="list">
<div v-for="r in d" :key="r.day" role="listitem" tabindex="0" :class="{chosen:activeDay?.day===r.day}" @mouseenter="focusDay=r.day" @click="focusDay=r.day" @focus="focusDay=r.day" :title="r.day+' · '+r.source+' ↓ '+bytes(r.down)+' ↑ '+bytes(r.up)">
<i :style="{height:100*r.down/peak+'%'}"></i><i :style="{height:100*r.up/peak+'%'}"></i><span>{{r.day.slice(-2)}}</span>
</div></div></div>
<div class="tip" v-if="activeDay"><b>{{activeDay.day}}</b><span class="blue">↓ {{bytes(activeDay.down)}}</span><span class="gold">↑ {{bytes(activeDay.up)}}</span></div>
<details><summary>{{d.length}} hari tercatat · Rincian harian</summary>
<table><thead><tr><th>Hari</th><th>Unduh</th><th>Unggah</th><th>Sumber</th></tr></thead><tbody><tr v-for="r in d" :key="r.day"><td>{{r.day.slice(5)}}</td><td>{{bytes(r.down)}}</td><td>{{bytes(r.up)}}</td><td>{{r.source}}</td></tr></tbody></table></details>
<small><span v-if="a.method==='ipoe'">Histori berdasarkan IP terdaftar, kepemilikan lampau belum diverifikasi. </span>Hanya interval tercatat. Rincian memakai satu sumber per hari.</small>
</template><p v-else>Belum ada sampel untuk bulan ini.</p></section>
<section class="events">
<div class="title">Tiga kejadian terakhir <small>WIB</small></div>
<b>ONU terputus · 30 hari</b>
<div v-for="e in data.disconnects" :key="e.sampled_at" class="event"><time>{{time(Date.parse(e.sampled_at)/1000)}}</time><span>{{e.olt}} {{e.pon_id}}/{{e.onu_id}}</span><strong>{{e.reason||'Penyebab tidak tercatat'}}</strong></div>
<small v-if="!data.disconnects?.length">{{data.disconnects==null?'Riwayat OLT tidak tersedia.':'Tidak ada perubahan online ke offline yang tercatat.'}}</small>
<template v-if="data.history"><div class="history-label"><b>Sesi PPPoE berakhir</b><small>Arsip {{time(data.history.asof)}}</small></div>
<div class="event" v-for="end in data.history.ends" :key="end"><time>{{time(end)}}</time><span>{{a.username}}</span></div>
<small v-if="!data.history.ends.length">Tidak ada sesi berakhir dalam arsip.</small></template>
</section>
<section><div class="title">Profil layanan</div><dl>
<dt>ID pelanggan</dt><dd>{{a.code}}</dd><dt>Nama</dt><dd>{{a.name}}</dd><dt>Akun</dt><dd>{{a.username||'—'}}</dd><template v-if="a.native"><dt>Lokasi</dt><dd>{{a.location}}</dd></template><dt>{{a.native?'Jatuh tempo':'Berakhir'}}</dt><dd>{{a.expiry||'—'}}</dd>
</dl></section>
</div><div>
<section><div class="title">ONT / Modem <b class="blue">{{info?.temperature!=null?info.temperature+' °C':'— °C'}}</b></div>
<p v-if="a.conflict">Serial tidak unik atau berbeda. Perlu verifikasi ONT.</p>
<dl v-else>
<dt>RX / TX ONU</dt><dd class="optical">{{data.optical?.rx_onu_dbm!=null?fmt(Number(data.optical.rx_onu_dbm))+' dBm':'—'}} / {{data.optical?.tx_onu_dbm!=null?fmt(Number(data.optical.tx_onu_dbm))+' dBm':'—'}}</dd>
<template v-if="data.optical"><dt>Sampel OLT</dt><dd>{{time(Date.parse(data.optical.sampled_at)/1000)}} WIB</dd></template>
<template v-if="info?.temperature_at"><dt>Suhu ACS dibaca</dt><dd>{{time(Date.parse(info.temperature_at)/1000)}} WIB</dd></template>
<dt>Serial</dt><dd>{{a.serial||'—'}}</dd>
<template v-if="info"><dt>Vendor / Model</dt><dd>{{info.vendor}} {{info.model}}</dd>
<dt>Hardware / Firmware</dt><dd>{{info.hardware||'—'}} / {{info.firmware||'—'}}</dd>
<dt>SSID 1 / Klien</dt><dd>{{info.ssid||'—'}} · {{info.clients??'—'}}</dd>
<dt>Uptime ONT</dt><dd>{{info.uptime!=null?Math.floor(info.uptime/3600)+' jam':'—'}}</dd>
<dt>Kontak ACS</dt><dd>{{info.inform?time(Date.parse(info.inform)/1000):'—'}} WIB</dd></template>
<template v-else><dt>ACS</dt><dd>Belum tersedia</dd></template></dl></section>
<section><div class="title">{{a.method==='pppoe'?'Sesi PPPoE':'Detail queue'}}</div>
<dl v-if="session"><dt>NAS</dt><dd>{{session.nas}}</dd><dt>Durasi sesi</dt><dd>{{session.uptime}}</dd></dl>
<p v-else>{{a.method==='pppoe'?'Tidak ada sesi tunggal yang terkonfirmasi.':'Status queue tidak menentukan status online.'}}</p>
<small v-if="data.sample">Sampel {{time(Date.parse(data.sample.sampled_at)/1000)}} WIB · {{data.sample.quality}}</small></section>
<section class="history"><div class="title">Pembayaran terakhir <span>{{a.payments?.length||0}}</span></div>
<div v-for="(pay,i) in a.payments" :key="i" class="pay"><b>{{money(pay.amount)}} · {{pay.status}}</b><small>{{time(pay.date)}} · {{pay.method||'—'}}</small></div>
<p v-if="!a.payments?.length">Belum ada riwayat pembayaran.</p>
<small v-if="a.native">Transfer terverifikasi · Billing QA</small><small v-else>Billing lama · {{time(a.at)}} WIB</small></section>
</div></div></template></div>
</template>
<style scoped>
.account{margin:10px 14px;font-size:13px;font-variant-numeric:tabular-nums}
.tools,.title,.legend{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.tools,.strip{margin-bottom:10px}.strip,.columns{display:grid;grid-template-columns:1.1fr 1.4fr 1fr 1.3fr 1fr 1fr}
.strip{background:white;border:1px solid #dbe3e7;border-radius:8px}.strip>div{padding:10px;border-right:1px solid #e6ebee}
.columns{grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:12px}
.account section{margin-bottom:10px;background:white;border:1px solid #dbe3e7;padding:10px 13px}
.title{border-bottom:1px solid #e4e9ec;padding-bottom:7px;margin-bottom:7px;font-weight:650}
dl{display:grid;grid-template-columns:1fr 1.4fr;gap:7px;margin:0}dt{color:#526675}dd{text-align:right;font-weight:550;margin:0;min-width:0}
.blue{color:#10627b}.gold{color:#975316}.ok{color:#09734d}
.legend{justify-content:center;gap:20px}
.bars{display:flex;gap:3px;height:150px;margin:14px 0 27px;border-bottom:1px solid #bacbd5;background:repeating-linear-gradient(#dfebee 0 1px,transparent 1px 25%);justify-content:center}
.bars.dense{gap:1px}.bars.dense div{min-width:0}.bars div{position:relative;display:flex;align-items:end;justify-content:center;flex:1;gap:2px;max-width:80%}
.bars i{background:#10627b;width:43%;border-radius:3px 3px 0 0}.bars i+i{background:#cb854b}.bars span{position:absolute;bottom:-19px;font-size:10px}
.pay{padding:5px 0}.account p{padding:6px 0}.account .warning{background:#fff3dd;color:#7e4100;padding:8px 12px;margin-bottom:10px;border-radius:6px}
@media(max-width:860px){.columns{grid-template-columns:minmax(0,1fr)}.strip{grid-template-columns:1fr 1fr}.account{margin:7px}.bars.dense div:nth-child(even) span{display:none}.account table{font-size:11px}.account section table td,.account section table th{padding:4px}}

.plot{display:grid;grid-template-columns:66px minmax(0,1fr);gap:8px}
.axis{display:flex;flex-direction:column;justify-content:space-between;font-size:10px;text-align:right;color:#526675;margin:7px 0 20px}
.bars div{cursor:crosshair}.bars .chosen{background:#0a758011;outline:1px dashed #65969e}
.tip,.event,.history-label{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:space-between}
.tip{border-radius:5px;background:#eef5f8;padding:6px 9px;margin:6px 0;font-size:12px}
.history-label{margin-top:12px}.event{border-bottom:1px solid #e3eaf0;padding:7px 0;font-size:12px}.event strong{color:#963f22}
.events>small{margin:5px 0}.account .title select{width:auto}
@media(max-width:600px){.plot{grid-template-columns:46px minmax(0,1fr)}.bars.dense div:not(:nth-child(5n+1)) span{display:none}.bars.dense div{gap:0}}
</style>
