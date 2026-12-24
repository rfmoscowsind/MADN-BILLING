<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { request } from './api';
import type { OpticalTopologySeed } from './topology';

type NumericInput = number | '';
type Direction = 'downstream' | 'upstream';
type LossMode = 'excess' | 'insertion';
type OutputDraft = { port: string; ratio: NumericInput; mode: LossMode; loss: NumericInput };
type NodeDraft = { id: string; kind: 'root' | 'splitter' | 'terminal'; splitter: 'plc' | 'fbt'; outputCount: number; outputs: OutputDraft[]; measured: NumericInput };
type LinkDraft = { key: number; from: string; port: string; to: string; loss: NumericInput };
type Draft = {
    name: string; direction: Direction; wavelength: NumericInput; tx: NumericInput;
    receiverMin: NumericInput; receiverMax: NumericInput; margin: NumericInput; root: string;
    nodes: NodeDraft[]; links: LinkDraft[];
};
type OutputInput = { port: string; ratio_percent?: number; excess_loss_db?: number; insertion_loss_db?: number };
type NodeInput = { id: string; kind: 'root' | 'splitter' | 'terminal'; splitter_type?: 'plc' | 'fbt'; outputs?: OutputInput[] };
type ScenarioInput = {
    wavelength_nm: number; direction: Direction; tx_dbm: number; receiver_min_dbm: number;
    receiver_max_dbm: number; required_margin_db: number; root: string; nodes: NodeInput[];
    links: { from: string; port: string; to: string; loss_db: number }[];
    measurements: { terminal: string; received_dbm: number }[];
};
type BudgetStatus = 'within_budget' | 'margin_low' | 'below_sensitivity' | 'overload';
type Measurement = {
    received_dbm: number; delta_db: number; unexplained_loss_db: number;
    receiver_margin_db: number; overload_headroom_db: number; remaining_margin_db: number; status: BudgetStatus;
};
type BudgetHop = {
    from: string; to: string; output_node: string; output_port: string;
    link_loss_db: number; split_loss_db: number; loss_basis: 'none' | 'ratio_plus_excess' | 'specified_insertion';
    ratio_percent: number | null; ideal_split_loss_db: number | null;
    cumulative_loss_db: number; estimated_rx_dbm: number;
};
type BudgetPath = {
    terminal: string; transmitter: string; receiver: string; hops: BudgetHop[];
    link_loss_db: number; split_loss_db: number; total_loss_db: number; estimated_rx_dbm: number;
    receiver_margin_db: number; overload_headroom_db: number; remaining_margin_db: number;
    status: BudgetStatus; measurement: Measurement | null;
};
type BudgetResult = {
    wavelength_nm: number; direction: Direction; model: 'theoretical' | 'specified' | 'mixed'; root: string;
    tx_dbm: number; receiver_min_dbm: number; receiver_max_dbm: number; required_margin_db: number;
    paths: BudgetPath[]; unused_ports: { node: string; port: string }[];
};
type Baseline = { name: string; input: ScenarioInput; result: BudgetResult | null };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean; topologySeed?: OpticalTopologySeed | null }>();
const canRead = computed(() => props.organization.permissions.includes('network.read'));
const form = ref<HTMLFormElement | null>(null);
let nextNode = 2;
let nextLink = 2;
let activeVersion = 0;
let baselineVersion = 0;
let disposed = false;
function makeNode(id: string, kind: NodeDraft['kind']): NodeDraft {
    return { id, kind, splitter: 'plc', outputCount: kind === 'splitter' ? 2 : 0,
        outputs: kind === 'splitter' ? [1, 2].map((port): OutputDraft => ({ port: 'p' + port, ratio: '', mode: 'excess', loss: '' })) : [], measured: '' };
}
function emptyDraft(): Draft {
    return { name: '', direction: 'downstream', wavelength: '', tx: '', receiverMin: '', receiverMax: '', margin: '', root: 'root',
        nodes: [makeNode('root', 'root'), makeNode('terminal-1', 'terminal')],
        links: [{ key: 1, from: 'root', port: 'out', to: 'terminal-1', loss: '' }] };
}
const draft = ref<Draft>(emptyDraft());
const pristine = ref(JSON.stringify(draft.value));
const result = ref<BudgetResult | null>(null);
const calculatedInput = ref<ScenarioInput | null>(null);
const baseline = ref<Baseline | null>(null);
const loading = ref(false);
const baselineLoading = ref(false);
const error = ref('');
const baselineError = ref('');
const example = ref(false);
const channelNotice = ref(false);
const seedName = ref('');
const busy = computed(() => props.disabled || loading.value || baselineLoading.value);
defineExpose({ hasDraftChanges: () => JSON.stringify(draft.value) !== pristine.value || baseline.value !== null });
const splitters = computed(() => draft.value.nodes.filter(node => node.kind === 'splitter'));
const terminals = computed(() => draft.value.nodes.filter(node => node.kind === 'terminal'));
const sources = computed(() => draft.value.nodes.filter(node => node.kind !== 'terminal'));
const receivers = computed(() => draft.value.nodes.filter(node => node.kind !== 'root'));
const sameOpticalContext = computed(() => baseline.value?.input.direction === calculatedInput.value?.direction
    && baseline.value?.input.wavelength_nm === calculatedInput.value?.wavelength_nm);
const comparison = computed(() => {
    const current = new Map((result.value?.paths ?? []).map(path => [path.terminal, path]));
    const previous = new Map((baseline.value?.result?.paths ?? []).map(path => [path.terminal, path]));
    return [...new Set([...current.keys(), ...previous.keys()])].map(terminal => ({
        terminal, current: current.get(terminal) ?? null, baseline: previous.get(terminal) ?? null,
    }));
});
const statuses: Record<BudgetStatus, string> = {
    within_budget: 'Memenuhi margin', margin_low: 'Cadangan rendah', below_sensitivity: 'Di bawah sensitivitas', overload: 'Daya berlebih',
};

function invalidate(): void { activeVersion++; result.value = null; calculatedInput.value = null; loading.value = false; error.value = ''; }
function reset(): void {
    invalidate(); baselineVersion++; baseline.value = null; baselineLoading.value = false; baselineError.value = '';
    nextNode = 2; nextLink = 2; example.value = false; channelNotice.value = false; seedName.value = ''; draft.value = emptyDraft();
    pristine.value = JSON.stringify(draft.value);
}
function importTopology(): void {
    const seed = props.topologySeed;
    reset();
    if (!seed) return;
    draft.value = {
        ...emptyDraft(), name: seed.name, root: seed.root,
        nodes: seed.nodes.map(node => ({ ...makeNode(node.id, node.kind),
            ...(node.kind === 'splitter' ? {
                splitter: node.splitter_type ?? 'plc', outputCount: node.outputs?.length ?? 0,
                outputs: (node.outputs ?? []).map(output => ({ port: output.port, ratio: output.ratio_percent ?? '', mode: 'excess' as const, loss: '' as const })),
            } : {}),
        })),
        links: seed.links.map((link, index) => ({ key: index + 1, from: link.from, port: link.port, to: link.to, loss: '' })),
    };
    nextLink = seed.links.length + 1;
    seedName.value = seed.name;
    pristine.value = JSON.stringify(draft.value);
}
watch(() => props.organization.id + ':' + canRead.value, reset);
watch(() => props.topologySeed?.key, importTopology, { immediate: true });
watch(draft, invalidate, { deep: true });
onBeforeUnmount(() => { disposed = true; activeVersion++; baselineVersion++; });

function number(value: NumericInput, label: string): number {
    if (value === '' || !Number.isFinite(Number(value))) throw new Error('Isi ' + label + ' dengan angka.');
    return Number(value);
}
function input(): ScenarioInput {
    return {
        wavelength_nm: number(draft.value.wavelength, 'panjang gelombang'), direction: draft.value.direction,
        tx_dbm: number(draft.value.tx, 'daya pemancar'), receiver_min_dbm: number(draft.value.receiverMin, 'sensitivitas penerima'),
        receiver_max_dbm: number(draft.value.receiverMax, 'batas maksimum penerima'), required_margin_db: number(draft.value.margin, 'margin wajib'), root: draft.value.root,
        nodes: draft.value.nodes.map(node => node.kind !== 'splitter' ? { id: node.id, kind: node.kind } : {
            id: node.id, kind: node.kind, splitter_type: node.splitter,
            outputs: node.outputs.map(output => ({ port: output.port,
                ...(node.splitter === 'fbt' ? { ratio_percent: number(output.ratio, 'rasio ' + node.id + '/' + output.port) } : {}),
                ...(output.mode === 'insertion'
                    ? { insertion_loss_db: number(output.loss, 'insertion loss ' + node.id + '/' + output.port) }
                    : { excess_loss_db: number(output.loss, 'excess loss ' + node.id + '/' + output.port) }),
            })),
        }),
        links: draft.value.links.map(link => ({ from: link.from, port: link.port, to: link.to, loss_db: number(link.loss, 'loss sambungan') })),
        measurements: terminals.value.filter(node => node.measured !== '').map(node => ({ terminal: node.id, received_dbm: number(node.measured, 'hasil OPM') })),
    };
}
async function calculate(asBaseline = false): Promise<void> {
    if (busy.value || !canRead.value || !form.value?.reportValidity()) return;
    let payload: ScenarioInput;
    try { payload = input(); }
    catch (reason) { error.value = reason instanceof Error ? reason.message : 'Periksa skenario.'; return; }
    const organization = props.organization.id;
    const version = asBaseline ? ++baselineVersion : ++activeVersion;
    if (asBaseline) {
        baseline.value = { name: draft.value.name.trim() || 'Skenario pembanding', input: structuredClone(payload), result: null };
        baselineLoading.value = true; baselineError.value = '';
    } else { loading.value = true; result.value = null; calculatedInput.value = null; error.value = ''; }
    try {
        const response = await request<BudgetResult>('/organizations/' + organization + '/network/optical/calculate', 'POST', payload);
        if (disposed || props.organization.id !== organization || !canRead.value || version !== (asBaseline ? baselineVersion : activeVersion)) return;
        if (!response) throw new Error('Hasil perhitungan tidak tersedia.');
        channelNotice.value = false;
        if (asBaseline && baseline.value) baseline.value.result = response;
        else { result.value = response; calculatedInput.value = payload; }
    } catch (reason) {
        if (disposed || props.organization.id !== organization || version !== (asBaseline ? baselineVersion : activeVersion)) return;
        const message = reason instanceof Error ? reason.message : 'Perhitungan belum dapat dilakukan.';
        if (asBaseline) baselineError.value = message;
        else error.value = message;
    } finally {
        if (!disposed && props.organization.id === organization && version === (asBaseline ? baselineVersion : activeVersion)) {
            if (asBaseline) baselineLoading.value = false;
            else loading.value = false;
        }
    }
}
function addNode(kind: 'splitter' | 'terminal'): void {
    if (busy.value || draft.value.nodes.length >= 256) return;
    let id = kind + '-' + nextNode++;
    while (draft.value.nodes.some(node => node.id === id)) id = kind + '-' + nextNode++;
    draft.value.nodes.push(makeNode(id, kind));
}
function removeNode(id: string): void {
    if (busy.value || id === draft.value.root) return;
    draft.value.nodes = draft.value.nodes.filter(node => node.id !== id);
    draft.value.links = draft.value.links.filter(link => link.from !== id && link.to !== id);
}
function ports(id: string): string[] {
    const node = draft.value.nodes.find(row => row.id === id);
    return node?.kind === 'root' ? ['out'] : node?.outputs.map(output => output.port) ?? [];
}
function portUsed(from: string, port: string, except: number): boolean {
    return draft.value.links.some(link => link.key !== except && link.from === from && link.port === port);
}
function targetUsed(to: string, except: number): boolean { return draft.value.links.some(link => link.key !== except && link.to === to); }
function changeLinkSource(link: LinkDraft): void {
    link.port = ports(link.from).find(port => !portUsed(link.from, port, link.key)) ?? '';
    if (link.to === link.from) link.to = '';
}
function addLink(): void {
    if (busy.value || draft.value.links.length >= 512) return;
    const source = sources.value.find(node => ports(node.id).some(port => !portUsed(node.id, port, -1)));
    const target = receivers.value.find(node => node.id !== source?.id && !targetUsed(node.id, -1));
    draft.value.links.push({ key: nextLink++, from: source?.id ?? '', port: source ? ports(source.id).find(port => !portUsed(source.id, port, -1)) ?? '' : '', to: target?.id ?? '', loss: '' });
}
function resizeOutputs(node: NodeDraft): void {
    const count = Number(node.outputCount);
    if (!Number.isInteger(count) || count < 2 || count > 128) { node.outputCount = node.outputs.length; return; }
    node.outputs = Array.from({ length: count }, (_, index): OutputDraft => node.outputs[index] ?? { port: 'p' + (index + 1), ratio: '', mode: 'excess', loss: '' });
    draft.value.links = draft.value.links.filter(link => link.from !== node.id || node.outputs.some(output => output.port === link.port));
}
function ratioTotal(node: NodeDraft): number { return node.outputs.reduce((sum, output) => sum + (output.ratio === '' ? 0 : Number(output.ratio)), 0); }
function disconnected(id: string): boolean { return !draft.value.links.some(link => link.to === id); }
function changeChannel(): void {
    if (busy.value) return;
    draft.value.tx = ''; draft.value.receiverMin = ''; draft.value.receiverMax = '';
    for (const node of draft.value.nodes) {
        node.measured = '';
        for (const output of node.outputs) output.loss = '';
    }
    for (const link of draft.value.links) link.loss = '';
    invalidate();
    channelNotice.value = true;
}
function format(value: number | null | undefined, unit = 'dB', signed = false): string {
    if (value === null || value === undefined || !Number.isFinite(value)) return '—';
    return (signed && value > 0 ? '+' : '') + value.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + unit;
}
function basis(value: BudgetHop['loss_basis']): string { return value === 'specified_insertion' ? 'Insertion penuh' : value === 'ratio_plus_excess' ? 'Ideal + excess' : 'Tanpa pembagi'; }
function demo(): void {
    if (busy.value) return;
    const root = makeNode('root', 'root'); const plc = makeNode('splitter-1', 'splitter'); const fbt = makeNode('splitter-2', 'splitter');
    plc.outputCount = 4; plc.outputs = [1, 2, 3, 4].map((port): OutputDraft => ({ port: 'p' + port, ratio: '', mode: 'excess', loss: 0.2 }));
    fbt.splitter = 'fbt'; fbt.outputs = [{ port: 'p1', ratio: 20, mode: 'insertion', loss: 8 }, { port: 'p2', ratio: 80, mode: 'excess', loss: 0.2 }];
    const a = makeNode('terminal-A', 'terminal'); a.measured = -17;
    const b = makeNode('terminal-B', 'terminal'); const c = makeNode('terminal-C', 'terminal'); c.measured = -12;
    draft.value = { name: 'Contoh sintetis PLC 1:4 → FBT 20:80', direction: 'downstream', wavelength: 1490, tx: 0, receiverMin: -28, receiverMax: -5, margin: 3, root: 'root',
        nodes: [root, plc, fbt, a, b, c], links: [
            { key: 1, from: 'root', port: 'out', to: plc.id, loss: 1 }, { key: 2, from: plc.id, port: 'p1', to: fbt.id, loss: 0.3 },
            { key: 3, from: plc.id, port: 'p2', to: b.id, loss: 2 }, { key: 4, from: fbt.id, port: 'p1', to: a.id, loss: 1 },
            { key: 5, from: fbt.id, port: 'p2', to: c.id, loss: 2 },
        ] };
    nextNode = 3; nextLink = 6; example.value = true; channelNotice.value = false; seedName.value = '';
}
</script>

<template>
    <section class="optical-workspace" aria-labelledby="optical-heading">
        <div class="admin-heading"><div><h3 id="optical-heading">Kalkulator optical budget</h3><p>Skenario perencanaan · tidak mengubah topologi jaringan.</p></div><div class="optical-actions"><button v-if="topologySeed" type="button" class="secondary-button" :disabled="busy || !canRead" @click="importTopology">Muat ulang topologi</button><button type="button" class="secondary-button" :disabled="busy || !canRead" @click="demo">Contoh sintetis</button><button type="button" class="secondary-button" :disabled="busy || !canRead" @click="reset">Skenario baru</button></div></div>
        <p v-if="!canRead" role="alert" class="form-error">Akses perencanaan jaringan tidak tersedia untuk akun ini.</p>
        <template v-else>
            <p v-if="seedName" class="optical-note">Diimpor dari {{ seedName }}. Isi daya, batas penerima, dan loss untuk kanal yang dipilih. Perubahan simulasi tidak disimpan ke topologi.</p>
            <p v-if="example" class="optical-note">Contoh sintetis untuk mencoba perhitungan. Angka loss, daya, dan batas penerima bukan spesifikasi perangkat.</p>
            <form ref="form" class="optical-form" @submit.prevent="calculate(false)">
                <fieldset :disabled="busy">
                    <legend>Parameter skenario</legend>
                    <div class="optical-grid"><label class="optical-wide">Nama skenario<input v-model="draft.name" maxlength="100" placeholder="Nama pembanding atau jalur"></label><label>Arah<select v-model="draft.direction" aria-label="Arah" @change="changeChannel"><option value="downstream">Downstream · root ke terminal</option><option value="upstream">Upstream · terminal ke root</option></select></label><label>Panjang gelombang (nm)<input v-model.number="draft.wavelength" @change="changeChannel" type="number" required min="400" max="2000" step="1"></label><label>Daya pemancar (dBm)<input v-model.number="draft.tx" type="number" required min="-100" max="50" step="any"></label><label>Sensitivitas penerima (dBm)<input v-model.number="draft.receiverMin" type="number" required min="-100" max="50" step="any"></label><label>Batas atas penerima (dBm)<input v-model.number="draft.receiverMax" type="number" required min="-100" max="50" step="any"></label><label>Margin wajib (dB)<input v-model.number="draft.margin" type="number" required min="0" max="50" step="any"></label></div>
                    <p class="optical-note">Isi loss untuk arah dan panjang gelombang yang dipilih. Daya pemancar dan batas penerima berlaku untuk setiap jalur. {{ draft.direction === 'upstream' ? 'Pada upstream, tiap terminal dihitung sebagai pemancar tersendiri menuju root.' : 'Pada downstream, root menjadi pemancar menuju tiap terminal.' }}</p>
                </fieldset>
                <p v-if="channelNotice" class="optical-note optical-warning" role="status">Arah atau panjang gelombang berubah. Masukkan kembali daya, batas penerima, loss, dan OPM untuk kanal ini.</p>
                <fieldset :disabled="busy">
                    <legend>Splitter dan terminal</legend>
                    <div class="optical-actions"><span>Node pusat: <strong>{{ draft.root }}</strong> · port out</span><button type="button" class="secondary-button" :disabled="draft.nodes.length >= 256" @click="addNode('splitter')">Tambah splitter</button><button type="button" class="secondary-button" :disabled="draft.nodes.length >= 256" @click="addNode('terminal')">Tambah terminal</button></div>
                    <article v-for="node in splitters" :key="node.id" class="optical-node">
                        <div class="optical-node-heading"><strong>{{ node.id }}</strong><span v-if="disconnected(node.id)" class="optical-warning">Belum tersambung</span><button type="button" class="secondary-button" :aria-label="'Hapus ' + node.id" @click="removeNode(node.id)">Hapus</button></div>
                        <div class="optical-grid"><label>Jenis pembagi<select v-model="node.splitter" :aria-label="'Jenis pembagi ' + node.id"><option value="plc">PLC · rasio sama 1:N</option><option value="fbt">FBT · rasio bebas</option></select></label><label>Jumlah output<input v-model.number="node.outputCount" :aria-label="'Jumlah output ' + node.id" type="number" min="2" max="128" step="1" required @change="resizeOutputs(node)"></label></div>
                        <p v-if="node.splitter === 'fbt'" class="optical-note" :class="Math.abs(ratioTotal(node) - 100) > 0.000001 ? 'optical-warning' : ''">Jumlah rasio {{ ratioTotal(node).toLocaleString('id-ID', { maximumFractionDigits: 6 }) }}% · harus 100%.</p><p v-else class="optical-note">PLC 1:{{ node.outputs.length }} · rasio sama per port.</p>
                        <div class="optical-table-wrap"><table><thead><tr><th scope="col">Port</th><th v-if="node.splitter === 'fbt'" scope="col">Rasio (%)</th><th scope="col">Dasar loss</th><th scope="col">Loss (dB)</th></tr></thead><tbody><tr v-for="output in node.outputs" :key="output.port"><th scope="row">{{ output.port }}</th><td v-if="node.splitter === 'fbt'"><input v-model.number="output.ratio" type="number" min="0.000001" max="100" step="any" required :aria-label="'Rasio ' + node.id + ' ' + output.port"></td><td><select v-model="output.mode" :aria-label="'Dasar loss ' + node.id + ' ' + output.port"><option value="excess">Ideal + excess</option><option value="insertion">Insertion penuh</option></select></td><td><input v-model.number="output.loss" type="number" min="0" max="100" step="any" required :aria-label="(output.mode === 'insertion' ? 'Insertion loss ' : 'Excess loss ') + node.id + ' ' + output.port"></td></tr></tbody></table></div>
                        <p class="optical-note">Insertion penuh sudah mencakup pembagian daya. Ideal + excess menambahkan loss pembagian sesuai rasio. Mengurangi port melepas sambungan pada port yang dihapus.</p>
                    </article>
                    <div class="optical-table-wrap"><table class="optical-terminals"><thead><tr><th scope="col">Terminal</th><th scope="col">OPM sisi penerima (dBm), opsional</th><th scope="col">Aksi</th></tr></thead><tbody><tr v-for="node in terminals" :key="node.id"><th scope="row">{{ node.id }}<small v-if="disconnected(node.id)" class="optical-warning">Belum tersambung</small></th><td><input v-model.number="node.measured" type="number" min="-100" max="50" step="any" :aria-label="'OPM ' + node.id" placeholder="Kosong jika belum diukur"></td><td><button type="button" class="secondary-button" :aria-label="'Hapus ' + node.id" @click="removeNode(node.id)">Hapus</button></td></tr></tbody></table></div>
                    <p v-if="!terminals.length" class="optical-warning">Tambahkan setidaknya satu terminal.</p><p class="optical-note">OPM dipasangkan per jalur terminal. Pada upstream, pengukuran diterima di root untuk pemancar terminal tersebut.</p>
                </fieldset>
                <fieldset :disabled="busy">
                    <legend>Sambungan dan loss kabel / manual</legend>
                    <div class="optical-table-wrap"><table class="optical-links"><thead><tr><th scope="col">Dari</th><th scope="col">Port output</th><th scope="col">Ke</th><th scope="col">Loss (dB)</th><th scope="col">Aksi</th></tr></thead><tbody><tr v-for="(link, index) in draft.links" :key="link.key"><td><select v-model="link.from" required :aria-label="'Asal sambungan ' + (index + 1)" @change="changeLinkSource(link)"><option value="">Pilih node</option><option v-for="node in sources" :key="node.id" :value="node.id">{{ node.id }}</option></select></td><td><select v-model="link.port" required :aria-label="'Port sambungan ' + (index + 1)"><option value="">Pilih port</option><option v-for="port in ports(link.from)" :key="port" :value="port" :disabled="portUsed(link.from, port, link.key)">{{ port }}</option></select></td><td><select v-model="link.to" required :aria-label="'Tujuan sambungan ' + (index + 1)"><option value="">Pilih node</option><option v-for="node in receivers" :key="node.id" :value="node.id" :disabled="node.id === link.from || targetUsed(node.id, link.key)">{{ node.id }}</option></select></td><td><input v-model.number="link.loss" type="number" min="0" max="100" step="any" required :aria-label="'Loss sambungan ' + (index + 1)"></td><td><button type="button" class="secondary-button" :aria-label="'Hapus sambungan ' + (index + 1)" @click="draft.links = draft.links.filter(row => row.key !== link.key)">Hapus</button></td></tr></tbody></table></div>
                    <button type="button" class="secondary-button" :disabled="draft.links.length >= 512" @click="addLink">Tambah sambungan</button><p class="optical-note">Hubungkan root, splitter, dan terminal. Tiap port output hanya memiliki satu sambungan; cabang bertingkat dibuat melalui splitter berikutnya.</p>
                </fieldset>
                <div class="optical-actions"><button type="submit" :disabled="busy">{{ loading ? 'Menghitung…' : 'Hitung skenario' }}</button><button type="button" class="secondary-button" :disabled="busy" @click="calculate(true)">{{ baselineLoading ? 'Menghitung pembanding…' : 'Jadikan pembanding' }}</button></div>
            </form>
            <p v-if="error" role="alert" class="form-error">{{ error }}</p>
            <aside v-if="baseline" class="optical-baseline" aria-label="Skenario pembanding"><div class="admin-heading"><strong>{{ baseline.name }}</strong><button type="button" class="secondary-button" :disabled="busy" @click="baselineVersion++; baseline = null; baselineError = ''">Lepas pembanding</button></div><p>{{ baseline.input.direction }} · {{ baseline.input.wavelength_nm }} nm · Tx {{ format(baseline.input.tx_dbm, 'dBm') }} · {{ baseline.input.nodes.length }} node</p><p v-if="baselineLoading" role="status">Menghitung salinan skenario secara terpisah…</p><p v-else-if="baselineError" role="alert" class="form-error">{{ baselineError }}</p><p v-else-if="baseline.result">{{ baseline.result.paths.length }} jalur dihitung. Ubah skenario aktif, lalu hitung untuk membandingkan.</p><p class="optical-note">Pembanding tidak disimpan setelah halaman ditutup. Jalur dipasangkan berdasarkan ID terminal.</p></aside>
            <section v-if="result" class="optical-results" aria-labelledby="optical-results-heading">
                <div class="admin-heading"><h4 id="optical-results-heading">Hasil {{ draft.name || 'skenario aktif' }}</h4><span>{{ result.direction }} · {{ result.wavelength_nm }} nm</span></div><p class="optical-note">Dasar perhitungan: {{ result.model === 'theoretical' ? 'rasio ideal + excess' : result.model === 'specified' ? 'insertion penuh' : 'gabungan sesuai port' }}. Selisih OPM = hasil ukur − perkiraan. Margin tersisa sudah dikurangi margin wajib.</p>
                <p v-if="baseline?.result && !sameOpticalContext" class="optical-note">Arah atau panjang gelombang pembanding berbeda; selisih langsung antarskenario tidak ditampilkan.</p>
                <div class="optical-table-wrap" tabindex="0" aria-label="Hasil optical budget per terminal"><table><thead><tr><th scope="col">Jalur terminal</th><th scope="col">Total loss</th><th scope="col">Perkiraan RX</th><th scope="col">OPM</th><th scope="col">Selisih OPM</th><th scope="col">Margin tersisa</th><th scope="col">Status perkiraan</th><template v-if="baseline?.result"><th scope="col">RX pembanding</th><th scope="col">Selisih skenario</th></template></tr></thead><tbody><tr v-for="row in comparison" :key="row.terminal"><th scope="row">{{ row.terminal }}<small v-if="row.current">{{ row.current.transmitter }} → {{ row.current.receiver }}</small><small v-else>Hanya di pembanding</small></th><td>{{ format(row.current?.total_loss_db) }}</td><td>{{ format(row.current?.estimated_rx_dbm, 'dBm') }}</td><td>{{ format(row.current?.measurement?.received_dbm, 'dBm') }}<small v-if="row.current?.measurement" :class="'optical-status ' + row.current.measurement.status">{{ statuses[row.current.measurement.status] }}</small></td><td>{{ format(row.current?.measurement?.delta_db, 'dB', true) }}</td><td>{{ format(row.current?.remaining_margin_db) }}</td><td><span v-if="row.current" :class="'optical-status ' + row.current.status">{{ statuses[row.current.status] }}</span><span v-else>—</span></td><template v-if="baseline?.result"><td>{{ format(row.baseline?.estimated_rx_dbm, 'dBm') }}</td><td>{{ format(sameOpticalContext && row.current && row.baseline ? row.current.estimated_rx_dbm - row.baseline.estimated_rx_dbm : null, 'dB', true) }}</td></template></tr></tbody></table></div>
                <details v-for="path in result.paths" :key="path.terminal" class="optical-path"><summary>Rincian {{ path.terminal }} · {{ path.hops.length }} sambungan</summary><p class="optical-note">Kabel/manual {{ format(path.link_loss_db) }} · pembagi {{ format(path.split_loss_db) }} · cadangan terhadap batas atas penerima {{ format(path.overload_headroom_db) }}.</p><div class="optical-table-wrap" tabindex="0" :aria-label="'Rincian loss ' + path.terminal"><table><thead><tr><th scope="col">Sambungan</th><th scope="col">Port pembagi / dasar</th><th scope="col">Kabel/manual</th><th scope="col">Pembagi</th><th scope="col">Akumulasi</th><th scope="col">Daya setelah sambungan</th></tr></thead><tbody><tr v-for="(hop, index) in path.hops" :key="index"><td>{{ hop.from }} → {{ hop.to }}</td><td>{{ hop.output_node }}/{{ hop.output_port }}<small>{{ basis(hop.loss_basis) }}<template v-if="hop.ratio_percent !== null"> · {{ hop.ratio_percent }}%</template></small></td><td>{{ format(hop.link_loss_db) }}</td><td>{{ format(hop.split_loss_db) }}</td><td>{{ format(hop.cumulative_loss_db) }}</td><td>{{ format(hop.estimated_rx_dbm, 'dBm') }}</td></tr></tbody></table></div></details>
                <p v-if="result.unused_ports.length" class="optical-note">Port belum dipakai: {{ result.unused_ports.map(port => port.node + '/' + port.port).join(', ') }}.</p>
            </section>
        </template>
    </section>
</template>

<style scoped>
.optical-workspace { font-size: 13px; }
.optical-workspace h4 { margin: 0; font-size: 15px; }
.optical-workspace .form-error { margin-top: 12px; }
.optical-form { margin-top: 14px; }
.optical-form fieldset { min-width: 0; border: 1px solid var(--line); border-radius: 6px; margin: 12px 0; padding: 12px; }
.optical-form legend { padding: 0 5px; font-weight: 600; }
.optical-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.optical-grid label { display: grid; gap: 4px; min-width: 0; font-size: 12px; font-weight: 600; }
.optical-wide { grid-column: span 2; }
.optical-workspace input, .optical-workspace select { min-height: 38px; width: 100%; min-width: 0; border: 1px solid #81968d; border-radius: 5px; padding: 6px 8px; background: var(--surface); color: var(--ink); font: inherit; font-weight: 400; }
.optical-workspace input:focus-visible, .optical-workspace select:focus-visible, .optical-workspace summary:focus-visible, .optical-table-wrap:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
.optical-workspace button { font-size: 13px; min-height: 38px; padding: 6px 10px; }
.optical-actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.optical-note { font-size: 12px; color: var(--sub); margin-top: 7px; }
.optical-node { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--line); }
.optical-node-heading { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 8px; }
.optical-node-heading button { margin-left: auto; }
.optical-node .optical-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); max-width: 420px; }
.optical-warning { color: var(--warning); }
.optical-table-wrap { width: 100%; overflow-x: auto; margin-top: 10px; }
.optical-table-wrap table { border-collapse: collapse; width: 100%; text-align: left; font-size: 12px; font-variant-numeric: tabular-nums; }
.optical-table-wrap th, .optical-table-wrap td { padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: top; min-width: 105px; }
.optical-table-wrap thead th { color: var(--sub); font-weight: 600; background: var(--soft); }
.optical-table-wrap tbody th { font-weight: 600; }
.optical-table-wrap input { min-width: 95px; }
.optical-table-wrap select { min-width: 125px; }
.optical-table-wrap small { display: block; font-weight: 400; font-size: 11px; margin-top: 3px; }
.optical-links td:first-child, .optical-links td:nth-child(3) { min-width: 145px; }
.optical-baseline { margin: 16px 0; padding: 12px; background: var(--soft); border: 1px solid var(--line); border-radius: 6px; }
.optical-results { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--line); }
.optical-status { display: inline-block; padding: 2px 6px; border-radius: 4px; background: var(--warning-bg); color: #8e301b; font-size: 11px; }
.optical-status.within_budget { background: var(--accent-soft); color: #17633e; }
.optical-status.margin_low { background: var(--warning-bg); color: var(--warning); }
.optical-path { border-top: 1px solid var(--line); margin-top: 12px; padding-top: 9px; }
.optical-path summary { cursor: pointer; font-weight: 600; color: var(--accent); }
@media (max-width: 600px) { .optical-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .optical-wide { grid-column: 1 / -1; } .optical-form fieldset { padding: 10px; } }
@media (max-width: 370px) { .optical-grid { grid-template-columns: 1fr; } .optical-node .optical-grid { grid-template-columns: 1fr; } }
</style>
