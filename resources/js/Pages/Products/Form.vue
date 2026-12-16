<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Calculator, Camera, Check, Info, Layers, Package, Plus, ScanBarcode, Sparkles, Trash2 } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    product: Object,
    categories: Array,
    pricingRules: Object,
    prefillCode: String,
});

const isEditing = computed(() => Boolean(props.product?.id));

const basePackTypes = ['CAJA', 'BOLSA', 'PAQUETE', 'DISPLAY', 'BOTE', 'TIRA', 'CHAROLA', 'COSTAL', 'PIEZA', 'OTRO'];
const outerPackTypes = ['CARTON', 'CAJA', 'BULTO', 'PAQUETE', 'DISPLAY', 'PERSONALIZADO'];

function parseBaseUnit(raw) {
    const text = (raw || '').trim().toUpperCase();
    if (!text) return { type: '', pieces: '', custom: '' };
    if (text === 'PIEZA') return { type: 'PIEZA', pieces: 1, custom: '' };

    const match = text.match(/^([A-ZÁÉÍÓÚÑ]+)\s+CON\s+(\d+)\s+PIEZAS?$/i);
    if (match && basePackTypes.includes(match[1].toUpperCase())) {
        return { type: match[1].toUpperCase(), pieces: Number(match[2]), custom: '' };
    }

    return { type: 'OTRO', pieces: 1, custom: text };
}

function parseOuterPresentation(raw, factor) {
    const text = (raw || '').trim().toUpperCase();
    if (Number(factor) <= 1) {
        return { outerType: 'PERSONALIZADO', manualName: true };
    }
    const match = text.match(/^([A-ZÁÉÍÓÚÑ]+)\s+CON\s+\d+\s+[A-ZÁÉÍÓÚÑ]+$/i);
    if (match && outerPackTypes.includes(match[1].toUpperCase())) {
        return { outerType: match[1].toUpperCase(), manualName: false };
    }
    return { outerType: 'PERSONALIZADO', manualName: true };
}

const initialBase = isEditing.value
    ? parseBaseUnit(props.product?.base_unit_name)
    : { type: '', pieces: '', custom: '' };

const baseUnitType = ref(initialBase.type);
const baseUnitPieces = ref(initialBase.pieces);
const baseUnitCustom = ref(initialBase.custom);

const computedBaseUnitName = computed(() => {
    if (!baseUnitType.value) return '';
    if (baseUnitType.value === 'OTRO') {
        return (baseUnitCustom.value || '').trim().toUpperCase();
    }
    if (baseUnitType.value === 'PIEZA' && (!baseUnitPieces.value || Number(baseUnitPieces.value) <= 1)) {
        return 'PIEZA';
    }
    const pieces = Number(baseUnitPieces.value || 0);
    return pieces > 0 ? `${baseUnitType.value} CON ${pieces} PIEZA` : baseUnitType.value;
});

const baseNounSingular = computed(() => {
    if (!baseUnitType.value) return 'CAJA';
    if (baseUnitType.value === 'OTRO') {
        const firstWord = (baseUnitCustom.value || 'UNIDAD').trim().split(/\s+/)[0];
        return (firstWord || 'UNIDAD').toUpperCase();
    }
    return baseUnitType.value;
});

// Modo de presentaciones: 'single' (1 sola) vs 'multi' (Cartón/Caja + Unidad menor)
const saleMode = ref(
    isEditing.value && (props.product?.presentations?.length || 0) <= 1 ? 'single' : 'multi'
);
if (!isEditing.value) {
    saleMode.value = 'single';
}

const basePresNameEdited = ref(isEditing.value);

const buildInitialPresentations = () => {
    if (props.product?.presentations?.length) {
        return props.product.presentations.map((p) => {
            const parsed = parseOuterPresentation(p.name, p.conversion_factor);
            return {
                ...p,
                outerType: parsed.outerType,
                manualName: parsed.manualName,
            };
        });
    }

    return [
        {
            id: null,
            name: '',
            barcode: props.prefillCode || '',
            conversion_factor: 1,
            price_public: '',
            price_wholesale: '',
            price_zone: '',
            outerType: 'PERSONALIZADO',
            manualName: false,
        },
    ];
};

const form = useForm({
    sku: props.product?.sku || '',
    name: props.product?.name || '',
    brand: props.product?.brand || '',
    category_id: props.product?.category_id || '',
    new_category_name: '',
    base_unit_name: props.product?.base_unit_name || '',
    base_cost: props.product?.base_cost ?? '',
    min_stock_global: props.product?.min_stock_global ?? '',
    track_expiry: props.product?.track_expiry ?? true,
    presentations: buildInitialPresentations(),
});

// Sincronizar nombre automático de presentación mínima y presentaciones mayores
watch([baseUnitType, baseUnitPieces, baseUnitCustom], () => {
    form.base_unit_name = computedBaseUnitName.value;

    if (!basePresNameEdited.value && form.presentations[0]?.conversion_factor === 1) {
        form.presentations[0].name = computedBaseUnitName.value;
    }

    form.presentations.forEach((pres, idx) => {
        if (idx > 0 && pres.conversion_factor > 1 && !pres.manualName && pres.outerType !== 'PERSONALIZADO') {
            pres.name = `${pres.outerType} CON ${pres.conversion_factor} ${baseNounSingular.value}`;
        }
    });
});

const syncOuterPresentationName = (pres) => {
    if (pres.outerType && pres.outerType !== 'PERSONALIZADO') {
        pres.manualName = false;
        const qty = Number(pres.conversion_factor || 0);
        pres.name = qty > 0 ? `${pres.outerType} CON ${qty} ${baseNounSingular.value}` : pres.outerType;
    }
};

const switchSaleMode = (mode) => {
    saleMode.value = mode;
    if (mode === 'single') {
        if (form.presentations.length > 1) {
            form.presentations.splice(1);
        }
    } else if (mode === 'multi' && form.presentations.length === 1) {
        addPresetPresentation('CARTON', 20);
    }
};

// Calculadora rápida: calcular costo mínimo desde el costo de una caja/cartón
const showCostCalc = ref(false);
const calcBoxCost = ref('');
const calcUnitsInBox = ref('');
const applyCalculatedBaseCost = () => {
    const units = Number(calcUnitsInBox.value || 0);
    if (units <= 0) return;
    form.base_cost = Number((Number(calcBoxCost.value || 0) / units).toFixed(2));
    showCostCalc.value = false;
};

// Regla de margen aplicable
const activeMarginRule = computed(() => {
    const catId = form.category_id;
    const byCat = props.pricingRules?.by_category || {};
    if (catId && byCat[catId]) {
        return { ...byCat[catId], source: 'Categoría' };
    }
    return {
        margin_public: props.pricingRules?.global?.margin_public ?? 28,
        margin_wholesale: props.pricingRules?.global?.margin_wholesale ?? 20,
        margin_zone: props.pricingRules?.global?.margin_zone ?? 15,
        rounding_mode: props.pricingRules?.global?.rounding_mode ?? 'none',
        source: 'Global',
    };
});

const applyRounding = (val, mode) => {
    if (mode === 'half') return Math.round(val * 2) / 2;
    if (mode === 'integer') return Math.round(val);
    return Number(val.toFixed(2));
};

const presentationCost = (pres) => Number(form.base_cost || 0) * Number(pres.conversion_factor || 1);

const getMargin = (price, pres) => {
    const cost = presentationCost(pres);
    if (cost <= 0 || price === '' || price === null) return '';
    return Number((((Number(price) - cost) / cost) * 100).toFixed(1));
};

const setPriceFromMargin = (pres, field, marginPct) => {
    const cost = presentationCost(pres);
    if (marginPct === '' || marginPct === null) return;
    pres[field] = applyRounding(cost * (1 + Number(marginPct) / 100), activeMarginRule.value.rounding_mode);
};

const applyStandardMarginsToPresentation = (pres) => {
    const rule = activeMarginRule.value;
    setPriceFromMargin(pres, 'price_public', rule.margin_public);
    setPriceFromMargin(pres, 'price_wholesale', rule.margin_wholesale);
    setPriceFromMargin(pres, 'price_zone', rule.margin_zone);
};

const applyStandardMarginsAll = () => {
    if (Number(form.base_cost || 0) <= 0) return;
    form.presentations.forEach((pres) => applyStandardMarginsToPresentation(pres));
};

// Escáner USB automático + cámara opcional
const scannerOpen = ref(false);
const scannerTargetIndex = ref(null);
const lookupCode = ref(props.prefillCode || '');
const lookupResult = ref(null);
const lookupLoading = ref(false);

const runBarcodeLookup = async (codeToSearch) => {
    const code = (codeToSearch || '').trim();
    if (!code) return;
    lookupLoading.value = true;
    lookupResult.value = null;

    try {
        const res = await fetch(`/catalog/barcode-lookup?code=${encodeURIComponent(code)}`);
        const data = await res.json();
        lookupResult.value = { code, ...data };

        if (!data.found && !isEditing.value && form.presentations[0] && !form.presentations[0].barcode) {
            form.presentations[0].barcode = code;
            if (!form.sku) form.sku = code;
        }
    } finally {
        lookupLoading.value = false;
    }
};

useBarcodeScanner((code) => {
    lookupCode.value = code;
    runBarcodeLookup(code);
});

const applyReferenceToForm = () => {
    const refItem = lookupResult.value?.reference;
    if (!refItem) return;

    form.name = refItem.name || form.name;
    form.sku = refItem.sku || refItem.barcode || form.sku;
    form.brand = refItem.brand || form.brand;
    form.base_cost = refItem.base_cost || form.base_cost;

    if (refItem.base_unit_name) {
        const parsed = parseBaseUnit(refItem.base_unit_name);
        baseUnitType.value = parsed.type;
        baseUnitPieces.value = parsed.pieces;
        baseUnitCustom.value = parsed.custom;
        form.base_unit_name = refItem.base_unit_name;
    }

    if (refItem.category_name) {
        const match = props.categories.find((c) => c.name.toLowerCase() === refItem.category_name.toLowerCase());
        if (match) {
            form.category_id = match.id;
            form.new_category_name = '';
        } else {
            form.category_id = '';
            form.new_category_name = refItem.category_name;
        }
    }

    if (form.presentations[0]) {
        form.presentations[0].name = form.base_unit_name;
        form.presentations[0].barcode = refItem.barcode || form.presentations[0].barcode;
        form.presentations[0].price_public = refItem.price_public || '';
        form.presentations[0].price_wholesale = refItem.price_wholesale || '';
        form.presentations[0].price_zone = refItem.price_zone || '';
    }
};

const openScannerForLookup = () => {
    scannerTargetIndex.value = null;
    scannerOpen.value = true;
};

const openScannerForPresentation = (idx) => {
    scannerTargetIndex.value = idx;
    scannerOpen.value = true;
};

const onBarcodeDetected = (code) => {
    if (scannerTargetIndex.value === null) {
        lookupCode.value = code;
        runBarcodeLookup(code);
    } else if (form.presentations[scannerTargetIndex.value]) {
        form.presentations[scannerTargetIndex.value].barcode = code;
    }
};

onMounted(() => {
    if (props.prefillCode && !isEditing.value) {
        runBarcodeLookup(props.prefillCode);
    }
});

const addPresetPresentation = (outerType, factor) => {
    const name =
        outerType === 'PERSONALIZADO'
            ? ''
            : `${outerType} CON ${factor} ${baseNounSingular.value}`;

    const newPres = {
        id: null,
        name,
        barcode: '',
        conversion_factor: factor,
        price_public: '',
        price_wholesale: '',
        price_zone: '',
        outerType,
        manualName: outerType === 'PERSONALIZADO',
    };
    if (Number(form.base_cost || 0) > 0) {
        applyStandardMarginsToPresentation(newPres);
    }
    form.presentations.push(newPres);
    saleMode.value = 'multi';
};

const removePresentationRow = (idx) => {
    if (form.presentations.length > 1) {
        form.presentations.splice(idx, 1);
        if (form.presentations.length === 1) {
            saleMode.value = 'single';
        }
    }
};

const submit = () => {
    form.base_unit_name = computedBaseUnitName.value || form.presentations[0]?.name || 'PIEZA';
    if (form.min_stock_global === '') {
        form.min_stock_global = 0;
    }
    if (isEditing.value) {
        form.put(`/products/${props.product.id}`);
    } else {
        form.post('/products');
    }
};

const money = (value) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value || 0));
</script>

<template>
    <Head :title="isEditing ? `Editar ${props.product.name}` : 'Nuevo Producto'" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link href="/products" class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100">
                    <ArrowLeft class="h-4 w-4" />
                </Link>
                <div>
                    <h1 class="text-base sm:text-lg font-bold text-slate-900">
                        {{ isEditing ? `Editar: ${props.product.name}` : 'Registrar Nuevo Producto' }}
                    </h1>
                    <p class="text-xs text-slate-500">
                        1) Identifica el producto a la izquierda • 2) Define si tiene 1 presentación o Cartón + Unidad menor a la derecha
                    </p>
                </div>
            </div>
        </template>

        <!-- Barra de escaneo previo para alta nueva -->
        <section v-if="!isEditing" class="rounded-2xl border border-violet-200 bg-violet-50/70 px-4 py-3 space-y-2">
            <form class="flex flex-wrap items-center gap-2" @submit.prevent="runBarcodeLookup(lookupCode)">
                <div class="relative flex-1 min-w-[240px]">
                    <ScanBarcode class="h-4 w-4 text-violet-600 absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                        v-model="lookupCode"
                        type="text"
                        autofocus
                        placeholder="Escanea el código de barras del producto nuevo para iniciar (lector USB o manual)..."
                        class="w-full rounded-xl border border-violet-300 bg-white pl-9 pr-10 py-2 text-xs sm:text-sm focus:border-violet-600 focus:outline-none"
                    />
                    <button
                        type="button"
                        title="Escanear con cámara"
                        class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-700"
                        @click="openScannerForLookup"
                    >
                        <Camera class="h-4 w-4" />
                    </button>
                </div>
                <button
                    type="submit"
                    :disabled="lookupLoading"
                    class="rounded-xl bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800"
                >
                    {{ lookupLoading ? 'Buscando...' : 'Verificar Código' }}
                </button>
            </form>

            <div v-if="lookupResult" class="rounded-xl bg-white border border-violet-200 px-3 py-2 text-xs">
                <div v-if="lookupResult.found && lookupResult.source === 'existing_product'" class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-amber-800 font-medium">
                        Ya registrado: <strong>{{ lookupResult.product.name }}</strong> ({{ lookupResult.product.presentation_name }})
                    </span>
                    <Link :href="`/products/${lookupResult.product.id}/edit`" class="rounded-lg bg-amber-600 px-2.5 py-1 font-semibold text-white">
                        Ir a Editar
                    </Link>
                </div>
                <div v-else-if="lookupResult.found && lookupResult.source === 'catalog_reference'" class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-emerald-800 font-medium">
                        Catálogo referencia: <strong>{{ lookupResult.reference.name }}</strong> (Costo {{ money(lookupResult.reference.base_cost) }})
                    </span>
                    <button type="button" class="rounded-lg bg-emerald-600 px-2.5 py-1 font-semibold text-white" @click="applyReferenceToForm">
                        Autocompletar
                    </button>
                </div>
                <div v-else class="text-slate-600">
                    Código <strong>{{ lookupResult.code }}</strong> libre y asignado a la presentación principal.
                </div>
            </div>
        </section>

        <!-- Layout limpio 2 columnas sin campos duplicados -->
        <form class="grid gap-5 lg:grid-cols-12 items-start" @submit.prevent="submit">
            <!-- Columna izquierda: Identidad del Producto -->
            <section class="lg:col-span-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3.5 lg:sticky lg:top-20">
                <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
                    <h2 class="text-sm font-bold text-slate-900">1. Datos del Producto</h2>
                    <span class="text-[11px] font-medium text-violet-700 bg-violet-50 px-2 py-0.5 rounded-full">
                        {{ activeMarginRule.source }}: {{ activeMarginRule.margin_public }}% / {{ activeMarginRule.margin_wholesale }}% / {{ activeMarginRule.margin_zone }}%
                    </span>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">SKU *</label>
                        <input v-model="form.sku" type="text" required placeholder="Ej. DLR-MAZ-15" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-mono" />
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Marca</label>
                        <input v-model="form.brand" type="text" placeholder="Ej. De la Rosa" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nombre del Producto *</label>
                    <input v-model="form.name" type="text" required placeholder="Ej. Mazapán De la Rosa" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-medium" />
                </div>

                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Categoría</label>
                    <select v-model="form.category_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                        <option value="">Seleccionar o crear nueva</option>
                        <option v-for="cat in props.categories" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                    </select>
                    <input
                        v-if="!form.category_id"
                        v-model="form.new_category_name"
                        type="text"
                        placeholder="Escribir nueva categoría (opcional)"
                        class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                    />
                </div>

                <div class="grid grid-cols-2 gap-3 items-center">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Stock Mínimo (unidades base)</label>
                        <input v-model.number="form.min_stock_global" type="number" min="0" placeholder="Ej. 20" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 pt-4">
                        <input v-model="form.track_expiry" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                        Controlar caducidad
                    </label>
                </div>

                <!-- Vista previa en vivo de cómo queda para cajeros/vendedores -->
                <div v-if="form.presentations.some((p) => p.name)" class="rounded-xl bg-slate-50 border border-slate-200/80 p-3 space-y-2">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Vista previa en Caja / Zona:</p>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="(p, i) in form.presentations"
                            :key="i"
                            class="inline-flex items-center gap-1 rounded-lg border border-rose-300 bg-rose-50 px-2 py-1 text-[11px] font-bold text-slate-800"
                        >
                            <span>{{ p.name || 'Presentación' }}</span>
                            <span v-if="p.price_public" class="text-violet-700">{{ money(p.price_public) }}</span>
                            <Check class="h-3 w-3 text-rose-500" />
                        </span>
                    </div>
                </div>

                <div class="border-t border-slate-100 pt-3 flex items-center gap-2">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="flex-1 rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700 shadow-sm"
                    >
                        {{ isEditing ? 'Guardar Cambios' : 'Guardar Producto' }}
                    </button>
                    <Link href="/products" class="rounded-xl border border-slate-300 px-3.5 py-2.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                        Cancelar
                    </Link>
                </div>
            </section>

            <!-- Columna derecha: Todo el flujo de Presentaciones + Costos + Precios -->
            <section class="lg:col-span-8 space-y-4">
                <!-- Selector dinámico de modalidad -->
                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-bold text-slate-900">2. ¿Cómo se compra y se vende este producto?</h2>
                            <p class="text-xs text-slate-500">Elige si tiene una sola presentación o si llega por Cartón/Caja y también se vende por unidad menor</p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl bg-violet-50 px-3 py-1.5 text-xs font-semibold text-violet-800 ring-1 ring-violet-200 hover:bg-violet-100"
                            @click="applyStandardMarginsAll"
                        >
                            <Sparkles class="h-3.5 w-3.5" />
                            Aplicar Margen Estándar
                        </button>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <button
                            type="button"
                            class="flex items-start gap-3 rounded-xl border p-3 text-left transition"
                            :class="saleMode === 'single'
                                ? 'border-violet-600 bg-violet-50/70 ring-1 ring-violet-600'
                                : 'border-slate-200 hover:border-slate-300'"
                            @click="switchSaleMode('single')"
                        >
                            <Package class="h-5 w-5 shrink-0 mt-0.5" :class="saleMode === 'single' ? 'text-violet-700' : 'text-slate-400'" />
                            <div>
                                <p class="text-xs font-bold text-slate-900">Solo 1 presentación</p>
                                <p class="text-[11px] text-slate-500">Se compra, traslada y vende en la misma unidad (ej. un bote, bolsa o paquete único).</p>
                            </div>
                        </button>

                        <button
                            type="button"
                            class="flex items-start gap-3 rounded-xl border p-3 text-left transition"
                            :class="saleMode === 'multi'
                                ? 'border-violet-600 bg-violet-50/70 ring-1 ring-violet-600'
                                : 'border-slate-200 hover:border-slate-300'"
                            @click="switchSaleMode('multi')"
                        >
                            <Layers class="h-5 w-5 shrink-0 mt-0.5" :class="saleMode === 'multi' ? 'text-violet-700' : 'text-slate-400'" />
                            <div>
                                <p class="text-xs font-bold text-slate-900">Cartón/Caja + Unidad menor</p>
                                <p class="text-[11px] text-slate-500">Llegan cartones (ej. 20 cajas) y vendes o mandas a sucursal por cartón completo o por caja suelta.</p>
                            </div>
                        </button>
                    </div>
                </div>

                <!-- Tarjeta Presentación #1 (Mínima vendible = base del inventario 1x) -->
                <div v-if="form.presentations[0]" class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                        <div>
                            <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-[11px] font-bold text-violet-800">
                                {{ saleMode === 'single' ? 'Presentación Única (1x)' : 'Presentación Mínima de Venta (1x — unidad con la que se cuenta el inventario)' }}
                            </span>
                        </div>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 text-xs font-semibold text-violet-700 hover:underline"
                            @click="showCostCalc = !showCostCalc"
                        >
                            <Calculator class="h-3.5 w-3.5" />
                            ¿Sabes cuánto cuesta el cartón? Calcular costo de 1 unidad
                        </button>
                    </div>

                    <div v-if="showCostCalc" class="rounded-xl bg-violet-50 border border-violet-200 p-3 grid gap-2 sm:grid-cols-4 items-end text-xs">
                        <div>
                            <label class="block text-[11px] font-semibold text-violet-900 mb-1">Costo del Cartón/Caja ($)</label>
                            <input v-model.number="calcBoxCost" type="number" step="0.01" min="0" placeholder="Ej. 1360" class="w-full rounded-lg border border-violet-300 bg-white px-2.5 py-1.5 text-xs" />
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-violet-900 mb-1">¿Cuántas {{ baseNounSingular.toLowerCase() }}s trae?</label>
                            <input v-model.number="calcUnitsInBox" type="number" min="1" placeholder="Ej. 20" class="w-full rounded-lg border border-violet-300 bg-white px-2.5 py-1.5 text-xs" />
                        </div>
                        <div class="text-violet-900 font-semibold pb-1.5">
                            Costo c/u: <strong>${{ Number(calcUnitsInBox) > 0 ? (Number(calcBoxCost || 0) / Number(calcUnitsInBox)).toFixed(2) : '0.00' }}</strong>
                        </div>
                        <button type="button" class="rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700" @click="applyCalculatedBaseCost">
                            Aplicar Costo
                        </button>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-12 items-end">
                        <div class="sm:col-span-3">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Empaque *</label>
                            <select v-model="baseUnitType" required class="w-full rounded-xl border border-slate-300 bg-white px-2.5 py-2 text-xs font-semibold">
                                <option value="" disabled>Elegir...</option>
                                <option v-for="t in basePackTypes" :key="t" :value="t">{{ t }}</option>
                            </select>
                        </div>

                        <div v-if="baseUnitType !== 'OTRO'" class="sm:col-span-2">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Piezas que trae *</label>
                            <input
                                v-model.number="baseUnitPieces"
                                type="number"
                                min="1"
                                required
                                placeholder="Ej. 15"
                                class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold"
                            />
                        </div>
                        <div v-else class="sm:col-span-2">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nombre *</label>
                            <input
                                v-model="baseUnitCustom"
                                type="text"
                                required
                                placeholder="Ej. TIRA CON 10"
                                class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold"
                            />
                        </div>

                        <div class="sm:col-span-4">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Código de Barras (lector USB)</label>
                            <div class="relative">
                                <input
                                    v-model="form.presentations[0].barcode"
                                    type="text"
                                    placeholder="Escanea o escribe código..."
                                    class="w-full rounded-xl border border-slate-300 bg-white pl-3 pr-9 py-2 text-xs font-mono"
                                    @keydown.enter.prevent
                                />
                                <button
                                    type="button"
                                    title="Escanear con cámara"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-600"
                                    @click="openScannerForPresentation(0)"
                                >
                                    <Camera class="h-4 w-4" />
                                </button>
                            </div>
                        </div>

                        <div class="sm:col-span-3">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Costo de 1 {{ baseNounSingular }} *</label>
                            <input
                                v-model.number="form.base_cost"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                                placeholder="0.00"
                                class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-bold text-slate-900"
                            />
                        </div>
                    </div>

                    <!-- Nombre resultante editable si quisieran ajustarlo -->
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="text-slate-500">Nombre en sistema:</span>
                        <input
                            v-model="form.presentations[0].name"
                            type="text"
                            required
                            placeholder="Se llena automático al elegir empaque y piezas"
                            class="flex-1 min-w-[200px] rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-bold text-slate-800"
                            @input="basePresNameEdited = true"
                        />
                    </div>

                    <!-- Precios Público / Mayoreo / Zona -->
                    <div class="grid gap-3 sm:grid-cols-3 pt-1 border-t border-slate-100">
                        <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                            <span class="block text-[11px] font-semibold text-violet-700">Público</span>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] text-slate-400">Precio $</label>
                                    <input v-model.number="form.presentations[0].price_public" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                </div>
                                <div>
                                    <label class="block text-[10px] text-slate-400">Margen %</label>
                                    <input :value="getMargin(form.presentations[0].price_public, form.presentations[0])" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(form.presentations[0], 'price_public', $event.target.value)" />
                                </div>
                            </div>
                        </div>

                        <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                            <span class="block text-[11px] font-semibold text-slate-800">Mayoreo</span>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] text-slate-400">Precio $</label>
                                    <input v-model.number="form.presentations[0].price_wholesale" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                </div>
                                <div>
                                    <label class="block text-[10px] text-slate-400">Margen %</label>
                                    <input :value="getMargin(form.presentations[0].price_wholesale, form.presentations[0])" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(form.presentations[0], 'price_wholesale', $event.target.value)" />
                                </div>
                            </div>
                        </div>

                        <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                            <span class="block text-[11px] font-semibold text-emerald-700">Vendedor Zona</span>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] text-slate-400">Precio $</label>
                                    <input v-model.number="form.presentations[0].price_zone" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                </div>
                                <div>
                                    <label class="block text-[10px] text-slate-400">Margen %</label>
                                    <input :value="getMargin(form.presentations[0].price_zone, form.presentations[0])" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(form.presentations[0], 'price_zone', $event.target.value)" />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Presentaciones Mayores (Cartón / Caja Cerrada) -->
                <template v-if="form.presentations.length > 1">
                    <div
                        v-for="(pres, idx) in form.presentations.slice(1)"
                        :key="idx + 1"
                        class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3.5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                            <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-900">
                                Presentación Mayor #{{ idx + 2 }} (Contiene {{ pres.conversion_factor }} × {{ form.presentations[0]?.name || baseNounSingular }})
                            </span>
                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-200"
                                    @click="addPresetPresentation('CAJA', 10)"
                                >
                                    <Plus class="h-3.5 w-3.5" /> Otra presentación
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                    @click="removePresentationRow(idx + 1)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" /> Quitar
                                </button>
                            </div>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-12 items-end">
                            <div class="sm:col-span-3">
                                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Empaque Mayor *</label>
                                <select
                                    v-model="pres.outerType"
                                    class="w-full rounded-xl border border-slate-300 bg-white px-2.5 py-2 text-xs font-semibold"
                                    @change="syncOuterPresentationName(pres)"
                                >
                                    <option v-for="ot in outerPackTypes" :key="ot" :value="ot">{{ ot }}</option>
                                </select>
                            </div>

                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-semibold text-slate-600 mb-1">¿Cuántas {{ baseNounSingular.toLowerCase() }}s trae? *</label>
                                <input
                                    v-model.number="pres.conversion_factor"
                                    type="number"
                                    min="1"
                                    required
                                    class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold"
                                    @input="syncOuterPresentationName(pres)"
                                />
                            </div>

                            <div class="sm:col-span-4">
                                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Código de Barras del Cartón (lector USB)</label>
                                <div class="relative">
                                    <input
                                        v-model="pres.barcode"
                                        type="text"
                                        placeholder="Escanea código del cartón..."
                                        class="w-full rounded-xl border border-slate-300 bg-white pl-3 pr-9 py-2 text-xs font-mono"
                                        @keydown.enter.prevent
                                    />
                                    <button
                                        type="button"
                                        title="Escanear con cámara"
                                        class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-600"
                                        @click="openScannerForPresentation(idx + 1)"
                                    >
                                        <Camera class="h-4 w-4" />
                                    </button>
                                </div>
                            </div>

                            <div class="sm:col-span-3 rounded-xl bg-slate-50 border border-slate-200 px-3 py-2">
                                <p class="text-[10px] text-slate-500">Costo calculado ({{ pres.conversion_factor }}x)</p>
                                <p class="text-sm font-bold text-slate-900">{{ money(presentationCost(pres)) }}</p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="text-slate-500">Nombre en sistema:</span>
                            <input
                                v-model="pres.name"
                                type="text"
                                required
                                placeholder="Ej. CARTON CON 20 CAJA"
                                class="flex-1 min-w-[200px] rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-bold text-slate-800"
                                @input="pres.manualName = true"
                            />
                        </div>

                        <!-- Explicación visual automática de cómo descuenta/suma en almacén y sucursales -->
                        <div class="flex items-start gap-2 rounded-xl bg-sky-50 border border-sky-200/80 px-3 py-2 text-xs text-sky-900">
                            <Info class="h-4 w-4 shrink-0 mt-0.5 text-sky-600" />
                            <span>
                                Cálculo automático: si llegan <strong>10 {{ pres.name || 'CARTONES' }}</strong>, entran
                                <strong>{{ 10 * Number(pres.conversion_factor || 1) }} {{ form.presentations[0]?.name || baseNounSingular }}</strong>.
                                Al traspasar o vender 1 {{ pres.outerType !== 'PERSONALIZADO' ? pres.outerType : 'caja cerrada' }} descuenta <strong>{{ pres.conversion_factor }}</strong>;
                                si venden 1 unidad menor descuenta <strong>1</strong>.
                            </span>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-3 pt-1 border-t border-slate-100">
                            <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                                <span class="block text-[11px] font-semibold text-violet-700">Público</span>
                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Precio $</label>
                                        <input v-model.number="pres.price_public" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                    </div>
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Margen %</label>
                                        <input :value="getMargin(pres.price_public, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_public', $event.target.value)" />
                                    </div>
                                </div>
                            </div>

                            <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                                <span class="block text-[11px] font-semibold text-slate-800">Mayoreo</span>
                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Precio $</label>
                                        <input v-model.number="pres.price_wholesale" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                    </div>
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Margen %</label>
                                        <input :value="getMargin(pres.price_wholesale, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_wholesale', $event.target.value)" />
                                    </div>
                                </div>
                            </div>

                            <div class="rounded-xl bg-slate-50 border border-slate-200 p-2.5 space-y-1">
                                <span class="block text-[11px] font-semibold text-emerald-700">Vendedor Zona</span>
                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Precio $</label>
                                        <input v-model.number="pres.price_zone" type="number" step="0.01" min="0" required placeholder="0.00" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs font-bold" />
                                    </div>
                                    <div>
                                        <label class="block text-[10px] text-slate-400">Margen %</label>
                                        <input :value="getMargin(pres.price_zone, pres)" type="number" step="0.1" placeholder="%" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs" @input="setPriceFromMargin(pres, 'price_zone', $event.target.value)" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </section>
        </form>

        <BarcodeScannerModal
            :open="scannerOpen"
            :title="scannerTargetIndex === null ? 'Escanear código con cámara' : 'Escanear código de la presentación'"
            @close="scannerOpen = false"
            @detected="onBarcodeDetected"
        />
    </AppLayout>
</template>
