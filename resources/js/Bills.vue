<script setup lang="ts">
import {ref,onMounted} from 'vue'
const props=defineProps<{admin:boolean,csrf:string}>()
const rows=ref<any[]>([]),page=ref(1),last=ref(1),busy=ref(false),msg=ref(''),selected=ref<any>(),reference=ref(''),amount=ref<number>()
const money=new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:0})
async function request(action:string,body:object){
 const r=await fetch('/billing/'+action,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(body)})
 const data=await r.json()
 if(!r.ok)throw Error(data.message||'Gagal memuat tagihan')
 return data
}
async function load(n=1,action=''){
 if(busy.value)return
 busy.value=true;msg.value=''
 try{
  if(action==='issue')msg.value=(await request(action,{})).issued+' tagihan baru.'
  if(action==='pay'){
   await request(action,{id:selected.value.id,reference:reference.value,amount:amount.value})
   selected.value=null;msg.value='Pembayaran tercatat.'
  }
  const data=await request('list',{page:n})
  rows.value=data.data;page.value=n;last.value=data.last_page
 }catch(e){msg.value=e instanceof Error?e.message:'Koneksi gagal'}
 finally{busy.value=false}
}
onMounted(()=>load())
</script>
<template><section class="wide">
<div class="row between"><h2>Tagihan bulanan</h2><button v-if="admin" :disabled="busy" @click="load(1,'issue')">Terbitkan sampai H−7</button></div>
<p role="status">{{msg}}</p>
<form v-if="admin&&selected" @submit.prevent="load(page,'pay')">
<strong>#{{selected.id}} · {{selected.name}} · {{selected.location}} · {{money.format(selected.amount)}}</strong>
<label>Referensi transfer<input required maxlength="100" v-model.trim="reference"></label>
<label>Nominal masuk (Rp)<input required type="number" min="1" v-model.number="amount"></label>
<button :disabled="busy||amount!==Number(selected.amount)||!reference">Konfirmasi lunas</button>
<button type="button" :disabled="busy" @click="selected=null">Batal</button>
</form>
<div style="overflow:auto"><table><thead><tr><th>Nomor</th><th>Langganan</th><th>Jatuh tempo</th><th>Jumlah</th><th>Status</th></tr></thead>
<tbody><tr v-for="r in rows" :key="r.id"><td>#{{r.id}}</td><td>{{r.name}} · {{r.location}}<small>{{r.plan}}</small></td><td>{{r.due_date}}</td><td>{{money.format(r.amount)}}</td>
<td><span v-if="r.paid_at" class="pill">Lunas</span><button v-else-if="admin" :disabled="busy" @click="selected=r;reference='';amount=undefined">Verifikasi transfer</button><span v-else>Belum lunas</span></td></tr></tbody></table></div>
<p v-if="!busy&&!rows.length">Belum ada tagihan.</p>
<div v-if="last>1" class="row"><button :disabled="busy||page<=1" @click="load(page-1)">Sebelumnya</button>{{page}} / {{last}}<button :disabled="busy||page>=last" @click="load(page+1)">Berikutnya</button></div>
</section></template>