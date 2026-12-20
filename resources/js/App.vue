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
            <span class="brand-mark" aria-hidden="true">M</span>
            <div class="brand-name"><strong>MADNNET</strong><span class="brand-sub">Customer & network operations</span></div>
            <div class="masthead-actions"><span class="service-status" role="status"><span class="indicator" :class="status" aria-hidden="true"></span>{{ label }}</span><ThemeToggle /></div>
        </header>
        <div id="main-workspace"><IdentityPanel /></div>
        <details class="service-health" aria-labelledby="status-heading">
            <summary id="status-heading">Status sistem <span class="indicator" :class="status" aria-hidden="true"></span></summary>
            <div class="status-row">
                <div>
                    <h2 aria-live="polite">
                        <span class="indicator" :class="status" aria-hidden="true"></span>{{ label }}
                    </h2>
                    <p v-if="status === 'ready'">Aplikasi dan penyimpanan data dapat diakses.</p>
                    <p v-else-if="status === 'unavailable'">Periksa konfigurasi database atau ulangi pemeriksaan.</p>
                    <p v-else>Mengecek ketersediaan schema core.</p>
                </div>
                <button type="button" :disabled="status === 'checking'" @click="checkHealth">Periksa ulang</button>
            </div>
            <p class="timestamp" v-if="checkedAt">Pemeriksaan terakhir {{ checkedAt }}</p>
        </details>
        <footer class="app-footer">MADNNET <span>Media Akses Data Nusantara</span></footer>
    </main>
</template>
