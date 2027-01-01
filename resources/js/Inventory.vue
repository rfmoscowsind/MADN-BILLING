<script setup lang="ts">
import {ref,computed,onMounted} from 'vue'
import OnuDetail from './OnuDetail.vue'
import ConnectionDetail from './ConnectionDetail.vue'
import Modal from './Modal.vue'
const props=defineProps<{network:any,csrf:string}>()
const source=ref('acs'),segment=ref(''),search=ref(''),busy=ref(false),message=ref('')
const onus=ref<any[]>([]),traffic=ref<any[]>([]),picked=ref<any>()
const acs=computed(()=>source.value==='acs')
const snapshot=computed(()=>props.network[source.value])
const stamp=(s:string)=>s?new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):'—'
const mbps=(v:any)=>v==null?'—':(Number(v)/1e6).toFixed(2)+' Mbps'
const tabs=computed(()=>acs.value?[['','Semua'],['mapped','Terhubung OLT'],['other','Tanpa kecocokan']]:[['','Semua'],['PPPoE','PPPoE'],['Queue','Queue']])
const entries=computed(()=>(snapshot.value?.rows??[]).map((r:string[])=>{
 const serial=(r[1]||'').trim().toUpperCase()
 const matches=acs.value&&serial?onus.value.filter(o=>o.serial?.trim().toUpperCase()===serial):[]
 const onu=matches.length===1?matches[0]:null
 const [type,...parts]=r[0].split(' · '),name=parts.join(' · ')||r[0]
 const target=(r[1]||'').replace(/\/32$/,'')
 const key=type==='PPPoE'?'router:pppoe:'+name:/^<pppoe-.+>$/.test(name)?'router:pppoe:'+name.slice(7,-1):'router:ip:'+target
 const sample=acs.value?null:traffic.value.find(t=>t.source_key===key)
 return {r,name,onu,sample,kind:acs.value?(onu?'mapped':'other'):type}
}))
const visible=computed(()=>entries.value.filter((e:any)=>(!segment.value||e.kind===segment.value)&&[...e.r,e.onu?.olt,e.sample?.customer].join(' ').toLowerCase().includes(search.value.trim().toLowerCase())))
function select(key:string){source.value=key;segment.value='';search.value='';message.value=''}
async function get(url:string,body={}){
 const response=await fetch(url,{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':props.csrf,'Content-Type':'application/json'},body:JSON.stringify(body),signal:AbortSignal.timeout(15000)})
 if(!response.ok)throw Error()
 return response.json()
}
async function update(sync=false){
 if(busy.value)return
 busy.value=true;message.value=''
 try{
 if(sync){
 const key=source.value
 const result=await get('/settings/'+key,{refresh:1})
 if(!result.rows)throw Error()
 props.network[key]={...props.network[key],...result}
 }
 const [o,t]=await Promise.allSettled([get('/admin/operations/olt'),get('/admin/operations/traffic')])
 onus.value=o.status==='fulfilled'?o.value.rows:[]
 traffic.value=t.status==='fulfilled'?t.value.rows:[]
 if(o.status==='rejected'||t.status==='rejected')message.value='Sebagian telemetri tidak tersedia.'
 }catch{message.value='Pembaruan gagal. Periksa koneksi.'}
 finally{busy.value=false}
}
onMounted(()=>update())
</script>
<template>
<section class="wide stacked inventory">
<div class="row between">
<div class="switcher"><button v-for="[key,label] in [['acs','GenieACS'],['router','MikroTik']]" :key="key" :aria-pressed="source===key" @click="select(key)">{{label}} · {{network[key]?.rows?.length??0}}</button></div>
<div class="row"><input type="search" v-model="search" aria-label="Cari perangkat" :placeholder="acs?'Serial, model, OLT…':'Akun, IP, queue…'"><button :disabled="busy" @click="update(true)">{{busy?'Memuat…':'Perbarui'}}</button></div></div>
<div class="row between tools"><div class="switcher"><button v-for="[key,label] in tabs" :key="key" :aria-pressed="segment===key" @click="segment=key">{{label}}</button></div>
<small>{{visible.length}} hasil · {{snapshot?.failed?'Gagal, data terakhir':'Sinkronisasi'}} {{stamp(snapshot?.time)}} WIB</small></div>
<p role="alert" v-if="message">{{message}}</p>
<div class="scroll"><table>
<thead><tr><th v-for="h in acs?['Serial ONT','Model','OLT · PON/ONU','RX ONU','Kontak ACS · WIB']:['Akun / Queue','Jenis','IP / Target','Uptime / Rate (bps)','↓ Unduh','↑ Unggah']" :key="h">{{h}}</th></tr></thead>
<tbody><tr class="inspectable" v-for="(e,i) in visible" :key="i" @click="picked=e">
<template v-if="acs"><td><button class="inspect">{{e.r[1]}}</button></td><td>{{e.r[0]}}</td>
<td data-label="OLT">{{e.onu?e.onu.olt+' · '+e.onu.pon+'/'+e.onu.onu:'—'}}</td>
<td data-label="RX ONU">{{e.onu?.rx!=null?Number(e.onu.rx).toFixed(2)+' dBm':'—'}}</td>
<td data-label="Kontak ACS">{{stamp(e.r[2])}}</td></template>
<template v-else><td><button class="inspect">{{e.name}}</button><small>{{e.sample?.customer}}</small></td><td>{{e.kind}}</td>
<td data-label="IP / Target">{{e.r[1]}}</td><td data-label="Uptime / Rate">{{e.r[2]}}</td>
<td class="down" data-label="Unduh">{{mbps(e.sample?.down_bps)}}</td><td class="up" data-label="Unggah">{{mbps(e.sample?.up_bps)}}</td></template>
</tr></tbody></table></div>
<p v-if="!visible.length&&!busy">Tidak ada perangkat yang cocok.</p>
<OnuDetail v-if="picked?.onu" :record="picked.onu" :acs="network.acs.rows" :csrf="csrf" @close="picked=null"/>
<ConnectionDetail v-else-if="picked?.sample?.subscription_id||picked?.sample?.legacy_id" :record="picked.sample" :csrf="csrf" @close="picked=null"/>
<Modal v-else-if="picked" :title="acs?'Detail ACS':picked.kind" :busy="false" @close="picked=null">
<dl><template v-for="(label,i) in acs?['Model','Serial','Kontak ACS']:['Identitas','IP / Target','Uptime / Rate']" :key="label"><dt>{{label}}</dt><dd>{{acs&&i===2?stamp(picked.r[i]):picked.r[i]}}</dd></template>
<template v-if="picked.sample"><dt>Unduh / Unggah</dt><dd>{{mbps(picked.sample.down_bps)}} / {{mbps(picked.sample.up_bps)}}</dd><dt>Sampel WIB</dt><dd>{{stamp(picked.sample.sampled_at)}}</dd></template></dl>
<small>{{acs?'Tidak ada pasangan ONU yang unik.':'Belum terhubung ke pelanggan terverifikasi.'}}</small>
</Modal>
</section>
</template>
<style scoped>
.tools{margin:14px 0}.inventory .switcher{flex-wrap:wrap}.inventory .scroll{max-height:calc(100dvh - 215px)}
.inventory th{position:sticky;top:0}.inventory td,.inventory dd{overflow-wrap:anywhere}
.inventory .down{color:#00775f}.inventory .up{color:#9e580d}
.inventory dl{display:grid;grid-template-columns:1fr 1.6fr;gap:12px;margin:0 0 12px;padding-bottom:12px;border-bottom:1px solid var(--l)}.inventory dt{color:var(--muted)}.inventory dd{text-align:right}.inventory .tools{padding-top:12px;border-top:1px solid var(--l)}.inventory .tools .switcher{background:white;border:0;padding:0}.inventory .tools .switcher button[aria-pressed=true]{background:var(--aqua);box-shadow:none}.inventory dd{margin:0;font-weight:600}
@media(max-width:700px){.inventory .row{width:100%}.inventory input{flex:1}.inventory .switcher button{font-size:12px}}
</style>
