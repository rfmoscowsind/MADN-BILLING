<script setup lang="ts">
import Modal from './Modal.vue'
import GisAccount from './GisAccount.vue'
const props=defineProps<{record:any,csrf:string}>()
defineEmits<{close:[]}>()
async function call(action:string,data:any){
 const response=await fetch('/workspace/'+action,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify(data)})
 if(!response.ok)throw Error('Detail tidak tersedia')
 return response.json()
}
</script>
<template>
<Modal class="connection" :title="[record.customer,record.location||record.identity].filter(Boolean).join(' · ') || 'Detail koneksi'" :busy="false" @close="$emit('close')">
<GisAccount :key="record.subscription_id||record.legacy_id" :native="!!record.subscription_id" :id="Number(record.subscription_id||record.legacy_id)" :call="call" rx=""/>
</Modal>
</template>
<style>
dialog.editor-modal.connection{width:min(1180px,calc(100vw - 24px));max-height:92dvh;overflow-wrap:anywhere;background:#f5f8fa;overscroll-behavior:contain}
dialog.connection .modal-body{padding:1px}
dialog.connection header{background:white;z-index:3}
</style>