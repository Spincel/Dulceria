<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    BellRing,
    CheckCircle2,
    ClipboardCheck,
    Clock,
    MapPin,
    Navigation,
    Package,
    Printer,
    ScanBarcode,
    Send,
    Truck,
    User,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import OrderRouteMapModal from '../../Components/OrderRouteMapModal.vue';
import ThermalTicketModal from '../../Components/ThermalTicketModal.vue';
import { echo } from '../../echo';
import { useBarcodeScanner } from '../../composables/useBarcodeScanner';

const props = defineProps({
    orders: Array,
    vehicles: Array,
    warehouse: Object,
});

const routeModalOpen = ref(false);
const routeModalOrder = ref(null);
const routeModalMultiOrders = ref([]);
const ticketModalOrder = ref(null);
const autoPrintNewOrders = ref(false);
const verifiedLoadItems = reactive({});

const openOrderRoute = (order) => {
    routeModalOrder.value = order;
    routeModalMultiOrders.value = [];
    routeModalOpen.value = true;
};

const openAllRoutesMap = () => {
    routeModalOrder.value = null;
    routeModalMultiOrders.value = filteredOrders.value;
    routeModalOpen.value = true;
};

const activeColumn = ref('all');
const liveAlertText = ref('');
const pickedInputs = reactive({});
const lastScannedNotice = ref('');

// Inicializar cantidades de surtido
const getPickedQty = (item) => {
    if (pickedInputs[item.id] === undefined) {
        pickedInputs[item.id] = item.quantity_picked > 0 ? item.quantity_picked : item.quantity_ordered;
    }
    return pickedInputs[item.id];
};

const playNotificationBeep = () => {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(880, ctx.currentTime);
        gain.gain.setValueAtTime(0.08, ctx.currentTime);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.18);
    } catch {
        // Ignorar bloqueo de autoplay si el usuario aún no interactuó
    }
};

let channel = null;

onMounted(() => {
    try {
        channel = echo.channel('warehouse.fulfillment');
        channel.listen('.zone.order.updated', (event) => {
            if (event.order?.action === 'created') {
                liveAlertText.value = `Nuevo pedido de zona: ${event.order.folio} — ${event.order.customer_name}`;
                playNotificationBeep();
                if (autoPrintNewOrders.value) {
                    ticketModalOrder.value = event.order;
                    setTimeout(() => window.print(), 350);
                }
            }
            router.reload({ only: ['orders', 'alertsSummary'] });
        });
    } catch {
        // Fallback silencioso si WebSocket no está disponible
    }
});

onUnmounted(() => {
    if (channel) {
        echo.leave('warehouse.fulfillment');
    }
});

// Escaneo rápido en almacén para verificar surtido
useBarcodeScanner((code) => {
    for (const order of props.orders) {
        if (!['confirmed', 'picking'].includes(order.status)) continue;
        const item = order.items.find((i) => i.barcode === code || i.sku === code);
        if (item) {
            const current = getPickedQty(item);
            pickedInputs[item.id] = current;
            lastScannedNotice.value = `Verificado en ${order.folio}: ${item.product_name} (${item.presentation_name})`;
            return;
        }
    }
    lastScannedNotice.value = `Código ${code} escaneado.`;
});

const startPicking = (orderId) => {
    router.post(`/orders/${orderId}/start-picking`, {}, { preserveScroll: true });
};

const completePicking = (order) => {
    const items = order.items.map((i) => ({
        id: i.id,
        quantity_picked: Number(getPickedQty(i) ?? i.quantity_ordered),
    }));
    router.post(`/orders/${order.id}/complete-picking`, { items }, { preserveScroll: true });
};

// Modal salida a ruta con Flotilla
const dispatchOrderModal = ref(null);
const nowLocalInput = () => {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    return d.toISOString().slice(0, 16);
};

const dispatchForm = useForm({
    vehicle_id: props.vehicles[0]?.id || '',
    driver_name: props.vehicles[0]?.driver_default || '',
    vehicle_snapshot: '',
    dispatched_at: nowLocalInput(),
});

const openDispatchModal = (order) => {
    dispatchOrderModal.value = order;
    dispatchForm.vehicle_id = order.vehicle_id || props.vehicles[0]?.id || '';
    dispatchForm.driver_name = order.driver_name || props.vehicles[0]?.driver_default || '';
    dispatchForm.dispatched_at = nowLocalInput();
    (order.items || []).forEach((item) => {
        verifiedLoadItems[item.id] = (item.quantity_picked || item.quantity_ordered) >= item.quantity_ordered;
    });
};

const allDispatchItemsVerified = computed(() => {
    if (!dispatchOrderModal.value) return false;
    return (dispatchOrderModal.value.items || []).every((item) => Boolean(verifiedLoadItems[item.id]));
});

const onVehicleChange = () => {
    const v = props.vehicles.find((item) => item.id === Number(dispatchForm.vehicle_id));
    if (v) {
        dispatchForm.driver_name = v.driver_default || dispatchForm.driver_name;
    }
};

const confirmDispatch = () => {
    dispatchForm.post(`/orders/${dispatchOrderModal.value.id}/dispatch`, {
        preserveScroll: true,
        onSuccess: () => {
            dispatchOrderModal.value = null;
        },
    });
};

const filteredOrders = computed(() => {
    if (activeColumn.value === 'all') return props.orders;
    if (activeColumn.value === 'pending') {
        return props.orders.filter((o) => ['confirmed', 'picking'].includes(o.status));
    }
    return props.orders.filter((o) => o.status === activeColumn.value);
});

const counts = computed(() => ({
    pending: props.orders.filter((o) => ['confirmed', 'picking'].includes(o.status)).length,
    ready: props.orders.filter((o) => o.status === 'ready_for_route').length,
    in_delivery: props.orders.filter((o) => o.status === 'in_delivery').length,
}));

const statusBadge = {
    confirmed: { label: 'Nuevo (Por Surtir)', cls: 'bg-violet-100 text-violet-800' },
    picking: { label: 'Surtiendo Ahora', cls: 'bg-amber-100 text-amber-800' },
    ready_for_route: { label: 'Listo para Ruta', cls: 'bg-sky-100 text-sky-800' },
    in_delivery: { label: 'En Entrega', cls: 'bg-indigo-100 text-indigo-800' },
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));
</script>

<template>
    <Head title="Surtido en Tiempo Real — Almacén" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Tablero de Surtido en Tiempo Real (Almacén General)</h1>
                <p class="text-xs text-slate-500">Conectado vía Reverb WebSockets • Los pedidos de vendedores de zona llegan al instante</p>
            </div>
        </template>

        <!-- Aviso en tiempo real -->
        <div
            v-if="liveAlertText"
            class="flex items-center justify-between rounded-2xl bg-gradient-to-r from-violet-600 to-fuchsia-600 px-4 py-3 text-white shadow"
        >
            <span class="flex items-center gap-2 text-sm font-bold">
                <BellRing class="h-4 w-4 animate-bounce" />
                {{ liveAlertText }}
            </span>
            <button type="button" class="text-xs underline" @click="liveAlertText = ''">Cerrar</button>
        </div>

        <div v-if="lastScannedNotice" class="rounded-xl bg-violet-50 border border-violet-200 px-4 py-2 text-xs font-medium text-violet-900 flex items-center gap-2">
            <ScanBarcode class="h-4 w-4 text-violet-600" />
            {{ lastScannedNotice }}
        </div>

        <!-- Filtros rápidos -->
        <section class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-xl px-4 py-2 text-xs font-semibold transition"
                    :class="activeColumn === 'all' ? 'bg-slate-900 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="activeColumn = 'all'"
                >
                    Todos ({{ props.orders.length }})
                </button>
                <button
                    type="button"
                    class="rounded-xl px-4 py-2 text-xs font-semibold transition"
                    :class="activeColumn === 'pending' ? 'bg-violet-600 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="activeColumn = 'pending'"
                >
                    Por Surtir ({{ counts.pending }})
                </button>
                <button
                    type="button"
                    class="rounded-xl px-4 py-2 text-xs font-semibold transition"
                    :class="activeColumn === 'ready_for_route' ? 'bg-sky-600 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="activeColumn = 'ready_for_route'"
                >
                    Listos para Ruta ({{ counts.ready }})
                </button>
                <button
                    type="button"
                    class="rounded-xl px-4 py-2 text-xs font-semibold transition"
                    :class="activeColumn === 'in_delivery' ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="activeColumn = 'in_delivery'"
                >
                    En Entrega ({{ counts.in_delivery }})
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 cursor-pointer">
                    <input v-model="autoPrintNewOrders" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                    <Printer class="h-3.5 w-3.5 text-violet-600" />
                    Auto-imprimir nuevos pedidos
                </label>

                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 bg-violet-50 px-3.5 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                    @click="openAllRoutesMap"
                >
                    <Navigation class="h-3.5 w-3.5" />
                    Ver Mapa General de Rutas
                </button>
            </div>
        </section>

        <!-- Lista de pedidos para surtir -->
        <section class="grid gap-4 lg:grid-cols-2">
            <article
                v-for="order in filteredOrders"
                :key="order.id"
                class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4 shadow-xs"
            >
                <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 pb-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-sm font-bold text-slate-900">{{ order.folio }}</span>
                            <span class="rounded-full px-2.5 py-0.5 text-[11px] font-bold" :class="statusBadge[order.status]?.cls">
                                {{ statusBadge[order.status]?.label || order.status }}
                            </span>
                            <span
                                v-if="order.is_cross_zone"
                                class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-800"
                            >
                                <AlertTriangle class="h-3 w-3" /> Otra Zona {{ order.cross_zone_reason ? `(${order.cross_zone_reason})` : '' }}
                            </span>
                        </div>
                        <p class="mt-1 text-sm font-bold text-slate-900">{{ order.customer_name }}</p>
                        <p class="text-xs text-slate-500">
                            {{ order.zone_name }} • Pedido: {{ order.ordered_at }}
                        </p>
                        <p class="text-[11px] text-slate-600 flex items-center gap-1 mt-0.5">
                            <MapPin class="h-3.5 w-3.5 text-violet-600 shrink-0" />
                            <span>{{ order.customer_address || 'Sin dirección' }}</span>
                        </p>
                    </div>

                    <div class="text-right">
                        <p class="text-base font-bold text-violet-700">{{ money(order.total_amount) }}</p>
                        <p class="text-[11px] text-slate-500 uppercase">{{ order.payment_terms }}</p>
                    </div>
                </div>

                <!-- Checklist de surtido -->
                <div class="space-y-2">
                    <div
                        v-for="item in order.items"
                        :key="item.id"
                        class="rounded-xl bg-slate-50 border border-slate-200/80 px-3 py-2.5 flex items-center justify-between gap-3 text-xs"
                    >
                        <div class="min-w-0">
                            <p class="font-bold text-slate-900">{{ item.product_name }}</p>
                            <p class="text-[11px] text-slate-500">
                                {{ item.presentation_name }} • Pedido: <strong>{{ item.quantity_ordered }}</strong>
                            </p>
                        </div>

                        <div v-if="['confirmed', 'picking'].includes(order.status)" class="flex items-center gap-2 shrink-0">
                            <label class="text-[11px] text-slate-500">Surtido:</label>
                            <input
                                :value="getPickedQty(item)"
                                type="number"
                                min="0"
                                class="w-16 rounded-lg border border-slate-300 bg-white px-2 py-1 text-center font-bold"
                                @input="pickedInputs[item.id] = Number($event.target.value)"
                            />
                        </div>
                        <div v-else class="text-right font-bold text-emerald-700 shrink-0">
                            Surtido: {{ item.quantity_picked }}
                        </div>
                    </div>
                </div>

                <p v-if="order.notes" class="rounded-lg bg-amber-50 px-3 py-1.5 text-xs text-amber-800">
                    Nota: {{ order.notes }}
                </p>

                <!-- Vehículo si ya salió -->
                <div v-if="order.vehicle_snapshot || order.driver_name" class="flex flex-wrap gap-3 text-xs text-slate-600">
                    <span v-if="order.vehicle_snapshot" class="inline-flex items-center gap-1">
                        <Truck class="h-3.5 w-3.5 text-violet-600" /> {{ order.vehicle_snapshot }}
                    </span>
                    <span v-if="order.driver_name" class="inline-flex items-center gap-1">
                        <User class="h-3.5 w-3.5 text-sky-600" /> {{ order.driver_name }}
                    </span>
                </div>

                <!-- Botones de flujo -->
                <div class="flex flex-wrap justify-between items-center gap-2 pt-2 border-t border-slate-100">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                            @click="openOrderRoute(order)"
                        >
                            <Navigation class="h-3.5 w-3.5" /> Mapa / Cómo Llegar
                        </button>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            @click="ticketModalOrder = order"
                        >
                            <Printer class="h-3.5 w-3.5" /> Imprimir Hoja
                        </button>
                    </div>

                    <div class="flex flex-wrap justify-end gap-2">
                    <button
                        v-if="order.status === 'confirmed'"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-amber-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-amber-700"
                        @click="startPicking(order.id)"
                    >
                        <Clock class="h-3.5 w-3.5" /> Iniciar Surtido
                    </button>

                    <button
                        v-if="['confirmed', 'picking'].includes(order.status)"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                        @click="completePicking(order)"
                    >
                        <ClipboardCheck class="h-3.5 w-3.5" /> Surtido Completo (Listo Ruta)
                    </button>

                    <button
                        v-if="order.status === 'ready_for_route'"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-700"
                        @click="openDispatchModal(order)"
                    >
                        <Send class="h-3.5 w-3.5" /> Asignar Unidad y Salir a Ruta
                    </button>

                    <span v-if="order.status === 'in_delivery'" class="inline-flex items-center gap-1 text-xs font-semibold text-indigo-700">
                        <CheckCircle2 class="h-4 w-4" /> En ruta de entrega ({{ order.dispatched_at }})
                    </span>
                    </div>
                </div>
            </article>

            <div v-if="!filteredOrders.length" class="lg:col-span-2 rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-xs text-slate-500">
                <Package class="h-8 w-8 text-slate-300 mx-auto mb-2" />
                No hay pedidos en esta bandeja por el momento.
            </div>
        </section>

        <!-- Modal asignar vehículo/chofer al salir a ruta -->
        <div v-if="dispatchOrderModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900">Salir a Entrega — {{ dispatchOrderModal.folio }}</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="dispatchOrderModal = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="confirmDispatch">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Vehículo (Flotilla)</label>
                        <select v-model="dispatchForm.vehicle_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white" @change="onVehicleChange">
                            <option value="">Manual...</option>
                            <option v-for="v in props.vehicles" :key="v.id" :value="v.id">
                                {{ v.name }} ({{ v.plate }} • {{ v.model }})
                            </option>
                        </select>
                        <input v-if="!dispatchForm.vehicle_id" v-model="dispatchForm.vehicle_snapshot" type="text" placeholder="Placas y modelo" class="mt-1.5 w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Chofer / Repartidor</label>
                        <input v-model="dispatchForm.driver_name" type="text" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Hora de Salida</label>
                        <input v-model="dispatchForm.dispatched_at" type="datetime-local" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>

                    <!-- Checklist de confirmación física de productos antes de salir a ruta -->
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-2">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-slate-800">Confirmar productos cargados a unidad</span>
                            <span class="font-bold" :class="allDispatchItemsVerified ? 'text-emerald-700' : 'text-amber-700'">
                                {{ allDispatchItemsVerified ? '100% Verificado' : 'Falta palomear' }}
                            </span>
                        </div>
                        <div class="space-y-1.5 max-h-36 overflow-y-auto">
                            <label
                                v-for="item in dispatchOrderModal.items"
                                :key="item.id"
                                class="flex items-center justify-between gap-2 rounded-lg bg-white border border-slate-200 px-2.5 py-1.5 text-xs cursor-pointer"
                            >
                                <span class="flex items-center gap-2 min-w-0">
                                    <input v-model="verifiedLoadItems[item.id]" type="checkbox" class="rounded border-slate-300 text-emerald-600" />
                                    <span class="truncate font-medium text-slate-800">{{ item.product_name }}</span>
                                </span>
                                <span class="font-bold text-slate-700 shrink-0">
                                    {{ item.quantity_picked || item.quantity_ordered }} / {{ item.quantity_ordered }} {{ item.presentation_name }}
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="dispatchOrderModal = null">Cancelar</button>
                        <button type="submit" :disabled="dispatchForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-700">
                            Confirmar Salida a Ruta
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <OrderRouteMapModal
            :open="routeModalOpen"
            :order="routeModalOrder"
            :orders="routeModalMultiOrders"
            :warehouse="props.warehouse"
            @close="routeModalOpen = false"
        />

        <ThermalTicketModal
            :open="Boolean(ticketModalOrder)"
            type="order"
            :data="ticketModalOrder"
            @close="ticketModalOrder = null"
        />
    </AppLayout>
</template>
