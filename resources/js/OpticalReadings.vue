<script setup lang="ts">
import {computed} from 'vue'
type Leaf={path:string,value:unknown,raw?:unknown,timestamp?:string}
const props=defineProps<{optical?:{native?:Leaf[],virtual?:Leaf[]},inform?:string}>()
const rows=computed(()=>[...(props.optical?.native??[]),...(props.optical?.virtual??[])])
const key=(r:Leaf)=>r.path.split('.').at(-1)!
const find=(...keys:string[])=>rows.value.find(r=>keys.includes(key(r)))
const old=(s?:string)=>!!s&&Date.now()-Date.parse(s)>900000
const stamp=(s?:string)=>s?new Date(s).toLocaleString('id-ID',{timeZone:'Asia/Jakarta',day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'})+' WIB':'Waktu tidak tersedia'
const fmt=(v:number,n=2)=>v.toLocaleString('id-ID',{minimumFractionDigits:n,maximumFractionDigits:n})
function display(r?:Leaf){
 if(!r)return '—'
 const k=key(r),v=Number(r.value)
 if(!Number.isFinite(v))return String(r.value)
 const approx=r.raw!=null?'≈ ':''
 if(/Power|Threshold/.test(k))return approx+fmt(v)+' dBm'
 if(k==='TransceiverTemperature')return approx+fmt(v)+' °C'
 const scaled=find('TransceiverTemperature')?.raw!=null
 if(k.startsWith('SupplyV')){
  const volts=scaled?v/10000:v>1000?v/1000:v
  if(volts>=2&&volts<=5)return '≈ '+fmt(volts,3)+' V'
 }
 if(k==='BiasCurrent'){
  const ma=scaled?v*.002:r.path.includes('X_ALU_')?v/1000:v
  if(ma>0&&ma<100)return '≈ '+fmt(ma)+' mA'
 }
 return String(r.value)
}
const cards=computed(()=>[['RX','RXPower'],['TX','TXPower'],['Suhu','TransceiverTemperature'],['Tegangan','SupplyVoltage','SupplyVottage'],['Bias laser','BiasCurrent'],['Status PON','Status']].map(([title,...keys])=>({title,row:find(...keys)})))
</script>
<template>
<div class="acs-reading">
 <div class="opt-head"><strong>Optik ACS</strong><span :class="{aged:old(inform)}">{{old(inform)?'Kontak lama · ':''}}{{stamp(inform)}}</span></div>
 <template v-if="rows.length">
 <div class="meter-grid">
  <div v-for="m in cards" :key="m.title" class="meter" :class="{aged:old(m.row?.timestamp)}">
   <span>{{m.title}}</span><strong>{{display(m.row)}}</strong>
   <small>{{m.row?(old(m.row.timestamp)?'Lama · ':'')+stamp(m.row.timestamp):'Belum terbaca'}}</small>
  </div>
 </div>
 <details><summary>Parameter ACS ({{rows.length}})</summary>
 <p>≈ Hasil konversi atau perkiraan satuan firmware. Nilai asli ada di bawah.</p>
 <div class="params" tabindex="0">
 <div class="param" v-for="r in rows" :key="r.path"><strong>{{display(r)}}</strong> · {{stamp(r.timestamp)}}<code>{{r.path}} · asli {{r.raw??r.value}}</code></div>
 </div></details>
 </template><small v-else>Belum ada sampel optik ACS.</small>
</div>
</template>
<style scoped>
.acs-reading{margin-top:12px;font-size:12px;min-width:0;font-variant-numeric:tabular-nums;line-height:1.4;text-align:left}
.opt-head{display:flex;align-items:center;justify-content:space-between;gap:5px;flex-wrap:wrap;margin-bottom:6px;color:#415766}
.meter-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px}
.meter{background:#f2f6f8;border-radius:7px;padding:7px 9px;color:#405566;overflow-wrap:anywhere}
.meter:nth-child(-n+2){background:#e5f5f3;color:#075d60}
.meter strong,.meter small,.param code{display:block}
.meter strong{font-size:14px;line-height:1.55}
.meter small{font-size:10.5px;color:inherit}
.aged,.meter.aged{color:#874709;background:#fff4dc;border-radius:5px}
summary{cursor:pointer;padding:9px 0 2px;color:#086478;font-weight:600}
.params{max-height:225px;overflow:auto}
.param{border-top:1px solid #dfe6ec;padding:6px 0}
.param code{font-size:11px;color:#526474;overflow-wrap:anywhere}
</style>
