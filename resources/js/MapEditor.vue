<script setup lang="ts">
import {confirmAction} from "./confirm"
import {inject,computed,onMounted,onUnmounted,reactive,ref,nextTick,watch} from 'vue'
import {ChevronRight,X,Network,Settings2,GitFork,MapPin,Route,ArrowLeft} from 'lucide-vue-next'
import GisAccount from './GisAccount.vue'
import * as L from 'leaflet'
import 'leaflet/dist/leaflet.css'
type P=Record<string,any>;type K='OLT'|'ODC'|'ODP'|'active'|'isolated'|'unknown'|'feeder'|'cascade'|'distribution'|'drop'
const {call}=defineProps<{call:(action:string,data?:any)=>Promise<any>}>()
const el=ref<HTMLElement>(),dlg=ref<HTMLDialogElement>(),rows=ref<P[]>([]),services=ref<P[]>([]),picked=ref<P>(),query=ref(''),msg=ref(''),busy=ref(false),editing=ref(false),drawing=ref(false),placing=ref(false),home=ref<any>(),base=ref<'street'|'hybrid'>('street')
const show=reactive<Record<K,boolean>>({OLT:true,ODC:true,ODP:true,active:true,isolated:true,unknown:true,feeder:true,cascade:true,distribution:true,drop:true})
const d=ref<P>({kind:'OLT',name:'',lat:null,lng:null,parent_id:null,parent_port:null,capacity:null,splitter_ratio:null,bends:[]});const originalBends=ref<any[]>([]);let map:L.Map,street:L.TileLayer,hybrid:L.LayerGroup,preview:L.Polyline|undefined,homeDot:L.CircleMarker|undefined
const marks={} as Record<K,L.LayerGroup>,lines={} as Record<K,L.LayerGroup>
const get=(p:P|undefined,...ks:string[])=>ks.map(k=>p?.[k]).find(v=>v!=null&&v!==''),kind=(p:P)=>String(get(p,'kind','tipe')??'Unknown'),name=(p:P)=>String(get(p,'customer_name','name','nama')??'Tanpa nama'),byId=(id:any)=>rows.value.find(x=>String(x.id)===String(id))
function coords(p:P|undefined):L.LatLngTuple|undefined{if(!p)return;let a=get(p,'lat','latitude'),b=get(p,'lng','longitude','lon'),v=p.coordinates;if((a==null||b==null)&&v!=null)try{v=typeof v==='string'?JSON.parse(v):v;a=Array.isArray(v)?v[0]:v.lat;b=Array.isArray(v)?v[1]:v.lng}catch{return}a=+a;b=+b;return Number.isFinite(a)&&Number.isFinite(b)&&Math.abs(a)<=90&&Math.abs(b)<=180?[a,b]:undefined}
function bends(p:P){let v=p.bends??p.route_json;if(typeof v==='string')try{v=JSON.parse(v)}catch{return []}return Array.isArray(v)?v.filter((x:any)=>Array.isArray(x)&&x.length===2&&x.every((n:any)=>Number.isFinite(+n))).map((x:any)=>[+x[0],+x[1]]):[]}
function state(p:P):K{let s=String(get(p,'billing_status','status')??'').toLowerCase();return ['active','aktif'].includes(s)?'active':['isolir','isolated','blocked','disabled','suspended','nonaktif'].includes(s)?'isolated':'unknown'}
function rxText(p:P){return p.optical_rx==null?'RX tidak tersedia':Number(p.optical_rx).toFixed(2)+' dBm'}
function mkey(p:P):K{return kind(p)==='Pelanggan'?state(p):(['OLT','ODC','ODP'].includes(kind(p))?kind(p):'ODP') as K}
function lkey(a:P,b:P):K{return kind(b)==='Pelanggan'?'drop':kind(a)==='ODP'&&kind(b)==='ODP'?'cascade':kind(a)==='OLT'&&kind(b)==='ODC'?'feeder':'distribution'}
function dist(a:L.LatLngTuple[]){return Math.round(a.slice(1).reduce((n,x,i)=>n+map.distance(a[i],x),0))}
function fmt(n:number){return n>=1000?`${(n/1000).toFixed(2)} km`:`${n} m`}
const results=computed(()=>{let q=query.value.trim().toLowerCase();return q?rows.value.filter(p=>[name(p),p.ont_serial,p.name,get(p,'customer_id','id_pelanggan'),get(p,'pppoe','pppoe_username')].some(x=>String(x??'').toLowerCase().includes(q))):[]})
const parent=computed(()=>picked.value?.parent_id?byId(picked.value.parent_id):undefined),children=computed(()=>picked.value?rows.value.filter(x=>String(x.parent_id)===String(picked.value?.id)):[])
function usedCapacity(p:P|undefined){return rows.value.filter(x=>x.parent_id===p?.id).length}
const parents=computed(()=>rows.value.filter(x=>x.id!==d.value.id).filter(x=>d.value.kind==='ODC'?kind(x)==='OLT':d.value.kind==='ODP'?['OLT','ODC','ODP'].includes(kind(x)):kind(x)==='ODP'))
function sync(){for(const k of Object.keys(marks) as K[])show[k]?marks[k].addTo(map):map.removeLayer(marks[k]);for(const k of Object.keys(lines) as K[])show[k]?lines[k].addTo(map):map.removeLayer(lines[k])}
watch(show,()=>{if(map)sync()},{deep:true})
function safeTip(s:string){let n=document.createElement('span');n.textContent=s;return n}
function homeMarker(){homeDot?.remove();if(home.value)homeDot=L.circleMarker([home.value.lat,home.value.lng],{radius:7,color:'#172554',weight:2,fillColor:'#facc15',fillOpacity:1,interactive:false}).addTo(map).bindTooltip('Home peta')}
function fit(){let a=rows.value.map(coords).filter((x):x is L.LatLngTuple=>!!x);if(a.length)map.fitBounds(a,{animate:false,padding:[28,28],maxZoom:16})}
function goHome(){if(home.value)map.setView([home.value.lat,home.value.lng],home.value.zoom)}
async function setHome(){let c=map.getCenter(),h={lat:+c.lat.toFixed(7),lng:+c.lng.toFixed(7),zoom:map.getZoom()};try{await call('home',h);home.value=h;homeMarker();msg.value='Home disimpan.'}catch(e){msg.value=e instanceof Error?e.message:'Home gagal disimpan.'}}
let handles:L.LayerGroup|undefined
function clearPreview(){handles?.remove();preview?.remove()}
function showPreview(){clearPreview();let a=coords(byId(d.value.parent_id));if(!a||d.value.lat==null||d.value.lng==null)return;preview=L.polyline([a,...(d.value.bends??[]),[+d.value.lat,+d.value.lng]],{color:'#111827',weight:4,dashArray:'6 5'}).addTo(map).bringToFront()
 if(!editing.value)return
 handles=L.layerGroup().addTo(map)
 d.value.bends.forEach((xy:L.LatLngTuple,i:number)=>{
  const marker=L.marker(xy,{draggable:true,icon:L.divIcon({html:'<span style="display:block;border:2px solid white;background:#0369a1;height:14px;width:14px;border-radius:50%"></span>',className:'bend',iconSize:[14,14]})})
  marker.on('dragend',()=>{const c=marker.getLatLng();d.value.bends[i]=[+c.lat.toFixed(7),+c.lng.toFixed(7)];showPreview()})
  marker.addTo(handles!)
 })
}
function mapClick(e:L.LeafletMouseEvent){if(drawing.value){d.value.bends=[...(d.value.bends??[]),[+e.latlng.lat.toFixed(7),+e.latlng.lng.toFixed(7)]];showPreview()}else if(placing.value){d.value.lat=+e.latlng.lat.toFixed(7);d.value.lng=+e.latlng.lng.toFixed(7);placing.value=false;showPreview();msg.value='Koordinat diperbarui.'}}
const configure=ref(false),back=ref<P[]>([])
function drill(p:P){
 if(picked.value)back.value.push(picked.value)
 detail(p,true)
}
async function detail(p:P,nested=false){
 if(!nested)back.value=[]
 configure.value=false
 query.value="";picked.value=p;spec.value={...optics(p)};notice.value="";if(coords(p))map.setView(coords(p)!,18,{animate:false});await nextTick();if(!dlg.value?.open)dlg.value?.showModal();dlg.value?.scrollTo(0,0);dlg.value?.querySelector<HTMLButtonElement>('.dialog-close')?.focus({preventScroll:true})}
function edit(p?:P){dlg.value?.close();d.value=p?{...p,routeOnly:!!p.legacy_id,bends:bends(p)}:{kind:'OLT',name:'',lat:null,lng:null,parent_id:null,parent_port:null,capacity:null,splitter_ratio:null,bends:[]};originalBends.value=bends(p??{});editing.value=true;drawing.value=false;placing.value=false;showPreview();if(p?.parent_id&&coords(byId(p.parent_id))&&coords(p))map.fitBounds([coords(byId(p.parent_id))!,...bends(p),coords(p)!],{animate:false,padding:[45,45],maxZoom:18})}
function cancelRoute(){drawing.value=false;d.value.bends=originalBends.value.map(x=>[...x]);showPreview()}
const spec=ref<P>({}),notice=ref('')
function optics(p:P){return typeof p.optical==='string'?JSON.parse(p.optical):p.optical||{}}
function ratio(p:P){if(optics(p).outputs?.length)return optics(p).outputs.length+" output kustom";const x=optics(p).local;return x!=null?x+':'+(100-x).toFixed(2).replace(/\.00$/,''):p.splitter_ratio?'1:'+p.splitter_ratio:undefined}
const trace=computed(()=>{
 let p=picked.value,loss=0,length=0,complete=true,extra=0
 const list:string[]=[],seen=new Set()
 while(p&&!seen.has(p.id)){
  seen.add(p.id);list.unshift(name(p))
  const o=optics(p)
  extra+=Number(o.loss||0)
  loss+=Number(o.loss||0)
  if(p.kind==='OLT'){
   const total=loss+length*Number(o.fiber||0)/1000
   return {list,length,loss,extra,fiber:o.fiber==null?null:length*Number(o.fiber)/1000,total:complete&&o.fiber!=null?total:null,rx:complete&&o.tx!=null&&o.fiber!=null?Number(o.tx)-total:null}
  }
  const a=byId(p.parent_id)
  if(!a)break
  length+=dist([coords(a)!,...bends(p),coords(p)!])
  const s=optics(a)
  if(s.outputs?.length){
   const direct=s.outputs.find((x:P)=>x.target===p!.id)
   const out=direct??(p.kind==='Pelanggan'?s.outputs.find((x:P)=>x.target===0):null)
   if(!out)complete=false
   else {
    loss-=10*Math.log10(out.percent/100)
    if(!direct){if(s.fan)loss+=10*Math.log10(s.fan);else complete=false}
   }
  }else if(s.local!=null){
   const onward=p.kind==='ODP'
   loss-=10*Math.log10((onward?100-s.local:s.local)/100)
   if(!onward){if(!s.fan)complete=false;else loss+=10*Math.log10(s.fan)}
  }else if(a.splitter_ratio)loss+=10*Math.log10(a.splitter_ratio)
  else if(a.kind!=='OLT')complete=false
  p=a
 }
 return {list,length,loss,extra,fiber:null,total:null,rx:null}
})
function addOutput(){
 const outs=spec.value.outputs??=[]
 spec.value.local=null
 outs.push({port:Array.from({length:64},(_,i)=>i+1).find(n=>!outs.some((x:P)=>x.port===n)),label:'',percent:null,target:null})
}
const infraQuery=ref('')
const infra=computed(()=>{const q=infraQuery.value.trim().toLowerCase();return rows.value.filter(p=>p.kind!=='Pelanggan'&&(!q||[name(p),p.kind,byId(p.parent_id)?.name].some(x=>String(x??'').toLowerCase().includes(q))))})
const sumOutputs=computed(()=>Number((spec.value.outputs||[]).reduce((t:number,x:P)=>t+Number(x.percent||0),0).toFixed(2)))
async function removeOutput(i:number){
 if(await confirmAction('Hapus output splitter?',name(picked.value!)+' · Output '+(i+1)+'. Periksa kembali total rasio sebelum menyimpan.','Hapus',true))spec.value.outputs.splice(i,1)
}
async function resetBends(){
 if(await confirmAction('Reset jalur kabel?','Semua titik belok pada draf ini akan dihapus.','Reset jalur',true)){d.value.bends=[];showPreview()}
}
async function saveOptics(){
 if(!picked.value)return
 busy.value=true
 try{
  const p=picked.value
  await call('optics',{id:p.id,...spec.value})
  await reload();picked.value=byId(p.id);notice.value='Parameter tersimpan'
 }catch(e){notice.value=(e as Error).message}finally{busy.value=false}
}
function closeEditor(){editing.value=false;drawing.value=false;placing.value=false;clearPreview()}
function undo(){d.value.bends.pop();showPreview()}

function saveValid(){if(d.value.routeOnly)return !!d.value.parent_id;return String(d.value.name??'').trim()&&coords(d.value)&&Math.abs(coords(d.value)![0])<=85&&(d.value.kind==='OLT'||d.value.parent_id)&&(d.value.kind!=='Pelanggan'||d.value.subscription_id)}
async function save(){if(!saveValid()){msg.value='Nama, koordinat dan induk wajib valid; pelanggan memerlukan langganan.';return}busy.value=true;let payload={kind:d.value.kind,name:String(d.value.name).trim(),lat:+d.value.lat,lng:+d.value.lng,parent_id:d.value.kind==='OLT'?null:d.value.parent_id,parent_port:d.value.kind==='OLT'?null:d.value.parent_port??null,capacity:d.value.capacity===''||d.value.capacity==null?null:Number(d.value.capacity),splitter_ratio:d.value.splitter_ratio===''||d.value.splitter_ratio==null?null:Number(d.value.splitter_ratio),subscription_id:d.value.kind==='Pelanggan'?d.value.subscription_id:null,bends:d.value.kind==='OLT'?[]:d.value.bends??[],...(d.value.id!=null?{id:d.value.id}:{})};try{if(d.value.routeOnly)await call('drop',{id:d.value.legacy_id,bends:d.value.bends});else await call('point',payload);editing.value=false;drawing.value=false;clearPreview();await reload();msg.value='Titik/jalur disimpan.'}catch(e){msg.value=e instanceof Error?e.message:'Gagal menyimpan titik.'}finally{busy.value=false}}
async function reload(){let r=await call('points');if(!el.value)return;rows.value=r.rows??r.points??[];services.value=r.services??[];home.value=r.home??null;homeMarker();Object.values(marks).forEach(x=>x.clearLayers());Object.values(lines).forEach(x=>x.clearLayers());let c:Record<K,string>={OLT:'#172554',ODC:'#b45309',ODP:'#047857',active:'#16a34a',isolated:'#dc2626',unknown:'#64748b',feeder:'#2563eb',cascade:'#7c3aed',distribution:'#d97706',drop:'#059669'};for(let p of rows.value){let at=coords(p);if(!at)continue;let k=mkey(p);L.circleMarker(at,{radius:kind(p)==='Pelanggan'?6:8,color:'#fff',weight:2,fillColor:p.kind==='Pelanggan'&&p.optical_rx!=null?(p.optical_rx< -27?'#be123c':p.optical_rx< -20?'#ca8a04':'#15803d'):c[k],fillOpacity:.96}).addTo(marks[k]).bindTooltip(safeTip(`${kind(p)} · ${name(p)}${kind(p)==='Pelanggan'?' · '+rxText(p):''}`)).on('click',e=>{L.DomEvent.stopPropagation(e);void detail(p)})}for(let p of rows.value){let a=byId(p.parent_id),x=coords(a),y=coords(p);if(!a||!x||!y)continue;let ps=[x,...bends(p),y] as L.LatLngTuple[],k=lkey(a,p);L.polyline(ps,{color:c[k],weight:3}).addTo(lines[k]).bindTooltip(`${kind(a)} → ${kind(p)} · ${fmt(dist(ps))}`).on('click',e=>{L.DomEvent.stopPropagation(e);void detail(p)})}sync();home.value?goHome():fit()}
function baseLayer(v:'street'|'hybrid'){if(map.hasLayer(base.value==='street'?street:hybrid))map.removeLayer(base.value==='street'?street:hybrid);(v==='street'?street:hybrid).addTo(map);base.value=v}
onMounted(()=>{if(!el.value)return;map=L.map(el.value,{zoomAnimation:false,markerZoomAnimation:false}).setView([-2,118],5);street=L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);let tile=(s:string)=>L.tileLayer(`https://server.arcgisonline.com/ArcGIS/rest/services/${s}/MapServer/tile/{z}/{y}/{x}`,{maxZoom:19,attribution:'© Esri'});hybrid=L.layerGroup([tile('World_Imagery'),tile('Reference/World_Boundaries_and_Places').setZIndex(3)]);for(let k of Object.keys(show) as K[]){if(['OLT','ODC','ODP','active','isolated','unknown'].includes(k))marks[k]=L.layerGroup().addTo(map);else lines[k]=L.layerGroup().addTo(map)}map.on('click',mapClick);void reload().catch(e=>msg.value=e instanceof Error?e.message:'Gagal memuat peta.')})
onUnmounted(()=>{clearPreview();map?.stop();map?.remove()})
const inventory=inject<string[][]>('acsInventory',[])
const ont=computed(()=>{
 const sn=picked.value?.ont_serial
 const hits=sn?inventory.filter(r=>r[1]?.toUpperCase()===sn.toUpperCase()):[]
 return hits.length===1?hits[0]:null
})
</script>
<template><main class="gis"><header><div><h1>Peta jaringan</h1><small>{{rows.length}} titik · {{rows.filter(p=>p.optical_rx!=null).length}} RX terbaca</small></div><div class="bar"><button @click="reload().catch(()=>msg='Gagal memuat peta')">Segarkan RX</button><button @click="fit">Lihat semua</button><button :disabled="!home" @click="goHome">Lokasi awal</button><button class="primary" @click="edit()">+ Titik</button></div></header>
<div class="counts"><span v-for="k in ['OLT','ODC','ODP','Pelanggan']" :key="k">{{k}} <b>{{rows.filter(p=>p.kind===k).length}}</b></span></div>
<p v-if="msg" role="status" aria-live="polite" class="gis-toast"><span>{{msg}}</span><button type="button" class="toast-close" aria-label="Tutup pesan" @click="msg=''"><X :size="14"/></button></p>
<div class="two"><section class="box"><div ref="el" class="map" role="application" aria-label="Peta jaringan Leaflet"></div>
<div class="search"><label for="q">Cari di peta</label><input id="q" v-model="query" type="search" autocomplete="off" placeholder="Nama, ID, PPPoE, serial atau ODP"><div v-if="query.trim()" class="results" aria-live="polite"><small>{{results.length}} hasil, tampil 10</small><button v-for="p in results.slice(0,10)" :key="p.id" @click="detail(p)">{{kind(p)}} · {{name(p)}} {{kind(p)==='Pelanggan'?'· '+rxText(p):''}}</button></div></div>
<div class="basemaps"><button :aria-pressed="base==='street'" @click="baseLayer('street')">Jalan OSM</button><button :aria-pressed="base==='hybrid'" @click="baseLayer('hybrid')">Satelit Esri</button><button @click="setHome">Set Home</button></div>
<details class="layers"><summary>Lapisan peta</summary><label v-for="k in (Object.keys(show) as K[])" :key="k"><input v-model="show[k]" type="checkbox">{{({OLT:'OLT',ODC:'ODC',ODP:'ODP',active:'Pelanggan aktif',isolated:'Pelanggan isolir',unknown:'Status belum diketahui',feeder:'Feeder',distribution:'Distribusi',cascade:'Cascade',drop:'Drop'} as Record<K,string>)[k]}}</label></details>
<aside v-if="editing" class="editor"><header><h2>{{d.id?'Edit titik':'Titik baru'}}</h2><button type="button" class="icon-btn" aria-label="Tutup editor" @click="closeEditor()"><X :size="16"/></button></header><template v-if="!d.routeOnly"><label>Jenis<select v-model="d.kind" :disabled="d.id!=null" @change="d.parent_id=null;d.bends=[]"><option v-for="k in ['OLT','ODC','ODP','Pelanggan']" :key="k">{{k}}</option></select></label><label>Nama<input v-model.trim="d.name" maxlength="100" placeholder="Nama titik"></label><label v-if="d.kind!=='OLT'">Titik induk<select v-model="d.parent_id"><option :value="null">Pilih induk</option><option v-for="p in parents" :key="p.id" :value="p.id">{{kind(p)}} · {{name(p)}}</option></select></label><label v-if="d.kind==='Pelanggan'">Langganan<select v-model="d.subscription_id"><option :value="null">Pilih langganan</option><option v-for="s in services" :key="s.id" :value="s.id">#{{s.id}} · {{s.location??s.name}}</option></select></label><div class="coords"><label v-if="d.kind!=='Pelanggan'">Kapasitas port langsung<input v-model.number="d.capacity" type="number" min="0" step="1"></label><label v-if="d.kind==='ODC'||d.kind==='ODP'">Rasio splitter (1:N)<input v-model.number="d.splitter_ratio" type="number" min="1" step="1"></label></div><label v-if="d.kind!=='OLT'">Port fisik pada induk (kosong = tak tercatat)<input v-model.number="d.parent_port" type="number" min="1" step="1"></label><div class="coords"><label>Lintang<input v-model.number="d.lat" type="number" min="-85" max="85" step="any"></label><label>Bujur<input v-model.number="d.lng" type="number" min="-180" max="180" step="any"></label></div><button type="button" :aria-pressed="placing" @click="placing=!placing;drawing=false">{{placing?'Klik peta untuk menempatkan…':'Pilih koordinat di peta'}}</button></template><section class="route"><b>Jalur kabel</b><small v-if="d.parent_id&&coords(byId(d.parent_id))&&d.lat!=null">Panjang {{fmt(dist([coords(byId(d.parent_id))!,...(d.bends??[]),[+d.lat,+d.lng]]))}}</small><div class="bar"><button type="button" :disabled="!d.parent_id||d.lat==null" :aria-pressed="drawing" @click="drawing=true;placing=false">Gambar jalur</button><template v-if="drawing"><button type="button" :disabled="!d.bends.length" @click="undo">Urungkan</button><button type="button" @click="resetBends" :disabled="!d.bends.length">Reset</button><button type="button" @click="cancelRoute">Batal jalur</button></template></div><small v-if="drawing">Klik peta untuk menambah belokan. Geser titik biru untuk mengubah jalur.</small></section><div class="bar end editor-footer"><button type="button" @click="closeEditor()">Batal</button><button type="button" class="primary" :disabled="busy" @click="save">{{busy?'Menyimpan…':'Simpan titik / jalur'}}</button></div></aside></section><section class="nodes"><header><div><b>Infrastruktur</b> <small>{{infra.length}} titik</small></div><input v-model="infraQuery" type="search" class="infra-search" aria-label="Filter infrastruktur" placeholder="Cari OLT/ODC/ODP…"></header>
<table><thead><tr><th>Nama</th><th>Splitter</th><th>Terpakai</th></tr></thead><tbody><tr v-for="n in infra" :key="n.id"><td><button @click="detail(n)">{{name(n)}}</button><small>{{n.kind}} · {{byId(n.parent_id)?.name||'Akar'}}</small></td><td>{{ratio(n)||'—'}}</td><td>{{usedCapacity(n)}} / {{n.capacity??'–'}}</td></tr></tbody></table></section></div><div class="legend"><span v-for="(c,k) in {OLT:'#172554',ODC:'#b45309',ODP:'#047857',Pelanggan:'#64748b','RX ≥ −20':'#15803d','RX −27 s/d < −20':'#ca8a04','RX < −27':'#be123c',Feeder:'#2563eb',Cascade:'#7c3aed',Distribusi:'#d97706',Drop:'#059669'}" :key="k"><i :style="{background:c}"></i>{{k}}</span></div>
<dialog ref="dlg" aria-labelledby="point-title" class="node-dialog">
<div v-if="picked" :key="picked.id">
<header class="dialog-head">
<button v-if="back.length" class="back" aria-label="Kembali ke induk" @click="detail(back.pop()!,true)"><ArrowLeft :size="17"/></button>
<Network :size="19"/><h2 id="point-title">{{name(picked)}}</h2><span class="node-kind">{{kind(picked)}}</span>
<button @click="dlg?.close()" aria-label="Tutup" class="dialog-close"><X :size="18"/></button></header>
<GisAccount v-if="kind(picked)==='Pelanggan'&&(picked.legacy_id||picked.subscription_id)" :key="picked.legacy_id||picked.subscription_id" :native="!picked.legacy_id" :id="Number(picked.legacy_id||picked.subscription_id)" :call="call" :rx="rxText(picked)"/>
<div v-else-if="kind(picked)==='Pelanggan'" class="reading">
<div><small>RX aktual</small><b>{{rxText(picked)}}</b></div>
<div><small>ONT / Modem</small><b>{{ont?.[0]||'—'}}</b></div>
<div><small>Serial ONT</small><b>{{picked.ont_serial||'—'}}</b></div>
<div><small>Kontak ACS · WIB</small><b>{{ont?.[2]?new Date(ont[2]).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):'—'}}</b></div></div>

<component :is="kind(picked)==='Pelanggan'?'details':'div'" :class="kind(picked)==='Pelanggan'?'point-path':'node-layout'">
<summary v-if="kind(picked)==='Pelanggan'">Jalur dan redaman · {{parent?name(parent):'Tanpa induk'}}</summary>
<div class="facts"><section><h3><MapPin :size="15"/>Informasi titik</h3><dl><template v-if="picked.legacy_id"><dt>Sumber</dt><dd>Billing lama · {{bends(picked).length?'jalur tersimpan':'garis langsung'}}</dd></template><dt>Induk</dt><dd>{{parent?`${kind(parent)} · ${name(parent)}`:'Tidak ada'}}</dd><template v-for="[label,value] in [['ID pelanggan',get(picked,'customer_id','id_pelanggan')],['PPPoE',get(picked,'pppoe','pppoe_username')],['Billing',get(picked,'billing_status','status')],['Port induk',get(picked,'parent_port')??'Belum tercatat'],['Port terpakai',get(picked,'capacity','kapasitas')==null?`${usedCapacity(picked)} / —`:`${usedCapacity(picked)} / ${get(picked,'capacity','kapasitas')}`],['Rasio',ratio(picked)],['RX aktual',kind(picked)==='Pelanggan'?rxText(picked):null],['Sampel WIB',picked.optical_rx_sampled_at?new Date(picked.optical_rx_sampled_at).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'}):null]]" :key="label"><template v-if="value!=null"><dt>{{label}}</dt><dd>{{value}}</dd></template></template><dt>Koordinat</dt><dd>{{coords(picked)?.map(x=>x.toFixed(6)).join(', ')??'Tidak tersedia'}}</dd></dl></section><section class="optics"><h3><Route :size="15"/>Jalur optik</h3>
<b>{{trace.list.join(' → ')}}</b>
<p>{{fmt(trace.length)}} · {{trace.total==null?'Redaman parsial ≥ '+trace.loss.toFixed(2):'Estimasi redaman '+trace.total.toFixed(2)}} dB</p>
<dl class="budget"><dt>Splitter ideal</dt><dd>{{(trace.loss-trace.extra).toFixed(2)}} dB</dd><dt>Serat</dt><dd>{{trace.fiber==null?'Belum diatur':trace.fiber.toFixed(2)+' dB'}}</dd><dt>Tambahan</dt><dd>{{trace.extra.toFixed(2)}} dB</dd></dl>
<p v-if="trace.rx!=null">Estimasi RX {{trace.rx.toFixed(2)}} dBm <span v-if="picked.optical_rx!=null">· Selisih aktual {{(Number(picked.optical_rx)-trace.rx).toFixed(2)}} dB</span></p>
<small v-if="trace.total==null">Estimasi belum mencakup parameter yang kosong.</small>
</section></div>
<section v-if="kind(picked)!=='Pelanggan'" class="ports">
<div class="switcher">
<button :aria-pressed="!configure" @click="configure=false"><GitFork :size="15"/>Jalur keluar ({{children.length}})</button>
<button :aria-pressed="configure" @click="configure=true"><Settings2 :size="15"/>Atur optik</button>
</div>
<div v-show="!configure" class="outlets">
<div class="outlet key"><span>Port</span><span>Tujuan</span><span>RX aktual</span><span></span></div>
<button v-for="p in children" :key="p.id" class="outlet" @click="drill(p)">
<span>{{p.parent_port??'—'}}</span><span><b>{{name(p)}}</b><small>{{kind(p)}}</small></span>
<span :class="{red:p.optical_rx!=null&&Number(p.optical_rx)<-27}">{{p.optical_rx!=null?rxText(p):'—'}}</span><ChevronRight :size="15"/>
</button>
<p v-if="!children.length">Belum ada jalur keluar.</p></div>
<div class="optics setup" v-show="configure">
<div class="coords"><template v-if="picked.kind==='OLT'">
<label>TX OLT (dBm)<input type="number" step="any" v-model.number="spec.tx"></label>
<label>Serat (dB/km)<input type="number" step="any" v-model.number="spec.fiber"></label></template>
<template v-if="picked.kind==='ODP'">
<label v-if="!spec.outputs?.length">Splitter lokal<select v-model="spec.local"><option :value="null">Gunakan 1:N</option><option v-for="n in [20,25,30,40,50]" :key="n" :value="n">{{n}}:{{100-n}}</option><option v-if="spec.local!=null&&![20,25,30,40,50].includes(spec.local)" :value="spec.local">Kustom</option></select></label>
<label v-if="!spec.outputs?.length">Lokal (%)<input min="0.01" max="99.99" type="number" step="any" v-model.number="spec.local"></label>
<label v-if="spec.local||spec.outputs?.length">Pembagi lokal 1:N<input type="number" min="1" v-model.number="spec.fan"></label></template>
<label>Rugi tambahan (dB)<input type="number" min="0" step="any" v-model.number="spec.loss"></label></div>
<p v-if="spec.local">1 · Lokal {{spec.local}}%　 2 · Lanjutan {{+(100-spec.local).toFixed(2)}}%</p>
<div v-if="picked.kind==='ODP'" class="split">
<button :disabled="spec.outputs?.length>=64" @click="addOutput">+ Output kustom</button> <b v-if="spec.outputs?.length">Total {{sumOutputs}}%</b>
<div class="out" v-for="(o,i) in spec.outputs" :key="i">
<label>Port<input type="number" min="1" max="64" v-model.number="o.port"></label><label>Label<input maxlength="50" v-model="o.label"></label><label>Daya (%)<input type="number" step=".01" v-model.number="o.percent"></label>
<label>Tujuan<select v-model="o.target"><option :value="null">Cadangan</option><option :value="0">Lokal</option><option v-for="c in children" :key="c.id" :value="c.id">{{name(c)}}</option></select></label><button @click="removeOutput(Number(i))" aria-label="Hapus output">×</button></div></div>
<div class="save-opts"><button class="primary" :disabled="busy||(spec.outputs?.length>0&&sumOutputs!==100)" @click="saveOptics">Simpan optik</button> <span role="status">{{notice}}</span></div>
</div>
</section></component>
<footer class="dialog-foot"><button type="button" @click="dlg?.close()">Tutup</button><button v-if="!picked.legacy_id||picked.parent_id" type="button" class="primary" @click="edit(picked)">{{picked.legacy_id?'Edit kabel pelanggan':'Edit titik / jalur'}}</button></footer></div></dialog></main></template>
<style scoped>
.gis{display:grid;gap:7px;color:#172b3a;min-width:0}.gis>header,.editor>header,dialog header{display:flex;align-items:center;justify-content:space-between;gap:8px}.gis h1{font-size:1.1rem;margin:0}.gis h2,dialog h2{font-size:.95rem;margin:0}.gis small{font-size:.75rem;color:#526675}.bar{display:flex;align-items:center;flex-wrap:wrap;gap:5px}.gis button{font:inherit;font-size:.76rem;min-height:34px;padding:5px 9px;background:#fff;color:#172b3a;border:1px solid #b8c7d1;border-radius:5px;cursor:pointer}.gis button:focus-visible,.gis input:focus-visible,.gis select:focus-visible{outline:3px solid #0b7285;outline-offset:2px}.gis button:disabled{opacity:.5}.gis .primary{background:#075985;color:white}.box{position:relative;min-height:380px}.map{height:72vh;min-height:380px;border:1px solid #cbd5df;border-radius:7px;background:#e9f0f2;z-index:0}.search,.layers,.editor,.basemaps{position:absolute;z-index:500;background:#fffffff5;border:1px solid #c6d2da;border-radius:7px;box-shadow:0 2px 12px #102a3a24}.search{z-index:650;top:9px;left:48px;width:min(310px,calc(100% - 58px));padding:8px}.search label,.editor label{display:block;font-size:.76rem;font-weight:650;margin:4px 0}.search input,.editor input,.editor select{box-sizing:border-box;width:100%;min-height:34px;padding:5px;font:inherit;font-size:.8rem}.results{max-height:160px;overflow:auto;background:white}.results small,.results button{display:block;padding:5px}.results button{text-align:left;width:100%}.basemaps{top:108px;left:9px;padding:5px;display:flex;flex-wrap:wrap;gap:4px}.layers{right:8px;bottom:8px;padding:6px 8px;display:grid;grid-template-columns:1fr 1fr;gap:2px}.layers legend{font-size:.77rem;font-weight:700}.layers label{display:flex;align-items:center;gap:4px;min-height:24px;font-size:.7rem}.layers input{width:15px;height:15px;accent-color:#075985}.editor{bottom:8px;left:8px;max-width:330px;width:calc(100% - 16px);max-height:calc(100% - 145px);overflow:auto;padding:9px}.coords{display:grid;grid-template-columns:1fr 1fr;gap:6px}.route{border-top:1px solid #d9e2e7;margin-top:8px;padding-top:7px;display:grid;gap:5px}.end{justify-content:flex-end}.gis>p{margin:0;min-height:1.1em;font-size:.8rem}dialog{width:100%;max-width:min(560px,calc(100vw - 20px));max-height:82vh;overflow:auto;border:0;border-radius:9px;padding:14px;color:#172b3a;box-shadow:0 12px 45px #102a3a55}dialog::backdrop{background:#0d1c2880}dialog header{border-bottom:1px solid #d9e2e7;padding-bottom:8px}dialog dl{display:grid;grid-template-columns:120px 1fr;gap:6px 10px}dialog dt{font-size:.78rem;color:#526675}dialog dd{font-size:.82rem;margin:0;overflow-wrap:anywhere}dialog h3{font-size:.88rem}dialog li{font-size:.8rem;padding:4px 0}dialog footer{text-align:right}@media(max-width:650px){.gis>header{align-items:flex-start;flex-direction:column}.bar{position:static;width:auto}.map{height:64vh;min-height:360px}.basemaps{top:108px}.layers{grid-template-columns:1fr 1fr}.editor{max-height:calc(100% - 145px)}dialog dl{grid-template-columns:95px 1fr}}
.optics{background:#f0f7f7;border-radius:8px;padding:12px;font-size:13px}.optics p{margin:6px 0}.optics label{display:grid;gap:4px;margin:8px 0}.optics input,.optics select{width:100%;min-width:0;padding:6px}.gis dialog .coords{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.gis dialog{overflow-wrap:anywhere}.gis dialog ul{list-style:none;padding:0}.gis dialog li{border-bottom:1px solid #e2e8f0}.gis dialog li button{border:0;color:#075985}.gis dialog footer{position:sticky;bottom:0;background:white;padding:6px 0}.legend,.legend span{display:flex;align-items:center;flex-wrap:wrap;gap:6px}.legend{justify-content:center;gap:14px;font-size:12px}.legend i{width:10px;height:10px;border-radius:3px}.gis .editor{z-index:710}.gis .editor .bar,.gis>header .bar{position:static;height:auto;min-height:0;padding:0;box-shadow:none;border:none}.gis .editor{max-height:calc(100% - 18px);overflow:auto}@media(max-width:650px){.gis .editor{top:auto;bottom:0;max-height:46%;width:calc(100% - 18px)}.legend{gap:8px}}.two{display:grid;grid-template-columns:minmax(0,7fr) minmax(0,5fr);gap:12px}.nodes{max-height:72vh;overflow:auto;border:1px solid #d3dfe4;border-radius:8px;background:white}.nodes header,.counts,.counts span{display:flex;justify-content:space-between;align-items:center;gap:8px}.nodes header{padding:8px 12px;border-bottom:1px solid #d3dfe4}.nodes table{width:100%;min-width:0;font-size:12px}.nodes td,.nodes th{padding:7px;text-align:left;white-space:normal}.nodes td button{padding:0;min-height:22px;border:none;color:#075985;font-weight:650;text-align:left}.nodes small{display:block}.counts span{flex:1;padding:9px;background:white;border:1px solid #d3dfe4;border-radius:6px;font-size:13px}.counts b{font-size:18px}.out{display:grid;grid-template-columns:55px 1fr 76px 1.3fr 32px;align-items:center;gap:5px}.split{margin:8px 0}.out label{min-width:0}.gis .out input,.gis .out select{box-sizing:border-box}.gis .box{min-width:0}.gis .layers{max-height:32%;overflow:auto}@media(max-width:1050px){.two{grid-template-columns:minmax(0,1fr)}.counts{display:grid;grid-template-columns:1fr 1fr}.nodes{max-height:390px}}@media(max-width:580px){.out{grid-template-columns:55px 1fr 75px}.out label:nth-child(4){grid-column:span 2}.gis .nodes table{min-width:0}}
.gis dialog{max-height:92dvh;max-width:min(1180px,calc(100vw - 24px));padding:0;border-radius:10px;background:#f6f8fa}
.gis dialog header,.gis dialog footer{padding:12px 16px;background:white}
.gis dialog header button{width:32px;font-size:20px;line-height:1}
.reading,.facts{display:grid;gap:12px;margin:14px;grid-template-columns:repeat(4,minmax(0,1fr))}
.reading{background:white;border:1px solid #dae3e8;border-radius:7px;gap:0}
.reading>div{padding:12px;border-right:1px solid #e1e7eb}.reading b{color:#095b71}
.facts{grid-template-columns:1fr 1.25fr;align-items:start}
.facts>dl,.gis .facts>.optics{background:white;border:1px solid #dce4e9;border-radius:7px;padding:14px;margin:0}
.gis dialog h3,.gis dialog ul{margin:10px 16px}
@media(max-width:800px){.facts{grid-template-columns:minmax(0,1fr)}.reading{grid-template-columns:1fr 1fr}.reading,.facts{margin:8px}}
.gis details.layers{display:block;max-height:48%}.layers summary{font-weight:600;padding:5px}.gis .layers label{margin:5px;display:flex;gap:6px;align-items:center}.gis .layers input{width:auto}.gis .search label{margin:0 0 4px}.gis dialog header button{padding:4px}.gis dialog header{position:sticky;top:0;z-index:5;padding:10px 16px}.gis dialog footer{border-top:1px solid #dce5e8;z-index:3}.gis dialog header button{border:none;font-size:22px}.gis dialog{overscroll-behavior:contain}
.gis .box{padding:0;border:0}.gis>header{background:transparent;border:0;padding:0 0 6px}
.gis .nodes table{margin:0}.gis .nodes header{position:sticky;top:0;z-index:2;background:white}
.gis .nodes header b{font-size:14px}.gis .nodes tr:hover{background:#f3f8fa}
.gis .nodes th{top:37px}.gis .nodes td button{padding:0}.gis .map{height:calc(100dvh - 228px)}.gis .nodes{max-height:calc(100dvh - 228px)}
.gis .two{grid-template-columns:minmax(0,1.85fr) minmax(320px,1fr)}
.gis .counts{display:grid;grid-template-columns:repeat(4,1fr);background:white;border:1px solid var(--l);border-radius:8px;padding:10px 0;margin-bottom:4px}
.gis .counts span{border:0;border-radius:0;border-right:1px solid var(--l);padding:0 16px;color:#526675}.gis .counts b{color:#163947}
.gis .basemaps button[aria-pressed=true]{background:#e4f4f5;color:#075b6c}
.gis .node-dialog{width:min(1110px,calc(100vw - 22px));max-height:92dvh;scrollbar-width:thin}
.node-dialog .node-kind{font-weight:600;color:var(--t);background:#edf6f7;padding:3px 7px;border-radius:5px}
.node-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.42fr);padding:14px;gap:12px;align-items:start}
.node-layout .facts{margin:0;grid-template-columns:minmax(0,1fr)}
.node-dialog .facts section{margin:0;background:white;border:1px solid var(--l);border-radius:9px}
.node-dialog .facts h3{display:flex;align-items:center;gap:7px;margin:0 0 10px;border-bottom:1px solid #e6ecf0;padding-bottom:9px}
.node-dialog h3 svg,.dialog-head>svg{color:var(--t)}
.node-dialog dl{margin:4px 0;grid-template-columns:36% minmax(0,1fr);gap:7px}
.node-dialog dd{text-align:right;font-weight:550}
.node-dialog .budget{margin:12px 0}.gis .node-dialog footer{padding:9px 15px}
.node-dialog .ports .switcher{display:flex;margin:0 0 12px}
.node-dialog .switcher button{display:flex;justify-content:center;align-items:center;gap:6px;flex:1;color:#465c6c}
.node-dialog .outlet{display:grid;align-items:center;grid-template-columns:44px minmax(0,1fr) auto 16px;gap:10px}
.gis .node-dialog .outlet{width:100%;padding:8px;text-align:left;border-radius:0;border:0;border-top:1px solid #e6edf0;font-size:13px}
.node-dialog .outlet.key{background:#f2f6f8;font-size:12px;color:#536876;font-weight:600;border:0}
.node-dialog .outlet b{color:#06627b}.node-dialog .outlet:hover:not(.key){background:#f3f9fa}
.gis .setup{background:white;padding:0}.gis .setup label{margin:3px 0}.setup .split{padding:9px 0;border-block:1px solid #e4eaee}
.setup .out{align-items:end;margin:6px 0}.save-opts{display:flex;align-items:center;gap:8px;flex-direction:row-reverse}
.point-path{background:white;border:1px solid var(--l);margin:12px 14px;border-radius:8px}
.point-path summary{padding:11px 14px;color:var(--t);font-weight:600}
@media(max-width:1050px){.gis .two{grid-template-columns:minmax(0,1fr)}.gis .nodes{max-height:370px}.gis .map{height:60vh}}
@media(max-width:830px){.node-layout{grid-template-columns:minmax(0,1fr);padding:8px}.gis .node-dialog .outlet{gap:5px;grid-template-columns:32px minmax(0,1fr) auto 14px;font-size:12px;padding:8px 2px}.node-dialog .switcher button{padding:4px}.node-dialog .switcher svg{display:none}.gis .counts{grid-template-columns:1fr 1fr}.gis .counts span{padding:0 10px}.gis .node-dialog .ports{padding:9px}.node-dialog .outlet b{overflow-wrap:anywhere}}

.gis .ports .switcher button{border:0;background:transparent;box-shadow:none;color:#486074}
.gis .ports .switcher button[aria-pressed=true]{background:#086377;color:white}
.gis .node-dialog .outlet{grid-template-columns:40px minmax(0,1fr) 94px 15px}
.outlet span:nth-child(3){text-align:right}.node-dialog .outlet svg{color:#677f8d}
.gis .node-dialog .outlet.key{border:none}
.gis .search input[type=search]{padding-left:32px}
@media(max-width:520px){.gis .node-dialog .outlet{grid-template-columns:30px minmax(0,1fr) 82px 14px}.gis .node-dialog .setup input,.gis .node-dialog .setup select{padding-inline:5px}.gis .setup .out{grid-template-columns:50px minmax(0,1fr) 68px}}

/* UX polish layer */
.gis-toast{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 12px;border-radius:8px;background:#edf9f5;border:1px solid #b6e3d5;color:#0b5d4b;font-size:.82rem}
.gis-toast .toast-close,.gis .icon-btn{display:grid;place-items:center;width:30px;height:30px;min-height:30px;padding:0;border:0;background:transparent;color:inherit;border-radius:6px}
.gis-toast .toast-close:hover,.gis .icon-btn:hover{background:#00000010}
.gis .basemaps{top:9px;right:9px;left:auto}
.gis .editor{box-shadow:0 10px 30px #0d253830;border-radius:10px;padding:12px}
.gis .editor>header{border-bottom:1px solid #e4ecef;padding-bottom:8px;margin-bottom:6px}
.gis .editor button[aria-pressed=true]{background:#e4f4f5;color:#075b6c;border-color:#0b7285}
.gis .editor-footer{margin-top:10px;padding-top:10px;border-top:1px solid #e4ecef}
.gis .nodes header{flex-wrap:wrap;gap:6px}
.gis .infra-search{min-height:30px;padding:4px 8px;border:1px solid #c6d2da;border-radius:6px;font-size:.78rem;width:min(170px,100%)}
.gis .node-dialog header .dialog-close{display:grid;place-items:center;width:34px;height:34px;min-height:34px;padding:0;border-radius:7px;font-size:inherit}
.gis .node-dialog header .dialog-close:hover{background:#eef3f6}
.gis .node-dialog .facts section,.gis .node-dialog .ports{padding:14px;background:#fff;border:1px solid #dce4e9;border-radius:9px}
.gis .node-dialog .reading>div:last-child{border-right:0}
.gis .node-dialog .dialog-foot{display:flex;justify-content:flex-end;gap:8px;padding:10px 16px}
.gis .node-dialog .save-opts{flex-direction:row;justify-content:space-between;margin-top:10px;padding-top:10px;border-top:1px solid #e6ecf0}
@media(max-width:650px){.gis .basemaps{top:auto;bottom:48px;left:9px;right:auto}}
</style>
