<script setup lang="ts">
import {ref,onMounted,onUnmounted,computed} from 'vue'
import * as L from 'leaflet'
import 'leaflet/dist/leaflet.css'
const {call}=defineProps<{call:(a:string,d?:any)=>Promise<any>}>()
const el=ref<HTMLElement>(),rows=ref<any[]>([]),services=ref<any[]>([]),draft=ref<any>({kind:'OLT'}),msg=ref(''),tiles=ref(true),busy=ref(false)
const parents=computed(()=>rows.value.filter(p=>p.kind===(draft.value.kind==='ODP'?'OLT':'ODP')))
let map:L.Map,layer:L.LayerGroup,pin:L.CircleMarker|undefined
const coords=(p:any):L.LatLngTuple=>[Number(p.lat),Number(p.lng)]
function edit(p:any){draft.value={...p};pin?.remove();msg.value='';if(p.id)map.panTo(coords(p))}
async function load(save=false){
 busy.value=true;msg.value=''
 try{
 if(save){await call('point',draft.value);edit({kind:draft.value.kind});msg.value='Titik tersimpan.'}
 const data=await call('points');rows.value=data.rows;services.value=data.services;layer.clearLayers()
 for(const p of data.rows){
 const parent=data.rows.find((x:any)=>x.id===p.parent_id)
 if(parent)L.polyline([coords(parent),coords(p)],{weight:3,color:'#47768f'}).addTo(layer)
 const label=document.createElement('span');label.textContent=p.kind+' · '+p.name
 L.circleMarker(coords(p),{radius:8,color:'#fff',weight:2,fillOpacity:1,fillColor:p.kind==='OLT'?'#075785':p.kind==='ODP'?'#cf7011':'#00866e'}).addTo(layer).bindTooltip(label).on('click',e=>{L.DomEvent.stopPropagation(e.originalEvent);edit(p)})
 }
 if(data.rows.length)map.fitBounds(data.rows.map(coords),{maxZoom:17,padding:[30,30]})
 }catch(e){msg.value=e instanceof Error?e.message:'Gagal memuat peta'}finally{busy.value=false}
}
onMounted(()=>{
 map=L.map(el.value!).setView([-2,118],5)
 L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'}).on('tileerror',()=>tiles.value=false).addTo(map)
 layer=L.layerGroup().addTo(map)
 map.on('click',e=>{draft.value.lat=+e.latlng.lat.toFixed(7);draft.value.lng=+e.latlng.lng.toFixed(7);pin?.remove();pin=L.circleMarker(e.latlng,{radius:10,color:'#d14d39'}).addTo(map)})
 load()
})
onUnmounted(()=>map?.remove())
</script>
<template><div class="gis"><section><div class="row between"><h2>Peta jaringan · {{rows.length}}</h2><button @click="edit({kind:'OLT'})">+ Titik</button></div>
<div class="map" ref="el"></div><small>🔵 OLT　🟠 ODP　🟢 Pelanggan · Garis lurus antartitik</small><p v-if="!tiles">Peta dasar tidak tersedia. Koordinat masih bisa diisi manual.</p></section>
<section><h2>{{draft.id?'Edit titik':'Titik baru'}}</h2><form @submit.prevent="load(true)">
<label>Jenis<select v-model="draft.kind" :disabled="!!draft.id" @change="draft.parent_id=null;draft.subscription_id=null"><option>OLT</option><option>ODP</option><option>Pelanggan</option></select></label>
<label>Nama<input required v-model.trim="draft.name" maxlength="100"></label>
<label v-if="draft.kind!=='OLT'">Asal kabel<select v-model="draft.parent_id" required><option v-for="p in parents" :value="p.id">{{p.name}}</option></select></label>
<label v-if="draft.kind==='Pelanggan'">Langganan<select v-model="draft.subscription_id" required><option v-for="s in services" :value="s.id">#{{s.id}} · {{s.location}}</option></select></label>
<label>Lintang<input type="number" step="any" required v-model.number="draft.lat"></label><label>Bujur<input type="number" step="any" required v-model.number="draft.lng"></label>
<button class="primary" :disabled="busy">Simpan titik</button></form>
<p role="status">{{msg}}</p><div class="list"><button v-for="p in rows" :key="p.id" @click="edit(p)">{{p.kind}} · {{p.name}}</button></div></section></div></template>
<style scoped>.gis{display:grid;grid-template-columns:minmax(0,1fr) 295px;gap:16px;align-items:start}.map{height:60vh;min-height:300px;margin:14px 0;border-radius:8px;z-index:0}.gis form,.gis select,.list button{display:block;width:100%}.list{max-height:200px;overflow:auto}.list button{text-align:left;margin-top:6px}.gis label{margin:10px 0}.gis p{margin:10px 0}@media(max-width:960px){.gis{grid-template-columns:1fr}.map{height:40vh}}</style>