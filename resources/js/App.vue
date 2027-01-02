<script setup lang="ts">
import { onMounted, ref } from 'vue';

type HealthState = 'checking' | 'ok' | 'unavailable';

const state = ref<HealthState>('checking');
const checkedAt = ref<string | null>(null);

async function checkReadiness(): Promise<void> {
    state.value = 'checking';

    try {
        const response = await fetch('/api/v1/health/ready', {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
        });
        const body: { status?: string } = await response.json();

        state.value = response.ok && body.status === 'ok' ? 'ok' : 'unavailable';
    } catch {
        state.value = 'unavailable';
    } finally {
        checkedAt.value = new Intl.DateTimeFormat('id-ID', {
            hour: '2-digit',
            minute: '2-digit',
            timeZone: 'Asia/Jakarta',
        }).format(new Date());
    }
}

onMounted(checkReadiness);
</script>

<template>
    <main class="foundation">
        <header class="foundation__header">
            <h1 class="foundation__brand">MADN Billing</h1>
            <span class="foundation__phase">Fondasi aplikasi · M0.1</span>
        </header>

        <section class="foundation__panel" aria-labelledby="foundation-title">
            <h2 id="foundation-title" class="foundation__title">Kesiapan aplikasi</h2>
            <p class="foundation__copy">
                Pemeriksaan ini menguji koneksi aplikasi ke PostgreSQL.
            </p>

            <div class="foundation__status" role="status" aria-live="polite">
                <span class="foundation__status-label">Database</span>
                <strong class="foundation__status-value" :data-state="state">
                    {{
                        state === 'checking'
                            ? 'Memeriksa…'
                            : state === 'ok'
                              ? 'Terhubung'
                              : 'Belum tersedia'
                    }}
                </strong>
            </div>

            <div class="foundation__actions">
                <span class="foundation__checked">
                    {{ checkedAt ? 'Diperiksa ' + checkedAt + ' WIB' : 'Belum diperiksa' }}
                </span>
                <button
                    class="foundation__button"
                    type="button"
                    :disabled="state === 'checking'"
                    @click="checkReadiness"
                >
                    Periksa lagi
                </button>
            </div>
        </section>
    </main>
</template>

