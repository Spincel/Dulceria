<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Calculator,
    Camera,
    Check,
    CreditCard,
    DollarSign,
    History,
    Lock,
    Minus,
    Plus,
    Printer,
    Receipt,
    ScanBarcode,
    Search,
    ShoppingBag,
    Store,
    Trash2,
    Unlock,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import BarcodeScannerModal from '../../Components/BarcodeScannerModal.vue';
import ThermalTicketModal from '../../Components/ThermalTicketModal.vue';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    posLocations: Array,
    selectedLocationId: Number,
    activeSession: Object,
    products: Array,
    customers: Array,
    recentSales: Array,
    closedSessions: Array,
});

const activeTab = ref('pos'); // 'pos' | 'sales' | 'cuts'
const locationId = ref(props.selectedLocationId || '');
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
const saleNotes = ref('');
const lastScanNotice = ref('');

const ticketSale = ref(null);
const cutModalOpen = ref(false);

const changeBranch = () => {
    router.get('/pos', { location_id: locationId.value || undefined }, { preserveState: false });
};

const openForm = useForm({
    location_id: props.selectedLocationId,
    opening_amount: 1000,
    notes: 'Apertura de caja',
});

const submitOpenSession = () => {
    openForm.location_id = locationId.value;
    openForm.post('/pos/open', {
        preserveScroll: true,
    });
};

const closeForm = useForm({
    closing_counted_amount: props.activeSession?.expected_cash_amount || 0,
    notes: '',
});

const openCutModal = () => {
    closeForm.closing_counted_amount = props.activeSession?.expected_cash_amount || 0;
    closeForm.notes = '';
    cutModalOpen.value = true;
};

const submitCloseSession = () => {
    if (!props.activeSession) return;
    closeForm.post(`/pos/sessions/${props.activeSession.id}/close`, {
        preserveScroll: true,
        onSuccess: () => {
            cutModalOpen.value = false;
        },
    });
};

const filteredProducts = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.products;
    return props.products.filter(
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
    if (activeTab.value === 'pos' && props.activeSession) {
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
    customer_id: null,
    price_tier: 'public',
    payment_method: 'cash',
    tendered_amount: 0,
    card_amount: 0,
    transfer_amount: 0,
    payment_reference: '',
    notes: '',
    items: [],
});

const submitSale = () => {
    if (!props.activeSession || !cart.value.length) return;

    saleForm.pos_session_id = props.activeSession.id;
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
    saleForm.notes = saleNotes.value;
    saleForm.items = cart.value.map((i) => ({
        product_id: i.product_id,
        presentation_id: i.presentation_id,
        quantity: i.quantity,
    }));

    saleForm.post('/pos/sales', {
        preserveScroll: true,
        onSuccess: () => {
            cart.value = [];
            customerId.value = '';
            priceTier.value = 'public';
            paymentMethod.value = 'cash';
            tenderedAmount.value = 0;
            cardAmount.value = 0;
            transferAmount.value = 0;
            paymentReference.value = '';
            saleNotes.value = '';
            if (props.recentSales?.[0]) {
                ticketSale.value = props.recentSales[0];
            }
        },
    });
};

const cutDifferencePreview = computed(() =>
    Number(closeForm.closing_counted_amount || 0) - Number(props.activeSession?.expected_cash_amount || 0)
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

        <!-- Barra superior de Sucursal, Estado de Caja y Tabs -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-2">
                    <Store class="h-4 w-4 text-violet-600" />
                    <select v-model="locationId" class="rounded-xl border border-slate-300 px-3 py-2 text-xs font-bold bg-white" @change="changeBranch">
                        <option v-for="loc in props.posLocations" :key="loc.id" :value="loc.id">
                            {{ loc.name }}
                        </option>
                    </select>
                </div>

                <span
                    class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold"
                    :class="props.activeSession ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                >
                    <Unlock v-if="props.activeSession" class="h-3.5 w-3.5" />
                    <Lock v-else class="h-3.5 w-3.5" />
                    {{ props.activeSession ? `Caja Abierta (Turno ${props.activeSession.opened_at})` : 'Caja Cerrada' }}
                </span>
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
                    Tickets del Turno ({{ props.recentSales.length }})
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
                    v-if="props.activeSession"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                    @click="openCutModal"
                >
                    <Calculator class="h-3.5 w-3.5" /> Corte X / Cerrar Caja (Z)
                </button>
            </div>
        </section>

        <!-- Apertura de caja si está cerrada -->
        <section v-if="!props.activeSession && activeTab === 'pos'" class="max-w-md mx-auto rounded-2xl border border-slate-200 bg-white p-6 space-y-4">
            <div class="text-center space-y-1">
                <Unlock class="h-8 w-8 text-violet-600 mx-auto" />
                <h2 class="text-base font-bold text-slate-900">Abrir Turno de Caja</h2>
                <p class="text-xs text-slate-500">Registra el fondo inicial en efectivo para comenzar a cobrar en esta sucursal.</p>
            </div>
            <form class="space-y-3" @submit.prevent="submitOpenSession">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Fondo inicial de caja ($)</label>
                    <input v-model.number="openForm.opening_amount" type="number" step="0.01" min="0" required class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-base font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Notas de apertura</label>
                    <input v-model="openForm.notes" type="text" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                </div>
                <button type="submit" :disabled="openForm.processing" class="w-full rounded-xl bg-violet-600 px-4 py-3 text-sm font-bold text-white hover:bg-violet-700">
                    Iniciar Turno de Caja
                </button>
            </form>
        </section>

        <!-- TAB 1: PUNTO DE VENTA ACTIVO -->
        <div v-else-if="activeTab === 'pos' && props.activeSession" class="grid gap-5 lg:grid-cols-12 items-start">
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

                    <input
                        v-if="paymentMethod !== 'cash'"
                        v-model="paymentReference"
                        type="text"
                        placeholder="Folio de autorización / referencia bancaria (opcional)"
                        class="w-full rounded-xl border border-slate-300 px-3 py-2"
                    />

                    <button
                        type="button"
                        :disabled="!cart.length || saleForm.processing"
                        class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                        @click="submitSale"
                    >
                        <CreditCard class="h-4 w-4" />
                        Cobrar e Imprimir Ticket ({{ money(cartTotal) }})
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
                    <div class="flex items-center gap-3">
                        <strong class="text-sm text-emerald-700">{{ money(s.total_amount) }}</strong>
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
        <div v-if="cutModalOpen && props.activeSession" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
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
                    <div class="flex justify-between"><span>Fondo inicial:</span><strong>{{ money(props.activeSession.opening_amount) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas efectivo ({{ props.activeSession.sales_count }} tickets):</span><strong>{{ money(props.activeSession.cash_sales_total) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas tarjeta:</span><strong>{{ money(props.activeSession.card_sales_total) }}</strong></div>
                    <div class="flex justify-between"><span>Ventas transferencia:</span><strong>{{ money(props.activeSession.transfer_sales_total) }}</strong></div>
                    <div class="flex justify-between border-t border-slate-200 pt-1.5 text-sm font-bold text-violet-800">
                        <span>Efectivo esperado en caja:</span>
                        <span>{{ money(props.activeSession.expected_cash_amount) }}</span>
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

        <ThermalTicketModal
            :open="Boolean(ticketSale)"
            type="pos_sale"
            :data="ticketSale"
            @close="ticketSale = null"
        />
    </AppLayout>
</template>
