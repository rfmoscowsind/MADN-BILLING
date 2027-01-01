<script setup lang="ts">
import {onMounted,onBeforeUnmount,ref} from 'vue'
import {X} from 'lucide-vue-next'
const props=defineProps<{title:string,busy:boolean}>()
const emit=defineEmits<{close:[]}>()
const dialog=ref<HTMLDialogElement>()
onMounted(()=>dialog.value?.showModal())
onBeforeUnmount(()=>dialog.value?.close())
function close(){if(!props.busy)emit('close')}
</script>
<template>
<dialog ref="dialog" class="editor-modal" :aria-label="title" @cancel.prevent="close">
<header><h2>{{title}}</h2><button type="button" aria-label="Tutup" :disabled="busy" @click="close"><X :size="18"/></button></header>
<div class="modal-body"><slot/></div>
</dialog>
</template>
<style scoped>
.editor-modal{border:none;border-radius:12px;padding:0;width:min(560px,calc(100vw - 24px));max-height:90dvh;color:#183544;box-shadow:0 22px 70px #10233238}
.editor-modal::backdrop{background:#112c3f70}
.editor-modal header{position:sticky;top:0;padding:12px 18px;z-index:1}
.editor-modal header button{display:flex;border:0}
.modal-body{padding:18px}
</style>