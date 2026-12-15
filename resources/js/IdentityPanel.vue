<script setup lang="ts">
import { onMounted, ref } from 'vue';

type Organization = { id: number; name: string; slug: string; is_owner: boolean; mfa_required: boolean; permissions: string[] };
type Identity = { id: string; name: string; phone: string; email: string | null; phone_verified: boolean; mfa_enabled: boolean; mfa_required: boolean; organizations: Organization[] };
type Challenge = { mfa_challenge_required: true };
type Setup = { setup_key: string; issuer: string; account: string; period: number; digits: number };
type SecurityMode = 'none' | 'verify' | 'enroll' | 'confirm' | 'recovery' | 'disable' | 'policy';
type Envelope<T> = { data?: T | null; meta?: { csrf_token: string }; error?: { message: string; fields?: Record<string, string[]> } };

const user = ref<Identity | null>(null);
const mode = ref<'login' | 'register' | 'challenge' | 'reset'>('login');
const securityMode = ref<SecurityMode>('none');
const loading = ref(true);
const error = ref('');
const notice = ref('');
const name = ref('');
const phone = ref('');
const email = ref('');
const password = ref('');
const confirmation = ref('');
const code = ref('');
const setup = ref<Setup | null>(null);
const recoveryCodes = ref<string[]>([]);
const policyOrg = ref<Organization | null>(null);
const registrationEnabled = document.querySelector<HTMLMetaElement>('meta[name="public-registration"]')?.content === 'enabled';
let csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

async function request<T>(path: string, method = 'GET', data?: object): Promise<T | null> {
    const response = await fetch('/api/v1' + path, {
        method, cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: data ? JSON.stringify(data) : undefined,
        signal: AbortSignal.timeout(10000),
    });
    const payload = await response.json() as Envelope<T>;
    if (payload.meta?.csrf_token) csrf = payload.meta.csrf_token;
    if (response.status === 401 && path === '/me') return null;
    if (!response.ok) {
        if (response.status === 419) throw new Error('Sesi kedaluwarsa. Muat ulang halaman.');
        const fields = Object.values(payload.error?.fields ?? {}).flat();
        throw new Error(fields[0] ?? payload.error?.message ?? 'Permintaan gagal.');
    }
    return payload.data ?? null;
}

function clearInputs() {
    password.value = '';
    confirmation.value = '';
    code.value = '';
}
function changeMode(next: typeof mode.value) {
    mode.value = next;
    error.value = '';
    notice.value = '';
    clearInputs();
}
function selectSecurity(next: SecurityMode, organization?: Organization) {
    securityMode.value = next;
    policyOrg.value = organization ?? null;
    error.value = '';
    notice.value = '';
    setup.value = null;
    recoveryCodes.value = [];
    clearInputs();
}
async function refreshIdentity() {
    user.value = await request<Identity>('/me');
}
async function load() {
    loading.value = true;
    error.value = '';
    try { await refreshIdentity(); }
    catch { error.value = 'Status akun belum dapat diperiksa. Muat ulang halaman.'; }
    finally { loading.value = false; }
}

async function submit() {
    loading.value = true;
    error.value = '';
    notice.value = '';
    try {
        if (mode.value === 'challenge') {
            user.value = await request<Identity>('/auth/mfa/verify', 'POST', { code: code.value.trim() });
            mode.value = 'login';
        } else if (mode.value === 'reset') {
            await request('/auth/reset-password', 'POST', {
                phone: phone.value, code: code.value.trim(), password: password.value, password_confirmation: confirmation.value,
            });
            mode.value = 'login';
            notice.value = 'Password diperbarui. Masuk kembali; MFA tetap berlaku.';
        } else {
            const fields = mode.value === 'login' ? { phone: phone.value, password: password.value } :
                { name: name.value, phone: phone.value, email: email.value || null, password: password.value, password_confirmation: confirmation.value };
            const result = await request<Identity | Challenge>('/auth/' + mode.value, 'POST', fields);
            if (result && 'mfa_challenge_required' in result) mode.value = 'challenge';
            else if (result) { user.value = result; mode.value = 'login'; }
        }
    } catch (e) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
    finally { clearInputs(); loading.value = false; }
}

async function submitSecurity() {
    loading.value = true;
    error.value = '';
    notice.value = '';
    const credentials = { current_password: password.value, code: code.value.trim() };
    try {
        switch (securityMode.value) {
            case 'verify':
                await request('/me/phone/verify', 'POST', credentials);
                notice.value = 'Nomor HP terverifikasi.';
                securityMode.value = 'none';
                break;
            case 'enroll':
                setup.value = await request<Setup>('/me/mfa/enroll', 'POST', { current_password: password.value });
                securityMode.value = 'confirm';
                break;
            case 'confirm': {
                const result = await request<{ recovery_codes: string[] }>('/me/mfa/confirm', 'POST', { code: code.value.trim() });
                recoveryCodes.value = result?.recovery_codes ?? [];
                setup.value = null;
                securityMode.value = 'none';
                notice.value = 'MFA aktif.';
                break;
            }
            case 'recovery': {
                const result = await request<{ recovery_codes: string[] }>('/me/mfa/recovery-codes', 'POST', credentials);
                recoveryCodes.value = result?.recovery_codes ?? [];
                securityMode.value = 'none';
                notice.value = 'Kode pemulihan lama tidak berlaku lagi.';
                break;
            }
            case 'disable':
                await request('/me/mfa/disable', 'POST', credentials);
                securityMode.value = 'none';
                notice.value = 'MFA dinonaktifkan.';
                break;
            case 'policy':
                if (policyOrg.value) {
                    await request('/organizations/' + policyOrg.value.id + '/settings/mfa', 'PATCH', {
                        ...credentials, mfa_required: !policyOrg.value.mfa_required,
                    });
                    policyOrg.value = null;
                    securityMode.value = 'none';
                    notice.value = 'Kebijakan MFA organisasi diperbarui.';
                }
                break;
        }
        if (securityMode.value !== 'confirm') await refreshIdentity();
    } catch (e) { error.value = e instanceof Error ? e.message : 'Permintaan gagal.'; }
    finally { clearInputs(); loading.value = false; }
}

async function logout() {
    loading.value = true;
    error.value = '';
    try {
        await request('/auth/logout', 'POST', {});
        user.value = null;
        selectSecurity('none');
        changeMode('login');
    } catch (e) { error.value = e instanceof Error ? e.message : 'Gagal keluar.'; }
    finally { loading.value = false; }
}
onMounted(load);
</script>

<template>
    <section class="status-panel identity-panel" aria-labelledby="identity-heading">
        <p class="eyebrow">AKUN / IDENTITY</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading && !user" aria-live="polite">Memproses akun…</p>
        <template v-else-if="user">
            <div class="status-row">
                <div>
                    <h2 id="identity-heading">Halo, {{ user.name }}</h2>
                    <p>{{ user.phone }} · {{ user.phone_verified ? 'Terverifikasi' : 'Belum terverifikasi' }}</p>
                </div>
                <button type="button" :disabled="loading" @click="logout">Keluar</button>
            </div>
            <div class="account-detail">
                <p><strong>ID akun</strong> <span class="account-id">{{ user.id }}</span></p>
                <p v-if="user.organizations.length === 0">Belum ada akses organisasi yang aktif. Admin harus memverifikasi dan menghubungkan akses secara manual.</p>
                <ul v-else class="organization-list">
                    <li v-for="organization in user.organizations" :key="organization.id">
                        <strong>{{ organization.name }}</strong> · {{ organization.is_owner ? 'Owner' : 'Member' }}
                        <p>{{ organization.permissions.length }} izin aktif · MFA {{ organization.mfa_required ? 'wajib' : 'opsional' }}</p>
                        <button v-if="organization.is_owner && user.mfa_enabled" class="secondary-button" type="button" :disabled="loading" @click="selectSecurity('policy', organization)">
                            {{ organization.mfa_required ? 'Jadikan MFA opsional' : 'Wajibkan MFA' }}
                        </button>
                    </li>
                </ul>
            </div>
            <div class="security-section">
                <h3>Keamanan akun</h3>
                <p>MFA {{ user.mfa_enabled ? 'aktif' : 'belum aktif' }}.<template v-if="user.mfa_required && !user.mfa_enabled"> Aktifkan MFA untuk membuka akses organisasi yang mewajibkannya.</template></p>
                <div class="security-actions">
                    <button v-if="!user.phone_verified" type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('verify')">Verifikasi nomor HP</button>
                    <button v-else-if="!user.mfa_enabled" type="button" :disabled="loading" @click="selectSecurity('enroll')">Aktifkan MFA</button>
                    <template v-else>
                        <button type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('recovery')">Ganti recovery code</button>
                        <button v-if="!user.mfa_required" type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('disable')">Nonaktifkan MFA</button>
                    </template>
                </div>
                <div v-if="recoveryCodes.length" class="recovery-panel" role="region" aria-label="Recovery code">
                    <strong>Simpan recovery code sekarang</strong>
                    <p>Setiap kode hanya bisa dipakai sekali. Daftar ini tidak dapat ditampilkan kembali.</p>
                    <ul><li v-for="item in recoveryCodes" :key="item"><code>{{ item }}</code></li></ul>
                    <button type="button" class="secondary-button" @click="recoveryCodes = []">Saya sudah menyimpan</button>
                </div>
                <form v-if="securityMode !== 'none'" class="identity-form" @submit.prevent="submitSecurity">
                    <strong v-if="securityMode === 'verify'">Masukkan kode verifikasi dari operator</strong>
                    <strong v-else-if="securityMode === 'enroll'">Siapkan Google Authenticator</strong>
                    <strong v-else-if="securityMode === 'confirm'">Konfirmasi kode authenticator</strong>
                    <strong v-else-if="securityMode === 'recovery'">Ganti semua recovery code</strong>
                    <strong v-else-if="securityMode === 'disable'">Nonaktifkan MFA akun</strong>
                    <strong v-else-if="securityMode === 'policy'">{{ policyOrg?.mfa_required ? 'Jadikan MFA opsional' : 'Wajibkan MFA' }} · {{ policyOrg?.name }}</strong>
                    <p v-if="securityMode === 'verify'">Hubungi admin dan sampaikan ID akun. Operator memberikan kode setelah pemeriksaan identitas dan kepemilikan nomor.</p>
                    <div v-if="securityMode === 'confirm' && setup" class="recovery-panel">
                        <p>Tambahkan akun secara manual di Google Authenticator, pilih berbasis waktu (time based), SHA-1, 6 digit, 30 detik.</p>
                        <p>{{ setup.issuer }} · {{ setup.account }}</p>
                        <code class="setup-key">{{ setup.setup_key }}</code>
                        <p>Masukkan kode 6 digit sebelum 10 menit.</p>
                    </div>
                    <label v-if="securityMode !== 'confirm'">Password saat ini<input v-model="password" type="password" autocomplete="current-password" required maxlength="72"></label>
                    <label v-if="securityMode !== 'enroll'">{{ securityMode === 'verify' ? 'Kode bantuan' : securityMode === 'confirm' ? 'Kode 6 digit' : 'Kode authenticator atau recovery code' }}
                        <input v-model="code" type="text" :inputmode="securityMode === 'confirm' ? 'numeric' : 'text'" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required :maxlength="securityMode === 'verify' ? 48 : securityMode === 'confirm' ? 6 : 32">
                    </label>
                    <div class="security-actions">
                        <button type="submit" :disabled="loading">{{ securityMode === 'enroll' ? 'Buat setup key' : 'Konfirmasi' }}</button>
                        <button type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('none')">Batal</button>
                    </div>
                </form>
            </div>
        </template>
        <template v-else>
            <h2 id="identity-heading">{{ mode === 'login' ? 'Masuk' : mode === 'register' ? 'Daftar akun' : mode === 'challenge' ? 'Verifikasi MFA' : 'Reset password' }}</h2>
            <form class="identity-form" @submit.prevent="submit">
                <label v-if="mode === 'register'">Nama<input v-model="name" autocomplete="name" required maxlength="160"></label>
                <label v-if="mode !== 'challenge'">Nomor HP<input v-model="phone" type="tel" autocomplete="tel" required maxlength="24" placeholder="08… atau +62…"></label>
                <label v-if="mode === 'register'">Email (opsional)<input v-model="email" type="email" autocomplete="email" maxlength="254"></label>
                <label v-if="mode === 'challenge' || mode === 'reset'">{{ mode === 'challenge' ? 'Kode authenticator atau recovery code' : 'Kode bantuan dari operator' }}
                    <input v-model="code" type="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required :maxlength="mode === 'challenge' ? 32 : 48">
                </label>
                <label v-if="mode !== 'challenge'">{{ mode === 'reset' ? 'Password baru' : 'Password' }}<input v-model="password" type="password" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" required :minlength="mode === 'login' ? undefined : 12" maxlength="72"></label>
                <label v-if="mode === 'register' || mode === 'reset'">Ulangi password<input v-model="confirmation" type="password" autocomplete="new-password" required minlength="12" maxlength="72"></label>
                <p v-if="mode === 'register'">Minimal 12 karakter. Registrasi tidak otomatis menghubungkan layanan pelanggan.</p>
                <p v-if="mode === 'reset'">Minta kode sekali pakai melalui operator. Reset password tidak menghapus MFA.</p>
                <button type="submit" :disabled="loading">{{ mode === 'login' ? 'Masuk' : mode === 'register' ? 'Daftar' : 'Konfirmasi' }}</button>
            </form>
            <div class="security-actions">
                <button v-if="mode === 'login' && registrationEnabled" type="button" class="secondary-button" @click="changeMode('register')">Buat akun</button>
                <button v-if="mode === 'login'" type="button" class="secondary-button" @click="changeMode('reset')">Lupa password</button>
                <button v-if="mode !== 'login'" type="button" class="secondary-button" @click="changeMode('login')">Kembali ke login</button>
            </div>
            <p v-if="mode === 'login' && !registrationEnabled" class="timestamp">Registrasi publik belum dibuka. Hubungi admin untuk bantuan akun.</p>
        </template>
    </section>
</template>
