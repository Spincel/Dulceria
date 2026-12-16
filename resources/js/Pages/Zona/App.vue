<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
    Camera,
    Check,
    CloudOff,
    CloudUpload,
    Download,
    Minus,
    Plus,
    RefreshCw,
    Search,
    ShoppingCart,
    Smartphone,
    Trash2,
    User,
    Wifi,
    WifiOff,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';
import {
    loadOfflineSnapshot,
    queueOfflineOrder,
    saveBootstrapSnapshot,
    syncAllPending,
} from '../../offline/db';

const props = defineProps({
    warehouseName: String,
    warehouseId: Number,
    zones: Array,
    customers: Array,
    products: Array,
    recentOrders: Array,
});

const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const activeTab = ref('order'); // 'order' | 'offline_queue' | 'history'
const productsList = ref(props.products || []);
const customersList = ref(props.customers || []);
const zonesList = ref(props.zones || []);
const pendingOrders = ref([]);
const lastSyncedAt = ref(null);
const syncBusy = ref(false);
const syncMessage = ref('');
const syncWarnings = ref([]);

const selectedZoneId = ref('');
const customerSearch = ref('');
const selectedCustomerId = ref(customersList.value[0]?.id || '');
const productSearch = ref('');
const scannerOpen = ref(false);
const selectedPresentationByProduct = reactive({});

const cart = ref([]);
const paymentTerms = ref('cash');
const initialPayment = ref(0);
const paymentMethod = ref('cash');
const orderNotes = ref('');

const generateUuid = () => {
    if (typeof crypto !== 'undefined' && crypto.randomUUID) {
        return crypto.randomUUID();
    }
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        const v = c === 'x' ? r : (r & 0x3) | 0x8;
        return v.toString(16);
    });
};

const refreshLocalCache = async () => {
    const snap = await loadOfflineSnapshot();
    if (snap.products.length) productsList.value = snap.products;
    if (snap.customers.length) customersList.value = snap.customers;
    if (snap.zones.length) zonesList.value = snap.zones;
    pendingOrders.value = snap.pendingOrders;
    lastSyncedAt.value = snap.lastSyncedAt;
};

const downloadCatalogForOffline = async () => {
    if (!navigator.onLine) {
        syncMessage.value = 'Sin internet: usando última copia guardada en el dispositivo.';
        return;
    }

    syncBusy.value = true;
    try {
        const res = await fetch('/api/zona/bootstrap');
        const payload = await res.json();
        await saveBootstrapSnapshot(payload);
        await refreshLocalCache();
        syncMessage.value = `Catálogo (${payload.products.length} productos) y clientes (${payload.customers.length}) guardados para uso sin internet.`;
    } catch {
        syncMessage.value = 'No se pudo descargar el catálogo; trabajando con copia local.';
    } finally {
        syncBusy.value = false;
    }
};

const runSyncQueue = async () => {
    if (!navigator.onLine) {
        syncMessage.value = 'Aún sin conexión. Los pedidos siguen seguros en este celular.';
        return;
    }

    syncBusy.value = true;
    syncWarnings.value = [];
    try {
        const result = await syncAllPending();
        await refreshLocalCache();
        if (result.syncedCount > 0) {
            syncMessage.value = `Sincronizados ${result.syncedCount} registro(s) y enviados a Almacén General.`;
            syncWarnings.value = result.warnings || [];
            router.reload({ only: ['recentOrders', 'products', 'customers'] });
        } else {
            syncMessage.value = 'No hay registros pendientes por sincronizar.';
        }
    } catch (e) {
        syncMessage.value = e.message || 'Error al sincronizar.';
    } finally {
        syncBusy.value = false;
    }
};

const handleOnline = async () => {
    isOnline.value = true;
    await runSyncQueue();
    await downloadCatalogForOffline();
};

const handleOffline = () => {
    isOnline.value = false;
    syncMessage.value = 'Modo Sin Conexión activo: puedes seguir levantando pedidos normalmente.';
};

onMounted(async () => {
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);

    if (navigator.onLine && props.products?.length) {
        await saveBootstrapSnapshot({
            synced_at: new Date().toISOString(),
            warehouse_id: props.warehouseId,
            warehouse_name: props.warehouseName,
            zones: props.zones,
            products: props.products,
            customers: props.customers,
        });
    }
    await refreshLocalCache();
});

onUnmounted(() => {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
});

const selectedCustomer = computed(() =>
    customersList.value.find((c) => Number(c.id) === Number(selectedCustomerId.value))
);

const filteredCustomers = computed(() => {
    const q = customerSearch.value.trim().toLowerCase();
    return customersList.value.filter((c) => {
        if (selectedZoneId.value && Number(c.zone_id) !== Number(selectedZoneId.value)) return false;
        if (!q) return true;
        return (
            c.name.toLowerCase().includes(q) ||
            (c.address || '').toLowerCase().includes(q) ||
            (c.phone || '').includes(q)
        );
    });
});

const filteredProducts = computed(() => {
    const q = productSearch.value.trim().toLowerCase();
    if (!q) return productsList.value;
    return productsList.value.filter(
        (p) =>
            p.name.toLowerCase().includes(q) ||
            p.sku.toLowerCase().includes(q) ||
            p.presentations.some((pr) => (pr.barcode || '').toLowerCase().includes(q))
    );
});

const getSelectedPresentation = (product) => {
    const id = selectedPresentationByProduct[product.id];
    return product.presentations.find((p) => p.id === id) || product.presentations[0];
};

const priceForCustomer = (presentation) => {
    const tier = selectedCustomer.value?.price_tier || 'zone';
    if (tier === 'wholesale') return Number(presentation.price_wholesale);
    if (tier === 'public') return Number(presentation.price_public);
    return Number(presentation.price_zone);
};

const addToCart = (product, presentation = null) => {
    const pres = presentation || getSelectedPresentation(product);
    if (!pres) return;

    const unitPrice = priceForCustomer(pres);
    const existing = cart.value.find(
        (item) => item.product_id === product.id && item.presentation_id === pres.id
    );

    if (existing) {
        existing.quantity += 1;
    } else {
        cart.value.push({
            product_id: product.id,
            product_name: product.name,
            presentation_id: pres.id,
            presentation_name: pres.name,
            factor: pres.conversion_factor,
            unit_price: unitPrice,
            quantity: 1,
        });
    }
};

const handleScan = (code) => {
    const clean = (code || '').trim();
    if (!clean) return;
    for (const p of productsList.value) {
        const pres = p.presentations.find((pr) => pr.barcode === clean) || (p.sku.toUpperCase() === clean.toUpperCase() ? p.presentations[0] : null);
        if (pres) {
            addToCart(p, pres);
            syncMessage.value = `+1 ${p.name} (${pres.name}) agregado al pedido.`;
            return;
        }
    }
    productSearch.value = clean;
};

useBarcodeScanner((code) => {
    if (activeTab.value === 'order') {
        handleScan(code);
    }
});

const cartTotal = computed(() =>
    cart.value.reduce((sum, item) => sum + item.quantity * item.unit_price, 0)
);

const submitOrder = async () => {
    if (!selectedCustomer.value || !cart.value.length) return;

    const clientUuid = generateUuid();
    const payload = {
        client_uuid: clientUuid,
        customer_id: selectedCustomer.value.id,
        customer_name: selectedCustomer.value.name,
        warehouse_location_id: props.warehouseId,
        payment_terms: paymentTerms.value,
        initial_payment: Number(initialPayment.value || 0),
        payment_method: paymentMethod.value,
        payment_uuid: Number(initialPayment.value || 0) > 0 ? generateUuid() : null,
        ordered_at: new Date().toISOString(),
        notes: orderNotes.value,
        total_amount: cartTotal.value,
        items: cart.value.map((c) => ({
            product_id: c.product_id,
            product_name: c.product_name,
            presentation_id: c.presentation_id,
            presentation_name: c.presentation_name,
            quantity: c.quantity,
            unit_price: c.unit_price,
        })),
    };

    const resetCart = () => {
        cart.value = [];
        initialPayment.value = 0;
        orderNotes.value = '';
    };

    // Si hay internet, intentamos enviar directo al servidor; si falla o está offline, se guarda seguro en IndexedDB
    if (navigator.onLine) {
        try {
            syncBusy.value = true;
            const res = await fetch('/api/zona/sync', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ orders: [payload], payments: [] }),
            });

            if (res.ok) {
                const data = await res.json();
                const folio = data.orders?.[0]?.folio || 'registrado';
                syncMessage.value = `Pedido ${folio} enviado al instante a Almacén General para surtido.`;
                syncWarnings.value = data.warnings || [];
                resetCart();
                router.reload({ only: ['recentOrders', 'products', 'customers'] });
                return;
            }
        } catch {
            // Fallback transparente a cola offline si falló la señal al enviar
        } finally {
            syncBusy.value = false;
        }
    }

    await queueOfflineOrder(payload);
    await refreshLocalCache();
    resetCart();
    syncMessage.value = 'Pedido guardado en el dispositivo (Offline). Se enviará a Almacén automáticamente al volver la señal.';
    activeTab.value = 'offline_queue';
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

const statusLabels = {
    confirmed: { label: 'Por Surtir', cls: 'bg-violet-100 text-violet-800' },
    picking: { label: 'Surtiendo', cls: 'bg-amber-100 text-amber-800' },
    ready_for_route: { label: 'Listo Ruta', cls: 'bg-sky-100 text-sky-800' },
    in_delivery: { label: 'En Entrega', cls: 'bg-indigo-100 text-indigo-800' },
    delivered: { label: 'Entregado', cls: 'bg-emerald-100 text-emerald-800' },
    cancelled: { label: 'Cancelado', cls: 'bg-rose-100 text-rose-800' },
};
</script>

<template>
    <Head title="App Vendedor de Zona (Offline)" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-base sm:text-lg font-bold text-slate-900">Vendedor de Zona — Pedidos en Campo</h1>
                <p class="text-xs text-slate-500">Funciona con y sin internet • Sincroniza al instante con Almacén General</p>
            </div>
        </template>

        <!-- Barra de estado Offline / Sync -->
        <section
            class="rounded-2xl p-4 text-white shadow-sm space-y-3"
            :class="isOnline ? 'bg-gradient-to-r from-violet-700 to-indigo-700' : 'bg-gradient-to-r from-amber-600 to-orange-600'"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-white/20">
                        <Wifi v-if="isOnline" class="h-5 w-5" />
                        <WifiOff v-else class="h-5 w-5" />
                    </span>
                    <div>
                        <p class="text-sm font-bold">
                            {{ isOnline ? 'Conectado en tiempo real' : 'Sin conexión (Modo Offline Activo)' }}
                        </p>
                        <p class="text-[11px] text-white/80">
                            Catálogo local: {{ productsList.length }} productos • Clientes: {{ customersList.length }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        :disabled="syncBusy || !isOnline"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-white/15 px-3 py-2 text-xs font-semibold hover:bg-white/25 disabled:opacity-50"
                        @click="downloadCatalogForOffline"
                    >
                        <Download class="h-3.5 w-3.5" />
                        Actualizar Catálogo Offline
                    </button>

                    <button
                        type="button"
                        :disabled="syncBusy || !isOnline || !pendingOrders.length"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-white px-3.5 py-2 text-xs font-bold text-slate-900 hover:bg-violet-50 disabled:opacity-60"
                        @click="runSyncQueue"
                    >
                        <CloudUpload class="h-3.5 w-3.5 text-violet-700" />
                        Sincronizar ({{ pendingOrders.length }})
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap gap-2 pt-1">
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-1.5 text-xs font-semibold transition"
                    :class="activeTab === 'order' ? 'bg-white text-slate-900' : 'bg-white/15 text-white'"
                    @click="activeTab = 'order'"
                >
                    + Levantar Pedido
                </button>
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-1.5 text-xs font-semibold transition"
                    :class="activeTab === 'offline_queue' ? 'bg-white text-slate-900' : 'bg-white/15 text-white'"
                    @click="activeTab = 'offline_queue'"
                >
                    Cola Offline ({{ pendingOrders.length }})
                </button>
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-1.5 text-xs font-semibold transition"
                    :class="activeTab === 'history' ? 'bg-white text-slate-900' : 'bg-white/15 text-white'"
                    @click="activeTab = 'history'"
                >
                    Pedidos Recientes ({{ props.recentOrders.length }})
                </button>
            </div>
        </section>

        <div v-if="syncMessage" class="rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 text-xs font-medium text-violet-900 space-y-1">
            <p>{{ syncMessage }}</p>
            <p v-for="(w, i) in syncWarnings" :key="i" class="text-amber-800 font-semibold">⚠ {{ w }}</p>
        </div>

        <!-- TAB 1: LEVANTAR PEDIDO -->
        <div v-if="activeTab === 'order'" class="grid gap-5 lg:grid-cols-12 items-start">
            <!-- Catálogo rápido móvil/tablet -->
            <section class="lg:col-span-7 space-y-4">
                <!-- Selector de Cliente -->
                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                            <User class="h-4 w-4 text-violet-600" />
                            1. Seleccionar Cliente / Tiendita
                        </h2>
                        <select v-model="selectedZoneId" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs bg-white">
                            <option value="">Todas las zonas</option>
                            <option v-for="z in zonesList" :key="z.id" :value="z.id">{{ z.name }}</option>
                        </select>
                    </div>

                    <div class="grid gap-2 sm:grid-cols-2">
                        <input
                            v-model="customerSearch"
                            type="text"
                            placeholder="Filtrar cliente por nombre o calle..."
                            class="rounded-xl border border-slate-300 px-3 py-2 text-xs"
                        />
                        <select v-model="selectedCustomerId" class="rounded-xl border border-slate-300 px-3 py-2 text-xs font-semibold bg-white">
                            <option v-for="c in filteredCustomers" :key="c.id" :value="c.id">
                                {{ c.name }} ({{ c.zone_name || 'Sin zona' }})
                            </option>
                        </select>
                    </div>

                    <div v-if="selectedCustomer" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2 text-[11px] text-slate-600">
                        <span>{{ selectedCustomer.address || 'Sin dirección' }} • Tel: {{ selectedCustomer.phone || 'N/A' }}</span>
                        <span>
                            Saldo: <strong class="text-slate-900">{{ money(selectedCustomer.current_balance) }}</strong> / Límite {{ money(selectedCustomer.credit_limit) }}
                        </span>
                    </div>
                </div>

                <!-- Buscador de productos + escáner cámara -->
                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <div class="flex gap-2">
                        <div class="relative flex-1">
                            <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                            <input
                                v-model="productSearch"
                                type="text"
                                placeholder="Buscar dulce, SKU o escanear código de barras..."
                                class="w-full rounded-xl border border-slate-300 pl-9 pr-10 py-2 text-sm"
                            />
                            <button
                                type="button"
                                title="Escanear con cámara"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-600"
                                @click="scannerOpen = true"
                            >
                                <Camera class="h-4 w-4" />
                            </button>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <article
                            v-for="product in filteredProducts"
                            :key="product.id"
                            class="rounded-xl border border-slate-200 p-3.5 space-y-2.5 flex flex-col justify-between"
                        >
                            <div>
                                <div class="flex justify-between items-start gap-2">
                                    <h3 class="text-xs font-bold text-slate-900">{{ product.name }}</h3>
                                    <span
                                        class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                        :class="product.available_base_stock > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                                    >
                                        Disp: {{ product.available_base_stock }}
                                    </span>
                                </div>

                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    <button
                                        v-for="pres in product.presentations"
                                        :key="pres.id"
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[11px] font-bold transition"
                                        :class="getSelectedPresentation(product)?.id === pres.id
                                            ? 'border-rose-500 bg-rose-50 text-slate-900'
                                            : 'border-slate-300 bg-white text-slate-700'"
                                        @click="selectedPresentationByProduct[product.id] = pres.id"
                                    >
                                        <span>{{ pres.name }}</span>
                                        <Check v-if="getSelectedPresentation(product)?.id === pres.id" class="h-3 w-3 text-rose-500" />
                                    </button>
                                </div>
                            </div>

                            <div v-if="getSelectedPresentation(product)" class="flex items-center justify-between pt-2 border-t border-slate-100">
                                <span class="text-sm font-bold text-violet-700">
                                    {{ money(priceForCustomer(getSelectedPresentation(product))) }}
                                </span>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-xl bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700"
                                    @click="addToCart(product)"
                                >
                                    <Plus class="h-3.5 w-3.5" /> Agregar
                                </button>
                            </div>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Carrito del Pedido -->
            <section class="lg:col-span-5 rounded-2xl border border-slate-200 bg-white p-5 space-y-4 lg:sticky lg:top-20">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <ShoppingCart class="h-4 w-4 text-violet-600" />
                        Pedido Actual ({{ cart.length }})
                    </h2>
                    <span class="text-lg font-bold text-violet-700">{{ money(cartTotal) }}</span>
                </div>

                <div v-if="cart.length" class="space-y-2.5 max-h-72 overflow-y-auto pr-1">
                    <div
                        v-for="(item, idx) in cart"
                        :key="`${item.product_id}-${item.presentation_id}`"
                        class="rounded-xl bg-slate-50 border border-slate-200/80 p-3 flex items-center justify-between gap-2 text-xs"
                    >
                        <div class="min-w-0">
                            <p class="font-bold text-slate-900 truncate">{{ item.product_name }}</p>
                            <p class="text-[11px] text-slate-500">{{ item.presentation_name }} • {{ money(item.unit_price) }}</p>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            <button type="button" class="rounded border border-slate-300 bg-white p-1" @click="item.quantity > 1 ? item.quantity-- : cart.splice(idx, 1)">
                                <Minus class="h-3 w-3" />
                            </button>
                            <input v-model.number="item.quantity" type="number" min="1" class="w-12 rounded border border-slate-300 bg-white py-0.5 text-center font-bold" />
                            <button type="button" class="rounded border border-slate-300 bg-white p-1" @click="item.quantity++">
                                <Plus class="h-3 w-3" />
                            </button>
                            <button type="button" class="text-rose-500 p-1" @click="cart.splice(idx, 1)">
                                <Trash2 class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </div>
                <p v-else class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-xs text-slate-500">
                    Agrega productos desde el catálogo o escanea con cámara / lector USB.
                </p>

                <div class="space-y-3 border-t border-slate-100 pt-3 text-xs">
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Condición de Pago</label>
                            <select v-model="paymentTerms" class="w-full rounded-xl border border-slate-300 px-3 py-2 bg-white">
                                <option value="cash">Contado</option>
                                <option value="transfer">Transferencia</option>
                                <option value="credit">Crédito</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-700 mb-1">Anticipo / Pago Hoy ($)</label>
                            <input v-model.number="initialPayment" type="number" min="0" step="0.01" class="w-full rounded-xl border border-slate-300 px-3 py-2 font-bold" />
                        </div>
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-700 mb-1">Notas de entrega / ruta</label>
                        <input v-model="orderNotes" type="text" placeholder="Ej. Entregar antes de las 4pm" class="w-full rounded-xl border border-slate-300 px-3 py-2" />
                    </div>

                    <button
                        type="button"
                        :disabled="!cart.length || !selectedCustomer || syncBusy"
                        class="w-full rounded-xl bg-violet-600 px-4 py-3 text-sm font-bold text-white hover:bg-violet-700 disabled:opacity-50 shadow-sm"
                        @click="submitOrder"
                    >
                        {{ isOnline ? 'Confirmar y Enviar a Almacén' : 'Guardar Pedido Offline (Sin señal)' }}
                    </button>
                </div>
            </section>
        </div>

        <!-- TAB 2: COLA OFFLINE -->
        <section v-if="activeTab === 'offline_queue'" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <CloudOff class="h-4 w-4 text-amber-600" />
                        Pedidos Guardados en este Dispositivo ({{ pendingOrders.length }})
                    </h2>
                    <p class="text-xs text-slate-500">Se subirán automáticamente en cuanto regrese el internet.</p>
                </div>
                <button
                    type="button"
                    :disabled="!isOnline || !pendingOrders.length || syncBusy"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white disabled:opacity-50"
                    @click="runSyncQueue"
                >
                    <RefreshCw class="h-3.5 w-3.5" :class="syncBusy ? 'animate-spin' : ''" />
                    Sincronizar Ahora
                </button>
            </div>

            <div v-if="pendingOrders.length" class="space-y-3">
                <div v-for="po in pendingOrders" :key="po.local_id" class="rounded-xl border border-amber-200 bg-amber-50/50 p-4 space-y-1 text-xs">
                    <div class="flex justify-between font-bold text-slate-900">
                        <span>{{ po.customer_name }}</span>
                        <span>{{ money(po.total_amount) }}</span>
                    </div>
                    <p class="text-slate-600">
                        {{ po.items.length }} partidas • Pago: {{ po.payment_terms }} • UUID: <span class="font-mono">{{ po.client_uuid.slice(0, 8) }}</span>
                    </p>
                </div>
            </div>
            <p v-else class="text-xs text-slate-500">Todos los pedidos de este celular ya están sincronizados con el servidor.</p>
        </section>

        <!-- TAB 3: PEDIDOS RECIENTES -->
        <section v-if="activeTab === 'history'" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
            <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Smartphone class="h-4 w-4 text-violet-600" />
                Estatus en Vivo de Pedidos de Zona
            </h2>
            <div class="space-y-2.5">
                <div v-for="o in props.recentOrders" :key="o.id" class="rounded-xl border border-slate-200 p-3.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <span class="font-mono font-bold text-slate-900 mr-2">{{ o.folio }}</span>
                        <span class="rounded-full px-2 py-0.5 font-semibold" :class="statusLabels[o.status]?.cls">
                            {{ statusLabels[o.status]?.label || o.status }}
                        </span>
                        <p class="mt-1 font-semibold text-slate-800">{{ o.customer_name }} ({{ o.zone_name }})</p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm font-bold text-slate-900">{{ money(o.total_amount) }}</p>
                        <p class="text-slate-500">Saldo: {{ money(o.balance_due) }}</p>
                    </div>
                </div>
            </div>
        </section>

        <BarcodeScannerModal
            :open="scannerOpen"
            title="Escanear código de producto"
            @close="scannerOpen = false"
            @detected="handleScan"
        />
    </AppLayout>
</template>
