<script setup lang="ts">
import { computed, ref } from 'vue'
type Row = {id:number,location:string,owner:string,plan:string,due_date:string|null,model:string|null,serial:string|null,online:boolean|null,observed_at:string|null}
const {portal:p, csrf, error, phone} = JSON.parse(document.getElementById('app')!.dataset.state!)
const rows:Row[] = p?.rows ?? []
const services = [...new Map(rows.map(r=>[r.id,r])).values()]
const devices = rows.filter(r=>r.model)
const search = ref('')
const visible = computed(()=>rows.filter(r=>[r.location,r.owner,r.model,r.serial,r.plan].join(' ').toLowerCase().includes(search.value.trim().toLowerCase())))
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
<header><div class="brand"><svg viewBox="0 0 40 40"><rect width="40" height="40" rx="11" fill="#08a88a"/><path d="M8 28V12l12 14 12-14v16M15 12l5 6 5-6" fill="none" stroke="white" stroke-width="3.2" stroke-linejoin="round"/></svg>MADN Network</div><div class="row"><span class="muted">{{p.name}}</span>
<form method="post" action="/logout"><input type="hidden" name="_token" :value="csrf"><button>Keluar</button></form></div></header>
<main>
<div class="row between"><h1>{{p.admin?'Ringkasan admin':'Halo, '+p.name}}</h1><span v-if="p.demo" class="pill warn">QA · Data contoh</span></div>
<div v-if="p.admin" class="stats">
<section v-for="[label,n] in [['Pelanggan',p.customers],['Langganan',services.length],['Online',devices.filter(d=>d.online===true).length],['Offline',devices.filter(d=>d.online===false).length]]" :key="label"><small>{{label}}</small><strong class="value">{{n}}</strong></section>
</div>
<div v-else class="grid">
<div v-for="r in services" :key="r.id" class="hero"><small>{{r.location}}</small><strong class="value">{{r.plan}}</strong>Jatuh tempo · {{r.due_date?date(r.due_date):'Belum diatur'}}</div>
</div>
<section class="wide">
<div class="row between"><h2>Perangkat {{p.admin?'pelanggan':'saya'}} · {{devices.length}}</h2><input type="search" v-model="search" aria-label="Cari perangkat" placeholder="Cari lokasi, model, serial"></div>
<p v-if="!visible.length" class="muted">{{rows.length?'Tidak ada hasil.':'Belum ada langganan.'}}</p>
<div class="row between line" v-for="r in visible" :key="r.id+'-'+r.model+'-'+r.serial">
<div><b>{{p.admin?r.owner+' · ':''}}{{r.location}}</b><small>{{r.plan}}</small></div>
<div><b>{{r.model || 'Perangkat belum tersedia'}}</b><small>{{r.serial || 'Tanpa serial'}}</small></div>
<span class="pill" :class="{warn:r.online!==true}">{{r.online===null?'Belum terpantau':r.online?'Online':'Offline'}}</span>
</div></section>
</main>
</template>
</template>