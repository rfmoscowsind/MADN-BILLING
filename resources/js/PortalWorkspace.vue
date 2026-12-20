<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { api, ApiError, request } from './api';
import { rupiah, type Page } from './catalog';
import { displayTime, relativeWindow, type NocTraffic } from './noc';
import UsageChart from './UsageChart.vue';
type Account = { binding_id: string; organization_id: number; organization_name: string; customer_id: string; customer_name: string };
type Service = { id: string; status: string; activated_at: string|null; location_label: string; product_name: string; monthly_price_idr: number; download_kbps: number; upload_kbps: number; billing_mode: string };
type Invoice = { id: string; subscription_id: string; kind: string; status: string; net_idr: number; due_on: string; issued_on: string; period_start: string|null; period_end: string|null };
type Payment = { id: string; method: string; amount_idr: number; gateway_fee_idr: number; verified_at: string };
type Checkout = { id: string; channel: string; principal_idr: number; fee_customer_idr: number|null; total_idr: number|null; pay_code: string|null; status: string; expires_at: string; created_at: string };
type Provider = { enabled: boolean; sandbox: boolean; channels: string[] };
const props = defineProps<{ accounts: Account[]; disabled: boolean }>();
const accountId = ref(props.accounts[0]?.binding_id ?? '');
const account = computed(() => props.accounts.find(row => row.binding_id === accountId.value));
const tab = ref<'services'|'invoices'|'payments'>('services');
const services = ref<Page<Service>|null>(null);
const invoices = ref<Page<Invoice>|null>(null);
const payments = ref<Page<Payment>|null>(null);
const checkouts = ref<Page<Checkout>|null>(null);
const provider = ref<Provider|null>(null);
const selected = ref<Invoice[]>([]);
const amount = computed(() => selected.value.reduce((sum,row) => sum + row.net_idr,0));
const channel = ref('');
const confirmed = ref(false);
const key = ref('');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const notice = ref('');
const source = ref<'radius'|'routeros'>('radius');
const hours = ref(24);
const usageService = ref<Service|null>(null);
const traffic = ref<NocTraffic|null>(null);
const usageError = ref('');
const busy = computed(() => props.disabled || loading.value || saving.value);
defineExpose({ canLeave: () => !busy.value });
let generation = 0;
let usageGeneration = 0;
const base = computed(() => '/me/portal/' + accountId.value);
const labels: Record<string,string> = {active:'Aktif',pending_installation:'Menunggu pemasangan',legacy_unbound:'Menunggu verifikasi jaringan',terminating:'Penghentian diproses',termination_pending:'Penghentian diproses',terminated:'Berhenti',cancelled:'Dibatalkan',paid:'Lunas',open:'Belum lunas',waived:'Dibebaskan',unpaid:'Menunggu pembayaran',creating:'Menyiapkan pembayaran',expired:'Kedaluwarsa',failed:'Gagal',review_required:'Sedang diperiksa',exception:'Sedang direkonsiliasi'};
const status = (value: string) => labels[value] ?? value;
const fail = (e: unknown) => e instanceof Error ? e.message : 'Permintaan belum berhasil. Coba kembali.';
async function load(page = 1) {
    const current = ++generation;
    const path = base.value;
    const target = tab.value;
    loading.value = true; error.value = '';
    if (target === 'services') services.value = null;
    if (target === 'invoices') { invoices.value = null; checkouts.value = null; provider.value = null; }
    if (target === 'payments') payments.value = null;
    try {
        if (target === 'services') {
            const data = await request<Page<Service>>(path + '/services?page=' + page);
            if (generation === current) services.value = data;
        } else if (target === 'payments') {
            const data = await request<Page<Payment>>(path + '/payments?page=' + page);
            if (generation === current) payments.value = data;
        } else {
            const [a,b] = await Promise.all([request<Page<Invoice>>(path + '/invoices?page=' + page),api<Page<Checkout>,Provider>(path + '/checkouts')]);
            if (generation !== current) return;
            invoices.value = a; checkouts.value = b.data ?? null; provider.value = b.meta ?? null;
            if (!provider.value?.channels.includes(channel.value)) channel.value = provider.value?.channels[0] ?? '';
        }
    } catch(e) { if (generation === current) error.value = fail(e); }
    finally { if (generation === current) loading.value = false; }
}
function chooseTab(value: typeof tab.value) {
    if (busy.value) return;
    tab.value = value; selected.value = []; confirmed.value = false; key.value = ''; notice.value = ''; void load();
}
function chooseInvoice(row: Invoice) {
    selected.value = selected.value.some(x=>x.id===row.id) ? selected.value.filter(x=>x.id!==row.id) : [...selected.value,row].slice(0,50);
    confirmed.value = false; key.value = '';
}
async function checkout() {
    if (busy.value || !provider.value?.enabled || !confirmed.value || !selected.value.length) return;
    const current = generation;
    const path = base.value;
    saving.value = true; error.value = ''; notice.value = '';
    key.value ||= crypto.randomUUID();
    try {
        await request<Checkout>(path + '/checkouts','POST',{request_id:key.value,invoice_ids:selected.value.map(x=>x.id),channel:channel.value});
        if (generation !== current || base.value !== path) return;
        selected.value = []; confirmed.value = false; key.value = '';
        notice.value = 'Permintaan pembayaran tersimpan. Status dan nomor virtual account tersedia di bawah.';
        await load();
    } catch(e) { if (generation === current && base.value === path) error.value = fail(e); } finally { saving.value = false; }
}
async function refresh(row: Checkout) {
    if (busy.value) return;
    const current = generation;
    const path = base.value;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(path+'/checkouts/'+row.id+'/refresh','POST',{});
        if (generation !== current || base.value !== path) return;
        selected.value=[]; confirmed.value=false; key.value='';
        await load();
        if (base.value === path) notice.value='Status pembayaran diperbarui dari penyedia.';
    }
    catch(e) { if (generation === current && base.value === path) error.value=fail(e); } finally { saving.value=false; }
}
async function loadCheckouts(page:number) {
    if(busy.value) return;
    const current=++generation;
    const path=base.value;
    loading.value=true;error.value='';
    try {
        const data=await request<Page<Checkout>>(path+'/checkouts?page='+page);
        if(generation===current && base.value===path)checkouts.value=data;
    } catch(e){if(generation===current)error.value=fail(e);} finally{if(generation===current)loading.value=false;}
}
async function usage(service: Service) {
    const current=++usageGeneration;
    usageService.value=service;traffic.value=null;usageError.value='';loading.value=true;
    try {
        const resolution = hours.value === 168 ? 3600 : hours.value === 720 ? 86400 : 0;
        const until = resolution ? new Date(Math.floor(Date.now() / (resolution * 1000)) * resolution * 1000) : null;
        const range = until ? { from: new Date(until.getTime() - hours.value * 3600000).toISOString(), until: until.toISOString() } : relativeWindow(hours.value);
        const query = new URLSearchParams({ source: source.value, ...range });
        if (resolution) query.set('resolution_seconds', String(resolution));
        const data=await request<NocTraffic>(base.value+'/services/'+service.id+'/usage?'+query);
        if(current===usageGeneration)traffic.value=data;
    } catch (e) {if(current===usageGeneration)usageError.value=e instanceof ApiError && e.status===401 ? 'Sesi berakhir. Muat ulang halaman untuk masuk kembali.' : e instanceof ApiError && [403,404].includes(e.status) ? 'Akses layanan telah berubah atau belum terhubung. Muat ulang akun layanan.' : 'Data pemakaian belum tersedia untuk rentang dan sumber ini. Status koneksi belum dapat disimpulkan.';}
    finally {if(current===usageGeneration)loading.value=false;}
}
watch(accountId,()=>{generation++;usageGeneration++;services.value=null;invoices.value=null;payments.value=null;selected.value=[];checkouts.value=null;provider.value=null;confirmed.value=false;key.value='';channel.value='';traffic.value=null;usageService.value=null;usageError.value='';notice.value='';error.value='';loading.value=false;if(account.value)void load();});
watch(()=>props.accounts,rows=>{if(!rows.some(x=>x.binding_id===accountId.value))accountId.value=rows[0]?.binding_id??'';});
const pageInfo=computed(()=>tab.value==='services'?services.value:tab.value==='invoices'?invoices.value:payments.value);
onMounted(()=>void load());
</script>
<template>
    <section class="portal-workspace" aria-label="Portal pelanggan">
        <div class="admin-heading"><div class="workspace-heading"><p class="eyebrow">LAYANAN SAYA</p><h1>{{ account?.customer_name }}</h1><p>{{ account?.organization_name }}</p></div>
            <label v-if="accounts.length>1" class="admin-select">Akun layanan<select v-model="accountId" :disabled="busy"><option v-for="row in accounts" :key="row.binding_id" :value="row.binding_id">{{row.customer_name}} · {{row.organization_name}}</option></select></label>
            <button type="button" class="secondary-button" :disabled="busy" @click="load(pageInfo?.current_page??1)">Muat ulang</button>
        </div>
        <nav class="portal-tabs" aria-label="Navigasi pelanggan"><button v-for="item in ([['services','Layanan'],['invoices','Tagihan'],['payments','Riwayat pembayaran']] as const)" :key="item[0]" type="button" class="secondary-button" :aria-pressed="tab===item[0]" :disabled="busy" @click="chooseTab(item[0])">{{item[1]}}</button></nav>
        <p v-if="error" class="form-error" role="alert">{{error}}</p><p v-if="notice" class="form-notice" role="status">{{notice}}</p><p v-if="loading" role="status">Memuat data…</p>
        <template v-if="tab==='services'">
            <div class="portal-services"><article v-for="row in services?.data" :key="row.id" class="connection-card"><p>{{row.location_label}}</p><h2>{{row.product_name}}</h2><p>{{status(row.status)}} · {{rupiah(row.monthly_price_idr)}}/bulan</p><div class="connection-speed">{{(row.download_kbps/1000).toLocaleString('id-ID')}} <small>Mbps · paket layanan</small></div><p>Aktivasi {{row.activated_at?displayTime(row.activated_at):'belum dikonfirmasi'}}</p><button type="button" :disabled="busy" @click="usage(row)">Lihat pemakaian</button></article></div>
            <div v-if="services&&!services.data.length" class="empty-state"><strong>Belum ada layanan</strong>Layanan yang sudah dihubungkan ke akun Anda akan muncul di sini.</div>
            <section v-if="usageService" class="section-gap"><div class="admin-heading"><h2>{{usageService.product_name}} · pemakaian</h2><form class="customer-filter" @submit.prevent="usage(usageService!)"><label>Sumber<select v-model="source" :disabled="busy"><option value="radius">Accounting</option><option value="routeros">Router</option></select></label><label>Rentang<select v-model.number="hours" :disabled="busy"><option :value="1">1 jam</option><option :value="6">6 jam</option><option :value="24">24 jam</option><option :value="168">7 hari · per jam</option><option :value="720">30 hari · harian</option></select></label><button type="submit" :disabled="busy">Tampilkan</button></form></div><p v-if="usageError" class="empty-state" role="status">{{usageError}}</p><p v-if="hours>24" class="timestamp">Riwayat menampilkan interval yang sudah selesai. Bagian yang belum tersimpan atau berada sebelum kepemilikan akun tetap kosong.</p><UsageChart v-if="traffic" :traffic="traffic"/></section>
        </template>
        <template v-else-if="tab==='invoices'">
            <div class="portal-invoice-list"><label v-for="row in invoices?.data" :key="row.id" class="portal-invoice"><input v-if="row.status==='open' && row.kind!=='reversal_recovery' && row.kind!=='manual_recovery' && provider?.enabled" type="checkbox" :checked="selected.some(x=>x.id===row.id)" :disabled="busy || (!selected.some(x=>x.id===row.id)&&selected.length>=50)" @change="chooseInvoice(row)" :aria-label="'Pilih invoice '+row.id"><div><h3>{{row.kind==='installation'?'Pemasangan':row.kind==='plan_change'?'Perubahan paket':row.kind.includes('recovery')?'Tagihan koreksi':'Tagihan layanan'}}</h3><p>Jatuh tempo {{row.due_on}}<template v-if="row.period_start"> · {{row.period_start}} — {{row.period_end}}</template></p><span class="status-badge" :class="row.status">{{status(row.status)}}</span></div><span class="amount">{{rupiah(row.net_idr)}}</span></label></div>
            <div v-if="invoices&&!invoices.data.length" class="empty-state"><strong>Belum ada tagihan</strong>Tagihan layanan Anda akan tampil saat diterbitkan.</div>
            <p v-if="provider&&!provider.enabled" class="timestamp">Pembayaran online belum tersedia. Hubungi admin untuk pembayaran manual yang terverifikasi.</p>
            <form v-if="selected.length&&provider?.enabled" class="identity-form admin-editor" @submit.prevent="checkout"><h3>{{selected.length}} tagihan · {{rupiah(amount)}}</h3><p v-if="provider.sandbox">Mode uji pembayaran. Jangan gunakan uang nyata.</p><label>Bank virtual account<select v-model="channel" :disabled="busy"><option v-for="item in provider.channels" :key="item" :value="item">{{item}}</option></select></label><p>Biaya penyedia ditampilkan setelah nomor pembayaran berhasil dibuat.</p><label class="check-row"><input v-model="confirmed" type="checkbox" :disabled="busy" required>Saya memilih seluruh nilai tagihan di atas.</label><button type="submit" :disabled="busy||!confirmed||!channel">Buat pembayaran</button></form>
            <section v-if="checkouts?.data.length" class="section-gap"><h2>Permintaan pembayaran</h2><article v-for="row in checkouts.data" :key="row.id" class="checkout-card"><div class="admin-heading"><strong>{{row.channel}} · {{status(row.status)}}</strong><span>{{row.total_idr!==null?rupiah(row.total_idr):'Total belum tersedia'}}</span></div><code v-if="row.pay_code" class="checkout-code">{{row.pay_code}}</code><p>Pokok {{rupiah(row.principal_idr)}} · biaya {{row.fee_customer_idr!==null?rupiah(row.fee_customer_idr):'belum tersedia'}} · berlaku sampai {{displayTime(row.expires_at)}}</p><button v-if="row.pay_code&&provider?.enabled" type="button" class="secondary-button section-gap" :disabled="busy" @click="refresh(row)">Periksa pembayaran</button></article><div v-if="checkouts.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||checkouts.current_page<=1" @click="loadCheckouts(checkouts.current_page-1)">Pembayaran sebelumnya</button><span>{{checkouts.current_page}} / {{checkouts.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||checkouts.current_page>=checkouts.last_page" @click="loadCheckouts(checkouts.current_page+1)">Pembayaran berikutnya</button></div></section>
        </template>
        <template v-else><div v-if="payments?.data.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Tanggal</th><th>Metode</th><th class="number">Pokok</th><th class="number">Biaya penyedia</th></tr></thead><tbody><tr v-for="row in payments.data" :key="row.id"><td>{{displayTime(row.verified_at)}}</td><td>{{row.method}}</td><td class="number">{{rupiah(row.amount_idr)}}</td><td class="number">{{rupiah(row.gateway_fee_idr)}}</td></tr></tbody></table></div><div v-else-if="payments" class="empty-state"><strong>Belum ada pembayaran terverifikasi</strong>Riwayat mengikuti pembayaran yang sudah diterima dan diperiksa.</div></template>
        <div v-if="pageInfo&&pageInfo.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||pageInfo.current_page<=1" @click="load(pageInfo.current_page-1)">Sebelumnya</button><span>{{pageInfo.current_page}} / {{pageInfo.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||pageInfo.current_page>=pageInfo.last_page" @click="load(pageInfo.current_page+1)">Berikutnya</button></div>
    </section>
</template>
