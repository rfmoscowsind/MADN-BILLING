<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import OrganizationWorkspace from './OrganizationWorkspace.vue';

type Organization = { id: number; name: string; is_owner: boolean; permissions: string[] };
const props = defineProps<{ organizations: Organization[]; accountId: string; disabled: boolean }>();
const selected = ref<number | null>(null);
const available = computed(() => props.organizations.filter(org =>
    org.permissions.some(permission => ['roles.read', 'members.read', 'audit.read', 'customers.read', 'catalog.read', 'billing.read', 'network.read'].includes(permission))
));
const organization = computed(() => available.value.find(org => org.id === selected.value));
watch(available, list => {
    if (!list.some(org => org.id === selected.value)) selected.value = list[0]?.id ?? null;
}, { immediate: true });
</script>

<template>
    <section v-if="available.length" class="admin-section" aria-labelledby="organization-admin-heading">
        <div class="admin-heading">
            <h3 id="organization-admin-heading">Organisasi & pelanggan</h3>
            <label v-if="available.length > 1" class="admin-select">Organisasi
                <select v-model="selected" :disabled="disabled">
                    <option v-for="org in available" :key="org.id" :value="org.id">{{ org.name }}</option>
                </select>
            </label>
            <p v-else>{{ available[0]?.name }}</p>
        </div>
        <OrganizationWorkspace v-if="organization" :key="accountId + ':' + organization.id"
            :organization="organization" :disabled="disabled" />
    </section>
</template>
