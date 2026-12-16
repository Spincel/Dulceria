<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { createWorker } from 'tesseract.js';
import {
    AlertTriangle,
    Building2,
    Camera,
    CheckCircle2,
    ClipboardList,
    FileCode2,
    FileText,
    Minus,
    PackageCheck,
    Plus,
    ScanBarcode,
    Trash2,
    Upload,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    receipts: Array,
    suppliers: Array,
    warehouses: Array,
    products: Array,
    stocksByLocation: Object,
});

const defaultWarehouse = props.warehouses.find((w) => w.is_central_warehouse)?.id || props.warehouses[0]?.id || '';

// 'general' (lista general / escaneo sin proveedor) | 'supplier' (por proveedor / factura)
const receptionMode = ref('general');

const form = useForm({
    supplier_id: '',
    location_id: defaultWarehouse,
    reference_document: '',
    received_date: new Date().toISOString().slice(0, 10),
    update_master_cost: true,
    auto_scale_prices: false,
    notes: '',
    items: [],
});

const switchMode = (mode) => {
    receptionMode.value = mode;
    if (mode === 'general') {
        form.supplier_id = '';
    } else if (!form.supplier_id && props.suppliers[0]) {
        form.supplier_id = props.suppliers[0].id;
    }
};

const getProduct = (productId) => props.products.find((p) => p.id === Number(productId));
const getPresentation = (productId, presentationId) =>
    getProduct(productId)?.presentations.find((pr) => pr.id === Number(presentationId));

const currentStockFor = (productId) => {
    const locMap = props.stocksByLocation?.[form.location_id] || {};
    return Number(locMap[productId] || 0);
};

const onProductChange = (row) => {
    const product = getProduct(row.product_id);
    if (!product) return;
    const pres = product.presentations.find((p) => p.is_default_purchase) || product.presentations[0];
    if (pres) {
        row.presentation_id = pres.id;
        row.presentation_cost = pres.suggested_cost;
    }
};

const onPresentationChange = (row) => {
    const pres = getPresentation(row.product_id, row.presentation_id);
    if (pres) {
        row.presentation_cost = pres.suggested_cost;
    }
};

const addManualRow = () => {
    const firstProduct = props.products[0];
    const firstPres = firstProduct?.presentations.find((p) => p.is_default_purchase) || firstProduct?.presentations[0];
    if (!firstProduct || !firstPres) return;

    form.items.push({
        product_id: firstProduct.id,
        presentation_id: firstPres.id,
        expected_qty: null,
        quantity: 1,
        presentation_cost: firstPres.suggested_cost,
        batch_code: '',
        expires_at: '',
    });
};

const removeRow = (index) => {
    form.items.splice(index, 1);
};

const clearRows = () => {
    form.items = [];
    lastScanNotice.value = '';
};

// --- Carga de Factura / Lista General (XML, PDF, Excel, CSV o Imagen Escaneada) ---
const invoiceLoading = ref(false);
const invoiceStatusText = ref('');
const invoiceError = ref('');
const parsedInvoice = ref(null);

const getCsrfToken = () => {
    const raw = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];
    return raw ? decodeURIComponent(raw) : '';
};

const handleDocumentUpload = async (event) => {
    const file = event.target.files?.[0];
    if (!file) return;

    invoiceError.value = '';
    parsedInvoice.value = null;
    invoiceLoading.value = true;
    const ext = file.name.split('.').pop()?.toLowerCase() || '';

    try {
        const body = new FormData();

        if (['jpg', 'jpeg', 'png', 'webp', 'bmp'].includes(ext)) {
            invoiceStatusText.value = 'Leyendo hoja escaneada con OCR...';
            const worker = await createWorker('spa+eng');
            const { data } = await worker.recognize(file);
            await worker.terminate();
            body.append('ocr_text', data.text || '');
        } else {
            invoiceStatusText.value = `Analizando documento (${ext.toUpperCase()}) y comparando contra tu catálogo...`;
            body.append('file', file);
        }

        const res = await fetch('/purchases/parse-invoice', {
            method: 'POST',
            headers: {
                'X-XSRF-TOKEN': getCsrfToken(),
                Accept: 'application/json',
            },
            body,
        });

        const payload = await res.json();
        if (!res.ok) {
            invoiceError.value = payload.message || 'No se pudo procesar el archivo.';
            return;
        }

        parsedInvoice.value = payload;
    } catch {
        invoiceError.value = 'Ocurrió un error al leer el archivo. Prueba con XML, Excel (.xlsx/.csv) o PDF.';
    } finally {
        invoiceLoading.value = false;
        invoiceStatusText.value = '';
        event.target.value = '';
    }
};

const onParsedProductChange = (item) => {
    const product = getProduct(item.product_id);
    if (!product) return;
    const pres = product.presentations.find((p) => p.is_default_purchase) || product.presentations[0];
    if (pres) {
        item.presentation_id = pres.id;
    }
    item.match_status = 'matched';
};

const applyParsedToReceipt = (startVerifiedAtZero = true) => {
    if (!parsedInvoice.value) return;

    const validRows = parsedInvoice.value.items.filter((i) => i.product_id && i.presentation_id);
    if (!validRows.length) {
        invoiceError.value = 'Empareja al menos un renglón con un producto del catálogo antes de cargarlo.';
        return;
    }

    if (parsedInvoice.value.supplier_id) {
        receptionMode.value = 'supplier';
        form.supplier_id = parsedInvoice.value.supplier_id;
    }
    if (parsedInvoice.value.folio) {
        form.reference_document = parsedInvoice.value.folio;
    }
    if (parsedInvoice.value.date) {
        form.received_date = parsedInvoice.value.date;
    }

    form.items = validRows.map((i) => {
        const pres = getPresentation(i.product_id, i.presentation_id);
        return {
            product_id: Number(i.product_id),
            presentation_id: Number(i.presentation_id),
            expected_qty: Number(i.quantity || 1),
            quantity: startVerifiedAtZero ? Number(i.verified_qty || 0) : Number(i.quantity || 1),
            presentation_cost: Number(i.unit_cost || pres?.suggested_cost || 0),
            batch_code: '',
            expires_at: '',
        };
    });

    parsedInvoice.value = null;
};

// --- Escaneo directo con Lector USB o Cámara ---
const scanInput = ref('');
const scannerOpen = ref(false);
const lastScanNotice = ref('');
const unmatchedScanCode = ref('');

const handleBarcodeScan = (rawCode) => {
    const code = (rawCode || '').trim();
    if (!code) return;

    unmatchedScanCode.value = '';
    let matchedPres = null;
    let matchedProd = null;

    for (const p of props.products) {
        const foundPres = p.presentations.find((pr) => pr.barcode === code) || (p.sku.toUpperCase() === code.toUpperCase() ? p.presentations[0] : null);
        if (foundPres) {
            matchedProd = p;
            matchedPres = foundPres;
            break;
        }
    }

    if (!matchedProd || !matchedPres) {
        unmatchedScanCode.value = code;
        lastScanNotice.value = `Código ${code} no registrado aún en tu catálogo.`;
        return;
    }

    // Si hay una lista/factura en vista previa abierta, suma el conteo ahí también
    if (parsedInvoice.value?.items?.length) {
        const target = parsedInvoice.value.items.find(
            (i) => Number(i.product_id) === matchedProd.id && Number(i.presentation_id) === matchedPres.id
        );
        if (target) {
            target.verified_qty = Number(target.verified_qty || 0) + 1;
            lastScanNotice.value = `Comprobado en lista: ${matchedProd.name} (${matchedPres.name}) → ${target.verified_qty}/${target.quantity}`;
            return;
        }
    }

    const existingRow = form.items.find(
        (r) => Number(r.product_id) === matchedProd.id && Number(r.presentation_id) === matchedPres.id
    );

    if (existingRow) {
        existingRow.quantity = Number(existingRow.quantity || 0) + 1;
        lastScanNotice.value = `+1 ${matchedProd.name} (${matchedPres.name}) • Total llegaron: ${existingRow.quantity}`;
    } else {
        form.items.push({
            product_id: matchedProd.id,
            presentation_id: matchedPres.id,
            expected_qty: null,
            quantity: 1,
            presentation_cost: matchedPres.suggested_cost,
            batch_code: '',
            expires_at: '',
        });
        lastScanNotice.value = `Agregado: ${matchedProd.name} (${matchedPres.name}) • 1`;
    }
};

useBarcodeScanner((code) => {
    handleBarcodeScan(code);
});

const submitManualScan = () => {
    handleBarcodeScan(scanInput.value);
    scanInput.value = '';
};

const totalReceipt = computed(() =>
    form.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.presentation_cost || 0), 0)
);

const validItemsToSave = computed(() => form.items.filter((i) => Number(i.quantity || 0) > 0));

const submit = () => {
    form.transform((data) => ({
        ...data,
        supplier_id: receptionMode.value === 'supplier' ? data.supplier_id : null,
        items: data.items.filter((i) => Number(i.quantity || 0) > 0),
    })).post('/purchases', {
        onSuccess: () => {
            form.reference_document = '';
            form.notes = '';
            form.items = [];
            lastScanNotice.value = '';
        },
    });
};

const money = (value) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value || 0));
</script>

<template>
    <Head title="Recepción de Tráilers y Compras" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Recepción de Tráilers y Mercancía</h1>
                <p class="text-xs text-slate-500">Recibe por lista general/escaneo libre o por proveedor/factura y valida lo que llegó</p>
            </div>
        </template>

        <!-- Selector de modalidad: Lista General / Escaneo vs Por Proveedor / Factura -->
        <section class="grid gap-3 sm:grid-cols-2">
            <button
                type="button"
                class="flex items-start gap-3 rounded-2xl border p-4 text-left transition bg-white"
                :class="receptionMode === 'general'
                    ? 'border-violet-600 ring-2 ring-violet-600/20 bg-violet-50/40'
                    : 'border-slate-200 hover:border-slate-300'"
                @click="switchMode('general')"
            >
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl" :class="receptionMode === 'general' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-500'">
                    <ClipboardList class="h-5 w-5" />
                </span>
                <div>
                    <p class="text-sm font-bold text-slate-900">Lista General / Escaneo de Tráiler</p>
                    <p class="text-xs text-slate-500">Sube una lista (Excel/CSV/PDF/Imagen) o escanea directo las cajas al bajar del tráiler para comprobar cuánto llegó y cuánto tienes.</p>
                </div>
            </button>

            <button
                type="button"
                class="flex items-start gap-3 rounded-2xl border p-4 text-left transition bg-white"
                :class="receptionMode === 'supplier'
                    ? 'border-violet-600 ring-2 ring-violet-600/20 bg-violet-50/40'
                    : 'border-slate-200 hover:border-slate-300'"
                @click="switchMode('supplier')"
            >
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl" :class="receptionMode === 'supplier' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-500'">
                    <Building2 class="h-5 w-5" />
                </span>
                <div>
                    <p class="text-sm font-bold text-slate-900">Por Proveedor / Factura</p>
                    <p class="text-xs text-slate-500">Asocia la entrada a un proveedor específico y carga su XML CFDI, PDF o factura escaneada.</p>
                </div>
            </button>
        </section>

        <!-- Cargar Documento (Lista Excel/CSV o Factura XML/PDF/Imagen) -->
        <section class="rounded-2xl border border-violet-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <FileCode2 class="h-4 w-4 text-violet-600" />
                        {{ receptionMode === 'general'
                            ? 'Subir Lista de Mercancía (Excel .xlsx/.csv, PDF o Imagen Escaneada) — Opcional'
                            : 'Cargar o Escanear Factura de Proveedor (XML CFDI, PDF, Excel o Imagen)' }}
                    </h2>
                    <p class="text-xs text-slate-500">
                        Detecta productos y cantidades esperadas para que al escanear compruebes si llegó completo, faltó o sobró.
                    </p>
                </div>

                <label class="inline-flex cursor-pointer items-center gap-2 rounded-xl bg-violet-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-violet-700">
                    <Upload class="h-4 w-4" />
                    <span>{{ invoiceLoading ? 'Procesando...' : 'Subir Lista o Factura' }}</span>
                    <input
                        type="file"
                        accept=".xml,.pdf,.csv,.txt,.xlsx,.xls,.jpg,.jpeg,.png,.webp"
                        class="hidden"
                        :disabled="invoiceLoading"
                        @change="handleDocumentUpload"
                    />
                </label>
            </div>

            <p v-if="invoiceStatusText" class="text-xs font-medium text-violet-700">{{ invoiceStatusText }}</p>
            <p v-if="invoiceError" class="text-xs font-medium text-rose-600">{{ invoiceError }}</p>

            <!-- Vista previa y emparejamiento de lista/factura -->
            <div v-if="parsedInvoice" class="rounded-2xl border border-slate-200 bg-slate-50 p-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="rounded-full bg-violet-100 px-2.5 py-0.5 font-semibold text-violet-800 uppercase">
                            {{ parsedInvoice.source_format }}
                        </span>
                        <span>Folio: <strong>{{ parsedInvoice.folio || 'Lista general' }}</strong></span>
                        <span>Fecha: <strong>{{ parsedInvoice.date }}</strong></span>
                        <span v-if="parsedInvoice.supplier_name">Proveedor: <strong>{{ parsedInvoice.supplier_name }}</strong></span>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="rounded-xl bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                            @click="applyParsedToReceipt(true)"
                        >
                            Cargar para Contar con Escáner (en 0)
                        </button>
                        <button
                            type="button"
                            class="rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                            @click="applyParsedToReceipt(false)"
                        >
                            Cargar Cantidades Completas
                        </button>
                    </div>
                </div>

                <div v-if="parsedInvoice.items.length" class="overflow-x-auto bg-white rounded-xl border border-slate-200">
                    <table class="min-w-full text-xs">
                        <thead>
                            <tr class="border-b border-slate-200 bg-slate-100 text-left text-slate-600">
                                <th class="p-2.5 font-semibold">Validación</th>
                                <th class="p-2.5 font-semibold">Concepto Detectado</th>
                                <th class="p-2.5 font-semibold">Producto en Sistema</th>
                                <th class="p-2.5 font-semibold">Presentación</th>
                                <th class="p-2.5 font-semibold text-right">Tenemos</th>
                                <th class="p-2.5 font-semibold text-right">En Lista</th>
                                <th class="p-2.5 font-semibold text-right">Costo Unit.</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="item in parsedInvoice.items" :key="item.line_index">
                                <td class="p-2.5 whitespace-nowrap">
                                    <span
                                        v-if="item.product_id && item.match_status === 'matched'"
                                        class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700"
                                    >
                                        <CheckCircle2 class="h-3.5 w-3.5" /> Coincide
                                    </span>
                                    <span
                                        v-else-if="item.product_id"
                                        class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 font-semibold text-amber-800"
                                    >
                                        <AlertTriangle class="h-3.5 w-3.5" /> Revisar
                                    </span>
                                    <span
                                        v-else
                                        class="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2 py-0.5 font-semibold text-rose-700"
                                    >
                                        <AlertTriangle class="h-3.5 w-3.5" /> Sin emparejar
                                    </span>
                                </td>
                                <td class="p-2.5 max-w-[230px]">
                                    <p class="font-medium text-slate-900">{{ item.invoice_description }}</p>
                                    <p class="text-[11px] text-slate-500">{{ item.invoice_code ? `Clave: ${item.invoice_code}` : '' }}</p>
                                </td>
                                <td class="p-2.5">
                                    <select
                                        v-model="item.product_id"
                                        class="w-full min-w-[180px] rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white"
                                        @change="onParsedProductChange(item)"
                                    >
                                        <option :value="null">— Seleccionar producto —</option>
                                        <option v-for="p in props.products" :key="p.id" :value="p.id">{{ p.name }}</option>
                                    </select>
                                    <Link
                                        v-if="!item.product_id"
                                        href="/products/create"
                                        class="mt-1 inline-block text-[11px] font-semibold text-violet-600 hover:underline"
                                    >
                                        + Dar de alta producto
                                    </Link>
                                </td>
                                <td class="p-2.5">
                                    <select
                                        v-model="item.presentation_id"
                                        :disabled="!item.product_id"
                                        class="w-full min-w-[160px] rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white"
                                    >
                                        <option
                                            v-for="pr in getProduct(item.product_id)?.presentations || []"
                                            :key="pr.id"
                                            :value="pr.id"
                                        >
                                            {{ pr.name }} ({{ pr.conversion_factor }}x)
                                        </option>
                                    </select>
                                </td>
                                <td class="p-2.5 text-right text-slate-600">
                                    {{ item.product_id ? currentStockFor(item.product_id) : '—' }}
                                </td>
                                <td class="p-2.5 text-right font-bold text-slate-900">{{ item.quantity }}</td>
                                <td class="p-2.5 text-right font-semibold">{{ money(item.unit_cost) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-else class="rounded-xl bg-white border border-amber-200 p-3 text-xs text-amber-800">
                    <p class="font-semibold flex items-center gap-1.5">
                        <FileText class="h-4 w-4" /> No se detectaron renglones automáticos en este archivo.
                    </p>
                </div>
            </div>
        </section>

        <!-- Área principal de conteo, escaneo y comparación (Tenemos vs Llegaron vs Quedará) -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <PackageCheck class="h-4 w-4 text-violet-600" />
                    {{ receptionMode === 'general' ? 'Conteo y Validación de Mercancía Recibida' : 'Recepción por Proveedor' }}
                </h2>
                <div class="flex items-center gap-3">
                    <span class="text-sm font-bold text-violet-700">Total: {{ money(totalReceipt) }}</span>
                </div>
            </div>

            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid gap-3" :class="receptionMode === 'supplier' ? 'sm:grid-cols-4' : 'sm:grid-cols-3'">
                    <div v-if="receptionMode === 'supplier'">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Proveedor *</label>
                        <select v-model="form.supplier_id" :required="receptionMode === 'supplier'" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">Seleccionar...</option>
                            <option v-for="sup in props.suppliers" :key="sup.id" :value="sup.id">{{ sup.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Almacén Destino</label>
                        <select v-model="form.location_id" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option v-for="w in props.warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Folio / Placa Tráiler / Lista</label>
                        <input v-model="form.reference_document" type="text" placeholder="Ej. TR-04 / FAC-9821" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Fecha de Recepción</label>
                        <input v-model="form.received_date" type="date" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                </div>

                <!-- Barra de Escaneo en Vivo -->
                <div class="rounded-xl bg-violet-50/70 border border-violet-200 p-3 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="relative flex-1 min-w-[240px]">
                            <ScanBarcode class="h-4 w-4 text-violet-600 absolute left-3 top-1/2 -translate-y-1/2" />
                            <input
                                v-model="scanInput"
                                type="text"
                                placeholder="Escanea con pistola USB (automático) o escribe el código de barras de la caja que llegó..."
                                class="w-full rounded-xl border border-violet-300 bg-white pl-9 pr-10 py-2 text-xs sm:text-sm focus:border-violet-600 focus:outline-none"
                                @keydown.enter.prevent="submitManualScan"
                            />
                            <button
                                type="button"
                                title="Escanear con cámara"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-700"
                                @click="scannerOpen = true"
                            >
                                <Camera class="h-4 w-4" />
                            </button>
                        </div>
                        <button
                            type="button"
                            class="rounded-xl bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800"
                            @click="submitManualScan"
                        >
                            + Sumar Código
                        </button>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            @click="addManualRow"
                        >
                            <Plus class="h-3.5 w-3.5" />
                            Agregar Manual
                        </button>
                        <button
                            v-if="form.items.length"
                            type="button"
                            class="rounded-xl border border-rose-200 bg-white px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50"
                            @click="clearRows"
                        >
                            Limpiar
                        </button>
                    </div>

                    <div v-if="lastScanNotice" class="flex flex-wrap items-center justify-between gap-2 text-xs text-violet-900 font-medium">
                        <span>{{ lastScanNotice }}</span>
                        <Link
                            v-if="unmatchedScanCode"
                            :href="`/products/create?code=${encodeURIComponent(unmatchedScanCode)}`"
                            class="rounded-lg bg-violet-600 px-2.5 py-1 text-white font-semibold"
                        >
                            + Dar de alta producto con código {{ unmatchedScanCode }}
                        </Link>
                    </div>
                </div>

                <!-- Tabla comparativa en vivo: Tenemos | Lista | Llegaron | Quedará -->
                <div v-if="form.items.length" class="overflow-x-auto border border-slate-200 rounded-xl">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-100 text-left text-slate-600">
                            <tr>
                                <th class="p-2.5 font-semibold">Producto y Presentación</th>
                                <th class="p-2.5 font-semibold text-right">Tenemos</th>
                                <th class="p-2.5 font-semibold text-right">Lista</th>
                                <th class="p-2.5 font-semibold text-center">Llegaron</th>
                                <th class="p-2.5 font-semibold text-right">Entran (+)</th>
                                <th class="p-2.5 font-semibold text-right">Quedará</th>
                                <th class="p-2.5 font-semibold text-right">Costo c/u</th>
                                <th class="p-2.5 font-semibold">Caducidad</th>
                                <th class="p-2.5"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="(row, idx) in form.items" :key="idx" class="hover:bg-slate-50/70">
                                <td class="p-2.5 space-y-1 min-w-[230px]">
                                    <select
                                        v-model="row.product_id"
                                        class="w-full rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white font-semibold"
                                        @change="onProductChange(row)"
                                    >
                                        <option v-for="p in props.products" :key="p.id" :value="p.id">{{ p.name }}</option>
                                    </select>
                                    <select
                                        v-model="row.presentation_id"
                                        class="w-full rounded-lg border border-slate-200 px-2 py-1 text-[11px] bg-slate-50"
                                        @change="onPresentationChange(row)"
                                    >
                                        <option
                                            v-for="pr in getProduct(row.product_id)?.presentations || []"
                                            :key="pr.id"
                                            :value="pr.id"
                                        >
                                            {{ pr.name }} ({{ pr.conversion_factor }}x)
                                        </option>
                                    </select>
                                </td>

                                <td class="p-2.5 text-right font-medium text-slate-600 whitespace-nowrap">
                                    {{ currentStockFor(row.product_id) }}
                                </td>

                                <td class="p-2.5 text-right whitespace-nowrap">
                                    <span v-if="row.expected_qty !== null" class="font-bold text-slate-800">{{ row.expected_qty }}</span>
                                    <span v-else class="text-slate-400">—</span>
                                </td>

                                <td class="p-2.5">
                                    <div class="flex items-center justify-center gap-1">
                                        <button
                                            type="button"
                                            class="rounded border border-slate-300 p-1 hover:bg-slate-100"
                                            @click="row.quantity = Math.max(0, Number(row.quantity || 0) - 1)"
                                        >
                                            <Minus class="h-3 w-3" />
                                        </button>
                                        <input
                                            v-model.number="row.quantity"
                                            type="number"
                                            min="0"
                                            class="w-16 rounded-lg border border-slate-300 px-2 py-1 text-center font-bold"
                                        />
                                        <button
                                            type="button"
                                            class="rounded border border-slate-300 p-1 hover:bg-slate-100"
                                            @click="row.quantity = Number(row.quantity || 0) + 1"
                                        >
                                            <Plus class="h-3 w-3" />
                                        </button>
                                    </div>
                                    <p v-if="row.expected_qty !== null" class="mt-1 text-center text-[10px] font-semibold" :class="row.quantity === row.expected_qty ? 'text-emerald-700' : 'text-amber-700'">
                                        {{ row.quantity === row.expected_qty ? 'Completo' : row.quantity < row.expected_qty ? `Faltan ${row.expected_qty - row.quantity}` : `+${row.quantity - row.expected_qty} extra` }}
                                    </p>
                                </td>

                                <td class="p-2.5 text-right font-bold text-emerald-700 whitespace-nowrap">
                                    +{{ (row.quantity || 0) * (getPresentation(row.product_id, row.presentation_id)?.conversion_factor || 1) }}
                                </td>

                                <td class="p-2.5 text-right font-bold text-slate-900 whitespace-nowrap">
                                    {{ currentStockFor(row.product_id) + (row.quantity || 0) * (getPresentation(row.product_id, row.presentation_id)?.conversion_factor || 1) }}
                                </td>

                                <td class="p-2.5 text-right">
                                    <input
                                        v-model.number="row.presentation_cost"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        required
                                        class="w-24 rounded-lg border border-slate-300 px-2 py-1 text-right font-semibold"
                                    />
                                </td>

                                <td class="p-2.5">
                                    <input v-model="row.expires_at" type="date" class="rounded-lg border border-slate-300 px-2 py-1 text-xs" />
                                </td>

                                <td class="p-2.5 text-right">
                                    <button type="button" class="text-rose-500 hover:text-rose-700" @click="removeRow(idx)">
                                        <Trash2 class="h-4 w-4" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-else class="rounded-xl border border-dashed border-slate-300 p-8 text-center space-y-2 text-xs text-slate-500">
                    <p class="font-semibold text-slate-700">Lista de conteo en blanco — lista para recibir tráiler</p>
                    <p>Escanea las cajas con tu lector USB, sube una lista/factura arriba o haz clic en <strong>+ Agregar Manual</strong>.</p>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
                    <div class="flex flex-wrap gap-4 text-xs text-slate-700">
                        <label class="inline-flex items-center gap-2 font-medium">
                            <input v-model="form.update_master_cost" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                            Actualizar costo maestro si cambió
                        </label>
                        <label v-if="form.update_master_cost" class="inline-flex items-center gap-2 font-medium">
                            <input v-model="form.auto_scale_prices" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                            Recalcular precios proporcionalmente
                        </label>
                    </div>

                    <button
                        type="submit"
                        :disabled="form.processing || !validItemsToSave.length"
                        class="rounded-xl bg-violet-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-50"
                    >
                        Confirmar Entrada a Almacén ({{ validItemsToSave.length }})
                    </button>
                </div>
            </form>
        </section>

        <!-- Historial -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <h2 class="text-sm font-bold text-slate-900">Recepciones Recientes</h2>
            <div class="space-y-3">
                <div v-for="r in props.receipts" :key="r.id" class="rounded-xl border border-slate-200 p-4 space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <div>
                            <span class="font-mono font-bold text-violet-700">{{ r.folio }}</span>
                            <span class="mx-2 text-slate-300">•</span>
                            <span class="font-semibold text-slate-900">{{ r.supplier_name }}</span>
                            <span class="text-xs text-slate-500 ml-2">({{ r.location_name }})</span>
                        </div>
                        <div class="flex items-center gap-3 text-xs">
                            <span v-if="r.reference_document" class="rounded bg-slate-100 px-2 py-0.5 text-slate-700">{{ r.reference_document }}</span>
                            <span class="text-slate-500">{{ r.received_date }}</span>
                            <strong class="text-sm text-slate-900">{{ money(r.total_amount) }}</strong>
                        </div>
                    </div>
                    <div class="grid gap-1 text-xs text-slate-600 sm:grid-cols-2">
                        <div v-for="item in r.items" :key="item.id">
                            • {{ item.product_name }}: <strong>{{ item.quantity }} × {{ item.presentation_name }}</strong>
                            ({{ item.base_quantity }} {{ item.base_unit_name }})
                        </div>
                    </div>
                </div>
                <p v-if="!props.receipts.length" class="text-xs text-slate-500">Aún no hay recepciones registradas.</p>
            </div>
        </section>

        <BarcodeScannerModal
            :open="scannerOpen"
            title="Escanear código de caja recibida"
            @close="scannerOpen = false"
            @detected="handleBarcodeScan"
        />
    </AppLayout>
</template>
