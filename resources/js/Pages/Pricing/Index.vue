<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, Percent, RotateCcw, Save, Sparkles } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    globalRule: Object,
    categories: Array,
    products: Array,
});

const globalForm = useForm({
    scope: 'global',
    margin_public: props.globalRule.margin_public,
    margin_wholesale: props.globalRule.margin_wholesale,
    margin_zone: props.globalRule.margin_zone,
    rounding_mode: props.globalRule.rounding_mode || 'none',
});

const saveGlobalRule = () => {
    globalForm.post('/pricing-rules', { preserveScroll: true });
};

const categoryDrafts = reactive(
    Object.fromEntries(
        props.categories.map((c) => [
            c.id,
            {
                margin_public: c.margin_public,
                margin_wholesale: c.margin_wholesale,
                margin_zone: c.margin_zone,
                rounding_mode: c.rounding_mode || 'none',
            },
        ])
    )
);

const saveCategoryRule = (catId) => {
    router.post(
        '/pricing-rules',
        {
            scope: 'category',
            category_id: catId,
            ...categoryDrafts[catId],
        },
        { preserveScroll: true }
    );
};

const resetCategoryRule = (catId) => {
    router.delete(`/pricing-rules/category/${catId}`, { preserveScroll: true });
};

const applyGlobalToAllProducts = () => {
    router.post(
        '/pricing-rules/apply-bulk',
        {
            target: 'all',
            margin_public: globalForm.margin_public,
            margin_wholesale: globalForm.margin_wholesale,
            margin_zone: globalForm.margin_zone,
            rounding_mode: globalForm.rounding_mode,
        },
        { preserveScroll: true }
    );
};

const applyCategoryMargins = (catId) => {
    router.post(
        '/pricing-rules/apply-bulk',
        {
            target: 'category',
            category_id: catId,
            ...categoryDrafts[catId],
        },
        { preserveScroll: true }
    );
};

// Aplicación selectiva a ciertos productos
const productSearch = ref('');
const selectedProductIds = ref([]);
const selectiveForm = useForm({
    target: 'selected',
    product_ids: [],
    margin_public: props.globalRule.margin_public,
    margin_wholesale: props.globalRule.margin_wholesale,
    margin_zone: props.globalRule.margin_zone,
    rounding_mode: props.globalRule.rounding_mode || 'none',
});

const filteredProducts = computed(() => {
    const q = productSearch.value.trim().toLowerCase();
    if (!q) return props.products;
    return props.products.filter(
        (p) =>
            p.name.toLowerCase().includes(q) ||
            p.sku.toLowerCase().includes(q) ||
            p.category_name.toLowerCase().includes(q)
    );
});

const toggleSelectAllFiltered = () => {
    const ids = filteredProducts.value.map((p) => p.id);
    const allSelected = ids.every((id) => selectedProductIds.value.includes(id));
    if (allSelected) {
        selectedProductIds.value = selectedProductIds.value.filter((id) => !ids.includes(id));
    } else {
        selectedProductIds.value = Array.from(new Set([...selectedProductIds.value, ...ids]));
    }
};

const applySelective = () => {
    selectiveForm.product_ids = selectedProductIds.value;
    selectiveForm.post('/pricing-rules/apply-bulk', {
        preserveScroll: true,
    });
};
</script>

<template>
    <Head title="Estandarización de Márgenes" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Estandarización de Márgenes de Ganancia</h1>
                <p class="text-xs text-slate-500">Define porcentajes estándar globales, por categoría o aplícalos a productos específicos</p>
            </div>
        </template>

        <!-- Regla Global -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Percent class="h-4 w-4 text-violet-600" />
                        1. Margen Estándar Global (aplica por defecto a todos los productos)
                    </h2>
                    <p class="text-xs text-slate-500">Se usa como base en altas nuevas y al actualizar costos</p>
                </div>

                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                    @click="applyGlobalToAllProducts"
                >
                    <Sparkles class="h-3.5 w-3.5" />
                    Recalcular TODOS los Productos Ahora
                </button>
            </div>

            <form class="grid gap-3 sm:grid-cols-5 items-end" @submit.prevent="saveGlobalRule">
                <div>
                    <label class="block text-xs font-semibold text-violet-700 mb-1">Margen Público (%)</label>
                    <input v-model.number="globalForm.margin_public" type="number" step="0.1" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Margen Mayoreo (%)</label>
                    <input v-model.number="globalForm.margin_wholesale" type="number" step="0.1" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-emerald-700 mb-1">Margen Zona (%)</label>
                    <input v-model.number="globalForm.margin_zone" type="number" step="0.1" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Redondeo de Precios</label>
                    <select v-model="globalForm.rounding_mode" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                        <option value="none">Exacto (centavos)</option>
                        <option value="half">A $0.50</option>
                        <option value="integer">Al peso entero ($1)</option>
                    </select>
                </div>
                <button type="submit" :disabled="globalForm.processing" class="inline-flex items-center justify-center gap-1.5 rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700">
                    <Save class="h-4 w-4" />
                    Guardar Global
                </button>
            </form>
        </section>

        <!-- Reglas por Categoría -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div>
                <h2 class="text-sm font-bold text-slate-900">2. Márgenes Estándar por Categoría (para ciertos grupos de productos)</h2>
                <p class="text-xs text-slate-500">Si una categoría tiene margen distinto (ej. Chocolates vs Botanas), configúrala aquí</p>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead>
                        <tr class="border-b border-slate-200 text-left text-slate-500">
                            <th class="pb-2 font-semibold">Categoría</th>
                            <th class="pb-2 font-semibold">Estado</th>
                            <th class="pb-2 font-semibold">Público %</th>
                            <th class="pb-2 font-semibold">Mayoreo %</th>
                            <th class="pb-2 font-semibold">Zona %</th>
                            <th class="pb-2 font-semibold">Redondeo</th>
                            <th class="pb-2 font-semibold text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="cat in props.categories" :key="cat.id">
                            <td class="py-2.5 font-semibold text-slate-900">
                                {{ cat.name }}
                                <span class="block text-[11px] font-normal text-slate-500">{{ cat.products_count }} productos</span>
                            </td>
                            <td class="py-2.5">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                    :class="cat.has_custom_rule ? 'bg-violet-50 text-violet-700' : 'bg-slate-100 text-slate-600'"
                                >
                                    {{ cat.has_custom_rule ? 'Personalizada' : 'Hereda Global' }}
                                </span>
                            </td>
                            <td class="py-2.5 pr-2">
                                <input v-model.number="categoryDrafts[cat.id].margin_public" type="number" step="0.1" min="0" class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-xs font-semibold" />
                            </td>
                            <td class="py-2.5 pr-2">
                                <input v-model.number="categoryDrafts[cat.id].margin_wholesale" type="number" step="0.1" min="0" class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-xs font-semibold" />
                            </td>
                            <td class="py-2.5 pr-2">
                                <input v-model.number="categoryDrafts[cat.id].margin_zone" type="number" step="0.1" min="0" class="w-20 rounded-lg border border-slate-300 px-2 py-1 text-xs font-semibold" />
                            </td>
                            <td class="py-2.5 pr-2">
                                <select v-model="categoryDrafts[cat.id].rounding_mode" class="rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white">
                                    <option value="none">Exacto</option>
                                    <option value="half">$0.50</option>
                                    <option value="integer">$1.00</option>
                                </select>
                            </td>
                            <td class="py-2.5 text-right whitespace-nowrap space-x-1.5">
                                <button type="button" class="rounded-lg bg-slate-900 px-2.5 py-1 font-semibold text-white hover:bg-slate-800" @click="saveCategoryRule(cat.id)">
                                    Guardar
                                </button>
                                <button type="button" class="rounded-lg bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100" @click="applyCategoryMargins(cat.id)">
                                    Aplicar
                                </button>
                                <button v-if="cat.has_custom_rule" type="button" title="Volver a heredar global" class="rounded-lg border border-slate-200 p-1 text-slate-500 hover:text-slate-800" @click="resetCategoryRule(cat.id)">
                                    <RotateCcw class="h-3.5 w-3.5 inline" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Aplicación selectiva a ciertos productos -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-slate-900">3. Aplicar Margen a Productos Específicos</h2>
                    <p class="text-xs text-slate-500">Marca ciertos productos y aplícales un porcentaje personalizado en 1 clic</p>
                </div>
                <input
                    v-model="productSearch"
                    type="text"
                    placeholder="Filtrar productos..."
                    class="rounded-xl border border-slate-300 px-3 py-1.5 text-xs min-w-[220px]"
                />
            </div>

            <div class="grid gap-3 sm:grid-cols-5 items-end bg-slate-50 p-3.5 rounded-xl">
                <div>
                    <label class="block text-[11px] font-semibold text-violet-700 mb-1">Público (%)</label>
                    <input v-model.number="selectiveForm.margin_public" type="number" step="0.1" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-bold" />
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">Mayoreo (%)</label>
                    <input v-model.number="selectiveForm.margin_wholesale" type="number" step="0.1" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-bold" />
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-emerald-700 mb-1">Zona (%)</label>
                    <input v-model.number="selectiveForm.margin_zone" type="number" step="0.1" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-bold" />
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-700 mb-1">Redondeo</label>
                    <select v-model="selectiveForm.rounding_mode" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs">
                        <option value="none">Exacto</option>
                        <option value="half">$0.50</option>
                        <option value="integer">$1.00</option>
                    </select>
                </div>
                <button
                    type="button"
                    :disabled="!selectedProductIds.length || selectiveForm.processing"
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl bg-violet-600 px-3 py-2 text-xs font-semibold text-white hover:bg-violet-700 disabled:opacity-50"
                    @click="applySelective"
                >
                    <CheckCircle2 class="h-4 w-4" />
                    Aplicar a ({{ selectedProductIds.length }})
                </button>
            </div>

            <div class="max-h-72 overflow-y-auto border border-slate-200 rounded-xl divide-y divide-slate-100 text-xs">
                <div class="px-3 py-2 bg-slate-50 flex items-center justify-between font-semibold text-slate-600 sticky top-0">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" class="rounded border-slate-300 text-violet-600" @change="toggleSelectAllFiltered" />
                        Seleccionar todos los visibles ({{ filteredProducts.length }})
                    </label>
                    <span>Costo base</span>
                </div>
                <label
                    v-for="p in filteredProducts"
                    :key="p.id"
                    class="px-3 py-2 flex items-center justify-between hover:bg-slate-50 cursor-pointer"
                >
                    <span class="flex items-center gap-2.5">
                        <input
                            v-model="selectedProductIds"
                            :value="p.id"
                            type="checkbox"
                            class="rounded border-slate-300 text-violet-600"
                        />
                        <span class="font-mono text-slate-500">{{ p.sku }}</span>
                        <span class="font-semibold text-slate-900">{{ p.name }}</span>
                        <span class="text-slate-400">({{ p.category_name }})</span>
                    </span>
                    <span class="font-semibold text-slate-700">${{ p.base_cost.toFixed(2) }}</span>
                </label>
            </div>
        </section>
    </AppLayout>
</template>
