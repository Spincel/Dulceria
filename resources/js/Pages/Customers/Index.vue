<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Building2,
    CheckCircle2,
    ChevronDown,
    Edit3,
    ExternalLink,
    Flame,
    Lock,
    MapPin,
    Phone,
    Plus,
    Search,
    User,
    Users,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import LocationPickerMap from '../../Components/LocationPickerMap.vue';

const props = defineProps({
    customers: Array,
    zones: Array,
    warehouse: Object,
    filters: Object,
});

const search = ref(props.filters.search || '');
const zoneId = ref(props.filters.zone_id || '');
const editingCustomerId = ref(null);
const showCreditAdmin = ref(false);
let filterTimer = null;

const applyFilters = () => {
    router.get('/customers', {
        search: search.value || undefined,
        zone_id: zoneId.value || undefined,
    }, { preserveState: true, replace: true });
};

watch(search, () => {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(applyFilters, 300);
});

const zoneForm = useForm({
    name: '',
    code: '',
    description: '',
});

const customerForm = useForm({
    zone_id: '',
    name: '',
    business_type: 'Dulcería menor',
    contact_name: '',
    phone: '',
    rfc: '',
    address: '',
    latitude: null,
    longitude: null,
    price_tier: 'zone',
    credit_limit: 0,
    notes: '',
});

const resetCustomerForm = () => {
    editingCustomerId.value = null;
    showCreditAdmin.value = false;
    customerForm.reset();
    customerForm.zone_id = '';
    customerForm.business_type = 'Dulcería menor';
    customerForm.price_tier = 'zone';
    customerForm.credit_limit = 0;
    customerForm.latitude = null;
    customerForm.longitude = null;
};

const startEditCustomer = (c) => {
    editingCustomerId.value = c.id;
    customerForm.zone_id = c.zone_id || '';
    customerForm.name = c.name || '';
    customerForm.business_type = c.business_type || 'Dulcería menor';
    customerForm.contact_name = c.contact_name || '';
    customerForm.phone = c.phone || '';
    customerForm.rfc = c.rfc || '';
    customerForm.address = c.address || '';
    customerForm.latitude = c.latitude !== null && c.latitude !== undefined ? Number(c.latitude) : null;
    customerForm.longitude = c.longitude !== null && c.longitude !== undefined ? Number(c.longitude) : null;
    customerForm.price_tier = c.price_tier || 'zone';
    customerForm.credit_limit = Number(c.credit_limit || 0);
    customerForm.notes = c.notes || '';
    showCreditAdmin.value = Number(c.credit_limit || 0) > 0;
    window.scrollTo({ top: 0, behavior: 'smooth' });
};

const submitZone = () => {
    zoneForm.post('/zones', {
        onSuccess: () => zoneForm.reset(),
    });
};

const submitCustomer = () => {
    if (editingCustomerId.value) {
        customerForm.put(`/customers/${editingCustomerId.value}`, {
            preserveScroll: true,
            onSuccess: () => resetCustomerForm(),
        });
    } else {
        customerForm.post('/customers', {
            preserveScroll: true,
            onSuccess: () => resetCustomerForm(),
        });
    }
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
    <Head title="Clientes, Zonas y Mapa" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Cartera de Clientes, Zonas y Ubicación en Mapa</h1>
                <p class="text-xs text-slate-500">Registro de establecimientos con ubicación exacta, responsable, teléfono, RFC opcional y clasificación por zona</p>
            </div>
        </template>

        <div class="grid gap-6 lg:grid-cols-12 items-start">
            <!-- Columna izquierda: Registro/Edición de Cliente con Mapa y Zonas -->
            <div class="lg:col-span-5 space-y-5">
                <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                            <Building2 class="h-4 w-4 text-violet-600" />
                            {{ editingCustomerId ? 'Editar Establecimiento y Pin' : 'Registrar Nuevo Cliente / Establecimiento' }}
                        </h2>
                        <button
                            v-if="editingCustomerId"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2 py-1 text-[11px] font-semibold text-slate-600 hover:bg-slate-50"
                            @click="resetCustomerForm"
                        >
                            <X class="h-3 w-3" /> Cancelar edición
                        </button>
                    </div>

                    <form class="space-y-3" @submit.prevent="submitCustomer">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Nombre del establecimiento / tienda *</label>
                            <input
                                v-model="customerForm.name"
                                type="text"
                                required
                                placeholder="Ej. Dulcería La Piñata Feliz"
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                            />
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Nombre del responsable *</label>
                                <input
                                    v-model="customerForm.contact_name"
                                    type="text"
                                    required
                                    placeholder="Dueño o encargado"
                                    class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                                />
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Teléfono / WhatsApp</label>
                                <input
                                    v-model="customerForm.phone"
                                    type="text"
                                    placeholder="10 dígitos"
                                    class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                                />
                            </div>
                        </div>

                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Zona / Ruta</label>
                                <select v-model="customerForm.zone_id" class="w-full rounded-xl border border-slate-300 px-2.5 py-2 text-xs bg-white">
                                    <option value="">Sin zona asignada</option>
                                    <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-700 mb-1">Giro</label>
                                <input
                                    v-model="customerForm.business_type"
                                    type="text"
                                    placeholder="Tiendita / Dulcería"
                                    class="w-full rounded-xl border border-slate-300 px-2.5 py-2 text-xs"
                                />
                            </div>
                            <div class="col-span-2 sm:col-span-1">
                                <label class="block text-[11px] font-semibold text-slate-700 mb-1">RFC (opcional)</label>
                                <input
                                    v-model="customerForm.rfc"
                                    type="text"
                                    maxlength="20"
                                    placeholder="Solo si factura"
                                    class="w-full rounded-xl border border-slate-300 px-2.5 py-2 text-xs uppercase font-mono"
                                />
                            </div>
                        </div>

                        <div>
                            <label class="block text-[11px] font-semibold text-slate-700 mb-1">Dirección / Calle / Lugar (sugerencias tipo Maps)</label>
                            <input
                                v-model="customerForm.address"
                                type="text"
                                placeholder="Escribe calle, colonia o negocio y elige de las sugerencias..."
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                            />
                        </div>

                        <!-- Mapa interactivo de ubicación -->
                        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                            <LocationPickerMap
                                v-model:latitude="customerForm.latitude"
                                v-model:longitude="customerForm.longitude"
                                v-model:address="customerForm.address"
                                :warehouse="props.warehouse"
                                height="240px"
                            />
                        </div>

                        <!-- Bloque administrativo de crédito (para gerencia / etapa usuarios) -->
                        <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 space-y-2">
                            <button
                                type="button"
                                class="w-full flex items-center justify-between text-[11px] font-semibold text-slate-700"
                                @click="showCreditAdmin = !showCreditAdmin"
                            >
                                <span class="flex items-center gap-1.5">
                                    <Lock class="h-3.5 w-3.5 text-amber-600" />
                                    Tarifa y Límite de Crédito (Administración / Gerencia)
                                </span>
                                <ChevronDown class="h-3.5 w-3.5 transition-transform" :class="showCreditAdmin ? 'rotate-180' : ''" />
                            </button>

                            <div v-if="showCreditAdmin" class="grid grid-cols-2 gap-2 pt-1 border-t border-slate-200">
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Nivel de precio</label>
                                    <select v-model="customerForm.price_tier" class="w-full rounded-lg border border-slate-300 px-2 py-1.5 text-xs bg-white">
                                        <option value="zone">Precio Zona</option>
                                        <option value="wholesale">Mayoreo</option>
                                        <option value="public">Público</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Límite de crédito ($)</label>
                                    <input
                                        v-model.number="customerForm.credit_limit"
                                        type="number"
                                        min="0"
                                        step="100"
                                        class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-bold bg-white"
                                    />
                                </div>
                                <p class="col-span-2 text-[10px] text-slate-500">
                                    En la etapa de usuarios y permisos, solo gerencia podrá autorizar o modificar el límite de crédito.
                                </p>
                            </div>
                        </div>

                        <button
                            type="submit"
                            :disabled="customerForm.processing"
                            class="w-full inline-flex items-center justify-center gap-1.5 rounded-xl bg-violet-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-violet-700 disabled:opacity-60"
                        >
                            <Plus v-if="!editingCustomerId" class="h-4 w-4" />
                            <CheckCircle2 v-else class="h-4 w-4" />
                            {{ editingCustomerId ? 'Guardar Cambios y Ubicación' : 'Registrar Cliente en Cartera' }}
                        </button>
                    </form>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <MapPin class="h-4 w-4 text-sky-600" />
                        Clasificación por Zonas / Rutas ({{ props.zones.length }})
                    </h2>
                    <p class="text-[11px] text-slate-500">
                        Úsalas como referencia (Norte, Sur, Zona 1, Zona 2...). Todos los vendedores podrán consultar clientes de cualquier zona con aviso si está fuera de su ruta.
                    </p>
                    <div class="space-y-1.5 text-xs">
                        <div v-for="z in props.zones" :key="z.id" class="flex justify-between rounded-lg bg-slate-50 px-3 py-2">
                            <span class="font-semibold text-slate-800">{{ z.name }} ({{ z.code }})</span>
                            <span class="text-slate-500">{{ z.customers_count }} clientes</span>
                        </div>
                    </div>
                    <form class="border-t border-slate-100 pt-3 space-y-2" @submit.prevent="submitZone">
                        <div class="grid grid-cols-3 gap-2">
                            <input v-model="zoneForm.code" type="text" required placeholder="ZN-1" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs font-mono uppercase" />
                            <input v-model="zoneForm.name" type="text" required placeholder="Zona 1 / Poniente" class="col-span-2 rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs" />
                        </div>
                        <button type="submit" :disabled="zoneForm.processing" class="w-full rounded-xl bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800">
                            Agregar Zona / Clasificación
                        </button>
                    </form>
                </section>
            </div>

            <!-- Columna derecha: Lista de clientes -->
            <section class="lg:col-span-7 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Users class="h-4 w-4 text-violet-600" />
                        Clientes Activos ({{ props.customers.length }})
                    </h2>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative">
                            <Search class="h-3.5 w-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                            <input v-model="search" type="text" placeholder="Filtrar cliente, resp., RFC..." class="rounded-xl border border-slate-300 pl-8 pr-7 py-1.5 text-xs" />
                            <button v-if="search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600" @click="search = ''">
                                <X class="h-3 w-3" />
                            </button>
                        </div>
                        <select v-model="zoneId" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs bg-white" @change="applyFilters">
                            <option value="">Todas las zonas</option>
                            <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                        </select>
                        <Link
                            href="/coverage-map"
                            class="inline-flex items-center gap-1 rounded-xl bg-amber-50 border border-amber-200 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                        >
                            <Flame class="h-3.5 w-3.5 text-orange-600" /> Mapa y Calor
                        </Link>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="c in props.customers" :key="c.id" class="rounded-xl border border-slate-200 p-4 space-y-2.5 text-xs flex flex-col justify-between">
                        <div class="space-y-2">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <p class="font-bold text-slate-900 text-sm">{{ c.name }}</p>
                                    <p class="text-slate-500">{{ c.business_type || 'Cliente' }} • {{ c.zone_name }}</p>
                                </div>
                                <span class="rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-bold text-violet-700 shrink-0">
                                    {{ tierLabels[c.price_tier] }}
                                </span>
                            </div>

                            <div class="space-y-1 text-slate-600">
                                <p class="flex items-center gap-1.5">
                                    <User class="h-3.5 w-3.5 text-slate-400 shrink-0" />
                                    <span>Resp.: <strong class="text-slate-800">{{ c.contact_name || 'Sin responsable' }}</strong></span>
                                </p>
                                <p class="flex items-center gap-1.5">
                                    <Phone class="h-3.5 w-3.5 text-slate-400 shrink-0" />
                                    <span>{{ c.phone || 'Sin teléfono' }}</span>
                                    <span v-if="c.rfc" class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-700">
                                        RFC: {{ c.rfc }}
                                    </span>
                                </p>
                                <p class="flex items-start gap-1.5">
                                    <MapPin class="h-3.5 w-3.5 shrink-0 mt-0.5" :class="c.latitude ? 'text-emerald-600' : 'text-amber-500'" />
                                    <span>{{ c.address || 'Sin dirección' }}</span>
                                </p>
                            </div>
                        </div>

                        <div class="space-y-2 pt-2 border-t border-slate-100">
                            <div class="flex justify-between">
                                <span>Saldo: <strong :class="c.current_balance > 0 ? 'text-rose-600' : 'text-emerald-700'">{{ money(c.current_balance) }}</strong></span>
                                <span class="text-slate-500">Crédito: {{ money(c.credit_limit) }}</span>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="c.latitude && c.longitude ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'"
                                >
                                    <MapPin class="h-3 w-3" />
                                    {{ c.latitude && c.longitude ? 'Pin en mapa fijado' : 'Falta fijar pin' }}
                                </span>

                                <div class="flex items-center gap-1.5">
                                    <a
                                        v-if="c.latitude && c.longitude"
                                        :href="`https://www.google.com/maps/search/?api=1&query=${c.latitude},${c.longitude}`"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50"
                                    >
                                        <ExternalLink class="h-3 w-3" /> Mapa
                                    </a>
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-slate-800"
                                        @click="startEditCustomer(c)"
                                    >
                                        <Edit3 class="h-3 w-3" /> Editar
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
