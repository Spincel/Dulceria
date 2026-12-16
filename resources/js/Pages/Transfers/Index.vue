<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    Camera,
    CheckCircle2,
    Clock,
    Minus,
    PackageCheck,
    Plus,
    ScanBarcode,
    Send,
    Trash2,
    Truck,
    User,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    transfers: Array,
    locations: Array,
    vehicles: Array,
    products: Array,
    stocksByLocation: Object,
});

const warehouse = props.locations.find((l) => l.is_central_warehouse) || props.locations[0];
const branch = props.locations.find((l) => !l.is_central_warehouse) || props.locations[1] || props.locations[0];

const nowLocalInput = () => {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    return d.toISOString().slice(0, 16);
};

const activeTab = ref('transfer'); // 'transfer' | 'fleet'
const statusFilter = ref('all');
const scanInput = ref('');
const scannerOpen = ref(false);
const lastScanNotice = ref('');

const form = useForm({
    from_location_id: warehouse?.id || '',
    to_location_id: branch?.id || '',
    vehicle_id: props.vehicles[0]?.id || '',
    driver_name: props.vehicles[0]?.driver_default || '',
    vehicle_snapshot: '',
    dispatched_at: nowLocalInput(),
    dispatch_immediately: true,
    notes: '',
    items: [],
});

// Alta rápida de vehículo desde Traspasos (modal + pestaña Flotilla)
const showVehicleModal = ref(false);
const vehicleForm = useForm({
    name: '',
    plate: '',
    brand: '',
    model: '',
    driver_default: '',
});

const submitNewVehicle = (closeModal = true) => {
    const submittedPlate = vehicleForm.plate.trim().toUpperCase();
    vehicleForm.post('/vehicles', {
        preserveScroll: true,
        onSuccess: () => {
            const created = props.vehicles.find((v) => v.plate.toUpperCase() === submittedPlate);
            if (created) {
                form.vehicle_id = created.id;
                form.driver_name = created.driver_default || form.driver_name;
            }
            vehicleForm.reset();
            if (closeModal) {
                showVehicleModal.value = false;
            }
        },
    });
};

const onVehicleChange = () => {
    const v = props.vehicles.find((item) => item.id === Number(form.vehicle_id));
    if (v) {
        form.driver_name = v.driver_default || form.driver_name;
        form.vehicle_snapshot = '';
    }
};

const swapLocations = () => {
    const prevFrom = form.from_location_id;
    form.from_location_id = form.to_location_id;
    form.to_location_id = prevFrom;
};

const getProduct = (id) => props.products.find((p) => p.id === Number(id));
const getPresentation = (productId, presId) =>
    getProduct(productId)?.presentations.find((pr) => pr.id === Number(presId));

const stockInLocation = (locationId, productId) => {
    const locStocks = props.stocksByLocation?.[locationId] || {};
    return Number(locStocks[productId] || 0);
};

const addManualRow = () => {
    const firstProduct = props.products[0];
    const firstPres = firstProduct?.presentations[0];
    if (!firstProduct || !firstPres) return;
    form.items.push({ product_id: firstProduct.id, presentation_id: firstPres.id, quantity: 1 });
};

const onProductChange = (row) => {
    const product = getProduct(row.product_id);
    if (product?.presentations[0]) {
        row.presentation_id = product.presentations[0].id;
    }
};

const removeRow = (idx) => {
    form.items.splice(idx, 1);
};

const handleBarcodeScan = (rawCode) => {
    const code = (rawCode || '').trim();
    if (!code) return;

    let matchedProd = null;
    let matchedPres = null;

    for (const p of props.products) {
        const found = p.presentations.find((pr) => pr.barcode === code) || (p.sku.toUpperCase() === code.toUpperCase() ? p.presentations[0] : null);
        if (found) {
            matchedProd = p;
            matchedPres = found;
            break;
        }
    }

    if (!matchedProd || !matchedPres) {
        lastScanNotice.value = `Código ${code} no encontrado en catálogo.`;
        return;
    }

    const existing = form.items.find(
        (r) => Number(r.product_id) === matchedProd.id && Number(r.presentation_id) === matchedPres.id
    );

    if (existing) {
        existing.quantity = Number(existing.quantity || 0) + 1;
        lastScanNotice.value = `+1 ${matchedProd.name} (${matchedPres.name}) • Total: ${existing.quantity}`;
    } else {
        form.items.push({
            product_id: matchedProd.id,
            presentation_id: matchedPres.id,
            quantity: 1,
        });
        lastScanNotice.value = `Agregado al traspaso: ${matchedProd.name} (${matchedPres.name})`;
    }
};

useBarcodeScanner((code) => {
    if (activeTab.value === 'transfer' && !showVehicleModal.value) {
        handleBarcodeScan(code);
    }
});

const submitManualScan = () => {
    handleBarcodeScan(scanInput.value);
    scanInput.value = '';
};

const totalUnitsToSend = computed(() =>
    form.items.reduce((sum, row) => {
        const factor = getPresentation(row.product_id, row.presentation_id)?.conversion_factor || 1;
        return sum + Number(row.quantity || 0) * factor;
    }, 0)
);

const submit = () => {
    form.post('/transfers', {
        onSuccess: () => {
            form.notes = '';
            form.items = [];
            lastScanNotice.value = '';
        },
    });
};

// Modal rápido para enviar traspaso que estaba en "Solicitado"
const dispatchModalTransfer = ref(null);
const dispatchForm = useForm({
    vehicle_id: props.vehicles[0]?.id || '',
    driver_name: props.vehicles[0]?.driver_default || '',
    vehicle_snapshot: '',
    dispatched_at: nowLocalInput(),
});

const openDispatchModal = (transfer) => {
    dispatchModalTransfer.value = transfer;
    dispatchForm.vehicle_id = transfer.vehicle_id || props.vehicles[0]?.id || '';
    dispatchForm.driver_name = transfer.driver_name || props.vehicles[0]?.driver_default || '';
    dispatchForm.vehicle_snapshot = transfer.vehicle_snapshot || '';
    dispatchForm.dispatched_at = nowLocalInput();
};

const onDispatchVehicleChange = () => {
    const v = props.vehicles.find((item) => item.id === Number(dispatchForm.vehicle_id));
    if (v) {
        dispatchForm.driver_name = v.driver_default || dispatchForm.driver_name;
    }
};

const confirmDispatch = () => {
    dispatchForm.post(`/transfers/${dispatchModalTransfer.value.id}/dispatch`, {
        preserveScroll: true,
        onSuccess: () => {
            dispatchModalTransfer.value = null;
        },
    });
};

const receiveTransfer = (id) => router.post(`/transfers/${id}/receive`, {}, { preserveScroll: true });

const countsByStatus = computed(() => ({
    all: props.transfers.length,
    requested: props.transfers.filter((t) => t.status === 'requested').length,
    in_transit: props.transfers.filter((t) => t.status === 'in_transit').length,
    received: props.transfers.filter((t) => t.status === 'received').length,
}));

const filteredTransfers = computed(() => {
    if (statusFilter.value === 'all') return props.transfers;
    return props.transfers.filter((t) => t.status === statusFilter.value);
});

const statusMap = {
    requested: { label: 'Solicitado', cls: 'bg-slate-100 text-slate-700 ring-1 ring-slate-200', step: 1 },
    in_transit: { label: 'En Tránsito', cls: 'bg-amber-50 text-amber-800 ring-1 ring-amber-200', step: 2 },
    received: { label: 'Recibido', cls: 'bg-emerald-50 text-emerald-800 ring-1 ring-emerald-200', step: 3 },
    cancelled: { label: 'Cancelado', cls: 'bg-rose-50 text-rose-800 ring-1 ring-rose-200', step: 0 },
};
</script>

<template>
    <Head title="Traspasos y Flotilla" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Traspasos, Salidas y Flotilla</h1>
                <p class="text-xs text-slate-500">Envía mercancía entre Almacén y Sucursales controlando vehículo, chofer y horarios</p>
            </div>
        </template>

        <!-- Encabezado visual + pestañas -->
        <section class="rounded-2xl bg-gradient-to-r from-slate-900 via-indigo-900 to-violet-900 p-5 text-white shadow-sm">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="space-y-1">
                    <div class="flex items-center gap-2 text-xs text-violet-200">
                        <Truck class="h-4 w-4 text-amber-300" />
                        <span>Flujo controlado: Solicitado → En Tránsito → Recibido</span>
                    </div>
                    <h2 class="text-xl font-bold">
                        {{ countsByStatus.in_transit }} {{ countsByStatus.in_transit === 1 ? 'unidad en tránsito ahora' : 'unidades en tránsito ahora' }}
                    </h2>
                    <p class="text-xs text-slate-300">
                        {{ props.vehicles.length }} vehículos en flotilla • {{ countsByStatus.received }} entregas confirmadas
                    </p>
                </div>

                <div class="inline-flex rounded-xl bg-white/10 p-1 text-xs font-semibold backdrop-blur">
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 transition"
                        :class="activeTab === 'transfer' ? 'bg-white text-slate-900 shadow-xs' : 'text-white/80 hover:text-white'"
                        @click="activeTab = 'transfer'"
                    >
                        <ArrowLeftRight class="h-3.5 w-3.5" />
                        Traspasos ({{ countsByStatus.all }})
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 transition"
                        :class="activeTab === 'fleet' ? 'bg-white text-slate-900 shadow-xs' : 'text-white/80 hover:text-white'"
                        @click="activeTab = 'fleet'"
                    >
                        <Truck class="h-3.5 w-3.5" />
                        Flotilla ({{ props.vehicles.length }})
                    </button>
                </div>
            </div>
        </section>

        <!-- PESTAÑA 1: TRASPASOS -->
        <template v-if="activeTab === 'transfer'">
            <!-- KPIs filtro rápido -->
            <section class="grid gap-3 grid-cols-2 sm:grid-cols-4">
                <button
                    type="button"
                    class="rounded-2xl border p-3.5 text-left transition bg-white"
                    :class="statusFilter === 'all' ? 'border-violet-600 ring-2 ring-violet-600/20' : 'border-slate-200 hover:border-slate-300'"
                    @click="statusFilter = 'all'"
                >
                    <p class="text-[11px] font-semibold uppercase text-slate-500">Todos</p>
                    <p class="mt-1 text-xl font-bold text-slate-900">{{ countsByStatus.all }}</p>
                </button>
                <button
                    type="button"
                    class="rounded-2xl border p-3.5 text-left transition bg-white"
                    :class="statusFilter === 'requested' ? 'border-slate-600 ring-2 ring-slate-600/20' : 'border-slate-200 hover:border-slate-300'"
                    @click="statusFilter = 'requested'"
                >
                    <p class="text-[11px] font-semibold uppercase text-slate-500">Solicitados</p>
                    <p class="mt-1 text-xl font-bold text-slate-700">{{ countsByStatus.requested }}</p>
                </button>
                <button
                    type="button"
                    class="rounded-2xl border p-3.5 text-left transition bg-white"
                    :class="statusFilter === 'in_transit' ? 'border-amber-500 ring-2 ring-amber-500/20' : 'border-slate-200 hover:border-slate-300'"
                    @click="statusFilter = 'in_transit'"
                >
                    <p class="text-[11px] font-semibold uppercase text-amber-700">En Tránsito</p>
                    <p class="mt-1 text-xl font-bold text-amber-700">{{ countsByStatus.in_transit }}</p>
                </button>
                <button
                    type="button"
                    class="rounded-2xl border p-3.5 text-left transition bg-white"
                    :class="statusFilter === 'received' ? 'border-emerald-600 ring-2 ring-emerald-600/20' : 'border-slate-200 hover:border-slate-300'"
                    @click="statusFilter = 'received'"
                >
                    <p class="text-[11px] font-semibold uppercase text-emerald-700">Recibidos</p>
                    <p class="mt-1 text-xl font-bold text-emerald-700">{{ countsByStatus.received }}</p>
                </button>
            </section>

            <!-- Nuevo Traspaso -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-5 shadow-xs">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <PackageCheck class="h-4 w-4 text-violet-600" />
                        Armar Nuevo Traspaso
                    </h2>
                    <span class="rounded-full bg-violet-50 px-3 py-1 text-xs font-bold text-violet-700 ring-1 ring-violet-200">
                        Total carga: {{ totalUnitsToSend }} unidades base
                    </span>
                </div>

                <form class="space-y-4" @submit.prevent="submit">
                    <!-- Origen <-> Destino -->
                    <div class="grid gap-3 md:grid-cols-11 items-end bg-slate-50 p-3.5 rounded-xl border border-slate-200/80">
                        <div class="md:col-span-5">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">1. Origen (Sale mercancía)</label>
                            <select v-model="form.from_location_id" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">
                                <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                            </select>
                        </div>

                        <div class="md:col-span-1 flex justify-center">
                            <button
                                type="button"
                                title="Intercambiar origen y destino"
                                class="rounded-xl border border-slate-300 bg-white p-2 text-slate-600 hover:bg-violet-50 hover:text-violet-700 transition"
                                @click="swapLocations"
                            >
                                <ArrowLeftRight class="h-4 w-4" />
                            </button>
                        </div>

                        <div class="md:col-span-5">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">2. Destino (Recibe mercancía)</label>
                            <select v-model="form.to_location_id" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">
                                <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                            </select>
                        </div>
                    </div>

                    <!-- Vehículo con botón + Nuevo ahí mismo, Chofer y Hora Salida -->
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="text-xs font-semibold text-slate-700 flex items-center gap-1">
                                    <Truck class="h-3.5 w-3.5 text-amber-600" /> Vehículo / Placas
                                </label>
                                <button
                                    type="button"
                                    class="text-[11px] font-bold text-violet-600 hover:underline"
                                    @click="showVehicleModal = true"
                                >
                                    + Nuevo vehículo
                                </button>
                            </div>
                            <select v-model="form.vehicle_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white font-medium" @change="onVehicleChange">
                                <option value="">Escribir vehículo manual...</option>
                                <option v-for="v in props.vehicles" :key="v.id" :value="v.id">
                                    {{ v.name }} ({{ v.plate }} • {{ v.model }})
                                </option>
                            </select>
                            <input
                                v-if="!form.vehicle_id"
                                v-model="form.vehicle_snapshot"
                                type="text"
                                placeholder="Ej. Nissan NP300 • Placas JAL-123"
                                class="mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-1.5 text-xs"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1 flex items-center gap-1">
                                <User class="h-3.5 w-3.5 text-sky-600" /> Chofer
                            </label>
                            <input v-model="form.driver_name" type="text" placeholder="Nombre del chofer" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1 flex items-center gap-1">
                                <Clock class="h-3.5 w-3.5 text-violet-600" /> Fecha y Hora de Salida
                            </label>
                            <input v-model="form.dispatched_at" type="datetime-local" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Notas / Observaciones</label>
                            <input v-model="form.notes" type="text" placeholder="Surtido semanal / Urgente" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                    </div>

                    <!-- Escáner USB / Cámara -->
                    <div class="rounded-xl bg-violet-50/70 border border-violet-200 p-3 space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="relative flex-1 min-w-[230px]">
                                <ScanBarcode class="h-4 w-4 text-violet-600 absolute left-3 top-1/2 -translate-y-1/2" />
                                <input
                                    v-model="scanInput"
                                    type="text"
                                    placeholder="Escanea cajas con lector USB (automático) para armar el traspaso..."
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
                            <button type="button" class="rounded-xl bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800" @click="submitManualScan">
                                + Agregar Código
                            </button>
                            <button type="button" class="inline-flex items-center gap-1 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="addManualRow">
                                <Plus class="h-3.5 w-3.5" /> Agregar Manual
                            </button>
                        </div>
                        <p v-if="lastScanNotice" class="text-xs font-medium text-violet-900">{{ lastScanNotice }}</p>
                    </div>

                    <!-- Tabla Origen vs Destino -->
                    <div v-if="form.items.length" class="overflow-x-auto border border-slate-200 rounded-xl">
                        <table class="min-w-full text-xs">
                            <thead class="bg-slate-100 text-left text-slate-600">
                                <tr>
                                    <th class="p-2.5 font-semibold">Producto y Presentación</th>
                                    <th class="p-2.5 font-semibold text-right">Disp. Origen</th>
                                    <th class="p-2.5 font-semibold text-right">En Destino</th>
                                    <th class="p-2.5 font-semibold text-center">Enviar</th>
                                    <th class="p-2.5 font-semibold text-right">Unid. Base</th>
                                    <th class="p-2.5"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="(row, idx) in form.items" :key="idx" class="hover:bg-slate-50">
                                    <td class="p-2.5 space-y-1 min-w-[240px]">
                                        <select v-model="row.product_id" class="w-full rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white font-semibold" @change="onProductChange(row)">
                                            <option v-for="p in props.products" :key="p.id" :value="p.id">{{ p.name }}</option>
                                        </select>
                                        <select v-model="row.presentation_id" class="w-full rounded-lg border border-slate-200 px-2 py-1 text-[11px] bg-slate-50">
                                            <option v-for="pr in getProduct(row.product_id)?.presentations || []" :key="pr.id" :value="pr.id">
                                                {{ pr.name }} ({{ pr.conversion_factor }}x)
                                            </option>
                                        </select>
                                    </td>
                                    <td class="p-2.5 text-right font-bold" :class="stockInLocation(form.from_location_id, row.product_id) <= 0 ? 'text-rose-600' : 'text-slate-800'">
                                        {{ stockInLocation(form.from_location_id, row.product_id) }}
                                    </td>
                                    <td class="p-2.5 text-right text-sky-700 font-semibold">
                                        {{ stockInLocation(form.to_location_id, row.product_id) }}
                                    </td>
                                    <td class="p-2.5">
                                        <div class="flex items-center justify-center gap-1">
                                            <button type="button" class="rounded border border-slate-300 p-1 hover:bg-slate-100" @click="row.quantity = Math.max(1, Number(row.quantity || 1) - 1)">
                                                <Minus class="h-3 w-3" />
                                            </button>
                                            <input v-model.number="row.quantity" type="number" min="1" required class="w-16 rounded-lg border border-slate-300 px-2 py-1 text-center font-bold" />
                                            <button type="button" class="rounded border border-slate-300 p-1 hover:bg-slate-100" @click="row.quantity = Number(row.quantity || 0) + 1">
                                                <Plus class="h-3 w-3" />
                                            </button>
                                        </div>
                                    </td>
                                    <td class="p-2.5 text-right font-bold" :class="(row.quantity * (getPresentation(row.product_id, row.presentation_id)?.conversion_factor || 1)) > stockInLocation(form.from_location_id, row.product_id) ? 'text-rose-600' : 'text-violet-700'">
                                        {{ row.quantity * (getPresentation(row.product_id, row.presentation_id)?.conversion_factor || 1) }}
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

                    <div v-else class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-xs text-slate-500">
                        Escanea cajas con tu lector USB o haz clic en <strong>+ Agregar Manual</strong> para armar la carga del vehículo.
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 bg-slate-50 px-3 py-2 rounded-xl">
                            <input v-model="form.dispatch_immediately" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                            Registrar salida inmediata (descuenta de origen y pasa a "En Tránsito")
                        </label>

                        <button
                            type="submit"
                            :disabled="form.processing || !form.items.length"
                            class="rounded-xl bg-violet-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-50"
                        >
                            {{ form.dispatch_immediately ? 'Registrar y Dar Salida a Ruta' : 'Guardar como Solicitado' }}
                        </button>
                    </div>
                </form>
            </section>

            <!-- Historial con Línea de Tiempo -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <h2 class="text-sm font-bold text-slate-900">Historial y Seguimiento en Ruta ({{ filteredTransfers.length }})</h2>

                <div class="space-y-3">
                    <div v-for="t in filteredTransfers" :key="t.id" class="rounded-2xl border border-slate-200 p-4 space-y-3 hover:border-violet-200 transition">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2 text-sm">
                                    <span class="font-mono font-bold text-slate-900">{{ t.folio }}</span>
                                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusMap[t.status]?.cls">
                                        {{ statusMap[t.status]?.label || t.status }}
                                    </span>
                                    <span class="text-xs text-slate-700">
                                        <strong>{{ t.from_location_name }}</strong> → <strong>{{ t.to_location_name }}</strong>
                                    </span>
                                </div>

                                <div class="flex flex-wrap gap-3 text-xs text-slate-500">
                                    <span v-if="t.vehicle_snapshot" class="inline-flex items-center gap-1 text-slate-700 font-medium">
                                        <Truck class="h-3.5 w-3.5 text-violet-600" /> {{ t.vehicle_snapshot }}
                                    </span>
                                    <span v-if="t.driver_name" class="inline-flex items-center gap-1 text-slate-700 font-medium">
                                        <User class="h-3.5 w-3.5 text-sky-600" /> {{ t.driver_name }}
                                    </span>
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                <button
                                    v-if="t.status === 'requested'"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-xl bg-amber-600 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-amber-700"
                                    @click="openDispatchModal(t)"
                                >
                                    <Send class="h-3.5 w-3.5" /> Dar Salida
                                </button>
                                <button
                                    v-if="t.status === 'in_transit'"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-xl bg-emerald-600 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
                                    @click="receiveTransfer(t.id)"
                                >
                                    <CheckCircle2 class="h-3.5 w-3.5" /> Confirmar Llegada
                                </button>
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-2.5 text-[11px]">
                            <div class="flex items-center gap-1.5" :class="statusMap[t.status]?.step >= 1 ? 'text-slate-900 font-semibold' : 'text-slate-400'">
                                <span class="h-2 w-2 rounded-full bg-slate-600" />
                                <span>Solicitado: {{ t.created_at }}</span>
                            </div>
                            <div class="flex items-center gap-1.5" :class="statusMap[t.status]?.step >= 2 ? 'text-amber-800 font-semibold' : 'text-slate-400'">
                                <span class="h-2 w-2 rounded-full" :class="statusMap[t.status]?.step >= 2 ? 'bg-amber-500' : 'bg-slate-300'" />
                                <span>Salió: {{ t.dispatched_at || 'Pendiente' }}</span>
                            </div>
                            <div class="flex items-center gap-1.5" :class="statusMap[t.status]?.step >= 3 ? 'text-emerald-800 font-semibold' : 'text-slate-400'">
                                <span class="h-2 w-2 rounded-full" :class="statusMap[t.status]?.step >= 3 ? 'bg-emerald-500' : 'bg-slate-300'" />
                                <span>Llegó: {{ t.received_at || 'Pendiente' }}</span>
                            </div>
                        </div>

                        <div class="grid gap-1 text-xs text-slate-600 sm:grid-cols-2">
                            <div v-for="item in t.items" :key="item.id">
                                • {{ item.product_name }}: <strong>{{ item.quantity }} × {{ item.presentation_name }}</strong>
                                ({{ item.base_quantity }} {{ item.base_unit_name }})
                            </div>
                        </div>
                    </div>

                    <p v-if="!filteredTransfers.length" class="text-xs text-slate-500">No hay traspasos en esta categoría.</p>
                </div>
            </section>
        </template>

        <!-- PESTAÑA 2: FLOTILLA DE VEHÍCULOS AHÍ MISMO EN TRASPASOS -->
        <section v-else class="grid gap-6 lg:grid-cols-3">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4 h-fit">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Plus class="h-4 w-4 text-violet-600" />
                    Registrar Vehículo en Flotilla
                </h2>
                <form class="space-y-3" @submit.prevent="submitNewVehicle(false)">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Nombre / Unidad *</label>
                        <input v-model="vehicleForm.name" type="text" required placeholder="Ej. Camioneta Reparto #3" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Placas *</label>
                        <input v-model="vehicleForm.plate" type="text" required placeholder="Ej. JAL-9921" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-mono uppercase" />
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Marca</label>
                            <input v-model="vehicleForm.brand" type="text" placeholder="Nissan" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Modelo / Año</label>
                            <input v-model="vehicleForm.model" type="text" placeholder="NP300 2024" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Chofer Habitual</label>
                        <input v-model="vehicleForm.driver_default" type="text" placeholder="Nombre del chofer" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <button type="submit" :disabled="vehicleForm.processing" class="w-full rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700">
                        Guardar Vehículo
                    </button>
                </form>
            </div>

            <div class="lg:col-span-2 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Truck class="h-4 w-4 text-amber-600" />
                    Vehículos Registrados ({{ props.vehicles.length }})
                </h2>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="v in props.vehicles" :key="v.id" class="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <p class="font-bold text-slate-900 text-sm">{{ v.name }}</p>
                            <span class="rounded-lg bg-white px-2.5 py-0.5 text-xs font-mono font-bold text-violet-700 ring-1 ring-slate-200">
                                {{ v.plate }}
                            </span>
                        </div>
                        <p class="text-xs text-slate-600">{{ v.brand || 'Sin marca' }} • {{ v.model || 'Sin modelo' }}</p>
                        <div class="flex items-center justify-between pt-2 border-t border-slate-200/70 text-xs">
                            <span class="text-slate-500">Chofer: <strong class="text-slate-800">{{ v.driver_default || 'Sin asignar' }}</strong></span>
                            <button
                                type="button"
                                class="font-semibold text-violet-700 hover:underline"
                                @click="form.vehicle_id = v.id; onVehicleChange(); activeTab = 'transfer'"
                            >
                                Usar en traspaso →
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Modal rápido: Registrar Vehículo sin salir del formulario de traspaso -->
        <div v-if="showVehicleModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900 flex items-center gap-2">
                        <Truck class="h-4 w-4 text-violet-600" />
                        Registrar Nuevo Vehículo
                    </h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="showVehicleModal = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitNewVehicle(true)">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Nombre / Unidad *</label>
                        <input v-model="vehicleForm.name" type="text" required placeholder="Ej. Camioneta Reparto #3" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Placas *</label>
                        <input v-model="vehicleForm.plate" type="text" required placeholder="Ej. JAL-9921" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-mono uppercase" />
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Marca</label>
                            <input v-model="vehicleForm.brand" type="text" placeholder="Nissan" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Modelo / Año</label>
                            <input v-model="vehicleForm.model" type="text" placeholder="NP300 2024" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Chofer Habitual</label>
                        <input v-model="vehicleForm.driver_default" type="text" placeholder="Nombre del chofer" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="showVehicleModal = false">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="vehicleForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-700">
                            Guardar y Seleccionar
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal para asignar Vehículo / Chofer / Hora al dar salida -->
        <div v-if="dispatchModalTransfer" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900">Dar Salida a Ruta — {{ dispatchModalTransfer.folio }}</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="dispatchModalTransfer = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="confirmDispatch">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Vehículo</label>
                        <select v-model="dispatchForm.vehicle_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white" @change="onDispatchVehicleChange">
                            <option value="">Manual (escribir placas/modelo)</option>
                            <option v-for="v in props.vehicles" :key="v.id" :value="v.id">
                                {{ v.name }} ({{ v.plate }} • {{ v.model }})
                            </option>
                        </select>
                        <input
                            v-if="!dispatchForm.vehicle_id"
                            v-model="dispatchForm.vehicle_snapshot"
                            type="text"
                            placeholder="Ej. Nissan NP300 • Placas JAL-123"
                            class="mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Chofer</label>
                        <input v-model="dispatchForm.driver_name" type="text" placeholder="Nombre del chofer" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Fecha y Hora de Salida</label>
                        <input v-model="dispatchForm.dispatched_at" type="datetime-local" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="dispatchModalTransfer = null">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="dispatchForm.processing" class="rounded-xl bg-amber-600 px-4 py-2 text-xs font-semibold text-white hover:bg-amber-700">
                            Confirmar Salida (En Tránsito)
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <BarcodeScannerModal
            :open="scannerOpen"
            title="Escanear código para agregar al traspaso"
            @close="scannerOpen = false"
            @detected="handleBarcodeScan"
        />
    </AppLayout>
</template>
