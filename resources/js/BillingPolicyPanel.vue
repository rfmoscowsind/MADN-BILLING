<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { request } from './api';
type Resume = 'fixed_prorata' | 'fixed_free' | 'rolling';
type PostpaidIssuance = 'earned' | 'lead';
type Policy = { anchor_day: number; lead_days: number; grace_days: number; rounding: 'floor' | 'half_up'; resume_mode: Resume; postpaid_issuance: PostpaidIssuance; version: number };
type Override = { anchor_day: number | null; resume_mode: Resume | null; version: number };
const props = defineProps<{ organization: { id: number; permissions: string[] }; customerId?: string; disabled: boolean }>();
const path = '/organizations/' + props.organization.id + (props.customerId ? '/customers/' + props.customerId + '/billing-policy' : '/settings/billing');
const manage = computed(() => props.organization.permissions.includes('billing.configure'));
const anchor = ref<number | ''>('');
const lead = ref(7);
const grace = ref(3);
const rounding = ref<Policy['rounding'] | ''>('');
const resume = ref<Resume | ''>('');
const postpaid = ref<PostpaidIssuance>('earned');
const effective = ref<Policy | null>(null);
const global = ref<Policy | null>(null);
const version = ref(0);
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const notice = ref('');
const busy = computed(() => props.disabled || loading.value);
async function load() {
    loading.value = true; error.value = ''; loaded.value = false;
    try {
        if (props.customerId) {
            const result = await request<{ global: Policy | null; override: Override | null; effective: Policy | null }>(path);
            global.value = result?.global ?? null;
            effective.value = result?.effective ?? null;
            anchor.value = result?.override?.anchor_day ?? '';
            resume.value = result?.override?.resume_mode ?? '';
            version.value = result?.override?.version ?? 0;
        } else {
            const result = await request<Policy>(path);
            global.value = result; effective.value = result;
            anchor.value = result?.anchor_day ?? '';
            lead.value = result?.lead_days ?? 7; grace.value = result?.grace_days ?? 3;
            rounding.value = result?.rounding ?? ''; resume.value = result?.resume_mode ?? '';
            postpaid.value = result?.postpaid_issuance ?? 'earned';
            version.value = result?.version ?? 0;
        }
        loaded.value = true;
    } catch (e) { error.value = e instanceof Error ? e.message : 'Pengaturan belum dapat dimuat.'; }
    finally { loading.value = false; }
}
async function save() {
    if (busy.value || !manage.value || !loaded.value) return;
    loading.value = true; error.value = ''; notice.value = '';
    try {
        const body = props.customerId
            ? { anchor_day: anchor.value === '' ? null : anchor.value, resume_mode: resume.value || null, expected_version: version.value }
            : { anchor_day: anchor.value, lead_days: lead.value, grace_days: grace.value, rounding: rounding.value, resume_mode: resume.value, postpaid_issuance: postpaid.value, expected_version: version.value };
        await request(path, 'PUT', body);
        await load();
        notice.value = 'Pengaturan tersimpan.';
    } catch (e) { error.value = (e instanceof Error ? e.message : 'Gagal menyimpan.') + ' Muat ulang jika versi berubah.'; }
    finally { loading.value = false; }
}
onMounted(() => void load());
</script>
<template>
    <section class="admin-section">
        <div class="admin-heading"><h3>{{ customerId ? 'Kebijakan billing pelanggan' : 'Pengaturan billing' }}</h3><button type="button" class="secondary-button" :disabled="busy" @click="load">Muat ulang</button></div>
        <p>Kebijakan ini disalin ketika layanan diaktivasi. Perubahan tidak mengubah kalender layanan aktif atau invoice lama secara otomatis.</p>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p><p v-if="notice" role="status" class="form-notice">{{ notice }}</p>
        <p v-if="loading" aria-live="polite">Memuat pengaturan…</p>
        <template v-if="loaded">
            <p v-if="effective">Berlaku: tanggal {{ effective.anchor_day }} · H-{{ effective.lead_days }} · grace {{ effective.grace_days }} hari · {{ effective.rounding }} · {{ effective.resume_mode }} · postpaid {{ effective.postpaid_issuance === 'lead' ? 'invoice payable H-7' : 'invoice akhir periode' }}</p>
            <p v-else>Default organisasi belum ditentukan.</p>
            <form v-if="manage && (!customerId || global)" class="identity-form admin-editor" @submit.prevent="save">
                <label>Tanggal jatuh tempo (1–31){{ customerId ? ' — kosong mengikuti default' : '' }}<input v-model.number="anchor" type="number" min="1" max="31" step="1" :required="!customerId" :disabled="busy"></label>
                <template v-if="!customerId">
                    <div class="catalog-pair"><label>Terbit H- (hari)<input v-model.number="lead" type="number" min="0" max="30" required :disabled="busy"></label><label>Grace (hari)<input v-model.number="grace" type="number" min="0" max="30" required :disabled="busy"></label></div>
                    <label>Pembulatan<select v-model="rounding" required :disabled="busy"><option value="" disabled>Pilih kebijakan</option><option value="floor">Bulat ke bawah</option><option value="half_up">Ke rupiah terdekat</option></select></label>
                    <label>Penerbitan invoice postpaid<select v-model="postpaid" required :disabled="busy"><option value="earned">Akhir periode (default)</option><option value="lead">H-7 invoice payable</option></select></label>
                    <p>Mode H-7 hanya untuk postpaid dan disalin saat aktivasi; invoice awal ditandai postpaid_lead dan koreksi cuti/isolir wajib ditinjau.</p>
                </template>
                <label>Reaktivasi<select v-model="resume" :required="!customerId" :disabled="busy">
                    <option value="" :disabled="!customerId">{{ customerId ? 'Ikuti default' : 'Pilih kebijakan' }}</option>
                    <option value="fixed_prorata">Tanggal tetap, prorata sisa periode</option><option value="fixed_free">Tanggal tetap, gratis sisa periode</option><option v-if="customerId" value="rolling">Tanggal mengikuti reaktivasi</option>
                </select></label>
                <button type="submit" :disabled="busy">Simpan kebijakan</button>
            </form>
        </template>
    </section>
</template>
