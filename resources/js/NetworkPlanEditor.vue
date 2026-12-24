<script setup lang="ts">
import { computed, ref } from 'vue';
import { request } from './api';
type Resource = 'domains' | 'nas' | 'pools' | 'mappings' | 'intents' | 'ipv6-pools' | 'ipv6-reservations';
const props = defineProps<{organizationId:number;resource:Resource;disabled:boolean;domains:{id:string;name?:string}[]}>();
const emit=defineEmits<{changed:[]}>();
const name=ref('');const domain=ref('');const nas=ref('');const pool=ref('');const network=ref('');const externalPool=ref('');
const authority=ref<'local'|'radius'>('local');const allocation=ref<'fixed'|'dynamic_pppoe'>('fixed');
const product=ref('');const revision=ref(1);const localProfile=ref('');const radiusGroup=ref('');
const subscription=ref('');const mapping=ref('');const accessMode=ref<'pppoe_fixed'|'pppoe_dynamic'|'ipoe_fixed'|'static_fixed'>('pppoe_fixed');const address=ref('');const username=ref('');const mac=ref('');const circuit=ref('');
const delegationLength=ref(56);const reservationKind=ref<'delegated'|'excluded'>('delegated');const intentId=ref('');const reason=ref('');
const loading=ref(false);const error=ref('');
const busy=computed(()=>props.disabled||loading.value);
const manualDomain=ref(false);
async function save(){
    if(busy.value)return;
    const base='/organizations/'+props.organizationId;
    let path=base+'/network/'+props.resource;
    let body:Record<string,unknown>;
    switch(props.resource){
        case 'domains': body={name:name.value.trim()};break;
        case 'nas': body={name:name.value.trim(),domain_id:domain.value.trim(),auth_authority:authority.value};break;
        case 'pools': body={name:name.value.trim(),domain_id:domain.value.trim(),network:network.value.trim(),allocation_mode:allocation.value,dynamic_nas_id:allocation.value==='dynamic_pppoe'?nas.value.trim():null,external_pool_name:allocation.value==='dynamic_pppoe'?externalPool.value.trim():null};break;
        case 'ipv6-pools': body={name:name.value.trim(),domain_id:domain.value.trim(),network:network.value.trim(),delegation_length:delegationLength.value};break;
        case 'ipv6-reservations': body={pool_id:pool.value.trim(),network:network.value.trim(),kind:reservationKind.value,intent_id:reservationKind.value==='delegated'?intentId.value.trim():null,reason:reason.value.trim()};break;
        case 'mappings': body={nas_id:nas.value.trim(),product_id:product.value.trim(),product_revision:revision.value,local_profile:localProfile.value.trim(),radius_group:radiusGroup.value.trim()};break;
        case 'intents':
            path=base+'/subscriptions/'+subscription.value.trim()+'/network-intent';
            body={nas_id:nas.value.trim(),pool_id:pool.value.trim(),mapping_id:mapping.value.trim(),access_mode:accessMode.value,
                ip_address:accessMode.value==='pppoe_dynamic'?null:address.value.trim(),pppoe_username:['ipoe_fixed','static_fixed'].includes(accessMode.value)?null:username.value.trim(),
                mac_address:['ipoe_fixed','static_fixed'].includes(accessMode.value)?mac.value.trim():null,circuit_id:['ipoe_fixed','static_fixed'].includes(accessMode.value)?circuit.value.trim():null};break;
    }
    loading.value=true;error.value='';
    try{await request(path,'POST',body);emit('changed');}
    catch(e){error.value=e instanceof Error?e.message:'Gagal menyimpan rencana.';}
    finally{loading.value=false;}
}
</script>
<template>
        <form class="identity-form" @submit.prevent="save">
            <p v-if="error" role="alert" class="form-error">{{error}}</p>
            <label v-if="resource==='domains'||resource==='nas'||resource==='pools'||resource==='ipv6-pools'">Nama<input v-model="name" required maxlength="100" :disabled="busy"></label>
            <template v-if="resource==='nas'||resource==='pools'||resource==='ipv6-pools'">
                <label v-if="domains.length && !manualDomain">Routing domain
                    <select v-model="domain" required :disabled="busy">
                        <option value="">Pilih domain</option>
                        <option v-for="item in domains" :key="item.id" :value="item.id">{{item.name}}</option>
                    </select>
                </label>
                <label v-else>ID routing domain<input v-model="domain" required maxlength="36" :disabled="busy"></label>
                <button v-if="domains.length" type="button" class="manual-id" :disabled="busy" @click="manualDomain=!manualDomain; domain=''">
                    {{manualDomain?'Pilih dari daftar':'Masukkan ID domain lain'}}
                </button>
            </template>
            <template v-if="resource==='nas'"><label>Sumber autentikasi<select v-model="authority" :disabled="busy"><option value="local">MikroTik lokal</option><option value="radius">RADIUS (verifikasi lab diperlukan)</option></select></label></template>
            <template v-if="resource==='pools'">
                <label>Jaringan IPv4 (CIDR /8–/30)<input v-model="network" required maxlength="18" placeholder="192.0.2.0/24" :disabled="busy"></label>
                <label>Jenis pool<select v-model="allocation" :disabled="busy"><option value="fixed">Reservasi fixed IP</option><option value="dynamic_pppoe">Dynamic PPPoE khusus NAS</option></select></label>
                <template v-if="allocation==='dynamic_pppoe'"><label>ID NAS<input v-model="nas" required maxlength="36" :disabled="busy"></label><label>Nama pool existing di MikroTik<input v-model="externalPool" required maxlength="100" :disabled="busy"></label><p>Pool harus khusus untuk NAS ini dan tidak dipakai pelanggan unmanaged atau DHCP. Range harus disetujui dalam konfigurasi server.</p></template>
            </template>
            <template v-if="resource==='ipv6-pools'">
                <label>Prefix IPv6 (CIDR /32–/64)<input v-model="network" required maxlength="43" placeholder="2001:db8:100::/48" :disabled="busy"></label>
                <label>Panjang delegasi pelanggan<input v-model.number="delegationLength" type="number" min="48" max="64" step="1" required :disabled="busy"></label>
                <p>Pastikan prefix milik ISP dan tidak digunakan perangkat eksternal. Ini hanya IPAM, bukan pengaturan router.</p>
            </template>
            <template v-if="resource==='ipv6-reservations'">
                <label>ID pool IPv6<input v-model="pool" required maxlength="36" :disabled="busy"></label>
                <label>Jenis<select v-model="reservationKind" :disabled="busy"><option value="delegated">Prefix layanan</option><option value="excluded">Exclusion eksternal</option></select></label>
                <label v-if="reservationKind==='delegated'">ID network intent<input v-model="intentId" required maxlength="36" :disabled="busy"></label>
                <label>Prefix IPv6<input v-model="network" required maxlength="43" placeholder="2001:db8:100:100::/56" :disabled="busy"></label>
                <label>Alasan / bukti pengecekan<input v-model="reason" required maxlength="250" :disabled="busy"></label>
                <p>Reservasi tidak mengaktifkan IPv6 atau membuat DHCPv6-PD.</p>
            </template>
            <template v-if="resource==='mappings'"><label>ID NAS<input v-model="nas" required maxlength="36" :disabled="busy"></label><div class="catalog-pair"><label>ID produk<input v-model="product" required maxlength="36" :disabled="busy"></label><label>Revisi produk<input v-model.number="revision" type="number" min="1" max="2147483647" required :disabled="busy"></label></div><label>Nama profil lokal<input v-model="localProfile" required maxlength="100" :disabled="busy"></label><label>Nama group RADIUS<input v-model="radiusGroup" required maxlength="100" :disabled="busy"></label></template>
            <template v-if="resource==='intents'">
                <p>Gunakan ID layanan dengan order pemasangan yang telah disetujui dan gate biaya terpenuhi.</p>
                <label>ID subscription<input v-model="subscription" required maxlength="36" :disabled="busy"></label>
                <label>ID NAS<input v-model="nas" required maxlength="36" :disabled="busy"></label><label>ID pool<input v-model="pool" required maxlength="36" :disabled="busy"></label><label>ID mapping<input v-model="mapping" required maxlength="36" :disabled="busy"></label>
                <label>Mode akses<select v-model="accessMode" :disabled="busy"><option value="pppoe_fixed">PPPoE fixed IP</option><option value="pppoe_dynamic">PPPoE dynamic IP</option><option value="ipoe_fixed">IPoE fixed · VLAN khusus</option><option value="static_fixed">Static IP · VLAN khusus</option></select></label>
                <label v-if="accessMode!=='pppoe_dynamic'">IP reservasi<input v-model="address" required maxlength="15" :disabled="busy"></label>
                <label v-if="accessMode==='pppoe_fixed'||accessMode==='pppoe_dynamic'">Username PPPoE<input v-model="username" required maxlength="64" :disabled="busy"></label>
                <template v-else><label>MAC perangkat<input v-model="mac" required maxlength="17" placeholder="02:00:00:00:00:01" :disabled="busy"></label><label>Identitas circuit tepercaya<input v-model="circuit" required maxlength="120" :disabled="busy"></label><p>Aktivasi memerlukan circuit VLAN khusus dan kemampuan NAS yang telah diverifikasi. Reservasi dilanjutkan dengan provisioning nonaktif dan verifikasi jaringan sebelum billing dimulai.</p></template>
            </template>
            <button type="submit" :disabled="busy">{{loading?'Menyimpan…':'Simpan rencana'}}</button>
        </form>
</template>
