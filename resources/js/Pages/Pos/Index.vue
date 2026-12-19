<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Calculator,
    Camera,
    Check,
    CreditCard,
    DollarSign,
    History,
    KeyRound,
    Lock,
    MessageCircle,
    Minus,
    Monitor,
    Plus,
    Printer,
    Receipt,
    RefreshCw,
    ScanBarcode,
    Search,
    ShieldAlert,
    ShoppingBag,
    Store,
    Trash2,
    Unlock,
    WifiOff,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import ThermalTicketModal from '../../Components/ThermalTicketModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';
import {
    loadBranchSnapshot,
    queueOfflinePosClosure,
    queueOfflinePosSale,
    queueOfflinePosSession,
    saveBranchBootstrap,
    syncBranchPending,
    verifyOfflinePinLocally,
} from '../../offline/db';
import { buildWhatsappTicketText, dispatchTicketAndDrawer, shouldOpenDrawerForSale } from '../../utils/printerAdapter';

const props = defineProps({
    posLocations: Array,
    selectedLocationId: Number,
    terminals: { type: Array, default: () => [] },
    selectedTerminalId: { type: Number, default: null },
    otherOpenUserSessions: { type: Array, default: () => [] },
    activeSession: Object,
    products: Array,
    customers: Array,
    recentSales: Array,
    closedSessions: Array,
});

const makeUuid = () =>
    typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
              const r = (Math.random() * 16) | 0;
              return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
          });

const activeTab = ref('pos'); // 'pos' | 'sales' | 'cuts'
const locationId = ref(props.selectedLocationId || '');
const terminalId = ref(props.selectedTerminalId || '');
const search = ref('');
const scannerOpen = ref(false);
const selectedPresentationByProduct = reactive({});
const cart = ref([]);

const customerId = ref('');
const priceTier = ref('public');
const paymentMethod = ref('cash');
const tenderedAmount = ref(0);
const cardAmount = ref(0);
const transferAmount = ref(0);
const paymentReference = ref('');
const cardLast4 = ref('');
const authCode = ref('');
const bankName = ref('');
const transferReference = ref('');
const transferVerified = ref(false);
const saleNotes = ref('');
const lastScanNotice = ref('');
const statusBanner = ref('');
const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const isSyncing = ref(false);
const offlineProducts = ref([]);
const offlinePendingSales = ref([]);
const offlineSession = ref(null);
const consultOnly = ref(false);
const pinModalOpen = ref(false);
const pinInput = ref('');
const pinError = ref('');
const pendingPinAction = ref(null);
let heartbeatTimer = null;

const ticketSale = ref(null);
const cutModalOpen = ref(false);

const effectiveActiveSession = computed(() => props.activeSession || offlineSession.value);
const effectiveProducts = computed(() => {
    const base = isOnline.value && props.products?.length ? props.products : offlineProducts.value;
    if (!offlinePendingSales.value.length) return base;
    // Resta ventas locales pendientes de sincronizar al stock descargado
    const soldMap = {};
    for (const s of offlinePendingSales.value) {
        for (const it of s.items || []) {
            const qtyBase = Number(it.base_quantity || it.quantity || 0);
            soldMap[it.product_id] = (soldMap[it.product_id] || 0) + qtyBase;
        }
    }
    return base.map((p) => ({
        ...p,
        available_base_stock: Number(p.available_base_stock || 0) - (soldMap[p.id] || 0),
    }));
});

const changeBranch = () => {
    router.get('/pos', { location_id: locationId.value || undefined }, { preserveState: false });
};

const changeTerminal = () => {
    router.get(
        '/pos',
        { location_id: locationId.value || undefined, terminal_id: terminalId.value || undefined },
        { preserveState: false }
    );
};

const sendHeartbeat = async () => {
    if (!navigator.onLine || !terminalId.value) return;
    try {
        await fetch('/api/pos/heartbeat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                pos_terminal_id: Number(terminalId.value),
                pending_sync_count: offlinePendingSales.value.length,
                app_version: 'pwa-4c',
            }),
        });
    } catch {
        // Sin señal momentánea
    }
};

const refreshBootstrapCache = async () => {
    if (!navigator.onLine) {
        const snap = await loadBranchSnapshot();
        offlineProducts.value = snap.products || [];
        offlinePendingSales.value = snap.pendingSales || [];
        return;
    }
    try {
        const res = await fetch(`/api/branch/bootstrap?location_id=${locationId.value || ''}`, {
            headers: { Accept: 'application/json' },
        });
        if (res.ok) {
            const data = await res.json();
            await saveBranchBootstrap(data);
            offlineProducts.value = data.products || [];
        }
    } catch {
        const snap = await loadBranchSnapshot();
        offlineProducts.value = snap.products || [];
    }
};

const runManualSync = async () => {
    if (!navigator.onLine || isSyncing.value) return;
    isSyncing.value = true;
    try {
        const result = await syncBranchPending(terminalId.value ? Number(terminalId.value) : null);
        const snap = await loadBranchSnapshot();
        offlinePendingSales.value = snap.pendingSales || [];
        if (result.syncedCount > 0) {
            offlineSession.value = null;
            statusBanner.value = `Sincronización completa: ${result.syncedCount} registro(s) enviado(s).`;
            if (result.discrepancies?.length) {
                statusBanner.value += ` Aviso: ${result.discrepancies.join(' | ')}`;
            }
            router.reload({ preserveScroll: true });
        }
        await refreshBootstrapCache();
        await sendHeartbeat();
    } catch (e) {
        statusBanner.value = e.message || 'No se pudo sincronizar.';
    } finally {
        isSyncing.value = false;
    }
};

const handleOnline = () => {
    isOnline.value = true;
    runManualSync();
};
const handleOffline = () => {
    isOnline.value = false;
};

onMounted(async () => {
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
    const snap = await loadBranchSnapshot();
    offlineProducts.value = snap.products || [];
    offlinePendingSales.value = snap.pendingSales || [];
    await refreshBootstrapCache();
    await sendHeartbeat();
    heartbeatTimer = setInterval(sendHeartbeat, 45000);
});

onUnmounted(() => {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
    if (heartbeatTimer) clearInterval(heartbeatTimer);
});

const openForm = useForm({
    location_id: props.selectedLocationId,
    pos_terminal_id: props.selectedTerminalId,
    parent_session_id: null,
    session_mode: 'standard',
    client_uuid: null,
    opening_amount: 1000,
    notes: 'Apertura de caja',
});

const executeOpenSession = async (opts = {}) => {
    const mode = opts.session_mode || 'standard';
    const parentId = opts.parent_session_id || null;
    const uuid = makeUuid();

    if (!navigator.onLine) {
        const localSession = {
            client_uuid: uuid,
            id: null,
            location_id: Number(locationId.value),
            location_name: props.posLocations.find((l) => l.id === Number(locationId.value))?.name || 'Sucursal',
            pos_terminal_id: terminalId.value ? Number(terminalId.value) : null,
            terminal_name: props.terminals.find((t) => t.id === Number(terminalId.value))?.name || 'Caja Local',
            parent_session_id: parentId,
            session_mode: mode,
            is_contingency: mode === 'mobile_backup',
            opening_amount: Number(openForm.opening_amount || 0),
            cash_sales_total: 0,
            card_sales_total: 0,
            transfer_sales_total: 0,
            expected_cash_amount: Number(openForm.opening_amount || 0),
            sales_count: 0,
            opened_at: new Date().toISOString(),
            notes: openForm.notes,
        };
        await queueOfflinePosSession(localSession);
        offlineSession.value = localSession;
        statusBanner.value = 'Turno abierto en modo OFFLINE. Se sincronizará automáticamente al volver internet.';
        return;
    }

    openForm.location_id = locationId.value;
    openForm.pos_terminal_id = terminalId.value || null;
    openForm.parent_session_id = parentId;
    openForm.session_mode = mode;
    openForm.client_uuid = uuid;
    openForm.post('/pos/open', {
        preserveScroll: true,
        onSuccess: () => sendHeartbeat(),
    });
};

const submitOpenSession = async (opts = {}) => {
    if (!navigator.onLine) {
        pendingPinAction.value = () => executeOpenSession(opts);
        pinInput.value = '';
        pinError.value = '';
        pinModalOpen.value = true;
        return;
    }
    await executeOpenSession(opts);
};

const confirmOfflinePin = async () => {
    const ok = await verifyOfflinePinLocally(pinInput.value);
    if (!ok) {
        pinError.value = 'PIN offline incorrecto (verifica haber iniciado sesión con red antes).';
        return;
    }
    pinModalOpen.value = false;
    const fn = pendingPinAction.value;
    pendingPinAction.value = null;
    if (fn) await fn();
};

const closeForm = useForm({
    closing_counted_amount: props.activeSession?.expected_cash_amount || 0,
    notes: '',
});

const openCutModal = () => {
    closeForm.closing_counted_amount = effectiveActiveSession.value?.expected_cash_amount || 0;
    closeForm.notes = '';
    cutModalOpen.value = true;
};

const submitCloseSession = async () => {
    const active = effectiveActiveSession.value;
    if (!active) return;

    if (!navigator.onLine || !active.id) {
        await queueOfflinePosClosure({
            session_uuid: active.client_uuid || null,
            pos_session_id: active.id || null,
            closing_counted_amount: Number(closeForm.closing_counted_amount || 0),
            notes: closeForm.notes,
            closed_at: new Date().toISOString(),
        });
        offlineSession.value = null;
        cutModalOpen.value = false;
        statusBanner.value = 'Corte Z guardado en cola offline. Se sincronizará al volver internet.';
        return;
    }

    closeForm.post(`/pos/sessions/${active.id}/close`, {
        preserveScroll: true,
        onSuccess: () => {
            cutModalOpen.value = false;
            sendHeartbeat();
        },
    });
};

const filteredProducts = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return effectiveProducts.value;
    return effectiveProducts.value.filter(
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

const resolvePrice = (presentation) => {
    if (priceTier.value === 'wholesale') return Number(presentation.price_wholesale);
    if (priceTier.value === 'zone') return Number(presentation.price_zone);
    return Number(presentation.price_public);
};

const onCustomerChange = () => {
    const c = props.customers.find((item) => Number(item.id) === Number(customerId.value));
    priceTier.value = c?.price_tier || 'public';
    cart.value.forEach((item) => {
        const prod = props.products.find((p) => p.id === item.product_id);
        const pres = prod?.presentations.find((pr) => pr.id === item.presentation_id);
        if (pres) item.unit_price = resolvePrice(pres);
    });
};

const addToCart = (product, presentation = null) => {
    const pres = presentation || getSelectedPresentation(product);
    if (!pres) return;

    const unitPrice = resolvePrice(pres);
    const existing = cart.value.find(
        (i) => i.product_id === product.id && i.presentation_id === pres.id
    );
    if (existing) {
        existing.quantity += 1;
    } else {
        cart.value.push({
            product_id: product.id,
            product_name: product.name,
            presentation_id: pres.id,
            presentation_name: pres.name,
            unit_price: unitPrice,
            quantity: 1,
        });
    }
    tenderedAmount.value = cartTotal.value;
};

const handleScan = (code) => {
    const clean = (code || '').trim();
    if (!clean) return;
    for (const p of props.products) {
        const pres =
            p.presentations.find((pr) => pr.barcode === clean) ||
            (p.sku.toUpperCase() === clean.toUpperCase() ? p.presentations[0] : null);
        if (pres) {
            addToCart(p, pres);
            lastScanNotice.value = `+1 ${p.name} (${pres.name}) agregado al ticket.`;
            return;
        }
    }
    search.value = clean;
};

useBarcodeScanner((code) => {
    if (activeTab.value === 'pos' && effectiveActiveSession.value) {
        handleScan(code);
    }
});

const cartTotal = computed(() =>
    cart.value.reduce((sum, item) => sum + item.quantity * item.unit_price, 0)
);

const changeAmount = computed(() => {
    if (paymentMethod.value === 'cash') {
        return Math.max(0, Number(tenderedAmount.value || 0) - cartTotal.value);
    }
    if (paymentMethod.value === 'mixed') {
        const nonCash = Number(cardAmount.value || 0) + Number(transferAmount.value || 0);
        return Math.max(0, Number(tenderedAmount.value || 0) + nonCash - cartTotal.value);
    }
    return 0;
});

const saleForm = useForm({
    pos_session_id: null,
    client_uuid: null,
    customer_id: null,
    price_tier: 'public',
    payment_method: 'cash',
    tendered_amount: 0,
    card_amount: 0,
    transfer_amount: 0,
    payment_reference: '',
    card_last4: '',
    auth_code: '',
    bank_name: '',
    transfer_reference: '',
    transfer_verified: false,
    notes: '',
    items: [],
});

const resetCartAndPayment = () => {
    cart.value = [];
    customerId.value = '';
    priceTier.value = 'public';
    paymentMethod.value = 'cash';
    tenderedAmount.value = 0;
    cardAmount.value = 0;
    transferAmount.value = 0;
    paymentReference.value = '';
    cardLast4.value = '';
    authCode.value = '';
    bankName.value = '';
    transferReference.value = '';
    transferVerified.value = false;
    saleNotes.value = '';
};

const shareWhatsapp = (sale) => {
    const text = encodeURIComponent(buildWhatsappTicketText(sale));
    window.open(`https://wa.me/?text=${text}`, '_blank');
};

const submitSale = async () => {
    const active = effectiveActiveSession.value;
    if (!active || !cart.value.length) return;

    const clientUuid = makeUuid();
    const saleItems = cart.value.map((i) => {
        const prod = effectiveProducts.value.find((p) => p.id === i.product_id);
        const pres = prod?.presentations.find((pr) => pr.id === i.presentation_id);
        return {
            product_id: i.product_id,
            product_name: i.product_name,
            presentation_id: i.presentation_id,
            presentation_name: i.presentation_name,
            quantity: i.quantity,
            base_quantity: i.quantity * Number(pres?.conversion_factor || 1),
            unit_price: i.unit_price,
            subtotal: i.quantity * i.unit_price,
        };
    });

    if (!navigator.onLine || !active.id) {
        const total = cartTotal.value;
        const cardAmt = paymentMethod.value === 'card' ? total : Number(cardAmount.value || 0);
        const transAmt = paymentMethod.value === 'transfer' ? total : Number(transferAmount.value || 0);
        const cashNet = ['card', 'transfer'].includes(paymentMethod.value) ? 0 : Math.max(0, total - cardAmt - transAmt);
        const tendered = ['cash', 'mixed'].includes(paymentMethod.value) ? Number(tenderedAmount.value || 0) : total;
        const localFolio = `OFF-${Date.now().toString().slice(-6)}`;

        const localSale = {
            client_uuid: clientUuid,
            folio: localFolio,
            session_uuid: active.client_uuid || null,
            pos_session_id: active.id || null,
            location_name: active.location_name,
            customer_id: customerId.value || null,
            customer_name: props.customers.find((c) => Number(c.id) === Number(customerId.value))?.name || 'Público en General',
            price_tier: priceTier.value,
            payment_method: paymentMethod.value,
            total_amount: total,
            cash_amount: cashNet,
            card_amount: cardAmt,
            transfer_amount: transAmt,
            tendered_amount: tendered,
            change_amount: Math.max(0, changeAmount.value),
            payment_reference: paymentReference.value,
            card_last4: cardLast4.value,
            auth_code: authCode.value,
            bank_name: bankName.value,
            transfer_reference: transferReference.value,
            transfer_verified: transferVerified.value,
            payment_verification_status: transAmt > 0 && !transferVerified.value ? 'pending_verification' : 'verified',
            should_open_drawer: cashNet > 0,
            notes: saleNotes.value,
            sold_at: new Date().toISOString(),
            items: saleItems,
        };

        await queueOfflinePosSale(localSale);
        const snap = await loadBranchSnapshot();
        offlinePendingSales.value = snap.pendingSales || [];

        if (offlineSession.value) {
            offlineSession.value.sales_count += 1;
            offlineSession.value.cash_sales_total += cashNet;
            offlineSession.value.card_sales_total += cardAmt;
            offlineSession.value.transfer_sales_total += transAmt;
            offlineSession.value.expected_cash_amount += cashNet;
        }

        statusBanner.value = `Venta ${localFolio} guardada OFFLINE (Cajón: ${cashNet > 0 ? 'ABRIR' : 'NO abrir'}).`;
        resetCartAndPayment();
        await dispatchTicketAndDrawer(localSale, {
            onBrowserFallback: (sale) => {
                ticketSale.value = sale;
            },
        });
        return;
    }

    saleForm.pos_session_id = active.id;
    saleForm.client_uuid = clientUuid;
    saleForm.customer_id = customerId.value || null;
    saleForm.price_tier = priceTier.value;
    saleForm.payment_method = paymentMethod.value;
    saleForm.tendered_amount =
        paymentMethod.value === 'cash' || paymentMethod.value === 'mixed'
            ? Number(tenderedAmount.value || 0)
            : cartTotal.value;
    saleForm.card_amount = Number(cardAmount.value || 0);
    saleForm.transfer_amount = Number(transferAmount.value || 0);
    saleForm.payment_reference = paymentReference.value;
    saleForm.card_last4 = cardLast4.value;
    saleForm.auth_code = authCode.value;
    saleForm.bank_name = bankName.value;
    saleForm.transfer_reference = transferReference.value;
    saleForm.transfer_verified = transferVerified.value;
    saleForm.notes = saleNotes.value;
    saleForm.items = saleItems.map((i) => ({
        product_id: i.product_id,
        presentation_id: i.presentation_id,
        quantity: i.quantity,
    }));

    saleForm.post('/pos/sales', {
        preserveScroll: true,
        onSuccess: async () => {
            resetCartAndPayment();
            const latest = props.recentSales?.[0];
            if (latest) {
                await dispatchTicketAndDrawer(latest, {
                    onBrowserFallback: (sale) => {
                        ticketSale.value = sale;
                    },
                });
            }
        },
    });
};

const cutDifferencePreview = computed(() =>
    Number(closeForm.closing_counted_amount || 0) - Number(effectiveActiveSession.value?.expected_cash_amount || 0)
);

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));
</script>

<template>
    <Head title="Punto de Venta (POS) Matriz y Sucursales" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Punto de Venta (POS) — Matriz y Sucursales</h1>
                <p class="text-xs text-slate-500">Lector USB automático • Venta por caja y pieza • Cortes X / Z y tickets térmicos</p>
            </div>
        </template>

        <!-- Aviso de estado / sincronización -->
        <div v-if="statusBanner" class="rounded-xl border border-violet-200 bg-violet-50 px-4 py-2.5 text-xs font-semibold text-violet-900 flex items-center justify-between gap-2">
            <span>{{ statusBanner }}</span>
            <button type="button" class="text-violet-600 hover:text-violet-900" @click="statusBanner = ''">
                <X class="h-4 w-4" />
            </button>
        </div>

        <!-- Detección automática de turno abierto en otra terminal (Contingencia móvil/luz) -->
        <section
            v-if="!effectiveActiveSession && !consultOnly && props.otherOpenUserSessions.length"
            class="rounded-2xl border-2 border-violet-400 bg-violet-50 p-4 flex flex-wrap items-center justify-between gap-3"
        >
            <div class="flex items-start gap-2.5 text-xs text-violet-950">
                <ShieldAlert class="h-5 w-5 text-violet-700 shrink-0 mt-0.5" />
                <div>
                    <p class="font-bold">Tienes un turno abierto en {{ props.otherOpenUserSessions[0].terminal_name }} ({{ props.otherOpenUserSessions[0].location_name }})</p>
                    <p class="text-violet-800">
                        Si se fue la luz o internet en esa PC, inicia un <strong>turno móvil de respaldo vinculado</strong> para no mezclar posibles ventas offline pendientes.
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-xl bg-violet-600 hover:bg-violet-700 px-3.5 py-2 text-xs font-bold text-white"
                    @click="submitOpenSession({ session_mode: 'mobile_backup', parent_session_id: props.otherOpenUserSessions[0].id })"
                >
                    Iniciar Turno Móvil de Respaldo
                </button>
                <button
                    type="button"
                    class="rounded-xl border border-violet-300 bg-white px-3.5 py-2 text-xs font-semibold text-violet-900"
                    @click="consultOnly = true"
                >
                    Solo consultar
                </button>
            </div>
        </section>

        <!-- Barra superior de Sucursal, Terminal, Estado de Caja y Tabs -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center gap-1.5">
                    <Store class="h-4 w-4 text-violet-600" />
                    <select v-model="locationId" class="rounded-xl border border-slate-300 px-3 py-2 text-xs font-bold bg-white" @change="changeBranch">
                        <option v-for="loc in props.posLocations" :key="loc.id" :value="loc.id">
                            {{ loc.name }}
                        </option>
                    </select>
                </div>

                <div v-if="props.terminals.length" class="flex items-center gap-1.5">
                    <Monitor class="h-4 w-4 text-slate-500" />
                    <select v-model="terminalId" class="rounded-xl border border-slate-300 px-2.5 py-2 text-xs font-semibold bg-white" @change="changeTerminal">
                        <option v-for="t in props.terminals" :key="t.id" :value="t.id">
                            {{ t.name }}{{ t.is_backup ? ' (Respaldo)' : '' }}
                        </option>
                    </select>
                </div>

                <span
                    class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold"
                    :class="effectiveActiveSession ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                >
                    <Unlock v-if="effectiveActiveSession" class="h-3.5 w-3.5" />
                    <Lock v-else class="h-3.5 w-3.5" />
                    {{ effectiveActiveSession ? `Caja Abierta (${effectiveActiveSession.terminal_name || effectiveActiveSession.opened_at})` : 'Caja Cerrada' }}
                </span>

                <button
                    v-if="offlinePendingSales.length && isOnline"
                    type="button"
                    :disabled="isSyncing"
                    class="inline-flex items-center gap-1 rounded-full bg-amber-500 hover:bg-amber-600 px-3 py-1 text-xs font-bold text-white"
                    @click="runManualSync"
                >
                    <RefreshCw class="h-3 w-3" :class="isSyncing ? 'animate-spin' : ''" />
                    Sincronizar ({{ offlinePendingSales.length }})
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="activeTab === 'pos' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'pos'"
                >
                    Caja / Cobrar
                </button>
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="activeTab === 'sales' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'sales'"
                >
                    Tickets del Turno ({{ props.recentSales.length + offlinePendingSales.length }})
                </button>
                <button
                    type="button"
                    class="rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="activeTab === 'cuts' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="activeTab = 'cuts'"
                >
                    Cortes Z ({{ props.closedSessions.length }})
                </button>

                <button
                    v-if="effectiveActiveSession"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                    @click="openCutModal"
                >
                    <Calculator class="h-3.5 w-3.5" /> Corte X / Cerrar Caja (Z)
                </button>
            </div>
        </section>

        <!-- Apertura de caja si está cerrada -->
        <section v-if="!effectiveActiveSession && activeTab === 'pos'" class="max-w-md mx-auto rounded-2xl border border-slate-200 bg-white p-6 space-y-4">
            <div class="text-center space-y-1">
                <Unlock class="h-8 w-8 text-violet-600 mx-auto" />
                <h2 class="text-base font-bold text-slate-900">Abrir Turno de Caja</h2>
                <p class="text-xs text-slate-500">Registra el fondo inicial en efectivo para comenzar a cobrar en esta terminal.</p>
            </div>
            <form class="space-y-3" @submit.prevent="submitOpenSession()">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Fondo inicial de caja ($)</label>
                    <input v-model.number="openForm.opening_amount" type="number" step="0.01" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-base font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Notas de apertura</label>
                    <input v-model="openForm.notes" type="text" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                </div>
                <button type="submit" :disabled="openForm.processing" class="w-full rounded-xl bg-violet-600 px-4 py-3 text-sm font-bold text-white hover:bg-violet-700">
                    {{ isOnline ? 'Iniciar Turno de Caja' : 'Abrir Turno Offline (PIN)' }}
                </button>
            </form>
        </section>

        <!-- TAB 1: PUNTO DE VENTA ACTIVO -->
        <div v-else-if="activeTab === 'pos' && effectiveActiveSession" class="grid gap-5 lg:grid-cols-12 items-start">
            <!-- Catálogo con stock real de la sucursal -->
            <section class="lg:col-span-7 space-y-4">
                <div v-if="lastScanNotice" class="rounded-xl border border-violet-200 bg-violet-50 px-3.5 py-2 text-xs font-semibold text-violet-900 flex items-center gap-2">
                    <ScanBarcode class="h-4 w-4 text-violet-600" />
                    {{ lastScanNotice }}
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <div class="relative">
                        <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="search"
                            type="text"
                            placeholder="Escanear código con lector USB o escribir nombre / SKU..."
                            class="w-full rounded-xl border border-slate-300 pl-9 pr-14 py-2.5 text-sm"
                        />
                        <button v-if="search" type="button" class="absolute right-9 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600" @click="search = ''">
                            <X class="h-4 w-4" />
                        </button>
                        <button type="button" title="Escanear con cámara" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-violet-600" @click="scannerOpen = true">
                            <Camera class="h-4 w-4" />
                        </button>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <article v-for="p in filteredProducts" :key="p.id" class="rounded-xl border border-slate-200 p-3.5 space-y-2.5 flex flex-col justify-between">
                            <div>
                                <div class="flex justify-between items-start gap-2">
                                    <h3 class="text-xs font-bold text-slate-900">{{ p.name }}</h3>
                                    <span
                                        class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                        :class="p.available_base_stock > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                                    >
                                        Sucursal: {{ p.available_base_stock }}
                                    </span>
                                </div>

                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    <button
                                        v-for="pres in p.presentations"
                                        :key="pres.id"
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[11px] font-bold transition"
                                        :class="getSelectedPresentation(p)?.id === pres.id
                                            ? 'border-rose-500 bg-rose-50 text-slate-900'
                                            : 'border-slate-300 bg-white text-slate-700'"
                                        @click="selectedPresentationByProduct[p.id] = pres.id"
                                    >
                                        <span>{{ pres.name }}</span>
                                        <Check v-if="getSelectedPresentation(p)?.id === pres.id" class="h-3 w-3 text-rose-500" />
                                    </button>
                                </div>
                            </div>

                            <div v-if="getSelectedPresentation(p)" class="flex items-center justify-between pt-2 border-t border-slate-100">
                                <span class="text-sm font-bold text-violet-700">
                                    {{ money(resolvePrice(getSelectedPresentation(p))) }}
                                </span>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-xl bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700"
                                    @click="addToCart(p)"
                                >
                                    <Plus class="h-3.5 w-3.5" /> Agregar
                                </button>
                            </div>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Ticket / Cobro -->
            <section class="lg:col-span-5 rounded-2xl border border-slate-200 bg-white p-5 space-y-4 lg:sticky lg:top-20">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <ShoppingBag class="h-4 w-4 text-violet-600" />
                        Ticket Actual ({{ cart.length }})
                    </h2>
                    <span class="text-xl font-bold text-violet-700">{{ money(cartTotal) }}</span>
                </div>

                <!-- Cliente opcional y lista de precios -->
                <div class="grid grid-cols-2 gap-2 text-xs">
                    <select v-model="customerId" class="rounded-xl border border-slate-300 px-2.5 py-2 bg-white" @change="onCustomerChange">
                        <option value="">Público en General</option>
                        <option v-for="c in props.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                    <select v-model="priceTier" class="rounded-xl border border-slate-300 px-2.5 py-2 bg-white" @change="onCustomerChange">
                        <option value="public">Precio Público</option>
                        <option value="wholesale">Precio Mayoreo</option>
                        <option value="zone">Precio Zona</option>
                    </select>
                </div>

                <div v-if="cart.length" class="space-y-2 max-h-64 overflow-y-auto pr-1">
                    <div
                        v-for="(item, idx) in cart"
                        :key="`${item.product_id}-${item.presentation_id}`"
                        class="rounded-xl bg-slate-50 border border-slate-200/80 p-2.5 flex items-center justify-between gap-2 text-xs"
                    >
                        <div class="min-w-0">
                            <p class="font-bold text-slate-900 truncate">{{ item.product_name }}</p>
                            <p class="text-[11px] text-slate-500">{{ item.presentation_name }} • {{ money(item.unit_price) }}</p>
                        </div>

                        <div class="flex items-center gap-1 shrink-0">
                            <button type="button" class="rounded border border-slate-300 bg-white p-1" @click="item.quantity > 1 ? item.quantity-- : cart.splice(idx, 1)">
                                <Minus class="h-3 w-3" />
                            </button>
                            <input v-model.number="item.quantity" type="number" min="1" class="w-11 rounded border border-slate-300 bg-white py-0.5 text-center font-bold" />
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
                    Escanea un dulce o selecciónalo del panel izquierdo para cobrar.
                </p>

                <!-- Métodos de cobro -->
                <div class="space-y-3 border-t border-slate-100 pt-3 text-xs">
                    <div class="grid grid-cols-4 gap-1.5">
                        <button
                            v-for="m in [
                                { id: 'cash', label: 'Efectivo' },
                                { id: 'card', label: 'Tarjeta' },
                                { id: 'transfer', label: 'Transf.' },
                                { id: 'mixed', label: 'Mixto' },
                            ]"
                            :key="m.id"
                            type="button"
                            class="rounded-xl py-2 font-semibold border transition"
                            :class="paymentMethod === m.id ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-300'"
                            @click="paymentMethod = m.id; if (m.id === 'cash') tenderedAmount = cartTotal"
                        >
                            {{ m.label }}
                        </button>
                    </div>

                    <div v-if="paymentMethod === 'cash'" class="rounded-xl bg-emerald-50 border border-emerald-200 p-3 grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-[11px] font-semibold text-emerald-900 mb-1">Recibido ($)</label>
                            <input v-model.number="tenderedAmount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-emerald-300 bg-white px-2.5 py-1.5 text-sm font-bold" />
                        </div>
                        <div class="text-right flex flex-col justify-center">
                            <span class="text-[11px] text-emerald-800">Cambio</span>
                            <strong class="text-base text-emerald-900">{{ money(changeAmount) }}</strong>
                        </div>
                    </div>

                    <div v-else-if="paymentMethod === 'mixed'" class="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-3">
                        <div>
                            <label class="block text-[10px] font-semibold text-slate-600 mb-1">Efectivo ($)</label>
                            <input v-model.number="tenderedAmount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 font-bold" />
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-slate-600 mb-1">Tarjeta ($)</label>
                            <input v-model.number="cardAmount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 font-bold" />
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-slate-600 mb-1">Transf. ($)</label>
                            <input v-model.number="transferAmount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 font-bold" />
                        </div>
                    </div>

                    <div v-if="paymentMethod === 'card' || paymentMethod === 'mixed'" class="grid grid-cols-2 gap-2 rounded-xl bg-sky-50 border border-sky-200 p-2.5">
                        <input v-model="authCode" type="text" placeholder="No. Autorización (terminal)" class="rounded-lg border border-sky-300 bg-white px-2.5 py-1.5" />
                        <input v-model="cardLast4" type="text" maxlength="4" placeholder="Últimos 4 dígitos" class="rounded-lg border border-sky-300 bg-white px-2.5 py-1.5" />
                    </div>

                    <div v-if="paymentMethod === 'transfer' || paymentMethod === 'mixed'" class="space-y-2 rounded-xl bg-amber-50 border border-amber-200 p-2.5">
                        <div class="grid grid-cols-2 gap-2">
                            <input v-model="bankName" type="text" placeholder="Banco emisor" class="rounded-lg border border-amber-300 bg-white px-2.5 py-1.5" />
                            <input v-model="transferReference" type="text" placeholder="Folio / Clave rastreo" class="rounded-lg border border-amber-300 bg-white px-2.5 py-1.5" />
                        </div>
                        <label class="flex items-center gap-2 text-[11px] font-semibold text-amber-900">
                            <input v-model="transferVerified" type="checkbox" class="rounded border-amber-400 text-emerald-600" />
                            Transferencia ya confirmada en banco (si no, queda "Por verificar")
                        </label>
                    </div>

                    <p class="text-[11px] font-semibold px-2.5 py-1.5 rounded-lg" :class="(paymentMethod === 'cash' || (paymentMethod === 'mixed' && Number(tenderedAmount) > 0)) ? 'bg-emerald-50 text-emerald-800' : 'bg-slate-100 text-slate-600'">
                        Cajón de dinero: {{ (paymentMethod === 'cash' || (paymentMethod === 'mixed' && Number(tenderedAmount) > 0)) ? 'Se abrirá al cobrar (efectivo)' : 'NO se abre (solo tarjeta / transferencia)' }}
                    </p>

                    <button
                        type="button"
                        :disabled="!cart.length || saleForm.processing"
                        class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                        @click="submitSale"
                    >
                        <CreditCard class="h-4 w-4" />
                        {{ isOnline ? 'Cobrar e Imprimir Ticket' : 'Cobrar Offline (En Cola)' }} ({{ money(cartTotal) }})
                    </button>
                </div>
            </section>
        </div>

        <!-- TAB 2: TICKETS DEL TURNO -->
        <section v-if="activeTab === 'sales'" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
            <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Receipt class="h-4 w-4 text-violet-600" />
                Ventas Realizadas en este Turno ({{ props.recentSales.length }})
            </h2>
            <div v-if="props.recentSales.length" class="space-y-2">
                <div v-for="s in props.recentSales" :key="s.id" class="rounded-xl border border-slate-200 p-3.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <p class="font-mono font-bold text-slate-900">{{ s.folio }} <span class="font-sans font-normal text-slate-500">• {{ s.sold_at }}</span></p>
                        <p class="text-slate-600">{{ s.customer_name }} • Método: <strong class="uppercase">{{ s.payment_method }}</strong></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <strong class="text-sm text-emerald-700 mr-1">{{ money(s.total_amount) }}</strong>
                        <button type="button" class="inline-flex items-center gap-1 rounded-xl border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 font-semibold text-emerald-800 hover:bg-emerald-100" title="Enviar ticket por WhatsApp" @click="shareWhatsapp(s)">
                            <MessageCircle class="h-3.5 w-3.5" /> WA
                        </button>
                        <button type="button" class="inline-flex items-center gap-1 rounded-xl border border-slate-300 px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-50" @click="ticketSale = s">
                            <Printer class="h-3.5 w-3.5" /> Ticket
                        </button>
                    </div>
                </div>
            </div>
            <p v-else class="text-xs text-slate-500">Aún no se registran ventas en este turno.</p>
        </section>

        <!-- TAB 3: HISTORIAL CORTES Z -->
        <section v-if="activeTab === 'cuts'" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
            <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <History class="h-4 w-4 text-slate-700" />
                Historial de Cortes Z Cerrados
            </h2>
            <div v-if="props.closedSessions.length" class="space-y-2.5">
                <div v-for="c in props.closedSessions" :key="c.id" class="rounded-xl border border-slate-200 p-4 text-xs grid gap-2 sm:grid-cols-4">
                    <div>
                        <p class="font-bold text-slate-900">{{ c.location_name }}</p>
                        <p class="text-slate-500">{{ c.opened_at }} → {{ c.closed_at }}</p>
                    </div>
                    <div>
                        <p class="text-slate-500">Fondo + Efectivo</p>
                        <p class="font-bold">{{ money(c.opening_amount) }} + {{ money(c.cash_sales_total) }}</p>
                    </div>
                    <div>
                        <p class="text-slate-500">Tarjeta / Transf.</p>
                        <p class="font-bold">{{ money(c.card_sales_total) }} / {{ money(c.transfer_sales_total) }}</p>
                    </div>
                    <div class="sm:text-right">
                        <p class="text-slate-500">Contado / Diferencia</p>
                        <p class="font-bold" :class="c.difference_amount < 0 ? 'text-rose-600' : 'text-emerald-700'">
                            {{ money(c.closing_counted_amount) }} ({{ c.difference_amount >= 0 ? '+' : '' }}{{ money(c.difference_amount) }})
                        </p>
                    </div>
                </div>
            </div>
            <p v-else class="text-xs text-slate-500">Aún no hay cortes Z cerrados en esta sucursal.</p>
        </section>

        <!-- Modal Corte X / Cerrar Caja (Corte Z) -->
        <div v-if="cutModalOpen && effectiveActiveSession" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900 flex items-center gap-2">
                        <DollarSign class="h-4 w-4 text-violet-600" />
                        Corte X / Cierre de Caja (Z)
                    </h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="cutModalOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <div class="rounded-xl bg-slate-50 border border-slate-200 p-3.5 space-y-1.5 text-xs">
                    <div class="flex justify-between"><span>Fondo inicial:</span><strong>{{ money(effectiveActiveSession.opening_amount) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas efectivo ({{ effectiveActiveSession.sales_count }} tickets):</span><strong>{{ money(effectiveActiveSession.cash_sales_total) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas tarjeta:</span><strong>{{ money(effectiveActiveSession.card_sales_total) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas transferencia:</span><strong>{{ money(effectiveActiveSession.transfer_sales_total) }}</strong></div>
                    <div class="flex justify-between border-t border-slate-200 pt-1.5 text-sm font-bold text-violet-800">
                        <span>Efectivo esperado en caja:</span>
                        <span>{{ money(effectiveActiveSession.expected_cash_amount) }}</span>
                    </div>
                </div>

                <form class="space-y-3" @submit.prevent="submitCloseSession">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Efectivo contado físico ($) *</label>
                        <input v-model.number="closeForm.closing_counted_amount" type="number" step="0.01" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                        <p class="mt-1 text-xs font-semibold" :class="cutDifferencePreview < 0 ? 'text-rose-600' : 'text-emerald-700'">
                            Diferencia: {{ cutDifferencePreview >= 0 ? '+' : '' }}{{ money(cutDifferencePreview) }}
                        </p>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Observaciones de cierre</label>
                        <input v-model="closeForm.notes" type="text" placeholder="Opcional" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="cutModalOpen = false">Seguir Abierta (Corte X)</button>
                        <button type="submit" :disabled="closeForm.processing" class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-800">
                            Cerrar Turno (Corte Z)
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <BarcodeScannerModal
            :open="scannerOpen"
            title="Escanear producto en Caja POS"
            @close="scannerOpen = false"
            @detected="handleScan"
        />

        <!-- Modal Desbloqueo PIN Offline -->
        <div v-if="pinModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 p-4">
            <div class="w-full max-w-xs rounded-2xl bg-white p-5 shadow-2xl space-y-3 text-center">
                <KeyRound class="h-8 w-8 text-violet-600 mx-auto" />
                <h3 class="text-sm font-bold text-slate-900">Desbloqueo Offline con PIN</h3>
                <p class="text-[11px] text-slate-500">Sin internet detectado. Ingresa tu PIN para abrir turno local.</p>
                <input
                    v-model="pinInput"
                    type="password"
                    inputmode="numeric"
                    maxlength="6"
                    placeholder="••••"
                    class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-center text-lg font-bold tracking-widest"
                    @keyup.enter="confirmOfflinePin"
                />
                <p v-if="pinError" class="text-[11px] font-semibold text-rose-600">{{ pinError }}</p>
                <div class="flex gap-2">
                    <button type="button" class="flex-1 rounded-xl border border-slate-300 py-2 text-xs" @click="pinModalOpen = false">Cancelar</button>
                    <button type="button" class="flex-1 rounded-xl bg-violet-600 py-2 text-xs font-bold text-white" @click="confirmOfflinePin">Confirmar</button>
                </div>
            </div>
        </div>

        <ThermalTicketModal
            :open="Boolean(ticketSale)"
            type="pos_sale"
            :data="ticketSale"
            @close="ticketSale = null"
        />
    </AppLayout>
</template>
