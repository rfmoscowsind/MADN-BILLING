<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { enclosureLabels, nodeLabels, nodePorts, point, type TopologyDraft, type TopologyService, type TopologyNode } from './topology';

import FiberMap from './FiberMap.vue';
import FiberClient from './FiberClient.vue';
const props = withDefaults(defineProps<{ document: TopologyDraft; selected: string | null; selectedComponent?: string | null; disabled?: boolean; editable?: boolean; link?: string | null; services?: TopologyService[];
    observation?: {organization:{id:number; permissions:string[]}; id:string; version:number} | null;
 selectable?: boolean }>(), { selectable: true });
const emit = defineEmits<{ select: [id: string]; component: [id: string]; link: [id:string]; locate: [id:string,position:[number,number]]; route: [id:string,coords:[number,number][]] }>();
const view = ref<'coordinates' | 'connections'>('coordinates');
const collapsed = ref<Set<string>>(new Set());
type ConnectionRow = { node: TopologyNode; depth: number; ancestors: string[]; parent: string | null; port: string | null; rooted: boolean; children: number };
const connections = computed(() => {
    const byId = new Map(props.document.nodes.map(node => [node.id, node]));
    const outgoing = new Map<string, typeof props.document.links>();
    for (const link of props.document.links) {
        if (!byId.has(link.from) || !byId.has(link.to)) continue;
        const links = outgoing.get(link.from) ?? []; links.push(link); outgoing.set(link.from, links);
    }
    const seen = new Set<string>(); const rows: ConnectionRow[] = [];
    function visit(id: string, ancestors: string[], parent: string | null, port: string | null, rooted: boolean): void {
        const node = byId.get(id);
        if (!node || seen.has(id)) return;
        seen.add(id);
        const links = outgoing.get(id) ?? [];
        rows.push({ node, depth: ancestors.length, ancestors, parent, port, rooted, children: links.filter(link => link.to !== id).length });
        for (const link of links) visit(link.to, [...ancestors, id], id, link.port, rooted);
    }
    visit(props.document.root, [], null, null, true);
    const disconnected = props.document.nodes.length - seen.size;
    for (const node of props.document.nodes) visit(node.id, [], null, null, false);
    return { rows, disconnected };
});
const visibleConnections = computed(() => connections.value.rows.filter(row => !row.ancestors.some(id => collapsed.value.has(id))));
function toggleConnection(id: string): void {
    const next = new Set(collapsed.value);
    if (next.has(id)) next.delete(id); else next.add(id);
    collapsed.value = next;
}
function enclosureName(id: string): string { return props.document.enclosures.find(row => row.id === id)?.label ?? id; }
function componentName(id: string): string { return props.document.nodes.find(row => row.id === id)?.label ?? id; }
function connectedOutputs(node: TopologyNode): number { return new Set(props.document.links.filter(link => link.from === node.id && nodePorts(node).includes(link.port)).map(link => link.port)).size; }
function portCount(node: TopologyNode, state: 'reserved' | 'faulty'): number { return (node.outputs ?? []).filter(output => output.state === state).length; }
function mappedService(id: string): string | null { return props.document.assignments.find(row => row.terminal === id)?.subscription_id ?? null; }

const canSelect = computed(()=>!props.disabled && props.selectable);
const map = ref<InstanceType<typeof FiberMap>>();
const query = ref('');
const places = computed(()=>props.document.enclosures.filter(e=>
    [e.label,e.kind,e.id].join(' ').toLowerCase().includes(query.value.trim().toLowerCase())));
const place = computed(()=>props.document.enclosures.find(e=>e.id===props.selected));
const components = computed(()=>props.document.nodes.filter(n=>n.enclosure_id===place.value?.id));
const localLinks = computed(()=>props.document.links.filter(link=>components.value.some(n=>n.id===link.from || n.id===link.to)));
const side = ref(true);
watch(()=>props.selected,()=>{side.value=true;});
const inspector=ref<HTMLElement>();
function revealClient(id:string) {
    if(locationsKind(id)!=='customer' || !window.matchMedia('(max-width:960px)').matches) return;
    void nextTick(()=>inspector.value?.scrollIntoView({block:'nearest'}));
}
function locationsKind(id:string) { return props.document.enclosures.find(e=>e.id===id)?.kind; }
function select(id:string) {
    if(!canSelect.value) return;
    side.value=true; query.value='';
    emit('select',id);
    map.value?.focus(id); revealClient(id);
}
function go(id:string) {
    const node=props.document.nodes.find(n=>n.id===id);
    if(!canSelect.value || !node) return;
    side.value=true;
    emit('component',id);
    map.value?.focus(node.enclosure_id); revealClient(node.enclosure_id);
}
function target(id:string,port:string) {
    return props.document.links.find(l=>l.from===id && l.port===port)?.to;
}
function portLabel(node:TopologyNode,port:string) {
    const id=target(node.id,port);
    if(id) return componentName(id);
    const state=node.outputs?.find(o=>o.port===port)?.state;
    return state==='reserved'?'Cadangan':state==='faulty'?'Rusak':'Kosong';
}
const statusLabels: Record<string,string> = {
    pending_installation:'Menunggu pemasangan', active:'Aktif', suspended:'Ditangguhkan',
    cancelled:'Dibatalkan', terminated:'Berakhir',
};
function serviceStatus(id:string) {
    const state=service(id)?.status;
    return state ? statusLabels[state] ?? state : 'Draft';
}
function service(id:string) {
    return props.services?.find(s=>s.subscription_id===mappedService(id));
}
</script>
<template>
    <section class="topology-map" aria-label="Peta dan diagram">
        <div v-if="document.nodes.length" class="fiber-tools">
            <button class="secondary-button" type="button" :aria-pressed="view==='coordinates'" @click="view='coordinates'">Peta</button>
            <button class="secondary-button" type="button" :aria-pressed="view==='connections'" @click="view='connections'">Diagram</button>
            <template v-if="selectable && document.enclosures.length">
                <button type="button" class="secondary-button" :aria-pressed="side" @click="side=!side">Perangkat · {{document.enclosures.length}}</button>

            </template>
        </div>
        <div class="geo-layout" :class="{split:side && selectable && document.enclosures.length}">
            <FiberMap v-if="view==='coordinates'" ref="map" :document="document" :selected="selected"
                :disabled="!!disabled" :editable="!!editable" :selectable="selectable" :link="link ?? null"
                @select="select" @link="id=>{side=true; emit('link',id)}"
                @locate="(id,xy)=>emit('locate',id,xy)" @route="(id,coords)=>emit('route',id,coords)" />
        <section v-else class="connection-tree" aria-label="Pohon sambungan komponen">
            <div class="connection-heading"><p>{{ connections.rows.length }} komponen</p><button type="button" class="secondary-button" :disabled="disabled || !collapsed.size" @click="collapsed = new Set()">Buka semua cabang</button></div>
            <p v-if="connections.disconnected" class="connection-warning">{{ connections.disconnected }} komponen belum memiliki jalur dari PON. Sambungkan komponen tersebut sebelum menyimpan.</p>
            <ol class="connection-list">
                <li v-for="row in visibleConnections" :key="row.node.id" :style="{ '--depth': Math.min(row.depth, 8) }" :class="{ 'connection-unrooted': !row.rooted }">
                    <div class="connection-row" :class="{ selected: selectedComponent === row.node.id }">
                        <button v-if="row.children" type="button" class="secondary-button connection-toggle" :disabled="disabled" :aria-expanded="!collapsed.has(row.node.id)" :aria-label="(collapsed.has(row.node.id) ? 'Buka cabang ' : 'Lipat cabang ') + row.node.label" @click="toggleConnection(row.node.id)">{{ collapsed.has(row.node.id) ? '+' : '−' }}</button><span v-else class="connection-leaf" aria-hidden="true">·</span>
                        <button type="button" class="connection-node" :disabled="!canSelect" :aria-pressed="selectedComponent === row.node.id" :aria-label="'Pilih komponen ' + row.node.label + ' · ' + row.node.id" @click="go(row.node.id)"><strong>{{ row.node.label }}</strong><span>{{ nodeLabels[row.node.kind] }} · {{ row.node.id }} · {{ enclosureName(row.node.enclosure_id) }}</span><small v-if="row.parent">{{ componentName(row.parent) }} / {{ row.port }} → input<span v-if="row.depth > 8"> · tingkat {{ row.depth }}</span></small><small v-else>{{ row.rooted ? 'Awal PON' : 'Belum tersambung ke PON' }}</small></button>
                        <div class="connection-capacity"><template v-if="row.node.kind !== 'terminal'"><strong>{{ connectedOutputs(row.node) }} / {{ nodePorts(row.node).length }}</strong><span>output terhubung</span><small v-if="row.node.kind === 'splitter'">{{ row.node.splitter_type === 'fbt' ? 'FBT · ' + (row.node.outputs ?? []).map(output => output.ratio_percent ?? '?').join(':') : 'PLC 1:' + nodePorts(row.node).length }}</small><small v-if="row.node.kind === 'splitter' && (portCount(row.node, 'reserved') || portCount(row.node, 'faulty'))">{{ portCount(row.node, 'reserved') }} cadangan · {{ portCount(row.node, 'faulty') }} rusak</small></template><template v-else><strong>{{ mappedService(row.node.id) ? 'Dipetakan' : 'Belum dipetakan' }}</strong><small v-if="mappedService(row.node.id)">{{ mappedService(row.node.id) }}</small></template></div>
                    </div>
                </li>
            </ol>
        </section>

            <aside v-if="side && selectable && document.enclosures.length" ref="inspector" class="inspector" aria-label="Detail perangkat">
                <input v-model="query" type="search" aria-label="Cari perangkat" placeholder="Cari perangkat atau klien">
                <select :value="selected" aria-label="Pilih perangkat" :disabled="!canSelect" @change="select(($event.target as HTMLSelectElement).value)">
                    <option value="" disabled>{{places.length?'Pilih perangkat':'Tidak ditemukan'}}</option>
                    <option v-for="e in places" :key="e.id" :value="e.id">{{e.label}}{{point(e)?'':' · tanpa koordinat'}}</option>
                </select>
                <template v-if="place">
                    <div class="place"><strong>{{enclosureLabels[place.kind]}}</strong></div>
                    <small>{{point(place)?.reverse().join(', ') ?? 'Belum ada koordinat'}}</small>
                    <article v-for="node in components" :key="node.id" :class="{active:node.id===selectedComponent}">
                        <button class="node-name" type="button" :disabled="!canSelect" @click="go(node.id)">{{node.label}}</button>
                        <template v-if="node.kind!=='terminal'">
                            <p>{{node.kind==='root'?'PON':node.splitter_type==='fbt'?'FBT':'PLC 1:'+nodePorts(node).length}} · {{connectedOutputs(node)}}/{{nodePorts(node).length}} terhubung</p>
                            <div class="ports">
                                <button v-for="port in nodePorts(node)" :key="port" type="button" class="secondary-button"
                                    :disabled="!canSelect || !target(node.id,port)" @click="go(target(node.id,port)!)">
                                    <strong>{{port}} <template v-if="node.splitter_type==='fbt'">{{node.outputs?.find(o=>o.port===port)?.ratio_percent}}%</template></strong>
                                    {{portLabel(node,port)}}
                                </button>
                            </div>
                        </template>
                        <template v-else-if="mappedService(node.id)">
                            <p>{{service(node.id)?.product_name ?? 'Layanan'}} · {{serviceStatus(node.id)}}</p>
                            <small>{{mappedService(node.id)}}</small>
                            <FiberClient v-if="observation && service(node.id)" :key="node.id" :context="observation" :terminal="node.id" :subscription="mappedService(node.id)!" />
                        </template>
                        <p v-else>Belum dipetakan</p>
                    </article>
                    <label v-if="localLinks.length">Jalur kabel
                        <select aria-label="Jalur kabel" :value="link" :disabled="!canSelect" @change="emit('link',($event.target as HTMLSelectElement).value)">
                            <option v-for="l in localLinks" :key="l.id" :value="l.id">{{componentName(l.from)}} / {{l.port}} → {{componentName(l.to)}}</option>
                        </select>
                    </label>
                </template>
            </aside>
        </div>
    </section>
</template>
<style scoped>
.topology-map { border:1px solid var(--line); border-radius:9px; background:var(--surface); margin:12px 0; overflow:hidden; }
.geo-layout { display:grid; grid-template-columns:minmax(0,1fr); border-top:1px solid var(--line); }
.geo-layout.split { grid-template-columns:minmax(0,1fr) minmax(244px,26%); }
.inspector { padding:12px; display:flex; flex-direction:column; gap:8px; min-width:0; overflow:auto; max-height:calc(clamp(375px,57vh,760px) + 90px); border-left:1px solid var(--line); }
.inspector :is(input,select,label) { width:100%; min-width:0; min-height:35px; flex-shrink:0; }
.inspector article { border-top:1px solid var(--line); padding:8px 0; }
.inspector article.active { border-color:var(--accent); }
.inspector :is(small,p,label) { color:var(--sub); font-size:12px; overflow-wrap:anywhere; }
.place { display:flex; gap:6px; flex-wrap:wrap; justify-content:space-between; }
.place span { color:var(--sub); font-size:12px; }
.ports { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:5px; margin-top:6px; }
.ports button { font-size:12px; text-align:left; overflow-wrap:anywhere; }
.ports button:disabled { color:var(--muted); opacity:1; background:var(--soft); }
.ports strong { display:block; }
.inspector .node-name { padding:0; border:0; color:var(--accent); background:transparent; text-align:left; overflow-wrap:anywhere; }
.connection-tree { max-height:66vh; overflow:auto; min-width:0; }
.connection-row .connection-node[aria-pressed=true] { background:var(--accent-soft); color:var(--accent); }
@media(max-width:960px) {
  .geo-layout.split { grid-template-columns:minmax(0,1fr); }
  .inspector { max-height:none; border-top:1px solid var(--line); border-left:0; }
}
.connection-tree { padding: 0 12px 12px; }
.connection-heading { display: flex; gap: 10px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
.connection-heading p, .connection-warning { font-size: 12px; line-height: 1.65; color: var(--sub); flex: 1 1 250px; }
.connection-warning { border-left: 3px solid #ac7a24; padding-left: 10px; color: var(--warning); }
.connection-list { list-style: none; padding: 0; margin: 10px 0 0; }
.connection-list li { margin: 0 0 5px calc(var(--depth) * 18px); border-left: 1px solid #c4d2ca; padding-left: 8px; }
.connection-row { display: flex; align-items: center; gap: 7px; border: 1px solid var(--line); border-radius: 5px; padding: 6px 8px; background: var(--soft); min-width: 0; }
.connection-row.selected { border-color: var(--good); background: var(--soft); }
.connection-unrooted .connection-row { border-style: dashed; }
.connection-toggle, .connection-leaf { flex: 0 0 32px; text-align: center; }
.connection-node { display: grid; gap: 3px; flex: 1; text-align: left; min-width: 0; border: 0; background: transparent; color: var(--ink); border-radius: 3px; overflow-wrap: anywhere; }
.connection-node:disabled { opacity: 1; cursor: default; color: var(--ink); background: transparent; }
.connection-node strong { font-size: 13px; }
.connection-node span, .connection-node small, .connection-capacity span, .connection-capacity small { color: var(--sub); font-size: 11px; line-height: 1.5; }
.connection-capacity { display: grid; gap: 3px; text-align: right; max-width: 190px; font-size: 12px; overflow-wrap: anywhere; }
.connection-node:focus-visible { outline: 3px solid var(--accent); }
@media (max-width: 540px) { .map-heading { align-items: start; } .map-tools { width: 100%; } .map-caption { margin: 8px; } .map-axis { font-size: 10px; } }
@media (max-width: 540px) { .connection-list li { margin-left: calc(var(--depth) * 8px); padding-left: 4px; } .connection-row { gap: 3px; padding: 5px; flex-wrap: wrap; } .connection-capacity { width: 100%; max-width: none; text-align: left; padding-left: 35px; display: flex; flex-wrap: wrap; gap: 4px; } .connection-capacity small { overflow-wrap: anywhere; max-width: 100%; } }
</style>
