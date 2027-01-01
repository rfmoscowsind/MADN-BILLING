<script setup lang="ts">
import Modal from './Modal.vue'
import {confirmAction} from "./confirm"
import {ref,onMounted,computed} from 'vue'
const props=defineProps<{admin:boolean,csrf:string,view:string}>()
const query=ref(''),filter=ref(''),total=ref(0)
const method=ref("transfer")
const rows=ref<any[]>([]),page=ref(1),last=ref(1),busy=ref(false),msg=ref(''),selected=ref<any>(),reference=ref(''),amount=ref<number>()
const money=new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:0})
const ids=ref<number[]>([]),upload=ref<any>(),file=ref<File>()
const candidates=computed(()=>rows.value.filter(i=>!i.paid_at&&i.user_id===selected.value?.user_id))
const batch=computed(()=>candidates.value.filter(i=>ids.value.includes(i.id)))
const sum=computed(()=>batch.value.reduce((a,i)=>a+Number(i.amount),0))
const proofs=computed(()=>batch.value.filter(i=>i.proof))
const delta=computed(()=>Number(amount.value||0)-sum.value)
function openBill(r:any){
 selected.value=r;ids.value=[r.id];method.value='transfer';amount.value=Number(r.amount);reference.value='';msg.value=''
}
async function submitProof(){
 if(!file.value||busy.value)return
 busy.value=true;msg.value=''
 try{
 const body=new FormData();body.append('id',upload.value.id);body.append('proof',file.value)
 const res=await fetch('/billing/proof',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':props.csrf},body})
 if(!res.ok)throw Error((await res.json()).message)
 upload.value=null;file.value=undefined
 }catch(e){msg.value=e instanceof Error?e.message:'Unggahan gagal';return}
 finally{busy.value=false}
 await load(page.value)
}
async function reject(){
 if(!await confirmAction('Tolak bukti transfer?','Pelanggan dapat mengunggah ulang.','Tolak',true))return
 try{await request('reject',{proof:proofs.value[0].proof});selected.value=null;await load(page.value)}
 catch{msg.value='Gagal menolak bukti. Muat ulang tagihan.'}
}
async function request(action:string,body:object){
 const r=await fetch('/billing/'+action,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(body)})
 if(action==='export'&&r.ok){
  const link=document.createElement('a');link.href=URL.createObjectURL(await r.blob());link.download='laporan-'+period.value+'.csv';link.click();setTimeout(()=>URL.revokeObjectURL(link.href),1000);return
 }
 const data=await r.json()
 if(!r.ok)throw Error(data.message||'Gagal memuat tagihan')
 return data
}
async function load(n=1,action=''){
 if(busy.value)return
 busy.value=true;msg.value=''
 try{
  if(action==='issue'&&!await confirmAction('Terbitkan tagihan?','Proses semua langganan yang sudah masuk periode H−7.','Terbitkan'))return
  if(action==='issue')msg.value=(await request(action,{})).issued+' tagihan baru.'
  if(action==='pay'){
   if(!await confirmAction('Konfirmasi pembayaran?',selected.value.name+' · #'+ids.value.join(', #')+' · Masuk '+money.format(amount.value!)+' · Perubahan saldo '+money.format(delta.value)+' · '+(method.value==='cash'?'Tunai':'Transfer')+' · '+reference.value,'Tandai lunas'))return
   await request('settle',{ids:ids.value,method:method.value,reference:reference.value,amount:amount.value,credit:Math.max(0,-delta.value),proof:proofs.value[0]?.proof})
   selected.value=null;msg.value='Pembayaran tercatat.'
  }
  const data=await request('list',{page:n,q:query.value,status:filter.value})
  total.value=data.total;rows.value=data.data;page.value=n;last.value=data.last_page
 }catch(e){msg.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
onMounted(()=>{if(props.view==='Tagihan')load()})
const period=ref(new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Jakarta',year:'numeric',month:'2-digit'}).format(new Date()))
const expenseOpen=ref(false)
const daily=ref<any[]>([])
const costs=ref<any[]>([])
async function expense(event:Event){
 if(busy.value)return
 busy.value=true
 const form=event.target as HTMLFormElement
 try{await request('expense',Object.fromEntries(new FormData(form)));period.value=form.spent_on.value.slice(0,7);expenseOpen.value=false;await report();msg.value='Pengeluaran tersimpan.'}
 catch(e){msg.value=(e as Error).message}
 finally{busy.value=false}
}
const summary=ref<any>(),services=ref<any[]>([]),sid=ref<number>(),items=ref<any[]>([])
function extras(x:any){return typeof x==='string'?JSON.parse(x):x||[]}
function selectService(){items.value=extras(services.value.find(x=>x.id===sid.value)?.extras).map((x:any)=>({...x}))}
async function report(){
 if(!props.admin||!period.value)return
 try{const result=await request('report',{month:period.value});daily.value=result.daily||[];costs.value=result.expenses;summary.value=result.summary;services.value=result.services}
 catch(e){msg.value=(e as Error).message}
}
async function removeExtra(i:number){
 if(await confirmAction('Hapus add-on?',(items.value[i].name||'Add-on ini')+' akan dihapus dari daftar. Simpan untuk menerapkan ke tagihan baru.','Hapus',true))items.value.splice(i,1)
}
async function apply(){
 try{await request('extras',{id:sid.value,items:items.value});await report();msg.value='Add-on tersimpan untuk tagihan baru.'}
 catch(e){msg.value=(e as Error).message}
}
onMounted(()=>{if(props.view!=='Tagihan')report()})
</script>
<template><section class="wide finance">
<div class="row between"><h2>{{view}}{{view==='Tagihan'?' · '+total:''}}</h2><button v-if="admin&&view==='Tagihan'" :disabled="busy" @click="load(1,'issue')">Terbitkan sampai H−7</button></div>
<template v-if="admin&&view!=='Tagihan'">
<div class="row summary" v-if="view!=='Add-on'"><input type="month" aria-label="Bulan laporan" v-model="period" @change="report"><template v-if="summary">
<span>{{summary.total}} tagihan jatuh tempo <b>{{money.format(summary.issued)}}</b></span>
<span>Belum lunas <b>{{money.format(summary.outstanding)}}</b></span>
<span>Penerimaan <b>{{money.format(summary.received)}}</b></span>
<span>Pengeluaran <b>{{money.format(summary.spent)}}</b></span><span>Arus kas bersih <b>{{money.format(summary.net)}}</b></span>
<button @click="request('export',{month:period}).catch(e=>msg=e.message)">Ekspor CSV</button></template></div>
<button v-if="view==='Pengeluaran'" class="primary" @click="msg='';expenseOpen=true" :disabled="busy">+ Pengeluaran</button>
<Modal v-if="expenseOpen" title="Catat pengeluaran" :busy="busy" @close="expenseOpen=false">
<form class="entry" @submit.prevent="expense">
<label>Tanggal<input required name="spent_on" type="date"></label>
<label>Kategori<input required name="category" maxlength="60"></label>
<label>Keterangan<input name="description" required maxlength="200"></label>
<label>Referensi unik<input name="reference" required maxlength="100"></label>
<label>Nominal (Rp)<input required type="number" name="amount" min="1"></label>
<p v-if="msg" role="alert">{{msg}}</p>
<div class="row"><button type="button" @click="expenseOpen=false" :disabled="busy">Batal</button><button class="primary" :disabled="busy">Simpan pengeluaran</button></div>
</form></Modal>
<div v-if="view==='Laporan'" class="scroll daily"><h3>Rekap harian · WIB</h3>
<table><thead><tr><th>Tanggal</th><th>Jatuh tempo</th><th>Masuk</th><th>Keluar</th><th>Arus kas</th></tr></thead>
<tbody><tr v-for="d in daily" :key="d.day"><td>{{d.day}}</td><td>{{money.format(d.billed)}}</td><td>{{money.format(d.paid)}}</td><td>{{money.format(d.spent)}}</td><td>{{money.format(d.paid-d.spent)}}</td></tr></tbody></table>
<p v-if="!daily.length">Belum ada transaksi atau tagihan jatuh tempo.</p></div>
<div class="scroll" v-if="view!=='Add-on'"><h3>Pengeluaran terbaru · maksimal 50</h3>
<table><thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Nominal</th></tr></thead><tbody><tr v-for="c in costs" :key="c.id"><td>{{c.spent_on}}</td><td>{{c.category}}</td><td>{{c.description}}</td><td>{{money.format(c.amount)}}</td></tr></tbody></table>
<p v-if="!costs.length">Belum ada pengeluaran bulan ini.</p></div>
<div v-if="view==='Add-on'" class="extras">
<form @submit.prevent="apply"><select required v-model="sid" @change="selectService"><option disabled :value="undefined">Pilih langganan</option><option v-for="s in services" :key="s.id" :value="s.id">{{s.name}} · {{s.location}}</option></select>
<div class="row" v-for="(item,i) in items" :key="i"><input placeholder="Nama add-on" v-model.trim="item.name" required maxlength="80"><input type="number" min="1" required placeholder="Harga (Rp)" v-model.number="item.amount"><button type="button" @click="removeExtra(i)">Hapus</button></div>
<div class="row" v-if="sid"><button type="button" @click="items.push({name:'',amount:null})">Tambah add-on</button><button>Simpan untuk tagihan baru</button></div></form></div></template>
<p role="status">{{msg}}</p>
<template v-if="view==='Tagihan'"><form class="row filters" @submit.prevent="load(1)">
<input type="search" aria-label="Cari tagihan" placeholder="Nomor, pelanggan, paket…" maxlength="100" v-model.trim="query">
<select v-model="filter" aria-label="Status tagihan" @change="load(1)"><option value="">Semua status</option><option value="open">Belum lunas</option><option value="late">Lewat jatuh tempo</option><option value="paid">Lunas</option></select>
<button :disabled="busy">Cari</button></form>
<Modal v-if="upload" title="Unggah bukti transfer" :busy="busy" @close="upload=null"><form @submit.prevent="submitProof">
<b>#{{upload.id}} · {{upload.location}} · {{money.format(upload.amount)}}</b>
<label>JPG atau PNG · Maks. 1,5 MB<input type="file" required accept="image/png,image/jpeg" @change="file=($event.target as HTMLInputElement).files?.[0]"></label>
<p v-if="msg" role="alert">{{msg}}</p><button class="primary" :disabled="busy">Kirim untuk diperiksa</button></form></Modal>
<Modal v-if="admin&&selected" title="Catat pembayaran" :busy="busy" @close="selected=null"><form class="entry" @submit.prevent="load(page,'pay')">
<strong>{{selected.name}} · Deposit {{money.format(selected.balance)}}</strong>
<div class="choices"><label v-for="i in candidates" :key="i.id"><input type="checkbox" v-model="ids" :value="i.id" @change="amount=sum;method='transfer'"> #{{i.id}} · {{i.location}} · {{i.due_date}}<b>{{money.format(i.amount)}}</b></label></div>
<b>{{ids.length}} tagihan · {{money.format(sum)}}</b>
<div v-for="i in proofs" :key="i.id"><a :href="'/billing/proof/'+i.proof" target="_blank" rel="noopener">Buka bukti #{{i.id}}</a>
<button v-if="proofs.length===1" type="button" @click="reject">Tolak bukti</button></div>
<small v-if="proofs.length>1">Pilih satu bukti per transaksi.</small>
<label>Metode<select v-model="method" :disabled="!!proofs.length"><option value="transfer">Transfer</option><option value="cash">Tunai</option></select></label>
<label>{{method==='cash'?'Nomor kuitansi':'Referensi transfer'}}<input required maxlength="100" v-model.trim="reference"></label>
<label>Nominal masuk (Rp)<input required type="number" min="0" v-model.number="amount"></label>
<button v-if="Number(selected.balance)>0&&!proofs.length" type="button" @click="amount=Math.max(0,sum-Number(selected.balance))">Gunakan deposit</button>
<div class="row between"><b>{{delta<0?'Deposit terpakai':'Tambahan deposit'}}</b>{{money.format(Math.abs(delta))}}</div>
<small>Saldo akhir {{money.format(Number(selected.balance)+delta)}}</small>
<p v-if="msg" role="alert">{{msg}}</p><button class="primary" :disabled="busy||!ids.length||delta < -Number(selected.balance)||proofs.length>1||!reference||!!proofs.length&&(!amount||method!=='transfer')">Konfirmasi lunas</button>
<button type="button" :disabled="busy" @click="selected=null">Batal</button>
</form></Modal>
<div style="overflow:auto"><table><thead><tr><th>Nomor</th><th>Langganan</th><th>Jatuh tempo</th><th>Jumlah</th><th>Status</th></tr></thead>
<tbody><tr v-for="r in rows" :key="r.id"><td>#{{r.id}}</td><td>{{r.name}} · {{r.location}}<small>{{r.plan}}</small><small v-if="r.billing_mode==='postpaid'">Pascabayar · {{r.period_start}} hingga sebelum {{r.period_end}}</small><small v-for="x in extras(r.extras)" :key="x.name">{{x.name}} · {{money.format(x.amount)}}</small></td><td>{{r.due_date}}</td><td>{{money.format(r.amount)}}</td>
<td><span v-if="r.paid_at" class="pill">Lunas</span><small v-if="r.paid_at">{{r.receipt&&Number(r.incoming)===0?'Deposit':r.method==='cash'?'Tunai':r.method==='transfer'?'Transfer':''}}</small><small v-if="r.receipt">Transaksi #{{r.receipt}} · Masuk {{money.format(r.incoming)}}<br v-if="Number(r.delta)">{{Number(r.delta)?(r.delta>0?'Deposit +':'Deposit −')+money.format(Math.abs(r.delta)):''}}</small><button v-if="!r.paid_at&&admin" :disabled="busy" @click="openBill(r)">Catat pembayaran</button><button v-else-if="!r.paid_at&&!r.proof" @click="upload=r;file=undefined;msg=''">{{r.rejected?'Unggah ulang':'Unggah bukti'}}</button><small v-if="r.proof&&!r.paid_at">Menunggu verifikasi</small><small v-if="!r.paid_at&&Number(r.balance)">Deposit {{money.format(r.balance)}}</small></td></tr></tbody></table></div>
<p v-if="!busy&&!rows.length">Belum ada tagihan.</p>
<div v-if="last>1" class="row"><button :disabled="busy||page<=1" @click="load(page-1)">Sebelumnya</button>{{page}} / {{last}}<button :disabled="busy||page>=last" @click="load(page+1)">Berikutnya</button></div>
</template></section></template>
<style scoped>.choices{max-height:200px;overflow:auto}.choices label{display:flex;align-items:center;gap:8px;padding:9px 0;border-bottom:1px solid var(--l);flex-wrap:wrap}.choices label input{width:auto;margin:0}.choices b{margin-left:auto}.summary{flex-wrap:wrap;gap:16px;padding:12px 0}.summary b{display:block}details{padding:10px 0}summary{cursor:pointer}form{display:grid;gap:8px}select{max-width:100%}.entry{width:100%;gap:12px}.entry label,.entry .primary{margin:0}.entry input{margin-top:4px}.entry .row{justify-content:flex-end}.entry .row button{width:auto}.finance .filters{display:flex;width:auto;flex-wrap:wrap;margin:12px 0}.finance .filters input{width:min(280px,100%)}.finance .extras form{width:100%;margin-top:14px}.finance .extras input{width:auto}.finance .scroll{margin-top:18px}.finance h3{font-size:14px}.finance .summary{margin-bottom:12px;border-bottom:1px solid var(--l)}.finance p{margin:10px 0}.daily td,.daily th{white-space:nowrap;text-align:right}.daily td:first-child,.daily th:first-child{text-align:left}</style>
