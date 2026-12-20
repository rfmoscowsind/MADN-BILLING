<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';

type Allocation = { invoice_id:string; subscription_id:string; kind:string; due_on:string; allocated_idr:number; remaining_idr:number };
type Correction = { id:string; kind:'refund'|'reversal'; principal_idr:number; unallocated_idr:number; gateway_fee_idr:number; evidence_reference:string; occurred_on:string; reason:string; items:{invoice_id:string;amount_idr:number;recovery_invoice_id:string|null}[] };
type Detail = { receipt:{id:string;reference:string;method:string;amount_idr:number;verified_at:string}; balance:{principal_remaining_idr:number;unallocated_remaining_idr:number;gateway_fee_remaining_idr:number}; allocations:Allocation[]; records:Page<Correction> };
const props=defineProps<{organization:{id:number;permissions:string[]};paymentId:string;disabled:boolean}>();
const emit=defineEmits<{changed:[];close:[]}>();
const base=computed(()=>'/organizations/'+props.organization.id+'/payments/'+props.paymentId+'/corrections');
const canCorrect=computed(()=>['billing.read','billing.adjust','payments.read','payments.verify','payments.refund'].every(p=>props.organization.permissions.includes(p)));
const data=ref<Detail|null>(null);const amounts=ref<Record<string,number>>({});const kind=ref<'refund'|'reversal'>('refund');
const unallocated=ref(0);const fee=ref(0);const reference=ref('');const reason=ref('');
const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Jakarta'}).format(new Date());
const occurred=ref(today);const recoveryDue=ref(today);const verified=ref(false);const approved=ref(false);const requestId=ref('');
const loading=ref(false);const error=ref('');const notice=ref('');const busy=computed(()=>props.disabled||loading.value);
const items=computed(()=>Object.entries(amounts.value).filter(([,amount])=>amount>0).map(([invoice_id,amount_idr])=>({invoice_id,amount_idr})));
const principal=computed(()=>items.value.reduce((sum,item)=>sum+item.amount_idr,0)+(Number(unallocated.value)||0));
const withinLimits=computed(()=>!!data.value&&principal.value<=data.value.balance.principal_remaining_idr&&unallocated.value<=data.value.balance.unallocated_remaining_idr&&fee.value<=data.value.balance.gateway_fee_remaining_idr&&items.value.every(item=>item.amount_idr<=(data.value?.allocations.find(row=>row.invoice_id===item.invoice_id)?.remaining_idr??0)));
const submitReady=computed(()=>verified.value&&approved.value&&withinLimits.value&&principal.value+fee.value>0&&(!items.value.length||kind.value!=='reversal'||!!recoveryDue.value));
const labels:Record<string,string>={installation:'Pemasangan',recurring:'Rutin',legacy_opening:'Saldo migrasi',plan_change:'Perubahan paket',reversal_recovery:'Pengganti reversal provider',manual_recovery:'Pengganti reversal manual'};
function fail(e:unknown){error.value=e instanceof Error?e.message:'Koreksi penerimaan belum dapat diproses.';}
async function load(page=1){
 loading.value=true;error.value='';
 try{data.value=await request<Detail>(base.value+'?page='+page);}
 catch(e){fail(e);}finally{loading.value=false;}
}
function reset(){amounts.value={};unallocated.value=0;fee.value=0;reference.value='';reason.value='';verified.value=false;approved.value=false;requestId.value='';}
async function save(){
 if(busy.value||!canCorrect.value||!submitReady.value)return;
 loading.value=true;error.value='';notice.value='';if(!requestId.value)requestId.value=crypto.randomUUID();
 try{await request(base.value,'POST',{request_id:requestId.value,kind:kind.value,items:items.value,unallocated_idr:unallocated.value,gateway_fee_idr:fee.value,evidence_reference:reference.value.trim(),occurred_on:occurred.value,recovery_due_on:kind.value==='reversal'&&items.value.length?recoveryDue.value:null,reason:reason.value.trim(),external_funds_verified:verified.value,approved:approved.value});
 notice.value='Koreksi tercatat beserta bukti dan persetujuan. Invoice pengganti tersedia pada daftar tagihan bila diperlukan.';reset();await load();emit('changed');}
 catch(e){fail(e);}finally{loading.value=false;}
}
watch(()=>JSON.stringify([amounts.value,kind.value,unallocated.value,fee.value,reference.value,reason.value,occurred.value,recoveryDue.value]),()=>{requestId.value='';});
watch(()=>props.paymentId,()=>{data.value=null;reset();notice.value='';void load();});
onMounted(()=>void load());
</script>
<template>
 <section class="admin-section">
  <div class="admin-heading"><h3>Rekonsiliasi penerimaan</h3><button type="button" class="secondary-button" :disabled="busy" @click="emit('close')">Tutup</button></div>
  <p v-if="error" role="alert" class="form-error">{{error}}</p><p v-if="notice" role="status" class="form-notice">{{notice}}</p><p v-if="loading" aria-live="polite">Memuat penerimaan dan histori koreksi…</p>
  <template v-if="data">
   <p><strong>{{data.receipt.reference}}</strong> · {{data.receipt.method}} · pokok {{rupiah(data.receipt.amount_idr)}}</p>
   <dl class="finance-totals"><div><dt>Pokok tersisa untuk koreksi</dt><dd>{{rupiah(data.balance.principal_remaining_idr)}}</dd></div><div><dt>Kelebihan belum dikembalikan</dt><dd>{{rupiah(data.balance.unallocated_remaining_idr)}}</dd></div><div><dt>Biaya gateway belum dikembalikan</dt><dd>{{rupiah(data.balance.gateway_fee_remaining_idr)}}</dd></div></dl>
   <form v-if="canCorrect" class="identity-form admin-editor" @submit.prevent="save">
    <h4>Catat refund atau reversal</h4>
    <label>Jenis koreksi<select v-model="kind" :disabled="busy"><option value="refund">Refund kepada pelanggan</option><option value="reversal">Reversal penerimaan</option></select></label>
    <p v-if="kind==='refund'">Catat dana yang sudah dikembalikan dan bukti transfernya. Refund tidak menagihkan ulang invoice.</p>
    <p v-else>Catat pembatalan dana yang sudah terverifikasi. Bagian yang pernah melunasi invoice menghasilkan invoice pengganti sesuai nominal reversal.</p>
    <fieldset :disabled="busy"><legend>Bagian alokasi yang dikoreksi</legend>
     <label v-for="row in data.allocations" :key="row.invoice_id">{{labels[row.kind]??row.kind}} · {{row.invoice_id.slice(0,8)}} · jatuh tempo {{row.due_on}}<span>Alokasi {{rupiah(row.allocated_idr)}} · sisa {{rupiah(row.remaining_idr)}}</span><input v-model.number="amounts[row.invoice_id]" type="number" min="0" :max="row.remaining_idr" step="1" :disabled="busy||row.remaining_idr===0" aria-label="Nominal koreksi alokasi dalam rupiah"></label>
     <p v-if="!data.allocations.length">Penerimaan ini belum memiliki alokasi invoice.</p>
    </fieldset>
    <label>Kelebihan bayar yang dikoreksi (Rp)<input v-model.number="unallocated" required type="number" min="0" :max="data.balance.unallocated_remaining_idr" step="1" :disabled="busy"></label>
    <label>Biaya gateway yang dikembalikan (Rp)<input v-model.number="fee" required type="number" min="0" :max="data.balance.gateway_fee_remaining_idr" step="1" :disabled="busy"></label>
    <p>Pokok koreksi {{rupiah(principal)}} · biaya gateway {{rupiah(fee||0)}}.</p>
    <label>Tanggal kejadian (WIB)<input v-model="occurred" required type="date" :max="today" :disabled="busy"></label>
    <label v-if="kind==='reversal'&&items.length">Jatuh tempo invoice pengganti<input v-model="recoveryDue" required type="date" :min="today" :disabled="busy"></label>
    <label>Referensi bukti eksternal<input v-model="reference" required maxlength="120" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" :disabled="busy"><span>Nomor transaksi unik; huruf, angka, titik, garis bawah, dan tanda hubung.</span></label>
    <label>Alasan dan dasar persetujuan<textarea v-model="reason" required maxlength="500" :disabled="busy"></textarea></label>
    <label class="check-row"><input v-model="verified" type="checkbox" required :disabled="busy">Dana refund atau reversal sudah saya cocokkan dengan bukti eksternal.</label>
    <label class="check-row"><input v-model="approved" type="checkbox" required :disabled="busy">Koreksi dan nominal telah disetujui sesuai kewenangan saya.</label>
    <p>Form ini mencatat rekonsiliasi; pelaksanaan transfer dana dilakukan di kanal pembayaran yang sesuai.</p>
    <button type="submit" :disabled="busy||!submitReady">Catat koreksi penerimaan</button>
   </form>
   <h4>Histori koreksi</h4>
   <ul class="admin-records"><li v-for="row in data.records.data" :key="row.id"><div><strong>{{row.kind==='refund'?'Refund':'Reversal'}} · {{rupiah(row.principal_idr)}}</strong><p>{{row.evidence_reference}} · {{row.occurred_on}} · biaya gateway {{rupiah(row.gateway_fee_idr)}}</p><p>{{row.reason}}</p><p v-for="item in row.items" :key="item.invoice_id">Invoice {{item.invoice_id.slice(0,8)}} · {{rupiah(item.amount_idr)}}<span v-if="item.recovery_invoice_id"> · pengganti {{item.recovery_invoice_id.slice(0,8)}}</span></p></div></li><li v-if="!data.records.data.length">Belum ada koreksi pada penerimaan ini.</li></ul>
   <div v-if="data.records.last_page>1" class="admin-pagination"><button type="button" :disabled="busy||data.records.current_page<=1" @click="load(data.records.current_page-1)">Sebelumnya</button><span>{{data.records.current_page}} / {{data.records.last_page}}</span><button type="button" :disabled="busy||data.records.current_page>=data.records.last_page" @click="load(data.records.current_page+1)">Berikutnya</button></div>
  </template>
 </section>
</template>
