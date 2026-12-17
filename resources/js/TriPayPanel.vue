<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { api, request } from './api';
import { rupiah, type Page } from './catalog';
type Checkout = { id: string; status: string; channel: string; principal_idr: number; fee_customer_idr: number|null; total_idr: number|null; pay_code: string|null; provider_reference: string|null; expires_at: string; review_reason: string|null; payment_id:string|null };
const props = defineProps<{ organization: {id:number;permissions:string[]}; disabled:boolean; invoiceIds:string[]; amount:number }>();
const emit=defineEmits<{ changed: [] }>();
const path='/organizations/'+props.organization.id+'/payments/tripay';
const rows=ref<Page<Checkout>|null>(null); const enabled=ref(false); const sandbox=ref(true); const channels=ref<string[]>([]); const channel=ref('');
const loading=ref(false); const error=ref(''); const notice=ref(''); const reference=ref(''); const selected=ref<Checkout|null>(null);
type Reversal = {id:string;principal_idr:number;unallocated_idr:number;evidence_reference:string;reversed_on:string;replacement_due_on:string|null;note:string;replacements:{original_invoice_id:string;replacement_invoice_id:string;amount_idr:number;due_on:string;paid_at:string|null}[]};
const reversal=ref<Reversal|null>(null);const resolutionEnabled=ref(false);const replacementRequired=ref<boolean|null>(null);
const evidence=ref('');const reversedOn=ref('');const replacementDue=ref('');const resolutionNote=ref('');const confirmedReversal=ref(false);
const canResolve=computed(()=>['billing.read','billing.adjust','payments.read','payments.verify','payments.refund'].every(p=>props.organization.permissions.includes(p)));
async function readReversal(){
    reversal.value=null;resolutionEnabled.value=false;replacementRequired.value=null;
    if(!selected.value||!props.organization.permissions.includes('billing.read'))return;
    const id=selected.value.id;
    const r=await api<Reversal|null,{enabled:boolean;replacement_required:boolean|null}>(path+'/'+id+'/reversal');
    if(selected.value?.id!==id)return;
    reversal.value=r.data??null;resolutionEnabled.value=r.meta?.enabled??false;replacementRequired.value=r.meta?.replacement_required??null;
}
async function selectCheckout(row:Checkout){
    if(busy.value)return;
    selected.value=row;reference.value=row.provider_reference??'';evidence.value='';reversedOn.value='';replacementDue.value='';resolutionNote.value='';confirmedReversal.value=false;
    loading.value=true;error.value='';
    try{await readReversal();}catch(e){error.value=e instanceof Error?e.message:'Gagal memuat rekonsiliasi reversal.';}finally{loading.value=false;}
}
async function resolveReversal(){
    if(!selected.value||busy.value||!canResolve.value||!resolutionEnabled.value||!confirmedReversal.value||replacementRequired.value===null)return;
    loading.value=true;error.value='';notice.value='';
    try{
        reversal.value=await request<Reversal>(path+'/'+selected.value.id+'/reversal','POST',{principal_idr:selected.value.principal_idr,evidence_reference:evidence.value.trim(),reversed_on:reversedOn.value,replacement_due_on:replacementRequired.value?replacementDue.value:null,note:resolutionNote.value.trim(),confirmed:true});
        selected.value={...selected.value,status:'reversed',review_reason:null};confirmedReversal.value=false;notice.value='Reversal dicatat. Pembayaran pengganti melalui kasir; status jaringan tidak diubah.';await load(rows.value?.current_page??1);emit('changed');
    }catch(e){error.value=e instanceof Error?e.message:'Rekonsiliasi reversal gagal.';}finally{loading.value=false;}
}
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
    try{selected.value=await request<Checkout>(path,'POST',{request_id:attempt.value.key,invoice_ids:props.invoiceIds,channel:channel.value}); reference.value=selected.value?.provider_reference??'';await readReversal();notice.value='Checkout dicatat. Status pembayaran mengikuti hasil verifikasi provider.';await load();}
    catch(e){error.value=(e instanceof Error?e.message:'Pembuatan checkout gagal.')+' Muat ulang daftar sebelum mencoba kembali.';}finally{loading.value=false;}
}
async function refresh(){
    if(!selected.value||busy.value||!canVerify.value||!enabled.value)return;
    loading.value=true;error.value='';notice.value='';
    try{selected.value=await request<Checkout>(path+'/'+selected.value.id+'/refresh','POST',{reference:reference.value.trim()||null});await readReversal();notice.value='Rekonsiliasi provider selesai.';await load(rows.value?.current_page??1);emit('changed');}
    catch(e){error.value=e instanceof Error?e.message:'Rekonsiliasi gagal.';}finally{loading.value=false;}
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
<ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{row.channel}} · {{rupiah(row.principal_idr)}}</strong><p>{{row.status}} · {{row.provider_reference??row.id}}</p><p v-if="row.review_reason">{{row.review_reason}}</p></div><button class="secondary-button" type="button" :disabled="busy" @click="selectCheckout(row)">Detail</button></li><li v-if="!rows.data.length">Belum ada checkout.</li></ul>
<div v-if="rows" class="admin-pagination"><button class="secondary-button" type="button" :disabled="busy||rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button class="secondary-button" type="button" :disabled="busy||rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button></div>
<div v-if="selected" class="admin-editor"><div class="admin-heading"><h4>Detail VA · {{selected.status}}</h4><button class="secondary-button" type="button" @click="selected=null">Tutup</button></div><dl class="finance-totals"><div><dt>Tagihan</dt><dd>{{rupiah(selected.principal_idr)}}</dd></div><div><dt>Biaya pelanggan</dt><dd>{{selected.fee_customer_idr===null?'Belum tersedia':rupiah(selected.fee_customer_idr)}}</dd></div><div><dt>Total bayar</dt><dd>{{selected.total_idr===null?'Belum tersedia':rupiah(selected.total_idr)}}</dd></div></dl><p v-if="selected.pay_code && selected.status==='unpaid'">VA: <strong>{{selected.pay_code}}</strong> · Kedaluwarsa {{selected.expires_at}}</p><p v-if="selected.review_reason">{{selected.review_reason}}</p><p v-if="selected.status==='review_required'" role="status">Review provider aktif: checkout dan invoice terkait diblokir untuk VA baru, pembayaran manual, refund manual, dan provisioning sampai ada keputusan operator di luar alur otomatis. Detail PAID yang terlambat tidak menghapus review.</p><section v-if="reversal" class="admin-section"><h4>Reversal direkonsiliasi</h4><p>Pokok {{rupiah(reversal.principal_idr)}} - {{reversal.reversed_on}} - bukti {{reversal.evidence_reference}}</p><p>{{reversal.note}}</p><p v-if="reversal.unallocated_idr">Penerimaan belum teralokasi dibalik; tidak ada tagihan pengganti baru.</p><ul class="admin-records"><li v-for="item in reversal.replacements" :key="item.replacement_invoice_id"><div><strong>{{rupiah(item.amount_idr)}} - {{item.paid_at?'Lunas':'Belum lunas'}}</strong><p>Jatuh tempo {{item.due_on}} - pembayaran manual di Keuangan</p><p class="account-id">{{item.replacement_invoice_id}}</p></div></li></ul></section>
<form v-if="!reversal && selected.status==='review_required' && selected.review_reason==='provider_reversal' && resolutionEnabled && canResolve && replacementRequired!==null" class="identity-form admin-editor" @submit.prevent="resolveReversal"><h4>Rekonsiliasi reversal pokok</h4><p>Catat hanya bila laporan settlement membuktikan seluruh pokok {{rupiah(selected.principal_idr)}} benar-benar dibalik. Biaya gateway, reversal sebagian dan refund sebelumnya perlu review terpisah. Layanan aktif tidak diisolir otomatis.</p><label>Referensi bukti settlement<input v-model="evidence" required maxlength="120" :disabled="busy"></label><label>Tanggal reversal aktual<input v-model="reversedOn" required type="date" :disabled="busy"></label><label v-if="replacementRequired">Jatuh tempo pembayaran pengganti<input v-model="replacementDue" required type="date" :disabled="busy"></label><p v-else>Receipt belum teralokasi: tidak membuat invoice baru.</p><label>Catatan rekonsiliasi<textarea v-model="resolutionNote" required maxlength="500" :disabled="busy"></textarea></label><label class="check-row"><input v-model="confirmedReversal" type="checkbox" required :disabled="busy"> Saya sudah memeriksa laporan settlement aktual, pokok penuh dan tidak ada refund tumpang tindih.</label><button type="submit" :disabled="busy||!confirmedReversal">Catat reversal dan rekonsiliasi</button></form><p v-if="selected.review_reason==='provider_reversal' && !resolutionEnabled && !reversal">Penyelesaian reversal belum diaktifkan; menunggu verifikasi sandbox dan persetujuan operator.</p><form v-if="enabled && canVerify" class="identity-form" @submit.prevent="refresh"><label>Referensi provider<input v-model="reference" :readonly="!!selected.provider_reference" required maxlength="120" :disabled="busy"></label><button type="submit" :disabled="busy">Verifikasi status ke provider</button></form></div>
</section>
</template>
