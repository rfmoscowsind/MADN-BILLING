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
<header class="dialog-head"><h2>{{title}}</h2><button type="button" class="dialog-close" aria-label="Tutup" :disabled="busy" @click="close"><X :size="18"/></button></header>
<div class="modal-body"><slot/></div>
</dialog>
</template>
<style scoped>
.editor-modal{border:0;border-radius:13px;padding:0;width:min(540px,calc(100vw - 24px));color:#183544;box-shadow:0 22px 75px #0a233e38;overflow:auto;scrollbar-width:thin;overflow-wrap:anywhere}
.editor-modal::backdrop{background:#112c3f66}
.modal-body{padding:18px}
.modal-body :deep(form){max-width:100%;width:100%}
.modal-body :deep(form input:not([type=checkbox],[type=radio])),.modal-body :deep(form select){display:block;width:100%;min-height:38px}
.modal-body :deep([role=alert]){color:#9b301e;background:#fff2ec;padding:8px}
@media(max-width:600px){.modal-body{padding:12px}.modal-body :deep(button:not(.inspect)){min-height:40px}}
</style>
