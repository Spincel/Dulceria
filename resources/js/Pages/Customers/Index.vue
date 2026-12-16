<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { MapPin, Plus, Search, Users } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    customers: Array,
    zones: Array,
    filters: Object,
});

const search = ref(props.filters.search || '');
const zoneId = ref(props.filters.zone_id || '');

const applyFilters = () => {
    router.get('/customers', {
        search: search.value || undefined,
        zone_id: zoneId.value || undefined,
    }, { preserveState: true, replace: true });
};

const zoneForm = useForm({
    name: '',
    code: '',
    description: '',
});

const customerForm = useForm({
    zone_id: props.zones[0]?.id || '',
    name: '',
    business_type: 'Dulcería menor',
    contact_name: '',
    phone: '',
    address: '',
    price_tier: 'zone',
    credit_limit: 0,
});

const submitZone = () => {
    zoneForm.post('/zones', {
        onSuccess: () => zoneForm.reset(),
    });
};

const submitCustomer = () => {
    customerForm.post('/customers', {
        onSuccess: () => customerForm.reset('name', 'contact_name', 'phone', 'address'),
    });
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

const tierLabels = {
    zone: 'Precio Zona',
    wholesale: 'Mayoreo',
    public: 'Público',
};
</script>

<template>
    <Head title="Clientes y Zonas" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Cartera de Clientes y Rutas de Zona</h1>
                <p class="text-xs text-slate-500">Dulcerías menores, tienditas, niveles de precio y control de saldo/crédito</p>
            </div>
        </template>

        <div class="grid gap-6 lg:grid-cols-12 items-start">
            <!-- Columna izquierda: Crear Zona y Cliente -->
            <div class="lg:col-span-4 space-y-5">
                <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Plus class="h-4 w-4 text-violet-600" />
                        Nuevo Cliente
                    </h2>
                    <form class="space-y-2.5" @submit.prevent="submitCustomer">
                        <input v-model="customerForm.name" type="text" required placeholder="Nombre del negocio / tienda *" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <div class="grid grid-cols-2 gap-2">
                            <select v-model="customerForm.zone_id" class="rounded-xl border border-slate-300 px-2.5 py-2 text-xs bg-white">
                                <option value="">Sin zona</option>
                                <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                            </select>
                            <select v-model="customerForm.price_tier" class="rounded-xl border border-slate-300 px-2.5 py-2 text-xs bg-white">
                                <option value="zone">Precio Zona</option>
                                <option value="wholesale">Mayoreo</option>
                                <option value="public">Público</option>
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <input v-model="customerForm.business_type" type="text" placeholder="Giro (Tiendita)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                            <input v-model="customerForm.phone" type="text" placeholder="Teléfono" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                        <input v-model="customerForm.contact_name" type="text" placeholder="Persona de contacto" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="customerForm.address" type="text" placeholder="Dirección / Referencia" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Límite de crédito ($)</label>
                            <input v-model.number="customerForm.credit_limit" type="number" min="0" step="100" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-bold" />
                        </div>
                        <button type="submit" :disabled="customerForm.processing" class="w-full rounded-xl bg-violet-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-violet-700">
                            Guardar Cliente
                        </button>
                    </form>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <MapPin class="h-4 w-4 text-sky-600" />
                        Zonas / Rutas ({{ props.zones.length }})
                    </h2>
                    <div class="space-y-1.5 text-xs">
                        <div v-for="z in props.zones" :key="z.id" class="flex justify-between rounded-lg bg-slate-50 px-3 py-2">
                            <span class="font-semibold text-slate-800">{{ z.name }} ({{ z.code }})</span>
                            <span class="text-slate-500">{{ z.customers_count }} clientes</span>
                        </div>
                    </div>
                    <form class="border-t border-slate-100 pt-3 space-y-2" @submit.prevent="submitZone">
                        <div class="grid grid-cols-3 gap-2">
                            <input v-model="zoneForm.code" type="text" required placeholder="ZN-OESTE" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs font-mono" />
                            <input v-model="zoneForm.name" type="text" required placeholder="Zona Oeste" class="col-span-2 rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs" />
                        </div>
                        <button type="submit" :disabled="zoneForm.processing" class="w-full rounded-xl bg-slate-900 px-3 py-2 text-xs font-semibold text-white">
                            Agregar Zona
                        </button>
                    </form>
                </section>
            </div>

            <!-- Columna derecha: Lista de clientes -->
            <section class="lg:col-span-8 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Users class="h-4 w-4 text-violet-600" />
                        Clientes Activos ({{ props.customers.length }})
                    </h2>

                    <form class="flex flex-wrap gap-2" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="h-3.5 w-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                            <input v-model="search" type="text" placeholder="Buscar cliente..." class="rounded-xl border border-slate-300 pl-8 pr-3 py-1.5 text-xs" />
                        </div>
                        <select v-model="zoneId" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs bg-white" @change="applyFilters">
                            <option value="">Todas las zonas</option>
                            <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                        </select>
                        <button type="submit" class="rounded-xl bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white">Buscar</button>
                    </form>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="c in props.customers" :key="c.id" class="rounded-xl border border-slate-200 p-4 space-y-2 text-xs">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <p class="font-bold text-slate-900 text-sm">{{ c.name }}</p>
                                <p class="text-slate-500">{{ c.business_type || 'Cliente' }} • {{ c.zone_name }}</p>
                            </div>
                            <span class="rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-bold text-violet-700">
                                {{ tierLabels[c.price_tier] }}
                            </span>
                        </div>
                        <p class="text-slate-600">{{ c.address || 'Sin dirección' }} • {{ c.phone || 'Sin tel.' }}</p>
                        <div class="flex justify-between pt-2 border-t border-slate-100">
                            <span>Saldo: <strong :class="c.current_balance > 0 ? 'text-rose-600' : 'text-emerald-700'">{{ money(c.current_balance) }}</strong></span>
                            <span class="text-slate-500">Crédito: {{ money(c.credit_limit) }}</span>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
