<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { enclosureLabels, nodeLabels, nodePorts, point, numeric, type TopologyDraft, type EnclosureDraft, type TopologyNode } from './topology';

const props = withDefaults(defineProps<{ document: TopologyDraft; selected: string | null; selectedComponent?: string | null; disabled?: boolean; preview?: boolean; selectable?: boolean }>(), { selectable: true });
const emit = defineEmits<{ select: [id: string]; component: [id: string] }>();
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
const host = ref<HTMLElement | null>(null);
const width = ref(800); const height = 360;
const clipId = 'topology-clip-' + useId();
const canSelect = computed(() => !props.disabled && props.selectable !== false);
const plot = computed(() => ({ left: 68, right: width.value - 14, top: 18, bottom: height - 34 }));
const center = computed(() => ({ x: (plot.value.left + plot.value.right) / 2, y: (plot.value.top + plot.value.bottom) / 2 }));
const xTicks = computed(() => {
    const count = width.value < 520 ? 3 : 6;
    return Array.from({ length: count }, (_, index) => plot.value.left + 24 + index * (plot.value.right - plot.value.left - 48) / (count - 1));
});
const yTicks = computed(() => Array.from({ length: 5 }, (_, index) => plot.value.top + 16 + index * (plot.value.bottom - plot.value.top - 32) / 4));
let observer: ResizeObserver | null = null;
onMounted(() => {
    observer = new ResizeObserver(entries => { const measured = entries[0]?.contentRect.width; if (measured) width.value = Math.max(240, Math.round(measured)); });
    if (host.value) observer.observe(host.value);
});
onBeforeUnmount(() => observer?.disconnect());
const zoom = ref(1);
const panX = ref(0); const panY = ref(0);
const positioned = computed(() => props.document.enclosures.flatMap(enclosure => {
    const coordinate = point(enclosure);
    return coordinate ? [{ enclosure, coordinate }] : [];
}));
const unpositioned = computed(() => props.document.enclosures.filter(enclosure => !point(enclosure)));
const paths = computed(() => props.document.links.flatMap(link => {
    const nodeA = props.document.nodes.find(node => node.id === link.from);
    const nodeB = props.document.nodes.find(node => node.id === link.to);
    const enclosureA = props.document.enclosures.find(row => row.id === nodeA?.enclosure_id);
    const enclosureB = props.document.enclosures.find(row => row.id === nodeB?.enclosure_id);
    if (link.geometry) {
        const coordinates = link.geometry.coordinates.flatMap(([lon, lat]) => numeric(lon) !== null && numeric(lat) !== null && Math.abs(Number(lon)) <= 180 && Math.abs(Number(lat)) <= 90 ? [[Number(lon), Number(lat)] as [number, number]] : []);
        return coordinates.length === link.geometry.coordinates.length && coordinates.length >= 2 ? [{ id: link.id, coordinates, supplied: true }] : [];
    }
    const a = enclosureA ? point(enclosureA) : null; const b = enclosureB ? point(enclosureB) : null;
    return a && b && enclosureA?.id !== enclosureB?.id ? [{ id: link.id, coordinates: [a, b], supplied: false }] : [];
}));
const allCoordinates = computed(() => [...positioned.value.map(row => row.coordinate), ...paths.value.flatMap(path => path.coordinates)]);
function wrapLongitude(value: number): number { return ((value + 180) % 360 + 360) % 360 - 180; }
const extent = computed(() => {
    const points = allCoordinates.value;
    if (!points.length) return null;
    const longitudes = [...new Set(points.map(p => (p[0] + 360) % 360))].sort((a, b) => a - b);
    let start = longitudes[0]!; let largestGap = -1;
    for (let index = 0; index < longitudes.length; index++) {
        const current = longitudes[index]!; const next = longitudes[(index + 1) % longitudes.length]!;
        const gap = index === longitudes.length - 1 ? next + 360 - current : next - current;
        if (gap > largestGap) { largestGap = gap; start = next; }
    }
    const unwrap = (longitude: number): number => { const value = (longitude + 360) % 360; return value < start ? value + 360 : value; };
    const minLon = Math.min(...points.map(p => unwrap(p[0]))); const maxLon = Math.max(...points.map(p => unwrap(p[0])));
    const minLat = Math.min(...points.map(p => p[1])); const maxLat = Math.max(...points.map(p => p[1]));
    const middleLat = (minLat + maxLat) / 2;
    const cos = Math.max(0.01, Math.cos(middleLat * Math.PI / 180));
    const lonRange = Math.max(0.001, maxLon - minLon); const latRange = Math.max(0.001, maxLat - minLat);
    const scale = Math.min((plot.value.right - plot.value.left - 48) / (lonRange * cos), (plot.value.bottom - plot.value.top - 48) / latRange);
    return { middleLon: (minLon + maxLon) / 2, middleLat, scale, cos, unwrap };
});
function project(coordinate: [number, number]): { x: number; y: number } {
    const bounds = extent.value;
    if (!bounds) return center.value;
    return {
        x: center.value.x + (bounds.unwrap(coordinate[0]) - bounds.middleLon) * bounds.cos * bounds.scale * zoom.value + panX.value,
        y: center.value.y - (coordinate[1] - bounds.middleLat) * bounds.scale * zoom.value + panY.value,
    };
}
function polyline(coordinates: [number, number][]): string { return coordinates.map(coordinate => { const p = project(coordinate); return p.x + ',' + p.y; }).join(' '); }
function coordinateAt(x: number, y: number): [number, number] {
    const bounds = extent.value;
    if (!bounds) return [0, 0];
    return [(x - center.value.x - panX.value) / (bounds.cos * bounds.scale * zoom.value) + bounds.middleLon, (center.value.y + panY.value - y) / (bounds.scale * zoom.value) + bounds.middleLat];
}
function precision(): number { return Math.min(6, Math.max(2, Math.ceil(Math.log10((extent.value?.scale ?? 1) * zoom.value)) - 1)); }
function coordinateLabel(value: number): string { return value.toLocaleString('id-ID', { minimumFractionDigits: precision(), maximumFractionDigits: precision() }); }
function fit(): void { zoom.value = 1; panX.value = 0; panY.value = 0; }
function magnify(factor: number): void { zoom.value = Math.max(0.5, Math.min(16, zoom.value * factor)); }
function move(x: number, y: number): void { panX.value += x; panY.value += y; }
function key(event: KeyboardEvent): void {
    if (event.target !== event.currentTarget || props.disabled) return;
    const actions: Record<string, () => void> = { ArrowLeft: () => move(60, 0), ArrowRight: () => move(-60, 0), ArrowUp: () => move(0, 60), ArrowDown: () => move(0, -60), '+': () => magnify(1.5), '=': () => magnify(1.5), '-': () => magnify(1 / 1.5), Home: fit };
    const action = actions[event.key];
    if (action) { event.preventDefault(); action(); }
}
function selectedTitle(enclosure: EnclosureDraft): string {
    const coordinate = point(enclosure);
    return enclosure.label + ' · ' + enclosureLabels[enclosure.kind] + (coordinate ? ' · ' + coordinate[1] + ', ' + coordinate[0] : ' · koordinat belum dicatat');
}
watch(() => props.document.root + ':' + props.document.olt_ref + ':' + props.document.pon_ref, () => { fit(); collapsed.value = new Set(); });
</script>

<template>
    <section ref="host" class="topology-map" aria-label="Denah koordinat topologi">
        <div class="map-heading"><div><strong>{{ view === 'coordinates' ? 'Denah koordinat' : 'Pohon koneksi' }}</strong><span>{{ preview ? 'Pratinjau perubahan belum disimpan' : 'Lokasi dan koneksi yang dicatat' }}</span></div><div class="map-views" aria-label="Tampilan topologi"><button type="button" class="secondary-button" :aria-pressed="view === 'coordinates'" :disabled="disabled" @click="view = 'coordinates'">Koordinat</button><button type="button" class="secondary-button" :aria-pressed="view === 'connections'" :disabled="disabled" @click="view = 'connections'">Pohon koneksi</button></div></div>
        <template v-if="view === 'coordinates'">
        <div class="map-tools map-controls"><button type="button" class="secondary-button" :disabled="disabled || !extent || zoom >= 16" aria-label="Perbesar denah" @click="magnify(1.5)">+</button><button type="button" class="secondary-button" :disabled="disabled || !extent || zoom <= 0.5" aria-label="Perkecil denah" @click="magnify(1 / 1.5)">−</button><button type="button" class="secondary-button" :disabled="disabled || !extent" @click="fit">Tampilkan semua</button></div>
        <p v-if="!allCoordinates.length" class="map-empty">Belum ada koordinat. Isi lintang dan bujur pada lokasi untuk menempatkannya di denah.</p>
        <template v-else>
            <svg :viewBox="'0 0 ' + width + ' ' + height" tabindex="0" role="group" aria-label="Denah koordinat WGS84; gunakan panah untuk menggeser, plus minus untuk zoom, Home untuk menampilkan semua" @keydown="key">
                <defs><clipPath :id="clipId"><rect :x="plot.left" :y="plot.top" :width="plot.right - plot.left" :height="plot.bottom - plot.top" /></clipPath></defs>
                <rect :x="plot.left" :y="plot.top" :width="plot.right - plot.left" :height="plot.bottom - plot.top" class="map-background" />
                <g v-for="x in xTicks" :key="'x' + x"><line :x1="x" :y1="plot.top" :x2="x" :y2="plot.bottom" class="map-grid" /><text :x="x" :y="height - 12" text-anchor="middle" class="map-axis">{{ coordinateLabel(wrapLongitude(coordinateAt(x, center.y)[0])) }}°</text></g>
                <g v-for="y in yTicks" :key="'y' + y"><line :x1="plot.left" :y1="y" :x2="plot.right" :y2="y" class="map-grid" /><text :x="plot.left - 7" :y="y + 3" text-anchor="end" class="map-axis">{{ coordinateLabel(coordinateAt(center.x, y)[1]) }}°</text></g>
                <g :clip-path="'url(#' + clipId + ')'">
                    <polyline v-for="path in paths" :key="path.id" :points="polyline(path.coordinates)" class="map-route" :class="{ schematic: !path.supplied }"><title>{{ path.id }} · {{ path.supplied ? 'Rute yang dicatat' : 'Hubungan antar lokasi, rute belum dicatat' }}</title></polyline>
                    <g v-for="row in positioned" :key="row.enclosure.id" :transform="'translate(' + project(row.coordinate).x + ' ' + project(row.coordinate).y + ')'" :tabindex="selectable === false ? undefined : 0" :role="selectable === false ? 'img' : 'button'" :aria-label="selectedTitle(row.enclosure)" :aria-pressed="selectable === false ? undefined : selected === row.enclosure.id" :aria-disabled="!canSelect" @click="canSelect && emit('select', row.enclosure.id)" @keydown.enter.prevent="canSelect && emit('select', row.enclosure.id)" @keydown.space.prevent="canSelect && emit('select', row.enclosure.id)" class="map-place" :class="{ selected: selected === row.enclosure.id }">
                        <title>{{ selectedTitle(row.enclosure) }}</title><circle r="22" class="map-target" /><circle r="7" /><text x="12" y="-10" class="map-label">{{ row.enclosure.label }}</text>
                    </g>
                </g>
                <text :x="plot.right - 8" y="36" class="map-north">N ↑</text>
            </svg>
            <div class="map-navigation"><span>Geser</span><button type="button" class="secondary-button" :disabled="disabled" aria-label="Geser denah ke barat" @click="move(80, 0)">←</button><button type="button" class="secondary-button" :disabled="disabled" aria-label="Geser denah ke utara" @click="move(0, 80)">↑</button><button type="button" class="secondary-button" :disabled="disabled" aria-label="Geser denah ke selatan" @click="move(0, -80)">↓</button><button type="button" class="secondary-button" :disabled="disabled" aria-label="Geser denah ke timur" @click="move(-80, 0)">→</button><span>{{ Math.round(zoom * 100) }}%</span></div>
            <p class="map-caption"><span class="map-legend solid"></span>Rute tercatat <span class="map-legend dashed"></span>Hubungan antarlokasi tanpa rute · WGS84, bujur/lintang. Denah bukan peta jalan atau pengukur panjang kabel.</p>
        </template>
        <div v-if="unpositioned.length" class="map-missing"><strong>Koordinat belum dicatat ({{ unpositioned.length }})</strong><button v-for="enclosure in unpositioned" :key="enclosure.id" type="button" class="secondary-button" :disabled="!canSelect" :aria-pressed="selected === enclosure.id" @click="emit('select', enclosure.id)">{{ enclosure.label }}</button></div>
        </template>
        <section v-else class="connection-tree" aria-label="Pohon sambungan komponen">
            <div class="connection-heading"><p>Ikuti output PON sampai terminal. Pilih komponen untuk melihat port dan pemetaannya. Susunan ini mengikuti sambungan, bukan jarak geografis.</p><button type="button" class="secondary-button" :disabled="disabled || !collapsed.size" @click="collapsed = new Set()">Buka semua cabang</button></div>
            <p v-if="connections.disconnected" class="connection-warning">{{ connections.disconnected }} komponen belum memiliki jalur dari PON. Sambungkan komponen tersebut sebelum menyimpan.</p>
            <ol class="connection-list">
                <li v-for="row in visibleConnections" :key="row.node.id" :style="{ '--depth': Math.min(row.depth, 8) }" :class="{ 'connection-unrooted': !row.rooted }">
                    <div class="connection-row" :class="{ selected: selectedComponent === row.node.id }">
                        <button v-if="row.children" type="button" class="secondary-button connection-toggle" :disabled="disabled" :aria-expanded="!collapsed.has(row.node.id)" :aria-label="(collapsed.has(row.node.id) ? 'Buka cabang ' : 'Lipat cabang ') + row.node.label" @click="toggleConnection(row.node.id)">{{ collapsed.has(row.node.id) ? '+' : '−' }}</button><span v-else class="connection-leaf" aria-hidden="true">·</span>
                        <button type="button" class="connection-node" :disabled="!canSelect" :aria-pressed="selectedComponent === row.node.id" :aria-label="'Pilih komponen ' + row.node.label + ' · ' + row.node.id" @click="emit('component', row.node.id)"><strong>{{ row.node.label }}</strong><span>{{ nodeLabels[row.node.kind] }} · {{ row.node.id }} · {{ enclosureName(row.node.enclosure_id) }}</span><small v-if="row.parent">{{ componentName(row.parent) }} / {{ row.port }} → input<span v-if="row.depth > 8"> · tingkat {{ row.depth }}</span></small><small v-else>{{ row.rooted ? 'Awal PON' : 'Belum tersambung ke PON' }}</small></button>
                        <div class="connection-capacity"><template v-if="row.node.kind !== 'terminal'"><strong>{{ connectedOutputs(row.node) }} / {{ nodePorts(row.node).length }}</strong><span>output terhubung</span><small v-if="row.node.kind === 'splitter'">{{ row.node.splitter_type === 'fbt' ? 'FBT · ' + (row.node.outputs ?? []).map(output => output.ratio_percent ?? '?').join(':') : 'PLC 1:' + nodePorts(row.node).length }}</small><small v-if="row.node.kind === 'splitter' && (portCount(row.node, 'reserved') || portCount(row.node, 'faulty'))">{{ portCount(row.node, 'reserved') }} cadangan · {{ portCount(row.node, 'faulty') }} rusak</small></template><template v-else><strong>{{ mappedService(row.node.id) ? 'Dipetakan' : 'Belum dipetakan' }}</strong><small v-if="mappedService(row.node.id)">{{ mappedService(row.node.id) }}</small></template></div>
                    </div>
                </li>
            </ol>
        </section>
    </section>
</template>

<style scoped>
.topology-map { border: 1px solid #dce2de; border-radius: 6px; background: #fff; min-width: 0; margin: 14px 0; }
.map-heading { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; padding: 12px; }
.map-heading > div:first-child { display: grid; gap: 3px; }
.map-heading span, .map-caption, .map-navigation, .map-missing, .map-empty { color: #52635b; font-size: 12px; }
.map-tools, .map-navigation { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.map-controls { padding: 0 12px 8px; }
.map-views { display: flex; gap: 6px; }
.map-views [aria-pressed="true"] { background: #e6f1eb; border-color: #497b65; color: #174c42; }
.topology-map button { min-height: 36px; padding: 5px 10px; font-size: 12px; }
.topology-map svg { width: 100%; height: 360px; display: block; outline-offset: -3px; }
.topology-map svg:focus-visible, .map-place:focus-visible { outline: 3px solid #558b7e; }
.map-background { fill: #f8faf9; stroke: #dce2de; }
.map-grid { stroke: #e2e8e4; stroke-width: 1; }
.map-axis { font: 10px system-ui, sans-serif; fill: #52635b; }
.map-north { font: 11px system-ui, sans-serif; fill: #52635b; text-anchor: end; }
.map-route { fill: none; stroke: #477b9d; stroke-width: 2; vector-effect: non-scaling-stroke; }
.map-route.schematic { stroke: #8d9c96; stroke-dasharray: 5 5; }
.map-place { cursor: pointer; }
.map-place circle { fill: #fff; stroke: #147056; stroke-width: 2; vector-effect: non-scaling-stroke; }
.map-place.selected circle { fill: #147056; stroke-width: 3; }
.map-place:focus-visible circle { stroke: #174c42; stroke-width: 4; }
.map-place circle.map-target { fill: transparent; stroke: transparent; }
.map-label { font: 12px system-ui, sans-serif; fill: #223b31; paint-order: stroke; stroke: #fff; stroke-width: 4px; stroke-linejoin: round; }
.map-navigation { padding: 0 12px; }
.map-caption, .map-empty { margin: 10px 12px; line-height: 1.6; }
.map-legend { display: inline-block; vertical-align: middle; width: 20px; border-top: 2px solid #477b9d; margin: 0 4px 0 8px; }
.map-legend.dashed { border-top-style: dashed; border-color: #8d9c96; }
.map-missing { border-top: 1px solid #dce2de; display: flex; gap: 6px; align-items: center; flex-wrap: wrap; padding: 10px 12px; }
.map-missing strong { font-weight: 500; margin-right: 6px; }
.connection-tree { padding: 0 12px 12px; }
.connection-heading { display: flex; gap: 10px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
.connection-heading p, .connection-warning { font-size: 12px; line-height: 1.65; color: #52635b; flex: 1 1 250px; }
.connection-warning { border-left: 3px solid #ac7a24; padding-left: 10px; color: #815900; }
.connection-list { list-style: none; padding: 0; margin: 10px 0 0; }
.connection-list li { margin: 0 0 5px calc(var(--depth) * 18px); border-left: 1px solid #c4d2ca; padding-left: 8px; }
.connection-row { display: flex; align-items: center; gap: 7px; border: 1px solid #dce2de; border-radius: 5px; padding: 6px 8px; background: #f8faf9; min-width: 0; }
.connection-row.selected { border-color: #147056; background: #edf5f0; }
.connection-unrooted .connection-row { border-style: dashed; }
.connection-toggle, .connection-leaf { flex: 0 0 32px; text-align: center; }
.connection-node { display: grid; gap: 3px; flex: 1; text-align: left; min-width: 0; border: 0; background: transparent; color: #223b31; border-radius: 3px; overflow-wrap: anywhere; }
.connection-node:disabled { opacity: 1; cursor: default; color: #223b31; background: transparent; }
.connection-node strong { font-size: 13px; }
.connection-node span, .connection-node small, .connection-capacity span, .connection-capacity small { color: #52635b; font-size: 11px; line-height: 1.5; }
.connection-capacity { display: grid; gap: 3px; text-align: right; max-width: 190px; font-size: 12px; overflow-wrap: anywhere; }
.connection-node:focus-visible { outline: 3px solid #558b7e; }
@media (max-width: 540px) { .map-heading { align-items: start; } .map-tools { width: 100%; } .map-caption { margin: 8px; } .map-axis { font-size: 10px; } }
@media (max-width: 540px) { .map-place:not(.selected) .map-label { display: none; } .connection-list li { margin-left: calc(var(--depth) * 8px); padding-left: 4px; } .connection-row { gap: 3px; padding: 5px; flex-wrap: wrap; } .connection-capacity { width: 100%; max-width: none; text-align: left; padding-left: 35px; display: flex; flex-wrap: wrap; gap: 4px; } .connection-capacity small { overflow-wrap: anywhere; max-width: 100%; } }
</style>
