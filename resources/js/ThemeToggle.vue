<script setup lang="ts">
import { onMounted, ref } from 'vue';
const dark = ref(false);
function apply(value: boolean) {
    dark.value = value;
    document.documentElement.dataset.theme = value ? 'dark' : 'light';
    document.documentElement.style.colorScheme = value ? 'dark' : 'light';
}
function toggle() {
    apply(!dark.value);
    try { localStorage.setItem('madn-theme', dark.value ? 'dark' : 'light'); } catch { /* Storage may be unavailable in private browsing. */ }
}
onMounted(() => {
    let stored: string | null = null;
    try { stored = localStorage.getItem('madn-theme'); } catch { /* Use the browser preference. */ }
    apply(stored === 'dark' || (stored !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches));
});
</script>
<template>
    <button class="theme-toggle secondary-button" type="button" :aria-pressed="dark" :aria-label="dark ? 'Gunakan mode terang' : 'Gunakan mode gelap'" @click="toggle">
        <svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6"><path v-if="!dark" d="M20.5 14A8.5 8.5 0 0 1 10 3.5 8.5 8.5 0 1 0 20.5 14Z"/><template v-else><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5"/></template></svg>
        <span>{{ dark ? 'Terang' : 'Gelap' }}</span>
    </button>
</template>
