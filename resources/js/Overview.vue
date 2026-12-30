<script setup lang="ts">
import {ref,onMounted,onUnmounted} from 'vue'
const props=defineProps<{csrf:string}>()
const data=ref<any>(),failed=ref(false)
const rp=(v:number)=>'Rp'+Number(v).toLocaleString('id-ID')
let timer:number
async function update(){
 try{
 const res=await fetch('/admin/operations/noc',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':props.csrf},signal:AbortSignal.timeout(8000)})
 if(!res.ok)throw Error()
 data.value=await res.json();failed.value=false
 }catch{failed.value=true}
}
onMounted(()=>{update();timer=window.setInterval(()=>{if(!document.hidden)update()},30000)})
onUnmounted(()=>clearInterval(timer))
</script>
<template>
<p role="alert" v-if="failed">Ringkasan jaringan gagal dimuat.</p>
<section class="wide" v-else-if="data">
<div class="summary">
<div><small>Masuk hari ini</small><strong>{{rp(data.money.received)}}</strong></div>
<div><small>Belum lunas</small><strong>{{rp(data.money.outstanding)}}</strong></div>
<div><small>Simulasi isolir · H+2</small><strong>{{data.money.eligible}}</strong></div>
<div><small>ONU online / offline · 15 menit</small><strong>{{Object.keys(data.counts).length?(data.counts.online||0)+' / '+(data.counts.offline||0):'—'}}</strong></div>
</div>
<h2>Putus terakhir · 24 jam</h2>
<small v-if="!data.events.length">Belum terdeteksi perubahan dari online ke offline.</small>
<div v-for="e in data.events" :key="e.olt+e.serial+e.sampled_at" class="row between">
<span>{{e.olt}} {{e.pon_id}}/{{e.onu_id}} · {{e.serial}}</span><span>{{e.reason||'Tidak diketahui'}}</span>
<time>{{new Date(e.sampled_at).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})}}</time></div>
</section>
</template>
<style scoped>.summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:14px;margin-bottom:16px}.summary strong{display:block;font-size:1.25rem;font-variant-numeric:tabular-nums}.row{flex-wrap:wrap;padding:5px 0}</style>