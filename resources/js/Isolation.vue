<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'

const props=defineProps<{csrf:string}>()
type Row={
 id:number,name:string,location:string,billing_mode:string,scheduled:string,due:string|null,
 bills:number,amount:number,action:string,hold:string[],cutoff:string|null,target:string,profile:string,
 isolation_state:string,simulation_payment:string|null,test_account:boolean,can_isolate:boolean,can_pay:boolean,can_reset:boolean
}
type Event={event:string,due_date:string|null,occurred_at:string,actor:string|null}
const rows=ref<Row[]>([]),events=ref<Event[]>([]),testId=ref(0),busy=ref(0),error=ref(''),notice=ref('')
const money=new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:0})
const isolated=computed(()=>rows.value.filter(r=>r.isolation_state==='Isolir simulasi').length)
const holds=computed(()=>rows.value.filter(r=>r.hold.length).length)
const eligible=computed(()=>rows.value.filter(r=>r.action==='Isolir'&&!r.hold.length).length)
function label(e:string){
 return ({simulated_isolation:'Isolir simulasi',payment_queued:'Pembayaran simulasi dimulai',simulated_restore:'Akses simulasi dibuka',simulation_reset:'Skenario direset'} as Record<string,string>)[e]||e
}
async function refresh(){
 error.value=''
 try{
  const response=await fetch('/admin/isolation',{headers:{Accept:'application/json'}})
  if(!response.ok)throw Error('Gagal memuat daftar isolir.')
  const data=await response.json()
  rows.value=data.rows;events.value=data.events;testId.value=data.test_subscription_id
 }catch(e){error.value=e instanceof Error?e.message:'Gagal memuat.'}
}
const wait=(ms:number)=>new Promise(resolve=>setTimeout(resolve,ms))
async function run(row:Row,action:'simulate_h2'|'simulate_payment'|'reset'){
 if(action==='reset'&&!window.confirm('Reset seluruh status uji isolir untuk langganan ini? Riwayat tetap disimpan.'))return
 busy.value=row.id;error.value='';notice.value=''
 try{
  const response=await fetch('/admin/isolation/'+row.id,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify({action})})
  const data=await response.json()
  if(!response.ok)throw Error(data.message||'Aksi gagal.')
  if(action==='simulate_h2')notice.value='Isolir H+2 disimulasikan untuk akun uji.'
  if(action==='simulate_payment'){
   notice.value='Pembayaran uji dikirim. Menunggu callback lokal.'
   for(let i=0;i<12;i++){
    await wait(1000);await refresh()
    const current=rows.value.find(r=>r.id===row.id)
    if(current?.simulation_payment==='PAID'&&!current.can_pay){notice.value='Callback uji diterima. Akses simulasi dibuka.';break}
   }
  }
  if(action==='reset')notice.value='Status uji dibersihkan. Riwayat tetap ada.'
  await refresh()
 }catch(e){error.value=e instanceof Error?e.message:'Aksi gagal.'}
 finally{busy.value=0}
}
function stamp(value:string){return new Date(value).toLocaleString('id-ID',{timeZone:'Asia/Jakarta'})+' WIB'}
onMounted(refresh)
</script>

<template>
<section class="wide isolation">
<header class="top"><div><h1>Isolir</h1><p>Kelola status jatuh tempo dan uji alur H+2.</p></div><div class="top-actions"><a class="preview" href="/mikrotik/isolation/login.html" target="_blank" rel="noopener">Preview halaman pelanggan</a><button :disabled="!!busy" @click="refresh">Segarkan</button></div></header>
<div class="banner"><b>QA · simulasi</b><span>Aksi di halaman ini hanya mengubah skenario QA. MikroTik dan akses pelanggan tidak disentuh.</span></div>
<p v-if="error" class="error" role="alert">{{error}}</p><p v-if="notice" class="notice" role="status">{{notice}}</p>
<div class="summary"><article><small>Calon isolir · H+2</small><b>{{eligible}}</b></article><article><small>Perlu diperiksa</small><b>{{holds}}</b></article><article><small>Isolir simulasi</small><b>{{isolated}}</b></article><article><small>Akun uji</small><b>#{{testId||'—'}}</b></article></div>
<div class="table-wrap"><table>
<thead><tr><th>Pelanggan / lokasi</th><th>Tagihan belum lunas</th><th>Jatuh tempo</th><th>Jadwal</th><th>Status akses</th><th>Pemeriksaan</th><th>Uji QA</th></tr></thead>
<tbody><tr v-for="r in rows" :key="r.id" :class="{test:r.test_account}">
<td><b>{{r.name}}</b><small>#{{r.id}} · {{r.location}}</small></td>
<td>{{money.format(r.amount)}}<small>{{r.bills}} tagihan</small></td>
<td>{{r.due||'—'}}<small>Isolir mulai {{r.cutoff||'—'}} 00.00 WIB</small></td>
<td>{{r.action}}</td>
<td><span class="state" :class="{blocked:r.isolation_state==='Isolir simulasi'}">{{r.isolation_state}}</span><small v-if="r.simulation_payment">{{r.simulation_payment}}</small></td>
<td><span v-if="r.hold.length" class="hold">{{r.hold.join(' · ')}}</span><span v-else>Siap</span></td>
<td class="actions">
<template v-if="r.test_account">
<button v-if="r.can_isolate" :disabled="!!busy" @click="run(r,'simulate_h2')">Uji H+2</button>
<button v-if="r.can_pay" class="primary" :disabled="!!busy" @click="run(r,'simulate_payment')">Uji bayar &amp; buka</button>
<button v-if="r.can_reset" :disabled="!!busy||r.simulation_payment==='PENDING'" @click="run(r,'reset')">Reset</button>
<span v-if="r.simulation_payment==='PENDING'">Menunggu callback</span>
<span v-if="!r.can_isolate&&!r.can_pay&&!r.can_reset">Periksa data</span>
</template><span v-else>Hanya akun uji QA</span>
</td>
</tr></tbody></table></div>
<p v-if="!rows.length" class="empty">Belum ada langganan.</p>
<section class="history"><div class="between"><h2>Riwayat akun uji</h2><small>20 aksi terakhir · WIB</small></div>
<p v-if="!events.length" class="empty">Belum ada aksi.</p>
<div v-for="(event,i) in events" :key="event.occurred_at+i" class="event"><b>{{label(event.event)}}</b><span>{{event.due_date?'Jatuh tempo '+event.due_date+' · ':''}}{{stamp(event.occurred_at)}} · {{event.actor||'Scheduler QA'}}</span></div></section>
</section>
</template>

<style scoped>
.isolation{min-width:0;padding:16px;background:#fff;border-radius:12px;color:#172d41}
.top,.between{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
h1{font-size:19px;margin:0}h2{font-size:15px;margin:0}p{margin:5px 0;color:#526678}.top-actions{display:flex;align-items:center;gap:8px}.preview{color:#087e72;text-decoration:none;font-size:12px;font-weight:650;border:1px solid #cbd8de;border-radius:7px;padding:7px 9px}
.banner{display:flex;gap:10px;align-items:center;background:#eef6f6;border:1px solid #d6e9e8;border-radius:8px;padding:10px 12px;margin:14px 0;font-size:13px}
.banner b{color:#075e59;white-space:nowrap}.summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:9px;margin:12px 0}
.summary article{border:1px solid #e1e9ed;border-radius:9px;padding:11px;display:flex;flex-direction:column;gap:5px}.summary small,td small,.history small{color:#617381;font-size:12px}
.summary b{font-size:19px}button{border:1px solid #cbd8de;background:#fff;color:#24485a;border-radius:7px;padding:7px 9px;cursor:pointer;font-size:12px}
button:disabled{opacity:.55;cursor:wait}.primary{background:#0c756d;color:#fff;border-color:#0c756d}
.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:960px}th,td{text-align:left;vertical-align:top;padding:10px 8px;border-bottom:1px solid #e5ecef;font-size:12px}
th{background:#f2f6f7;color:#405767;white-space:nowrap}td small{display:block;margin-top:4px}tr.test{background:#f3fbf9}.state{font-weight:600}.blocked,.hold,.error{color:#a13c28}.actions{display:flex;gap:5px;flex-wrap:wrap;min-width:155px}.actions>span{color:#617381}
.history{margin-top:18px}.event{display:flex;justify-content:space-between;gap:10px;border-bottom:1px solid #edf1f3;padding:8px 0;font-size:12px}.event span{color:#617381}.notice{color:#075e59}
@media(max-width:720px){.top-actions{width:100%}.summary{grid-template-columns:repeat(2,minmax(0,1fr))}.banner{align-items:flex-start;flex-direction:column}.event{flex-direction:column}}
</style>
