<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import OrganizationWorkspace from './OrganizationWorkspace.vue';
import { pendingWrites } from './api';
import type {AccessScope} from './access';

type Organization = { id: number; name: string; is_owner: boolean; permissions: string[]; access_scope?: AccessScope };
const props = defineProps<{ organizations: Organization[]; accountId: string; disabled: boolean }>();
const selected = ref<number | null>(null);
const workspace = ref<{ canLeave: () => boolean } | null>(null);
const available = computed(() => props.organizations.filter(org =>
    org.permissions.some(permission => ['roles.read', 'members.read', 'audit.read', 'customers.read', 'catalog.read', 'billing.read', 'network.read'].includes(permission))
));
const organization = computed(() => available.value.find(org => org.id === selected.value));
function canLeave(): boolean {
    return !props.disabled && pendingWrites.value === 0 && (!organization.value || !!workspace.value?.canLeave());
}
defineExpose({ canLeave });
watch(available, list => {
    if (!list.some(org => org.id === selected.value)) selected.value = list[0]?.id ?? null;
}, { immediate: true });
function chooseOrganization(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const next = Number(select.value);
    select.value = selected.value === null ? '' : String(selected.value);
    if (next === selected.value || !available.value.some(org => org.id === next) || !canLeave()) return;
    selected.value = next;
}
</script>

<template>
    <section v-if="available.length" class="organization-admin" aria-labelledby="organization-admin-heading">
        <div class="organization-context">
            <h3 id="organization-admin-heading">Administrasi</h3>
            <label v-if="available.length > 1" class="admin-select">Organisasi
                <select :value="selected" aria-label="Organisasi" :disabled="disabled || pendingWrites > 0" @change="chooseOrganization">
                    <option v-for="org in available" :key="org.id" :value="org.id">{{ org.name }}</option>
                </select>
            </label>
            <p v-else>{{ available[0]?.name }}</p>
        </div>
        <OrganizationWorkspace v-if="organization" ref="workspace" :key="accountId + ':' + organization.id"
            :organization="organization" :disabled="disabled" />
    </section>
</template>
