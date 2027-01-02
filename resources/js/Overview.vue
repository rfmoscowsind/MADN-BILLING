<script setup lang="ts">
import OnuDetail from './OnuDetail.vue'
const incident=ref<any>()
import Modal from './Modal.vue'
import {computed,ref,onMounted,onUnmounted} from 'vue'
import {RefreshCw,ArrowUpRight,Users,ReceiptText,CircleCheck,ShieldBan,Activity,Unplug,Wallet,Router,ChartNoAxesCombined,Radio} from 'lucide-vue-next'
const props=defineProps<{csrf:string,page:string,customers:number,subscriptions:number}>()
defineEmits<{go:[name:string]}>()
const billing=props.page==='Billing',noc=props.page==='NOC'
const totals=ref<any>(),panel=ref('')
const people=computed(()=>panel.value==='Isolir'?totals.value?.blocked??[]:(totals.value?.directory??[]).filter((r:any)=>{
 if(panel.value==='Lunas')return +r.bills>0&&+r.settled===+r.bills
 if(panel.value==='Belum lunas')return +r.bills>+r.settled
 if(panel.value==='Belum ditagih')return +r.bills===0
 return true
}))
const ratio=computed(()=>{
 const paid=Number(totals.value.paid_amount),total=paid+Number(totals.value.open_amount)
 return total?Math.round(1000*paid/total)/10:null
})
const data=ref<any>(),failed=ref(false),loading=ref(false),link=ref(''),hover=ref<number>(),now=ref(Date.now())
const month=ref(new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit'}).format(new Date()))
const rp=(n:any)=>'Rp'+Number(n).toLocaleString('id-ID')
const clock=(v:any,day=false)=>v?new Date(v).toLocaleString('id-ID',{timeZone:'Asia/Jakarta',hour:'2-digit',minute:'2-digit',second:'2-digit',...(day?{day:'2-digit',month:'short'}:{})}):'—'
const rate=(n:any)=>n==null?'—':Number(n).toLocaleString('id-ID',{maximumFractionDigits:2})+' Mbps'
const wan=computed(()=>data.value?.wan)
const series=computed(()=>(wan.value?.series||[]).map((point:any)=>{
 const values=link.value?[point.rates[link.value]]:Object.values(point.rates)
 const valid=values.filter(Boolean)
 return {at:point.at,rates:point.rates,rx:valid.length?valid.reduce((n:number,v:any)=>n+v.rx,0):null,tx:valid.length?valid.reduce((n:number,v:any)=>n+v.tx,0):null}
}))
const last=computed(()=>series.value.at(-1))
const fresh=computed(()=>!failed.value&&last.value&&now.value/1000-last.value.at<45)
const focus=computed(()=>series.value.find((p:any)=>p.at===hover.value)??last.value)
const max=computed(()=>Math.max(10,Math.ceil(Math.max(0,...series.value.flatMap((v:any)=>[v.rx,v.tx]))/10)*10))
const x=(p:any)=>600-(last.value.at-p.at)
function path(key:string){
 return series.value.map((p:any,i:number)=>{
  const before=series.value[i-1]
  if(p[key]==null)return ''
  return (before?.[key]!=null&&p.at-before.at<=40?'L':'M')+x(p)+' '+(150-145*p[key]/max.value)
 }).join(' ')
}
function inspect(e:PointerEvent){
 const box=(e.currentTarget as SVGElement).getBoundingClientRect()
 const pos=(e.clientX-box.left)/box.width*600
 hover.value=series.value.reduce((a:any,b:any)=>Math.abs(x(a)-pos)<Math.abs(x(b)-pos)?a:b).at
}
const counts=computed(()=>data.value?.counts||{})
const hasONU=computed(()=>Object.keys(counts.value).length>0)
const onuSummary=computed(()=>{
 const states=counts.value
 const online=Number(states.online??0),offline=Number(states.offline??0)
 const total=Object.values(states).map(Number).reduce((sum,n)=>sum+n,0)
 const weak=(data.value?.olts??[]).reduce((sum:number,olt:any)=>sum+Number(olt.weak??0),0)
 return {total,online,offline,weak,unknown:Math.max(0,total-online-offline)}
})
const resource=computed(()=>fresh.value?wan.value?.resource:null)
function duration(raw:string){
 const m=/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/.exec(raw)
 if(!m)return raw
 const days=Number(m[1]||0)*7+Number(m[2]||0)
 return (days?days+' hari ':'')+m.slice(3).map(n=>(n||'0').padStart(2,'0')).join(':')
}
const sessionCount=computed(()=>data.value?.sessions?.at?data.value.sessions.active:'—')
const tiles=computed(()=>{
 const d=data.value
 if(!d)return []
 if(billing)return [['Penerimaan',rp(d.summary.received)],['Pengeluaran',rp(d.summary.spent)],['Arus kas bersih',rp(d.summary.net)],['Tagihan jatuh tempo',rp(d.summary.issued)]]
 return noc?[['Sesi PPPoE',sessionCount.value],['Queue IPoE / statik',d.sessions.at?d.sessions.queues:'—'],['Perangkat ACS',d.sources.acs?.row_count??'—']]:
 [['Masuk hari ini',rp(d.money.received)],['Piutang semua periode',rp(d.money.outstanding)],['Masuk bulan ini',totals.value?rp(totals.value.received):'—'],['Sesi PPPoE',sessionCount.value]]
})
async function request(path:string,body={}){
 const res=await fetch(path,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(body),signal:AbortSignal.timeout(10000)})
 if(!res.ok)throw Error()
 return res.json()
}
let timer:number
async function update(){
 if(loading.value||billing&&!month.value)return
 loading.value=true
 if(!noc)request('/admin/operations/billing-counts',billing?{month:month.value}:{}).then(result=>{if(!billing||result.month===month.value)totals.value=result}).catch(()=>totals.value=null)
 try{
 if(billing){
 const [finance,report]=await Promise.all([request('/admin/operations/finance'),request('/billing/report',{month:month.value})])
 data.value={...finance,summary:report.summary,receipts:report.receipts}
 }else data.value=await request('/admin/operations/noc')
 failed.value=false
 }catch{failed.value=true;if(billing)data.value=null}
 finally{loading.value=false;now.value=Date.now()}
}
onMounted(()=>{update();timer=window.setInterval(()=>{if(!document.hidden)update()},billing?60000:15000)})
onUnmounted(()=>clearInterval(timer))
const plan=ref(''),day=ref('')
const receipts=computed<any[]>(()=>data.value?.receipts??[])
const plans=computed(()=>[...new Set(receipts.value.map(r=>String(r.plan)))])
const selected=computed(()=>receipts.value.filter(r=>!plan.value||r.plan===plan.value))
const days=computed(()=>{
 const [y,m]=month.value.split('-').map(Number)
 return Array.from({length:new Date(y,m,0).getDate()},(_,i)=>{
  const date=month.value+'-'+String(i+1).padStart(2,'0')
  return {date,total:selected.value.reduce((n,r)=>n+(r.day===date?Number(r.amount):0),0)}
 })
})
const peak=computed(()=>Math.max(1,...days.value.map(d=>d.total)))
const breakdown=computed(()=>{
 const rows=new Map<string,{name:string,total:number,count:number}>()
 for(const r of selected.value){
  if(day.value&&day.value!==r.day)continue
  const name=r.plan+' · '+(r.method==='cash'?'Tunai':r.method==='transfer'?'Transfer':'Belum tercatat')
  const row=rows.get(name)??{name,total:0,count:0}
  row.total+=Number(r.amount);row.count+=Number(r.bills);rows.set(name,row)
 }
 return [...rows.values()].sort((a,b)=>b.total-a.total)
})
const labels:Record<string,string>={acs:'GenieACS',routeros:'MikroTik',olt_global:'Global',olt_hsgq:'HSGQ'}
function health(k:string,s:any){
 if(s.last_error_code)return 'Gagal'
 if(!s.last_success_at||now.value-Date.parse(s.last_success_at)>(k==='routeros'?60000:k==='acs'?180000:900000))return 'Data lama'
 return 'Terkini'
}
</script>
<template>
<div class="board">
<div class="lineup head"><h1>{{noc?'Monitoring jaringan':billing?'Ringkasan billing':'Ringkasan'}}</h1><div class="row">
<input v-if="billing" aria-label="Bulan billing" type="month" :disabled="loading" v-model="month" @change="plan='';day='';data=null;totals=null;update()">
<small v-else>WIB · {{clock(now)}}</small>
<button class="reload" aria-label="Segarkan dashboard" :disabled="loading" @click="update"><RefreshCw :size="15"/></button>
<button v-if="billing" class="primary" @click="$emit('go','Tagihan')">Kelola tagihan</button>
</div></div>
<p v-if="!noc&&!totals&&!loading" role="status">Ringkasan tagihan belum tersedia.</p>
<section v-if="!noc&&totals" class="ledger">
<div class="lineup"><h2>Pelanggan &amp; tagihan</h2><small>Jatuh tempo · {{totals.month}}</small></div>
<div class="metrics">
<button @click="panel='Pelanggan'"><Users :size="17"/><small>Total pelanggan</small><b>{{totals.customers}}</b><small>{{totals.subscriptions}} langganan</small></button>
<button class="settled" @click="panel='Lunas'"><CircleCheck :size="17"/><small>Lunas · {{totals.paid}} pelanggan</small><b>{{rp(totals.paid_amount)}}</b><small>{{totals.paid_bills}} tagihan dibayar</small></button>
<button class="outstanding" @click="panel='Belum lunas'"><ReceiptText :size="17"/><small>Belum lunas · {{totals.unpaid}} pelanggan</small><b>{{rp(totals.open_amount)}}</b><small>{{totals.unpaid_bills}} tagihan terbuka</small></button>
<button class="blocked" @click="panel='Isolir'"><ShieldBan :size="17"/><small>Isolir lokal</small><b>{{totals.isolated??'—'}}</b><small>Langganan terisolir</small></button>
</div>
<div class="lineup foot">
<button class="link" @click="panel='Belum ditagih'">{{totals.unbilled}} pelanggan belum ditagih</button>
<div v-if="ratio!=null" class="row"><progress :value="ratio" max="100"></progress><b>{{ratio}}% tertagih</b></div>
<small>{{totals.mapped}} akun arsip GIS terpisah</small></div>
<Modal v-if="panel" :title="panel+' · '+people.length" :busy="false" @close="panel=''">
<small>{{panel==='Isolir'?'Status lokal saat ini':'Jatuh tempo '+totals.month}}</small>
<div v-for="r in people" :key="r.id" class="item"><b>{{r.name}}</b>
<template v-if="panel==='Isolir'"><span>{{r.location}}</span><span>{{r.plan}}</span></template>
<template v-else><span>{{r.settled}} / {{r.bills}} lunas</span><b>{{panel==='Lunas'?rp(r.paid_amount):rp(r.open_amount)+' tersisa'}}</b></template></div>
<p v-if="!people.length">Tidak ada data untuk kategori ini.</p>
<button class="primary" @click="$emit('go',panel==='Pelanggan'||panel==='Belum ditagih'||panel==='Isolir'?'Pelanggan':'Tagihan')">Buka daftar →</button>
</Modal>
</section>
<p v-else-if="!noc&&!loading" role="alert">Ringkasan pelanggan tidak tersedia.</p>
<p v-if="failed" role="alert">Pembaruan gagal. {{data?'Menampilkan pembacaan sebelumnya.':'Coba muat ulang.'}}</p>
<p v-else-if="!data" role="status">Memuat data…</p>
<template v-if="data">
<section class="metrics totals-row" :class="{three:noc}"><div v-for="[label,n] in tiles" :key="label"><small>{{label}}</small><b>{{n}}</b></div></section>
<div v-if="!billing" class="network">
<section v-for="group in [{name:'Pelanggan',page:'Pelanggan',stats:data.connections},{name:'ONU',page:'OLT',stats:hasONU?onuSummary:null}]" :key="group.name">
<div class="lineup"><button class="link" @click="$emit('go',group.page)">{{group.name}} <ArrowUpRight :size="13"/></button>
<small v-if="group.page==='OLT'">{{data.olts.length}} OLT · ≤15 menit · {{hasONU?onuSummary.weak:'—'}} RX lemah</small>
<small v-else>{{data.connections?.at?'Sesi PPPoE · '+clock(data.connections.at):'Sesi belum tersedia'}}</small></div>
<div class="states"><div><small>Total</small><b>{{group.stats?.total??'—'}}</b></div><div><small>Online</small><b class="good">{{group.stats?.online??'—'}}</b></div><div><small>Offline</small><b class="red">{{group.stats?.offline??'—'}}</b></div><div><small>Belum diketahui</small><b>{{group.stats?.unknown??'—'}}</b></div></div>
</section></div>
<section v-if="noc" class="lineup router"><b>MikroTik</b><span>CPU {{resource?resource.cpu+'%':'—'}}</span><span>RAM {{resource?resource.ram+'%':'—'}}</span><span>Uptime {{resource?duration(resource.uptime):'—'}}</span><span>WAN down {{fresh?Object.values(wan.links).filter(v=>v===false).length:'—'}}</span><span>Collector bermasalah {{Object.entries(data.sources).filter(([k,s])=>health(k,s)!=='Terkini').length}}</span></section>
<template v-if="billing">
<div class="split">
<section><div class="lineup"><h2><ChartNoAxesCombined :size="16"/>Penerimaan harian · WIB</h2>
<select aria-label="Filter paket penerimaan" v-model="plan" @change="day=''"><option value="">Semua paket</option><option v-for="name in plans" :key="name">{{name}}</option></select></div>
<div v-if="selected.length" class="income">
<button type="button" v-for="(d,i) in days" :key="d.date" :title="d.date+' · '+rp(d.total)" :aria-label="d.date+' · '+rp(d.total)" :aria-pressed="day===d.date" @click="day=day===d.date?'':d.date">
<i v-if="d.total>0" :style="{height:(d.total/peak*100)+'%'}"></i><small>{{i%5===0?i+1:''}}</small></button></div>
<p v-else>Belum ada penerimaan pada periode ini.</p></section>
<section><div class="lineup"><h2>{{day||month}} · {{rp(breakdown.reduce((n,r)=>n+r.total,0))}}</h2><button v-if="day" @click="day=''">Sebulan</button></div>
<div class="receipt-list"><div class="item" v-for="r in breakdown" :key="r.name"><b>{{r.name}}</b><small>{{r.count}} tagihan</small><b>{{rp(r.total)}}</b></div></div>
<p v-if="!breakdown.length">Tidak ada pembayaran terverifikasi.</p></section>
</div>
<section class="lineup"><b>{{data.summary.total}} tagihan bulan pilihan</b><span>Belum lunas {{rp(data.summary.outstanding)}}</span></section>
<section><div class="lineup"><h2>Piutang seluruh periode</h2><b>{{rp(data.balance.unpaid)}}</b></div>
<div class="metrics aging"><div v-for="[label,k] in [['H−7 s.d. H−1','soon'],['Hari ini','today'],['Tenggang H+1','grace'],['Terlambat ≥ 2 hari','overdue']]" :key="k"><small>{{label}}</small><b>{{data.balance[k]}}</b></div></div></section>
<div class="split">
<section><div class="lineup"><h2>Jatuh tempo terdekat</h2><small>{{data.balance.open_count}} belum lunas</small></div>
<div v-for="i in data.pending" :key="i.id" class="item"><div><b>{{i.name}}</b><small>#{{i.id}} · {{i.location}}</small></div><span>{{i.due_date}}</span><b>{{rp(i.amount)}}</b></div>
<p v-if="!data.pending.length">Tidak ada tagihan terbuka.</p></section>
<section><h2><Wallet :size="16"/>Pembayaran terakhir</h2>
<div v-for="i in data.paid" :key="i.invoice_id" class="item"><b>{{i.name}}</b><small>{{clock(i.paid_at,true)}}</small><b>{{rp(i.amount)}}</b></div>
<p v-if="!data.paid.length">Belum ada pembayaran terverifikasi.</p></section>
</div></template>
<template v-else>
<div class="split">
<section>
<div class="lineup"><h2><Activity :size="17"/>Trafik WAN <span class="live-pill" :class="fresh?'ok':'warn'">{{fresh?'Live':'Lama'}}</span></h2><select aria-label="Jalur WAN" v-model="link" @change="hover=undefined"><option value="">Semua jalur</option><option v-for="(_,name) in wan.links" :key="name" :value="name">{{name}}</option></select></div>
<div class="row rates" v-if="focus"><b>↓ {{rate(focus.rx)}}</b><b>↑ {{rate(focus.tx)}}</b><small>{{clock(focus.at*1000)}}</small></div>
<p v-if="!fresh" role="status">Sampel WAN belum diperbarui.</p>
<p v-else-if="link&&wan.links[link]===false">Interface tidak aktif.</p>
<p v-else-if="!last?.rx&&last?.rx!==0">Menunggu dua sampel berurutan.</p>
<div class="chart" v-if="last"><div class="scale"><span>{{max}}</span><span>{{max/2}}</span><span>0</span></div>
<svg viewBox="0 0 600 150" preserveAspectRatio="none" aria-label="Grafik RX dan TX WAN dalam Mbps" role="img" @pointermove="inspect" @pointerleave="hover=undefined">
<path v-for="k in ['rx','tx']" :key="k" :d="path(k)" :stroke="k==='rx'?'#007764':'#4469b6'" fill="none" stroke-width="2" vector-effect="non-scaling-stroke"/>
<line v-if="hover&&focus" :x1="x(focus)" :x2="x(focus)" y1="0" y2="150" stroke="#5b7787" stroke-dasharray="3 3"/>
</svg></div>
<div class="lineup"><small>10 menit terakhir · Mbps</small><small>RX masuk / TX keluar</small></div>
</section>
<section class="disconnect"><OnuDetail v-if="incident" :record="incident" :csrf="csrf" @close="incident=null"/><div class="lineup"><h2><Unplug :size="16"/>5 diskoneksi terakhir</h2><small>24 jam</small></div>
<div class="item" v-for="e in data.events" :key="e.serial+e.sampled_at"><div><button class="inspect" v-if="e.serial&&e.olt&&e.pon_id!=null&&e.onu_id!=null" @click="incident={olt:e.olt,pon:Number(e.pon_id),onu:Number(e.onu_id),serial:e.serial}">{{e.customer||e.serial}}</button><b v-else>{{e.customer||e.serial||'ONU'}}</b><small>{{e.olt}} {{e.pon_id}}/{{e.onu_id}} {{e.customer?'· '+e.serial:''}}</small></div><span class="reason">{{e.reason||'Tidak tercatat'}}</span><small>{{clock(e.sampled_at,true)}}<br>{{e.recovered?'Pulih · '+clock(e.recovered,true):'Belum terpantau pulih'}}</small></div>
<p v-if="!data.events.length">Tidak ada transisi putus yang tercatat.</p>
</section></div>
<div v-if="noc" class="split">
<section><div class="lineup"><h2><Radio :size="16"/>OLT · 15 menit</h2><button class="link" @click="$emit('go','OLT')">Detail OLT</button></div>
<div v-for="o in data.olts" :key="o.name" class="item"><div><b>{{o.name}}</b><small>{{clock(o.at)}}</small></div><span>{{o.total}} total · {{o.online}} online · {{o.offline}} offline</span><span>{{o.weak}} RX &lt; −27 dBm</span></div>
<p v-if="!data.olts.length">Sampel OLT belum tersedia.</p>
<h2>Interface WAN</h2><div class="item" v-for="(running,key) in wan.links" :key="key"><b>{{key}}</b><span>{{fresh&&running?rate(last.rates[key]?.rx):'—'}}</span><small>{{!fresh||running==null?'Belum diketahui':running?'Aktif':'Tidak aktif'}}</small></div></section>
<section><h2><Router :size="16"/>Status collector</h2><div class="item" v-for="(s,k) in data.sources" :key="k"><div><b>{{labels[k]||k}}</b><small>{{s.row_count}} data</small></div><span>{{clock(s.last_success_at,true)}}</span><b :class="health(String(k),s)==='Terkini'?'good':'warn'">{{health(String(k),s)}}</b></div></section>
</div>
<div v-if="!noc" class="mini-grid">
<section class="mini-card"><div class="lineup"><h3><Radio :size="14"/>OLT</h3><button class="link" @click="$emit('go','OLT')">Detail</button></div>
<div class="mini-row" v-for="o in data.olts" :key="o.name"><b>{{o.name}}</b><span>{{o.total}} total · {{o.online}} online · {{o.offline}} offline</span><small :class="{warn:o.weak>0}">{{o.weak}} RX lemah</small></div>
<small v-if="!data.olts?.length">Belum ada sampel OLT.</small></section>
<section class="mini-card"><div class="lineup"><h3><Activity :size="14"/>Jalur WAN</h3><button class="link" @click="$emit('go','Trafik')">Trafik</button></div>
<div class="mini-row" v-for="(running,key) in wan.links" :key="key"><b>{{key}}</b><span>{{fresh&&running?rate(last?.rates?.[key]?.rx):'—'}}</span><small :class="fresh&&running?'good':'warn'">{{!fresh||running==null?'—':running?'Aktif':'Down'}}</small></div></section>
<section class="mini-card"><div class="lineup"><h3><Router :size="14"/>Collector</h3><button class="link" @click="$emit('go','NOC')">NOC</button></div>
<div class="mini-row" v-for="(s,k) in data.sources" :key="k"><b>{{labels[k]||k}}</b><span>{{s.row_count}} data</span><small :class="health(String(k),s)==='Terkini'?'good':'warn'">{{health(String(k),s)}}</small></div></section>
</div>
<section class="lineup tasks" v-if="!noc&&totals">
<button @click="$emit('go','Tagihan')"><b>{{totals.due.n}}</b> jatuh tempo hari ini · {{rp(totals.due.amount)}} <ArrowUpRight :size="14"/></button>
<button @click="$emit('go','Billing')"><b>{{data.money.eligible}}</b> terlambat ≥ 2 hari <ArrowUpRight :size="14"/></button>
<button @click="$emit('go','Tiket')"><b>{{totals.tickets}}</b> tiket terbuka <ArrowUpRight :size="14"/></button>
<button @click="$emit('go','NOC')">Buka NOC <ArrowUpRight :size="14"/></button></section>
<div class="row" v-if="noc"><button v-for="name in ['Trafik','Perangkat','GIS']" :key="name" @click="$emit('go',name)">{{name}} →</button></div>
</template>
</template></div>
</template>
<style scoped>
.board{display:grid;gap:8px;min-width:0;grid-template-columns:minmax(0,1fr)}
.board .head h1{margin:0}.lineup,.rates{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.board .reload{display:grid;place-items:center;padding:8px}.board .lineup button svg{vertical-align:middle}
.metrics,.split{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
.metrics>div{border-left:2px solid #80bec3;padding-left:12px}.metrics b{font-size:clamp(16px,1.5vw,23px);letter-spacing:-.45px;overflow-wrap:anywhere}
.aging{margin-top:12px}.aging>div:last-child{border-color:#db8246}.split{grid-template-columns:minmax(0,1.18fr) minmax(0,1fr)}
.board .item{display:grid;grid-template-columns:minmax(0,1.25fr) 1fr auto;align-items:center;gap:8px;border-top:1px solid #e7edf0;padding:6px 0;overflow-wrap:anywhere}
.item>:last-child{text-align:right}.board h2{margin:0 0 6px;font-size:15px}.board p{color:#657480;padding:8px 0}
.disconnect .item span{color:#91430e}.rates{justify-content:start;margin:6px 0;color:#007764;font-size:14px}.rates b+b{color:#4469b6}.rates small{margin-left:auto}
.chart{display:flex;gap:8px;margin:6px 0;height:142px}.scale{display:flex;flex-direction:column;justify-content:space-between;color:#627780;font-size:11px;text-align:right}
.chart svg{flex:1;min-width:0;background:repeating-linear-gradient(#e3ebef 0 1px,transparent 1px 25%);border-bottom:1px solid #c5d5df}
@media(max-width:1150px){.split{grid-template-columns:minmax(0,1fr)}}
@media(max-width:760px){.metrics{grid-template-columns:1fr 1fr}.board .item{grid-template-columns:minmax(0,1fr) auto;gap:4px}.item>:last-child{grid-column:2}.item>:first-child{grid-row:span 2}.chart{height:150px}.board .lineup input{max-width:155px}}
.ledger .foot{border-top:1px solid #e2e9ed;padding-top:9px;margin-top:13px;color:#526675;font-size:12px}.ledger .settled{border-color:#128360}.settled b{color:#087552}.ledger .outstanding{border-color:#d49632}.ledger .blocked{border-color:#bb4553}.ledger .lineup h2{margin:0}.ledger .metrics{margin-top:12px}.board .ledger .metrics button{min-width:0;text-align:left;border:0;border-left:3px solid #488499;border-radius:0;padding:4px 12px}.board .ledger .metrics button:hover,.tasks button:hover{background:#f1f7fa}.board .ledger button.settled{border-color:#15815d}.board .ledger button.outstanding{border-color:#dc9530}.board .ledger button.blocked{border-color:#c3505d}.board .ledger progress{width:100px;accent-color:#087552}.board .tasks button{border:0}.tasks b{font-size:16px}.income{display:flex;height:136px;gap:2px;margin:10px 0 25px;background:repeating-linear-gradient(#dae6e9 0 1px,transparent 1px 25%)}
.shell main .income button{flex:1;min-width:0;position:relative;padding:0;border:0;background:transparent;display:flex;align-items:end}
.income i{width:100%;background:#057d76;min-height:2px;border-radius:3px 3px 0 0}
.income button:is(:hover,[aria-pressed=true]) i{background:#ba5900;min-height:5px}
.income small{position:absolute;top:100%;left:0}.receipt-list{max-height:210px;overflow:auto}.board select{max-width:100%}

.board .head h1{font-size:21px}
.board h2{display:flex;align-items:center;gap:8px}
.board h2 svg{color:var(--t)}
.board .ledger .metrics{gap:8px;margin-top:8px}
.board>.ledger{padding:11px 13px}
.board .ledger .metrics button{padding:7px 10px}
.board .split>section{padding:11px 13px}
.board .chart{height:130px}
.board .disconnect .item{gap:6px;padding:4px 0}
.board .mini-card{padding:8px 10px}
.mini-row{grid-template-columns:minmax(64px,.55fr) minmax(0,2fr) auto;gap:6px;padding:4px 0}


.board .ledger .metrics button{border:1px solid #d7e6eb;background:#f1f7fb;color:#0e526b;border-radius:8px;padding:5px 9px;text-align:left;font-weight:500}
.board .ledger .metrics .settled{background:#edf9f4;color:#086548;border-color:#d2ece0}
.board .ledger .metrics .blocked{background:#fff3f4;color:#a03344;border-color:#f2dade}
.board .ledger .metrics .outstanding{background:#fff8ea;color:#8c4c08;border-color:#f1e4c9}
.board .ledger .metrics button:hover{border-color:currentColor}
.ledger .metrics button svg{float:right;margin-top:1px}
.board .ledger .metrics b{font-size:clamp(16px,1.4vw,21px);display:block;margin:2px 0;font-weight:700}
.board .ledger .metrics button small:first-of-type{color:inherit;font-weight:600}
.ledger .foot{text-align:left;border:0;padding-top:0;margin:6px 0 0}
.ledger .foot .link{padding:2px 0}.ledger .foot progress{height:6px}
.ledger .online-sessions{margin-left:auto;margin-right:8px}
.board .totals-row{padding-block:8px;gap:0}.totals-row>div{border-left:1px solid var(--l);padding-inline:12px}.totals-row>div:first-child{border-left:none;padding-left:0}
.totals-row b{display:block;font-size:15px;margin-top:1px}
.disconnect .item{grid-template-columns:minmax(0,1.35fr) minmax(0,1fr) auto}
.disconnect .item .reason{justify-self:start;border-radius:5px;background:#fdf1eb;color:#994021;font-size:11.5px;padding:2px 6px}
.board .tasks{padding:6px 10px}.board .tasks button{display:flex;align-items:center;gap:6px;font-size:12.5px}
.tasks button b,.tasks button svg{color:#096980}
.live-pill{font-size:11px;font-weight:600;padding:2px 7px;border-radius:999px;vertical-align:middle}
.live-pill.ok{background:#dff5ef;color:#057560}
.live-pill.warn{background:#fff2ec;color:#9b301e}
.mini-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.mini-card{padding:10px 12px}
.mini-card h3{display:flex;align-items:center;gap:6px;margin:0;font-size:13px}
.mini-card h3 svg{color:var(--t)}
.mini-card .link{font-size:11.5px;padding:0}
.mini-row{display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:8px;align-items:center;border-top:1px solid #e7edf0;padding:3px 0;font-size:12px}
.mini-row:first-of-type{margin-top:6px}
.mini-row span{color:#526675}
.mini-row .good{color:#087552;font-weight:600}
.mini-row .warn{color:#a8411f;font-weight:600}
@media(max-width:1050px){.mini-grid{grid-template-columns:minmax(0,1fr)}}
@media(max-width:760px){
.board .ledger .metrics{gap:6px}.board .ledger .metrics button{padding:9px}.ledger .metrics button svg{display:none}
.board .ledger .metrics b{font-size:17px}.board .ledger .metrics small{font-size:11.5px}
.board .totals-row{row-gap:10px}.totals-row>div:nth-child(3){border:0;padding-left:0}
.totals-row>div{padding-inline:9px}.totals-row b{font-size:16px}
.disconnect .item{grid-template-columns:minmax(0,1fr) auto}
.disconnect .item .reason{justify-self:end}
.board .tasks button{padding:6px 3px}.board .lineup.head{align-items:center}
.ledger .online-sessions{margin:0}
.board .head .row{gap:5px}.board .head input{width:128px}
}

.network,.states{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.network>section,.board .router,.board .totals-row{padding:6px 11px}
.network .link{padding:2px 0;font-weight:700}
.states{grid-template-columns:1fr 1fr 1fr 1.35fr;border-top:1px solid var(--l);margin-top:3px;padding-top:4px}
.states>div{display:flex;align-items:center;justify-content:space-between;padding-right:8px;gap:3px;flex-wrap:wrap}
.states>div+div{border-left:1px solid var(--l);padding-left:8px}
.states b{font-size:17px}
.board .three{grid-template-columns:repeat(3,minmax(0,1fr))}
.board .ledger .metrics b{font-size:18px;margin:0}
.board .tasks{padding:2px 8px}
@media(max-width:1350px){.states>div{display:block}}
@media(max-width:1050px){.network{grid-template-columns:1fr}}
@media(max-width:500px){.states{grid-template-columns:1fr 1fr}.states>div:nth-child(3){border:0;padding-left:0}.board .three>div{padding:0 4px}}
</style>
