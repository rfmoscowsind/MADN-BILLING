<script setup lang="ts">
import Trial from './Trial.vue'
import Isolation from './Isolation.vue'
import { computed, ref, provide } from 'vue'
type Row = {inform?:boolean,id:number,location:string,owner:string,plan:string,due_date:string|null,model:string|null,serial:string|null,online:boolean|null,observed_at:string|null,speed?:number|null,upload_speed?:number|null,access_medium?:string|null,price?:number|null}
const {portal:p, csrf, error, phone} = JSON.parse(document.getElementById('app')!.dataset.state!)
provide("acsInventory",p?.admin?p.network.acs?.rows??[]:[])
const rows:Row[] = p?.rows ?? []
const services = [...new Map(rows.map(r=>[r.id,r])).values()]
const devices = rows.filter(r=>r.model)
const search = ref('')
const visible = computed(()=>rows.filter(r=>[r.location,r.owner,r.model,r.serial,r.plan].join(' ').toLowerCase().includes(search.value.trim().toLowerCase())))
import Inventory from './Inventory.vue'
import Overview from './Overview.vue'
import Bills from './Bills.vue'
import Operations from './Operations.vue'
import Customers from './Customers.vue'
import Workspace from './Workspace.vue'
import {Eye,EyeOff,FileSpreadsheet,Layers,Coins,ShieldCheck,Gauge,Wallet,LayoutDashboard,Users,Package,ReceiptText,Network,Activity,MapPinned,MessagesSquare,Bell,Router,Settings,LogOut,Menu,PanelLeft,ChevronRight} from 'lucide-vue-next'
const groups=[
 {label:'Utama',items:[['Ringkasan',LayoutDashboard],['Pelanggan',Users],['Paket',Package],...(p?.admin?[]:[['Tagihan',ReceiptText],...(p?.demo?[[ 'Layanan saya',ShieldCheck]]:[])])]},
 {label:'Keuangan',items:p?.admin?[['Billing',Wallet],['Tagihan',ReceiptText],['Pengeluaran',Coins],['Laporan',FileSpreadsheet],['Add-on',Layers],['Trial',ShieldCheck],...(p?.demo?[['Isolir',ShieldCheck]]:[])]:[]},
 {label:'Jaringan',items:[['NOC',Gauge],['OLT',Network],['Trafik',Activity],['Perangkat',Router],['GIS',MapPinned]]},
 {label:'Layanan',items:[['Tiket',MessagesSquare],['Notifikasi',Bell],['Pengaturan',Settings]]}
].map(g=>({...g,items:g.items.filter(([name])=>p?.admin||['Ringkasan','Tagihan','Tiket','Notifikasi','Layanan saya'].includes(String(name)))}))
const page=ref('Ringkasan'),drawer=ref(false),compact=ref(false)
const query=ref('')
const menus=computed(()=>groups.map(g=>({...g,items:g.items.filter(([n])=>String(n).toLowerCase().includes(query.value.trim().toLowerCase()))})))
function firstMatch(){
 const item=menus.value.flatMap(g=>g.items)[0]
 if(item)go(String(item[0]))
}
const paths=new Map(groups.flatMap(g=>g.items.map(([name])=>[String(name).toLowerCase().replaceAll(' ','-'),String(name)] as const)))
if(p?.admin&&p.demo)paths.set('alat-qa','Simulasi')
function restore(){
 page.value=paths.get(location.hash.slice(1))||'Ringkasan'
 drawer.value=false;query.value='';search.value='';window.scrollTo(0,0)
 document.title='MADN Network · '+page.value
}
function go(name:string){
 const key=[...paths].find(([,label])=>label===name)?.[0]
 if(key)location.hash=key
 restore()
}
if(p){restore();window.addEventListener('hashchange',restore)}
function toggleNav(){if(window.innerWidth<=850)drawer.value=!drawer.value;else {query.value="";compact.value=!compact.value}}

const sources = [{key:'acs',name:'GenieACS',port:7557},{key:'router',name:'MikroTik',port:8728}]
const stamp = (v:string)=> v ? new Date(v).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})+' WIB' : 'Belum sinkron'
const show = ref(false)
const date = (value:string) => new Date(value).toLocaleDateString('id-ID',{day:'numeric',month:'short',year:'numeric'})
const medium = (value:string|null|undefined) => ({gpon:'GPON/ONT',ethernet:'Media converter/Active Ethernet',wireless:'Wireless/AP',other:'Lainnya'} as Record<string,string>)[value||''] || 'Belum diketahui'
</script>
<template>
<div v-if="!p" class="login">
 <div class="scene"><div class="brand"><svg viewBox="0 0 40 40"><rect width="40" height="40" rx="11" fill="#08a88a"/><path d="M8 28V12l12 14 12-14v16M15 12l5 6 5-6" fill="none" stroke="white" stroke-width="3.2" stroke-linejoin="round"/></svg>MADN Network</div><h1>Jaringan lokal.<br><em>Koneksi luas.</em></h1>
 <svg class="art" viewBox="0 0 600 340" preserveAspectRatio="none"><path v-for="i in 42" :key="i" :d="'M-10 '+(170+i*5)+' Q120 '+(20+i*10)+' 300 '+(185+i*3)+' T620 '+(44+i*7)" fill="none" stroke="#4ce8c1" :opacity=".8-i*.014"/></svg></div>
 <div class="center"><form action="/login" method="post">
 <div class="brand"><svg viewBox="0 0 40 40"><rect width="40" height="40" rx="11" fill="#08a88a"/><path d="M8 28V12l12 14 12-14v16M15 12l5 6 5-6" fill="none" stroke="white" stroke-width="3.2" stroke-linejoin="round"/></svg>MADN Network</div>
 <input type="hidden" name="_token" :value="csrf">
 <h1>Masuk</h1><p class="muted">Gunakan nomor HP yang terdaftar di MADN Network.</p>
 <label for="phone">Nomor HP</label><input id="phone" name="phone" type="tel" :value="phone" required autocomplete="username">
 <label for="password">Kata sandi</label><div class="password-field"><input id="password" name="password" :type="show?'text':'password'" required autocomplete="current-password">
 <button type="button" :aria-label="show?'Sembunyikan kata sandi':'Tampilkan kata sandi'" @click="show=!show"><component :is="show?EyeOff:Eye" :size="18"/></button></div>
 <p v-if="error" class="red" role="alert">{{error}}</p>
 <button class="primary">Masuk</button>
 </form></div>
</div>
<template v-else>
<div class="shell" :class="{compact,drawer}" @keydown.esc="drawer=false">
<button v-if="drawer" class="shade" aria-label="Tutup menu" @click="drawer=false"></button>
<aside class="rail"><div class="brand"><svg viewBox="0 0 40 40"><rect width="40" height="40" rx="11" fill="#08a88a"/><path d="M8 28V12l12 14 12-14v16M15 12l5 6 5-6" fill="none" stroke="white" stroke-width="3.2" stroke-linejoin="round"/></svg>MADN Network</div>
<nav aria-label="Menu utama">
<input v-if="p.admin" class="menu-search" type="search" placeholder="Cari menu" aria-label="Cari menu" v-model="query" @keydown.enter.prevent="firstMatch" @keydown.esc.stop="query=''">
<small v-if="!menus.some(g=>g.items.length)" role="status">Menu tidak ditemukan</small>
<template v-for="g in menus" :key="g.label">
<div v-if="g.items.length" class="group"><small>{{g.label}}</small>
<button v-for="[name,icon] in g.items" :key="String(name)" :title="String(name)" :aria-label="String(name)" :aria-current="page===name?'page':undefined" @click="go(String(name))"><component :is="icon" :size="18"/><span>{{name}}</span></button>
</div></template></nav>
<form method="post" action="/logout"><input type="hidden" name="_token" :value="csrf"><button aria-label="Keluar"><LogOut :size="18"/><span>Keluar</span></button></form>
</aside>
<div class="desk">
<div class="bar"><button aria-label="Menu" :aria-expanded="drawer" @click="toggleNav"><PanelLeft class="desktop" :size="19"/><Menu class="mobile" :size="19"/></button>
<span class="desktop">{{p.admin?'Admin':'Portal'}}</span><ChevronRight class="desktop" :size="14"/><b>{{page==='Simulasi'?'Uji lokal':page}}</b>
<span class="spacer"></span><small v-if="p.demo" class="qa" title="Pembayaran, isolir dan DNS hanya lokal">QA · Lokal</small><button title="Notifikasi" aria-label="Buka notifikasi" @click="go('Notifikasi')"><Bell :size="18"/></button>
<span class="account">{{p.name}}</span><b class="avatar">{{p.name.slice(0,1).toUpperCase()}}</b></div>
<main :aria-label="page">
<h1 v-if="page==='Ringkasan'&&!p.admin">Halo, {{p.name}}</h1>
<p v-if="error || p.notice" role="status" :class="error?'red':'green'">{{error || p.notice}}</p>
<Workspace v-if="['GIS','Tiket','Notifikasi','Simulasi','Layanan saya'].includes(page)" :key="page" :page="page==='Layanan saya'?'Simulasi':page" :admin="p.admin" :csrf="csrf"/>
<Trial v-else-if="p.admin && page==='Trial'" :csrf="csrf"/>
<Isolation v-else-if="p.admin && page==='Isolir'" :csrf="csrf"/>
<Bills v-else-if="['Tagihan','Add-on','Pengeluaran','Laporan'].includes(page)" :key="page" :view="page" :admin="p.admin" :csrf="csrf"/>
<Operations v-else-if="p.admin && ['Paket','OLT','Trafik'].includes(page)" :key="page" :page="page" :csrf="csrf"/>
<Customers v-else-if="p.admin && page==='Pelanggan'" :csrf="csrf"/>
<div v-else-if="p.admin && page==='Pengaturan'" class="connections wide"><h1 style="grid-column:1/-1">Koneksi perangkat</h1>
<section v-for="s in sources" :key="s.key"><div class="row between"><h2>{{s.name}}</h2><span class="pill" :class="{warn:p.network[s.key]?.failed}">{{p.network[s.key]?.rows?.length??0}} data</span></div><small>{{p.network[s.key]?.failed?'Gagal sinkron':'Sinkronisasi'}} · {{stamp(p.network[s.key]?.time)}}</small>
<form method="post" :action="'/settings/'+s.key">
<input type="hidden" name="_token" :value="csrf">
<label>Alamat IPv4<input name="host" required :value="p.network[s.key]?.host"></label>
<label>Port<input name="port" type="number" required :value="p.network[s.key]?.port ?? s.port"></label>
<label>Pengguna<input name="username" autocomplete="off" :value="p.network[s.key]?.username"></label>
<label>Kata sandi<input type="password" name="password" autocomplete="new-password" placeholder="Kosongkan jika tidak diubah"></label>
<label>Interval (detik)<input type="number" min="30" max="3600" name="seconds" required :value="p.network[s.key]?.seconds ?? 60"></label>
<button class="primary">Simpan dan sinkronkan</button></form></section>
<section v-if="p.demo" class="lab-access"><h2>Integrasi lokal</h2><p>Pembayaran, isolir dan DNS hanya berlaku lokal.</p><button @click="go('Simulasi')">Buka alat uji</button></section>
</div>
<template v-else-if="p.admin">
<Overview v-if="['Ringkasan','Billing','NOC'].includes(page)" :key="page" :page="page" :csrf="csrf" :customers="p.customers" :subscriptions="services.length" @go="go"/>
<Inventory v-else :network="p.network" :csrf="csrf"/></template>
<div v-else class="portal-list">
<div class="row between"><h2>Langganan saya · {{services.length}}</h2><div class="row"><button @click="go('Tagihan')">Lihat tagihan</button><button v-if="p.demo" class="primary" @click="go('Layanan saya')">Pembayaran &amp; DNS</button></div></div>
<p v-if="!services.length">Belum ada langganan.</p>

<div v-for="r in services" :key="r.id" class="portal-plan"><b>{{r.location}}</b><strong class="value">{{r.plan}}</strong><p v-if="r.speed!=null">Unduh {{r.speed}} Mbps · Unggah {{r.upload_speed==null?'belum diketahui':r.upload_speed+' Mbps'}} · Rp{{Number(r.price).toLocaleString('id-ID')}}</p><small>Media akses · {{medium(r.access_medium)}}</small><div class="row between line"><span>Jatuh tempo</span><b>{{r.due_date?date(r.due_date):'Belum diatur'}}</b></div></div>
</div>
<section v-if="!p.admin&&page==='Ringkasan'" class="wide">
<div class="row between"><h2>Perangkat {{p.admin?'pelanggan':'saya'}} · {{devices.length}}</h2><input type="search" v-model="search" aria-label="Cari perangkat" placeholder="Cari lokasi, model, serial"></div>
<p v-if="!visible.length" class="muted">{{rows.length?'Tidak ada hasil.':'Belum ada langganan.'}}</p>
<div class="row between line" v-for="r in visible" :key="r.id+'-'+r.model+'-'+r.serial">
<div><b>{{p.admin?r.owner+' · ':''}}{{r.location}}</b><small>{{r.plan}}</small></div>
<div><b>{{r.model || 'Perangkat belum tersedia'}}</b><small>{{r.serial || 'Tanpa serial'}}</small></div>
<span class="pill" :class="{warn:r.online!==true}">{{r.inform?'Kontak ACS · '+stamp(r.observed_at || ''):r.online===null?'Belum terpantau':r.online?'Online':'Offline'}}</span>
</div></section>
</main></div></div>
</template>
</template>
