<script setup lang="ts">
import {computed,ref,onMounted,onUnmounted} from 'vue'
const props=defineProps<{csrf:string}>()
const data=ref<any>(),failed=ref(false)
const rp=(v:number)=>'Rp'+Number(v).toLocaleString('id-ID')
const series=computed(()=>data.value?.traffic||[])
const peak=computed(()=>Math.max(1,...series.value.flatMap((r:any)=>[+r.up,+r.down])))
const latest=computed(()=>series.value.at(-1))
const fresh=computed(()=>latest.value && Date.now()-Date.parse(latest.value.sampled_at)<60000)
function path(key:string){
 const end=Date.parse(latest.value.sampled_at)
 return series.value.map((r:any,i:number)=>{
 const ts=Date.parse(r.sampled_at)
 const gap=!i||ts-Date.parse(series.value[i-1].sampled_at)>25000
 return (gap?'M':'L')+(600-(end-ts)/1000)+' '+(142-135*r[key]/peak.value)
 }).join(' ')
}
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
<div><small>Tunggakan ≥ 2 hari</small><strong>{{data.money.eligible}}</strong></div>
<div><small>ONU online / offline · 15 menit</small><strong>{{Object.keys(data.counts).length?(data.counts.online||0)+' / '+(data.counts.offline||0):'—'}}</strong></div>
</div>
</section>
<div v-if="data&&!failed" class="network-grid">
<section><div class="row between"><h2>Trafik pelanggan</h2><small>10 menit · Mbps</small></div>
<template v-if="latest">
<div class="legend"><b>↓ {{latest.down}}</b><b>↑ {{latest.up}}</b><span v-if="!fresh" class="red">Data lama</span></div>
<svg viewBox="0 0 600 150" preserveAspectRatio="none" role="img" aria-label="Trafik unduhan dan unggahan queue MikroTik">
<path v-for="y in [7,52,97,142]" :d="'M0 '+y+' H600'" stroke="#e5eef0"/>
<path v-for="key in ['down','up']" :d="path(key)" fill="none" stroke-width="2" vector-effect="non-scaling-stroke" :stroke="key==='down'?'#008575':'#4273c3'"/>
</svg><div class="row between"><small>−10 menit</small><small>{{new Date(latest.sampled_at).toLocaleTimeString('id-ID',{timeZone:'Asia/Jakarta'})}} WIB</small></div>
</template><p v-else>Belum ada sampel terbaru.</p>
</section><section><div class="row between"><h2>Koneksi terputus</h2><small>24 jam</small></div>
<small v-if="!data.events.length">Belum terdeteksi perubahan dari online ke offline.</small>
<div v-for="e in data.events" :key="e.olt+e.serial+e.sampled_at" class="row between">
<span>{{e.olt}} {{e.pon_id}}/{{e.onu_id}} · {{e.serial}}</span><span>{{e.reason||'Tidak diketahui'}}</span>
<time>{{new Date(e.sampled_at).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})}}</time></div>
</section></div>
</template>
<style scoped>
.network-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(0,1fr);gap:14px;margin-bottom:16px}
svg{display:block;width:100%;height:138px}.legend{display:flex;gap:18px;color:var(--t);font-size:16px;margin:8px 0}.legend b+b{color:#4273c3}.summary{margin-bottom:0!important}.summary>div{padding-left:10px;border-left:2px solid #b4ddd7}
@media(max-width:1050px){.network-grid{grid-template-columns:1fr}}@media(max-width:600px){.summary{grid-template-columns:1fr 1fr!important}.summary strong{font-size:15px!important}}
.summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:14px;margin-bottom:16px}.summary strong{display:block;font-size:1.25rem;font-variant-numeric:tabular-nums}.row{flex-wrap:wrap;padding:5px 0}</style>