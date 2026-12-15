<script setup lang="ts">
import { onMounted, ref } from 'vue';

type Organization = { id: number; name: string; slug: string; is_owner: boolean; permissions: string[] };
type Identity = { id: string; name: string; phone: string; email: string | null; organizations: Organization[] };
type Envelope = { data?: Identity | null; meta?: { csrf_token: string }; error?: { message: string; fields?: Record<string, string[]> } };

const user = ref<Identity | null>(null);
const mode = ref<'login' | 'register'>('login');
const loading = ref(true);
const error = ref('');
const name = ref('');
const phone = ref('');
const email = ref('');
const password = ref('');
const confirmation = ref('');
let csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

async function request(path: string, method = 'GET', data?: object) {
    const response = await fetch('/api/v1' + path, {
        method, cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: data ? JSON.stringify(data) : undefined,
        signal: AbortSignal.timeout(10000),
    });
    const payload = await response.json() as Envelope;
    if (payload.meta?.csrf_token) csrf = payload.meta.csrf_token;
    if (response.status === 401 && path === '/me') return null;
    if (!response.ok) {
        if (response.status === 419) throw new Error('Sesi kedaluwarsa. Muat ulang halaman.');
        const fields = Object.values(payload.error?.fields ?? {}).flat();
        throw new Error(fields[0] ?? payload.error?.message ?? 'Permintaan gagal.');
    }
    return payload.data ?? null;
}

async function load() {
    loading.value = true;
    error.value = '';
    try { user.value = await request('/me'); }
    catch { error.value = 'Status akun belum dapat diperiksa. Muat ulang halaman.'; }
    finally { loading.value = false; }
}

async function submit() {
    loading.value = true;
    error.value = '';
    try {
        const fields = mode.value === 'login' ? { phone: phone.value, password: password.value } :
            { name: name.value, phone: phone.value, email: email.value || null, password: password.value, password_confirmation: confirmation.value };
        user.value = await request('/auth/' + mode.value, 'POST', fields);
    } catch (e) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
    finally { password.value = ''; confirmation.value = ''; loading.value = false; }
}

async function logout() {
    loading.value = true;
    error.value = '';
    try { await request('/auth/logout', 'POST', {}); user.value = null; }
    catch (e) { error.value = e instanceof Error ? e.message : 'Gagal keluar.'; }
    finally { loading.value = false; }
}
function switchMode() {
    mode.value = mode.value === 'login' ? 'register' : 'login';
    error.value = '';
    password.value = '';
    confirmation.value = '';
}
onMounted(load);
</script>

<template>
    <section class="status-panel identity-panel" aria-labelledby="identity-heading">
        <p class="eyebrow">AKUN / IDENTITY</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="loading && !user" aria-live="polite">Memproses akun…</p>
        <template v-else-if="user">
            <div class="status-row">
                <div>
                    <h2 id="identity-heading">Halo, {{ user.name }}</h2>
                    <p>{{ user.phone }}</p>
                </div>
                <button type="button" :disabled="loading" @click="logout">Keluar</button>
            </div>
            <div class="account-detail">
                <p><strong>ID akun</strong> <span class="account-id">{{ user.id }}</span></p>
                <p v-if="user.organizations.length === 0">Akun belum terhubung ke organisasi. Admin harus memverifikasi dan menghubungkan akses secara manual.</p>
                <ul v-else class="organization-list">
                    <li v-for="organization in user.organizations" :key="organization.id">
                        <strong>{{ organization.name }}</strong> · {{ organization.is_owner ? 'Owner' : 'Member' }}
                        <p>{{ organization.permissions.length }} izin aktif</p>
                    </li>
                </ul>
            </div>
        </template>
        <template v-else>
            <h2 id="identity-heading">{{ mode === 'login' ? 'Masuk' : 'Daftar akun' }}</h2>
            <form class="identity-form" @submit.prevent="submit">
                <label v-if="mode === 'register'">Nama<input v-model="name" autocomplete="name" required maxlength="160"></label>
                <label>Nomor HP<input v-model="phone" type="tel" autocomplete="tel" required maxlength="24" placeholder="08… atau +62…"></label>
                <label v-if="mode === 'register'">Email (opsional)<input v-model="email" type="email" autocomplete="email" maxlength="254"></label>
                <label>Password<input v-model="password" type="password" :autocomplete="mode === 'register' ? 'new-password' : 'current-password'" required :minlength="mode === 'register' ? 12 : undefined" maxlength="72"></label>
                <label v-if="mode === 'register'">Ulangi password<input v-model="confirmation" type="password" autocomplete="new-password" required minlength="12" maxlength="72"></label>
                <p v-if="mode === 'register'">Minimal 12 karakter. Registrasi tidak otomatis menghubungkan layanan pelanggan.</p>
                <button type="submit" :disabled="loading">{{ mode === 'login' ? 'Masuk' : 'Daftar' }}</button>
            </form>
            <button type="button" class="secondary-button" @click="switchMode">{{ mode === 'login' ? 'Buat akun' : 'Sudah punya akun' }}</button>
            <p class="timestamp">Lupa password? Hubungi admin. Pemulihan terverifikasi masih dalam tahap pengembangan.</p>
        </template>
    </section>
</template>
