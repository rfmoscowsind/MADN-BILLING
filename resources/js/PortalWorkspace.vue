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
type BoosterProduct = { id: string; code: string; name: string; download_kbps: number; upload_kbps: number; price_idr: number; duration_hours: number };
type BoosterOrder = { id: string; booster_product_id: string; status: string; price_idr: number; starts_at: string | null; expires_at: string | null; invoice_id: string | null };
type BoosterOptions = { effective: { base_revision: number; base_download_kbps: number; base_upload_kbps: number; download_kbps: number; upload_kbps: number; booster_id: string | null; booster_expires_at: string | null }; products: BoosterProduct[] };
type Diagnostic = { id: string; network_path: string; ssid: string | null; signal_dbm: number | null; speedtest_direction: string | null; speedtest_mbps: number | string | null; created_at: string };
type PortalNotification = { id: string; subscription_id: string | null; event: string; title: string; body: string; read_at: string | null; created_at: string };
type Ticket = { id: string; subject: string; state: string; priority: string; created_at: string };
type TicketMessage = { id: string; kind: string; body: string; created_at: string };
type DnsProfile = { mode: string; enabled: boolean; version: number; sync_state: string; last_error: string | null } | null;
const dnsModes: [string, string][] = [['nonblocking_forwarding','Forwarding tanpa blokir'],['adblock','Blokir iklan'],['security_adblock','Keamanan + blokir iklan'],['security_only','Keamanan saja'],['nonblocking_recursion','Rekursi penuh tanpa blokir']];
const props = defineProps<{ accounts: Account[]; disabled: boolean }>();
const accountId = ref(props.accounts[0]?.binding_id ?? '');
const account = computed(() => props.accounts.find(row => row.binding_id === accountId.value));
const tab = ref<'services'|'invoices'|'payments'|'notifications'|'tickets'>('services');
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
const boosterService = ref<Service | null>(null);
const booster = ref<BoosterOptions | null>(null);
const boosterOrders = ref<BoosterOrder[]>([]);
const diagService = ref<Service | null>(null);
const diagnostics = ref<Diagnostic[] | null>(null);
const diagForm = ref({ network_path: 'wifi', ssid: '', signal_dbm: '', speedtest_direction: 'download', speedtest_bytes: '', speedtest_duration_ms: '', notes: '' });
const notifications = ref<Page<PortalNotification> | null>(null);
const unreadOnly = ref(false);
const tickets = ref<Page<Ticket> | null>(null);
const ticketForm = ref({ subject: '', priority: 'normal', body: '' });
const ticketDetail = ref<(Ticket & { messages: TicketMessage[] }) | null>(null);
const replyBody = ref('');
const dnsService = ref<Service | null>(null);
const dnsProfile = ref<DnsProfile>(null);
const dnsMode = ref('adblock');
const dnsReason = ref<string | null>(null);
const dnsLoaded = ref(false);
const busy = computed(() => props.disabled || loading.value || saving.value);
defineExpose({ canLeave: () => !busy.value });
let generation = 0;
let usageGeneration = 0;
const base = computed(() => '/me/portal/' + accountId.value);
const labels: Record<string,string> = {awaiting_payment:'Menunggu pembayaran',active:'Aktif',pending_installation:'Menunggu pemasangan',legacy_unbound:'Menunggu verifikasi jaringan',terminating:'Penghentian diproses',termination_pending:'Penghentian diproses',terminated:'Berhenti',cancelled:'Dibatalkan',paid:'Lunas',open:'Belum lunas',waived:'Dibebaskan',unpaid:'Menunggu pembayaran',creating:'Menyiapkan pembayaran',expired:'Kedaluwarsa',failed:'Gagal',review_required:'Sedang diperiksa',exception:'Sedang direkonsiliasi'};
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
    if (target === 'notifications') notifications.value = null;
    if (target === 'tickets') { tickets.value = null; ticketDetail.value = null; }
    try {
        if (target === 'services') {
            const data = await request<Page<Service>>(path + '/services?page=' + page);
            if (generation === current) services.value = data;
        } else if (target === 'payments') {
            const data = await request<Page<Payment>>(path + '/payments?page=' + page);
            if (generation === current) payments.value = data;
        } else if (target === 'notifications') {
            const data = await request<Page<PortalNotification>>(path + '/notifications?page=' + page + (unreadOnly.value ? '&unread=1' : ''));
            if (generation === current) notifications.value = data;
        } else if (target === 'tickets') {
            const data = await request<Page<Ticket>>(path + '/tickets?page=' + page);
            if (generation === current) tickets.value = data;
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
async function openBoosters(service: Service) {
    if (busy.value) return;
    const path = base.value;
    boosterService.value = service; booster.value = null; boosterOrders.value = []; error.value = ''; notice.value = '';
    try {
        const [options, orders] = await Promise.all([
            request<BoosterOptions>(path + '/services/' + service.id + '/booster-options'),
            request<Page<BoosterOrder>>(path + '/services/' + service.id + '/booster-orders'),
        ]);
        if (base.value !== path) return;
        booster.value = options; boosterOrders.value = orders?.data ?? [];
    } catch (e) { error.value = fail(e); }
}
async function buyBooster(product: BoosterProduct) {
    const service = boosterService.value;
    if (!service || busy.value) return;
    const path = base.value;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(path + '/services/' + service.id + '/booster-orders', 'POST', { request_id: crypto.randomUUID(), booster_product_id: product.id });
        if (base.value !== path) return;
        notice.value = 'Pesanan booster tersimpan. Tagihan booster muncul di tab Tagihan dan harus dibayar sebelum booster aktif.';
        await openBoosters(service);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}
async function openDiagnostics(service: Service) {
    if (busy.value) return;
    const path = base.value;
    diagService.value = service; diagnostics.value = null; error.value = ''; notice.value = '';
    try {
        const data = await request<Page<Diagnostic>>(path + '/services/' + service.id + '/diagnostic-reports');
        if (base.value === path) diagnostics.value = data?.data ?? [];
    } catch (e) { error.value = fail(e); }
}
async function submitDiagnostic() {
    const service = diagService.value;
    if (!service || busy.value) return;
    const path = base.value;
    const form = diagForm.value;
    const payload: Record<string, unknown> = {
        network_path: form.network_path, ssid: form.ssid || null,
        signal_dbm: form.signal_dbm === '' ? null : Number(form.signal_dbm),
        speedtest_direction: form.speedtest_direction, notes: form.notes || null,
    };
    if (form.speedtest_bytes !== '' && form.speedtest_duration_ms !== '') {
        payload.speedtest_bytes = Number(form.speedtest_bytes);
        payload.speedtest_duration_ms = Number(form.speedtest_duration_ms);
    }
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(path + '/services/' + service.id + '/diagnostic-reports', 'POST', payload);
        if (base.value !== path) return;
        notice.value = 'Laporan diagnostik tersimpan sebagai observasi. Ini bukan kesimpulan penyebab gangguan.';
        await openDiagnostics(service);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}

async function openDns(service: Service) {
    if (busy.value) return;
    const path = base.value;
    dnsService.value = service; dnsProfile.value = null; dnsReason.value = null; dnsLoaded.value = false; error.value = ''; notice.value = '';
    try {
        const response = await api<DnsProfile, { reason: string | null; modes: string[] }>(path + '/services/' + service.id + '/dns-profile');
        if (base.value !== path) return;
        dnsProfile.value = response.data ?? null;
        dnsReason.value = response.meta?.reason ?? null;
        dnsMode.value = response.data?.mode ?? 'adblock';
        dnsLoaded.value = true;
    } catch (e) { error.value = fail(e); }
}
async function saveDns() {
    const service = dnsService.value;
    if (!service || busy.value) return;
    const path = base.value;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(path + '/services/' + service.id + '/dns-profile', 'PUT', { mode: dnsMode.value, enabled: true });
        if (base.value !== path) return;
        notice.value = 'Pilihan DNS tersimpan. Perubahan diterapkan bertahap tanpa memutus koneksi.';
        await openDns(service);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}
async function markRead(row: PortalNotification) {
    if (busy.value || row.read_at) return;
    const path = base.value;
    saving.value = true; error.value = '';
    try {
        await request(path + '/notifications/' + row.id + '/read', 'POST', {});
        if (base.value !== path) return;
        await load(notifications.value?.current_page ?? 1);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}
async function openTicket(row: Ticket) {
    if (busy.value) return;
    const path = base.value;
    ticketDetail.value = null; error.value = '';
    try {
        const data = await request<Ticket & { messages: TicketMessage[] }>(path + '/tickets/' + row.id);
        if (base.value === path) ticketDetail.value = data;
    } catch (e) { error.value = fail(e); }
}
async function submitTicket() {
    if (busy.value) return;
    const path = base.value;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        await request(path + '/tickets', 'POST', { subject: ticketForm.value.subject, priority: ticketForm.value.priority, body: ticketForm.value.body || null });
        if (base.value !== path) return;
        ticketForm.value = { subject: '', priority: 'normal', body: '' };
        notice.value = 'Tiket bantuan terkirim. Balasan admin akan tampil di tiket ini.';
        await load(tickets.value?.current_page ?? 1);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}
async function sendReply() {
    const ticket = ticketDetail.value;
    if (!ticket || busy.value || !replyBody.value.trim()) return;
    const path = base.value;
    saving.value = true; error.value = '';
    try {
        await request(path + '/tickets/' + ticket.id + '/messages', 'POST', { body: replyBody.value });
        if (base.value !== path) return;
        replyBody.value = '';
        await openTicket(ticket);
    } catch (e) { error.value = fail(e); } finally { saving.value = false; }
}
watch(accountId,()=>{generation++;usageGeneration++;boosterService.value=null;booster.value=null;boosterOrders.value=[];diagService.value=null;diagnostics.value=null;notifications.value=null;tickets.value=null;ticketDetail.value=null;dnsService.value=null;dnsProfile.value=null;dnsReason.value=null;dnsLoaded.value=false;services.value=null;invoices.value=null;payments.value=null;selected.value=[];checkouts.value=null;provider.value=null;confirmed.value=false;key.value='';channel.value='';traffic.value=null;usageService.value=null;usageError.value='';notice.value='';error.value='';loading.value=false;if(account.value)void load();});
watch(()=>props.accounts,rows=>{if(!rows.some(x=>x.binding_id===accountId.value))accountId.value=rows[0]?.binding_id??'';});
const pageInfo=computed(()=>tab.value==='services'?services.value:tab.value==='invoices'?invoices.value:tab.value==='notifications'?notifications.value:tab.value==='tickets'?tickets.value:payments.value);
onMounted(()=>void load());
</script>
<template>
    <section class="portal-workspace" aria-label="Portal pelanggan">
        <div class="admin-heading"><div class="workspace-heading"><p class="eyebrow">LAYANAN SAYA</p><h1>{{ account?.customer_name }}</h1><p>{{ account?.organization_name }}</p></div>
            <label v-if="accounts.length>1" class="admin-select">Akun layanan<select v-model="accountId" :disabled="busy"><option v-for="row in accounts" :key="row.binding_id" :value="row.binding_id">{{row.customer_name}} · {{row.organization_name}}</option></select></label>
            <button type="button" class="secondary-button" :disabled="busy" @click="load(pageInfo?.current_page??1)">Muat ulang</button>
        </div>
        <nav class="portal-tabs" aria-label="Navigasi pelanggan"><button v-for="item in ([['services','Layanan'],['invoices','Tagihan'],['payments','Riwayat pembayaran'],['notifications','Notifikasi'],['tickets','Bantuan']] as const)" :key="item[0]" type="button" class="secondary-button" :aria-pressed="tab===item[0]" :disabled="busy" @click="chooseTab(item[0])">{{item[1]}}</button></nav>
        <p v-if="error" class="form-error" role="alert">{{error}}</p><p v-if="notice" class="form-notice" role="status">{{notice}}</p><p v-if="loading" role="status">Memuat data…</p>
        <template v-if="tab==='services'">
            <div class="portal-services"><article v-for="row in services?.data" :key="row.id" class="connection-card"><p>{{row.location_label}}</p><h2>{{row.product_name}}</h2><p>{{status(row.status)}} · {{rupiah(row.monthly_price_idr)}}/bulan</p><div class="connection-speed">{{(row.download_kbps/1000).toLocaleString('id-ID')}} <small>Mbps · paket layanan</small></div><p>Aktivasi {{row.activated_at?displayTime(row.activated_at):'belum dikonfirmasi'}}</p><button type="button" :disabled="busy" @click="usage(row)">Lihat pemakaian</button><button type="button" :disabled="busy" @click="openBoosters(row)">Booster</button><button type="button" :disabled="busy" @click="openDiagnostics(row)">Diagnostik</button><button type="button" :disabled="busy" @click="openDns(row)">DNS</button></article></div>
            <div v-if="services&&!services.data.length" class="empty-state"><strong>Belum ada layanan</strong>Layanan yang sudah dihubungkan ke akun Anda akan muncul di sini.</div>
            <section v-if="usageService" class="section-gap"><div class="admin-heading"><h2>{{usageService.product_name}} · pemakaian</h2><form class="customer-filter" @submit.prevent="usage(usageService!)"><label>Sumber<select v-model="source" :disabled="busy"><option value="radius">Accounting</option><option value="routeros">Router</option></select></label><label>Rentang<select v-model.number="hours" :disabled="busy"><option :value="1">1 jam</option><option :value="6">6 jam</option><option :value="24">24 jam</option><option :value="168">7 hari · per jam</option><option :value="720">30 hari · harian</option></select></label><button type="submit" :disabled="busy">Tampilkan</button></form></div><p v-if="usageError" class="empty-state" role="status">{{usageError}}</p><p v-if="hours>24" class="timestamp">Riwayat menampilkan interval yang sudah selesai. Bagian yang belum tersimpan atau berada sebelum kepemilikan akun tetap kosong.</p><UsageChart v-if="traffic" :traffic="traffic"/></section>
            <section v-if="boosterService" class="section-gap"><div class="admin-heading"><h2>{{boosterService.product_name}} · booster</h2><button type="button" class="secondary-button" :disabled="busy" @click="openBoosters(boosterService!)">Muat ulang</button></div>
                <p v-if="booster">Kecepatan efektif {{(booster.effective.download_kbps/1000).toLocaleString('id-ID')}} Mbps unduh · {{(booster.effective.upload_kbps/1000).toLocaleString('id-ID')}} Mbps unggah. Paket dasar revisi {{booster.effective.base_revision}}.</p>
                <p v-if="booster?.effective.booster_id" class="timestamp">Booster aktif sampai {{booster.effective.booster_expires_at?displayTime(booster.effective.booster_expires_at):'belum diketahui'}}. Setelah berakhir, kecepatan mengikuti paket dasar yang berlaku saat itu.</p>
                <div v-if="booster?.products.length" class="portal-services"><article v-for="product in booster.products" :key="product.id" class="connection-card"><h3>{{product.name}}</h3><p>{{(product.download_kbps/1000).toLocaleString('id-ID')}} Mbps unduh · {{(product.upload_kbps/1000).toLocaleString('id-ID')}} Mbps unggah · {{product.duration_hours}} jam</p><p>{{rupiah(product.price_idr)}}</p><button type="button" :disabled="busy" @click="buyBooster(product)">Pesan booster</button></article></div>
                <div v-else-if="booster" class="empty-state"><strong>Belum ada booster tersedia</strong>Admin dapat menambahkan produk booster ke katalog organisasi.</div>
                <div v-if="boosterOrders.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Status</th><th class="number">Harga</th><th>Aktif sampai</th></tr></thead><tbody><tr v-for="order in boosterOrders" :key="order.id"><td>{{status(order.status)}}</td><td class="number">{{rupiah(order.price_idr)}}</td><td>{{order.expires_at?displayTime(order.expires_at):'belum aktif'}}</td></tr></tbody></table></div>
            </section>
            <section v-if="diagService" class="section-gap"><div class="admin-heading"><h2>{{diagService.product_name}} · diagnostik</h2><button type="button" class="secondary-button" :disabled="busy" @click="openDiagnostics(diagService!)">Muat ulang</button></div>
                <form class="identity-form admin-editor" @submit.prevent="submitDiagnostic">
                    <label>Jalur jaringan<select v-model="diagForm.network_path" :disabled="busy"><option value="wifi">Wi-Fi</option><option value="cellular">Seluler</option></select></label>
                    <label>SSID (opsional)<input v-model="diagForm.ssid" :disabled="busy" maxlength="64"></label>
                    <label>Kekuatan sinyal dBm (opsional)<input v-model="diagForm.signal_dbm" type="number" min="-120" max="0" :disabled="busy"></label>
                    <label>Arah speedtest<select v-model="diagForm.speedtest_direction" :disabled="busy"><option value="download">Unduh</option><option value="upload">Unggah</option></select></label>
                    <label>Byte terukur (opsional)<input v-model="diagForm.speedtest_bytes" type="number" min="1" :disabled="busy"></label>
                    <label>Durasi ms (opsional)<input v-model="diagForm.speedtest_duration_ms" type="number" min="100" max="120000" :disabled="busy"></label>
                    <label>Catatan (opsional)<input v-model="diagForm.notes" :disabled="busy" maxlength="500"></label>
                    <button type="submit" :disabled="busy">Kirim laporan</button>
                </form>
                <p class="timestamp">Laporan berisi observasi sisi pelanggan (jalur Wi-Fi/seluler, SSID, sinyal, speedtest terbatas). Server tidak menyimpulkan penyebab dan tidak membaca optik perangkat tanpa adaptor terotorisasi.</p>
                <div v-if="diagnostics&&diagnostics.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Waktu</th><th>Jalur</th><th>SSID</th><th>Sinyal</th><th class="number">Mbps</th></tr></thead><tbody><tr v-for="row in diagnostics" :key="row.id"><td>{{displayTime(row.created_at)}}</td><td>{{row.network_path}}</td><td>{{row.ssid??'-'}}</td><td>{{row.signal_dbm??'-'}}</td><td class="number">{{row.speedtest_mbps??'-'}}</td></tr></tbody></table></div>
                <div v-else-if="diagnostics" class="empty-state"><strong>Belum ada laporan</strong>Laporan diagnostik yang Anda kirim akan tampil di sini.</div>
            </section>
            <section v-if="dnsService" class="section-gap"><div class="admin-heading"><h2>{{dnsService.product_name}} · pilihan DNS</h2><button type="button" class="secondary-button" :disabled="busy" @click="openDns(dnsService!)">Muat ulang</button></div>
                <p v-if="dnsLoaded&&dnsProfile">Mode aktif: {{dnsProfile.mode}} · versi {{dnsProfile.version}} · status sinkronisasi {{dnsProfile.sync_state}}</p>
                <p v-if="dnsLoaded&&dnsReason==='no_resolver'" class="timestamp">Server DNS belum tersedia di organisasi; pilihan tersimpan sebagai menunggu.</p>
                <form class="identity-form admin-editor" @submit.prevent="saveDns">
                    <label>Mode DNS<select v-model="dnsMode" :disabled="busy"><option v-for="item in dnsModes" :key="item[0]" :value="item[0]">{{item[1]}}</option></select></label>
                    <button type="submit" :disabled="busy||!dnsLoaded">Simpan pilihan DNS</button>
                </form>
                <p class="timestamp">Perubahan mode DNS tidak memutus koneksi dan tidak mengubah perangkat Anda.</p>
            </section>
        </template>
        <template v-else-if="tab==='invoices'">
            <div class="portal-invoice-list"><label v-for="row in invoices?.data" :key="row.id" class="portal-invoice"><input v-if="row.status==='open' && row.kind!=='reversal_recovery' && row.kind!=='manual_recovery' && provider?.enabled" type="checkbox" :checked="selected.some(x=>x.id===row.id)" :disabled="busy || (!selected.some(x=>x.id===row.id)&&selected.length>=50)" @change="chooseInvoice(row)" :aria-label="'Pilih invoice '+row.id"><div><h3>{{row.kind==='installation'?'Pemasangan':row.kind==='plan_change'?'Perubahan paket':row.kind.includes('recovery')?'Tagihan koreksi':'Tagihan layanan'}}</h3><p>Jatuh tempo {{row.due_on}}<template v-if="row.period_start"> · {{row.period_start}} — {{row.period_end}}</template></p><span class="status-badge" :class="row.status">{{status(row.status)}}</span></div><span class="amount">{{rupiah(row.net_idr)}}</span></label></div>
            <div v-if="invoices&&!invoices.data.length" class="empty-state"><strong>Belum ada tagihan</strong>Tagihan layanan Anda akan tampil saat diterbitkan.</div>
            <p v-if="provider&&!provider.enabled" class="timestamp">Pembayaran online belum tersedia. Hubungi admin untuk pembayaran manual yang terverifikasi.</p>
            <form v-if="selected.length&&provider?.enabled" class="identity-form admin-editor" @submit.prevent="checkout"><h3>{{selected.length}} tagihan · {{rupiah(amount)}}</h3><p v-if="provider.sandbox">Mode uji pembayaran. Jangan gunakan uang nyata.</p><label>Bank virtual account<select v-model="channel" :disabled="busy"><option v-for="item in provider.channels" :key="item" :value="item">{{item}}</option></select></label><p>Biaya penyedia ditampilkan setelah nomor pembayaran berhasil dibuat.</p><label class="check-row"><input v-model="confirmed" type="checkbox" :disabled="busy" required>Saya memilih seluruh nilai tagihan di atas.</label><button type="submit" :disabled="busy||!confirmed||!channel">Buat pembayaran</button></form>
            <section v-if="checkouts?.data.length" class="section-gap"><h2>Permintaan pembayaran</h2><article v-for="row in checkouts.data" :key="row.id" class="checkout-card"><div class="admin-heading"><strong>{{row.channel}} · {{status(row.status)}}</strong><span>{{row.total_idr!==null?rupiah(row.total_idr):'Total belum tersedia'}}</span></div><code v-if="row.pay_code" class="checkout-code">{{row.pay_code}}</code><p>Pokok {{rupiah(row.principal_idr)}} · biaya {{row.fee_customer_idr!==null?rupiah(row.fee_customer_idr):'belum tersedia'}} · berlaku sampai {{displayTime(row.expires_at)}}</p><button v-if="row.pay_code&&provider?.enabled" type="button" class="secondary-button section-gap" :disabled="busy" @click="refresh(row)">Periksa pembayaran</button></article><div v-if="checkouts.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||checkouts.current_page<=1" @click="loadCheckouts(checkouts.current_page-1)">Pembayaran sebelumnya</button><span>{{checkouts.current_page}} / {{checkouts.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||checkouts.current_page>=checkouts.last_page" @click="loadCheckouts(checkouts.current_page+1)">Pembayaran berikutnya</button></div></section>
        </template>
        <template v-else-if="tab==='notifications'">
            <div class="admin-heading"><h2>Notifikasi</h2><label class="check-row"><input v-model="unreadOnly" type="checkbox" :disabled="busy" @change="load(1)">Hanya yang belum dibaca</label></div>
            <div v-if="notifications?.data.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Waktu</th><th>Judul</th><th>Isi</th><th></th></tr></thead><tbody><tr v-for="row in notifications.data" :key="row.id"><td>{{displayTime(row.created_at)}}</td><td>{{row.title}}</td><td>{{row.body}}</td><td><button v-if="!row.read_at" type="button" class="secondary-button" :disabled="busy" @click="markRead(row)">Tandai dibaca</button><span v-else class="timestamp">Dibaca</span></td></tr></tbody></table></div>
            <div v-else-if="notifications" class="empty-state"><strong>Belum ada notifikasi</strong>Pemberitahuan tagihan dan layanan akan tampil di sini.</div>
        </template>
        <template v-else-if="tab==='tickets'">
            <form class="identity-form admin-editor" @submit.prevent="submitTicket"><h3>Buat tiket bantuan</h3>
                <label>Subjek<input v-model="ticketForm.subject" :disabled="busy" maxlength="200" required></label>
                <label>Prioritas<select v-model="ticketForm.priority" :disabled="busy"><option value="low">Rendah</option><option value="normal">Normal</option><option value="high">Tinggi</option><option value="urgent">Mendesak</option></select></label>
                <label>Pesan awal (opsional)<input v-model="ticketForm.body" :disabled="busy" maxlength="20000"></label>
                <button type="submit" :disabled="busy||!ticketForm.subject">Kirim tiket</button>
            </form>
            <div v-if="tickets?.data.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Waktu</th><th>Subjek</th><th>Status</th><th>Prioritas</th><th></th></tr></thead><tbody><tr v-for="row in tickets.data" :key="row.id"><td>{{displayTime(row.created_at)}}</td><td>{{row.subject}}</td><td>{{row.state}}</td><td>{{row.priority}}</td><td><button type="button" class="secondary-button" :disabled="busy" @click="openTicket(row)">Buka</button></td></tr></tbody></table></div>
            <div v-else-if="tickets" class="empty-state"><strong>Belum ada tiket</strong>Tiket bantuan yang Anda buat akan tampil di sini.</div>
            <section v-if="ticketDetail" class="section-gap"><div class="admin-heading"><h2>{{ticketDetail.subject}}</h2><button type="button" class="secondary-button" :disabled="busy" @click="openTicket(ticketDetail!)">Muat ulang</button></div>
                <p class="timestamp">Status {{ticketDetail.state}} · prioritas {{ticketDetail.priority}}</p>
                <div v-if="ticketDetail.messages.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Waktu</th><th>Pesan</th></tr></thead><tbody><tr v-for="msg in ticketDetail.messages" :key="msg.id"><td>{{displayTime(msg.created_at)}}</td><td>{{msg.body}}</td></tr></tbody></table></div>
                <div v-else class="empty-state"><strong>Belum ada balasan</strong>Pesan Anda akan tampil di sini.</div>
                <form class="identity-form admin-editor" @submit.prevent="sendReply"><label>Balasan<input v-model="replyBody" :disabled="busy" maxlength="20000" required></label><button type="submit" :disabled="busy||!replyBody.trim()">Kirim balasan</button></form>
            </section>
        </template>
        <template v-else><div v-if="payments?.data.length" class="table-scroll"><table class="compact-table"><thead><tr><th>Tanggal</th><th>Metode</th><th class="number">Pokok</th><th class="number">Biaya penyedia</th></tr></thead><tbody><tr v-for="row in payments.data" :key="row.id"><td>{{displayTime(row.verified_at)}}</td><td>{{row.method}}</td><td class="number">{{rupiah(row.amount_idr)}}</td><td class="number">{{rupiah(row.gateway_fee_idr)}}</td></tr></tbody></table></div><div v-else-if="payments" class="empty-state"><strong>Belum ada pembayaran terverifikasi</strong>Riwayat mengikuti pembayaran yang sudah diterima dan diperiksa.</div></template>
        <div v-if="pageInfo&&pageInfo.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="busy||pageInfo.current_page<=1" @click="load(pageInfo.current_page-1)">Sebelumnya</button><span>{{pageInfo.current_page}} / {{pageInfo.last_page}}</span><button type="button" class="secondary-button" :disabled="busy||pageInfo.current_page>=pageInfo.last_page" @click="load(pageInfo.current_page+1)">Berikutnya</button></div>
    </section>
</template>
