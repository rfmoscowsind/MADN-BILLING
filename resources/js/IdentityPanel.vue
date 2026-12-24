<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import OrganizationAdmin from './OrganizationAdmin.vue';
import PortalWorkspace from './PortalWorkspace.vue';
import RecoveryAssistancePanel from './RecoveryAssistancePanel.vue';
import { pendingWrites, request } from './api';
import type { AccessScope } from './access';

type Organization = { id: number; name: string; slug: string; is_owner: boolean; mfa_required: boolean; permissions: string[]; access_scope?: AccessScope };
type Identity = { id: string; name: string; phone: string; email: string | null; phone_verified: boolean; mfa_enabled: boolean; mfa_required: boolean; recovery_operator: boolean; organizations: Organization[] };
type Challenge = { mfa_challenge_required: true };
type Setup = { setup_key: string; issuer: string; account: string; period: number; digits: number };
type SecurityMode = 'none' | 'verify' | 'enroll' | 'confirm' | 'recovery' | 'disable' | 'policy';
type PortalAccount = { binding_id: string; organization_id: number; organization_name: string; customer_id: string; customer_name: string };
type Session = { id: string; current: boolean; last_activity: number };


const user = ref<Identity | null>(null);
const mode = ref<'login' | 'register' | 'challenge' | 'reset' | 'recover'>('login');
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
const recoveryUser = ref('');
const portalAccounts = ref<PortalAccount[]>([]);
const portalLoading = ref(false);
const portalError = ref('');
const portalMfaRequired = ref(false);
const workspaceMode = ref<'admin' | 'customer'>('admin');
const adminWorkspace = ref<{ canLeave: () => boolean } | null>(null);
const customerWorkspace = ref<{ canLeave: () => boolean } | null>(null);
const navigationBusy = computed(() => loading.value || pendingWrites.value > 0);
function canLeaveWorkspace(): boolean {
    if (navigationBusy.value) return false;
    const current = workspaceMode.value === 'admin' && hasAdmin.value ? adminWorkspace.value : customerWorkspace.value;
    return current?.canLeave() ?? true;
}
function chooseWorkspace(next: typeof workspaceMode.value): void {
    if (next !== workspaceMode.value && canLeaveWorkspace()) workspaceMode.value = next;
}
const hasAdmin = computed(() => !!user.value?.organizations.some(org => org.permissions.length > 0));
const sessions = ref<Session[] | null>(null);
let portalGeneration = 0;
const registrationEnabled = document.querySelector<HTMLMetaElement>('meta[name="public-registration"]')?.content === 'enabled';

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
async function loadPortal() {
    const generation = ++portalGeneration;
    portalAccounts.value = []; portalError.value = ''; portalMfaRequired.value = false;
    portalLoading.value = false;
    if (!user.value?.phone_verified) return;
    portalLoading.value = true;
    try {
        const result = await request<{ accounts: PortalAccount[]; mfa_required: boolean }>('/me/portal');
        if (generation !== portalGeneration) return;
        portalAccounts.value = result?.accounts ?? [];
        portalMfaRequired.value = result?.mfa_required ?? false;
        if (!hasAdmin.value && portalAccounts.value.length) workspaceMode.value = 'customer';
    } catch (e) { if (generation === portalGeneration) portalError.value = e instanceof Error ? e.message : 'Layanan pelanggan belum dapat dimuat.'; }
    finally { if (generation === portalGeneration) portalLoading.value = false; }
}
async function loadSessions() {
    loading.value = true; error.value = '';
    try { sessions.value = await request<Session[]>('/me/sessions'); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Sesi belum dapat dimuat.'; }
    finally { loading.value = false; }
}
async function revokeSession(id: string) {
    if (!window.confirm('Akhiri sesi perangkat ini?')) return;
    loading.value = true; error.value = '';
    try { await request('/me/sessions/' + encodeURIComponent(id), 'DELETE'); await loadSessions(); }
    catch (e) { error.value = e instanceof Error ? e.message : 'Sesi belum dapat dicabut.'; }
    finally { loading.value = false; }
}
watch(() => [user.value?.id, user.value?.phone_verified, user.value?.mfa_enabled], () => { sessions.value = null; void loadPortal(); });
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
        } else if (mode.value === 'recover') {
            await request('/auth/recover-account', 'POST', { user_id: recoveryUser.value, code: code.value.trim(), password: password.value, password_confirmation: confirmation.value });
            mode.value = 'login';
            notice.value = 'Akun dipulihkan dan sesi lama dicabut. Masuk kembali, lalu aktifkan MFA kembali bila diwajibkan.';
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
    if (!canLeaveWorkspace()) return;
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
const accountMenu = ref<HTMLDetailsElement>();
const security = ref<HTMLDetailsElement>();
function closeAccount() {
    if (accountMenu.value) accountMenu.value.open = false;
}
function showSecurity() {
    closeAccount();
    if (!security.value) return;
    security.value.open = true;
    security.value.querySelector('summary')?.focus();
    security.value.scrollIntoView({block:'start'});
}
</script>

<template>
    <section class="status-panel identity-panel" :class="{ authenticated: !!user }" aria-labelledby="identity-heading">

        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading && !user" aria-live="polite">Memproses akun…</p>
        <template v-else-if="user">
            <Teleport to="#account-slot"><div class="account-bar" @keydown.esc="closeAccount">
                <div class="status-row">
                    <div>
                        <h2 id="identity-heading">Halo, {{ user.name }}</h2>
                    </div>
                </div>
                <details ref="accountMenu" class="account-info">
                    <summary>Akun</summary>
                    <div class="account-pop">
                        <p>{{ user.name }} · {{ user.phone }} · {{ user.phone_verified ? 'Terverifikasi' : 'Belum terverifikasi' }}</p>
                        <button class="secondary-button" type="button" @click="showSecurity">Keamanan akun</button>
                        <p><strong>ID akun</strong> <span class="account-id">{{ user.id }}</span></p>
                        <p v-if="user.organizations.length === 0 && !portalAccounts.length">Admin dapat menghubungkan layanan pelanggan setelah verifikasi identitas.</p>
                        <ul v-else class="organization-list">
                            <li v-for="organization in user.organizations" :key="organization.id">
                                <strong>{{ organization.name }}</strong> · {{ organization.is_owner ? 'Owner' : 'Member' }}
                                <p>{{ organization.permissions.length }} izin aktif · MFA {{ organization.mfa_required ? 'wajib' : 'opsional' }}</p>
                                <button v-if="organization.is_owner && user.mfa_enabled" class="secondary-button" type="button" :disabled="loading" @click="showSecurity(); selectSecurity('policy', organization)">
                                    {{ organization.mfa_required ? 'Jadikan MFA opsional' : 'Wajibkan MFA' }}
                                </button>
                            </li>
                        </ul>
                        <RecoveryAssistancePanel v-if="user.recovery_operator && user.mfa_enabled" :disabled="loading" />
                    </div>
                </details>
                <div v-if="hasAdmin && portalAccounts.length" class="workspace-mode" role="group" aria-label="Tampilan akun">
                    <button type="button" class="secondary-button" :aria-pressed="workspaceMode === 'admin'" :disabled="navigationBusy" @click="chooseWorkspace('admin')">Administrasi</button>
                    <button type="button" class="secondary-button" :aria-pressed="workspaceMode === 'customer'" :disabled="navigationBusy" @click="chooseWorkspace('customer')">Layanan saya</button>
                </div>
                <button type="button" class="secondary-button account-logout" :disabled="navigationBusy" @click="logout">Keluar</button>
            </div></Teleport>
            <p v-if="portalLoading && !hasAdmin" role="status">Memuat layanan Anda…</p>
            <p v-if="portalError" class="form-error" role="alert">{{ portalError }} <button type="button" class="secondary-button" :disabled="portalLoading" @click="loadPortal">Coba lagi</button></p>
            <p v-if="portalMfaRequired" role="status">Aktifkan MFA untuk membuka layanan yang mewajibkan verifikasi dua langkah.</p>
            <OrganizationAdmin v-if="hasAdmin && workspaceMode === 'admin'" ref="adminWorkspace" :organizations="user.organizations" :account-id="user.id" :disabled="loading" />
            <PortalWorkspace v-else-if="portalAccounts.length" ref="customerWorkspace" :key="user.id" :accounts="portalAccounts" :disabled="loading" />
            <div v-else-if="!hasAdmin && !portalLoading && !portalError" class="empty-state"><strong>Layanan belum dihubungkan</strong>Hubungi admin untuk menghubungkan akun dengan layanan Anda.</div>
            <details ref="security" class="security-section account-info" :open="securityMode !== 'none' || !!recoveryCodes.length || !user.phone_verified || (!user.mfa_enabled && (user.mfa_required || portalMfaRequired))">
                <summary>Keamanan akun</summary>
                <p>MFA {{ user.mfa_enabled ? 'aktif' : 'belum aktif' }}.<template v-if="user.mfa_required && !user.mfa_enabled"> Aktifkan MFA untuk membuka akses organisasi yang mewajibkannya.</template></p>
                <div class="security-actions">
                    <button type="button" class="secondary-button" :disabled="loading" @click="loadSessions">Perangkat & sesi</button>
                    <button v-if="!user.phone_verified" type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('verify')">Verifikasi nomor HP</button>
                    <button v-else-if="!user.mfa_enabled" type="button" :disabled="loading" @click="selectSecurity('enroll')">Aktifkan MFA</button>
                    <template v-else>
                        <button type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('recovery')">Ganti recovery code</button>
                        <button v-if="!user.mfa_required" type="button" class="secondary-button" :disabled="loading" @click="selectSecurity('disable')">Nonaktifkan MFA</button>
                    </template>
                </div>
                <ul v-if="sessions" class="admin-records"><li v-for="session in sessions" :key="session.id"><div><strong>{{ session.current ? 'Perangkat ini' : 'Sesi aktif' }}</strong><p>Terakhir aktif {{ new Date(session.last_activity * 1000).toLocaleString('id-ID', {timeZone:'Asia/Jakarta'}) }} WIB</p></div><button v-if="!session.current" type="button" class="danger-button" :disabled="loading" @click="revokeSession(session.id)">Akhiri sesi</button></li><li v-if="!sessions.length">Tidak ada sesi aktif.</li></ul>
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
            </details>
        </template>
        <template v-else>
            <h2 id="identity-heading">{{ mode === 'login' ? 'Masuk' : mode === 'register' ? 'Daftar akun' : mode === 'challenge' ? 'Verifikasi MFA' : mode === 'recover' ? 'Pulihkan akun' : 'Reset password' }}</h2>
            <form class="identity-form" @submit.prevent="submit">
                <label v-if="mode === 'register'">Nama<input v-model="name" autocomplete="name" required maxlength="160"></label>
                <label v-if="mode !== 'challenge' && mode !== 'recover'">Nomor HP<input v-model="phone" type="tel" autocomplete="tel" required maxlength="24" placeholder="08… atau +62…"></label>
                <label v-if="mode === 'recover'">ID akun dari bantuan operator<input v-model="recoveryUser" required maxlength="36" autocomplete="off"></label>
                <label v-if="mode === 'register'">Email (opsional)<input v-model="email" type="email" autocomplete="email" maxlength="254"></label>
                <label v-if="mode === 'challenge' || mode === 'reset' || mode === 'recover'">{{ mode === 'challenge' ? 'Kode authenticator atau recovery code' : 'Kode bantuan dari operator' }}
                    <input v-model="code" type="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required :maxlength="mode === 'challenge' ? 32 : 48">
                </label>
                <label v-if="mode !== 'challenge'">{{ mode === 'reset' ? 'Password baru' : 'Password' }}<input v-model="password" type="password" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" required :minlength="mode === 'login' ? undefined : 12" maxlength="72"></label>
                <label v-if="mode === 'register' || mode === 'reset' || mode === 'recover'">Ulangi password<input v-model="confirmation" type="password" autocomplete="new-password" required minlength="12" maxlength="72"></label>
                <p v-if="mode === 'register'">Minimal 12 karakter. Registrasi tidak otomatis menghubungkan layanan pelanggan.</p>
                <p v-if="mode === 'reset'">Minta kode sekali pakai melalui operator. Reset password tidak menghapus MFA.</p>
                <p v-if="mode === 'recover'">Gunakan kode pemulihan setelah identitas dan nomor diverifikasi operator. Semua sesi lama akan dicabut.</p>
                <button type="submit" :disabled="loading">{{ mode === 'login' ? 'Masuk' : mode === 'register' ? 'Daftar' : 'Konfirmasi' }}</button>
            </form>
            <div class="security-actions">
                <button v-if="mode === 'login' && registrationEnabled" type="button" class="secondary-button" @click="changeMode('register')">Buat akun</button>
                <button v-if="mode === 'login'" type="button" class="secondary-button" @click="changeMode('reset')">Lupa password</button>
                <button v-if="mode === 'login' || mode === 'challenge'" type="button" class="secondary-button" @click="changeMode('recover')">Kehilangan akses MFA</button>
                <button v-if="mode !== 'login'" type="button" class="secondary-button" @click="changeMode('login')">Kembali ke login</button>
            </div>
            <p v-if="mode === 'login' && !registrationEnabled" class="timestamp">Registrasi publik belum dibuka. Hubungi admin untuk bantuan akun.</p>
        </template>
    </section>
</template>
