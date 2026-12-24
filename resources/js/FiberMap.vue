<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import * as L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { point, type TopologyDraft, type LinkDraft } from './topology';

type XY = [number, number];
const props = defineProps<{
    document: TopologyDraft; selected: string | null; disabled: boolean; editable: boolean;
    link: string | null; selectable: boolean;
}>();
const emit = defineEmits<{
    select: [id: string]; link: [id: string]; route: [id: string, points: XY[]];
    locate: [id: string, position: XY];
}>();
const home: L.LatLngTuple = [-6.96911,111.41308];
const host = ref<HTMLElement>();
const layer = ref<'Hybrid'|'Jalan'|'Satelit'>('Hybrid');
const failed = ref(false);
const tool = ref<'browse'|'place'|'route'>('browse');
const locations = computed(() => new Map(props.document.enclosures.map(e => [e.id,e])));
const nodes = computed(() => new Map(props.document.nodes.map(n => [n.id,n.enclosure_id])));
const chosen = computed(() => locations.value.get(props.selected ?? ''));
const cable = computed(() => props.document.links.find(l => l.id === props.link));
const asLatLng = ([x,y]: XY): L.LatLngTuple => [y,x];
const asXY = (p: L.LatLng): XY => [+p.wrap().lng.toFixed(7),+p.lat.toFixed(7)];
function path(link: LinkDraft): XY[] {
    if (link.geometry) {
        const coords = link.geometry.coordinates;
        return coords.length >= 2 && coords.every(([x,y]) => typeof x==='number' && typeof y==='number' && Math.abs(x)<=180 && Math.abs(y)<=90) ? coords as XY[] : [];
    }
    const a=nodes.value.get(link.from), b=nodes.value.get(link.to);
    const start = locations.value.get(a ?? ''), end = locations.value.get(b ?? '');
    const first=start && point(start), last=end && point(end);
    return a!==b && first && last ? [first,last] : [];
}
const points = computed(() => cable.value ? path(cable.value) : []);
const distance = computed(() => Math.round(points.value.slice(1).reduce((sum,p,i) =>
    sum + L.latLng(asLatLng(points.value[i])).distanceTo(asLatLng(p)),0)));
const canEdit = computed(() => props.editable && props.selectable && !props.disabled);
let map: L.Map | undefined;
let observer: ResizeObserver | undefined;
const tiles = L.layerGroup(), features = L.layerGroup();
function basemap() {
    tiles.clearLayers();
    failed.value=false;
    function add(url:string, attribution:string, zoom:number) {
        const tile=L.tileLayer(url,{maxNativeZoom:zoom,maxZoom:21,attribution,referrerPolicy:'strict-origin-when-cross-origin'});
        tile.on('tileerror',()=>{ if(tiles.hasLayer(tile)) failed.value=true; });
        tiles.addLayer(tile);
    }
    const esri='https://server.arcgisonline.com/ArcGIS/rest/services/';
    const grid='/MapServer/tile/{z}/{y}/{x}';
    if(layer.value==='Jalan') {
        add('https://tile.openstreetmap.org/{z}/{x}/{y}.png','© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',19);
    } else {
        add(esri+'World_Imagery'+grid,'Esri, Vantor, Earthstar Geographics, GIS User Community',19);
        if(layer.value==='Hybrid') {
            add(esri+'Reference/World_Transportation'+grid,'Esri, HERE, Garmin',18);
            add(esri+'Reference/World_Boundaries_and_Places'+grid,'Esri, HERE, Garmin',18);
        }
    }
}
function fit() {
    const extent = L.latLngBounds([]);
    for(const row of locations.value.values()) { const p=point(row); if(p) extent.extend(asLatLng(p)); }
    for(const item of props.document.links) path(item).forEach(p=>extent.extend(asLatLng(p)));
    if(extent.isValid()) map?.fitBounds(extent,{padding:[38,38],maxZoom:18});
    else map?.setView(home,16);
}
function focus(id:string) {
    const row=locations.value.get(id);
    const p=row && point(row);
    if(p) map?.panTo(asLatLng(p));
}
defineExpose({focus});
function update(coords:XY[]) {
    if(!canEdit.value || tool.value!=='route' || !cable.value || coords.length>64 || coords.length<2) return;
    emit('route',cable.value.id,coords);
}
function remove(index:number) {
    if(index>0 && index<points.value.length-1) update(points.value.filter((_,i)=>index!==i));
}
function insert(position:L.LatLng, nearest:boolean) {
    if(!map || points.value.length<2) return;
    const coords=points.value.slice();
    let index=coords.length-1, min=Infinity;
    if(nearest) {
        const project=(p:XY)=>map!.latLngToLayerPoint(asLatLng(p));
        const target=map.latLngToLayerPoint(position);
        for(let i=1;i<coords.length;i++){
            const d=L.LineUtil.pointToSegmentDistance(target,project(coords[i-1]),project(coords[i]));
            if(d<min) { min=d; index=i; }
        }
    }
    coords.splice(index,0,asXY(position));
    update(coords);
}
function click(position:L.LatLng) {
    if(!canEdit.value) return;
    if(tool.value==='route') insert(position,false);
    else if(tool.value==='place' && chosen.value){
        emit('locate',chosen.value.id,asXY(position));
        tool.value='browse';
    }
}
function draw() {
    if(!map) return;
    features.clearLayers();
    const editing = tool.value==='route' && canEdit.value;
    for(const item of props.document.links){
        const coords=path(item);
        if(coords.length<2) continue;
        const active=item.id===props.link;
        const line=L.polyline(coords.map(asLatLng),{
            color:active?'#ffb01f':'#1dd9fe',weight:active?5:3,opacity:editing && !active ? 0.4 : 1,
            dashArray:item.geometry?'':'7 6',bubblingMouseEvents:false,
            interactive:props.selectable && !props.disabled && (tool.value==='browse' || editing && active)
        }).addTo(features);
        line.on('click',ev=>editing ? insert(ev.latlng,true) : emit('link',item.id));
    }
    for(const e of locations.value.values()){
        const p=point(e);
        if(!p) continue;
        const label={olt:'OLT',odc:'C',odp:'P',joint:'J',customer:'●'}[e.kind];
        const selected=e.id===props.selected;
        const icon=L.divIcon({className:'fiber-pin pin-'+e.kind+(selected?' chosen':''),html:label,iconSize:[27,27]});
        const enabled=props.selectable && !props.disabled && tool.value==='browse';
        const marker=L.marker(asLatLng(p),{icon,title:e.label,interactive:enabled,keyboard:enabled,zIndexOffset:selected?500:0}).addTo(features);
        const name=document.createElement('span');
        name.textContent=e.label;
        marker.bindTooltip(name,{permanent:selected || e.kind==='odc' || e.kind==='odp',direction:'top',offset:[0,-12]});
        marker.on('click',()=>emit('select',e.id));
    }
    if(editing) points.value.slice(1,-1).forEach((p,i)=>{
        const marker=L.marker(asLatLng(p),{draggable:true,zIndexOffset:900,title:'Geser titik atau klik untuk menghapus',
            icon:L.divIcon({className:'fiber-bend',iconSize:[18,18]})}).addTo(features);
        marker.on('dragend',()=>{
            const coords=points.value.slice(); coords[i+1]=asXY(marker.getLatLng()); update(coords);
        });
        marker.on('click',()=>remove(i+1));
    });
}
watch(layer,basemap);
watch([()=>props.selected,()=>props.link,canEdit],()=>{ tool.value='browse'; });
watch([()=>props.document,()=>props.selected,()=>props.link,()=>props.disabled,tool],draw,{deep:true});
onMounted(()=>{
    if(!host.value) return;
    map=L.map(host.value,{minZoom:3,maxZoom:21,scrollWheelZoom:false,attributionControl:true}).setView(home,16);
    map.attributionControl.setPrefix(false);
    tiles.addTo(map); features.addTo(map);
    basemap(); draw();
    map.on('click',ev=>click(ev.latlng));
    observer=new ResizeObserver(()=>map?.invalidateSize({pan:false}));
    observer.observe(host.value);
});
onBeforeUnmount(()=>{observer?.disconnect(); map?.remove(); map=undefined;});
</script>
<template>
    <div class="fiber-map" :class="{drawing:tool!=='browse'}">
        <div class="fiber-tools">
            <select v-model="layer" aria-label="Lapisan peta"><option>Hybrid</option><option>Jalan</option><option>Satelit</option></select>
            <button type="button" class="secondary-button" @click="map?.setView(home,16)">Alun-Alun</button>
            <button v-if="locations.size" type="button" class="secondary-button" @click="fit">Semua titik</button>
            <button v-if="editable && chosen" type="button" class="secondary-button" :disabled="!canEdit" :aria-pressed="tool==='place'" @click="tool=tool==='place'?'browse':'place'">Atur lokasi</button>
            <button v-if="editable && cable" type="button" class="secondary-button" :disabled="!canEdit || !points.length" :aria-pressed="tool==='route'" @click="tool=tool==='route'?'browse':'route'">{{tool==='route'?'Selesai':'Gambar jalur'}}</button>
        </div>
        <div ref="host" class="fiber-canvas" aria-label="Peta jaringan Blora"></div>
        <div v-if="failed" class="tile-failure" role="status">Sebagian peta gagal dimuat. <button type="button" class="secondary-button" @click="basemap">Coba lagi</button></div>
        <div v-if="tool==='route'" class="fiber-tools" role="status">
            <span>{{points.length>=64?'Batas 64 titik':'Klik peta untuk menekuk jalur. Geser titik atau klik untuk menghapus.'}}</span>
            <button type="button" class="secondary-button" :disabled="points.length<=2" @click="remove(points.length-2)">Hapus terakhir</button>
        </div>
        <p v-else-if="tool==='place'" role="status">Klik posisi {{chosen?.label}} pada peta.</p>
        <p v-else-if="editable && cable && !points.length">Lengkapi koordinat kedua ujung atau periksa titik jalur.</p>
        <p v-if="cable && points.length">{{cable.geometry?'Rute':'Garis langsung'}} ≈ {{distance}} m · Kabel fisik {{typeof cable.physical_length_m==='number'?cable.physical_length_m+' m':'belum diukur'}}</p>
    </div>
</template>
<style>
.fiber-map { min-width:0; background:var(--surface); }
.fiber-tools { display:flex; flex-wrap:wrap; align-items:center; gap:6px; padding:8px; font-size:12px; }
.fiber-tools span { flex:1 1 200px; }
.fiber-map>p,.tile-failure { font-size:12px; color:var(--sub); padding:6px 10px; }
.fiber-canvas { overflow:hidden; height:clamp(375px,57vh,760px); isolation:isolate; background:#cfd9df; }
.drawing .fiber-canvas { cursor:crosshair; }
.fiber-canvas .leaflet-control-attribution { font-size:10px; max-width:100%; white-space:normal; }
.fiber-canvas .leaflet-control-attribution a { color:#124480; }
.fiber-pin,.fiber-bend { display:grid; place-items:center; background:#1752cb; border:2px solid white; border-radius:7px; box-shadow:0 1px 5px #06183b99; color:white; font:bold 11px system-ui; }
.fiber-pin.chosen { outline:3px solid #ffc049; }
.pin-olt { background:#18223a; }
.pin-odp { background:#067a68; }
.pin-customer { border-radius:50%; background:#573da8; }
.pin-joint { background:#874010; }
.fiber-bend { background:#ffbd25; border-radius:50%; border:3px solid #132345; }
.fiber-canvas .leaflet-tooltip { color:#17243a; font:600 12px system-ui; padding:3px 6px; }
</style>
