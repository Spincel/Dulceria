<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    BellRing,
    Camera,
    Check,
    CloudOff,
    CloudUpload,
    Download,
    MapPin,
    Minus,
    Navigation,
    Plus,
    RefreshCw,
    Search,
    ShoppingCart,
    Smartphone,
    Trash2,
    User,
    UserPlus,
    Wifi,
    WifiOff,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import OrderRouteMapModal from '../../Components/OrderRouteMapModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';
import { echo } from '../../echo';
import {
    loadOfflineSnapshot,
    queueOfflineOrder,
    saveBootstrapSnapshot,
    syncAllPending,
} from '../../offline/db';

const props = defineProps({
    warehouseName: String,
    warehouseId: Number,
    warehouse: Object,
    zones: Array,
    customers: Array,
    products: Array,
    recentOrders: Array,
});

const SELLER_ZONE_STORAGE_KEY = 'dulceria_seller_assigned_zone_id';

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

// Zona asignada temporal del vendedor (se guardará por usuario en la etapa de Roles/Usuarios)
const assignedSellerZoneId = ref(
    typeof window !== 'undefined' ? (window.localStorage.getItem(SELLER_ZONE_STORAGE_KEY) || '') : ''
);
const selectedZoneFilter = ref('');
const customerSearch = ref('');
const customerDropdownOpen = ref(false);
// Importante: nunca preseleccionar un cliente automáticamente; debe elegirlo el vendedor
const selectedCustomerId = ref('');
const crossZoneReason = ref('Cubriendo vacaciones / ruta');

const selectCustomer = (customer) => {
    selectedCustomerId.value = customer.id;
    customerSearch.value = customer.name;
    customerDropdownOpen.value = false;
};

const clearSelectedCustomer = () => {
    selectedCustomerId.value = '';
    customerSearch.value = '';
    customerDropdownOpen.value = true;
};

const productSearch = ref('');
const scannerOpen = ref(false);
const selectedPresentationByProduct = reactive({});

const cart = ref([]);
const paymentTerms = ref('cash');
const initialPayment = ref(0);
const paymentMethod = ref('cash');
const orderNotes = ref('');

// Notificaciones en vivo cuando Almacén surte o despacha pedido + Modal de Ruta
const liveNotifications = ref([]);
const activeLiveToast = ref(null);
const routeModalOpen = ref(false);
const routeModalOrder = ref(null);

watch(assignedSellerZoneId, (val) => {
    if (typeof window !== 'undefined') {
        window.localStorage.setItem(SELLER_ZONE_STORAGE_KEY, String(val || ''));
    }
});

const assignedSellerZone = computed(() =>
    zonesList.value.find((z) => Number(z.id) === Number(assignedSellerZoneId.value)) || null
);

const selectedCustomer = computed(() =>
    customersList.value.find((c) => Number(c.id) === Number(selectedCustomerId.value)) || null
);

const isCrossZoneSelected = computed(() => {
    if (!selectedCustomer.value || !assignedSellerZoneId.value || !selectedCustomer.value.zone_id) {
        return false;
    }
    return Number(selectedCustomer.value.zone_id) !== Number(assignedSellerZoneId.value);
});

const isCustomerCrossZone = (customer) => {
    if (!assignedSellerZoneId.value || !customer.zone_id) return false;
    return Number(customer.zone_id) !== Number(assignedSellerZoneId.value);
};

const openRouteForOrder = (order) => {
    routeModalOrder.value = order;
    routeModalOpen.value = true;
};

const openRouteForSelectedCustomer = () => {
    if (!selectedCustomer.value) return;
    routeModalOrder.value = {
        folio: 'Vista Previa Cliente',
        customer_name: selectedCustomer.value.name,
        customer_contact: selectedCustomer.value.contact_name,
        customer_phone: selectedCustomer.value.phone,
        customer_address: selectedCustomer.value.address,
        customer_latitude: selectedCustomer.value.latitude,
        customer_longitude: selectedCustomer.value.longitude,
        zone_name: selectedCustomer.value.zone_name,
        is_cross_zone: isCrossZoneSelected.value,
        cross_zone_reason: isCrossZoneSelected.value ? crossZoneReason.value : null,
        warehouse_name: props.warehouse?.name || props.warehouseName,
        warehouse_latitude: props.warehouse?.latitude,
        warehouse_longitude: props.warehouse?.longitude,
    };
    routeModalOpen.value = true;
};

const playChime = () => {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(740, ctx.currentTime);
        gain.gain.setValueAtTime(0.08, ctx.currentTime);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.2);
    } catch {
        // Ignorar bloqueo de autoplay
    }
};

const actionDescriptions = {
    picking: 'Almacén inició el surtido de este pedido',
    ready_for_route: 'Pedido surtido y listo para salir a entrega',
    in_delivery: 'Pedido salió a ruta con chofer asignado',
    delivered: 'Pedido entregado al cliente',
};

let echoChannel = null;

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

    try {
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
    } catch {
        // Si IndexedDB no está disponible o bloqueado, conservar props en memoria
    }

    try {
        echoChannel = echo.channel('warehouse.fulfillment');
        echoChannel.listen('.zone.order.updated', (event) => {
            const ord = event?.order;
            if (!ord) return;

            if (['picking', 'ready_for_route', 'in_delivery', 'delivered'].includes(ord.action)) {
                const entry = {
                    id: `${ord.id}-${ord.action}-${Date.now()}`,
                    title: `${ord.folio} — ${ord.customer_name}`,
                    subtitle: actionDescriptions[ord.action] || 'Estatus actualizado en Almacén',
                    time: ord.updated_at || new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }),
                    order: ord,
                };
                activeLiveToast.value = entry;
                liveNotifications.value.unshift(entry);
                if (liveNotifications.value.length > 6) liveNotifications.value.pop();
                playChime();
            }

            router.reload({ only: ['recentOrders'] });
        });
    } catch {
        // Fallback silencioso si WebSocket no está disponible
    }
});

onUnmounted(() => {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
    if (echoChannel) {
        echo.leave('warehouse.fulfillment');
    }
});

const filteredCustomers = computed(() => {
    const q = customerSearch.value.trim().toLowerCase();
    return customersList.value.filter((c) => {
        if (selectedZoneFilter.value === 'mine' && assignedSellerZoneId.value) {
            if (Number(c.zone_id) !== Number(assignedSellerZoneId.value)) return false;
        } else if (selectedZoneFilter.value && selectedZoneFilter.value !== 'mine') {
            if (Number(c.zone_id) !== Number(selectedZoneFilter.value)) return false;
        }
        if (!q) return true;
        return (
            (c.name || '').toLowerCase().includes(q) ||
            (c.contact_name || '').toLowerCase().includes(q) ||
            (c.address || '').toLowerCase().includes(q) ||
            (c.phone || '').includes(q) ||
            (c.zone_name || '').toLowerCase().includes(q)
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
        seller_assigned_zone_id: assignedSellerZoneId.value ? Number(assignedSellerZoneId.value) : null,
        is_cross_zone: isCrossZoneSelected.value,
        cross_zone_reason: isCrossZoneSelected.value ? crossZoneReason.value : null,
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
        selectedCustomerId.value = '';
        customerSearch.value = '';
        customerDropdownOpen.value = false;
    };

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
            <div class="flex flex-wrap items-center justify-between gap-2 w-full">
                <div>
                    <h1 class="text-base sm:text-lg font-bold text-slate-900">Vendedor de Zona — Pedidos en Campo</h1>
                    <p class="text-xs text-slate-500">Funciona con y sin internet • Avisos de surtido y mapa de entrega en tiempo real</p>
                </div>
            </div>
        </template>

        <!-- Aviso en tiempo real cuando Almacén surte o despacha un pedido -->
        <div
            v-if="activeLiveToast"
            class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-gradient-to-r from-emerald-600 to-teal-600 px-4 py-3 text-white shadow-md"
        >
            <div class="flex items-center gap-2.5 text-xs sm:text-sm">
                <BellRing class="h-5 w-5 animate-bounce shrink-0" />
                <div>
                    <p class="font-bold">{{ activeLiveToast.subtitle }} ({{ activeLiveToast.time }})</p>
                    <p class="text-white/90 text-xs">{{ activeLiveToast.title }}</p>
                </div>
            </div>

            <div class="flex items-center gap-2">
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-xl bg-white px-3 py-1.5 text-xs font-bold text-emerald-800 hover:bg-emerald-50"
                    @click="openRouteForOrder(activeLiveToast.order)"
                >
                    <Navigation class="h-3.5 w-3.5" /> Ver Ubicación / Ruta
                </button>
                <button type="button" class="p-1 text-white/80 hover:text-white" @click="activeLiveToast = null">
                    <X class="h-4 w-4" />
                </button>
            </div>
        </div>

        <!-- Barra de estado Offline / Sync / Mi Zona Asignada -->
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

                <div class="flex flex-wrap items-center gap-2">
                    <div class="flex items-center gap-1.5 rounded-xl bg-white/15 px-2.5 py-1.5 text-xs">
                        <span class="text-white/85 font-medium">Mi zona asignada:</span>
                        <select
                            v-model="assignedSellerZoneId"
                            class="rounded-lg bg-slate-900/70 px-2 py-1 text-xs font-bold text-white border border-white/20"
                        >
                            <option value="">Todas (sin restricción)</option>
                            <option v-for="z in zonesList" :key="z.id" :value="z.id">{{ z.name }}</option>
                        </select>
                    </div>

                    <button
                        v-if="pendingOrders.length"
                        type="button"
                        :disabled="syncBusy || !isOnline"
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
                    Pedidos y Rutas ({{ props.recentOrders.length }})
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

                        <div class="flex flex-wrap items-center gap-2">
                            <select v-model="selectedZoneFilter" class="rounded-xl border border-slate-300 px-2.5 py-1.5 text-xs bg-white">
                                <option value="">Todas las zonas</option>
                                <option v-if="assignedSellerZone" value="mine">Solo mi zona ({{ assignedSellerZone.name }})</option>
                                <option v-for="z in zonesList" :key="z.id" :value="z.id">{{ z.name }}</option>
                            </select>

                            <Link
                                href="/customers"
                                class="inline-flex items-center gap-1 rounded-xl border border-violet-200 bg-violet-50 px-2.5 py-1.5 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                            >
                                <UserPlus class="h-3.5 w-3.5" /> Nuevo Cliente
                            </Link>
                        </div>
                    </div>

                    <div class="relative">
                        <div class="relative">
                            <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                            <input
                                v-model="customerSearch"
                                type="text"
                                placeholder="Escribe nombre del cliente, responsable o calle para elegir..."
                                class="w-full rounded-xl border pl-9 pr-9 py-2.5 text-xs sm:text-sm font-medium focus:outline-none focus:border-violet-500"
                                :class="selectedCustomer ? 'border-emerald-400 bg-emerald-50/40 text-slate-900' : 'border-amber-400 bg-white'"
                                @focus="customerDropdownOpen = true"
                                @input="customerDropdownOpen = true; if (selectedCustomer && customerSearch !== selectedCustomer.name) selectedCustomerId = ''"
                            />
                            <button
                                v-if="customerSearch || selectedCustomerId"
                                type="button"
                                title="Limpiar / cambiar cliente"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-full p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                                @click="clearSelectedCustomer"
                            >
                                <X class="h-4 w-4" />
                            </button>
                        </div>

                        <!-- Lista automática en vivo de coincidencias -->
                        <div
                            v-if="customerDropdownOpen && !selectedCustomer"
                            class="mt-1.5 rounded-xl border border-slate-200 bg-white shadow-xl max-h-60 overflow-y-auto divide-y divide-slate-100 z-30"
                        >
                            <button
                                v-for="c in filteredCustomers"
                                :key="c.id"
                                type="button"
                                class="w-full text-left px-3.5 py-2.5 hover:bg-violet-50 flex items-center justify-between gap-2 text-xs transition"
                                @click="selectCustomer(c)"
                            >
                                <div class="min-w-0">
                                    <p class="font-bold text-slate-900 truncate">{{ c.name }}</p>
                                    <p class="text-[11px] text-slate-500 truncate">
                                        {{ c.contact_name ? `Resp.: ${c.contact_name} • ` : '' }}{{ c.address || 'Sin dirección' }}
                                    </p>
                                </div>
                                <div class="flex items-center gap-1.5 shrink-0">
                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-700">
                                        {{ c.zone_name || 'Sin zona' }}
                                    </span>
                                    <span
                                        v-if="isCustomerCrossZone(c)"
                                        class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800"
                                    >
                                        ⚠ Otra zona
                                    </span>
                                </div>
                            </button>

                            <div v-if="!filteredCustomers.length" class="px-3.5 py-3 text-xs text-slate-500 flex items-center justify-between">
                                <span>No hay clientes que coincidan con "{{ customerSearch }}".</span>
                                <Link href="/customers" class="font-semibold text-violet-700 hover:underline">+ Registrar aquí</Link>
                            </div>
                        </div>
                    </div>

                    <!-- Aviso si aún no se elige cliente -->
                    <div
                        v-if="!selectedCustomer && !customerDropdownOpen"
                        class="rounded-xl border border-dashed border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900"
                    >
                        Escribe el nombre de la tiendita o cliente arriba para seleccionarlo automáticamente.
                    </div>

                    <!-- Info del cliente seleccionado -->
                    <div v-else-if="selectedCustomer" class="space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2.5 text-[11px] text-slate-600">
                            <div class="space-y-0.5">
                                <p class="font-bold text-slate-900 text-xs">
                                    {{ selectedCustomer.name }}
                                    <span class="font-normal text-slate-500">• {{ selectedCustomer.zone_name || 'Sin zona' }}</span>
                                </p>
                                <p>
                                    {{ selectedCustomer.address || 'Sin dirección' }}
                                    <span v-if="selectedCustomer.contact_name"> • Resp.: {{ selectedCustomer.contact_name }}</span>
                                    <span v-if="selectedCustomer.phone"> • Tel: {{ selectedCustomer.phone }}</span>
                                </p>
                            </div>

                            <div class="flex items-center gap-2">
                                <span class="text-right">
                                    Saldo: <strong class="text-slate-900">{{ money(selectedCustomer.current_balance) }}</strong> / Límite {{ money(selectedCustomer.credit_limit) }}
                                </span>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-violet-200 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-violet-700 hover:bg-violet-50"
                                    @click="openRouteForSelectedCustomer"
                                >
                                    <MapPin class="h-3.5 w-3.5" /> Ver Mapa
                                </button>
                            </div>
                        </div>

                        <!-- Aviso claro cuando el cliente pertenece a otra zona -->
                        <div
                            v-if="isCrossZoneSelected"
                            class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 space-y-2"
                        >
                            <div class="flex items-start gap-2 font-bold">
                                <AlertTriangle class="h-4 w-4 text-amber-600 shrink-0 mt-0.5" />
                                <span>
                                    Cliente de otra zona ({{ selectedCustomer.zone_name }}). Tu zona asignada es {{ assignedSellerZone?.name }}.
                                    Quedará marcado en Almacén que estás cubriendo esta visita.
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <label class="text-[11px] font-semibold text-amber-800">Motivo:</label>
                                <input
                                    v-model="crossZoneReason"
                                    type="text"
                                    placeholder="Ej. Cubriendo vacaciones / apoyo de ruta"
                                    class="flex-1 min-w-44 rounded-lg border border-amber-300 bg-white px-2.5 py-1 text-xs"
                                />
                            </div>
                        </div>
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
                        {{
                            !selectedCustomer
                                ? 'Primero selecciona un cliente'
                                : isOnline
                                    ? 'Confirmar y Enviar a Almacén'
                                    : 'Guardar Pedido Offline (Sin señal)'
                        }}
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
                        <span>
                            {{ po.customer_name }}
                            <span v-if="po.is_cross_zone" class="ml-1 rounded-full bg-amber-200 px-2 py-0.5 text-[10px] text-amber-900">Otra Zona</span>
                        </span>
                        <span>{{ money(po.total_amount) }}</span>
                    </div>
                    <p class="text-slate-600">
                        {{ po.items.length }} partidas • Pago: {{ po.payment_terms }} • UUID: <span class="font-mono">{{ po.client_uuid.slice(0, 8) }}</span>
                    </p>
                </div>
            </div>
            <p v-else class="text-xs text-slate-500">Todos los pedidos de este celular ya están sincronizados con el servidor.</p>
        </section>

        <!-- TAB 3: PEDIDOS RECIENTES Y AVISOS EN VIVO -->
        <section v-if="activeTab === 'history'" class="space-y-4">
            <div v-if="liveNotifications.length" class="rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4 space-y-2">
                <p class="text-xs font-bold text-emerald-900 flex items-center gap-1.5">
                    <BellRing class="h-4 w-4 text-emerald-600" />
                    Avisos Recientes de Almacén (Tiempo Real)
                </p>
                <div class="space-y-1.5">
                    <div v-for="n in liveNotifications" :key="n.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white px-3 py-2 text-xs border border-emerald-100">
                        <span><strong>{{ n.time }}</strong> — {{ n.subtitle }} ({{ n.title }})</span>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                            @click="openRouteForOrder(n.order)"
                        >
                            <Navigation class="h-3 w-3" /> Ver Ruta
                        </button>
                    </div>
                </div>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Smartphone class="h-4 w-4 text-violet-600" />
                    Estatus en Vivo de Pedidos de Zona
                </h2>
                <div class="space-y-2.5">
                    <div v-for="o in props.recentOrders" :key="o.id" class="rounded-xl border border-slate-200 p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-bold text-slate-900">{{ o.folio }}</span>
                                <span class="rounded-full px-2 py-0.5 font-semibold" :class="statusLabels[o.status]?.cls">
                                    {{ statusLabels[o.status]?.label || o.status }}
                                </span>
                                <span v-if="o.is_cross_zone" class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">
                                    Otra Zona
                                </span>
                            </div>
                            <p class="font-semibold text-slate-800">{{ o.customer_name }} ({{ o.zone_name }})</p>
                            <p class="text-slate-500">{{ o.customer_address || 'Sin dirección' }}</p>
                        </div>

                        <div class="flex items-center gap-3">
                            <div class="text-right">
                                <p class="text-sm font-bold text-slate-900">{{ money(o.total_amount) }}</p>
                                <p class="text-slate-500">Saldo: {{ money(o.balance_due) }}</p>
                            </div>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                                @click="openRouteForOrder(o)"
                            >
                                <Navigation class="h-3.5 w-3.5" /> Mapa / Ruta
                            </button>
                        </div>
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

        <OrderRouteMapModal
            :open="routeModalOpen"
            :order="routeModalOrder"
            :warehouse="props.warehouse"
            @close="routeModalOpen = false"
        />
    </AppLayout>
</template>
