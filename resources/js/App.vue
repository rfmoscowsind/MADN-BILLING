<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';

import IdentityPanel from './IdentityPanel.vue';
import ThemeToggle from './ThemeToggle.vue';

type Status = 'checking' | 'ready' | 'unavailable';
const status = ref<Status>('checking');
let activeRequest: AbortController | undefined;
const checkedAt = ref('');
const label = computed(() => ({
    checking: 'Memeriksa layanan…',
    ready: 'Layanan tersedia',
    unavailable: 'Layanan belum siap',
})[status.value]);

async function checkHealth() {
    activeRequest?.abort();
    const controller = new AbortController();
    activeRequest = controller;
    status.value = 'checking';
    const deadline = window.setTimeout(() => controller.abort(), 5000);
    try {
        const response = await fetch('/api/v1/health', {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            signal: controller.signal,
        });
        const body: unknown = response.ok ? await response.json() : null;
        if (activeRequest !== controller) return;
        const ready = typeof body === 'object' && body !== null &&
            'data' in body && typeof body.data === 'object' && body.data !== null &&
            'status' in body.data && body.data.status === 'ready';
        status.value = ready ? 'ready' : 'unavailable';
    } catch {
        if (activeRequest === controller) status.value = 'unavailable';
    } finally {
        window.clearTimeout(deadline);
        if (activeRequest === controller) {
            checkedAt.value = new Date().toLocaleTimeString('id-ID');
        }
    }
}
onMounted(checkHealth);
onUnmounted(() => {
    const request = activeRequest;
    activeRequest = undefined;
    request?.abort();
});
</script>

<template>
    <main class="page app-shell">
        <a class="skip-link" href="#main-workspace">Ke ruang kerja</a>
        <header class="masthead">
            <div class="logo">
                <svg viewBox="0 0 32 32" aria-hidden="true" width="32" height="32"><rect width="32" height="32" rx="8" fill="#2054d6"/><path d="M7 23V9l9 10 9-10v14" stroke="white" stroke-width="3" fill="none" stroke-linejoin="round"/><circle cx="16" cy="9" r="2" fill="#71e6da"/></svg>
                <strong>MADN Network</strong>
            </div>
            <div id="account-slot"></div>
            <details class="health">
                <summary :aria-label="label" :title="label"><span class="indicator" :class="status"></span><span v-if="status==='unavailable'">{{ label }}</span></summary>
                <div class="account-pop"><strong role="status">{{ label }}</strong> <time>{{checkedAt}}</time>
                    <button class="secondary-button" type="button" :disabled="status==='checking'" @click="checkHealth">Periksa ulang</button>
                </div>
            </details>
            <ThemeToggle />
        </header>
        <div id="main-workspace"><IdentityPanel /></div>
    </main>
</template>
