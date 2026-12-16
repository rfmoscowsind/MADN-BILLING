<script setup lang="ts">
import { computed, ref } from 'vue';
import { request } from './api';
import { rupiah } from './catalog';
type Preview = { period_start: string; period_end_exclusive: string; issue_on: string; due_on: string; isolation_eligible_on: string; chargeable_days: number; period_days: number; total_idr: number; discount_idr: number; configured_resume_mode: string; product_revision: number };
const props = defineProps<{ organizationId: number; subscriptionId: string; disabled: boolean }>();
const month = ref('');
const activation = ref('');
const holds = ref<{ start: string; end: string }[]>([]);
const discountKind = ref<'nominal' | 'percent_bps'>('nominal');
const discount = ref(0);
const loading = ref(false);
const error = ref('');
const result = ref<Preview | null>(null);
const busy = computed(() => props.disabled || loading.value);
async function preview() {
    loading.value = true; error.value = ''; result.value = null;
    try {
        result.value = await request<Preview>('/organizations/' + props.organizationId + '/subscriptions/' + props.subscriptionId + '/billing-preview', 'POST', {
            cycle_month: month.value, activation_date: activation.value, excluded_intervals: holds.value,
            discount_kind: discountKind.value, discount_value: discount.value,
        });
    } catch (e) { error.value = (e instanceof Error ? e.message : 'Simulasi gagal.') + ' Pastikan pengaturan billing sudah disimpan.'; }
    finally { loading.value = false; }
}
</script>
<template>
    <section class="admin-section">
        <h3>Simulasi tagihan bulanan</h3>
        <p>Menggunakan revisi paket yang dipilih dan pengaturan billing pelanggan. Tanggal aktivasi serta masa tidak ditagih adalah skenario simulasi, bukan bukti layanan aktif.</p>
        <form class="identity-form admin-editor" @submit.prevent="preview">
            <div class="catalog-pair"><label>Bulan jatuh tempo<input v-model="month" type="month" required :disabled="busy"></label><label>Asumsi tanggal aktivasi<input v-model="activation" type="date" required :disabled="busy"></label></div>
            <div v-for="(hold, i) in holds" :key="i" class="catalog-pair">
                <label>Tidak ditagih mulai<input v-model="hold.start" type="date" required :disabled="busy"></label><label>Sampai (eksklusif)<input v-model="hold.end" type="date" required :disabled="busy"></label>
                <button type="button" class="secondary-button" :disabled="busy" @click="holds.splice(i,1)">Hapus interval</button>
            </div>
            <button type="button" class="secondary-button" :disabled="busy || holds.length >= 100" @click="holds.push({ start: '', end: '' })">Tambah interval isolir/cuti</button>
            <div class="catalog-pair"><label>Diskon<select v-model="discountKind" :disabled="busy"><option value="nominal">Rupiah</option><option value="percent_bps">Basis poin (100 = 1%)</option></select></label><label>Nilai diskon<input v-model.number="discount" type="number" min="0" :max="discountKind === 'nominal' ? 1000000000000 : 10000" step="1" required :disabled="busy"></label></div>
            <button type="submit" :disabled="busy">Hitung simulasi</button>
        </form>
        <p v-if="error" role="alert" class="form-error">{{ error }}</p>
        <dl v-if="result" class="finance-totals">
            <div><dt>Periode</dt><dd>{{ result.period_start }} – {{ result.period_end_exclusive }} (eksklusif)</dd></div>
            <div><dt>Hari ditagih</dt><dd>{{ result.chargeable_days }} / {{ result.period_days }}</dd></div>
            <div><dt>Terbit / jatuh tempo</dt><dd>{{ result.issue_on }} / {{ result.due_on }}</dd></div>
            <div><dt>Awal evaluasi isolir</dt><dd>{{ result.isolation_eligible_on }}</dd></div>
            <div><dt>Diskon</dt><dd>{{ rupiah(result.discount_idr) }}</dd></div>
            <div><dt>Total simulasi</dt><dd>{{ rupiah(result.total_idr) }}</dd></div>
        </dl>
        <p v-if="result">Revisi {{ result.product_revision }}. Mode reaktivasi {{ result.configured_resume_mode }} tersimpan, belum diterapkan ke perhitungan ini. Tidak ada invoice yang dibuat.</p>
    </section>
</template>
