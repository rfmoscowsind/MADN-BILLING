<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { api, request } from './api';
import { rupiah, type Page } from './catalog';
type Checkout = { id: string; status: string; channel: string; principal_idr: number; fee_customer_idr: number|null; total_idr: number|null; pay_code: string|null; provider_reference: string|null; expires_at: string; review_reason: string|null };
const props = defineProps<{ organization: {id:number;permissions:string[]}; disabled:boolean; invoiceIds:string[]; amount:number }>();
const emit=defineEmits<{ changed: [] }>();
const path='/organizations/'+props.organization.id+'/payments/tripay';
const rows=ref<Page<Checkout>|null>(null); const enabled=ref(false); const sandbox=ref(true); const channels=ref<string[]>([]); const channel=ref('');
const loading=ref(false); const error=ref(''); const notice=ref(''); const reference=ref(''); const selected=ref<Checkout|null>(null);
const abandonNote=ref('');
const attempt=ref<{key:string;signature:string}|null>(null);
const busy=computed(()=>props.disabled||loading.value);
const canVerify=computed(()=>['billing.read','payments.read','payments.verify'].every(p=>props.organization.permissions.includes(p)));
async function load(page=1) {
    loading.value=true; error.value='';
    try { const r=await api<Page<Checkout>,{enabled:boolean;sandbox:boolean;channels:string[]}>(path+'?page='+page); rows.value=r.data??null; enabled.value=r.meta?.enabled??false; sandbox.value=r.meta?.sandbox??true; channels.value=r.meta?.channels??[]; if(!channels.value.includes(channel.value)) channel.value=channels.value[0]??''; }
    catch(e){error.value=e instanceof Error?e.message:'Gagal memuat checkout.';} finally{loading.value=false;}
}
async function create(){
    if(busy.value||!enabled.value||!canVerify.value||!props.invoiceIds.length||!channel.value)return;
    const signature=JSON.stringify([channel.value,[...props.invoiceIds].sort()]);
    if(attempt.value?.signature!==signature)attempt.value={key:crypto.randomUUID(),signature};
    loading.value=true;error.value='';notice.value='';
    try{selected.value=await request<Checkout>(path,'POST',{request_id:attempt.value.key,invoice_ids:props.invoiceIds,channel:channel.value}); reference.value=selected.value?.provider_reference??'';notice.value='Checkout dicatat. Status pembayaran mengikuti hasil verifikasi provider.';await load();}
    catch(e){error.value=(e instanceof Error?e.message:'Pembuatan checkout gagal.')+' Muat ulang daftar sebelum mencoba kembali.';}finally{loading.value=false;}
}
async function refresh(){
    if(!selected.value||busy.value||!canVerify.value||!enabled.value)return;
    loading.value=true;error.value='';notice.value='';
    try{selected.value=await request<Checkout>(path+'/'+selected.value.id+'/refresh','POST',{reference:reference.value.trim()||null});notice.value='Rekonsiliasi provider selesai.';await load(rows.value?.current_page??1);emit('changed');}
    catch(e){error.value=e instanceof Error?e.message:'Rekonsiliasi gagal.';}finally{loading.value=false;}
}
async function abandon(){
    if(!selected.value||busy.value||!canVerify.value||!enabled.value||!abandonNote.value.trim())return;
    loading.value=true;error.value='';notice.value='';
    try{selected.value=await request<Checkout>(path+'/'+selected.value.id+'/abandon','POST',{note:abandonNote.value.trim(),confirmed:true});notice.value='Checkout tanpa transaksi provider ditandai gagal.';await load(rows.value?.current_page??1);emit('changed');}
    catch(e){error.value=e instanceof Error?e.message:'Pembatalan review gagal.';}finally{loading.value=false;}
}
onMounted(()=>void load());
</script>
<template>
<section class="admin-section">
<div class="admin-heading"><h3>Virtual account TriPay</h3><button type="button" class="secondary-button" :disabled="busy" @click="load(rows?.current_page??1)">Muat ulang</button></div>
<p>{{ enabled ? (sandbox?'Gateway sandbox aktif.':'Gateway produksi aktif.') : 'Gateway belum dikonfigurasi untuk organisasi ini.' }} Biaya pelanggan dihitung oleh provider.</p>
<p v-if="error" role="alert" class="form-error">{{error}}</p><p v-if="notice" role="status" class="form-notice">{{notice}}</p>
<form v-if="enabled && canVerify && invoiceIds.length" class="identity-form admin-editor" @submit.prevent="create"><p>{{invoiceIds.length}} invoice utuh · {{rupiah(amount)}}</p><label>Bank VA<select v-model="channel" required :disabled="busy"><option v-for="c in channels" :key="c">{{c}}</option></select></label><button :disabled="busy||!channel" type="submit">Buat virtual account</button></form>
<p v-if="loading" aria-live="polite">Memuat checkout…</p>
<ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{row.channel}} · {{rupiah(row.principal_idr)}}</strong><p>{{row.status}} · {{row.provider_reference??row.id}}</p><p v-if="row.review_reason">{{row.review_reason}}</p></div><button class="secondary-button" type="button" :disabled="busy" @click="selected=row;reference=row.provider_reference??''">Detail</button></li><li v-if="!rows.data.length">Belum ada checkout.</li></ul>
<div v-if="rows" class="admin-pagination"><button class="secondary-button" type="button" :disabled="busy||rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button class="secondary-button" type="button" :disabled="busy||rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button></div>
<div v-if="selected" class="admin-editor"><div class="admin-heading"><h4>Detail VA · {{selected.status}}</h4><button class="secondary-button" type="button" @click="selected=null">Tutup</button></div><dl class="finance-totals"><div><dt>Tagihan</dt><dd>{{rupiah(selected.principal_idr)}}</dd></div><div><dt>Biaya pelanggan</dt><dd>{{selected.fee_customer_idr===null?'Belum tersedia':rupiah(selected.fee_customer_idr)}}</dd></div><div><dt>Total bayar</dt><dd>{{selected.total_idr===null?'Belum tersedia':rupiah(selected.total_idr)}}</dd></div></dl><p v-if="selected.pay_code && selected.status==='unpaid'">VA: <strong>{{selected.pay_code}}</strong> · Kedaluwarsa {{selected.expires_at}}</p><p v-if="selected.review_reason">{{selected.review_reason}}</p><form v-if="enabled && canVerify" class="identity-form" @submit.prevent="refresh"><label>Referensi provider<input v-model="reference" :readonly="!!selected.provider_reference" required maxlength="120" :disabled="busy"></label><button type="submit" :disabled="busy">Verifikasi status ke provider</button></form><form v-if="enabled && canVerify && selected.status==='review_required' && selected.review_reason==='create_outcome_unknown'" class="identity-form" @submit.prevent="abandon"><label>Catatan pembatalan review<input v-model="abandonNote" required maxlength="500" :disabled="busy"></label><button type="submit" :disabled="busy||!abandonNote.trim()">Tandai gagal (tidak ada transaksi)</button></form></div>
</section>
</template>
