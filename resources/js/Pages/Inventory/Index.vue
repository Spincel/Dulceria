<script setup>
import { ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Boxes, ClipboardList, Clock, Search, SlidersHorizontal, X } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    stocks: Array,
    movements: Array,
    batches: Array,
    locations: Array,
    products: Array,
    filters: Object,
});

const activeTab = ref('stocks');
const locationId = ref(props.filters.location_id || '');
const search = ref(props.filters.search || '');
let filterTimer = null;

const applyFilters = () => {
    router.get('/inventory', {
        location_id: locationId.value || undefined,
        search: search.value || undefined,
    }, { preserveState: true, replace: true });
};

watch(search, () => {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(applyFilters, 300);
});

const firstProduct = props.products[0];
const firstPres = firstProduct?.presentations[0];

const adjustForm = useForm({
    location_id: props.locations[0]?.id || '',
    product_id: firstProduct?.id || '',
    presentation_id: firstPres?.id || '',
    direction: 'in',
    quantity: 1,
    notes: '',
});

const getProduct = (id) => props.products.find((p) => p.id === Number(id));
const onAdjustProductChange = () => {
    const p = getProduct(adjustForm.product_id);
    if (p?.presentations[0]) {
        adjustForm.presentation_id = p.presentations[0].id;
    }
};

const submitAdjust = () => {
    adjustForm.post('/inventory/adjust', {
        onSuccess: () => {
            adjustForm.notes = '';
            adjustForm.quantity = 1;
        },
    });
};

const money = (value) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value || 0));
</script>

<template>
    <Head title="Existencias y Kardex" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Existencias en Tiempo Real y Kardex</h1>
                <p class="text-xs text-slate-500">Consulta por sucursal/almacén en cajas y piezas, lotes y trazabilidad completa</p>
            </div>
        </template>

        <!-- Filtros + Tabs -->
        <section class="bg-white rounded-2xl border border-slate-200 p-4 space-y-4">
            <div class="flex flex-wrap gap-2">
                <select v-model="locationId" class="rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white" @change="applyFilters">
                    <option value="">Todas las ubicaciones</option>
                    <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                </select>
                <div class="relative flex-1 min-w-[220px]">
                    <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Filtrar automático por producto o SKU..."
                        class="w-full rounded-xl border border-slate-300 pl-9 pr-8 py-2 text-sm"
                    />
                    <button v-if="search" type="button" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600" @click="search = ''">
                        <X class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap gap-2 border-t border-slate-100 pt-3">
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="activeTab === 'stocks' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'stocks'"
                >
                    <Boxes class="h-3.5 w-3.5" /> Existencias ({{ props.stocks.length }})
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="activeTab === 'kardex' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'kardex'"
                >
                    <ClipboardList class="h-3.5 w-3.5" /> Kardex ({{ props.movements.length }})
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="activeTab === 'batches' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'batches'"
                >
                    <Clock class="h-3.5 w-3.5" /> Lotes y Caducidades
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="activeTab === 'adjust' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'adjust'"
                >
                    <SlidersHorizontal class="h-3.5 w-3.5" /> Ajuste Rápido
                </button>
            </div>
        </section>

        <!-- Existencias -->
        <section v-if="activeTab === 'stocks'" class="rounded-2xl border border-slate-200 bg-white p-5 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-left text-slate-500">
                        <th class="pb-2.5 font-semibold">Ubicación</th>
                        <th class="pb-2.5 font-semibold">SKU</th>
                        <th class="pb-2.5 font-semibold">Producto</th>
                        <th class="pb-2.5 font-semibold">Desglose (Cajas + Piezas)</th>
                        <th class="pb-2.5 font-semibold text-right">Físico (Base)</th>
                        <th class="pb-2.5 font-semibold text-right">Apartado</th>
                        <th class="pb-2.5 font-semibold text-right">Disponible</th>
                        <th class="pb-2.5 font-semibold text-right">Valuación</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="s in props.stocks" :key="s.id" class="hover:bg-slate-50">
                        <td class="py-2.5 font-medium text-slate-800">{{ s.location_name }}</td>
                        <td class="py-2.5 font-mono text-slate-500">{{ s.sku }}</td>
                        <td class="py-2.5 font-semibold text-slate-900">{{ s.product_name }}</td>
                        <td class="py-2.5 text-violet-700 font-semibold">{{ s.breakdown }}</td>
                        <td class="py-2.5 text-right font-medium">{{ s.quantity_on_hand }}</td>
                        <td class="py-2.5 text-right text-amber-700">{{ s.quantity_reserved }}</td>
                        <td class="py-2.5 text-right font-bold text-emerald-700">{{ s.available_quantity }}</td>
                        <td class="py-2.5 text-right font-medium">{{ money(s.valuation) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Kardex -->
        <section v-if="activeTab === 'kardex'" class="rounded-2xl border border-slate-200 bg-white p-5 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-left text-slate-500">
                        <th class="pb-2.5 font-semibold">Fecha</th>
                        <th class="pb-2.5 font-semibold">Ubicación</th>
                        <th class="pb-2.5 font-semibold">Producto</th>
                        <th class="pb-2.5 font-semibold">Movimiento</th>
                        <th class="pb-2.5 font-semibold text-right">Cantidad</th>
                        <th class="pb-2.5 font-semibold text-right">Saldo Base</th>
                        <th class="pb-2.5 font-semibold">Notas</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="m in props.movements" :key="m.id" class="hover:bg-slate-50">
                        <td class="py-2.5 text-slate-500 whitespace-nowrap">{{ m.created_at }}</td>
                        <td class="py-2.5 text-slate-700">{{ m.location_name }}</td>
                        <td class="py-2.5 font-semibold text-slate-900">{{ m.product_name }}</td>
                        <td class="py-2.5 font-mono text-slate-600">{{ m.movement_type }}</td>
                        <td class="py-2.5 text-right font-semibold" :class="m.base_qty_delta >= 0 ? 'text-emerald-700' : 'text-rose-700'">
                            {{ m.base_qty_delta >= 0 ? '+' : '-' }}{{ m.presentation_qty }} × {{ m.presentation_name }}
                        </td>
                        <td class="py-2.5 text-right font-bold text-slate-900">{{ m.balance_after }}</td>
                        <td class="py-2.5 text-slate-500">{{ m.notes }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Lotes -->
        <section v-if="activeTab === 'batches'" class="rounded-2xl border border-slate-200 bg-white p-5 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead>
                    <tr class="border-b border-slate-200 text-left text-slate-500">
                        <th class="pb-2.5 font-semibold">Ubicación</th>
                        <th class="pb-2.5 font-semibold">Producto</th>
                        <th class="pb-2.5 font-semibold">Lote</th>
                        <th class="pb-2.5 font-semibold">Caducidad</th>
                        <th class="pb-2.5 font-semibold text-right">Cantidad Restante</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="b in props.batches" :key="b.id">
                        <td class="py-2.5">{{ b.location_name }}</td>
                        <td class="py-2.5 font-semibold text-slate-900">{{ b.product_name }}</td>
                        <td class="py-2.5 font-mono">{{ b.batch_code }}</td>
                        <td class="py-2.5">{{ b.expires_at || 'N/A' }}</td>
                        <td class="py-2.5 text-right font-bold">{{ b.quantity_remaining }} {{ b.base_unit_name }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Ajuste rápido -->
        <section v-if="activeTab === 'adjust'" class="rounded-2xl border border-slate-200 bg-white p-5 max-w-2xl">
            <h2 class="text-sm font-bold text-slate-900 mb-3">Ajuste Manual de Inventario (Conteo físico / Merma)</h2>
            <form class="space-y-3" @submit.prevent="submitAdjust">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Ubicación</label>
                        <select v-model="adjustForm.location_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Tipo de ajuste</label>
                        <select v-model="adjustForm.direction" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="in">Entrada (+)</option>
                            <option value="out">Salida / Merma (-)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Producto</label>
                        <select v-model="adjustForm.product_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white" @change="onAdjustProductChange">
                            <option v-for="p in props.products" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Presentación</label>
                        <select v-model="adjustForm.presentation_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option v-for="pr in getProduct(adjustForm.product_id)?.presentations || []" :key="pr.id" :value="pr.id">
                                {{ pr.name }} ({{ pr.conversion_factor }}x)
                            </option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Cantidad</label>
                        <input v-model.number="adjustForm.quantity" type="number" min="1" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Motivo obligatorio</label>
                        <input v-model="adjustForm.notes" type="text" required placeholder="Ej. Conteo físico / Caja dañada" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                </div>
                <button type="submit" :disabled="adjustForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700">
                    Aplicar Ajuste
                </button>
            </form>
        </section>
    </AppLayout>
</template>
