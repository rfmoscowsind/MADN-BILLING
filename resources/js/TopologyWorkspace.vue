<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ApiError, request } from './api';
import OpticalWorkspace from './OpticalWorkspace.vue';
import TopologyMap from './TopologyMap.vue';
import TopologyEvidence from './TopologyEvidence.vue';
import TopologyTelemetry from './TopologyTelemetry.vue';
import {
    displayTopologyTime, emptyTopology, enclosureLabels, nodeLabels, nodePorts, point, topologyPayload,
    type Page, type TopologyDetail, type TopologyDraft, type TopologySummary, type TopologyNode,
    type TopologyRevision, type ServiceCandidate, type OpticalTopologySeed, type TelemetrySource, type TopologyOpenRequest,
} from './topology';

type Section = 'enclosures' | 'nodes' | 'links' | 'assignments' | 'optical' | 'history' | 'evidence' | 'telemetry';
const props = withDefaults(defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean; openRequest?: TopologyOpenRequest | null }>(), { openRequest: null });
const emit = defineEmits<{ 'open-handled': [] }>();
const canRead = computed(() => ['network.read', 'subscriptions.read'].every(permission => props.organization.permissions.includes(permission)));
const canManage = computed(() => canRead.value && props.organization.permissions.includes('network.manage'));
const canAudit = computed(() => canRead.value && props.organization.permissions.includes('audit.read'));
const canObserve = computed(() => canRead.value && props.organization.permissions.includes('telemetry.read'));
const base = computed(() => '/organizations/' + props.organization.id + '/network/topologies');
const list = ref<Page<TopologySummary> | null>(null);
const listState = ref<'active' | 'archived'>('active');
const listLoading = ref(false);
const listError = ref('');
const detail = ref<TopologyDetail | null>(null);
const creating = ref(false);
const draft = ref<TopologyDraft>(emptyTopology());
const original = ref('');
const reason = ref('');
const requestId = ref('');
const detailLoading = ref(false);
const saving = ref(false);
const evidenceBusy = ref(false);
const evidenceVisited = ref(false); const opticalVisited = ref(false);
const telemetryVisited = ref(false); const telemetrySource = ref<TelemetrySource>('radius');
const telemetryComponentId = ref<string | null>(null);
const evidenceEditor = ref<{ hasDraftChanges: () => boolean } | null>(null);
const opticalEditor = ref<{ hasDraftChanges: () => boolean } | null>(null);
const error = ref(''); const notice = ref('');
const activeSection = ref<Section>('enclosures');
const enclosureId = ref<string | null>(null);
const nodeId = ref<string | null>(null);
const linkId = ref<string | null>(null);
const assignmentTerminal = ref('');
const candidateId = ref('');
const candidates = ref<Page<ServiceCandidate> | null>(null);
const candidateQuery = ref(''); const activeCandidateQuery = ref('');
const candidateLoading = ref(false); const candidateError = ref('');
const candidateNames = ref<Record<string, string>>({});
const history = ref<Page<TopologyRevision> | null>(null);
const historyLoading = ref(false); const historyError = ref('');
const historyPreview = ref<TopologyRevision | null>(null);
const metadataForm = ref<HTMLFormElement | null>(null);
let epoch = 0; let listVersion = 0; let detailVersion = 0; let candidateVersion = 0; let historyVersion = 0;
let nextId = 1; let disposed = false;
const busy = computed(() => props.disabled || detailLoading.value || saving.value || evidenceBusy.value);
const emptyMap: TopologyDraft = {...emptyTopology(), enclosures:[], nodes:[]};
const opened = computed(() => creating.value || detail.value !== null);
const dirty = computed(() => opened.value && JSON.stringify(draft.value) !== original.value);
const mapComponentId = computed(() => activeSection.value === 'telemetry' && !dirty.value ? telemetryComponentId.value ?? nodeId.value : nodeId.value);
const mapEnclosureId = computed(() => activeSection.value === 'telemetry' && !dirty.value
    ? detail.value?.document.nodes.find(row => row.id === mapComponentId.value)?.enclosure_id ?? enclosureId.value : enclosureId.value);
const editable = computed(() => canManage.value && (creating.value || detail.value?.state === 'active'));
const disabledEditor = computed(() => busy.value || !editable.value);
const enclosures = computed(() => draft.value.enclosures);
const nodes = computed(() => draft.value.nodes);
const terminals = computed(() => nodes.value.filter(node => node.kind === 'terminal'));
const selectedEnclosure = computed(() => enclosures.value.find(row => row.id === enclosureId.value) ?? null);
const selectedNode = computed(() => nodes.value.find(row => row.id === nodeId.value) ?? null);
const selectedLink = computed(() => draft.value.links.find(row => row.id === linkId.value) ?? null);
const selectedCapacity = computed(() => detail.value?.capacity.enclosures.find(row => row.enclosure === enclosureId.value) ?? null);
const selectedNodeCapacity = computed(() => detail.value?.capacity.nodes.find(row => row.node === nodeId.value) ?? null);
const allOutputs = computed(() => nodes.value.reduce((sum, node) => sum + nodePorts(node).length, 0));
const selectedEnclosureNodes = computed(() => nodes.value.filter(node => node.enclosure_id === enclosureId.value));
const unconnected = computed(() => nodes.value.filter(node => node.kind !== 'root' && !draft.value.links.some(link => link.to === node.id)));
const opticalSeed = computed<OpticalTopologySeed | null>(() => detail.value ? {
    key: detail.value.id + ':' + detail.value.version,
    name: detail.value.document.name + ' · versi ' + detail.value.version,
    root: detail.value.document.root, nodes: detail.value.document.nodes, links: detail.value.document.links,
} : null);
const sections = computed(() => [
    { id: 'enclosures', label: 'Lokasi', count: enclosures.value.length },
    { id: 'nodes', label: 'Komponen', count: nodes.value.length },
    { id: 'links', label: 'Sambungan', count: draft.value.links.length },
    { id: 'assignments', label: 'Layanan', count: draft.value.assignments.length },
    ...(detail.value ? [{ id: 'optical', label: 'Simulasi optik', count: null }] : []),
    ...(detail.value && canObserve.value ? [{ id: 'evidence', label: 'Bukti & indikasi', count: null }] : []),
    ...(detail.value && canObserve.value ? [{ id: 'telemetry', label: 'Telemetri', count: null }] : []),
    ...(detail.value && canAudit.value ? [{ id: 'history', label: 'Riwayat', count: null }] : []),
] as { id: Section; label: string; count: number | null }[]);

function message(reason: unknown): string { return reason instanceof Error ? reason.message : 'Permintaan belum dapat diselesaikan.'; }
function context(): { epoch: number; organization: number } { return { epoch, organization: props.organization.id }; }
function current(value: { epoch: number; organization: number }): boolean { return !disposed && canRead.value && value.epoch === epoch && value.organization === props.organization.id; }
function hasDraftChanges(): boolean { return dirty.value || (creating.value && reason.value.trim() !== '') || !!evidenceEditor.value?.hasDraftChanges() || !!opticalEditor.value?.hasDraftChanges(); }
function mayDiscard(): boolean { return !hasDraftChanges() || window.confirm('Perubahan belum disimpan. Buang perubahan dan lanjutkan?'); }
function beforeUnload(event: BeforeUnloadEvent): void { if (hasDraftChanges() || saving.value || evidenceBusy.value) { event.preventDefault(); event.returnValue = ''; } }
defineExpose({ canLeave: () => !busy.value && mayDiscard() });
onMounted(() => window.addEventListener('beforeunload', beforeUnload));
function resetDetail(): void {
    detailVersion++; candidateVersion++; historyVersion++;
    detail.value = null; creating.value = false; draft.value = emptyTopology(); original.value = '';
    reason.value = ''; requestId.value = ''; error.value = ''; notice.value = '';
    enclosureId.value = null; nodeId.value = null; linkId.value = null; activeSection.value = 'enclosures';
    candidates.value = null; candidateId.value = ''; candidateQuery.value = ''; activeCandidateQuery.value = '';
    candidateError.value = ''; candidateLoading.value = false; candidateNames.value = {}; assignmentTerminal.value = '';
    history.value = null; historyPreview.value = null; historyError.value = ''; historyLoading.value = false;
    detailLoading.value = false; saving.value = false; evidenceBusy.value = false; nextId = 1;
    evidenceVisited.value = false; opticalVisited.value = false; telemetryVisited.value = false; telemetryComponentId.value = null;
}
function reset(): void {
    epoch++; listVersion++; resetDetail(); list.value = null; listLoading.value = false; listError.value = '';
    listState.value = 'active';
    telemetrySource.value = 'radius';
    if (canRead.value) void loadList();
}
watch(() => props.organization.id + ':' + [...props.organization.permissions].sort().join(','), reset, { immediate: true });
onBeforeUnmount(() => { disposed = true; epoch++; listVersion++; detailVersion++; candidateVersion++; historyVersion++; window.removeEventListener('beforeunload', beforeUnload); });

async function loadList(page = 1): Promise<void> {
    if (!canRead.value) return;
    const state = listState.value; const active = context(); const version = ++listVersion;
    listLoading.value = true; listError.value = '';
    try {
        const result = await request<Page<TopologySummary>>(base.value + '?state=' + state + '&page=' + page);
        if (!current(active) || version !== listVersion || state !== listState.value) return;
        if (!result) throw new Error('Daftar topologi tidak tersedia.');
        if (page > result.last_page) { await loadList(Math.max(1, result.last_page)); return; }
        list.value = result;
    } catch (failure) { if (current(active) && version === listVersion) { list.value = null; listError.value = message(failure); } }
    finally { if (current(active) && version === listVersion) listLoading.value = false; }
}
function adopt(result: TopologyDetail): void {
    const changed = detail.value?.id !== result.id;
    historyVersion++; historyLoading.value = false; historyError.value = '';
    detail.value = result; creating.value = false;
    draft.value = structuredClone(result.document); original.value = JSON.stringify(draft.value);
    reason.value = ''; requestId.value = ''; history.value = null; historyPreview.value = null;
    enclosureId.value = draft.value.enclosures.some(row => row.id === enclosureId.value) ? enclosureId.value : draft.value.enclosures[0]?.id ?? null;
    nodeId.value = draft.value.nodes.some(row => row.id === nodeId.value) ? nodeId.value : draft.value.root;
    linkId.value = draft.value.links.some(row => row.id === linkId.value) ? linkId.value : draft.value.links[0]?.id ?? null;
    if (changed || !sections.value.some(section => section.id === activeSection.value)) activeSection.value = 'enclosures';
    if (changed) { evidenceVisited.value = false; opticalVisited.value = false; telemetryVisited.value = false; }
    if (changed || !result.document.nodes.some(row => row.id === telemetryComponentId.value)) telemetryComponentId.value = null;
    candidateVersion++; candidateLoading.value = false; candidates.value = null; candidateId.value = '';
    if (changed) { candidateQuery.value = ''; activeCandidateQuery.value = ''; assignmentTerminal.value = ''; }
    if (activeSection.value === 'history') void loadHistory();
    if (activeSection.value === 'assignments' && editable.value) void loadCandidates();
}
async function loadDetail(id: string, confirm = true, focus: TopologyOpenRequest | null = null): Promise<void> {
    if (busy.value || !canRead.value || (confirm && !mayDiscard())) return;
    const active = context(); const version = ++detailVersion;
    detailLoading.value = true; error.value = ''; notice.value = '';
    try {
        const result = await request<TopologyDetail>(base.value + '/' + encodeURIComponent(id));
        if (!current(active) || version !== detailVersion) return;
        if (!result) throw new Error('Topologi tidak tersedia.');
        if (focus) {
            if (!canObserve.value) throw new ApiError(403, 'Akses telemetri topologi tidak tersedia.');
            if (result.state !== 'active' || result.version !== focus.version
                || !result.document.assignments.some(row => row.terminal === focus.component_id && row.subscription_id === focus.subscription_id)
                || !result.document.nodes.some(row => row.id === focus.component_id && row.enclosure_id === focus.enclosure_id)) {
                throw new ApiError(409, 'Pemetaan atau versi topologi berubah. Kembali ke NOC dan muat ulang pemetaan layanan.');
            }
        }
        adopt(result);
        if (focus) {
            nodeId.value = focus.component_id; enclosureId.value = focus.enclosure_id;
            telemetryComponentId.value = focus.component_id;
            telemetrySource.value = focus.source; telemetryVisited.value = true; activeSection.value = 'telemetry';
        }
    } catch (failure) {
        if (current(active) && version === detailVersion) {
            if (focus) resetDetail();
            error.value = focus && failure instanceof ApiError && failure.status === 404
                ? 'Topologi tidak lagi tersedia. Kembali ke NOC dan muat ulang pemetaan layanan.' : message(failure);
        }
    }
    finally { if (current(active) && version === detailVersion) detailLoading.value = false; }
}
function chooseTopology(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const id = select.value;
    select.value = detail.value?.id ?? '';
    if (id) void loadDetail(id);
}
function chooseState(event: Event): void {
    const select = event.target as HTMLSelectElement;
    if (!mayDiscard()) { select.value = listState.value; return; }
    resetDetail(); listState.value = select.value as 'active' | 'archived'; void loadList();
}
function create(): void {
    if (busy.value || !canManage.value || !mayDiscard()) return;
    resetDetail(); creating.value = true; requestId.value = crypto.randomUUID();
    draft.value = emptyTopology(); original.value = JSON.stringify(draft.value);
    enclosureId.value = 'olt'; nodeId.value = 'pon';
    if (listState.value !== 'active') { listState.value = 'active'; void loadList(); }
}
function close(): void { if (!busy.value && mayDiscard()) resetDetail(); }
async function save(): Promise<void> {
    if (busy.value || !editable.value || !metadataForm.value?.reportValidity()) return;
    if (!reason.value.trim()) { error.value = 'Isi alasan perubahan sebelum menyimpan topologi.'; return; }
    let document;
    try { document = topologyPayload(draft.value); }
    catch (failure) { error.value = message(failure); return; }
    const active = context(); const id = detail.value?.id; const version = detail.value?.version;
    const payload = id ? { expected_version: version, reason: reason.value.trim(), document }
        : { request_id: requestId.value, reason: reason.value.trim(), document };
    saving.value = true; error.value = ''; notice.value = '';
    try {
        const result = await request<TopologyDetail>(base.value + (id ? '/' + id : ''), id ? 'PUT' : 'POST', payload);
        if (!current(active)) return;
        if (!result) throw new Error('Hasil penyimpanan belum tersedia. Muat ulang daftar sebelum membuat topologi baru.');
        adopt(result); notice.value = 'Topologi tersimpan sebagai versi ' + result.version + '.';
        await loadList(list.value?.current_page ?? 1);
    } catch (failure) { if (current(active)) error.value = message(failure) + ' Draft tetap tersedia. Jika versi sudah berubah, muat ulang sebelum menyimpan lagi.'; }
    finally { if (current(active)) saving.value = false; }
}
async function archive(): Promise<void> {
    const row = detail.value;
    if (!row || busy.value || !editable.value || dirty.value || row.document.assignments.length) return;
    if (!reason.value.trim()) { error.value = 'Isi alasan pengarsipan terlebih dahulu.'; return; }
    if (!window.confirm('Arsipkan topologi "' + row.document.name + '"? Riwayat tetap tersimpan.')) return;
    const active = context(); saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(base.value + '/' + row.id + '/archive', 'POST', { expected_version: row.version, reason: reason.value.trim() });
        if (!current(active)) return;
        resetDetail(); notice.value = 'Topologi diarsipkan.'; await loadList();
    } catch (failure) { if (current(active)) error.value = message(failure); }
    finally { if (current(active)) saving.value = false; }
}
function chooseSection(section: Section): void {
    if (busy.value) return;
    activeSection.value = section;
    if (section === 'evidence') evidenceVisited.value = true;
    if (section === 'optical') opticalVisited.value = true;
    if (section === 'telemetry') telemetryVisited.value = true;
    if (section === 'assignments' && editable.value && !candidates.value) void loadCandidates();
    if (section === 'history' && !history.value) void loadHistory();
}
function id(prefix: string): string {
    const used = new Set([...draft.value.enclosures, ...draft.value.nodes, ...draft.value.links].map(row => row.id));
    let value = prefix + '-' + nextId++;
    while (used.has(value)) value = prefix + '-' + nextId++;
    return value;
}
function selectEnclosure(value: string): void {
    if (busy.value) return;
    enclosureId.value = value; activeSection.value = 'enclosures';
    nodeId.value = nodes.value.find(n=>n.enclosure_id===value)?.id ?? null;
    linkId.value = draft.value.links.find(l=>l.to===nodeId.value || l.from===nodeId.value)?.id ?? null;
}
function selectLink(id:string) {
    const link=draft.value.links.find(l=>l.id===id);
    if(!link || busy.value) return;
    if(!selectedEnclosureNodes.value.some(n=>n.id===link.from || n.id===link.to)) selectConnection(link.to);
    linkId.value=id; chooseSection('links');
}
function setRoute(id:string, coords:[number,number][]) {
    if(disabledEditor.value || coords.length<2 || coords.length>64 || selectedLink.value?.id!==id) return;
    selectedLink.value.geometry={type:'LineString',coordinates:coords};
}
function locate(id:string,[longitude,latitude]:[number,number]) {
    if(disabledEditor.value || selectedEnclosure.value?.id!==id) return;
    const row=selectedEnclosure.value;
    const before=point(row);
    // Only move endpoints that were anchored to this location. Preserve surveyed offsets.
    for(const link of draft.value.links) {
        const path=link.geometry?.coordinates;
        if(!path?.length || !before) continue;
        for(const [node,index] of [[link.from,0],[link.to,path.length-1]] as const) {
            if(nodes.value.find(n=>n.id===node)?.enclosure_id===id && path[index][0]===before[0] && path[index][1]===before[1]) path[index]=[longitude,latitude];
        }
    }
    row.longitude=longitude; row.latitude=latitude;
}
function selectConnection(value: string): void {
    const node = nodes.value.find(row => row.id === value);
    if (!node || busy.value) return;
    nodeId.value = value; enclosureId.value = node.enclosure_id; activeSection.value = 'nodes';
    linkId.value = draft.value.links.find(l=>l.to===value || l.from===value)?.id ?? null;
}
function selectEvidenceComponent(value: string): void {
    nodeId.value = value;
    enclosureId.value = detail.value?.document.nodes.find(node => node.id === value)?.enclosure_id ?? enclosureId.value;
}
function selectTelemetryComponent(value: string): void {
    if (busy.value || dirty.value || !detail.value?.document.nodes.some(row => row.id === value)) return;
    telemetryComponentId.value = value;
}
function addEnclosure(): void {
    if (disabledEditor.value || enclosures.value.length >= 128) return;
    const value = id('lokasi');
    draft.value.enclosures.push({ id: value, label: 'Lokasi baru', kind: 'odp', latitude: null, longitude: null });
    enclosureId.value = value;
}
function removeEnclosure(): void {
    const row = selectedEnclosure.value;
    if (disabledEditor.value || !row || nodes.value.some(node => node.enclosure_id === row.id)) return;
    draft.value.enclosures = enclosures.value.filter(enclosure => enclosure.id !== row.id);
    enclosureId.value = enclosures.value[0]?.id ?? null;
}
function addNode(kind: 'splitter' | 'terminal'): void {
    if (disabledEditor.value || nodes.value.length >= 256 || !enclosures.value.length) return;
    const value = id(kind === 'splitter' ? 'splitter' : 'terminal');
    draft.value.nodes.push({ id: value, label: kind === 'splitter' ? 'Splitter baru' : 'Terminal baru', kind,
        enclosure_id: enclosureId.value ?? enclosures.value[0]!.id,
        ...(kind === 'splitter' ? { splitter_type: 'plc' as const, outputs: [{ port: 'p1' }, { port: 'p2' }] } : {}),
    });
    nodeId.value = value;
}
function nodeUsed(node: TopologyNode): boolean { return draft.value.links.some(link => link.from === node.id || link.to === node.id) || draft.value.assignments.some(row => row.terminal === node.id); }
function removeNode(): void {
    const row = selectedNode.value;
    if (disabledEditor.value || !row || row.kind === 'root' || nodeUsed(row)) return;
    draft.value.nodes = nodes.value.filter(node => node.id !== row.id); nodeId.value = draft.value.root;
}
function changeSplitter(): void {
    const row = selectedNode.value;
    if (!row || row.kind !== 'splitter') return;
    row.outputs = (row.outputs ?? []).map(output => ({ port: output.port, ...(output.state ? { state: output.state } : {}) }));
}
function outputOccupied(node: string, port: string, except?: string): boolean { return draft.value.links.some(link => link.id !== except && link.from === node && link.port === port); }
function outputAvailable(node: TopologyNode | undefined, port: string): boolean {
    return node?.kind === 'root' ? port === 'out' : node?.kind === 'splitter'
        ? (node.outputs ?? []).some(output => output.port === port && (output.state ?? 'available') === 'available') : false;
}
function changeOutputState(output: NonNullable<TopologyNode['outputs']>[number], event: Event): void {
    const value = (event.target as HTMLSelectElement).value;
    if (value === 'available') delete output.state;
    else if (value === 'reserved' || value === 'faulty') output.state = value;
}
function resizeOutputs(event: Event): void {
    const row = selectedNode.value; const element = event.target as HTMLInputElement;
    if (disabledEditor.value || !row?.outputs) return;
    const count = Number(element.value); const previous = row.outputs.length;
    if (!Number.isInteger(count) || count < 2 || count > 128 || allOutputs.value - previous + count > 2048) {
        element.value = String(previous); error.value = 'Splitter membutuhkan 2–128 output, maksimum 2.048 output per topologi.'; return;
    }
    if (row.outputs.slice(count).some(output => outputOccupied(row.id, output.port))) {
        element.value = String(previous); error.value = 'Lepas sambungan pada output yang akan dihapus terlebih dahulu.'; return;
    }
    const used = new Set(row.outputs.map(output => output.port));
    row.outputs = Array.from({ length: count }, (_, index) => {
        const existing = row.outputs?.[index]; if (existing) return existing;
        let ordinal = index + 1; while (used.has('p' + ordinal)) ordinal++;
        used.add('p' + ordinal); return { port: 'p' + ordinal };
    });
}
function ratioTotal(node: TopologyNode): number { return (node.outputs ?? []).reduce((total, output) => total + (Number(output.ratio_percent) || 0), 0); }
function targetOccupied(target: string, except?: string): boolean { return draft.value.links.some(link => link.id !== except && link.to === target); }
function addLink(): void {
    if (disabledEditor.value || draft.value.links.length >= 512) return;
    const from = nodes.value.find(node => nodePorts(node).some(port => outputAvailable(node, port) && !outputOccupied(node.id, port)));
    const to = nodes.value.find(node => node.kind !== 'root' && node.id !== from?.id && !targetOccupied(node.id));
    const value = id('fiber');
    draft.value.links.push({ id: value, from: from?.id ?? '', port: nodePorts(from).find(port => outputAvailable(from, port) && !outputOccupied(from?.id ?? '', port)) ?? '', to: to?.id ?? '', physical_length_m: null, geometry: null });
    linkId.value = value;
}
function changeLinkFrom(): void {
    const row = selectedLink.value; if (!row) return;
    const from = nodes.value.find(node => node.id === row.from);
    row.port = nodePorts(from).find(port => outputAvailable(from, port) && !outputOccupied(row.from, port, row.id)) ?? '';
    if (row.to === row.from) row.to = '';
}
function removeLink(): void {
    if (disabledEditor.value || !selectedLink.value) return;
    draft.value.links = draft.value.links.filter(link => link.id !== linkId.value); linkId.value = draft.value.links[0]?.id ?? null;
}
function addRoute(): void {
    const link = selectedLink.value; if (disabledEditor.value || !link || link.geometry) return;
    const from = enclosures.value.find(row => row.id === nodes.value.find(node => node.id === link.from)?.enclosure_id);
    const to = enclosures.value.find(row => row.id === nodes.value.find(node => node.id === link.to)?.enclosure_id);
    link.geometry = { type: 'LineString', coordinates: [from ? point(from) ?? ['', ''] : ['', ''], to ? point(to) ?? ['', ''] : ['', '']] };
}
function removeRoute(): void {
    if (disabledEditor.value || !selectedLink.value?.geometry || !window.confirm('Hapus titik rute dari draft sambungan ini? Hubungan komponennya tetap ada.')) return;
    selectedLink.value.geometry = null;
}
function addWaypoint(): void {
    const route = selectedLink.value?.geometry;
    if (disabledEditor.value || !route || route.coordinates.length >= 64) return;
    route.coordinates.splice(route.coordinates.length - 1, 0, ['', '']);
}
function nodeLabel(value: string): string { const row = nodes.value.find(node => node.id === value); return row ? row.label + ' · ' + row.id : value || 'Belum dipilih'; }
function enclosureLabel(value: string): string { return enclosures.value.find(enclosure => enclosure.id === value)?.label ?? value; }
function serviceLabel(value: string): string { return detail.value?.services.find(service => service.subscription_id === value)?.product_name ?? candidateNames.value[value] ?? 'Layanan'; }
function assignmentAttention(terminal: string, subscription: string): string | null { return detail.value?.services.find(row => row.terminal === terminal && row.subscription_id === subscription)?.attention ?? null; }

async function loadCandidates(page = 1, search = false): Promise<void> {
    if (!canRead.value || !editable.value) return;
    if (search) activeCandidateQuery.value = candidateQuery.value.trim();
    const active = context(); const version = ++candidateVersion; const topology = detail.value?.id;
    candidateLoading.value = true; candidateError.value = ''; candidates.value = null; candidateId.value = '';
    try {
        const query = new URLSearchParams({ page: String(page), q: activeCandidateQuery.value });
        if (topology) query.set('topology_id', topology);
        const result = await request<Page<ServiceCandidate>>(base.value + '/service-candidates?' + query.toString());
        if (!current(active) || version !== candidateVersion || topology !== detail.value?.id) return;
        if (!result) throw new Error('Pilihan layanan belum tersedia.');
        candidates.value = result;
        for (const service of result.data) candidateNames.value[service.id] = service.product_name;
    } catch (failure) { if (current(active) && version === candidateVersion) candidateError.value = message(failure); }
    finally { if (current(active) && version === candidateVersion) candidateLoading.value = false; }
}
function assignedElsewhere(service: ServiceCandidate): boolean { return draft.value.assignments.some(row => row.subscription_id === service.id && row.terminal !== assignmentTerminal.value); }
function assign(): void {
    if (disabledEditor.value || !assignmentTerminal.value || !candidateId.value) return;
    const candidate = candidates.value?.data.find(row => row.id === candidateId.value);
    if (!candidate || assignedElsewhere(candidate)) return;
    const originalPair = detail.value?.document.assignments.some(row => row.terminal === assignmentTerminal.value && row.subscription_id === candidate.id);
    if (!['pending_installation', 'active', 'cuti'].includes(candidate.status) && !originalPair) { error.value = 'Layanan ini tidak menerima pemetaan baru. Lepas pemetaan lama secara eksplisit jika tidak digunakan.'; return; }
    draft.value.assignments = draft.value.assignments.filter(row => row.terminal !== assignmentTerminal.value);
    draft.value.assignments.push({ terminal: assignmentTerminal.value, subscription_id: candidate.id });
    candidateId.value = '';
}
function unassign(terminal: string): void { if (!disabledEditor.value) draft.value.assignments = draft.value.assignments.filter(row => row.terminal !== terminal); }
async function loadHistory(page = 1): Promise<void> {
    const row = detail.value; if (!row || !canAudit.value) return;
    const active = context(); const version = ++historyVersion; historyLoading.value = true; historyError.value = ''; historyPreview.value = null;
    try {
        const result = await request<Page<TopologyRevision>>(base.value + '/' + row.id + '/revisions?page=' + page);
        if (!current(active) || version !== historyVersion || row.id !== detail.value?.id) return;
        if (!result) throw new Error('Riwayat revisi belum tersedia.');
        history.value = result;
    } catch (failure) { if (current(active) && version === historyVersion) { history.value = null; historyError.value = message(failure); } }
    finally { if (current(active) && version === historyVersion) historyLoading.value = false; }
}
watch(() => [props.openRequest, busy.value, canObserve.value] as const, ([openRequest, isBusy, allowed]) => {
    if (!openRequest) return;
    if (openRequest.organization_id !== props.organization.id) { emit('open-handled'); return; }
    if (isBusy || !allowed) return;
    emit('open-handled');
    void loadDetail(openRequest.topology_id, true, openRequest);
}, { immediate: true });
</script>

<template>
    <section class="gis-workspace" aria-labelledby="gis-heading">
        <div class="admin-heading"><div><h3 id="gis-heading">GIS &amp; Topologi</h3></div><button v-if="canManage" type="button" :disabled="busy" @click="create">Topologi baru</button></div>
        <p v-if="!canRead" role="alert" class="form-error">Akses topologi memerlukan izin jaringan dan layanan.</p>
        <template v-else>
            <div class="gis-picker"><label>Status<select aria-label="Status topologi" :value="listState" :disabled="busy || listLoading" @change="chooseState"><option value="active">Aktif</option><option value="archived">Arsip</option></select></label><label class="gis-grow">Topologi tersimpan<select aria-label="Topologi tersimpan" :value="detail?.id ?? ''" :disabled="busy || listLoading || !list?.data.length" @change="chooseTopology"><option value="">{{ listLoading ? 'Memuat topologi…' : 'Pilih topologi' }}</option><option v-if="detail && !list?.data.some(row => row.id === detail?.id)" :value="detail.id">{{ detail.document.name }}</option><option v-for="row in list?.data ?? []" :key="row.id" :value="row.id">{{ row.name }} · {{ row.olt_ref }} / {{ row.pon_ref }} · v{{ row.version }}</option></select></label><button type="button" class="secondary-button" :disabled="busy || listLoading" @click="loadList(list?.current_page ?? 1)">Muat daftar</button></div>
            <p v-if="listError" role="alert" class="form-error">{{ listError }}</p>
            <p v-if="list && !list.data.length" class="gis-note">Belum ada topologi {{ listState === 'archived' ? 'yang diarsipkan' : 'aktif' }} pada organisasi ini.</p>
            <div v-if="list && list.last_page > 1" class="admin-pagination" aria-label="Halaman topologi"><button type="button" class="secondary-button" :disabled="busy || listLoading || list.current_page <= 1" @click="loadList(list.current_page - 1)">Sebelumnya</button><span>{{ list.current_page }} / {{ list.last_page }} · {{ list.total }} topologi</span><button type="button" class="secondary-button" :disabled="busy || listLoading || list.current_page >= list.last_page" @click="loadList(list.current_page + 1)">Berikutnya</button></div>
            <p v-if="detailLoading" role="status">Memuat topologi…</p>
            <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
            <TopologyMap v-if="!opened && !detailLoading" :document="emptyMap" :selected="null" :selectable="false" />
            <template v-if="opened">
                <div class="gis-state"><span class="gis-badge">{{ creating ? 'Draft baru' : detail?.state === 'archived' ? 'Diarsipkan' : 'Versi ' + detail?.version }}</span><span v-if="dirty" class="gis-warning" role="status">Perubahan belum disimpan</span><span v-if="detail" class="gis-note">Diperbarui {{ displayTopologyTime(detail.updated_at) }}</span><div class="gis-actions"><button v-if="detail" type="button" class="secondary-button" :disabled="busy" @click="loadDetail(detail.id)">Muat ulang</button><button type="button" class="secondary-button" :disabled="busy" @click="close">Tutup</button></div></div>
                <TopologyMap :key="detail?.id ?? 'draft'" :document="draft" :selected="mapEnclosureId" :selected-component="mapComponentId"
                    :disabled="busy" :editable="editable" :link="linkId" :services="detail?.services"
                    :observation="detail && detail.state==='active' && canObserve && !dirty ? {organization,id:detail.id,version:detail.version} : null"
                    @link="selectLink" @route="setRoute" @locate="locate" @select="selectEnclosure" @component="selectConnection" />
                <dl v-if="detail && !dirty" class="gis-metrics"><div><dt>Output tercatat</dt><dd>{{ detail.capacity.total_outputs }}</dd></div><div><dt>Terhubung / kosong</dt><dd>{{ detail.capacity.occupied_outputs }} / {{ detail.capacity.free_outputs }}</dd></div><div><dt>Layanan dipetakan</dt><dd>{{ detail.capacity.mapped_services }}</dd></div><div><dt>Aktif administratif</dt><dd>{{ detail.capacity.active_services }}</dd></div></dl>
                <form ref="metadataForm" class="gis-metadata gis-grid" @submit.prevent="save"><label class="gis-span-two">Nama topologi<input v-model="draft.name" required maxlength="100" :disabled="disabledEditor" aria-label="Nama topologi"></label><label>Referensi OLT<input v-model="draft.olt_ref" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.:\/\-]*" :disabled="disabledEditor" aria-label="Referensi OLT"></label><label>Referensi PON<input v-model="draft.pon_ref" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.:\/\-]*" :disabled="disabledEditor" aria-label="Referensi PON"></label><button type="submit" class="gis-visually-hidden" tabindex="-1" aria-hidden="true">Simpan</button></form>
                <nav class="gis-tabs" aria-label="Bagian topologi"><button v-for="section in sections" :key="section.id" type="button" class="secondary-button" :aria-pressed="activeSection === section.id" :disabled="busy" @click="chooseSection(section.id)">{{ section.label }}<span v-if="section.count !== null"> · {{ section.count }}</span></button></nav>

                <section v-if="activeSection === 'enclosures'" class="gis-panel" aria-labelledby="gis-locations-heading">
                    <div class="admin-heading"><h4 id="gis-locations-heading">Lokasi dan enclosure</h4><button v-if="editable" type="button" class="secondary-button" :disabled="busy || enclosures.length >= 128" @click="addEnclosure">Tambah lokasi</button></div>
                    <label class="gis-select">Lokasi dipilih<select :value="enclosureId" aria-label="Lokasi dipilih" @change="selectEnclosure(($event.target as HTMLSelectElement).value)" :disabled="busy"><option v-for="row in enclosures" :key="row.id" :value="row.id">{{ row.label }} · {{ enclosureLabels[row.kind] }}</option></select></label>
                    <template v-if="selectedEnclosure">
                        <fieldset class="gis-editor" :disabled="disabledEditor"><legend>{{ selectedEnclosure.id }}</legend><div class="gis-grid"><label>Nama lokasi<input v-model="selectedEnclosure.label" required maxlength="100" aria-label="Nama lokasi"></label><label>Jenis lokasi<select v-model="selectedEnclosure.kind" aria-label="Jenis lokasi" :disabled="nodes.some(row => row.kind === 'root' && row.enclosure_id === selectedEnclosure?.id)"><option v-for="(label, kind) in enclosureLabels" :key="kind" :value="kind">{{ label }}</option></select></label><label>Lintang WGS84<input v-model.number="selectedEnclosure.latitude" type="number" min="-90" max="90" step="any" placeholder="Kosong bila belum diketahui" aria-label="Lintang lokasi"></label><label>Bujur WGS84<input v-model.number="selectedEnclosure.longitude" type="number" min="-180" max="180" step="any" placeholder="Kosong bila belum diketahui" aria-label="Bujur lokasi"></label></div><p class="gis-note">Koordinat diisi berpasangan. Lokasi tanpa koordinat tetap tersimpan dan dapat dipilih lewat daftar.</p></fieldset>
                        <div v-if="selectedCapacity" class="gis-capacity"><strong>Kapasitas lokasi · versi {{ detail?.version }}</strong><p>{{ selectedCapacity.occupied_outputs }} output terhubung, {{ selectedCapacity.free_outputs }} siap · {{ selectedCapacity.reserved_outputs }} cadangan · {{ selectedCapacity.faulty_outputs }} rusak · {{ selectedCapacity.descendant_terminals }} terminal di bawahnya · {{ selectedCapacity.mapped_services }} layanan dipetakan.</p></div>
                        <div class="gis-table-wrap"><table><thead><tr><th scope="col">Komponen pada lokasi</th><th scope="col">Jenis</th><th scope="col">Aksi</th></tr></thead><tbody><tr v-for="row in selectedEnclosureNodes" :key="row.id"><td>{{ row.label }}<small>{{ row.id }}</small></td><td>{{ nodeLabels[row.kind] }}</td><td><button type="button" class="secondary-button" :disabled="busy" @click="nodeId = row.id; activeSection = 'nodes'">Buka komponen</button></td></tr><tr v-if="!selectedEnclosureNodes.length"><td colspan="3">Belum ada komponen pada lokasi ini.</td></tr></tbody></table></div>
                        <button v-if="editable" type="button" class="secondary-button" :disabled="busy || !!selectedEnclosureNodes.length" @click="removeEnclosure">Hapus lokasi dari draft</button><p v-if="editable && selectedEnclosureNodes.length" class="gis-note">Pindahkan atau hapus komponen sebelum menghapus lokasi.</p>
                    </template>
                </section>

                <section v-else-if="activeSection === 'nodes'" class="gis-panel" aria-labelledby="gis-components-heading">
                    <div class="admin-heading"><h4 id="gis-components-heading">Komponen dan output</h4><div v-if="editable" class="gis-actions"><button type="button" class="secondary-button" :disabled="busy || nodes.length >= 256 || allOutputs >= 2047" @click="addNode('splitter')">Tambah splitter</button><button type="button" class="secondary-button" :disabled="busy || nodes.length >= 256" @click="addNode('terminal')">Tambah terminal</button></div></div>
                    <label class="gis-select">Komponen dipilih<select :value="nodeId" aria-label="Komponen dipilih" @change="selectConnection(($event.target as HTMLSelectElement).value)" :disabled="busy"><option v-for="row in nodes" :key="row.id" :value="row.id">{{ row.label }} · {{ nodeLabels[row.kind] }} · {{ row.id }}</option></select></label>
                    <template v-if="selectedNode"><fieldset class="gis-editor" :disabled="disabledEditor"><legend>{{ selectedNode.id }}</legend><div class="gis-grid"><label>Nama komponen<input v-model="selectedNode.label" required maxlength="100" aria-label="Nama komponen"></label><label>Lokasi komponen<select v-model="selectedNode.enclosure_id" required aria-label="Lokasi komponen"><option v-for="row in enclosures.filter(row => selectedNode?.kind !== 'root' || row.kind === 'olt')" :key="row.id" :value="row.id">{{ row.label }}</option></select></label><template v-if="selectedNode.kind === 'splitter'"><label>Jenis splitter<select v-model="selectedNode.splitter_type" aria-label="Jenis splitter" @change="changeSplitter"><option value="plc">PLC · 1:N</option><option value="fbt">FBT · rasio khusus</option></select></label><label>Jumlah output<input :value="selectedNode.outputs?.length" type="number" required min="2" max="128" step="1" aria-label="Jumlah output splitter" @change="resizeOutputs"></label></template></div>
                        <p v-if="selectedNode.kind === 'root'" class="gis-note">PON memiliki port output <strong>out</strong>. Komponen ini menjadi awal semua jalur.</p>
                        <template v-if="selectedNode.kind === 'splitter'"><p v-if="selectedNode.splitter_type === 'fbt'" class="gis-note" :class="{ 'gis-warning': Math.abs(ratioTotal(selectedNode) - 100) > 0.000001 }">Total rasio {{ ratioTotal(selectedNode).toLocaleString('id-ID', { maximumFractionDigits: 6 }) }}% · harus 100%.</p><p v-else class="gis-note">PLC 1:{{ selectedNode.outputs?.length }} membagi rasio secara merata. Loss untuk setiap kanal diisi pada simulasi optik.</p><div class="gis-table-wrap"><table><thead><tr><th scope="col">Port output</th><th v-if="selectedNode.splitter_type === 'fbt'" scope="col">Rasio (%)</th><th scope="col">Status port</th><th scope="col">Sambungan dalam draft</th></tr></thead><tbody><tr v-for="(output, index) in selectedNode.outputs" :key="index"><td><input v-model="output.port" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*" :disabled="outputOccupied(selectedNode.id, output.port)" :aria-label="'Nama output ' + (index + 1)"></td><td v-if="selectedNode.splitter_type === 'fbt'"><input v-model.number="output.ratio_percent" type="number" required min="0.000001" max="100" step="any" :aria-label="'Rasio output ' + (index + 1)"></td><td><select :value="output.state ?? 'available'" :disabled="outputOccupied(selectedNode.id, output.port)" :aria-label="'Status port output ' + (index + 1)" @change="changeOutputState(output, $event)"><option value="available">Tersedia</option><option value="reserved">Dicadangkan</option><option value="faulty">Rusak</option></select></td><td>{{ draft.links.find(link => link.from === selectedNode?.id && link.port === output.port)?.to ? nodeLabel(draft.links.find(link => link.from === selectedNode?.id && link.port === output.port)!.to) : 'Kosong' }}</td></tr></tbody></table></div><p class="gis-note">Lepas sambungan sebelum mengganti nama atau menghapus output yang sudah terhubung.</p></template>
                    </fieldset><p v-if="selectedNode.kind !== 'root' && !draft.links.some(link => link.to === selectedNode?.id)" class="gis-warning">Komponen ini belum terhubung ke PON. Tambahkan sambungan sebelum menyimpan.</p><div v-if="selectedNodeCapacity" class="gis-capacity"><strong>Kapasitas komponen · versi {{ detail?.version }}</strong><p>{{ selectedNodeCapacity.occupied_outputs }} output terhubung / {{ selectedNodeCapacity.free_outputs }} siap · {{ selectedNodeCapacity.reserved_outputs }} cadangan · {{ selectedNodeCapacity.faulty_outputs }} rusak · {{ selectedNodeCapacity.descendant_terminals }} terminal · {{ selectedNodeCapacity.mapped_services }} layanan dipetakan.</p></div><button v-if="editable && selectedNode.kind !== 'root'" type="button" class="secondary-button" :disabled="busy || nodeUsed(selectedNode)" @click="removeNode">Hapus komponen dari draft</button><p v-if="editable && selectedNode.kind !== 'root' && nodeUsed(selectedNode)" class="gis-note">Lepas sambungan dan pemetaan layanan terlebih dahulu untuk menghapus komponen.</p></template>
                </section>

                <section v-else-if="activeSection === 'links'" class="gis-panel" aria-labelledby="gis-links-heading">
                    <div class="admin-heading"><h4 id="gis-links-heading">Sambungan dan rute serat</h4><button v-if="editable" type="button" class="secondary-button" :disabled="busy || draft.links.length >= 512 || nodes.length < 2" @click="addLink">Tambah sambungan</button></div>
                    <p v-if="!draft.links.length" class="gis-note">Belum ada sambungan. Tambahkan splitter atau terminal, lalu hubungkan dari output PON.</p>
                    <label v-else class="gis-select">Sambungan dipilih<select :value="linkId" aria-label="Sambungan dipilih" @change="selectLink(($event.target as HTMLSelectElement).value)" :disabled="busy"><option v-for="row in draft.links" :key="row.id" :value="row.id">{{ row.id }} · {{ nodeLabel(row.from) }} → {{ nodeLabel(row.to) }}</option></select></label>
                    <template v-if="selectedLink"><fieldset class="gis-editor" :disabled="disabledEditor"><legend>{{ selectedLink.id }}</legend><div class="gis-grid"><label>Komponen asal<select v-model="selectedLink.from" required aria-label="Komponen asal sambungan" @change="changeLinkFrom"><option value="">Pilih asal</option><option v-for="row in nodes.filter(row => row.kind !== 'terminal')" :key="row.id" :value="row.id">{{ row.label }} · {{ row.id }}</option></select></label><label>Output asal<select v-model="selectedLink.port" required aria-label="Output asal sambungan"><option value="">Pilih output</option><option v-for="port in nodePorts(nodes.find(node => node.id === selectedLink?.from))" :key="port" :value="port" :disabled="outputOccupied(selectedLink.from, port, selectedLink.id) || !outputAvailable(nodes.find(node => node.id === selectedLink?.from), port)">{{ port }}</option></select></label><label>Komponen tujuan<select v-model="selectedLink.to" required aria-label="Komponen tujuan sambungan"><option value="">Pilih tujuan</option><option v-for="row in nodes.filter(row => row.kind !== 'root')" :key="row.id" :value="row.id" :disabled="row.id === selectedLink.from || targetOccupied(row.id, selectedLink.id)">{{ row.label }} · {{ row.id }}</option></select></label><label>Panjang fisik (m), opsional<input v-model.number="selectedLink.physical_length_m" type="number" min="0" max="10000000" step="any" aria-label="Panjang fisik sambungan" placeholder="Isi dari pengukuran / catatan"></label></div><p class="gis-note">Panjang kabel dicatat terpisah dari koordinat rute. Nilai ini tidak otomatis menentukan loss optik.</p>
                        <div class="gis-actions"><button v-if="!selectedLink.geometry" type="button" class="secondary-button" @click="addRoute">Tambah rute dari koordinat lokasi</button><template v-else><button type="button" class="secondary-button" :disabled="selectedLink.geometry.coordinates.length >= 64" @click="addWaypoint">Tambah titik antara</button><button type="button" class="secondary-button" @click="removeRoute">Hapus rute dari draft</button></template></div>
                        <template v-if="selectedLink.geometry"><p class="gis-note">Urutan rute dari awal ke akhir, maksimal 64 titik. Titik awal/akhir dapat disesuaikan dengan hasil survei.</p><div class="gis-table-wrap"><table><thead><tr><th scope="col">Titik</th><th scope="col">Bujur</th><th scope="col">Lintang</th><th scope="col">Aksi</th></tr></thead><tbody><tr v-for="(coordinate, index) in selectedLink.geometry.coordinates" :key="index"><th scope="row">{{ index + 1 }}</th><td><input v-model.number="coordinate[0]" type="number" required min="-180" max="180" step="any" :aria-label="'Bujur titik rute ' + (index + 1)"></td><td><input v-model.number="coordinate[1]" type="number" required min="-90" max="90" step="any" :aria-label="'Lintang titik rute ' + (index + 1)"></td><td><button type="button" class="secondary-button" :disabled="selectedLink.geometry.coordinates.length <= 2" :aria-label="'Hapus titik rute ' + (index + 1)" @click="selectedLink.geometry.coordinates.splice(index, 1)">Hapus</button></td></tr></tbody></table></div></template>
                    </fieldset><button v-if="editable" type="button" class="secondary-button" :disabled="busy" @click="removeLink">Hapus sambungan dari draft</button></template>
                </section>

                <section v-else-if="activeSection === 'assignments'" class="gis-panel" aria-labelledby="gis-services-heading">
                    <div class="admin-heading"><h4 id="gis-services-heading">Pemetaan layanan ke terminal</h4></div><p class="gis-note">Pemetaan dokumentasi tidak memindahkan identitas pelanggan atau mengubah akses layanan.</p>
                    <div v-if="draft.assignments.length" class="gis-table-wrap"><table><thead><tr><th scope="col">Terminal</th><th scope="col">Layanan</th><th scope="col">Status</th><th v-if="editable" scope="col">Aksi</th></tr></thead><tbody><tr v-for="row in draft.assignments" :key="row.terminal"><td>{{ nodeLabel(row.terminal) }}</td><td>{{ serviceLabel(row.subscription_id) }}<small>{{ row.subscription_id }}</small></td><td>{{ assignmentAttention(row.terminal, row.subscription_id) ? 'Perlu ditinjau: layanan tidak aktif' : detail?.services.find(service => service.subscription_id === row.subscription_id)?.status ?? 'Pemetaan dalam draft' }}</td><td v-if="editable"><button type="button" class="secondary-button" :disabled="busy" :aria-label="'Lepas pemetaan ' + row.terminal" @click="unassign(row.terminal)">Lepas pemetaan</button></td></tr></tbody></table></div><p v-else class="gis-note">Belum ada layanan yang dipetakan.</p>
                    <template v-if="editable"><form class="gis-search" @submit.prevent="loadCandidates(1, true)"><label>Cari layanan<input v-model="candidateQuery" type="search" maxlength="100" :disabled="busy || candidateLoading" placeholder="ID layanan atau nama paket" aria-label="Cari layanan topologi"></label><button type="submit" class="secondary-button" :disabled="busy || candidateLoading">Cari</button></form><p v-if="candidateLoading" role="status">Memuat pilihan layanan…</p><p v-if="candidateError" role="alert" class="form-error">{{ candidateError }}</p><div class="gis-grid"><label>Terminal pemetaan<select v-model="assignmentTerminal" :disabled="busy || !terminals.length" aria-label="Terminal pemetaan"><option value="">Pilih terminal</option><option v-for="row in terminals" :key="row.id" :value="row.id">{{ row.label }} · {{ row.id }}</option></select></label><label>Layanan untuk terminal<select v-model="candidateId" :disabled="busy || candidateLoading || !candidates?.data.length" aria-label="Layanan untuk terminal"><option value="">Pilih layanan</option><option v-for="row in candidates?.data ?? []" :key="row.id" :value="row.id" :disabled="assignedElsewhere(row)">{{ row.product_name }} · {{ row.id.slice(0, 12) }} · {{ row.status }}{{ assignedElsewhere(row) ? ' · sudah dipetakan' : '' }}</option></select></label></div><div v-if="candidates && candidates.last_page > 1" class="admin-pagination" aria-label="Halaman pilihan layanan"><button type="button" class="secondary-button" :disabled="busy || candidateLoading || candidates.current_page <= 1" @click="loadCandidates(candidates.current_page - 1)">Sebelumnya</button><span>{{ candidates.current_page }} / {{ candidates.last_page }} · {{ candidates.total }} layanan</span><button type="button" class="secondary-button" :disabled="busy || candidateLoading || candidates.current_page >= candidates.last_page" @click="loadCandidates(candidates.current_page + 1)">Berikutnya</button></div><p v-if="candidates && !candidates.data.length" class="gis-note">Tidak ada layanan yang sesuai. Layanan yang dipetakan ke topologi lain tidak ditawarkan.</p><button type="button" class="secondary-button" :disabled="busy || !assignmentTerminal || !candidateId" @click="assign">Terapkan pemetaan ke draft</button></template>
                </section>



                <section v-else-if="activeSection === 'history' && canAudit" class="gis-panel" aria-labelledby="gis-history-heading"><div class="admin-heading"><h4 id="gis-history-heading">Riwayat revisi</h4><button type="button" class="secondary-button" :disabled="busy || historyLoading" @click="loadHistory(history?.current_page ?? 1)">Muat riwayat</button></div><p v-if="historyLoading" role="status">Memuat riwayat…</p><p v-if="historyError" role="alert" class="form-error">{{ historyError }}</p><div v-if="history?.data.length" class="gis-table-wrap"><table><thead><tr><th scope="col">Versi / waktu</th><th scope="col">Alasan</th><th scope="col">Isi revisi</th></tr></thead><tbody><tr v-for="row in history.data" :key="row.version"><td>v{{ row.version }} · {{ row.state === 'archived' ? 'arsip' : 'aktif' }}<small>{{ displayTopologyTime(row.created_at) }}</small></td><td>{{ row.reason }}<small>Pelaku {{ row.actor_id ?? 'Tidak tersedia' }}</small></td><td>{{ row.document.enclosures.length }} lokasi · {{ row.document.nodes.length }} komponen · {{ row.document.assignments.length }} pemetaan<button type="button" class="secondary-button" :disabled="busy" @click="historyPreview = row">Lihat denah revisi</button></td></tr></tbody></table></div><div v-if="history && history.last_page > 1" class="admin-pagination" aria-label="Halaman riwayat topologi"><button type="button" class="secondary-button" :disabled="busy || historyLoading || history.current_page <= 1" @click="loadHistory(history.current_page - 1)">Sebelumnya</button><span>{{ history.current_page }} / {{ history.last_page }}</span><button type="button" class="secondary-button" :disabled="busy || historyLoading || history.current_page >= history.last_page" @click="loadHistory(history.current_page + 1)">Berikutnya</button></div><aside v-if="historyPreview" class="gis-history-preview"><div class="admin-heading"><strong>Denah revisi {{ historyPreview.version }} · {{ historyPreview.document.name }}</strong><button type="button" class="secondary-button" @click="historyPreview = null">Tutup pratinjau</button></div><TopologyMap :document="historyPreview.document" :selected="null" :selectable="false" /><p class="gis-note">Pratinjau revisi tidak mengubah draft atau versi tersimpan.</p></aside></section>

                <section v-if="opticalSeed && opticalVisited" v-show="activeSection === 'optical'" class="gis-panel"><p v-if="dirty" class="gis-warning">Simulasi memakai versi {{ detail?.version }} yang tersimpan. Simpan perubahan topologi untuk mengimpor versi baru.</p><OpticalWorkspace ref="opticalEditor" :organization="organization" :disabled="busy" :topology-seed="opticalSeed" /></section>

                <section v-if="canObserve && detail && evidenceVisited" v-show="activeSection === 'evidence'" class="gis-panel"><TopologyEvidence ref="evidenceEditor" :organization="organization" :detail="detail" :disabled="props.disabled || detailLoading || saving" :draft-dirty="dirty" :selected-component="nodeId" @select="selectEvidenceComponent" @busy="evidenceBusy = $event" /></section>

                <section v-if="canObserve && detail && telemetryVisited" v-show="activeSection === 'telemetry'" class="gis-panel"><TopologyTelemetry v-model:source="telemetrySource" :organization="organization" :detail="detail" :active="activeSection === 'telemetry'" :disabled="busy" :draft-dirty="dirty" :selected-component="telemetryComponentId ?? nodeId" @select="selectTelemetryComponent" /></section>

                <div v-if="editable" class="gis-save"><p v-if="unconnected.length" class="gis-warning">{{ unconnected.length }} komponen belum terhubung: {{ unconnected.map(row => row.label).join(', ') }}.</p><label>Alasan perubahan<textarea v-model="reason" maxlength="500" rows="2" :disabled="busy" placeholder="Jelaskan penambahan, koreksi jalur, atau perubahan pemetaan" aria-label="Alasan perubahan topologi"></textarea></label><div class="gis-actions"><button type="button" :disabled="busy || (!creating && !dirty) || !reason.trim()" @click="save">{{ saving ? 'Menyimpan…' : creating ? 'Simpan topologi baru' : 'Simpan perubahan topologi' }}</button><button v-if="detail" type="button" class="secondary-button" :disabled="busy || dirty || !!detail.document.assignments.length || !reason.trim()" @click="archive">Arsipkan topologi</button></div><p v-if="detail?.document.assignments.length" class="gis-note">Arsip tersedia setelah seluruh pemetaan layanan dilepas dan perubahan disimpan.</p></div>
            </template>
        </template>
    </section>
</template>

<style scoped>
.gis-workspace { font-size: 14px; min-width: 0; }
.gis-workspace h4 { font-size: 15px; margin: 0; }
.gis-workspace input, .gis-workspace select, .gis-workspace textarea { width: 100%; min-width: 0; min-height: 39px; padding: 7px 9px; border: 1px solid #81968d; border-radius: 6px; background: var(--surface); color: var(--ink); font: inherit; }
.gis-workspace input:disabled, .gis-workspace select:disabled, .gis-workspace textarea:disabled { background: var(--soft); color: var(--sub); }
.gis-workspace input:focus-visible, .gis-workspace select:focus-visible, .gis-workspace textarea:focus-visible, .gis-table-wrap:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
.gis-workspace label { display: grid; gap: 4px; font-size: 12px; font-weight: 600; min-width: 0; }
.gis-picker { display: flex; align-items: end; gap: 10px; margin: 16px 0 10px; }
.gis-picker > label:first-child { width: 125px; }
.gis-grow { flex: 1; }
.gis-actions, .gis-state, .gis-tabs { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.gis-actions button, .gis-tabs button, .gis-table-wrap button, .gis-picker button { min-height: 36px; padding: 6px 10px; font-size: 12px; }
.gis-state { border-top: 1px solid var(--line); padding-top: 15px; margin-top: 12px; }
.gis-state > .gis-actions { margin-left: auto; }
.gis-badge { border: 1px solid var(--line); border-radius: 4px; padding: 3px 7px; background: var(--soft); color: var(--good); font-size: 12px; }
.gis-note { color: var(--sub); font-size: 12px; line-height: 1.6; margin: 8px 0; }
.gis-warning { color: var(--warning); font-size: 12px; line-height: 1.5; }
.gis-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.gis-span-two { grid-column: span 2; }
.gis-metadata { margin: 14px 0 8px; }
.gis-metrics { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 15px 0 0; }
.gis-metrics dt { font-size: 12px; color: var(--sub); }
.gis-metrics dd { font-size: 18px; font-weight: 650; margin: 4px 0 0; font-variant-numeric: tabular-nums; }
.gis-tabs { border-bottom: 1px solid var(--line); padding-bottom: 10px; margin: 12px 0; }
.gis-tabs [aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
.gis-panel { min-width: 0; padding: 6px 0 12px; }
.gis-panel > .admin-heading { margin-bottom: 12px; }
.gis-select { max-width: 100%; margin: 10px 0; }
.gis-editor { border: 1px solid var(--line); border-radius: 6px; padding: 12px; margin: 14px 0; min-width: 0; }
.gis-editor legend { padding: 0 5px; color: var(--sub); font-size: 12px; }
.gis-capacity { border-left: 3px solid #7f9d8b; background: var(--soft); padding: 10px 12px; margin: 12px 0; font-size: 12px; }
.gis-capacity p { margin: 5px 0 0; }
.gis-table-wrap { overflow-x: auto; margin: 12px 0; }
.gis-table-wrap table { width: 100%; border-collapse: collapse; font-size: 12px; text-align: left; }
.gis-table-wrap th, .gis-table-wrap td { padding: 8px 9px; border-bottom: 1px solid var(--line); vertical-align: top; }
.gis-table-wrap th { color: var(--sub); background: var(--soft); font-weight: 600; }
.gis-table-wrap td { min-width: 115px; overflow-wrap: anywhere; }
.gis-table-wrap small { display: block; color: var(--sub); font-size: 11px; margin-top: 4px; overflow-wrap: anywhere; }
.gis-table-wrap input { min-width: 100px; }
.gis-table-wrap td button { margin-top: 4px; }
.gis-search { display: flex; align-items: end; gap: 8px; margin: 14px 0; }
.gis-search label { flex: 1; }
.gis-save { border-top: 1px solid var(--line); padding-top: 15px; margin-top: 14px; }
.gis-save .gis-actions { margin-top: 10px; }
.gis-history-preview { border: 1px solid var(--line); border-radius: 6px; padding: 12px; margin-top: 12px; }
.gis-visually-hidden { position: absolute; width: 1px; height: 1px; padding: 0; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0; }
@media (max-width: 650px) { .gis-picker { flex-wrap: wrap; } .gis-picker > label:first-child { width: 95px; } .gis-picker > .gis-grow { min-width: 175px; } .gis-grid { grid-template-columns: 1fr; } .gis-span-two { grid-column: auto; } .gis-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); } .gis-state > .gis-actions { margin-left: 0; width: 100%; } }
</style>
