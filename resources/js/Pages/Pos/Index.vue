<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Boxes,
    Calculator,
    Camera,
    Check,
    Clock,
    CreditCard,
    DollarSign,
    Grid3X3,
    History,
    KeyRound,
    Link2,
    LogOut,
    MapPin,
    Maximize2,
    Menu,
    MessageCircle,
    Minimize2,
    Minus,
    Monitor,
    PauseCircle,
    Play,
    Plus,
    Printer,
    Receipt,
    RefreshCw,
    ScanBarcode,
    Search,
    ShieldAlert,
    ShoppingBag,
    Sparkles,
    Store,
    Tag,
    Trash2,
    Unlock,
    Unlink,
    Wifi,
    WifiOff,
    X,
} from 'lucide-vue-next';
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
import { buildWhatsappTicketText, dispatchTicketAndDrawer } from '../../utils/printerAdapter';

const props = defineProps({
    posLocations: Array,
    selectedLocationId: Number,
    terminals: { type: Array, default: () => [] },
    selectedTerminalId: { type: Number, default: null },
    canManageTerminals: { type: Boolean, default: false },
    boundTerminal: { type: Object, default: null },
    activeTerminalName: { type: String, default: null },
    activeTerminalCode: { type: String, default: null },
    otherOpenUserSessions: { type: Array, default: () => [] },
    activeSession: Object,
    products: Array,
    customers: Array,
    recentSales: Array,
    closedSessions: Array,
});

const page = usePage();
const authUser = computed(() => page.props.auth?.user || null);
const isCashierOnly = computed(() => authUser.value?.role === 'cajero');
const backPanelHref = computed(() => (authUser.value?.can_supervise ? '/supervisor' : '/'));

const makeUuid = () =>
    typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
              const r = (Math.random() * 16) | 0;
              return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
          });

const HELD_KEY = 'dulceria_pos_held_tickets_v1';

const locationId = ref(props.selectedLocationId || '');
const terminalId = ref(props.selectedTerminalId || '');
const search = ref('');
const searchInputRef = ref(null);
const scannerOpen = ref(false);
const selectedPresentationByProduct = reactive({});
const cart = ref([]);
const selectedRowIdx = ref(-1);
const heldTickets = ref([]);

// Modales de funciones F1–F10
const menuModalOpen = ref(false); // F1
const priceModalOpen = ref(false); // F3
const locatorModalOpen = ref(false); // F4
const salesModalOpen = ref(false); // F8
const catalogModalOpen = ref(false); // F9
const cutsModalOpen = ref(false);
const cutModalOpen = ref(false); // F10
const paymentModalOpen = ref(false); // F12 Modal de Cobro
const cashInputRef = ref(null);
const ticketPrinterError = ref('');

// Tarjeta discreta de última venta (solo folio, total, cambio y alertas stock; se oculta sola en 40s por seguridad)
const LAST_SALE_TTL_SECONDS = 40;
const lastSaleCard = ref(null); // { id, folio, total, change, stockWarnings, supervisorNotified, secondsLeft }
let lastSaleTimer = null;

const showLastSaleBriefly = (sale) => {
    if (lastSaleTimer) clearInterval(lastSaleTimer);
    lastSaleCard.value = {
        id: sale.id || null,
        folio: sale.folio,
        total: Number(sale.total_amount || 0),
        change: Number(sale.change_amount || 0),
        stockWarnings: Array.isArray(sale.stock_warnings) ? sale.stock_warnings : [],
        supervisorNotified: Boolean(sale.has_stock_discrepancy),
        secondsLeft: LAST_SALE_TTL_SECONDS,
    };
    lastSaleTimer = setInterval(() => {
        if (!lastSaleCard.value) {
            clearInterval(lastSaleTimer);
            lastSaleTimer = null;
            return;
        }
        lastSaleCard.value.secondsLeft -= 1;
        if (lastSaleCard.value.secondsLeft <= 0) {
            lastSaleCard.value = null;
            clearInterval(lastSaleTimer);
            lastSaleTimer = null;
        }
    }, 1000);
};

const notifySupervisorStock = async () => {
    if (!lastSaleCard.value?.id || lastSaleCard.value.supervisorNotified || !navigator.onLine) return;
    const summary = lastSaleCard.value.stockWarnings
        .map((w) => `${w.product_name} (sistema: ${w.system_qty})`)
        .join(', ');
    try {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
        const res = await fetch(`/pos/sales/${lastSaleCard.value.id}/flag-discrepancy`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
            },
            body: JSON.stringify({ note: `Revisar físico vs sistema: ${summary}` }),
        });
        if (res.ok && lastSaleCard.value) {
            lastSaleCard.value.supervisorNotified = true;
        }
    } catch {
        // Sin red momentánea
    }
};

const dismissLastSaleCard = () => {
    if (lastSaleTimer) clearInterval(lastSaleTimer);
    lastSaleTimer = null;
    lastSaleCard.value = null;
};

const openPaymentModal = () => {
    if (!cart.value.length || !effectiveActiveSession.value) return;
    closeAllFunctionModals();
    paymentMethod.value = 'cash';
    tenderedAmount.value = '';
    cardAmount.value = 0;
    transferAmount.value = 0;
    authCode.value = '';
    cardLast4.value = '';
    bankName.value = '';
    transferReference.value = '';
    transferVerified.value = false;
    paymentModalOpen.value = true;
    nextTick(() => {
        cashInputRef.value?.focus();
        cashInputRef.value?.select?.();
    });
};

const paymentShortfall = computed(() => {
    if (paymentMethod.value === 'cash') {
        const val = Number(tenderedAmount.value || 0);
        return val > 0 ? Math.max(0, cartTotal.value - val) : cartTotal.value;
    }
    if (paymentMethod.value === 'mixed') {
        const totalPaid = Number(tenderedAmount.value || 0) + Number(cardAmount.value || 0) + Number(transferAmount.value || 0);
        return Math.max(0, cartTotal.value - totalPaid);
    }
    return 0;
});

const canConfirmPayment = computed(() => {
    if (!cart.value.length || saleForm.processing) return false;
    if (paymentMethod.value === 'cash') return Number(tenderedAmount.value || 0) >= cartTotal.value;
    if (paymentMethod.value === 'mixed') return paymentShortfall.value <= 0.009;
    return true;
});
const logoutConfirmOpen = ref(false);
const isFullscreen = ref(false);

// Verificador de precio (F3)
const priceQuery = ref('');
const priceMatch = ref(null);

// Buscador de ubicación / otras sucursales (F4)
const locatorQuery = ref('');
const locatorResults = ref([]);
const locatorLoading = ref(false);

// Modal de Aviso de Promoción (bloqueante: solo cierra con Enter, Escape o click en X)
const promoModal = ref(null);
const closePromoModal = () => {
    promoModal.value = null;
    focusScanner();
};

// Catálogo rápido (F9)
const catalogQuery = ref('');

// Pago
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

// Estado operativo / offline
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
const ticketSale = ref(null);
let heartbeatTimer = null;
let clockTimer = null;

const nowClock = ref(new Date());
const liveDateShort = computed(() =>
    nowClock.value.toLocaleDateString('es-MX', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' })
);
const liveDateLong = computed(() =>
    nowClock.value.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
);
const liveTimeText = computed(() =>
    nowClock.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
);

const floatPresets = [0, 500, 1000, 1500, 2000];
const quickBills = [50, 100, 200, 500, 1000];

const effectiveActiveSession = computed(() => props.activeSession || offlineSession.value);
const currentLocationName = computed(
    () => props.posLocations?.find((l) => Number(l.id) === Number(locationId.value))?.name || authUser.value?.location_name || 'Sucursal'
);
const currentTerminalLabel = computed(() => {
    const t = props.terminals?.find((item) => Number(item.id) === Number(terminalId.value));
    if (t) return `${t.name} (${t.code})`;
    if (props.activeTerminalName) return `${props.activeTerminalName} (${props.activeTerminalCode || ''})`;
    return 'Caja Principal';
});
const isDeviceBoundHere = computed(
    () => Boolean(props.boundTerminal && Number(props.boundTerminal.id) === Number(terminalId.value))
);
const showManagerSelectors = computed(() => props.canManageTerminals && !isDeviceBoundHere.value);

const effectiveProducts = computed(() => {
    const base = isOnline.value && props.products?.length ? props.products : offlineProducts.value;
    if (!offlinePendingSales.value.length) return base;
    const soldMap = {};
    for (const s of offlinePendingSales.value) {
        for (const it of s.items || []) {
            soldMap[it.product_id] = (soldMap[it.product_id] || 0) + Number(it.base_quantity || it.quantity || 0);
        }
    }
    return base.map((p) => ({
        ...p,
        available_base_stock: Number(p.available_base_stock || 0) - (soldMap[p.id] || 0),
    }));
});

const allShiftSales = computed(() => [...offlinePendingSales.value, ...(props.recentSales || [])]);

const focusScanner = () => {
    nextTick(() => {
        searchInputRef.value?.focus();
    });
};

const saveHeldTickets = () => {
    try {
        window.localStorage.setItem(HELD_KEY, JSON.stringify(heldTickets.value));
    } catch {
        // Ignora cuota
    }
};

const loadHeldTickets = () => {
    try {
        const raw = window.localStorage.getItem(HELD_KEY);
        if (raw) heldTickets.value = JSON.parse(raw) || [];
    } catch {
        heldTickets.value = [];
    }
};

const getOrCreateDeviceUuid = () => {
    if (typeof window === 'undefined') return makeUuid();
    let id = window.localStorage.getItem('dulceria_device_uuid');
    if (!id) {
        id = makeUuid();
        window.localStorage.setItem('dulceria_device_uuid', id);
    }
    return id;
};

const bindThisDevice = () => {
    if (!terminalId.value) return;
    router.post(`/pos/terminals/${terminalId.value}/bind-device`, { device_uuid: getOrCreateDeviceUuid() }, { preserveScroll: true });
};

const unbindThisDevice = () => {
    if (!props.boundTerminal) return;
    router.post(`/pos/terminals/${props.boundTerminal.id}/unbind-device`, {}, { preserveScroll: true });
};

const changeBranch = () => {
    router.get('/pos', { location_id: locationId.value || undefined }, { preserveState: false });
};

const changeTerminal = () => {
    router.get('/pos', { location_id: locationId.value || undefined, terminal_id: terminalId.value || undefined }, { preserveState: false });
};

const doLogout = () => {
    if (effectiveActiveSession.value || heldTickets.value.length || offlinePendingSales.value.length) {
        logoutConfirmOpen.value = true;
        return;
    }
    router.post('/logout');
};

const forceLogout = () => {
    logoutConfirmOpen.value = false;
    notifyWindowClosing();
    router.post('/logout');
};

const toggleFullscreen = async () => {
    try {
        if (!document.fullscreenElement) {
            await document.documentElement.requestFullscreen();
            isFullscreen.value = true;
        } else {
            await document.exitFullscreen();
            isFullscreen.value = false;
        }
    } catch {
        // Navegador no permitió pantalla completa
    }
};

const handleBeforeUnload = (e) => {
    if (effectiveActiveSession.value || heldTickets.value.length || offlinePendingSales.value.length) {
        e.preventDefault();
        e.returnValue = '';
    }
};

const notifyWindowClosing = () => {
    if (!terminalId.value || !navigator.onLine || typeof navigator.sendBeacon !== 'function') return;
    try {
        const blob = new Blob(
            [JSON.stringify({
                pos_terminal_id: Number(terminalId.value),
                pending_sync_count: offlinePendingSales.value.length,
                closing: true,
            })],
            { type: 'application/json' }
        );
        navigator.sendBeacon('/api/pos/heartbeat', blob);
    } catch {
    }
};

const handlePageHide = () => {
    notifyWindowClosing();
};

const handleFullscreenChange = () => {
    isFullscreen.value = Boolean(document.fullscreenElement);
};

// --------- Heartbeat & Offline Sync ---------
const sendHeartbeat = async () => {
    if (!navigator.onLine || !terminalId.value) return;
    try {
        await fetch('/api/pos/heartbeat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                pos_terminal_id: Number(terminalId.value),
                pending_sync_count: offlinePendingSales.value.length,
                app_version: 'pos-v5',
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
            statusBanner.value = `Sincronizado: ${result.syncedCount} registro(s).`;
            if (result.discrepancies?.length) {
                statusBanner.value += ` • Aviso: ${result.discrepancies.join(' | ')}`;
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

// --------- Catálogo y Carrito (cada presentación es un artículo distinto) ---------
const sellableItems = computed(() => {
    const out = [];
    for (const p of effectiveProducts.value) {
        for (const pr of p.presentations || []) {
            out.push({
                key: `${p.id}-${pr.id}`,
                product: p,
                presentation: pr,
                product_id: p.id,
                presentation_id: pr.id,
                name: p.name,
                sku: p.sku,
                barcode: pr.barcode || '',
                presentation_name: pr.name,
                conversion_factor: Number(pr.conversion_factor || 1),
                available_base_stock: Number(p.available_base_stock || 0),
                aisle_location: p.aisle_location || null,
                price_public: Number(pr.price_public || 0),
                price_wholesale: Number(pr.price_wholesale || 0),
                price_zone: Number(pr.price_zone || 0),
                promo_active: Boolean(pr.promo_active),
                promo_badge: pr.promo_badge || 'PROMOCIÓN',
                promo_message: pr.promo_message || '',
            });
        }
    }
    return out;
});

const searchMatches = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return [];
    return sellableItems.value
        .filter(
            (it) =>
                it.name.toLowerCase().includes(q) ||
                it.sku.toLowerCase().includes(q) ||
                it.presentation_name.toLowerCase().includes(q) ||
                it.barcode.toLowerCase().includes(q)
        )
        .slice(0, 10);
});

const catalogFiltered = computed(() => {
    const q = catalogQuery.value.trim().toLowerCase();
    if (!q) return sellableItems.value;
    return sellableItems.value.filter(
        (it) =>
            it.name.toLowerCase().includes(q) ||
            it.sku.toLowerCase().includes(q) ||
            it.presentation_name.toLowerCase().includes(q) ||
            it.barcode.toLowerCase().includes(q)
    );
});

const getSelectedPresentation = (product) => {
    const id = selectedPresentationByProduct[product.id];
    return product.presentations.find((p) => p.id === id) || product.presentations[0];
};

const resolvePrice = (presentation, tier = null) => {
    const t = tier || priceTier.value;
    if (t === 'wholesale') return Number(presentation.price_wholesale);
    if (t === 'zone') return Number(presentation.price_zone);
    return Number(presentation.price_public);
};

const onCustomerChange = () => {
    const c = props.customers.find((item) => Number(item.id) === Number(customerId.value));
    priceTier.value = c?.price_tier || 'public';
    cart.value.forEach((item) => {
        const prod = effectiveProducts.value.find((p) => p.id === item.product_id);
        const pres = prod?.presentations.find((pr) => pr.id === item.presentation_id);
        if (pres) item.unit_price = resolvePrice(pres);
    });
};

const addToCart = (product, presentation = null) => {
    const pres = presentation || getSelectedPresentation(product);
    if (!pres) return;

    const unitPrice = resolvePrice(pres);
    const existingIdx = cart.value.findIndex(
        (i) => i.product_id === product.id && i.presentation_id === pres.id
    );
    if (existingIdx >= 0) {
        cart.value[existingIdx].quantity += 1;
        selectedRowIdx.value = existingIdx;
    } else {
        cart.value.push({
            product_id: product.id,
            sku: product.sku,
            barcode: pres.barcode || '',
            product_name: product.name,
            presentation_id: pres.id,
            presentation_name: pres.name,
            promo_active: Boolean(pres.promo_active),
            promo_badge: pres.promo_badge || 'PROMOCIÓN',
            promo_message: pres.promo_message || '',
            unit_price: unitPrice,
            quantity: 1,
        });
        selectedRowIdx.value = cart.value.length - 1;
    }
    tenderedAmount.value = Number(cartTotal.value.toFixed(2));
    lastScanNotice.value = `+1 ${product.name} — ${pres.name}`;
    search.value = '';

    // Si la presentación tiene promoción activa con mensaje, mostrar aviso modal bloqueante
    if (pres.promo_active && pres.promo_message) {
        promoModal.value = {
            product_name: product.name,
            presentation_name: pres.name,
            barcode: pres.barcode || product.sku,
            promo_badge: pres.promo_badge || '¡PROMOCIÓN!',
            promo_message: pres.promo_message,
            price: unitPrice,
        };
    }
};

const submitSearchBar = () => {
    const clean = search.value.trim();
    if (!clean) return;
    handleScan(clean);
};

const handleScan = (code) => {
    const clean = (code || '').trim();
    if (!clean) return;

    // Si está abierto el verificador de precio (F3), consulta ahí sin agregar al ticket
    if (priceModalOpen.value) {
        runPriceCheck(clean);
        return;
    }
    // Si está abierto el localizador (F4), busca ahí
    if (locatorModalOpen.value) {
        locatorQuery.value = clean;
        runLocatorSearch();
        return;
    }

    for (const p of effectiveProducts.value) {
        const pres =
            p.presentations.find((pr) => pr.barcode === clean) ||
            (p.sku.toUpperCase() === clean.toUpperCase() ? p.presentations[0] : null);
        if (pres) {
            addToCart(p, pres);
            return;
        }
    }

    if (searchMatches.value.length === 1) {
        const match = searchMatches.value[0];
        addToCart(match.product, match.presentation);
        return;
    }

    lastScanNotice.value = `No encontrado: "${clean}"`;
};

useBarcodeScanner((code) => {
    if (effectiveActiveSession.value) {
        handleScan(code);
    }
});

const cartTotal = computed(() =>
    cart.value.reduce((sum, item) => sum + item.quantity * item.unit_price, 0)
);
const cartUnitsCount = computed(() =>
    cart.value.reduce((sum, item) => sum + Number(item.quantity || 0), 0)
);

watch(cartTotal, (val) => {
    if (val <= 0) {
        tenderedAmount.value = 0;
        cardAmount.value = 0;
        transferAmount.value = 0;
        return;
    }
    if (paymentMethod.value === 'cash' && tenderedAmount.value < val) {
        tenderedAmount.value = Number(val.toFixed(2));
    }
});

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

const willOpenDrawer = computed(
    () => paymentMethod.value === 'cash' || (paymentMethod.value === 'mixed' && Number(tenderedAmount.value || 0) > 0)
);

// --------- Cuentas en Espera (F6) ---------
const holdCurrentTicket = () => {
    if (!cart.value.length) {
        statusBanner.value = 'No hay artículos en el ticket actual para dejar en espera.';
        return;
    }
    const label = customerId.value
        ? props.customers.find((c) => Number(c.id) === Number(customerId.value))?.name || `Cliente #${heldTickets.value.length + 1}`
        : `Espera #${heldTickets.value.length + 1}`;
    heldTickets.value.push({
        id: makeUuid(),
        label,
        time: nowClock.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }),
        customer_id: customerId.value,
        price_tier: priceTier.value,
        total: cartTotal.value,
        count: cartUnitsCount.value,
        items: JSON.parse(JSON.stringify(cart.value)),
    });
    saveHeldTickets();
    resetCartAndPayment();
    statusBanner.value = `Cuenta "${label}" guardada en espera. Puedes atender al siguiente cliente.`;
    focusScanner();
};

const resumeHeldTicket = (heldId) => {
    const idx = heldTickets.value.findIndex((h) => h.id === heldId);
    if (idx < 0) return;
    // Si hay ticket actual con cosas, ponerlo en espera automáticamente
    if (cart.value.length) {
        holdCurrentTicket();
    }
    const [resumed] = heldTickets.value.splice(idx, 1);
    saveHeldTickets();
    customerId.value = resumed.customer_id || '';
    priceTier.value = resumed.price_tier || 'public';
    cart.value = resumed.items || [];
    tenderedAmount.value = cartTotal.value;
    selectedRowIdx.value = cart.value.length ? cart.value.length - 1 : -1;
    statusBanner.value = `Retomando cuenta "${resumed.label}".`;
    focusScanner();
};

const discardHeldTicket = (heldId) => {
    heldTickets.value = heldTickets.value.filter((h) => h.id !== heldId);
    saveHeldTickets();
};

// --------- Verificador de Precio (F3) ---------
const openPriceChecker = () => {
    closeAllFunctionModals();
    priceQuery.value = '';
    priceMatch.value = null;
    priceModalOpen.value = true;
};

const runPriceCheck = (codeOverride = null) => {
    const q = (codeOverride ?? priceQuery.value).trim().toLowerCase();
    if (!q) return;
    priceQuery.value = codeOverride ?? priceQuery.value;
    const found = effectiveProducts.value.find(
        (p) =>
            p.presentations.some((pr) => (pr.barcode || '').toLowerCase() === q) ||
            p.sku.toLowerCase() === q ||
            p.name.toLowerCase().includes(q)
    );
    priceMatch.value = found || 'not_found';
};

// --------- Ubicación y Stock en Otras Sucursales (F4) ---------
const openLocator = () => {
    closeAllFunctionModals();
    locatorModalOpen.value = true;
    runLocatorSearch();
};

const runLocatorSearch = async () => {
    const q = locatorQuery.value.trim();
    if (!navigator.onLine) {
        locatorResults.value = effectiveProducts.value
            .filter(
                (p) =>
                    !q ||
                    p.name.toLowerCase().includes(q.toLowerCase()) ||
                    p.sku.toLowerCase().includes(q.toLowerCase()) ||
                    p.presentations.some((pr) => (pr.barcode || '').toLowerCase().includes(q.toLowerCase()))
            )
            .slice(0, 15)
            .map((p) => ({
                ...p,
                branches: [
                    {
                        location_id: Number(locationId.value),
                        name: currentLocationName.value,
                        is_current: true,
                        available_quantity: p.available_base_stock,
                        aisle_location: p.aisle_location,
                    },
                ],
            }));
        return;
    }

    locatorLoading.value = true;
    try {
        const res = await fetch(
            `/pos/product-lookup?q=${encodeURIComponent(q)}&location_id=${locationId.value || ''}`,
            { headers: { Accept: 'application/json' } }
        );
        if (res.ok) {
            const data = await res.json();
            locatorResults.value = data.items || [];
        }
    } finally {
        locatorLoading.value = false;
    }
};

const closeAllFunctionModals = () => {
    menuModalOpen.value = false;
    priceModalOpen.value = false;
    locatorModalOpen.value = false;
    salesModalOpen.value = false;
    catalogModalOpen.value = false;
    cutsModalOpen.value = false;
    cutModalOpen.value = false;
    paymentModalOpen.value = false;
};

// --------- Apertura / Cierre de Turno ---------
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
            location_name: currentLocationName.value,
            pos_terminal_id: terminalId.value ? Number(terminalId.value) : null,
            terminal_name: currentTerminalLabel.value,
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
        statusBanner.value = 'Turno abierto en modo OFFLINE. Se sincronizará al volver internet.';
        focusScanner();
        return;
    }

    openForm.location_id = locationId.value;
    openForm.pos_terminal_id = terminalId.value || null;
    openForm.parent_session_id = parentId;
    openForm.session_mode = mode;
    openForm.client_uuid = uuid;
    openForm.post('/pos/open', {
        preserveScroll: true,
        onSuccess: () => {
            sendHeartbeat();
            focusScanner();
        },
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
        pinError.value = 'PIN offline incorrecto.';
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
    closeAllFunctionModals();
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
        statusBanner.value = 'Corte Z guardado en cola offline.';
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

const cutDifferencePreview = computed(() =>
    Number(closeForm.closing_counted_amount || 0) - Number(effectiveActiveSession.value?.expected_cash_amount || 0)
);

// --------- Cobro ---------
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
    selectedRowIdx.value = -1;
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

        // Calcular alertas locales de stock bajo / agotado tras esta venta offline
        const localWarnings = [];
        const seenProd = new Set();
        for (const it of saleItems) {
            if (seenProd.has(it.product_id)) continue;
            seenProd.add(it.product_id);
            const pAfter = effectiveProducts.value.find((p) => p.id === it.product_id);
            if (!pAfter) continue;
            const qtyAfter = Number(pAfter.available_base_stock || 0);
            const minSt = Number(pAfter.min_stock || 0);
            if (qtyAfter <= 0) {
                localWarnings.push({ product_id: it.product_id, product_name: it.product_name, system_qty: qtyAfter, min_stock: minSt, severity: 'critical', label: 'Sin stock' });
            } else if (minSt > 0 && qtyAfter <= minSt) {
                localWarnings.push({ product_id: it.product_id, product_name: it.product_name, system_qty: qtyAfter, min_stock: minSt, severity: 'warning', label: 'Stock bajo' });
            }
        }
        localSale.stock_warnings = localWarnings;

        if (offlineSession.value) {
            offlineSession.value.sales_count += 1;
            offlineSession.value.cash_sales_total += cashNet;
            offlineSession.value.card_sales_total += cardAmt;
            offlineSession.value.transfer_sales_total += transAmt;
            offlineSession.value.expected_cash_amount += cashNet;
        }

        resetCartAndPayment();
        paymentModalOpen.value = false;
        showLastSaleBriefly(localSale);
        ticketPrinterError.value = '';
        await dispatchTicketAndDrawer(localSale, {
            onBrowserFallback: (sale) => {
                ticketSale.value = sale;
            },
        });
        focusScanner();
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
            paymentModalOpen.value = false;
            const latest = props.recentSales?.[0];
            if (latest) {
                showLastSaleBriefly(latest);
                ticketPrinterError.value = '';
                await dispatchTicketAndDrawer(latest, {
                    onBrowserFallback: (sale) => {
                        ticketSale.value = sale;
                    },
                });
            }
            focusScanner();
        },
    });
};

// --------- Atajos de teclado F1–F12 (estilo OXXO / Farmacias Guadalajara) ---------
const handleHotkeys = (e) => {
    // Mientras el modal de promoción esté abierto, SOLO Enter o Escape lo cierran (sin alterar nada más)
    if (promoModal.value) {
        if (e.key === 'Enter' || e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closePromoModal();
        }
        return;
    }

    // Mientras el ticket esté abierto, ThermalTicketModal maneja Enter/P/Esc
    if (ticketSale.value) return;

    if (e.key === 'Escape') {
        closeAllFunctionModals();
        scannerOpen.value = false;
        pinModalOpen.value = false;
        focusScanner();
        return;
    }

    if (!effectiveActiveSession.value) return;

    if (e.key === 'F1') {
        e.preventDefault();
        menuModalOpen.value = !menuModalOpen.value;
    } else if (e.key === 'F2') {
        e.preventDefault();
        closeAllFunctionModals();
        focusScanner();
    } else if (e.key === 'F3') {
        e.preventDefault();
        openPriceChecker();
    } else if (e.key === 'F4') {
        e.preventDefault();
        openLocator();
    } else if (e.key === 'F6') {
        e.preventDefault();
        holdCurrentTicket();
    } else if (e.key === 'F8') {
        e.preventDefault();
        closeAllFunctionModals();
        salesModalOpen.value = true;
    } else if (e.key === 'F9') {
        e.preventDefault();
        closeAllFunctionModals();
        catalogModalOpen.value = true;
    } else if (e.key === 'F10') {
        e.preventDefault();
        openCutModal();
    } else if (e.key === 'F12') {
        e.preventDefault();
        if (paymentModalOpen.value) {
            if (canConfirmPayment.value) submitSale();
        } else if (cart.value.length) {
            openPaymentModal();
        }
    } else if (e.key === 'ArrowDown' && document.activeElement?.tagName !== 'INPUT' && cart.value.length) {
        e.preventDefault();
        selectedRowIdx.value = Math.min(cart.value.length - 1, selectedRowIdx.value + 1);
    } else if (e.key === 'ArrowUp' && document.activeElement?.tagName !== 'INPUT' && cart.value.length) {
        e.preventDefault();
        selectedRowIdx.value = Math.max(0, selectedRowIdx.value - 1);
    } else if (e.key === 'Delete' && document.activeElement?.tagName !== 'INPUT' && selectedRowIdx.value >= 0) {
        cart.value.splice(selectedRowIdx.value, 1);
        selectedRowIdx.value = Math.min(selectedRowIdx.value, cart.value.length - 1);
    }
};

onMounted(async () => {
    loadHeldTickets();
    clockTimer = setInterval(() => {
        nowClock.value = new Date();
    }, 1000);
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
    window.addEventListener('keydown', handleHotkeys, true);
    window.addEventListener('beforeunload', handleBeforeUnload);
    window.addEventListener('pagehide', handlePageHide);
    document.addEventListener('fullscreenchange', handleFullscreenChange);

    const snap = await loadBranchSnapshot();
    offlineProducts.value = snap.products || [];
    offlinePendingSales.value = snap.pendingSales || [];
    await refreshBootstrapCache();
    await sendHeartbeat();
    heartbeatTimer = setInterval(sendHeartbeat, 45000);
    if (effectiveActiveSession.value) focusScanner();
});

onUnmounted(() => {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
    window.removeEventListener('keydown', handleHotkeys, true);
    window.removeEventListener('beforeunload', handleBeforeUnload);
    window.removeEventListener('pagehide', handlePageHide);
    document.removeEventListener('fullscreenchange', handleFullscreenChange);
    if (heartbeatTimer) clearInterval(heartbeatTimer);
    if (clockTimer) clearInterval(clockTimer);
    if (lastSaleTimer) clearInterval(lastSaleTimer);
});

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

const functionTiles = computed(() => [
    { key: 'F2', label: 'Escáner / Buscar', desc: 'Enfoca lector o buscador', icon: ScanBarcode, color: 'text-violet-600 bg-violet-50', action: () => { closeAllFunctionModals(); focusScanner(); } },
    { key: 'F3', label: 'Consultar Precio', desc: 'Precio sin agregar al ticket', icon: Tag, color: 'text-emerald-600 bg-emerald-50', action: openPriceChecker },
    { key: 'F4', label: 'Ubicación / Sucursales', desc: 'Pasillo y stock en otras tiendas', icon: MapPin, color: 'text-sky-600 bg-sky-50', action: openLocator },
    { key: 'F6', label: 'Dejar en Espera', desc: `Estacionar cuenta (${heldTickets.value.length})`, icon: PauseCircle, color: 'text-amber-600 bg-amber-50', action: () => { closeAllFunctionModals(); holdCurrentTicket(); } },
    { key: 'F8', label: 'Tickets del Turno', desc: `Reimprimir o WhatsApp (${allShiftSales.value.length})`, icon: Receipt, color: 'text-indigo-600 bg-indigo-50', action: () => { closeAllFunctionModals(); salesModalOpen.value = true; } },
    { key: 'F9', label: 'Catálogo Rápido', desc: 'Productos sin código de barras', icon: Grid3X3, color: 'text-fuchsia-600 bg-fuchsia-50', action: () => { closeAllFunctionModals(); catalogModalOpen.value = true; } },
    { key: 'F10', label: 'Corte X / Cerrar (Z)', desc: 'Arqueo en vivo y cierre', icon: Calculator, color: 'text-slate-700 bg-slate-100', action: openCutModal },
    { key: 'CAM', label: 'Cámara Escáner', desc: 'Solo tablet/celular sin lector USB', icon: Camera, color: 'text-rose-600 bg-rose-50', action: () => { closeAllFunctionModals(); scannerOpen.value = true; } },
    { key: 'HIST', label: 'Cortes Z Anteriores', desc: `${props.closedSessions.length} registros`, icon: History, color: 'text-slate-600 bg-slate-100', action: () => { closeAllFunctionModals(); cutsModalOpen.value = true; } },
]);
</script>

<template>
    <Head title="Caja POS — Dulcería ERP" />

    <!-- SHELL DE PANTALLA COMPLETA DEDICADA A LA CAJA (SIN MENÚ LATERAL) -->
    <div class="h-screen w-screen flex flex-col bg-slate-100 text-slate-900 overflow-hidden">
        <!-- BARRA SUPERIOR OSCURA COMPACTA -->
        <header class="shrink-0 h-14 bg-slate-950 text-white px-3 sm:px-5 flex items-center justify-between gap-3 border-b border-slate-800">
            <div class="flex items-center gap-3 min-w-0">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-violet-600 shadow">
                    <Boxes class="h-5 w-5 text-white" />
                </div>
                <div class="min-w-0 leading-tight">
                    <p class="text-sm font-extrabold tracking-tight truncate">Dulcería ERP</p>
                    <p class="text-[11px] text-violet-300 truncate flex items-center gap-1.5">
                        <span>{{ currentLocationName }}</span>
                        <span class="text-slate-600">•</span>
                        <span class="text-slate-300 font-semibold">{{ currentTerminalLabel }}</span>
                    </p>
                </div>
            </div>

            <!-- Reloj en vivo -->
            <div class="hidden md:flex items-center gap-2 rounded-xl bg-slate-900 border border-slate-800 px-3.5 py-1.5 text-xs">
                <Clock class="h-3.5 w-3.5 text-violet-400" />
                <span class="capitalize text-slate-300">{{ liveDateShort }}</span>
                <span class="text-slate-600">•</span>
                <strong class="font-mono text-white">{{ liveTimeText }}</strong>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <span
                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11px] font-bold"
                    :class="isOnline ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/25 text-amber-200'"
                >
                    <Wifi v-if="isOnline" class="h-3.5 w-3.5" />
                    <WifiOff v-else class="h-3.5 w-3.5" />
                    <span class="hidden sm:inline">{{ isOnline ? 'En línea' : 'Offline' }}</span>
                </span>

                <button
                    v-if="offlinePendingSales.length && isOnline"
                    type="button"
                    :disabled="isSyncing"
                    class="inline-flex items-center gap-1 rounded-full bg-amber-500 hover:bg-amber-400 px-2.5 py-1 text-[11px] font-bold text-slate-950"
                    @click="runManualSync"
                >
                    <RefreshCw class="h-3 w-3" :class="isSyncing ? 'animate-spin' : ''" />
                    Sync {{ offlinePendingSales.length }}
                </button>

                <span class="hidden lg:inline text-[11px] text-slate-400 max-w-[140px] truncate">{{ authUser?.name }}</span>

                <Link
                    v-if="!isCashierOnly"
                    :href="backPanelHref"
                    class="inline-flex items-center gap-1 rounded-xl bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200"
                >
                    <ArrowLeft class="h-3.5 w-3.5" />
                    <span class="hidden sm:inline">Panel</span>
                </Link>

                <button
                    v-if="effectiveActiveSession"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-xl bg-rose-600/90 hover:bg-rose-500 px-2.5 py-1.5 text-[11px] font-bold text-white"
                    @click="openCutModal"
                >
                    <Calculator class="h-3.5 w-3.5" />
                    <span class="hidden sm:inline">Cerrar Caja</span>
                </button>

                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-xl bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-300"
                    :title="isFullscreen ? 'Salir de pantalla completa' : 'Pantalla completa'"
                    @click="toggleFullscreen"
                >
                    <Minimize2 v-if="isFullscreen" class="h-3.5 w-3.5" />
                    <Maximize2 v-else class="h-3.5 w-3.5" />
                </button>

                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-xl bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-300"
                    title="Cerrar sesión"
                    @click="doLogout"
                >
                    <LogOut class="h-3.5 w-3.5" />
                </button>
            </div>
        </header>

        <!-- AVISO GLOBAL OFFLINE / ESTADO -->
        <div
            v-if="!isOnline"
            class="shrink-0 bg-amber-500 text-slate-950 px-4 py-1.5 text-[11px] font-bold flex items-center justify-center gap-2"
        >
            <WifiOff class="h-3.5 w-3.5" />
            MODO OFFLINE ACTIVO — Tus ventas se guardan localmente y se sincronizarán al volver internet.
        </div>

        <div
            v-if="statusBanner"
            class="shrink-0 bg-violet-700 text-white px-4 py-1.5 text-xs font-semibold flex items-center justify-between gap-2"
        >
            <span>{{ statusBanner }}</span>
            <button type="button" class="text-violet-200 hover:text-white" @click="statusBanner = ''">
                <X class="h-4 w-4" />
            </button>
        </div>

        <!-- ========================================================== -->
        <!-- VISTA 1: PANTALLA DE INICIO DE TURNO (CAJA CERRADA)        -->
        <!-- ========================================================== -->
        <main
            v-if="!effectiveActiveSession"
            class="flex-1 overflow-y-auto flex items-center justify-center p-4 bg-gradient-to-br from-slate-100 via-violet-50/40 to-slate-200"
        >
            <div class="w-full max-w-xl space-y-4">
                <!-- Contingencia móvil detectada -->
                <section
                    v-if="!consultOnly && props.otherOpenUserSessions.length"
                    class="rounded-2xl border-2 border-violet-500 bg-violet-50 p-4 flex flex-wrap items-center justify-between gap-3 shadow-sm"
                >
                    <div class="flex items-start gap-2.5 text-xs text-violet-950">
                        <ShieldAlert class="h-5 w-5 text-violet-700 shrink-0 mt-0.5" />
                        <div>
                            <p class="font-bold">Turno abierto en {{ props.otherOpenUserSessions[0].terminal_name }} ({{ props.otherOpenUserSessions[0].location_name }})</p>
                            <p class="text-violet-800">Si se fue la luz o internet en esa PC, inicia un turno móvil de respaldo vinculado.</p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <button
                            type="button"
                            class="rounded-xl bg-violet-600 px-3.5 py-2 text-xs font-bold text-white"
                            @click="submitOpenSession({ session_mode: 'mobile_backup', parent_session_id: props.otherOpenUserSessions[0].id })"
                        >
                            Iniciar Turno Móvil
                        </button>
                        <button
                            type="button"
                            class="rounded-xl border border-violet-300 bg-white px-3 py-2 text-xs font-semibold text-violet-900"
                            @click="consultOnly = true"
                        >
                            Cancelar
                        </button>
                    </div>
                </section>

                <div class="rounded-3xl border border-slate-200 bg-white shadow-2xl overflow-hidden">
                    <div class="bg-gradient-to-br from-slate-900 via-violet-950 to-violet-900 px-6 py-7 text-white text-center space-y-3">
                        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-violet-600 shadow-lg shadow-violet-950/60">
                            <Boxes class="h-9 w-9 text-white" />
                        </div>
                        <div>
                            <p class="text-[11px] uppercase tracking-[0.2em] text-violet-300 font-semibold">Dulcería ERP • Caja Registradora</p>
                            <h1 class="text-2xl font-extrabold mt-1">¡Hola, {{ authUser?.name || 'Cajero(a)' }}!</h1>
                        </div>
                        <div class="inline-flex flex-wrap items-center justify-center gap-2 rounded-2xl bg-white/10 backdrop-blur px-4 py-2 text-xs">
                            <Clock class="h-4 w-4 text-violet-300" />
                            <span class="capitalize text-violet-100">{{ liveDateLong }}</span>
                            <span class="text-violet-400">•</span>
                            <strong class="font-mono text-sm text-white">{{ liveTimeText }}</strong>
                        </div>
                    </div>

                    <div class="p-6 space-y-5">
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4 space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-violet-100 text-violet-700">
                                        <Monitor class="h-5 w-5" />
                                    </div>
                                    <div>
                                        <p class="text-[10px] uppercase font-bold tracking-wider text-slate-500">Caja identificada en este equipo</p>
                                        <p class="text-sm font-bold text-slate-900">{{ currentLocationName }} • {{ currentTerminalLabel }}</p>
                                    </div>
                                </div>
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[10px] font-bold"
                                    :class="isDeviceBoundHere ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                                >
                                    <Link2 v-if="isDeviceBoundHere" class="h-3 w-3" />
                                    {{ isDeviceBoundHere ? 'Vinculada' : 'Sin vincular' }}
                                </span>
                            </div>

                            <div v-if="props.canManageTerminals" class="pt-2 border-t border-slate-200 space-y-2">
                                <div v-if="!isDeviceBoundHere" class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                                    <select v-model="locationId" class="rounded-xl border border-slate-300 bg-white px-3 py-2 font-semibold" @change="changeBranch">
                                        <option v-for="loc in props.posLocations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                                    </select>
                                    <select v-if="props.terminals.length" v-model="terminalId" class="rounded-xl border border-slate-300 bg-white px-3 py-2 font-semibold" @change="changeTerminal">
                                        <option v-for="t in props.terminals" :key="t.id" :value="t.id">{{ t.name }} ({{ t.code }})</option>
                                    </select>
                                </div>
                                <div class="flex justify-end">
                                    <button
                                        v-if="!isDeviceBoundHere && terminalId"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 px-3 py-1.5 text-[11px] font-semibold text-white"
                                        @click="bindThisDevice"
                                    >
                                        <Link2 class="h-3.5 w-3.5" /> Vincular esta PC a esta Caja
                                    </button>
                                    <button
                                        v-else-if="isDeviceBoundHere"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-[11px] font-semibold text-slate-700"
                                        @click="unbindThisDevice"
                                    >
                                        <Unlink class="h-3.5 w-3.5" /> Cambiar vinculación
                                    </button>
                                </div>
                            </div>
                        </div>

                        <form class="space-y-4" @submit.prevent="submitOpenSession()">
                            <div class="space-y-2">
                                <label class="block text-xs font-bold text-slate-700">Fondo inicial en efectivo ($)</label>
                                <div class="flex flex-wrap gap-1.5">
                                    <button
                                        v-for="preset in floatPresets"
                                        :key="preset"
                                        type="button"
                                        class="rounded-xl px-3 py-1.5 text-xs font-bold border transition"
                                        :class="Number(openForm.opening_amount) === preset ? 'bg-violet-600 text-white border-violet-600' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'"
                                        @click="openForm.opening_amount = preset"
                                    >
                                        {{ money(preset) }}
                                    </button>
                                </div>
                                <input
                                    v-model.number="openForm.opening_amount"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    required
                                    class="w-full rounded-2xl border border-slate-300 px-4 py-3 text-xl font-bold focus:border-violet-600 focus:ring-2 focus:ring-violet-100 outline-none"
                                />
                            </div>

                            <button
                                type="submit"
                                :disabled="openForm.processing"
                                class="w-full inline-flex items-center justify-center gap-3 rounded-2xl bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-700 hover:to-indigo-700 px-6 py-4 text-lg font-extrabold text-white shadow-lg shadow-violet-600/25 transition active:scale-[0.99]"
                            >
                                <Play class="h-6 w-6 fill-current" />
                                {{ isOnline ? 'INICIAR TURNO' : 'INICIAR TURNO OFFLINE (PIN)' }}
                            </button>
                        </form>

                        <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-slate-100 text-[11px] text-slate-500">
                            <span v-if="authUser?.has_offline_pin" class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 font-semibold text-slate-700">
                                <KeyRound class="h-3 w-3" /> PIN Offline configurado
                            </span>
                            <button type="button" class="font-semibold text-violet-700 hover:underline inline-flex items-center gap-1" @click="cutsModalOpen = true">
                                <History class="h-3.5 w-3.5" /> Cortes Z anteriores ({{ props.closedSessions.length }})
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- ========================================================== -->
        <!-- VISTA 2: CAJA ACTIVA ESTILO OXXO / FARMACIAS GUADALAJARA   -->
        <!-- ========================================================== -->
        <main v-else class="flex-1 min-h-0 flex flex-col lg:flex-row overflow-hidden">
            <!-- COLUMNA IZQUIERDA (68%): ESCÁNER + ESPERA + TABLA TICKET -->
            <section class="flex-1 min-w-0 min-h-0 flex flex-col bg-white border-r border-slate-200">
                <!-- Cuentas en espera (tabs) -->
                <div v-if="heldTickets.length" class="shrink-0 bg-amber-50 border-b border-amber-200 px-3 py-1.5 flex items-center gap-2 overflow-x-auto">
                    <span class="text-[10px] font-extrabold uppercase tracking-wider text-amber-800 shrink-0 flex items-center gap-1">
                        <PauseCircle class="h-3.5 w-3.5" /> En espera:
                    </span>
                    <div
                        v-for="h in heldTickets"
                        :key="h.id"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-amber-300 px-2.5 py-1 text-[11px] shadow-sm shrink-0"
                    >
                        <button type="button" class="font-bold text-slate-900 hover:text-violet-700" @click="resumeHeldTicket(h.id)">
                            {{ h.label }} • {{ h.count }}u • <span class="text-emerald-700">{{ money(h.total) }}</span>
                        </button>
                        <button type="button" class="text-slate-400 hover:text-rose-600" title="Descartar" @click="discardHeldTicket(h.id)">
                            <X class="h-3 w-3" />
                        </button>
                    </div>
                </div>

                <!-- Barra de escáner siempre lista (F2) -->
                <div class="shrink-0 p-3 bg-slate-50 border-b border-slate-200 relative z-20">
                    <form class="flex items-center gap-2" @submit.prevent="submitSearchBar">
                        <div class="relative flex-1">
                            <ScanBarcode class="h-5 w-5 text-violet-600 absolute left-3.5 top-1/2 -translate-y-1/2" />
                            <input
                                ref="searchInputRef"
                                v-model="search"
                                type="text"
                                placeholder="F2 • Escanea código de barras o escribe nombre / SKU..."
                                class="w-full rounded-xl border-2 border-violet-300 focus:border-violet-600 bg-white pl-11 pr-20 py-3 text-sm sm:text-base font-semibold outline-none shadow-sm"
                            />
                            <button
                                v-if="search"
                                type="button"
                                class="absolute right-11 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700"
                                @click="search = ''; focusScanner()"
                            >
                                <X class="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                title="Escanear con cámara"
                                class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-500 hover:text-violet-700"
                                @click="scannerOpen = true"
                            >
                                <Camera class="h-5 w-5" />
                            </button>

                            <!-- Autocompletado instantáneo -->
                            <div
                                v-if="searchMatches.length"
                                class="absolute left-0 right-0 top-full mt-1.5 rounded-2xl border border-slate-200 bg-white shadow-2xl overflow-hidden divide-y divide-slate-100 z-30"
                            >
                                <button
                                    v-for="it in searchMatches"
                                    :key="it.key"
                                    type="button"
                                    class="w-full px-4 py-2.5 text-left hover:bg-violet-50 flex items-center justify-between gap-3 text-xs transition"
                                    @click="addToCart(it.product, it.presentation)"
                                >
                                    <div class="min-w-0">
                                        <p class="font-bold text-slate-900 truncate flex items-center gap-1.5">
                                            <span>{{ it.name }}</span>
                                            <span v-if="it.promo_active" class="rounded bg-amber-100 text-amber-800 px-1.5 py-0.5 text-[9px] font-extrabold uppercase">PROMO</span>
                                        </p>
                                        <p class="text-[11px] text-slate-500 truncate">
                                            <strong class="text-slate-700">{{ it.presentation_name }}</strong>
                                            <span v-if="it.barcode"> • {{ it.barcode }}</span>
                                            <span v-if="it.aisle_location" class="text-violet-700 font-semibold"> • {{ it.aisle_location }}</span>
                                        </p>
                                    </div>
                                    <div class="text-right shrink-0">
                                        <p class="font-extrabold text-violet-700">{{ money(resolvePrice(it.presentation)) }}</p>
                                        <p class="text-[10px]" :class="it.available_base_stock > 0 ? 'text-emerald-600' : 'text-rose-600'">
                                            Stock: {{ it.available_base_stock }}
                                        </p>
                                    </div>
                                </button>
                            </div>
                        </div>

                        <button
                            type="button"
                            class="hidden sm:inline-flex items-center gap-1.5 rounded-xl bg-amber-100 hover:bg-amber-200 border border-amber-300 px-3.5 py-3 text-xs font-bold text-amber-900 shrink-0"
                            :disabled="!cart.length"
                            :class="!cart.length ? 'opacity-50' : ''"
                            title="Dejar esta cuenta en espera (F6)"
                            @click="holdCurrentTicket"
                        >
                            <PauseCircle class="h-4 w-4" /> Espera (F6)
                        </button>
                    </form>

                    <div v-if="lastScanNotice" class="mt-1.5 flex items-center justify-between text-[11px] font-semibold text-violet-800 px-1">
                        <span>{{ lastScanNotice }}</span>
                        <span class="text-slate-400">↑↓ seleccionar • Supr quitar</span>
                    </div>
                </div>

                <!-- TABLA DE TICKET -->
                <div class="flex-1 min-h-0 overflow-y-auto">
                    <table v-if="cart.length" class="w-full text-left border-collapse">
                        <thead class="sticky top-0 bg-slate-100 border-b border-slate-200 text-[11px] uppercase tracking-wider text-slate-600 z-10">
                            <tr>
                                <th class="px-3 py-2.5 w-10 text-center">#</th>
                                <th class="px-3 py-2.5">Producto</th>
                                <th class="px-3 py-2.5">Presentación</th>
                                <th class="px-3 py-2.5 text-center w-36">Cantidad</th>
                                <th class="px-3 py-2.5 text-right w-24">P. Unit.</th>
                                <th class="px-3 py-2.5 text-right w-28">Importe</th>
                                <th class="px-2 py-2.5 w-10" />
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                            <tr
                                v-for="(item, idx) in cart"
                                :key="`${item.product_id}-${item.presentation_id}`"
                                class="cursor-pointer transition"
                                :class="selectedRowIdx === idx ? 'bg-violet-50/90' : 'hover:bg-slate-50'"
                                @click="selectedRowIdx = idx"
                            >
                                <td class="px-3 py-3 text-center font-mono text-xs text-slate-400">{{ idx + 1 }}</td>
                                <td class="px-3 py-3">
                                    <p class="font-bold text-slate-900 leading-snug flex items-center gap-1.5">
                                        <span>{{ item.product_name }}</span>
                                        <span
                                            v-if="item.promo_active"
                                            class="inline-flex items-center gap-0.5 rounded-full bg-amber-100 text-amber-800 px-2 py-0.5 text-[9px] font-extrabold uppercase"
                                        >
                                            <Sparkles class="h-2.5 w-2.5" /> {{ item.promo_badge || 'PROMO' }}
                                        </span>
                                    </p>
                                    <p class="text-[11px] text-slate-400 font-mono">{{ item.barcode || item.sku }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex items-center rounded-lg bg-slate-100 border border-slate-200 px-2.5 py-1 text-xs font-bold text-slate-800">
                                        {{ item.presentation_name }}
                                    </span>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center justify-center gap-1">
                                        <button type="button" class="h-7 w-7 rounded-lg border border-slate-300 bg-white flex items-center justify-center hover:bg-slate-100" @click.stop="item.quantity > 1 ? item.quantity-- : cart.splice(idx, 1)">
                                            <Minus class="h-3.5 w-3.5" />
                                        </button>
                                        <input v-model.number="item.quantity" type="number" min="1" class="w-12 rounded-lg border border-slate-300 bg-white py-1 text-center font-bold text-sm" @click.stop />
                                        <button type="button" class="h-7 w-7 rounded-lg border border-slate-300 bg-white flex items-center justify-center hover:bg-slate-100" @click.stop="item.quantity++">
                                            <Plus class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </td>
                                <td class="px-3 py-3 text-right font-mono text-slate-700">{{ money(item.unit_price) }}</td>
                                <td class="px-3 py-3 text-right font-mono font-extrabold text-slate-900">{{ money(item.quantity * item.unit_price) }}</td>
                                <td class="px-2 py-3 text-center">
                                    <button type="button" class="text-slate-400 hover:text-rose-600 p-1" @click.stop="cart.splice(idx, 1)">
                                        <Trash2 class="h-4 w-4" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <!-- Estado vacío + acceso rápido táctil -->
                    <div v-else class="p-6 space-y-5">
                        <div class="rounded-2xl border-2 border-dashed border-slate-200 bg-slate-50/70 p-6 text-center space-y-1.5">
                            <ScanBarcode class="h-10 w-10 text-violet-400 mx-auto" />
                            <p class="text-sm font-bold text-slate-700">Lista para cobrar — Escanea el primer producto</p>
                            <p class="text-xs text-slate-500">Usa el lector USB, presiona <strong>F9</strong> para el catálogo visual o toca un producto rápido abajo.</p>
                        </div>

                        <div>
                            <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-2">Acceso rápido</p>
                            <div class="grid gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                                <button
                                    v-for="it in sellableItems.slice(0, 12)"
                                    :key="it.key"
                                    type="button"
                                    class="text-left rounded-xl border border-slate-200 bg-white hover:border-violet-400 hover:bg-violet-50/40 p-3 transition shadow-sm"
                                    @click="addToCart(it.product, it.presentation)"
                                >
                                    <div class="flex justify-between items-start gap-2">
                                        <p class="text-xs font-bold text-slate-900 line-clamp-2">{{ it.name }}</p>
                                        <span class="text-[10px] font-bold px-1.5 py-0.5 rounded-full shrink-0" :class="it.available_base_stock > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'">
                                            {{ it.available_base_stock }}
                                        </span>
                                    </div>
                                    <div class="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                        <span class="text-slate-600 font-semibold truncate">{{ it.presentation_name }}</span>
                                        <strong class="text-violet-700 font-mono text-xs shrink-0">{{ money(resolvePrice(it.presentation)) }}</strong>
                                    </div>
                                    <p v-if="it.promo_active" class="mt-1 inline-flex items-center gap-0.5 rounded bg-amber-100 text-amber-800 px-1.5 py-0.5 text-[9px] font-extrabold uppercase">
                                        <Sparkles class="h-2.5 w-2.5" /> {{ it.promo_badge }}
                                    </p>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- COLUMNA DERECHA (32%): RESUMEN LIMPIO, ÚLTIMA VENTA DISCRETA Y BOTÓN COBRAR -->
            <aside class="shrink-0 w-full lg:w-[370px] bg-slate-50 flex flex-col justify-between p-4 gap-4 overflow-y-auto">
                <div class="space-y-4">
                    <!-- Cliente y tarifa -->
                    <div class="grid grid-cols-2 gap-2 text-xs">
                        <select v-model="customerId" class="rounded-xl border border-slate-300 bg-white px-2.5 py-2 font-medium" @change="onCustomerChange">
                            <option value="">Público en General</option>
                            <option v-for="c in props.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <select v-model="priceTier" class="rounded-xl border border-slate-300 bg-white px-2.5 py-2 font-semibold" @change="onCustomerChange">
                            <option value="public">Público</option>
                            <option value="wholesale">Mayoreo</option>
                            <option value="zone">Zona</option>
                        </select>
                    </div>

                    <!-- TOTAL GIGANTE -->
                    <div class="rounded-2xl bg-slate-950 text-white p-5 shadow-lg">
                        <div class="flex items-center justify-between text-[11px] text-slate-400">
                            <span class="uppercase tracking-wider font-semibold">Total a cobrar</span>
                            <span>{{ cartUnitsCount }} art. • {{ cart.length }} lín.</span>
                        </div>
                        <p class="text-5xl font-extrabold font-mono text-emerald-400 tracking-tight mt-2 text-right">
                            {{ money(cartTotal) }}
                        </p>
                    </div>

                    <!-- Tarjeta discreta temporal de ÚLTIMA VENTA (solo folio, total y cambio; se oculta en 40s) -->
                    <div
                        v-if="lastSaleCard"
                        class="rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm space-y-2"
                    >
                        <div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-wider text-slate-500">
                            <span>Última venta • {{ lastSaleCard.folio }}</span>
                            <button type="button" class="text-slate-400 hover:text-slate-700" title="Ocultar ahora" @click="dismissLastSaleCard">
                                <X class="h-3.5 w-3.5" />
                            </button>
                        </div>
                        <div class="flex items-center justify-between text-xs">
                            <div>
                                <span class="text-slate-500 block text-[10px]">Total</span>
                                <strong class="font-mono text-sm text-slate-900">{{ money(lastSaleCard.total) }}</strong>
                            </div>
                            <div class="text-right">
                                <span class="text-emerald-700 block text-[10px] font-semibold">Cambio</span>
                                <strong class="font-mono text-base text-emerald-700">{{ money(lastSaleCard.change) }}</strong>
                            </div>
                        </div>

                        <!-- Alertas discretas de stock bajo / sin stock de lo recién vendido -->
                        <div v-if="lastSaleCard.stockWarnings?.length" class="pt-2 border-t border-slate-100 space-y-1.5">
                            <div
                                v-for="w in lastSaleCard.stockWarnings"
                                :key="w.product_id"
                                class="rounded-lg px-2 py-1 text-[11px] font-semibold flex items-center justify-between gap-2"
                                :class="w.severity === 'critical' ? 'bg-rose-50 text-rose-800 border border-rose-200' : 'bg-amber-50 text-amber-900 border border-amber-200'"
                            >
                                <span class="truncate">{{ w.product_name }}</span>
                                <span class="shrink-0 font-mono text-[10px]">
                                    Sist.: {{ w.system_qty }} ({{ w.label }})
                                </span>
                            </div>

                            <button
                                v-if="lastSaleCard.id && isOnline"
                                type="button"
                                :disabled="lastSaleCard.supervisorNotified"
                                class="w-full rounded-lg py-1.5 text-[11px] font-bold transition"
                                :class="lastSaleCard.supervisorNotified
                                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                    : 'bg-slate-900 hover:bg-slate-800 text-white'"
                                @click="notifySupervisorStock"
                            >
                                {{ lastSaleCard.supervisorNotified ? 'Supervisor notificado' : 'Avisar a supervisor (físico ≠ sistema)' }}
                            </button>
                        </div>

                        <div class="h-1 w-full rounded-full bg-slate-100 overflow-hidden">
                            <div
                                class="h-full bg-emerald-500 transition-all duration-1000 ease-linear"
                                :style="{ width: `${Math.max(0, (lastSaleCard.secondsLeft / LAST_SALE_TTL_SECONDS) * 100)}%` }"
                            />
                        </div>
                    </div>
                </div>

                <!-- Botón gigante COBRAR (abre modal de pago predeterminado en Efectivo) -->
                <div class="space-y-2 pt-3 border-t border-slate-200">
                    <button
                        type="button"
                        :disabled="!cart.length || saleForm.processing"
                        class="w-full inline-flex items-center justify-center gap-2 rounded-2xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 py-5 text-lg font-extrabold text-white shadow-lg shadow-emerald-600/25 transition active:scale-[0.99]"
                        @click="openPaymentModal"
                    >
                        <CreditCard class="h-6 w-6" />
                        COBRAR (F12)
                    </button>
                    <p v-if="!cart.length" class="text-[11px] text-center text-slate-400">Escanea o agrega un producto para cobrar</p>
                </div>
            </aside>
        </main>

        <!-- BARRA INFERIOR DE TECLAS DE FUNCIÓN (ESTILO FARMACIAS GDL / OXXO) -->
        <footer
            v-if="effectiveActiveSession"
            class="shrink-0 bg-slate-950 border-t border-slate-800 px-2 py-1.5 flex items-center gap-1.5 overflow-x-auto"
        >
            <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 hover:bg-violet-500 px-3 py-1.5 text-[11px] font-extrabold text-white shrink-0"
                @click="menuModalOpen = true"
            >
                <Menu class="h-3.5 w-3.5" /> F1 Funciones
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="focusScanner">
                <strong class="text-violet-300">F2</strong> Escáner
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="openPriceChecker">
                <strong class="text-emerald-300">F3</strong> Precio
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="openLocator">
                <strong class="text-sky-300">F4</strong> Ubicación / Suc.
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="holdCurrentTicket">
                <strong class="text-amber-300">F6</strong> Espera ({{ heldTickets.length }})
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="closeAllFunctionModals(); salesModalOpen = true">
                <strong class="text-indigo-300">F8</strong> Tickets ({{ allShiftSales.length }})
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="closeAllFunctionModals(); catalogModalOpen = true">
                <strong class="text-fuchsia-300">F9</strong> Catálogo
            </button>
            <button type="button" class="rounded-lg bg-slate-800 hover:bg-slate-700 px-2.5 py-1.5 text-[11px] font-semibold text-slate-200 shrink-0" @click="openCutModal">
                <strong class="text-rose-300">F10</strong> Corte X/Z
            </button>
            <button type="button" class="ml-auto rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-[11px] font-extrabold text-white shrink-0" :disabled="!cart.length" @click="openPaymentModal">
                <strong>F12</strong> Cobrar
            </button>
        </footer>

        <!-- ========================================================== -->
        <!-- MODALES DE FUNCIONES DEL CAJERO                            -->
        <!-- ========================================================== -->

        <!-- F1: Menú de Funciones -->
        <div v-if="menuModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="menuModalOpen = false">
            <div class="w-full max-w-2xl rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-slate-900 text-white px-5 py-3.5">
                    <h3 class="text-sm font-bold flex items-center gap-2"><Menu class="h-4 w-4 text-violet-400" /> Menú de Funciones de Caja</h3>
                    <button type="button" class="text-slate-400 hover:text-white" @click="menuModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-5 grid gap-3 sm:grid-cols-3">
                    <button
                        v-for="fn in functionTiles"
                        :key="fn.key"
                        type="button"
                        class="text-left rounded-2xl border border-slate-200 hover:border-violet-400 hover:shadow-md p-4 space-y-2 transition"
                        @click="fn.action()"
                    >
                        <div class="flex items-center justify-between">
                            <span class="flex h-9 w-9 items-center justify-center rounded-xl" :class="fn.color">
                                <component :is="fn.icon" class="h-5 w-5" />
                            </span>
                            <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-mono font-bold text-slate-600">{{ fn.key }}</span>
                        </div>
                        <p class="text-xs font-bold text-slate-900">{{ fn.label }}</p>
                        <p class="text-[11px] text-slate-500">{{ fn.desc }}</p>
                    </button>
                </div>
            </div>
        </div>

        <!-- F3: Consultar Precio -->
        <div v-if="priceModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="priceModalOpen = false">
            <div class="w-full max-w-lg rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-emerald-700 text-white px-5 py-3.5">
                    <h3 class="text-sm font-bold flex items-center gap-2"><Tag class="h-4 w-4" /> Verificador de Precio (F3)</h3>
                    <button type="button" class="text-emerald-200 hover:text-white" @click="priceModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-5 space-y-4">
                    <form class="flex gap-2" @submit.prevent="runPriceCheck()">
                        <input v-model="priceQuery" type="text" autofocus placeholder="Escanea o escribe SKU / nombre..." class="flex-1 rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-semibold" />
                        <button type="submit" class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white">Consultar</button>
                    </form>

                    <div v-if="priceMatch && priceMatch !== 'not_found'" class="rounded-2xl border border-emerald-200 bg-emerald-50/50 p-4 space-y-3">
                        <div class="flex justify-between items-start gap-2">
                            <div>
                                <p class="text-base font-extrabold text-slate-900">{{ priceMatch.name }}</p>
                                <p class="text-xs text-slate-500">{{ priceMatch.sku }} <span v-if="priceMatch.aisle_location" class="text-violet-700 font-semibold">• {{ priceMatch.aisle_location }}</span></p>
                            </div>
                            <span class="rounded-full bg-white border border-emerald-300 px-2.5 py-0.5 text-xs font-bold text-emerald-800">Stock aquí: {{ priceMatch.available_base_stock }}</span>
                        </div>

                        <div v-for="pr in priceMatch.presentations" :key="pr.id" class="rounded-xl bg-white border border-slate-200 p-3 flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p class="text-xs font-bold text-slate-900">{{ pr.name }}</p>
                                <p class="text-[10px] font-mono text-slate-400">{{ pr.barcode || 'Sin código' }}</p>
                            </div>
                            <div class="flex items-center gap-3 text-right">
                                <div>
                                    <p class="text-[10px] text-slate-500">Público</p>
                                    <p class="text-lg font-extrabold font-mono text-emerald-700">{{ money(pr.price_public) }}</p>
                                </div>
                                <div>
                                    <p class="text-[10px] text-slate-500">Mayoreo</p>
                                    <p class="text-xs font-bold font-mono text-slate-700">{{ money(pr.price_wholesale) }}</p>
                                </div>
                                <button type="button" class="rounded-lg bg-violet-600 px-2.5 py-1.5 text-[11px] font-bold text-white" @click="addToCart(priceMatch, pr); priceModalOpen = false">
                                    + Ticket
                                </button>
                            </div>
                        </div>
                    </div>
                    <p v-else-if="priceMatch === 'not_found'" class="text-center text-xs text-rose-600 font-semibold py-4">Producto no encontrado.</p>
                </div>
            </div>
        </div>

        <!-- F4: Buscar Producto / Pasillo / Existencias en Otras Sucursales -->
        <div v-if="locatorModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="locatorModalOpen = false">
            <div class="w-full max-w-3xl max-h-[88vh] flex flex-col rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-sky-700 text-white px-5 py-3.5 shrink-0">
                    <h3 class="text-sm font-bold flex items-center gap-2"><MapPin class="h-4 w-4" /> Ubicación, Pasillo y Existencias en Otras Sucursales (F4)</h3>
                    <button type="button" class="text-sky-200 hover:text-white" @click="locatorModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-4 border-b border-slate-100 shrink-0">
                    <form class="flex gap-2" @submit.prevent="runLocatorSearch">
                        <input v-model="locatorQuery" type="text" autofocus placeholder="Buscar producto, SKU o código de barras..." class="flex-1 rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm" />
                        <button type="submit" class="rounded-xl bg-sky-600 px-4 py-2 text-xs font-bold text-white">Buscar</button>
                    </form>
                </div>
                <div class="p-4 overflow-y-auto space-y-3">
                    <p v-if="locatorLoading" class="text-center text-xs text-slate-500 py-6">Consultando sucursales...</p>
                    <article v-for="p in locatorResults" :key="p.id" class="rounded-2xl border border-slate-200 p-4 space-y-2.5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="text-sm font-bold text-slate-900">{{ p.name }}</p>
                                <p class="text-[11px] text-slate-500">{{ p.sku }} • {{ p.base_unit_name }}</p>
                            </div>
                            <span class="inline-flex items-center gap-1 rounded-full bg-violet-100 text-violet-800 px-3 py-1 text-[11px] font-bold">
                                <MapPin class="h-3 w-3" /> {{ p.aisle_location || 'Sin pasillo asignado' }}
                            </span>
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            <div
                                v-for="br in p.branches"
                                :key="br.location_id"
                                class="rounded-xl border px-3 py-2 text-xs"
                                :class="br.is_current ? 'border-violet-400 bg-violet-50' : 'border-slate-200 bg-slate-50'"
                            >
                                <p class="font-bold text-slate-800 truncate">{{ br.name }}</p>
                                <p class="font-extrabold text-sm" :class="br.available_quantity > 0 ? 'text-emerald-700' : 'text-rose-600'">
                                    {{ br.available_quantity }} disp.
                                </p>
                                <p v-if="br.aisle_location" class="text-[10px] text-slate-500">{{ br.aisle_location }}</p>
                            </div>
                        </div>
                    </article>
                </div>
            </div>
        </div>

        <!-- F8: Tickets del Turno -->
        <div v-if="salesModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="salesModalOpen = false">
            <div class="w-full max-w-2xl max-h-[85vh] flex flex-col rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-slate-900 text-white px-5 py-3.5 shrink-0">
                    <h3 class="text-sm font-bold flex items-center gap-2"><Receipt class="h-4 w-4 text-indigo-400" /> Tickets del Turno ({{ allShiftSales.length }})</h3>
                    <button type="button" class="text-slate-400 hover:text-white" @click="salesModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-4 overflow-y-auto space-y-2">
                    <div v-for="s in allShiftSales" :key="s.client_uuid || s.id" class="rounded-xl border border-slate-200 p-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div>
                            <p class="font-mono font-bold text-slate-900">{{ s.folio }} <span class="font-sans font-normal text-slate-500">• {{ s.sold_at }}</span></p>
                            <p class="text-slate-600">{{ s.customer_name }} • <strong class="uppercase">{{ s.payment_method }}</strong></p>
                        </div>
                        <div class="flex items-center gap-2">
                            <strong class="text-sm text-emerald-700">{{ money(s.total_amount) }}</strong>
                            <button type="button" class="rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-800 inline-flex items-center gap-1" @click="shareWhatsapp(s)">
                                <MessageCircle class="h-3.5 w-3.5" /> WA
                            </button>
                            <button type="button" class="rounded-lg border border-slate-300 px-2.5 py-1 font-semibold text-slate-700 inline-flex items-center gap-1" @click="salesModalOpen = false; ticketSale = s">
                                <Printer class="h-3.5 w-3.5" /> Ticket
                            </button>
                        </div>
                    </div>
                    <p v-if="!allShiftSales.length" class="text-center text-xs text-slate-500 py-6">Aún no hay ventas en este turno.</p>
                </div>
            </div>
        </div>

        <!-- F9: Catálogo Rápido Visual -->
        <div v-if="catalogModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="catalogModalOpen = false">
            <div class="w-full max-w-4xl max-h-[88vh] flex flex-col rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-slate-900 text-white px-5 py-3.5 shrink-0">
                    <h3 class="text-sm font-bold flex items-center gap-2"><Grid3X3 class="h-4 w-4 text-fuchsia-400" /> Catálogo Rápido (F9)</h3>
                    <button type="button" class="text-slate-400 hover:text-white" @click="catalogModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-4 border-b border-slate-100 shrink-0">
                    <div class="relative">
                        <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input v-model="catalogQuery" type="text" autofocus placeholder="Filtrar producto..." class="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2 text-sm" />
                    </div>
                </div>
                <div class="p-4 overflow-y-auto grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <article v-for="it in catalogFiltered" :key="it.key" class="rounded-2xl border border-slate-200 p-3.5 space-y-2 flex flex-col justify-between">
                        <div>
                            <div class="flex justify-between items-start gap-2">
                                <h4 class="text-xs font-bold text-slate-900">{{ it.name }}</h4>
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold shrink-0" :class="it.available_base_stock > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'">
                                    {{ it.available_base_stock }}
                                </span>
                            </div>
                            <p class="mt-1 text-[11px] font-bold text-violet-800">{{ it.presentation_name }}</p>
                            <p class="text-[10px] font-mono text-slate-400">{{ it.barcode || it.sku }}</p>
                            <p v-if="it.promo_active" class="mt-1 inline-flex items-center gap-0.5 rounded bg-amber-100 text-amber-800 px-1.5 py-0.5 text-[9px] font-extrabold uppercase">
                                <Sparkles class="h-2.5 w-2.5" /> {{ it.promo_badge }}
                            </p>
                        </div>
                        <div class="flex items-center justify-between pt-2 border-t border-slate-100">
                            <span class="text-sm font-extrabold font-mono text-violet-700">{{ money(resolvePrice(it.presentation)) }}</span>
                            <button type="button" class="rounded-xl bg-violet-600 hover:bg-violet-700 px-3 py-1.5 text-xs font-bold text-white" @click="addToCart(it.product, it.presentation); catalogModalOpen = false">
                                + Agregar
                            </button>
                        </div>
                    </article>
                </div>
            </div>
        </div>

        <!-- Historial Cortes Z -->
        <div v-if="cutsModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="cutsModalOpen = false">
            <div class="w-full max-w-2xl max-h-[85vh] flex flex-col rounded-3xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between bg-slate-900 text-white px-5 py-3.5 shrink-0">
                    <h3 class="text-sm font-bold flex items-center gap-2"><History class="h-4 w-4 text-slate-300" /> Cortes Z Anteriores ({{ props.closedSessions.length }})</h3>
                    <button type="button" class="text-slate-400 hover:text-white" @click="cutsModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="p-4 overflow-y-auto space-y-2.5">
                    <div v-for="c in props.closedSessions" :key="c.id" class="rounded-xl border border-slate-200 p-3.5 text-xs grid gap-2 sm:grid-cols-4">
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
                            <p class="text-slate-500">Contado / Dif.</p>
                            <p class="font-bold" :class="c.difference_amount < 0 ? 'text-rose-600' : 'text-emerald-700'">
                                {{ money(c.closing_counted_amount) }} ({{ c.difference_amount >= 0 ? '+' : '' }}{{ money(c.difference_amount) }})
                            </p>
                        </div>
                    </div>
                    <p v-if="!props.closedSessions.length" class="text-center text-xs text-slate-500 py-6">Aún no hay cortes Z cerrados.</p>
                </div>
            </div>
        </div>

        <!-- F10: Corte X / Cerrar Turno (Z) -->
        <div v-if="cutModalOpen && effectiveActiveSession" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4" @click.self="cutModalOpen = false">
            <div class="w-full max-w-md rounded-3xl bg-white p-5 shadow-2xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900 flex items-center gap-2"><DollarSign class="h-4 w-4 text-violet-600" /> Corte X / Cerrar Caja (Z)</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="cutModalOpen = false"><X class="h-5 w-5" /></button>
                </div>
                <div class="rounded-2xl bg-slate-50 border border-slate-200 p-3.5 space-y-1.5 text-xs">
                    <div class="flex justify-between"><span>Fondo inicial:</span><strong>{{ money(effectiveActiveSession.opening_amount) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas efectivo ({{ effectiveActiveSession.sales_count }} tkts):</span><strong>{{ money(effectiveActiveSession.cash_sales_total) }}</strong></div>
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
                        <input v-model.number="closeForm.closing_counted_amount" type="number" step="0.01" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-base font-bold font-mono" />
                        <p class="mt-1 text-xs font-bold" :class="cutDifferencePreview < 0 ? 'text-rose-600' : 'text-emerald-700'">
                            Diferencia: {{ cutDifferencePreview >= 0 ? '+' : '' }}{{ money(cutDifferencePreview) }}
                        </p>
                    </div>
                    <input v-model="closeForm.notes" type="text" placeholder="Observaciones de cierre (opcional)" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    <div class="flex justify-end gap-2 pt-1">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs font-semibold" @click="cutModalOpen = false">Seguir Abierta (X)</button>
                        <button type="submit" :disabled="closeForm.processing" class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-bold text-white hover:bg-slate-800">Cerrar Turno (Z)</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Desbloqueo PIN Offline -->
        <div v-if="pinModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/75 p-4">
            <div class="w-full max-w-xs rounded-2xl bg-white p-5 shadow-2xl space-y-3 text-center">
                <KeyRound class="h-8 w-8 text-violet-600 mx-auto" />
                <h3 class="text-sm font-bold text-slate-900">Desbloqueo Offline con PIN</h3>
                <p class="text-[11px] text-slate-500">Sin internet. Ingresa tu PIN para abrir turno local.</p>
                <input v-model="pinInput" type="password" inputmode="numeric" maxlength="6" placeholder="••••" class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-center text-lg font-bold tracking-widest" @keyup.enter="confirmOfflinePin" />
                <p v-if="pinError" class="text-[11px] font-semibold text-rose-600">{{ pinError }}</p>
                <div class="flex gap-2">
                    <button type="button" class="flex-1 rounded-xl border border-slate-300 py-2 text-xs" @click="pinModalOpen = false">Cancelar</button>
                    <button type="button" class="flex-1 rounded-xl bg-violet-600 py-2 text-xs font-bold text-white" @click="confirmOfflinePin">Confirmar</button>
                </div>
            </div>
        </div>

        <!-- Modal Bloqueante de Aviso de Promoción (SOLO cierra con Enter, Escape o click en X) -->
        <div
            v-if="promoModal"
            class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/75 p-4"
            role="alertdialog"
            aria-modal="true"
        >
            <div class="w-full max-w-md rounded-3xl bg-white shadow-2xl border-2 border-amber-400 overflow-hidden">
                <div class="flex items-center justify-between bg-gradient-to-r from-amber-500 to-orange-500 px-5 py-3.5 text-white">
                    <div class="flex items-center gap-2 font-extrabold text-sm">
                        <Sparkles class="h-5 w-5" />
                        <span>{{ promoModal.promo_badge }}</span>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg bg-white/20 hover:bg-white/30 p-1 text-white transition"
                        title="Cerrar aviso (Enter / Escape)"
                        @click="closePromoModal"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-6 space-y-4 text-center">
                    <div>
                        <p class="text-base font-extrabold text-slate-900">{{ promoModal.product_name }}</p>
                        <p class="text-xs font-bold text-violet-700 mt-0.5">{{ promoModal.presentation_name }} • {{ money(promoModal.price) }}</p>
                    </div>
                    <div class="rounded-2xl bg-amber-50 border border-amber-200 p-4 text-sm font-semibold text-amber-950 leading-relaxed">
                        {{ promoModal.promo_message }}
                    </div>
                    <p class="text-[11px] text-slate-500">
                        Presiona <kbd class="rounded bg-slate-100 border border-slate-300 px-1.5 py-0.5 font-mono font-bold text-slate-800">Enter</kbd>,
                        <kbd class="rounded bg-slate-100 border border-slate-300 px-1.5 py-0.5 font-mono font-bold text-slate-800">Esc</kbd>
                        o haz click en la <strong>X</strong> para continuar cobrando.
                    </p>
                </div>
            </div>
        </div>

        <!-- Aviso propio si el cajero intenta Cerrar Sesión con turno abierto -->
        <div
            v-if="logoutConfirmOpen"
            class="fixed inset-0 z-[75] flex items-center justify-center bg-slate-950/75 p-4"
            @click.self="logoutConfirmOpen = false"
        >
            <div class="w-full max-w-md rounded-3xl bg-white p-6 shadow-2xl space-y-4">
                <div class="flex items-start gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
                        <ShieldAlert class="h-5 w-5" />
                    </div>
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900">No has cerrado tu turno</h3>
                        <p class="text-xs text-slate-600 mt-1">
                            <span v-if="effectiveActiveSession">Tienes un turno abierto en <strong>{{ currentTerminalLabel }}</strong>. </span>
                            <span v-if="heldTickets.length">Hay <strong>{{ heldTickets.length }} cuenta(s) en espera</strong>. </span>
                            <span v-if="offlinePendingSales.length">Hay <strong>{{ offlinePendingSales.length }} venta(s) offline pendientes</strong>.</span>
                        </p>
                        <p class="text-[11px] text-slate-500 mt-1">
                            Si sales ahora, tu turno permanecerá abierto y el gerente verá esta caja como <strong>Sin conexión</strong>.
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap justify-end gap-2 pt-2 border-t border-slate-100">
                    <button type="button" class="rounded-xl border border-slate-300 px-3.5 py-2 text-xs font-semibold text-slate-700" @click="logoutConfirmOpen = false">
                        Cancelar
                    </button>
                    <button
                        v-if="effectiveActiveSession"
                        type="button"
                        class="rounded-xl bg-violet-600 hover:bg-violet-700 px-3.5 py-2 text-xs font-bold text-white"
                        @click="logoutConfirmOpen = false; openCutModal()"
                    >
                        Hacer Corte Z primero
                    </button>
                    <button type="button" class="rounded-xl bg-rose-600 hover:bg-rose-700 px-3.5 py-2 text-xs font-bold text-white" @click="forceLogout">
                        Salir de todos modos
                    </button>
                </div>
            </div>
        </div>

        <!-- Modal de Cobro (F12) — Predeterminado en Efectivo -->
        <div
            v-if="paymentModalOpen"
            class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-950/75 p-4"
            @click.self="paymentModalOpen = false"
        >
            <form
                class="w-full max-w-lg rounded-3xl bg-white shadow-2xl overflow-hidden"
                @submit.prevent="canConfirmPayment && submitSale()"
            >
                <div class="bg-slate-950 text-white px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-[11px] uppercase tracking-wider text-slate-400 font-semibold">Total a cobrar ({{ cartUnitsCount }} art.)</p>
                        <p class="text-4xl font-extrabold font-mono text-emerald-400 leading-tight">{{ money(cartTotal) }}</p>
                    </div>
                    <button type="button" class="rounded-xl bg-white/10 hover:bg-white/20 p-2 text-slate-200" @click="paymentModalOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <div class="p-5 space-y-4">
                    <!-- Método de pago (predeterminado: Efectivo) -->
                    <div class="grid grid-cols-4 gap-1.5 text-xs">
                        <button
                            v-for="m in [
                                { id: 'cash', label: 'Efectivo' },
                                { id: 'card', label: 'Tarjeta' },
                                { id: 'transfer', label: 'Transf.' },
                                { id: 'mixed', label: 'Mixto' },
                            ]"
                            :key="m.id"
                            type="button"
                            class="rounded-xl py-2.5 font-bold border transition"
                            :class="paymentMethod === m.id ? 'bg-violet-600 text-white border-violet-600 shadow' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-100'"
                            @click="paymentMethod = m.id; if (m.id === 'cash') nextTick(() => cashInputRef?.focus())"
                        >
                            {{ m.label }}
                        </button>
                    </div>

                    <!-- Efectivo -->
                    <div v-if="paymentMethod === 'cash'" class="space-y-3">
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                class="rounded-xl bg-emerald-100 hover:bg-emerald-200 px-3 py-1.5 text-xs font-bold text-emerald-900"
                                @click="tenderedAmount = Number(cartTotal.toFixed(2))"
                            >
                                Exacto ({{ money(cartTotal) }})
                            </button>
                            <button
                                v-for="bill in quickBills"
                                :key="bill"
                                type="button"
                                class="rounded-xl bg-slate-100 hover:bg-slate-200 px-3 py-1.5 text-xs font-bold text-slate-800"
                                @click="tenderedAmount = bill"
                            >
                                ${{ bill }}
                            </button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-stretch">
                            <div class="space-y-1">
                                <label class="block text-xs font-bold text-slate-700">¿Con cuánto paga? ($)</label>
                                <input
                                    ref="cashInputRef"
                                    v-model.number="tenderedAmount"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="0.00"
                                    class="w-full rounded-2xl border-2 border-violet-400 focus:border-violet-600 px-4 py-3 text-2xl font-extrabold font-mono outline-none"
                                />
                            </div>
                            <div
                                class="rounded-2xl border-2 p-3 flex flex-col justify-center text-right"
                                :class="paymentShortfall > 0 ? 'bg-rose-50 border-rose-300' : 'bg-emerald-50 border-emerald-300'"
                            >
                                <span
                                    class="text-[11px] font-bold uppercase"
                                    :class="paymentShortfall > 0 ? 'text-rose-700' : 'text-emerald-700'"
                                >
                                    {{ paymentShortfall > 0 ? 'Falta' : 'Cambio a entregar' }}
                                </span>
                                <strong
                                    class="text-3xl font-extrabold font-mono"
                                    :class="paymentShortfall > 0 ? 'text-rose-700' : 'text-emerald-900'"
                                >
                                    {{ paymentShortfall > 0 ? money(paymentShortfall) : money(changeAmount) }}
                                </strong>
                            </div>
                        </div>
                    </div>

                    <!-- Mixto -->
                    <div v-else-if="paymentMethod === 'mixed'" class="space-y-2.5">
                        <div class="grid grid-cols-3 gap-2 text-xs">
                            <div>
                                <label class="block text-[11px] font-bold text-slate-600 mb-1">Efectivo ($)</label>
                                <input v-model.number="tenderedAmount" type="number" step="0.01" min="0" class="w-full rounded-xl border border-slate-300 px-2.5 py-2 font-bold font-mono text-sm" />
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-600 mb-1">Tarjeta ($)</label>
                                <input v-model.number="cardAmount" type="number" step="0.01" min="0" class="w-full rounded-xl border border-slate-300 px-2.5 py-2 font-bold font-mono text-sm" />
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-600 mb-1">Transf. ($)</label>
                                <input v-model.number="transferAmount" type="number" step="0.01" min="0" class="w-full rounded-xl border border-slate-300 px-2.5 py-2 font-bold font-mono text-sm" />
                            </div>
                        </div>
                        <p class="text-xs font-bold text-right" :class="paymentShortfall > 0 ? 'text-rose-600' : 'text-emerald-700'">
                            {{ paymentShortfall > 0 ? `Falta cubrir: ${money(paymentShortfall)}` : `Cambio: ${money(changeAmount)}` }}
                        </p>
                    </div>

                    <!-- Tarjeta -->
                    <div v-if="paymentMethod === 'card' || paymentMethod === 'mixed'" class="grid grid-cols-2 gap-2 rounded-2xl bg-sky-50 border border-sky-200 p-3 text-xs">
                        <input v-model="authCode" type="text" placeholder="No. Autorización (terminal)" class="rounded-lg border border-sky-300 bg-white px-2.5 py-2" />
                        <input v-model="cardLast4" type="text" maxlength="4" placeholder="Últimos 4 dígitos" class="rounded-lg border border-sky-300 bg-white px-2.5 py-2" />
                    </div>

                    <!-- Transferencia -->
                    <div v-if="paymentMethod === 'transfer' || paymentMethod === 'mixed'" class="space-y-2 rounded-2xl bg-amber-50 border border-amber-200 p-3 text-xs">
                        <div class="grid grid-cols-2 gap-2">
                            <input v-model="bankName" type="text" placeholder="Banco emisor" class="rounded-lg border border-amber-300 bg-white px-2.5 py-2" />
                            <input v-model="transferReference" type="text" placeholder="Folio / Clave rastreo" class="rounded-lg border border-amber-300 bg-white px-2.5 py-2" />
                        </div>
                        <label class="flex items-center gap-2 text-[11px] font-semibold text-amber-900">
                            <input v-model="transferVerified" type="checkbox" class="rounded border-amber-400 text-emerald-600" />
                            Transferencia ya confirmada en banco
                        </label>
                    </div>

                    <div
                        class="rounded-xl px-3 py-1.5 text-[11px] font-semibold text-center"
                        :class="willOpenDrawer ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'"
                    >
                        Cajón de dinero: {{ willOpenDrawer ? 'Se abrirá al confirmar' : 'NO se abre (tarjeta / transferencia)' }}
                    </div>

                    <div class="flex gap-2 pt-1">
                        <button type="button" class="rounded-2xl border border-slate-300 px-4 py-3 text-xs font-bold text-slate-700" @click="paymentModalOpen = false">
                            Cancelar (Esc)
                        </button>
                        <button
                            type="submit"
                            :disabled="!canConfirmPayment"
                            class="flex-1 inline-flex items-center justify-center gap-2 rounded-2xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 py-3.5 text-base font-extrabold text-white shadow-lg"
                        >
                            <Check class="h-5 w-5" />
                            {{ isOnline ? 'CONFIRMAR COBRO (Enter)' : 'GUARDAR OFFLINE (Enter)' }}
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <BarcodeScannerModal :open="scannerOpen" title="Escanear producto en Caja POS" @close="scannerOpen = false" @detected="handleScan" />
        <ThermalTicketModal
            :open="Boolean(ticketSale)"
            type="pos_sale"
            :data="ticketSale"
            :auto-close-on-print="true"
            :printer-error="ticketPrinterError"
            @close="ticketSale = null; ticketPrinterError = ''; focusScanner()"
        />
    </div>
</template>
