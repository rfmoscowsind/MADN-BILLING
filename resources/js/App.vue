<script setup lang="ts">
import { computed, ref } from 'vue'
type Row = {inform?:boolean,id:number,location:string,owner:string,plan:string,due_date:string|null,model:string|null,serial:string|null,online:boolean|null,observed_at:string|null}
const {portal:p, csrf, error, phone} = JSON.parse(document.getElementById('app')!.dataset.state!)
const rows:Row[] = p?.rows ?? []
const services = [...new Map(rows.map(r=>[r.id,r])).values()]
const devices = rows.filter(r=>r.model)
const search = ref('')
const visible = computed(()=>rows.filter(r=>[r.location,r.owner,r.model,r.serial,r.plan].join(' ').toLowerCase().includes(search.value.trim().toLowerCase())))
import Overview from './Overview.vue'
import Bills from './Bills.vue'
import Operations from './Operations.vue'
import Customers from './Customers.vue'
const page = ref('Ringkasan')
const source = ref('acs')
const sources = [{key:'acs',name:'GenieACS',port:7557},{key:'router',name:'MikroTik',port:8728}]
const inventory = computed(()=> (p?.network?.[source.value]?.rows ?? []).filter((row:string[])=>row.join(' ').toLowerCase().includes(search.value.trim().toLowerCase())))
const stamp = (v:string)=> v ? new Date(v).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})+' WIB' : 'Belum sinkron'
const show = ref(false)
const date = (value:string) => new Date(value).toLocaleDateString('id-ID',{day:'numeric',month:'short',year:'numeric'})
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
 <label for="password">Kata sandi</label><input id="password" name="password" :type="show?'text':'password'" required autocomplete="current-password">
 <button type="button" class="link" @click="show=!show">{{show?'Sembunyikan':'Tampilkan'}} kata sandi</button>
 <p v-if="error" class="red" role="alert">{{error}}</p>
 <button class="primary">Masuk</button>
 </form></div>
</div>
<template v-else>
<header><div class="brand"><svg viewBox="0 0 40 40"><rect width="40" height="40" rx="11" fill="#08a88a"/><path d="M8 28V12l12 14 12-14v16M15 12l5 6 5-6" fill="none" stroke="white" stroke-width="3.2" stroke-linejoin="round"/></svg>MADN Network</div><div class="row"><nav><button v-for="tab in (p.admin?['Ringkasan','Pelanggan','Paket','Tagihan','OLT','Collector','Pengaturan']:['Ringkasan','Tagihan'])" :key="tab" :class="{active:page===tab}" @click="page=tab">{{tab}}</button></nav><span class="muted">{{p.name}}</span>
<form method="post" action="/logout"><input type="hidden" name="_token" :value="csrf"><button>Keluar</button></form></div></header>
<main>
<div class="row between"><h1>{{p.admin?page:'Halo, '+p.name}}</h1><span v-if="p.demo" class="pill warn">{{p.admin?"QA · Inventaris live":"QA · Data contoh"}}</span></div>
<p v-if="error || p.notice" role="status" :class="error?'red':'green'">{{error || p.notice}}</p>
<Bills v-if="page==='Tagihan'" :admin="p.admin" :csrf="csrf"/>
<Operations v-else-if="p.admin && ['Paket','OLT','Collector'].includes(page)" :key="page" :page="page" :csrf="csrf"/>
<Customers v-else-if="p.admin && page==='Pelanggan'" :csrf="csrf"/>
<div v-else-if="p.admin && page==='Pengaturan'" class="connections wide">
<section v-for="s in sources" :key="s.key"><h2>{{s.name}}</h2>
<form method="post" :action="'/settings/'+s.key">
<input type="hidden" name="_token" :value="csrf">
<label>Alamat IPv4<input name="host" required :value="p.network[s.key]?.host"></label>
<label>Port<input name="port" type="number" required :value="p.network[s.key]?.port ?? s.port"></label>
<label>Pengguna<input name="username" autocomplete="off" :value="p.network[s.key]?.username"></label>
<label>Kata sandi<input type="password" name="password" autocomplete="new-password" placeholder="Kosongkan jika tetap"></label>
<label>Interval (detik)<input type="number" min="30" max="3600" name="seconds" required :value="p.network[s.key]?.seconds ?? 60"></label>
<button class="primary">Simpan dan sinkronkan</button></form></section>
</div>
<template v-else-if="p.admin">
<Overview :csrf="csrf"/>
<div class="stats">
<section v-for="[label,n] in [['Pelanggan',p.customers],['Langganan',services.length],['Perangkat ACS',p.network.acs?.rows.length ?? '—'],['Sesi PPPoE',p.network.router?.rows.filter((r:string[])=>r[0].startsWith('PPPoE')).length ?? '—']]" :key="label"><small>{{label}}</small><strong class="value">{{n}}</strong></section>
</div>
<section class="wide">
<div class="row between"><h2>Inventaris jaringan</h2><input type="search" v-model="search" placeholder="Cari serial, nama, IP" aria-label="Cari perangkat"></div>
<div class="tabs"><button v-for="s in sources" :key="s.key" :class="{active:source===s.key}" @click="source=s.key;search=''">{{s.name}}</button></div>
<div class="row between"><small :class="{red:p.network[source]?.failed}">{{p.network[source]?.failed?'Gagal · Data terakhir':'Sinkronisasi'}} {{stamp(p.network[source]?.time)}} · {{inventory.length}} hasil</small>
<form class="sync" method="post" :action="'/settings/'+source"><input type="hidden" name="_token" :value="csrf"><button name="refresh" value="1">Perbarui</button></form></div>
<div class="scroll"><table><thead><tr><th>{{source==='acs'?'Model':'Sesi / Queue'}}</th><th>{{source==='acs'?'Serial':'IP / Target'}}</th><th>{{source==='acs'?'Kontak terakhir':'Uptime / Rate (bps)'}}</th></tr></thead>
<tbody><tr v-for="(row,i) in inventory" :key="i"><td>{{row[0]}}</td><td>{{row[1]}}</td><td>{{source==='acs'?stamp(row[2]):row[2]}}</td></tr></tbody></table></div>
</section></template>
<div v-else class="grid">
<div v-for="r in services" :key="r.id" class="hero"><small>{{r.location}}</small><strong class="value">{{r.plan}}</strong><p v-if="r.speed">{{r.speed}} Mbps · Rp{{Number(r.price).toLocaleString('id-ID')}}</p>Jatuh tempo · {{r.due_date?date(r.due_date):'Belum diatur'}}</div>
</div>
<section v-if="!p.admin" class="wide">
<div class="row between"><h2>Perangkat {{p.admin?'pelanggan':'saya'}} · {{devices.length}}</h2><input type="search" v-model="search" aria-label="Cari perangkat" placeholder="Cari lokasi, model, serial"></div>
<p v-if="!visible.length" class="muted">{{rows.length?'Tidak ada hasil.':'Belum ada langganan.'}}</p>
<div class="row between line" v-for="r in visible" :key="r.id+'-'+r.model+'-'+r.serial">
<div><b>{{p.admin?r.owner+' · ':''}}{{r.location}}</b><small>{{r.plan}}</small></div>
<div><b>{{r.model || 'Perangkat belum tersedia'}}</b><small>{{r.serial || 'Tanpa serial'}}</small></div>
<span class="pill" :class="{warn:r.online!==true}">{{r.inform?'Kontak ACS · '+stamp(r.observed_at || ''):r.online===null?'Belum terpantau':r.online?'Online':'Offline'}}</span>
</div></section>
</main>
</template>
</template>