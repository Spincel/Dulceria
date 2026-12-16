<script setup>
import { reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Camera, Check, DollarSign, History, Pencil, Plus, Search, Sparkles, X } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    products: Array,
    categories: Array,
    pricingRules: Object,
    filters: Object,
});

const search = ref(props.filters.search || '');
const categoryId = ref(props.filters.category_id || '');
const selectedPresentations = reactive({});
const scannerOpen = ref(false);

const getSelectedPresentation = (product) => {
    const selectedId = selectedPresentations[product.id];
    return (
        product.presentations.find((p) => p.id === selectedId) ||
        product.presentations.find((p) => p.is_default_sale) ||
        product.presentations[0]
    );
};

let filterTimer = null;
const applyFilters = () => {
    router.get('/products', {
        search: search.value || undefined,
        category_id: categoryId.value || undefined,
    }, { preserveState: true, replace: true });
};

watch(search, () => {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(applyFilters, 300);
});

const onBarcodeDetected = (code) => {
    search.value = code;
    applyFilters();
};

// Lector USB automático: dispara búsqueda al instante sin pulsar ningún botón
useBarcodeScanner((code) => {
    onBarcodeDetected(code);
});

// Modal: Actualizar costo maestro con edición bidireccional Precio <-> Margen %
const costModalProduct = ref(null);
const costForm = useForm({
    base_cost: 0,
    reason: 'Actualización de proveedor / lista',
    presentations: [],
});

const ruleForProduct = (product) => {
    const byCat = props.pricingRules?.by_category || {};
    if (product?.category_id && byCat[product.category_id]) {
        return byCat[product.category_id];
    }
    return props.pricingRules?.global || { margin_public: 28, margin_wholesale: 20, margin_zone: 15, rounding_mode: 'none' };
};

const applyRounding = (val, mode) => {
    if (mode === 'half') return Math.round(val * 2) / 2;
    if (mode === 'integer') return Math.round(val);
    return Number(val.toFixed(2));
};

const openCostModal = (product) => {
    costModalProduct.value = product;
    costForm.base_cost = product.base_cost;
    costForm.reason = 'Actualización centralizada de costo y precios';
    costForm.presentations = product.presentations.map((p) => ({
        id: p.id,
        name: p.name,
        conversion_factor: p.conversion_factor,
        price_public: p.price_public,
        price_wholesale: p.price_wholesale,
        price_zone: p.price_zone,
    }));
};

const presCost = (pres) => Number(costForm.base_cost || 0) * Number(pres.conversion_factor || 1);

const getMargin = (price, pres) => {
    const c = presCost(pres);
    if (c <= 0) return 0;
    return Number((((Number(price || 0) - c) / c) * 100).toFixed(1));
};

const setPriceFromMargin = (pres, field, marginPct) => {
    const c = presCost(pres);
    const rule = ruleForProduct(costModalProduct.value);
    pres[field] = applyRounding(c * (1 + Number(marginPct || 0) / 100), rule.rounding_mode);
};

const applyStandardMargins = () => {
    const rule = ruleForProduct(costModalProduct.value);
    costForm.presentations.forEach((p) => {
        setPriceFromMargin(p, 'price_public', rule.margin_public);
        setPriceFromMargin(p, 'price_wholesale', rule.margin_wholesale);
        setPriceFromMargin(p, 'price_zone', rule.margin_zone);
    });
};

const submitMasterCost = () => {
    costForm.post(`/products/${costModalProduct.value.id}/master-cost`, {
        preserveScroll: true,
        onSuccess: () => {
            costModalProduct.value = null;
        },
    });
};

const money = (value) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value || 0));
</script>

<template>
    <Head title="Catálogo y Costos Centralizados" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Catálogo Único y Costos Centralizados</h1>
                <p class="text-xs text-slate-500">Lector USB automático activo • Presentaciones (Caja / Pieza) y precios por margen</p>
            </div>
        </template>

        <!-- Barra de filtros automáticos con lector USB + ícono discreto de cámara -->
        <section class="flex flex-col sm:flex-row gap-3 items-stretch sm:items-center justify-between bg-white p-4 rounded-2xl border border-slate-200">
            <div class="flex flex-1 flex-wrap gap-2">
                <div class="relative flex-1 min-w-[230px]">
                    <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Filtrar automático por nombre, SKU, marca o lector USB..."
                        class="w-full rounded-xl border border-slate-300 pl-9 pr-14 py-2 text-sm focus:border-violet-500 focus:outline-none"
                    />
                    <button
                        v-if="search"
                        type="button"
                        class="absolute right-8 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                        @click="search = ''"
                    >
                        <X class="h-3.5 w-3.5" />
                    </button>
                    <button
                        type="button"
                        title="Escanear con cámara"
                        class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-600"
                        @click="scannerOpen = true"
                    >
                        <Camera class="h-4 w-4" />
                    </button>
                </div>
                <select
                    v-model="categoryId"
                    class="rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white"
                    @change="applyFilters"
                >
                    <option value="">Todas las categorías</option>
                    <option v-for="cat in props.categories" :key="cat.id" :value="cat.id">
                        {{ cat.name }}
                    </option>
                </select>
            </div>

            <Link
                href="/products/create"
                class="inline-flex items-center justify-center gap-2 rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700"
            >
                <Plus class="h-4 w-4" />
                Nuevo Producto
            </Link>
        </section>

        <!-- Mensaje cuando no se encuentra código escaneado -->
        <section
            v-if="!props.products.length"
            class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center space-y-3"
        >
            <p class="text-sm font-medium text-slate-700">
                No se encontraron productos con "{{ search || 'los filtros actuales' }}".
            </p>
            <Link
                :href="search ? `/products/create?code=${encodeURIComponent(search)}` : '/products/create'"
                class="inline-flex items-center gap-2 rounded-xl bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700"
            >
                <Plus class="h-4 w-4" />
                {{ search ? `Dar de alta producto con código "${search}"` : 'Dar de alta nuevo producto' }}
            </Link>
        </section>

        <!-- Tarjetas de productos -->
        <section class="grid gap-4 lg:grid-cols-2">
            <article
                v-for="product in props.products"
                :key="product.id"
                class="rounded-2xl border border-slate-200 bg-white p-5 flex flex-col justify-between gap-4"
            >
                <div>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-mono font-semibold text-slate-600">
                                    {{ product.sku }}
                                </span>
                                <span v-if="product.category_name" class="text-xs text-violet-700 font-medium">
                                    {{ product.category_name }}
                                </span>
                            </div>
                            <h2 class="mt-1 text-base font-bold text-slate-900">{{ product.name }}</h2>
                            <p class="text-xs text-slate-500">
                                Unidad base: <strong class="text-slate-700">{{ product.base_unit_name }}</strong>
                                • Costo base: <strong class="text-slate-900">{{ money(product.base_cost) }}</strong>
                            </p>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            <Link
                                :href="`/products/${product.id}/edit`"
                                class="inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                <Pencil class="h-3.5 w-3.5" />
                                Editar
                            </Link>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-xl bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100"
                                @click="openCostModal(product)"
                            >
                                <DollarSign class="h-3.5 w-3.5" />
                                Costo
                            </button>
                        </div>
                    </div>

                    <!-- Selector de presentación -->
                    <div class="mt-4">
                        <p class="text-xs font-semibold text-slate-500 mb-2">Presentación:</p>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="pres in product.presentations"
                                :key="pres.id"
                                type="button"
                                class="inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-xs font-bold transition"
                                :class="getSelectedPresentation(product)?.id === pres.id
                                    ? 'border-rose-500 bg-rose-50 text-slate-900'
                                    : 'border-slate-300 bg-white text-slate-700 hover:border-slate-400'"
                                @click="selectedPresentations[product.id] = pres.id"
                            >
                                <span>{{ pres.name }}</span>
                                <span
                                    v-if="getSelectedPresentation(product)?.id === pres.id"
                                    class="flex h-4 w-4 items-center justify-center rounded-full bg-rose-500 text-white"
                                >
                                    <Check class="h-3 w-3" />
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Detalle de la presentación seleccionada -->
                    <div
                        v-if="getSelectedPresentation(product)"
                        class="mt-3 rounded-xl bg-slate-50 border border-slate-200/80 p-3 space-y-2 text-xs"
                    >
                        <div class="flex justify-between text-[11px] text-slate-500 border-b border-slate-200/70 pb-1.5">
                            <span>Código: <strong class="font-mono text-slate-700">{{ getSelectedPresentation(product).barcode || 'Sin código' }}</strong></span>
                            <span>Factor: <strong>{{ getSelectedPresentation(product).conversion_factor }}x</strong></span>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            <div>
                                <p class="text-slate-500">Costo</p>
                                <p class="font-bold text-slate-900">{{ money(getSelectedPresentation(product).calculated_cost) }}</p>
                            </div>
                            <div>
                                <p class="text-slate-500">Público</p>
                                <p class="font-bold text-violet-700">{{ money(getSelectedPresentation(product).price_public) }}</p>
                            </div>
                            <div>
                                <p class="text-slate-500">Mayoreo</p>
                                <p class="font-bold text-slate-900">{{ money(getSelectedPresentation(product).price_wholesale) }}</p>
                            </div>
                            <div>
                                <p class="text-slate-500">Vendedor Zona</p>
                                <p class="font-bold text-emerald-700">{{ money(getSelectedPresentation(product).price_zone) }}</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Existencias por sucursal -->
                <div class="border-t border-slate-100 pt-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <span class="text-slate-500">Stock total: </span>
                        <strong class="text-slate-900">{{ product.total_breakdown }}</strong>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="loc in product.stocks_by_location"
                            :key="loc.location_name"
                            class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] text-slate-700"
                        >
                            {{ loc.location_name }}: <strong>{{ loc.quantity_on_hand }}</strong>
                        </span>
                    </div>
                </div>
            </article>
        </section>

        <!-- Modal: Actualizar Costo Maestro (Precio $ o Margen %) -->
        <div v-if="costModalProduct" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-3xl rounded-2xl bg-white p-6 shadow-xl space-y-4 max-h-[90vh] overflow-y-auto">
                <div class="flex items-start justify-between">
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">Actualizar Costo y Precios en Todo el Sistema</h3>
                        <p class="text-xs text-slate-500">{{ costModalProduct.name }} ({{ costModalProduct.base_unit_name }})</p>
                    </div>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="costModalProduct = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-4" @submit.prevent="submitMasterCost">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">
                                Nuevo costo por unidad base ({{ costModalProduct.base_unit_name }})
                            </label>
                            <input
                                v-model.number="costForm.base_cost"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Motivo del cambio</label>
                            <input
                                v-model="costForm.reason"
                                type="text"
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 bg-violet-50 rounded-xl px-3.5 py-2.5">
                        <span class="text-xs text-violet-900">
                            Regla estándar aplicable: <strong>{{ ruleForProduct(costModalProduct).margin_public }}%</strong> Púb /
                            <strong>{{ ruleForProduct(costModalProduct).margin_wholesale }}%</strong> May /
                            <strong>{{ ruleForProduct(costModalProduct).margin_zone }}%</strong> Zona
                        </span>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700"
                            @click="applyStandardMargins"
                        >
                            <Sparkles class="h-3.5 w-3.5" />
                            Aplicar Margen Estándar
                        </button>
                    </div>

                    <div class="space-y-3">
                        <div
                            v-for="pres in costForm.presentations"
                            :key="pres.id"
                            class="rounded-xl border border-slate-200 p-3 space-y-2.5"
                        >
                            <div class="flex items-center justify-between text-xs">
                                <strong class="text-slate-900">{{ pres.name }} (Factor {{ pres.conversion_factor }}x)</strong>
                                <span class="text-slate-500">
                                    Costo calculado: <strong class="text-slate-900">{{ money(presCost(pres)) }}</strong>
                                </span>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-3">
                                <div class="rounded-lg bg-slate-50 p-2 space-y-1">
                                    <span class="block text-[11px] font-semibold text-violet-700">Público</span>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        <input v-model.number="pres.price_public" type="number" step="0.01" min="0" placeholder="$" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                        <input :value="getMargin(pres.price_public, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_public', $event.target.value)" />
                                    </div>
                                </div>
                                <div class="rounded-lg bg-slate-50 p-2 space-y-1">
                                    <span class="block text-[11px] font-semibold text-slate-700">Mayoreo</span>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        <input v-model.number="pres.price_wholesale" type="number" step="0.01" min="0" placeholder="$" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                        <input :value="getMargin(pres.price_wholesale, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_wholesale', $event.target.value)" />
                                    </div>
                                </div>
                                <div class="rounded-lg bg-slate-50 p-2 space-y-1">
                                    <span class="block text-[11px] font-semibold text-emerald-700">Vendedor Zona</span>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        <input v-model.number="pres.price_zone" type="number" step="0.01" min="0" placeholder="$" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                        <input :value="getMargin(pres.price_zone, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_zone', $event.target.value)" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div v-if="costModalProduct.cost_histories?.length" class="border-t border-slate-200 pt-3">
                        <p class="text-xs font-semibold text-slate-600 flex items-center gap-1.5 mb-2">
                            <History class="h-3.5 w-3.5" /> Historial reciente de costos y precios
                        </p>
                        <div class="space-y-1 text-xs text-slate-500">
                            <div v-for="h in costModalProduct.cost_histories" :key="h.id" class="flex justify-between">
                                <span>{{ h.created_at }} — {{ h.reason }}</span>
                                <span>{{ money(h.old_base_cost) }} → <strong class="text-slate-800">{{ money(h.new_base_cost) }}</strong></span>
                            </div>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-sm" @click="costModalProduct = null">
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="costForm.processing"
                            class="rounded-xl bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700"
                        >
                            Guardar y Aplicar en Todas las Sucursales
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <BarcodeScannerModal
            :open="scannerOpen"
            title="Escanear código con cámara"
            @close="scannerOpen = false"
            @detected="onBarcodeDetected"
        />
    </AppLayout>
</template>
