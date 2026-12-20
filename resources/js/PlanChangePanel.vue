<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { request } from './api';
import { rupiah, type Page } from './catalog';
type Option = { mapping_id:string; product_id:string; product_revision:number; name:string; monthly_price_idr:number; download_kbps:number; upload_kbps:number };
type Mode = ''|'pay_first'|'next_bill'|'next_period';
type Quote = { product_id:string; product_revision:number; mapping_id:string; mode:Exclude<Mode,''>; direction:string; intent_version:number; quoted_charge_idr:number; scheduled_on:string; recurring_effective_on:string; period_start:string; period_end:string; remaining_days:number; period_days:number; old_monthly_idr:number; new_monthly_idr:number; payment_required_before_network:boolean; current_charge_idr:number; future_charge_idr:number; future_cycles:{period_start:string;period_end:string;supplement_idr:number}[] };
type Change = { id:string; status:string; mode:string; direction:string; scheduled_on:string; applied_on:string|null; invoice_id:string|null; quoted_charge_idr:number; actual_charge_idr:number|null; refund_outstanding_idr:number; network_verified:boolean; reason:string; cancellation_reason:string|null; current_intent_version:number|null; rollback_intent_version:number|null; rollback_reason:string|null; rollback_verified_at:string|null; quote:{from_mapping_id?:string} };
const props=defineProps<{organization:{id:number;permissions:string[]};subscriptionId:string;disabled:boolean}>();
const emit=defineEmits<{changed:[]}>();
const base=computed(()=>'/organizations/'+props.organization.id+'/subscriptions/'+props.subscriptionId);
const canManage=computed(()=>['subscriptions.manage','billing.issue','network.provision'].every(p=>props.organization.permissions.includes(p)));
const canCancel=computed(()=>['subscriptions.manage','billing.adjust'].every(p=>props.organization.permissions.includes(p)));
const canRollback=computed(()=>canCancel.value&&props.organization.permissions.includes('network.provision'));
const rollbackTarget=ref<Change|null>(null);const rollbackReason=ref('');const rollbackMapping=ref('');const rollbackConfirmed=ref(false);const rollbackKey=ref('');
const changes=ref<Page<Change>|null>(null);const options=ref<Page<Option>|null>(null);const q=ref('');const mapping=ref('');const mode=ref<Mode>('');
const quote=ref<Quote|null>(null);const reason=ref('');const requestId=ref('');const loading=ref(false);const error=ref('');const notice=ref('');
const cancelId=ref('');const cancelReason=ref('');const busy=computed(()=>props.disabled||loading.value);
const labels:Record<string,string>={awaiting_payment:'Menunggu pembayaran',scheduled:'Terjadwal',network_pending:'Menunggu verifikasi jaringan',rollback_pending:'Menunggu pengembalian paket awal',applied:'Jaringan terverifikasi',cancelled:'Dibatalkan',review_required:'Perlu rekonsiliasi'};
function fail(e:unknown){error.value=e instanceof Error?e.message:'Perubahan paket belum dapat diproses.';}
async function load(page=1){
 loading.value=true;error.value='';
 try{changes.value=await request<Page<Change>>(base.value+'/plan-changes?page='+page);}
 catch(e){fail(e);}finally{loading.value=false;}
}
async function loadOptions(page=1){
 loading.value=true;error.value='';quote.value=null;mapping.value='';
 try{options.value=await request<Page<Option>>(base.value+'/plan-change-options?'+new URLSearchParams({page:String(page),q:q.value.trim()}));}
 catch(e){fail(e);}finally{loading.value=false;}
}
async function preview(){
 const selected=options.value?.data.find(x=>x.mapping_id===mapping.value);if(!selected||busy.value)return;
 loading.value=true;error.value='';quote.value=null;requestId.value='';
 try{quote.value=await request<Quote>(base.value+'/plan-changes/preview','POST',{product_id:selected.product_id,product_revision:selected.product_revision,mapping_id:selected.mapping_id,...(mode.value?{mode:mode.value}:{})});}
 catch(e){fail(e);}finally{loading.value=false;}
}
async function save(){
 if(busy.value||!quote.value||!reason.value.trim()||!canManage.value)return;
 loading.value=true;error.value='';notice.value='';if(!requestId.value)requestId.value=crypto.randomUUID();const value=quote.value;
 try{await request(base.value+'/plan-changes','POST',{request_id:requestId.value,product_id:value.product_id,product_revision:value.product_revision,mapping_id:value.mapping_id,mode:value.mode,expected_charge_idr:value.quoted_charge_idr,expected_intent_version:value.intent_version,reason:reason.value.trim()});
 quote.value=null;reason.value='';requestId.value='';notice.value='Perubahan tercatat. Status jaringan mengikuti hasil verifikasi.';await load();emit('changed');}
 catch(e){fail(e);}finally{loading.value=false;}
}
async function cancel(){
 if(busy.value||!cancelId.value||!cancelReason.value.trim())return;
 loading.value=true;error.value='';
 try{await request(base.value+'/plan-changes/'+cancelId.value+'/cancel','POST',{reason:cancelReason.value.trim()});cancelId.value='';cancelReason.value='';await load();emit('changed');}
 catch(e){fail(e);}finally{loading.value=false;}
}
function openRollback(row:Change){
 if(busy.value||!canRollback.value)return;
 rollbackTarget.value=row;rollbackReason.value='';rollbackMapping.value='';rollbackConfirmed.value=false;rollbackKey.value='';cancelId.value='';
}
async function rollback(){
 const row=rollbackTarget.value;
 if(busy.value||!canRollback.value||!row?.current_intent_version||!rollbackConfirmed.value||!rollbackReason.value.trim())return;
 loading.value=true;error.value='';notice.value='';rollbackKey.value||=crypto.randomUUID();
 try{
  await request(base.value+'/plan-changes/'+row.id+'/rollback','POST',{request_id:rollbackKey.value,expected_intent_version:row.current_intent_version,reason:rollbackReason.value.trim(),confirmed:true,...(rollbackMapping.value.trim()?{original_mapping_id:rollbackMapping.value.trim()}:{})});
  rollbackTarget.value=null;rollbackKey.value='';notice.value='Pengembalian paket awal masuk antrean. Pembatalan dan tinjauan pengembalian pembayaran menunggu verifikasi jaringan.';await load();emit('changed');
 }catch(e){fail(e);}finally{loading.value=false;}
}
watch([mapping,mode],()=>{quote.value=null;requestId.value='';});
watch(()=>props.subscriptionId,()=>{changes.value=null;options.value=null;quote.value=null;void load();});
onMounted(()=>void load());
</script>
<template>
 <section class="admin-section">
  <div class="admin-heading"><h4>Perubahan paket</h4><button type="button" class="secondary-button" :disabled="busy" @click="load(changes?.current_page??1)">Muat ulang</button></div>
  <p v-if="error" role="alert" class="form-error">{{error}}</p><p v-if="notice" role="status" class="form-notice">{{notice}}</p><p v-if="loading" aria-live="polite">Memuat perubahan paket…</p>
  <ul v-if="changes" class="admin-records"><li v-for="row in changes.data" :key="row.id"><div><strong>{{labels[row.status]??row.status}}</strong><p>{{row.direction}} · {{row.mode}} · jadwal {{row.scheduled_on}}<span v-if="row.applied_on"> · terverifikasi {{row.applied_on}}</span></p><p>Selisih penawaran {{rupiah(row.quoted_charge_idr)}}<span v-if="row.actual_charge_idr!==null"> · aktual {{rupiah(row.actual_charge_idr)}}</span></p><p v-if="row.invoice_id">Invoice {{row.invoice_id.slice(0,8)}} tersedia di Tagihan.</p><p v-if="row.refund_outstanding_idr>0" class="form-notice">Pengembalian yang perlu direkonsiliasi: {{rupiah(row.refund_outstanding_idr)}}.</p><p>{{row.reason}}</p><p v-if="row.cancellation_reason">Pembatalan: {{row.cancellation_reason}}</p></div><button v-if="canCancel&&['awaiting_payment','scheduled'].includes(row.status)" type="button" class="secondary-button" :disabled="busy" @click="cancelId=row.id;cancelReason=''">Batalkan</button><button v-if="canRollback && ['network_pending','review_required'].includes(row.status)" type="button" class="secondary-button" :disabled="busy || !row.current_intent_version" @click="openRollback(row)">Kembalikan paket awal</button></li><li v-if="!changes.data.length">Belum ada perubahan paket.</li></ul>
  <div v-if="changes&&changes.last_page>1" class="admin-pagination"><button type="button" :disabled="busy||changes.current_page<=1" @click="load(changes.current_page-1)">Sebelumnya</button><span>{{changes.current_page}} / {{changes.last_page}}</span><button type="button" :disabled="busy||changes.current_page>=changes.last_page" @click="load(changes.current_page+1)">Berikutnya</button></div>
  <form v-if="cancelId" class="identity-form admin-editor" @submit.prevent="cancel"><label>Alasan pembatalan<textarea v-model="cancelReason" required maxlength="500" :disabled="busy"></textarea></label><div class="admin-actions"><button type="submit" :disabled="busy">Konfirmasi pembatalan</button><button type="button" class="secondary-button" :disabled="busy" @click="cancelId=''">Tutup</button></div></form>
  <form v-if="rollbackTarget" class="identity-form admin-editor" @submit.prevent="rollback">
   <h4>Kembalikan paket awal</h4><p>Antrekan profil awal untuk layanan ini. Penagihan tetap mengikuti paket yang terakhir terverifikasi. Tinjauan refund baru dibuka setelah pengembalian jaringan terverifikasi.</p>
   <label v-if="!rollbackTarget.quote.from_mapping_id">ID mapping awal untuk riwayat lama<input v-model="rollbackMapping" required maxlength="36" :disabled="busy"></label>
   <label>Alasan pengembalian<textarea v-model="rollbackReason" required maxlength="500" :disabled="busy"></textarea></label>
   <label class="check-row"><input v-model="rollbackConfirmed" type="checkbox" required :disabled="busy">Saya sudah memeriksa layanan dan paket awal yang akan dikembalikan.</label>
   <div class="admin-actions"><button type="submit" :disabled="busy || !rollbackConfirmed">Antrekan pengembalian paket</button><button type="button" class="secondary-button" :disabled="busy" @click="rollbackTarget=null">Tutup</button></div>
  </form>
  <details v-if="canManage" class="admin-section"><summary>Ajukan perubahan paket</summary>
   <form class="customer-filter" @submit.prevent="loadOptions()"><label>Cari paket yang sudah dipetakan<input v-model="q" maxlength="120" :disabled="busy"></label><button type="submit" class="secondary-button" :disabled="busy">Muat pilihan paket</button></form>
   <form v-if="options" class="identity-form admin-editor" @submit.prevent="preview">
    <label>Paket tujuan<select v-model="mapping" required :disabled="busy"><option value="" disabled>Pilih paket</option><option v-for="row in options.data" :key="row.mapping_id" :value="row.mapping_id">{{row.name}} · {{rupiah(row.monthly_price_idr)}} · revisi {{row.product_revision}}</option></select></label>
    <p v-if="!options.data.length">Belum ada paket tersedia dengan mapping pada NAS layanan ini.</p>
    <div v-if="options.last_page>1" class="admin-pagination"><button type="button" :disabled="busy||options.current_page<=1" @click="loadOptions(options.current_page-1)">Pilihan sebelumnya</button><span>{{options.current_page}} / {{options.last_page}}</span><button type="button" :disabled="busy||options.current_page>=options.last_page" @click="loadOptions(options.current_page+1)">Pilihan berikutnya</button></div>
    <label>Waktu perubahan<select v-model="mode" :disabled="busy"><option value="">Ikuti kebijakan paket</option><option value="pay_first">Upgrade setelah bayar selisih</option><option value="next_bill">Upgrade, selisih pada tagihan berikutnya</option><option value="next_period">Periode berikutnya</option></select></label><p>Downgrade berlaku periode berikutnya. Tanggal billing tetap.</p><button type="submit" :disabled="busy||!mapping">Hitung penawaran</button>
   </form>
   <form v-if="quote" class="identity-form admin-editor" @submit.prevent="save"><h4>Penawaran perubahan</h4><p>{{rupiah(quote.old_monthly_idr)}} → {{rupiah(quote.new_monthly_idr)}} per bulan. Total penyesuaian {{rupiah(quote.quoted_charge_idr)}}. Periode berjalan menyisakan {{quote.remaining_days}} dari {{quote.period_days}} hari.</p><p v-if="quote.future_charge_idr">Selisih periode berjalan {{rupiah(quote.current_charge_idr)}} · tambahan untuk periode yang sudah diterbitkan {{rupiah(quote.future_charge_idr)}}.</p><ul v-if="quote.future_cycles?.length"><li v-for="cycle in quote.future_cycles" :key="cycle.period_start">{{cycle.period_start}} — {{cycle.period_end}} · tambahan {{rupiah(cycle.supplement_idr)}}</li></ul><p>Jadwal {{quote.scheduled_on}} · {{quote.payment_required_before_network?'Pembayaran terverifikasi diperlukan sebelum penerapan.':'Penerapan mengikuti worker dan verifikasi jaringan.'}}</p><label>Alasan perubahan<textarea v-model="reason" required maxlength="500" :disabled="busy"></textarea></label><button type="submit" :disabled="busy">Simpan perubahan paket</button></form>
  </details>
 </section>
</template>
