<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';

import IdentityPanel from './IdentityPanel.vue';

type Status = 'checking' | 'ready' | 'unavailable';
const status = ref<Status>('checking');
let activeRequest: AbortController | undefined;
const checkedAt = ref('');
const label = computed(() => ({
    checking: 'Memeriksa layanan…',
    ready: 'Fondasi siap',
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
    <main class="page">
        <header class="masthead">
            <span class="brand-mark" aria-hidden="true">M</span>
            <div><strong>MADN</strong><span class="brand-sub">ISP OS</span></div>
            <span class="stage">M0 · Identity</span>
        </header>
        <section class="intro">
            <p class="eyebrow">MADN ISP OS / System status</p>
            <h1>Akses MADN ISP OS.</h1>
            <p>Masuk atau daftar untuk mengelola identitas. Modul bisnis belum diaktifkan.</p>
        </section>
        <IdentityPanel />
        <section class="status-panel" aria-labelledby="status-heading">
            <div class="status-row">
                <div>
                    <p class="eyebrow">API / PostgreSQL</p>
                    <h2 id="status-heading" aria-live="polite">
                        <span class="indicator" :class="status" aria-hidden="true"></span>{{ label }}
                    </h2>
                    <p v-if="status === 'ready'">API dan schema core dapat diakses.</p>
                    <p v-else-if="status === 'unavailable'">Periksa konfigurasi database atau ulangi pemeriksaan.</p>
                    <p v-else>Mengecek ketersediaan schema core.</p>
                </div>
                <button type="button" :disabled="status === 'checking'" @click="checkHealth">Periksa ulang</button>
            </div>
            <p class="timestamp" v-if="checkedAt">Pemeriksaan terakhir {{ checkedAt }}</p>
        </section>
        <footer>Development baseline · Bukan dashboard pelanggan produksi.</footer>
    </main>
</template>
