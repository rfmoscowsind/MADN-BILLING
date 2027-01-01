<script setup lang="ts">
import {confirmAction} from "./confirm"
import {computed,ref,onMounted,onUnmounted,defineAsyncComponent} from 'vue'
const MapEditor=defineAsyncComponent(()=>import('./MapEditor.vue'))
const {page,admin,csrf}=defineProps<{page:string,admin:boolean,csrf:string}>()
const query=ref(''),status=ref('')
const filtered=computed(()=>rows.value.filter(r=>(!status.value||r.status===status.value||r.channel===status.value)&&[r.subject,r.body,r.channel,r.id].join(' ').toLowerCase().includes(query.value.trim().toLowerCase())))
const staff=ref<any[]>([]),upload=ref<HTMLInputElement>()
const rows=ref<any[]>([]),posts=ref<any[]>([]),ticket=ref<any>(),subject=ref(''),body=ref(''),error=ref(''),busy=ref(false),note=ref('')
const date=(s:string)=>new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})
async function call(action:string,data:any={}){
 if(!admin&&page==='Simulasi')action='my-'+action
 const file=['new','reply'].includes(action)?upload.value?.files?.[0]:null
 const headers:Record<string,string>={Accept:'application/json','X-CSRF-TOKEN':csrf}
 let payload:FormData|string
 if(file){
   const form=new FormData()
   for(const k of Object.keys(data))if(data[k]!=null)form.set(k,String(data[k]))
   form.set('attachment',file);payload=form
 }else{headers['Content-Type']='application/json';payload=JSON.stringify(data)}
 const res=await fetch('/workspace/'+action,{method:'POST',headers,body:payload})
 if(action==='attachment'&&res.ok){
  const link=document.createElement('a');link.href=URL.createObjectURL(await res.blob());link.download='tiket-'+data.post+(res.headers.get('content-type')?.includes('png')?'.png':'.jpg');link.click();setTimeout(()=>URL.revokeObjectURL(link.href),1000);return
 }
 const json=await res.json()
 if(!res.ok)throw Error(res.status>=500?'Layanan belum tersedia.':json.message||'Periksa data.')
 return json
}
async function run(action='',data:any={}){
 if(busy.value)return
 busy.value=true;error.value='';note.value=''
 try{
 let id=ticket.value?.id
 if(action==='thread')id=data.id
 else if(action){
 const result=await call(action,data)
 if(action==='new'){id=result.id;subject.value=''}
 if(action==='remind')note.value=result.count+' pengingat baru'
 }
 if(page==='Tiket'){
 const dataList=await call('tickets');rows.value=dataList.rows;staff.value=dataList.staff
 if(upload.value)upload.value.value=''
 ticket.value=rows.value.find(t=>t.id===id)
 posts.value=id?(await call('thread',{id})).rows:[]
 body.value=''
 }else rows.value=(await call(page==='Simulasi'?'lab':'notices')).rows
 }catch(e){error.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
let timer:ReturnType<typeof setInterval>
onMounted(()=>{
 if(page==='Simulasi')timer=setInterval(()=>{
   if(!busy.value&&rows.value.some(r=>r.payment==='PENDING'||(r.dns&&((!r.down21&&r.dns21!==r.dns)||(!r.down23&&r.dns23!==r.dns)))))run()
 },3000)
})
onUnmounted(()=>clearInterval(timer))
async function simulate(r:any,op:string,dns?:string){
 if(op==='reset'&&!await confirmAction('Reset pengujian?',r.location+' · '+r.plan+' akan kembali ke kondisi awal uji lokal.','Reset',true))return
 run('simulate',{id:r.id,op,dns,reference:r.reference,amount:r.amount,test_amount:r.test_amount})}
onMounted(()=>{if(page!=='GIS')run()})
</script>
<template>
<MapEditor v-if="page==='GIS'" :call="call"/>
<div v-else class="workspace">
<p v-if="error" role="alert" class="red">{{error}}</p>
<div v-if="page==='Tiket'" class="split">
<section><div class="row between"><h2>Tiket · {{rows.length}}</h2><button class="primary" @click="ticket=null;body='';subject=''">+ Tiket</button></div>
<div class="row searchbox"><input type="search" placeholder="Cari tiket…" v-model="query"><select aria-label="Filter tiket" v-model="status"><option value="">Semua</option><option>Baru</option><option>Diproses</option><option>Selesai</option></select></div>
<small v-if="rows.length&&!filtered.length">Tidak ada hasil.</small>
<button class="item" v-for="t in filtered" :key="t.id" :aria-pressed="ticket?.id===t.id" @click="run('thread',t)"><b>#{{t.id}} · {{t.subject}}</b><small>{{t.status}} · {{date(t.updated_at)}}</small></button>
<p v-if="!rows.length&&!busy">Belum ada tiket.</p></section>
<section><div class="row between"><h2>{{ticket?ticket.subject:'Tiket baru'}}</h2>
<select v-if="admin&&ticket" aria-label="Status tiket" :value="ticket.status" :disabled="busy" @change="run('status',{id:ticket.id,status:($event.target as HTMLSelectElement).value})"><option>Baru</option><option>Diproses</option><option>Selesai</option></select></div>
<label v-if="admin&&ticket">Petugas<select :value="ticket.assignee_id??''" :disabled="busy" @change="run('assign',{id:ticket.id,assignee_id:Number(($event.target as HTMLSelectElement).value)||null})"><option value="">Belum ditugaskan</option><option v-for="u in staff" :key="u.id" :value="u.id">{{u.name}}</option></select></label>
<div v-for="post in posts" v-if="ticket" class="post"><small>{{post.name}} · {{date(post.created_at)}}</small>{{post.body}} <button v-if="post.image_type" @click="call('attachment',{id:ticket.id,post:post.id}).catch(e=>error=e.message)">Unduh gambar</button></div>
<form :key="ticket?.id??0" v-if="ticket?.status!=='Selesai'" @submit.prevent="run(ticket?'reply':'new',{id:ticket?.id,subject,body})">
<label v-if="!ticket">Judul<input v-model.trim="subject" required maxlength="120"></label>
<label>Pesan<textarea v-model.trim="body" required maxlength="3000" rows="4"></textarea></label><label>Gambar opsional · JPG/PNG, maks. 1 MB<input type="file" accept="image/png,image/jpeg" ref="upload"></label>
<button class="primary" :disabled="busy">{{ticket?'Balas':'Buat tiket'}}</button></form></section>
</div>
<section v-else-if="page==='Notifikasi'"><div class="row between"><h2>{{admin?'Riwayat notifikasi':'Notifikasi'}} · {{filtered.length}}</h2><button v-if="admin" :disabled="busy" @click="run('remind')">Cek pengingat</button></div>
<div class="row searchbox"><input type="search" placeholder="Cari notifikasi…" v-model="query"><select aria-label="Kanal" v-model="status"><option value="">Semua kanal</option><option v-for="ch in [...new Set(rows.map(r=>r.channel))]" :key="ch">{{ch}}</option></select></div>
<small v-if="admin">QA · Pengiriman eksternal nonaktif. {{note}}</small>
<p v-if="!rows.length&&!busy">Belum ada notifikasi.</p>
<div class="line row between" v-for="r in filtered" :key="r.id"><div><small>{{r.channel}} · {{date(r.created_at)}}</small>{{r.body}}</div>
<button v-if="!admin&&!r.read_at" @click="run('read',r)">Tandai dibaca</button><small v-if="r.read_at">Dibaca</small></div></section>
<section v-else><h2>{{admin?'Alat uji lokal':'Layanan saya'}}</h2><button :disabled="busy" @click="run()">Segarkan</button> <small>TriPay, isolir, dan Smart DNS hanya berlaku di ruang uji ini.</small>
<p v-if="!rows.length&&!busy">{{admin?'Tambahkan langganan dari menu Pelanggan.':'Belum ada langganan.'}}</p>
<div v-for="r in rows" :key="r.id" class="lab">
<div><b>#{{r.id}} · {{r.location}} · {{r.plan}}</b><small>{{(r.amount||r.price)?'Rp'+Number(r.amount||r.price).toLocaleString('id-ID'):'Harga belum diatur'}} · {{r.payment||'Belum dibuat'}}</small></div>
<small>Jatuh tempo {{r.due_date}} · {{r.blocked?'Terisolir':'Akses aktif'}}</small>
<div class="row"><template v-if="admin"><button :disabled="busy" @click="simulate(r,'liveclock')">Ikuti kalender WIB</button><button :disabled="busy" @click="simulate(r,'day1')">H+1</button><button :disabled="busy" @click="simulate(r,'day2')">H+2</button></template>
<button v-if="admin" :disabled="busy" @click="simulate(r,r.blocked?'restore':'block')">{{r.blocked?'Buka isolir':'Isolir'}}</button>
<label>Profil DNS <select :disabled="busy" :value="r.dns||'Resolve only'" @change="simulate(r,'dns',($event.target as HTMLSelectElement).value)"><option>Resolve only</option><option>Adblock</option><option>Family</option></select></label>
<label v-if="admin&&!r.price&&r.payment!=='PENDING'">Nominal uji (Rp)<input v-model.number="r.test_amount" type="number" min="1" placeholder="Masukkan nominal"></label>
<button v-if="!['PENDING','PAID'].includes(r.payment)" class="primary" :disabled="busy||(!r.price&&!(r.test_amount>0))" @click="simulate(r,'checkout')">Uji pembayaran TriPay</button>
<template v-else-if="admin && r.payment==='PENDING'"><button v-for="op in ['FAILED','EXPIRED']" :disabled="busy" @click="simulate(r,op)">{{op}}</button></template>
<button v-if="admin" :disabled="busy" @click="simulate(r,'reset')">Reset</button></div>
<small v-if="admin">DNS 21 · {{r.dns21||'Resolve only'}} {{r.down21?'(offline)':''}}　DNS 23 · {{r.dns23||'Resolve only'}} {{r.down23?'(offline)':''}}</small>
<div v-if="admin" class="row"><button v-for="node in [21,23]" :key="node" :disabled="busy" @click="simulate(r,'toggle'+node)">{{r['down'+node]?'Pulihkan':'Matikan'}} DNS {{node}}</button></div>
<small v-if="r.scheduled">Waktu simulasi · {{r.clock_date||'Kalender WIB'}}</small><small v-if="r.next_due">Jatuh tempo berikutnya {{r.next_due}}</small>
<small v-if="r.payment==='PENDING'">Menunggu konfirmasi otomatis TriPay lokal</small>
<p v-if="r.blocked" class="red">Pratinjau portal isolir · Akses dibatasi. Silakan lunasi tagihan.</p>
<small v-if="r.reference">{{r.reference}}</small>
</div></section>
<p v-if="busy" role="status">Memuat…</p></div>
</template>
<style scoped>
.split{display:grid;grid-template-columns:minmax(230px,32%) 1fr;gap:16px;align-items:start}.workspace form,.item{width:100%}.item{text-align:left;margin-top:10px}.item[aria-pressed=true]{background:#ecf9f6;border-color:var(--t)}.post,.lab{padding:15px 0;border-bottom:1px solid var(--l);overflow-wrap:anywhere;white-space:pre-wrap}.lab .row{flex-wrap:wrap;margin:10px 0}.lab label{margin:0}.workspace p{margin:12px 0}.workspace button{margin-top:0}.workspace .item{margin-top:10px}.workspace small{overflow-wrap:anywhere}@media(max-width:850px){.split{grid-template-columns:1fr}}
.workspace .searchbox{margin:12px 0;gap:6px}.workspace .searchbox input{flex:1;min-width:90px}.workspace .post{padding:12px;background:#f5f8fa;border-radius:7px;margin:8px 0}.workspace .lab{display:grid;gap:6px}.workspace .lab .row{gap:8px}.workspace .lab label{display:flex;align-items:center;gap:8px}.workspace .item{border:0;border-bottom:1px solid #e3ebee}.workspace form label{margin-top:10px}</style>