<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';
type Cohort = 'due_today' | 'due_soon' | 'grace' | 'overdue' | 'isolation';
type Collection = { invoiced_idr: number; settled_idr: number; outstanding_idr: number; rate_bps: number | null };
type Daily = { date: string; issued_idr: number; received_principal_idr: number; gateway_fee_idr: number; refunded_principal_idr: number; reversed_principal_idr: number };
type Report = { as_of_wib: string; period: { from: string; to: string }; collection: Collection; cohorts: Record<Cohort,{ count: number; service_count: number; amount_idr: number }>; receipts: { principal_idr: number; net_principal_idr: number; gateway_fee_idr: number; unallocated_idr: number; refunded_principal_idr: number; reversed_principal_idr: number; returned_gateway_fee_idr: number }; areas: (Collection & { area_id: string | null; area_name: string })[]; methods: { method: string; count: number; principal_idr: number; gateway_fee_idr: number }[]; daily: Daily[] };
type Invoice = { id: string; subscription_id: string; customer_name: string; due_on: string; net_idr: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; disabled: boolean }>();
const base = '/organizations/' + props.organization.id;
const today = new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
const from = ref(today.slice(0,8)+'01');
const to = ref(today);
const method = ref('');
const area = ref('');
const soon = ref(7);
const report = ref<Report|null>(null);
const areaOptions = ref<{id:string;name:string}[]>([]);
const selected = ref<Cohort|null>(null);
const invoices = ref<Page<Invoice>|null>(null);
const loading = ref(false);
const error = ref('');
const busy = computed(()=>props.disabled||loading.value);
const labels: Record<Cohort,string> = {due_today:'Jatuh tempo hari ini',due_soon:'Segera jatuh tempo',grace:'Masa tenggang',overdue:'Lewat tenggang',isolation:'Isolir karena tagihan'};
const query = () => new URLSearchParams({from:from.value,to:to.value,soon_days:String(soon.value),...(method.value?{method:method.value}:{}),...(area.value?{area_id:area.value}:{})});
const maxAmount = computed(()=>Math.max(1,...(report.value?.daily.flatMap(row=>[row.issued_idr,row.received_principal_idr])??[])));
const rate = (value:number|null) => value===null?'Belum ada tagihan':(value/100).toLocaleString('id-ID',{maximumFractionDigits:2})+'%';
function fail(e:unknown) {error.value=e instanceof Error?e.message:'Ringkasan belum dapat dimuat.';}
async function load() {
    loading.value=true;error.value='';report.value=null;selected.value=null;invoices.value=null;
    try { report.value=await request<Report>(base+'/finance/report?'+query()); }
    catch(e){fail(e);} finally{loading.value=false;}
}
async function openCohort(value:Cohort,page=1) {
    if(busy.value)return;
    loading.value=true;error.value='';selected.value=value;invoices.value=null;
    try { const params=query();params.set('page',String(page));invoices.value=await request<Page<Invoice>>(base+'/finance/cohorts/'+value+'?'+params); }
    catch(e){fail(e);} finally{loading.value=false;}
}
onMounted(async()=>{
    await load();
    if(props.organization.permissions.includes('organization.read')) {
        try { let page=1;do {const result=await request<Page<{id:string;name:string;kind:string}>>(base+'/access-scopes?page='+page);areaOptions.value.push(...(result?.data.filter(row=>row.kind==='area')??[]));if(!result||page>=result.last_page)break;page++;}while(page<=100); }
        catch { /* Report remains usable without the optional area picker. */ }
    }
});
</script>
<template>
    <div class="overview-workspace">
        <div class="admin-heading"><div class="workspace-heading"><p class="eyebrow">OPERASIONAL & KEUANGAN</p><h1>Ringkasan</h1><p v-if="report">Data sesuai cakupan akses · {{report.as_of_wib}} WIB</p></div><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang</button></div>
        <form class="customer-filter overview-filter" @submit.prevent="load"><label>Dari<input v-model="from" type="date" required :max="to" :disabled="busy"></label><label>Sampai<input v-model="to" type="date" required :min="from" :disabled="busy"></label><label>Metode penerimaan<select v-model="method" :disabled="busy"><option value="">Semua metode</option><option value="cash">Tunai</option><option value="transfer">Transfer</option><option value="tripay">TriPay</option></select></label><label v-if="areaOptions.length">Area<select v-model="area" :disabled="busy"><option value="">Semua area dalam cakupan</option><option v-for="row in areaOptions" :key="row.id" :value="row.id">{{row.name}}</option></select></label><label>Segera jatuh tempo (hari)<input v-model.number="soon" type="number" required min="1" max="30" :disabled="busy"></label><button type="submit" :disabled="busy">Terapkan</button></form>
        <p v-if="error" class="form-error" role="alert">{{error}}</p><p v-if="loading" role="status">Memuat ringkasan…</p>
        <template v-if="report">
            <dl class="overview-kpis"><div><dt>Tagihan jatuh tempo periode ini</dt><dd>{{rupiah(report.collection.invoiced_idr)}}</dd><small>{{report.period.from}} — {{report.period.to}}</small></div><div><dt>Collection rate</dt><dd>{{rate(report.collection.rate_bps)}}</dd><small>{{rupiah(report.collection.settled_idr)}} terselesaikan</small></div><div><dt>Sisa tagihan periode</dt><dd>{{rupiah(report.collection.outstanding_idr)}}</dd><small>Sesudah koreksi dan pengembalian</small></div><div><dt>Penerimaan pokok neto</dt><dd>{{rupiah(report.receipts.net_principal_idr)}}</dd><small>Pengembalian pokok {{rupiah(report.receipts.refunded_principal_idr+report.receipts.reversed_principal_idr)}}</small></div></dl>
            <section class="section-gap"><h2>Perlu ditindaklanjuti</h2><p class="timestamp">Invoice terbuka saat ini. Isolir mengikuti hold keuangan yang tercatat; status koneksi diperiksa di NOC.</p><div class="cohort-grid"><button v-for="(label,key) in labels" :key="key" class="cohort-card" type="button" :disabled="busy" :aria-pressed="selected===key" @click="openCohort(key)"><span>{{label}}</span><strong>{{report.cohorts[key].count.toLocaleString('id-ID')}}</strong><small>{{report.cohorts[key].service_count}} layanan · {{rupiah(report.cohorts[key].amount_idr)}}</small></button></div>
                <section v-if="selected" class="admin-editor"><div class="admin-heading"><h3>{{labels[selected]}}</h3><button type="button" class="secondary-button" :disabled="busy" @click="selected=null;invoices=null">Tutup</button></div><div v-if="invoices" class="table-wrap"><table><thead><tr><th>Pelanggan</th><th>Jatuh tempo</th><th>Tagihan</th><th>Invoice</th></tr></thead><tbody><tr v-for="row in invoices.data" :key="row.id"><td>{{row.customer_name}}</td><td>{{row.due_on}}</td><td>{{rupiah(row.net_idr)}}</td><td><code>{{row.id.slice(0,8)}}</code></td></tr><tr v-if="!invoices.data.length"><td colspan="4">Tidak ada invoice dalam kelompok ini.</td></tr></tbody></table><div class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||invoices.current_page<=1" @click="openCohort(selected!,invoices.current_page-1)">Sebelumnya</button><span>{{invoices.current_page}} / {{invoices.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||invoices.current_page>=invoices.last_page" @click="openCohort(selected!,invoices.current_page+1)">Berikutnya</button></div></div></section>
            </section>
            <section class="section-gap chart-card"><div class="admin-heading"><h2>Tagihan & penerimaan harian</h2><span class="timestamp">Rupiah · WIB</span></div><p class="chart-legend"><span class="legend-blue">Tagihan diterbitkan</span><span class="legend-teal">Penerimaan pokok</span></p><svg class="overview-chart" viewBox="0 0 760 180" role="img" aria-label="Perbandingan tagihan dan penerimaan per hari; angka lengkap tersedia pada tabel"><g v-for="(row,index) in report.daily" :key="row.date"><rect :x="index*740/report.daily.length+10" :y="160-row.issued_idr/maxAmount*145" :width="Math.max(1,740/report.daily.length*.38)" :height="row.issued_idr/maxAmount*145" fill="var(--accent)"><title>{{row.date}} · tagihan {{rupiah(row.issued_idr)}}</title></rect><rect :x="index*740/report.daily.length+10+740/report.daily.length*.42" :y="160-row.received_principal_idr/maxAmount*145" :width="Math.max(1,740/report.daily.length*.38)" :height="row.received_principal_idr/maxAmount*145" fill="var(--chart-teal)"><title>{{row.date}} · penerimaan {{rupiah(row.received_principal_idr)}}</title></rect></g><line x1="10" y1="160" x2="750" y2="160" stroke="var(--border)"/><text x="10" y="178" fill="var(--muted)" font-size="10">{{report.period.from}}</text><text x="750" y="178" text-anchor="end" fill="var(--muted)" font-size="10">{{report.period.to}}</text></svg>
                <details><summary>Angka harian & biaya</summary><div class="table-wrap"><table><thead><tr><th>Tanggal</th><th>Tagihan</th><th>Pokok diterima</th><th>Fee penyedia</th><th>Refund</th><th>Reversal</th></tr></thead><tbody><tr v-for="row in report.daily" :key="row.date"><td>{{row.date}}</td><td>{{rupiah(row.issued_idr)}}</td><td>{{rupiah(row.received_principal_idr)}}</td><td>{{rupiah(row.gateway_fee_idr)}}</td><td>{{rupiah(row.refunded_principal_idr)}}</td><td>{{rupiah(row.reversed_principal_idr)}}</td></tr></tbody></table></div></details>
            </section>
            <section class="overview-tables section-gap"><div><h2>Collection per area</h2><div class="table-wrap"><table><thead><tr><th>Area</th><th>Tagihan</th><th>Terselesaikan</th><th>Collection</th></tr></thead><tbody><tr v-for="row in report.areas" :key="row.area_id??'unassigned'"><td>{{row.area_id?row.area_name:'Belum diberi area'}}</td><td>{{rupiah(row.invoiced_idr)}}</td><td>{{rupiah(row.settled_idr)}}</td><td>{{rate(row.rate_bps)}}</td></tr><tr v-if="!report.areas.length"><td colspan="4">Belum ada tagihan pada periode ini.</td></tr></tbody></table></div></div><div><h2>Metode penerimaan</h2><div class="table-wrap"><table><thead><tr><th>Metode</th><th>Transaksi</th><th>Pokok bruto</th><th>Fee</th></tr></thead><tbody><tr v-for="row in report.methods" :key="row.method"><td>{{row.method}}</td><td>{{row.count}}</td><td>{{rupiah(row.principal_idr)}}</td><td>{{rupiah(row.gateway_fee_idr)}}</td></tr><tr v-if="!report.methods.length"><td colspan="4">Belum ada penerimaan pada periode ini.</td></tr></tbody></table></div></div></section>
            <p class="timestamp section-gap">Collection dihitung dari jatuh tempo invoice pada periode terpilih, sesudah koreksi. Grafik memakai tanggal penerbitan dan verifikasi penerimaan. Filter metode berlaku pada penerimaan dan pengembalian. Penerimaan yang melintasi cakupan akses tidak ditampilkan sebagian.</p>
        </template>
    </div>
</template>
