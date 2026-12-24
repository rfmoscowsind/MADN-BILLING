<script setup lang="ts">
import { ref, watch } from 'vue';
import { request } from './api';
import { compactBytes, displayTime, relativeWindow, type NocHistory, type NocTraffic } from './noc';
import type { TopologyTelemetryCorrelation, TopologyTelemetryService } from './topology';
import CpeSnapshotPanel from './CpeSnapshotPanel.vue';

const props=defineProps<{
    context:{ organization:{id:number; permissions:string[]}; id:string; version:number };
    terminal:string; subscription:string;
}>();
const session=ref<TopologyTelemetryService>();
const history=ref<NocHistory>();
const traffic=ref<NocTraffic>();
const pending=ref(false);
const message=ref('');
const signals={session_observed:'Sesi teramati',session_end_reported:'Sesi berakhir',unknown:'Sesi belum diketahui'};
watch(()=>[props.context.id,props.context.version,props.context.organization.id,props.subscription,props.terminal],async (_,__,cleanup)=>{
    let current=true;
    cleanup(()=>{current=false;});
    session.value=undefined; history.value=undefined; traffic.value=undefined;
    pending.value=true; message.value='';
    const {organization,id,version}=props.context;
    const base='/organizations/'+organization.id;
    try {
        const data=await request<TopologyTelemetryCorrelation>(base+'/network/topologies/'+encodeURIComponent(id)+'/telemetry-correlation?source=radius');
        if(!current) return;
        if(!data || data.version!==version || data.topology_id!==id || data.source!=='radius') {
            message.value='Muat ulang versi topologi.'; return;
        }
        const row=data.services.find(s=>s.component_id===props.terminal && s.subscription_id===props.subscription);
        if(!row){message.value='Sesi belum diketahui'; return;}
        session.value=row;
        if(!row.nas_id || !row.binding_id || row.applicability!=='current') return;
        const path=base+'/noc/nas/'+encodeURIComponent(row.nas_id)+'/bindings/'+encodeURIComponent(row.binding_id);
        const query=new URLSearchParams({source:'radius',...relativeWindow(24)});
        const [a,b]=await Promise.allSettled([
            request<NocTraffic>(path+'/traffic?'+query),
            request<NocHistory>(path+'/history?'+query+'&limit=25'),
        ]);
        if(!current) return;
        if(a.status==='fulfilled' && a.value) traffic.value=a.value;
        if(b.status==='fulfilled' && b.value) history.value=b.value;
        if(!traffic.value || !history.value) message.value='Sebagian data NOC belum tersedia.';
    } catch { if(current) message.value='Telemetri belum tersedia.'; }
    finally { if(current) pending.value=false; }
},{immediate:true});
</script>
<template>
    <p v-if="pending" role="status">Memuat sesi…</p>
    <p v-if="message" role="status">{{message}}</p>
    <template v-if="session">
        <p>RADIUS · {{session.freshness==='fresh' && session.quality!=='conflict' ? signals[session.signal] : signals.unknown}}</p>
        <small v-if="session.observed_at">{{displayTime(session.observed_at)}}</small>
        <template v-if="session.applicability==='current' && session.nas_id && session.binding_id">
            <details><summary>Sesi & trafik · 24 jam</summary>
                <p>NAS {{session.nas_id}}</p>
                <p v-if="traffic && !traffic.buckets.length">Trafik belum terukur</p>
                <p v-for="b in traffic?.buckets.slice(-4)" :key="b.bucket_utc">
                    {{displayTime(b.bucket_utc)}} · ↓ {{compactBytes(b.download_bytes)}} ↑ {{compactBytes(b.upload_bytes)}} · {{b.gap || b.reset || b.unknown ? 'Tidak lengkap' : b.valid_intervals+' interval'}}
                </p>
                <p v-if="history && !history.items.length">Belum ada riwayat sesi.</p>
                <p v-for="s in history?.items.slice(0,4)" :key="s.record_key">{{displayTime(s.last_reported_stop)}} · {{s.terminate_cause ?? s.quality}}</p>
            </details>
            <CpeSnapshotPanel :organization="context.organization" :nas-id="session.nas_id" :binding-id="session.binding_id" :disabled="false" />
        </template>
    </template>
</template>
