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
function extras(x:any){return typeof x==='string'?JSON.parse(x)||[]:x||[]}
const addOnRows=computed(()=>services.value.map(s=>{
 const list=extras(s.extras)
 return {...s,list,subtotal:list.reduce((sum:number,item:any)=>sum+Number(item.amount),0)}
}).filter(s=>[s.name,s.location,...s.list.map((a:any)=>a.name)].join(' ').toLowerCase().includes(query.value.trim().toLowerCase())))
const addOnTitle=ref('')
const extraTotal=computed(()=>items.value.reduce((sum,a)=>sum+Number(a.amount||0),0))
function editExtras(service:any){
 addOnTitle.value=service.name+' · '+service.location
 items.value=service.list.map((x:any)=>({...x}))
 msg.value='';sid.value=service.id
}
async function report(){
 if(!props.admin||!period.value)return
 try{const result=await request('report',{month:period.value});daily.value=result.daily||[];costs.value=result.expenses;summary.value=result.summary;services.value=result.services}
 catch(e){msg.value=(e as Error).message}
}
async function removeExtra(i:number){
 if(await confirmAction('Hapus add-on?',(items.value[i].name||'Add-on ini')+' akan dihapus dari daftar. Simpan untuk menerapkan ke tagihan baru.','Hapus',true))items.value.splice(i,1)
}
async function apply(){
 if(busy.value||!sid.value)return
 busy.value=true;msg.value=''
 try{
   await request('extras',{id:sid.value,items:items.value})
   sid.value=undefined;msg.value='Add-on tersimpan untuk tagihan baru.'
   await report()
 }catch(e){msg.value=(e as Error).message}
 finally{busy.value=false}
}
onMounted(()=>{if(props.view!=='Tagihan')report()})
</script>
<template><section class="wide finance">
<div class="row between"><h2>{{view}}{{view==='Tagihan'?' · '+total:''}}</h2><div class="row report-controls" v-if="admin&&['Laporan','Pengeluaran'].includes(view)">
<input type="month" aria-label="Bulan laporan" v-model="period" @change="report">
<button :disabled="!summary" @click="request('export',{month:period}).catch(e=>msg=e.message)">Ekspor CSV</button>
<button v-if="view==='Pengeluaran'" class="primary" @click="msg='';expenseOpen=true" :disabled="busy">+ Pengeluaran</button></div>
<input v-if="admin&&view==='Add-on'" type="search" v-model="query" aria-label="Cari langganan atau add-on" placeholder="Nama, lokasi, add-on…" class="extra-search">
<button class="primary" v-if="admin&&view==='Tagihan'" :disabled="busy" @click="load(1,'issue')">Terbitkan sampai H−7</button></div>
<p v-if="msg&&!selected&&!expenseOpen&&!sid&&!upload" role="status">{{msg}}</p>
<template v-if="admin&&view!=='Tagihan'">
<div v-if="view!=='Add-on'&&summary" class="summary">
<span>{{summary.total}} tagihan jatuh tempo <b>{{money.format(summary.issued)}}</b></span>
<span>Belum lunas <b>{{money.format(summary.outstanding)}}</b></span>
<span>Penerimaan <b>{{money.format(summary.received)}}</b></span>
<span>Pengeluaran <b>{{money.format(summary.spent)}}</b></span><span>Arus kas bersih <b>{{money.format(summary.net)}}</b></span>
</div>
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
<div class="scroll" v-if="view!=='Add-on'"><h3>Pengeluaran terbaru</h3>
<table><thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Nominal</th></tr></thead><tbody><tr v-for="c in costs" :key="c.id"><td>{{c.spent_on}}</td><td>{{c.category}}</td><td>{{c.description}}</td><td>{{money.format(c.amount)}}</td></tr></tbody></table>
<p v-if="!costs.length">Belum ada pengeluaran bulan ini.</p></div>
<div v-if="view==='Add-on'" class="add-ons">
<div class="service-line key"><span>Langganan</span><span>Add-on</span><span>Biaya tambahan</span><span></span></div>
<div class="service-line" v-for="s in addOnRows" :key="s.id">
 <div><b>{{s.name}}</b><small>{{s.location}}</small></div>
 <div>{{s.list.map((a:any)=>a.name).join(', ')||'Belum ada add-on'}}</div>
 <b>{{money.format(s.subtotal)}}</b>
 <button :aria-label="'Kelola add-on '+s.name+' '+s.location" @click="editExtras(s)" :disabled="busy">{{s.list.length?'Kelola':'+ Add-on'}}</button>
</div>
<p class="muted" v-if="summary&&!addOnRows.length">{{services.length?'Tidak ada hasil yang cocok.':'Belum ada langganan.'}}</p>
<Modal v-if="sid" title="Kelola add-on" :busy="busy" @close="sid=undefined;msg=''">
<form class="extras" @submit.prevent="apply">
<b>{{addOnTitle}}</b>
<p v-if="!items.length" class="muted">Belum ada add-on untuk langganan ini.</p>
<div class="row extra-line" v-for="(item,i) in items" :key="i">
 <label>Nama add-on<input v-model.trim="item.name" required maxlength="80" :disabled="busy"></label>
 <label>Harga (Rp)<input type="number" min="1" required v-model.number="item.amount" :disabled="busy"></label>
 <button type="button" :disabled="busy" @click="removeExtra(i)">Hapus</button>
</div>
<div class="row between"><button type="button" :disabled="busy" @click="items.push({name:'',amount:null})">+ Tambah baris</button><b>{{money.format(extraTotal)}}</b></div>
<p v-if="msg" role="alert">{{msg}}</p>
<div class="row save-extra"><button type="button" @click="sid=undefined;msg=''" :disabled="busy">Batal</button><button class="primary" :disabled="busy">Simpan untuk tagihan baru</button></div>
</form></Modal></div></template>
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
<p v-if="msg" role="alert">{{msg}}</p><div class="row actions"><button type="button" :disabled="busy" @click="selected=null">Batal</button>
<button class="primary" :disabled="busy||!ids.length||delta < -Number(selected.balance)||proofs.length>1||!reference||!!proofs.length&&(!amount||method!=='transfer')">Konfirmasi lunas</button></div>
</form></Modal>
<div class="stacked"><div class="scroll"><table><thead><tr><th>Nomor</th><th>Langganan</th><th>Jatuh tempo</th><th>Jumlah</th><th>Status</th></tr></thead>
<tbody><tr v-for="r in rows" :key="r.id"><td class="bill-id">#{{r.id}}</td><td><b>{{r.name}}</b> · {{r.location}}<small>{{r.plan}}</small><small v-if="r.billing_mode==='postpaid'">Pascabayar · {{r.period_start}} hingga sebelum {{r.period_end}}</small><small v-for="x in extras(r.extras)" :key="x.name">{{x.name}} · {{money.format(x.amount)}}</small></td><td data-label="Jatuh tempo">{{r.due_date}}</td><td data-label="Jumlah"><b>{{money.format(r.amount)}}</b></td>
<td class="actions"><span v-if="r.paid_at" class="pill">Lunas</span><small v-if="r.paid_at">{{r.receipt&&Number(r.incoming)===0?'Deposit':r.method==='cash'?'Tunai':r.method==='transfer'?'Transfer':''}}</small><small v-if="r.receipt">Transaksi #{{r.receipt}} · Masuk {{money.format(r.incoming)}}<br v-if="Number(r.delta)">{{Number(r.delta)?(r.delta>0?'Deposit +':'Deposit −')+money.format(Math.abs(r.delta)):''}}</small><span v-if="!r.paid_at" class="pill warn">{{r.proof?'Menunggu verifikasi':'Belum lunas'}}</span>
<button v-if="!r.paid_at&&admin" :disabled="busy" @click="openBill(r)">Catat pembayaran</button><button v-else-if="!r.paid_at&&!r.proof" @click="upload=r;file=undefined;msg=''">{{r.rejected?'Unggah ulang':'Unggah bukti'}}</button><small v-if="!r.paid_at&&Number(r.balance)">Deposit {{money.format(r.balance)}}</small></td></tr></tbody></table></div></div>
<p v-if="!busy&&!rows.length">Belum ada tagihan.</p>
<div v-if="last>1" class="row"><button :disabled="busy||page<=1" @click="load(page-1)">Sebelumnya</button>{{page}} / {{last}}<button :disabled="busy||page>=last" @click="load(page+1)">Berikutnya</button></div>
</template></section></template>
<style scoped>.choices{max-height:200px;overflow:auto}.choices label{display:flex;align-items:center;gap:8px;padding:9px 0;border-bottom:1px solid var(--l);flex-wrap:wrap}.choices label input{width:auto;margin:0}.choices b{margin-left:auto}.summary{flex-wrap:wrap;gap:16px;padding:12px 0}.summary b{display:block}details{padding:10px 0}summary{cursor:pointer}form{display:grid;gap:8px}select{max-width:100%}.entry{width:100%;gap:12px}.entry label,.entry .primary{margin:0}.entry input{margin-top:4px}.entry .row{justify-content:flex-end}.entry .row button{width:auto}.finance .filters{display:flex;width:auto;flex-wrap:wrap;margin:12px 0}.finance .filters input{width:min(280px,100%)}.finance .scroll{margin-top:18px}.finance h3{font-size:14px}.finance .summary{margin-bottom:12px;border-bottom:1px solid var(--l)}.finance p{margin:10px 0}.daily td,.daily th{white-space:nowrap;text-align:right}.daily td:first-child,.daily th:first-child{text-align:left}
.finance .summary{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));margin:15px 0;gap:0;border-block:1px solid var(--l)}
.finance .summary span{font-size:12px;color:var(--muted);padding:0 12px;border-left:1px solid var(--l);overflow-wrap:anywhere}
.finance .summary span:first-child{border:0;padding-left:0}
.finance .summary b{font-size:17px;color:var(--ink);margin-top:4px}.finance .summary span:nth-child(3) b{color:#087451}.finance .summary span:nth-child(4) b{color:#a34d13}
.finance h3{margin-bottom:10px}.finance .scroll>p{font-size:13px;text-align:center;color:var(--muted);padding:16px}
.finance .extras{max-width:710px}.finance .extras{gap:14px}
.add-ons{margin-top:14px}.extra-search{width:min(280px,100%)}
.service-line{display:grid;grid-template-columns:1fr 1fr minmax(120px,.6fr) 92px;align-items:center;gap:12px;padding:12px;border-bottom:1px solid var(--l);overflow-wrap:anywhere}
.service-line.key{background:#f2f6f8;color:#4a6373;font-size:12px;padding-block:8px}
.service-line small{display:block}.service-line>:nth-child(3){text-align:right}.service-line button{justify-self:end}
.finance .extras .extra-line{align-items:end}.extra-line label{min-width:0}.extra-line button{height:38px}
.save-extra{border-top:1px solid var(--l);padding-top:12px;justify-content:flex-end}
@media(max-width:700px){
 .service-line{grid-template-columns:minmax(0,1fr) auto;padding-inline:3px;gap:6px}
 .service-line.key{display:none}.service-line>:nth-child(3){grid-column:2;grid-row:1}.service-line>:nth-child(2){color:var(--muted);font-size:12px}
}.extras label{margin:0}
.finance .extras .extra-line{display:grid;grid-template-columns:1.6fr 1fr auto}
.finance .extras .extra-line button{color:#a32b3e}
.finance .choices{border:1px solid var(--l);padding:0 12px;border-radius:8px}
.finance .choices label:last-child{border-bottom:0}
.finance .choices input{width:16px;height:16px}.finance .entry .actions{padding-top:12px;border-top:1px solid var(--l)}
.finance td.actions button{margin-left:10px}.finance .bill-id{color:var(--t);font-weight:650}
.finance form.filters{gap:8px}.finance .filters input{width:285px}
@media(max-width:920px){.finance .summary{grid-template-columns:1fr 1fr;gap:12px}.finance .summary span{border:0;padding:0}.finance .summary b{font-size:15px}.finance .summary span:last-child{grid-column:1/-1}}
@media(max-width:640px){.finance form.filters input{width:100%;flex:none}.finance .filters select{flex:1}.finance .extras .extra-line{grid-template-columns:1fr auto}.finance .extras .extra-line label:first-child{grid-column:1/-1}.finance td.actions button{margin:4px}.finance .report-controls{gap:6px}}
</style>
