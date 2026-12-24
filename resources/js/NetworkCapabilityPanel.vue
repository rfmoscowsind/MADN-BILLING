<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { request } from './api';
type Intent = { id:string; nas_id?:string; version?:number; access_mode?:string; auth_authority?:string; ipv6_pd_prefix?:string|null; ipv6_observed_at?:string|null; released_at?:string|null };
type Capabilities = {execution_enabled:boolean; managed_profiles_configured:boolean; radius_authority_configured:boolean; circuit_access_configured:boolean; ipv6_pd_configured:boolean; live_state_verified:boolean};
const props=defineProps<{organization:{id:number;permissions:string[]};intent:Intent;disabled:boolean}>();
const emit=defineEmits<{changed:[]}>();
const capabilities=ref<Capabilities|null>(null);const loading=ref(false);const error=ref('');const reason=ref('');
const isPpp=computed(()=>['pppoe_fixed','pppoe_dynamic'].includes(props.intent.access_mode??''));
async function load(){
    capabilities.value=null;error.value='';reason.value='';
    if(!props.intent.nas_id)return;
    loading.value=true;
    try{capabilities.value=await request('/organizations/'+props.organization.id+'/network/nas/'+props.intent.nas_id+'/capabilities');}
    catch(e){error.value=e instanceof Error?e.message:'Kemampuan NAS belum dapat dimuat.';}
    finally{loading.value=false;}
}
async function enableIpv6(){
    if(props.disabled||loading.value||!capabilities.value?.ipv6_pd_configured||!props.intent.version)return;
    if(!window.confirm('Terapkan prefix IPv6 yang telah direservasi? Layanan aktif akan memerlukan koneksi PPP baru untuk verifikasi prefix.'))return;
    loading.value=true;error.value='';
    try{await request('/organizations/'+props.organization.id+'/network/intents/'+props.intent.id+'/ipv6','POST',{expected_version:props.intent.version,reason:reason.value.trim()});emit('changed');}
    catch(e){error.value=e instanceof Error?e.message:'Permintaan IPv6 belum dapat diproses.';}
    finally{loading.value=false;}
}
watch(()=>props.intent.id,()=>void load(),{immediate:true});
</script>
<template>
    <section class="admin-section">
        <h4>Kemampuan NAS</h4>
        <p v-if="loading" role="status">Memeriksa konfigurasi kemampuan…</p><p v-if="error" role="alert" class="form-error">{{error}}</p>
        <template v-if="capabilities">
            <p>Eksekusi worker: {{capabilities.execution_enabled?'diaktifkan':'belum diaktifkan'}} · Profil terkelola: {{capabilities.managed_profiles_configured?'tersedia':'memerlukan verifikasi lab'}}</p>
            <p v-if="!isPpp">Circuit VLAN khusus: {{capabilities.circuit_access_configured?'dikonfigurasi':'memerlukan verifikasi lab'}}. Worker memeriksa ulang VLAN, kebijakan akses, queue, serta DHCP atau ARP sebelum menerima hasil penerapan.</p>
            <p v-if="isPpp">IPv6-PD melalui RADIUS: {{capabilities.ipv6_pd_configured?'dikonfigurasi':'memerlukan verifikasi lab'}}.</p>
            <p>Konfigurasi kemampuan tidak menyatakan kondisi perangkat sedang terverifikasi. Hasil aktual ditampilkan pada versi penerapan dan waktu verifikasi layanan.</p>
        </template>
        <p v-if="intent.ipv6_pd_prefix">Prefix layanan: {{intent.ipv6_pd_prefix}} · {{intent.ipv6_observed_at?'Teramati '+intent.ipv6_observed_at:'Menunggu binding DHCPv6-PD aktual'}}</p>
        <form v-if="isPpp&&intent.auth_authority==='radius'&&!intent.ipv6_pd_prefix&&!intent.released_at&&organization.permissions.includes('network.provision')" class="identity-form admin-editor" @submit.prevent="enableIpv6">
            <p>Reservasikan prefix pada menu Reservasi IPv6 terlebih dahulu.</p>
            <label>Alasan penerapan IPv6<textarea v-model="reason" required maxlength="500" :disabled="disabled||loading"></textarea></label>
            <button type="submit" :disabled="disabled||loading||!capabilities?.ipv6_pd_configured">Terapkan reservasi IPv6</button>
        </form>
    </section>
</template>
