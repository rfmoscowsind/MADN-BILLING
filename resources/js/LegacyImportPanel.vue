<script setup lang="ts">
import {computed,onMounted,ref} from 'vue';
import {request} from './api';
import {rupiah,type Page} from './catalog';

type Readiness={source:string;source_digest:string;status:'review_required'|'ready_for_planning';ready_for_planning:boolean;needs_batching:boolean;independent_totals_match:boolean;source_totals:Totals;blocked_services:number;blocker_counts:{code:string;services:number}[];global_blockers:string[];services:{row:number;customer_id:number;paket_id:number;access_type:string;blockers:string[]}[];invoice_issues:{invoice_id:number;customer_id:number;blockers:string[]}[];enrichment_required:{customer_id:number;fields:Record<string,null>}[]};
type Totals={customers:number;locations:number;services:number;open_items:number;opening_idr:number};
type Batch={id:string;source:string;cutoff_on:string;digest:string;totals:Totals;created_at:string;committed_at:string|null;commit_note:string|null};
type Detail=Batch&{conflicts:{kind:string;key:string;reason:string}[];services:{customer_key:string;location_key:string;service_key:string;product_id:string;product_revision:number;opening_idr:number}[];mapping:{kind:string;external_id:string;entity_id:string}[]};
type Reconciliation={batch_id:string;cutoff_on:string;inventory_only:boolean;integrity_ok:boolean;source_totals:Totals;matched_opening_idr:number;open_original_idr:number|null;open_recovery_idr:number|null;conflicts:{kind:string;key:string;reason:string}[];services:{service_key:string;subscription_id:string|null;status:string|null;access_type:string|null;binding_state:'none'|'recent_record'|'stale_record';binding_id:string|null;observed_at:string|null;opening_idr:number;open_original_idr:number|null;open_recovery_idr:number|null;blockers:string[]}[]};
const reconciliation=ref<Reconciliation|null>(null);
const readiness=ref<Readiness|null>(null);const reviewPage=ref(1);
const reviewLabels:Record<string,string>={segment_required:'Segmen perlu diverifikasi',site_label_required:'Nama lokasi belum diisi',site_address_required:'Alamat lokasi belum diverifikasi',product_mapping_required:'Mapping paket belum ditentukan',static_adoption_review:'Layanan static memerlukan review adopsi tersendiri',duplicate_service:'ID layanan berulang',deleted_service:'Layanan telah dihapus di sumber',contact_phone_review:'Nomor kontak perlu diperiksa',contact_email_review:'Email kontak perlu diperiksa',opening_invoice_review:'Invoice awal perlu rekonsiliasi',duplicate_product_mapping:'Mapping paket berulang',independent_totals_mismatch:'Total kontrol independen tidak cocok',duplicate_invoice:'ID invoice berulang',unlinked_invoice:'Invoice tidak terhubung ke layanan',receipt_reconciliation_required:'Ada pembayaran yang harus direkonsiliasi',invoice_date_review:'Tanggal invoice perlu diperiksa'};
const reviewRows=computed(()=>readiness.value?.services.slice((reviewPage.value-1)*25,reviewPage.value*25)??[]);
const blockerLabels:Record<string,string>={mapping_integrity:'Mapping tidak cocok',trusted_ipoe_adapter_unverified:'Adapter circuit IPoE belum terverifikasi',fresh_binding_required:'Butuh binding baru',subscription_state_review:'Periksa status layanan',provider_review:'Review provider pembayaran',opening_ledger_integrity:'Integritas saldo perlu diperiksa',opening_debt_review:'Saldo terbuka perlu direkonsiliasi',operator_cutover_and_live_verification_required:'Verifikasi perangkat langsung dan cutover operator'};
const bindingLabels={none:'Belum ada binding',recent_record:'Catatan binding terbaru',stale_record:'Catatan binding kedaluwarsa'};
const props=defineProps<{organization:{id:number;permissions:string[]};disabled:boolean}>();
const path='/organizations/'+props.organization.id+'/migration/imports';
const manage=computed(()=>['customers.manage','subscriptions.manage','billing.issue','network.manage','network.review','migration.import'].every(p=>props.organization.permissions.includes(p)));
const rows=ref<Page<Batch>|null>(null);const detail=ref<Detail|null>(null);const input=ref<Record<string,unknown>|null>(null);const fileName=ref('');
const busy=ref(false);const error=ref('');const notice=ref('');const note=ref('');const confirmed=ref(false);
const disabledNow=computed(()=>props.disabled||busy.value);
function fail(e:unknown){error.value=e instanceof Error?e.message:'Permintaan import gagal.';}
async function load(page=1){busy.value=true;error.value='';try{rows.value=await request<Page<Batch>>(path+'?page='+page);}catch(e){fail(e);}finally{busy.value=false;}}
async function selectFile(event:Event){readiness.value=null;reviewPage.value=1;input.value=null;fileName.value='';error.value='';const file=(event.target as HTMLInputElement).files?.[0];if(!file)return;if(file.size>512*1024){error.value='Batas file 512 KiB.';return;}try{const body:unknown=JSON.parse(await file.text());if(!body||typeof body!=='object'||Array.isArray(body))throw new Error('Format JSON tidak sesuai.');const parsed=body as Record<string,unknown>;input.value={...parsed,request_id:parsed.request_id??crypto.randomUUID()};fileName.value=file.name;}catch(e){fail(e);}}
async function open(id:string){busy.value=true;error.value='';notice.value='';detail.value=null;reconciliation.value=null;note.value='';confirmed.value=false;try{detail.value=await request<Detail>(path+'/'+id);}catch(e){fail(e);}finally{busy.value=false;}}
async function stage(){if(!input.value||!manage.value||disabledNow.value||(input.value.format==='billingnew-v1'&&(!readiness.value?.ready_for_planning||readiness.value.needs_batching)))return;busy.value=true;error.value='';notice.value='';reconciliation.value=null;try{detail.value=await request<Detail>(input.value.format==='billingnew-v1'?path+'/billingnew':path,'POST',input.value);note.value='';confirmed.value=false;notice.value='Snapshot disimpan. Belum ada pelanggan atau invoice yang dibuat.';await load();}catch(e){fail(e);}finally{busy.value=false;}}
async function commit(){if(!detail.value||detail.value.committed_at||detail.value.conflicts.length||!confirmed.value||!manage.value||disabledNow.value)return;busy.value=true;error.value='';notice.value='';try{detail.value=await request<Detail>(path+'/'+detail.value.id+'/commit','POST',{expected_digest:detail.value.digest,note:note.value.trim(),confirmed:true});confirmed.value=false;notice.value='Import tercatat. Layanan tetap belum diadopsi; jaringan tidak berubah.';await load();}catch(e){fail(e);}finally{busy.value=false;}}
async function reconcile(){
    if(!detail.value?.committed_at||disabledNow.value)return;
    const id=detail.value.id;busy.value=true;error.value='';reconciliation.value=null;
    try{reconciliation.value=await request<Reconciliation>(path+'/'+id+'/reconciliation');}
    catch(e){fail(e);}finally{busy.value=false;}
}
async function reviewSource(){
 if(!input.value||input.value.format!=='billingnew-v1'||!manage.value||disabledNow.value)return;
 busy.value=true;error.value='';readiness.value=null;reviewPage.value=1;
 try{readiness.value=await request<Readiness>(path+'/billingnew/review','POST',input.value);}
 catch(e){fail(e);}finally{busy.value=false;}
}
function downloadWorksheet(){
 if(!readiness.value)return;
 const report=readiness.value;const body={format:'billingnew-enrichment-review-v1',source:report.source,source_digest:report.source_digest,instruction:'Isi data terverifikasi pada salinan export baru. Worksheet ini bukan payload import.',services:report.enrichment_required};
 const url=URL.createObjectURL(new Blob([JSON.stringify(body,null,2)+'\n'],{type:'application/json'}));const link=document.createElement('a');link.href=url;link.download='billingnew-enrichment-required.json';link.click();URL.revokeObjectURL(url);
}
onMounted(()=>void load());
</script>
<template>
<section class="admin-section">
  <div class="admin-heading"><h3>Import pelanggan legacy</h3><button type="button" class="secondary-button" :disabled="disabledNow" @click="load()">Muat ulang</button></div>
  <details><summary>Format dan batas impor</summary><p>Gunakan JSON normalisasi atau export BILLINGNEW v1 yang telah dipetakan ke revisi paket dan disertai jumlah record serta total saldo awal independen. Maksimal 100 layanan, 200 invoice terbuka, 512 KiB. Tidak mengambil alih jaringan atau mengimpor riwayat pembayaran.</p></details>
  <p v-if="error" role="alert" class="form-error">{{error}}</p><p v-if="notice" role="status" class="form-notice">{{notice}}</p>
  <form v-if="manage" class="identity-form admin-editor" @submit.prevent="stage"><label>File JSON normalisasi / BILLINGNEW v1<input type="file" accept="application/json,.json" :disabled="disabledNow" @change="selectFile"></label><p v-if="fileName">{{fileName}}</p><div class="security-actions"><button v-if="input?.format==='billingnew-v1'" type="button" class="secondary-button" :disabled="disabledNow" @click="reviewSource">Periksa kelengkapan sumber</button><button type="submit" :disabled="disabledNow||!input||(input.format==='billingnew-v1'&&(!readiness?.ready_for_planning||readiness.needs_batching))">Periksa dan simpan snapshot</button></div></form>
  <section v-if="readiness" class="admin-editor">
    <div class="admin-heading"><h4>Kelengkapan data sumber</h4><button v-if="readiness.enrichment_required.length" type="button" class="secondary-button" :disabled="disabledNow" @click="downloadWorksheet">Unduh daftar pelengkapan</button></div>
    <p :class="readiness.ready_for_planning?'form-notice':'form-error'" :role="readiness.ready_for_planning?'status':'alert'">{{readiness.ready_for_planning?'Struktur siap diperiksa pada tahap snapshot.':readiness.blocked_services+' layanan memerlukan review.'}}</p>
    <p>{{readiness.source_totals.services}} layanan · {{readiness.source_totals.open_items}} invoice terbuka · saldo {{rupiah(readiness.source_totals.opening_idr)}}. Total kontrol {{readiness.independent_totals_match?'cocok':'tidak cocok'}}.</p>
    <p>Segmen dan alamat harus berasal dari pemeriksaan yang sah. Koordinat, nama, atau jenis akses tidak menentukan keduanya secara otomatis. Belum ada pelanggan, invoice, atau konfigurasi jaringan yang dibuat.</p>
    <p v-if="readiness.needs_batching" class="form-notice">File ini perlu dibagi menjadi batch maksimal 100 layanan dan 200 invoice setelah data dilengkapi. Siapkan batch melalui fasilitas perencanaan import lokal, kemudian unggah masing-masing file.</p>
    <ul v-if="readiness.blocker_counts.length||readiness.global_blockers.length"><li v-for="item in readiness.blocker_counts" :key="item.code">{{reviewLabels[item.code]??item.code}}: {{item.services}} layanan</li><li v-for="code in readiness.global_blockers" :key="code">{{reviewLabels[code]??code}}</li></ul>
    <ul class="admin-records"><li v-for="row in reviewRows" :key="row.row"><div><strong>Layanan sumber {{row.customer_id}} · {{row.access_type}}</strong><p>Paket sumber {{row.paket_id}} · {{row.blockers.length?row.blockers.map(code=>reviewLabels[code]??code).join(' / '):'Kolom wajib lengkap'}}</p></div></li></ul>
    <div v-if="readiness.services.length>25" class="admin-pagination"><button type="button" class="secondary-button" :disabled="disabledNow||reviewPage<=1" @click="reviewPage--">Sebelumnya</button><span>{{reviewPage}} / {{Math.ceil(readiness.services.length/25)}}</span><button type="button" class="secondary-button" :disabled="disabledNow||reviewPage>=Math.ceil(readiness.services.length/25)" @click="reviewPage++">Berikutnya</button></div>
    <details v-if="readiness.invoice_issues.length"><summary>Invoice yang perlu rekonsiliasi ({{readiness.invoice_issues.length}})</summary><ul><li v-for="(row,index) in readiness.invoice_issues" :key="index">Invoice sumber {{row.invoice_id}} · {{row.blockers.map(code=>reviewLabels[code]??code).join(' / ')}}</li></ul></details>
  </section>
  <p v-if="busy" aria-live="polite">Memproses import…</p>
  <ul v-if="rows" class="admin-records"><li v-for="row in rows.data" :key="row.id"><div><strong>{{row.source}} · {{row.committed_at?'Sudah diimport':'Draft'}}</strong><p>{{row.cutoff_on}} · {{row.totals.services}} layanan · {{rupiah(row.totals.opening_idr)}}</p></div><button type="button" class="secondary-button" :disabled="disabledNow" @click="open(row.id)">Periksa</button></li><li v-if="!rows.data.length">Belum ada batch import.</li></ul>
  <div v-if="rows&&rows.last_page>1" class="admin-pagination"><button type="button" class="secondary-button" :disabled="disabledNow||rows.current_page<=1" @click="load(rows.current_page-1)">Sebelumnya</button><span>{{rows.current_page}} / {{rows.last_page}}</span><button type="button" class="secondary-button" :disabled="disabledNow||rows.current_page>=rows.last_page" @click="load(rows.current_page+1)">Berikutnya</button></div>
  <div v-if="detail" class="admin-editor">
    <div class="admin-heading"><h4>{{detail.source}} — {{detail.committed_at?'Tercatat':'Review sebelum commit'}}</h4><button type="button" class="secondary-button" :disabled="disabledNow" @click="detail=null">Tutup</button></div>
    <dl class="finance-totals"><div><dt>Pelanggan</dt><dd>{{detail.totals.customers}}</dd></div><div><dt>Lokasi</dt><dd>{{detail.totals.locations}}</dd></div><div><dt>Layanan</dt><dd>{{detail.totals.services}}</dd></div><div><dt>Invoice terbuka</dt><dd>{{detail.totals.open_items}}</dd></div><div><dt>Saldo awal</dt><dd>{{rupiah(detail.totals.opening_idr)}}</dd></div></dl>
    <p>Cutoff {{detail.cutoff_on}}</p><p class="account-id">Digest: {{detail.digest}}</p>
    <p v-if="detail.conflicts.length" role="alert" class="form-error">{{detail.conflicts.length}} konflik. Perbaiki export dan buat snapshot baru.</p>
    <ul v-if="detail.conflicts.length" class="admin-records"><li v-for="(c,i) in detail.conflicts" :key="i"><div><strong>{{c.kind}} · {{c.key}}</strong><p>{{c.reason}}</p></div></li></ul>
    <details><summary>Mapping paket per layanan ({{detail.services.length}})</summary><ul class="admin-records"><li v-for="(s,i) in detail.services" :key="i"><div><strong>{{s.customer_key}} / {{s.location_key}} / {{s.service_key}}</strong><p class="account-id">Paket {{s.product_id}} · revisi {{s.product_revision}}</p><p>{{rupiah(s.opening_idr)}}</p></div></li></ul></details>
    <form v-if="manage&&!detail.committed_at&&!detail.conflicts.length" class="identity-form" @submit.prevent="commit"><label>Catatan rekonsiliasi<textarea v-model="note" required maxlength="500" :disabled="disabledNow"></textarea></label><label class="check-row"><input type="checkbox" v-model="confirmed" required :disabled="disabledNow"> Saya telah memeriksa sumber, mapping, duplikasi pelanggan, saldo awal, dan persetujuan import. Layanan akan tetap belum diadopsi.</label><button type="submit" :disabled="disabledNow||!confirmed">Commit import terverifikasi</button></form>
    <section v-if="detail.committed_at" class="admin-section">
      <div class="admin-heading"><h4>Rekonsiliasi sebelum adopsi</h4><button class="secondary-button" type="button" :disabled="disabledNow" @click="reconcile">Periksa ulang</button></div>
      <p>Periksa mapping, saldo asli, kewajiban pengganti reversal dan catatan binding. Pemeriksaan inventaris ini tidak mengambil alih perangkat atau mengaktifkan layanan.</p>
      <template v-if="reconciliation">
        <p :role="reconciliation.integrity_ok?'status':'alert'" :class="reconciliation.integrity_ok?'form-notice':'form-error'">{{reconciliation.integrity_ok?'Mapping dan ledger cocok dengan snapshot.':'Ada perbedaan mapping atau ledger; hentikan cutover.'}}</p>
        <dl class="finance-totals"><div><dt>Saldo sumber</dt><dd>{{rupiah(reconciliation.source_totals.opening_idr)}}</dd></div><div><dt>Saldo tercocokkan</dt><dd>{{rupiah(reconciliation.matched_opening_idr)}}</dd></div><div><dt>Saldo asli terbuka</dt><dd>{{reconciliation.open_original_idr===null?'Perlu review':rupiah(reconciliation.open_original_idr)}}</dd></div><div><dt>Tagihan pengganti terbuka</dt><dd>{{reconciliation.open_recovery_idr===null?'Perlu review':rupiah(reconciliation.open_recovery_idr)}}</dd></div></dl>
        <ul v-if="reconciliation.conflicts.length" class="admin-records"><li v-for="(c,i) in reconciliation.conflicts" :key="i"><div><strong>{{c.kind}} - {{c.key}}</strong><p>{{c.reason}}</p></div></li></ul>
        <ul class="admin-records"><li v-for="service in reconciliation.services" :key="service.service_key"><div><strong>{{service.service_key}} - {{service.access_type??'Tidak diketahui'}}</strong><p>{{service.status??'Mapping hilang'}} - {{bindingLabels[service.binding_state]}}</p><p v-if="service.observed_at">Pemeriksaan binding: {{service.observed_at}}</p><p>Saldo awal {{rupiah(service.opening_idr)}} - terbuka {{service.open_original_idr===null||service.open_recovery_idr===null?'Perlu review':rupiah(service.open_original_idr+service.open_recovery_idr)}}</p><p>{{service.blockers.map(x=>blockerLabels[x]??x).join(' / ')}}</p></div></li></ul>
      </template>
    </section>
    <details v-if="detail.committed_at"><summary>Referensi hasil import ({{detail.mapping.length}})</summary><p>{{detail.commit_note}}</p><ul class="admin-records"><li v-for="m in detail.mapping" :key="m.entity_id"><div><strong>{{m.kind}} · {{m.external_id}}</strong><p class="account-id">{{m.entity_id}}</p></div></li></ul></details>
  </div>
</section>
</template>
