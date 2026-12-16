<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Database, Download, FileSpreadsheet, Info, Plus, Search, Upload } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    locations: Array,
    referenceCount: Number,
    references: Array,
    refSearch: String,
});

const selectedFile = ref(null);
const previewData = ref(null);
const previewLoading = ref(false);
const previewError = ref('');
const refSearchInput = ref(props.refSearch || '');

const executeForm = useForm({
    token: '',
    selected_table: '',
    mode: 'products',
    location_id: props.locations[0]?.id || '',
    source_name: 'Respaldo WinCaja / WinVenta / Excel',
    mapping: {},
});

const fieldLabels = [
    { key: 'name', label: 'Nombre del Producto *' },
    { key: 'sku', label: 'SKU / Clave interna' },
    { key: 'barcode', label: 'Código de Barras (unidad base)' },
    { key: 'brand', label: 'Marca' },
    { key: 'category', label: 'Categoría' },
    { key: 'base_unit', label: 'Unidad Base (ej. BOLSA CON 30 PIEZA)' },
    { key: 'base_cost', label: 'Costo Maestro' },
    { key: 'price_public', label: 'Precio Público' },
    { key: 'price_wholesale', label: 'Precio Mayoreo' },
    { key: 'price_zone', label: 'Precio Vendedor Zona' },
    { key: 'box_name', label: 'Presentación Caja / Cartón (opcional)' },
    { key: 'box_factor', label: 'Factor Caja (ej. 20)' },
    { key: 'box_barcode', label: 'Código de Barras Caja' },
    { key: 'box_price_public', label: 'Precio Público Caja' },
    { key: 'initial_stock', label: 'Existencia Inicial (unidades base)' },
];

const getCsrfToken = () => {
    const raw = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];
    return raw ? decodeURIComponent(raw) : '';
};

const onFileSelect = (e) => {
    selectedFile.value = e.target.files?.[0] || null;
    previewError.value = '';
};

const uploadAndPreview = async () => {
    if (!selectedFile.value) return;
    previewLoading.value = true;
    previewError.value = '';

    try {
        const body = new FormData();
        body.append('file', selectedFile.value);

        const res = await fetch('/catalog/import/preview', {
            method: 'POST',
            headers: {
                'X-XSRF-TOKEN': getCsrfToken(),
                Accept: 'application/json',
            },
            body,
        });

        const data = await res.json();
        if (!res.ok) {
            previewError.value = data.message || 'No se pudo leer el archivo o respaldo.';
            return;
        }

        previewData.value = data;
        executeForm.token = data.token;
        executeForm.selected_table = data.selected_table || '';
        executeForm.mapping = { ...data.suggested_mapping };
    } catch {
        previewError.value = 'Error al subir el archivo para vista previa.';
    } finally {
        previewLoading.value = false;
    }
};

const onTableChange = async () => {
    if (!previewData.value?.token || !executeForm.selected_table) return;
    previewLoading.value = true;
    previewError.value = '';

    try {
        const res = await fetch('/catalog/import/select-table', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': getCsrfToken(),
                Accept: 'application/json',
            },
            body: JSON.stringify({
                token: previewData.value.token,
                table: executeForm.selected_table,
            }),
        });

        const data = await res.json();
        if (!res.ok) {
            previewError.value = data.message || 'No se pudo leer la tabla seleccionada.';
            return;
        }

        previewData.value = {
            ...previewData.value,
            ...data,
        };
        executeForm.mapping = { ...data.suggested_mapping };
    } finally {
        previewLoading.value = false;
    }
};

const submitImport = () => {
    executeForm.post('/catalog/import/execute', {
        onSuccess: () => {
            previewData.value = null;
            selectedFile.value = null;
        },
    });
};

const searchReference = () => {
    router.get('/catalog/import', {
        ref_search: refSearchInput.value || undefined,
    }, { preserveState: true, replace: true });
};
</script>

<template>
    <Head title="Importar BD y Respaldos" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Importar BD Actual (WinCaja / WinMenu / WinVenta / Excel)</h1>
                <p class="text-xs text-slate-500">Sube directo tu respaldo Access (.mdb/.accdb), .zip, Excel (.xlsx/.xls), .sql o CSV</p>
            </div>
        </template>

        <!-- Paso 1: Subir Respaldo o Excel/CSV -->
        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                        <Database class="h-5 w-5 text-violet-600" />
                        1. Selecciona tu respaldo o archivo de catálogo
                    </h2>
                    <p class="text-xs text-slate-500">
                        Formatos compatibles: <strong>Access (.mdb / .accdb)</strong>, <strong>Respaldo (.zip)</strong>, <strong>Excel (.xlsx / .xls)</strong>, <strong>SQL (.sql)</strong> y <strong>CSV (.csv)</strong>.
                    </p>
                </div>

                <a
                    href="/catalog/import/template"
                    class="inline-flex items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                >
                    <Download class="h-4 w-4 text-violet-600" />
                    Descargar Plantilla CSV
                </a>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <input
                    type="file"
                    accept=".csv,.txt,.xlsx,.xls,.mdb,.accdb,.zip,.sql"
                    class="block text-sm text-slate-600 file:mr-3 file:rounded-xl file:border-0 file:bg-violet-50 file:px-4 file:py-2 file:text-xs file:font-semibold file:text-violet-700 hover:file:bg-violet-100"
                    @change="onFileSelect"
                />
                <button
                    type="button"
                    :disabled="!selectedFile || previewLoading"
                    class="inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                    @click="uploadAndPreview"
                >
                    <Upload class="h-4 w-4" />
                    {{ previewLoading ? 'Leyendo respaldo...' : 'Leer Tablas y Previsualizar' }}
                </button>
            </div>

            <div class="flex items-start gap-2 rounded-xl bg-sky-50 border border-sky-200/80 px-3.5 py-2.5 text-xs text-sky-900">
                <Info class="h-4 w-4 shrink-0 mt-0.5 text-sky-600" />
                <span>
                    <strong>¿Cómo respalda WinCaja / WinMenu / WinVenta?</strong>
                    Las versiones clásicas usan archivos <strong>Access (.mdb)</strong> o respaldos <strong>(.zip)</strong> que puedes subir aquí directo.
                    Si tu versión reciente usa SQL Server y genera un <strong>.bak</strong>, simplemente exporta el catálogo/existencias desde el sistema a <strong>Excel (.xlsx / .xls)</strong> o script <strong>.sql</strong> y súbelo aquí sin convertir a CSV.
                </span>
            </div>

            <p v-if="previewError" class="text-xs text-rose-600 font-medium">{{ previewError }}</p>
        </section>

        <!-- Paso 2: Selección de tabla (si es MDB/ZIP/SQL/Excel multi-hoja) + Mapeo -->
        <section v-if="previewData" class="rounded-2xl border border-violet-200 bg-white p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div>
                    <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                        <FileSpreadsheet class="h-4 w-4 text-violet-600" />
                        2. Emparejar Columnas: {{ previewData.original_name }}
                    </h2>
                    <p class="text-xs text-slate-500">
                        Formato detectado: <strong class="uppercase">{{ previewData.format }}</strong> • {{ previewData.headers.length }} columnas
                    </p>
                </div>

                <!-- Selector de tabla dentro del respaldo -->
                <div v-if="previewData.tables?.length" class="flex items-center gap-2">
                    <label class="text-xs font-semibold text-slate-700">Tabla / Hoja en el respaldo:</label>
                    <select
                        v-model="executeForm.selected_table"
                        class="rounded-xl border border-violet-300 bg-violet-50 px-3 py-1.5 text-xs font-bold text-violet-900"
                        @change="onTableChange"
                    >
                        <option v-for="tbl in previewData.tables" :key="tbl" :value="tbl">{{ tbl }}</option>
                    </select>
                </div>
            </div>

            <form class="space-y-5" @submit.prevent="submitImport">
                <div class="grid gap-4 md:grid-cols-3 bg-slate-50 p-4 rounded-xl">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">¿Dónde deseas importar?</label>
                        <select v-model="executeForm.mode" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-medium">
                            <option value="products">Directo a Catálogo de Productos (+ Stock)</option>
                            <option value="reference">Catálogo de Referencia (para autocompletar al escanear)</option>
                        </select>
                    </div>

                    <div v-if="executeForm.mode === 'products'">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Ubicación para cargar Stock Inicial (opcional)</label>
                        <select v-model="executeForm.location_id" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                            <option value="">No cargar existencias ahora</option>
                            <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                        </select>
                    </div>

                    <div v-else>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Nombre del Origen / Proveedor</label>
                        <input v-model="executeForm.source_name" type="text" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm" />
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="field in fieldLabels" :key="field.key">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">{{ field.label }}</label>
                        <select
                            v-model="executeForm.mapping[field.key]"
                            class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs"
                        >
                            <option value="">— No importar / Omitir —</option>
                            <option v-for="header in previewData.headers" :key="header" :value="header">
                                {{ header }}
                            </option>
                        </select>
                    </div>
                </div>

                <!-- Vista previa primeras filas -->
                <div class="overflow-x-auto border border-slate-200 rounded-xl">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-100">
                            <tr>
                                <th v-for="h in previewData.headers" :key="h" class="px-3 py-2 text-left font-semibold text-slate-700">
                                    {{ h }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="(row, rIdx) in previewData.sample_rows" :key="rIdx">
                                <td v-for="(cell, cIdx) in row" :key="cIdx" class="px-3 py-2 text-slate-600 whitespace-nowrap">
                                    {{ cell }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="executeForm.processing"
                        class="rounded-xl bg-violet-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-violet-700"
                    >
                        {{ executeForm.processing ? 'Importando...' : 'Ejecutar Importación Ahora' }}
                    </button>
                </div>
            </form>
        </section>

        <!-- Paso 3: Buscador en Catálogo de Referencia subido -->
        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Catálogo de Referencia Guardado ({{ props.referenceCount }})</h2>
                    <p class="text-xs text-slate-500">Busca aquí productos de tu BD anterior o proveedores para darlos de alta con 1 clic</p>
                </div>

                <form class="flex gap-2" @submit.prevent="searchReference">
                    <div class="relative">
                        <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="refSearchInput"
                            type="text"
                            placeholder="Buscar por nombre o código..."
                            class="rounded-xl border border-slate-300 pl-9 pr-3 py-2 text-sm"
                        />
                    </div>
                    <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2 text-sm font-medium text-white">Buscar</button>
                </form>
            </div>

            <div v-if="props.references.length" class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead>
                        <tr class="border-b border-slate-200 text-left text-slate-500">
                            <th class="pb-2 font-semibold">Código Barras / SKU</th>
                            <th class="pb-2 font-semibold">Nombre</th>
                            <th class="pb-2 font-semibold">Categoría</th>
                            <th class="pb-2 font-semibold text-right">Costo</th>
                            <th class="pb-2 font-semibold text-right">Precio Púb.</th>
                            <th class="pb-2 font-semibold text-right">Acción</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="refItem in props.references" :key="refItem.id">
                            <td class="py-2.5 font-mono text-slate-600">{{ refItem.barcode || refItem.sku }}</td>
                            <td class="py-2.5 font-semibold text-slate-900">{{ refItem.name }}</td>
                            <td class="py-2.5 text-slate-600">{{ refItem.category_name || '—' }}</td>
                            <td class="py-2.5 text-right">${{ Number(refItem.base_cost).toFixed(2) }}</td>
                            <td class="py-2.5 text-right font-semibold">${{ Number(refItem.price_public).toFixed(2) }}</td>
                            <td class="py-2.5 text-right">
                                <Link
                                    :href="`/products/create?code=${encodeURIComponent(refItem.barcode || refItem.sku)}`"
                                    class="inline-flex items-center gap-1 rounded-lg bg-violet-50 px-2.5 py-1 font-semibold text-violet-700 hover:bg-violet-100"
                                >
                                    <Plus class="h-3.5 w-3.5" /> Dar de alta
                                </Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-xs text-slate-500">Aún no has guardado registros en el Catálogo de Referencia.</p>
        </section>
    </AppLayout>
</template>
