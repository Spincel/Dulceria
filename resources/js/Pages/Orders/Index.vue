<script setup>
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, CreditCard, MapPin, Navigation, PenTool, Receipt, Truck, X, XCircle } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import OrderRouteMapModal from '../../Components/OrderRouteMapModal.vue';
import { echo } from '../../echo';

const props = defineProps({
    orders: Array,
    warehouse: Object,
    filters: Object,
});

const statusFilter = ref(props.filters.status || '');
const paymentFilter = ref(props.filters.payment_status || '');
const routeModalOpen = ref(false);
const routeModalOrder = ref(null);
const routeModalMultiOrders = ref([]);

const openOrderRoute = (order) => {
    routeModalOrder.value = order;
    routeModalMultiOrders.value = [];
    routeModalOpen.value = true;
};

const openAllRoutesMap = () => {
    routeModalOrder.value = null;
    routeModalMultiOrders.value = props.orders || [];
    routeModalOpen.value = true;
};

let echoChannel = null;
onMounted(() => {
    try {
        echoChannel = echo.channel('warehouse.fulfillment');
        echoChannel.listen('.zone.order.updated', () => {
            router.reload({ only: ['orders'] });
        });
    } catch {
        // Fallback silencioso si WebSocket no está disponible
    }
});

onUnmounted(() => {
    if (echoChannel) {
        echo.leave('warehouse.fulfillment');
    }
});

const applyFilters = () => {
    router.get('/orders', {
        status: statusFilter.value || undefined,
        payment_status: paymentFilter.value || undefined,
    }, { preserveState: true, replace: true });
};

// Modal Abono / Pago
const paymentModalOrder = ref(null);
const paymentForm = useForm({
    amount: 0,
    method: 'cash',
    reference: '',
    notes: '',
});

const openPaymentModal = (order) => {
    paymentModalOrder.value = order;
    paymentForm.amount = order.balance_due;
    paymentForm.method = 'cash';
    paymentForm.reference = '';
    paymentForm.notes = '';
};

const submitPayment = () => {
    paymentForm.post(`/orders/${paymentModalOrder.value.id}/payments`, {
        preserveScroll: true,
        onSuccess: () => {
            paymentModalOrder.value = null;
        },
    });
};

// Modal Confirmar Entrega con Firma Digital
const deliverModalOrder = ref(null);
const sigCanvas = ref(null);
const isDrawing = ref(false);
const deliverForm = useForm({
    received_by_name: '',
    delivery_signature: '',
    payment_amount: 0,
    payment_method: 'cash',
    payment_reference: '',
});

const openDeliverModal = async (order) => {
    deliverModalOrder.value = order;
    deliverForm.received_by_name = '';
    deliverForm.delivery_signature = '';
    deliverForm.payment_amount = order.balance_due > 0 && order.payment_terms !== 'credit' ? order.balance_due : 0;
    deliverForm.payment_method = order.payment_terms === 'transfer' ? 'transfer' : 'cash';
    deliverForm.payment_reference = '';
    await nextTick();
    clearSignature();
};

const getCanvasCoords = (e) => {
    const canvas = sigCanvas.value;
    const rect = canvas.getBoundingClientRect();
    const point = e.touches ? e.touches[0] : e;
    return {
        x: ((point.clientX - rect.left) / rect.width) * canvas.width,
        y: ((point.clientY - rect.top) / rect.height) * canvas.height,
    };
};

const startSig = (e) => {
    if (!sigCanvas.value) return;
    isDrawing.value = true;
    const ctx = sigCanvas.value.getContext('2d');
    const { x, y } = getCanvasCoords(e);
    ctx.beginPath();
    ctx.moveTo(x, y);
};

const drawSig = (e) => {
    if (!isDrawing.value || !sigCanvas.value) return;
    const ctx = sigCanvas.value.getContext('2d');
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.strokeStyle = '#0f172a';
    const { x, y } = getCanvasCoords(e);
    ctx.lineTo(x, y);
    ctx.stroke();
    deliverForm.delivery_signature = sigCanvas.value.toDataURL('image/png');
};

const endSig = () => {
    isDrawing.value = false;
};

const clearSignature = () => {
    if (!sigCanvas.value) return;
    const ctx = sigCanvas.value.getContext('2d');
    ctx.clearRect(0, 0, sigCanvas.value.width, sigCanvas.value.height);
    deliverForm.delivery_signature = '';
};

const submitDelivery = () => {
    deliverForm.post(`/orders/${deliverModalOrder.value.id}/deliver`, {
        preserveScroll: true,
        onSuccess: () => {
            deliverModalOrder.value = null;
        },
    });
};

const cancelOrder = (id) => {
    router.post(`/orders/${id}/cancel`, {}, { preserveScroll: true });
};

const statusMap = {
    confirmed: { label: 'Confirmado', cls: 'bg-violet-100 text-violet-800' },
    picking: { label: 'En Surtido', cls: 'bg-amber-100 text-amber-800' },
    ready_for_route: { label: 'Listo para Ruta', cls: 'bg-sky-100 text-sky-800' },
    in_delivery: { label: 'En Entrega', cls: 'bg-indigo-100 text-indigo-800' },
    delivered: { label: 'Entregado', cls: 'bg-emerald-100 text-emerald-800' },
    cancelled: { label: 'Cancelado', cls: 'bg-rose-100 text-rose-800' },
};

const payStatusMap = {
    pending: { label: 'Pago Pendiente', cls: 'bg-rose-50 text-rose-700' },
    partial: { label: 'Abono Parcial', cls: 'bg-amber-50 text-amber-800' },
    paid: { label: 'Pagado', cls: 'bg-emerald-50 text-emerald-700' },
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));
</script>

<template>
    <Head title="Pedidos, Pagos y Entregas" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Seguimiento de Pedidos, Pagos y Entregas</h1>
                <p class="text-xs text-slate-500">Control completo de abonos, saldos por cobrar y confirmación de entrega en ruta</p>
            </div>
        </template>

        <!-- Filtros -->
        <section class="flex flex-wrap items-center justify-between gap-2 bg-white p-4 rounded-2xl border border-slate-200">
            <div class="flex flex-wrap gap-2">
                <select v-model="statusFilter" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white" @change="applyFilters">
                    <option value="">Todos los estatus de pedido</option>
                    <option value="confirmed">Confirmado</option>
                    <option value="picking">En Surtido</option>
                    <option value="ready_for_route">Listo para Ruta</option>
                    <option value="in_delivery">En Entrega</option>
                    <option value="delivered">Entregado</option>
                    <option value="cancelled">Cancelado</option>
                </select>

                <select v-model="paymentFilter" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white" @change="applyFilters">
                    <option value="">Todos los estatus de pago</option>
                    <option value="pending">Pendiente</option>
                    <option value="partial">Abono Parcial</option>
                    <option value="paid">Pagado</option>
                </select>
            </div>

            <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 bg-violet-50 px-3.5 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                @click="openAllRoutesMap"
            >
                <Navigation class="h-3.5 w-3.5" /> Mapa General de Entregas
            </button>
        </section>

        <!-- Tarjetas de pedidos -->
        <section class="space-y-3">
            <article v-for="o in props.orders" :key="o.id" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <span class="font-mono font-bold text-slate-900">{{ o.folio }}</span>
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusMap[o.status]?.cls">
                                {{ statusMap[o.status]?.label || o.status }}
                            </span>
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="payStatusMap[o.payment_status]?.cls">
                                {{ payStatusMap[o.payment_status]?.label || o.payment_status }}
                            </span>
                            <span
                                v-if="o.is_cross_zone"
                                class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-800"
                            >
                                <AlertTriangle class="h-3 w-3" /> Otra Zona
                            </span>
                        </div>
                        <p class="font-bold text-slate-900">{{ o.customer_name }} <span class="text-xs font-normal text-slate-500">({{ o.zone_name }})</span></p>
                        <p class="text-xs text-slate-600 flex items-center gap-1">
                            <MapPin class="h-3.5 w-3.5 text-violet-600 shrink-0" />
                            <span>{{ o.customer_address || 'Sin dirección' }}</span>
                        </p>
                        <p class="text-xs text-slate-500">
                            Pedido: {{ o.ordered_at }}
                            <span v-if="o.vehicle_snapshot"> • <Truck class="inline h-3.5 w-3.5 text-violet-600" /> {{ o.vehicle_snapshot }} ({{ o.driver_name }})</span>
                            <span v-if="o.delivered_at"> • Entregado a <strong>{{ o.received_by_name }}</strong> ({{ o.delivered_at }})</span>
                        </p>
                    </div>

                    <div class="text-right text-xs space-y-0.5">
                        <p class="text-base font-bold text-slate-900">{{ money(o.total_amount) }}</p>
                        <p class="text-emerald-700 font-semibold">Pagado: {{ money(o.paid_amount) }}</p>
                        <p class="font-bold" :class="o.balance_due > 0 ? 'text-rose-600' : 'text-slate-500'">
                            Saldo: {{ money(o.balance_due) }}
                        </p>
                    </div>
                </div>

                <div class="grid gap-1 text-xs text-slate-600 sm:grid-cols-2 border-t border-slate-100 pt-2">
                    <div v-for="i in o.items" :key="i.id">
                        • {{ i.product_name }}: <strong>{{ i.quantity_picked || i.quantity_ordered }} × {{ i.presentation_name }}</strong> ({{ money(i.subtotal) }})
                    </div>
                </div>

                <!-- Historial de abonos -->
                <div v-if="o.payments.length" class="rounded-xl bg-slate-50 p-2.5 text-xs space-y-1">
                    <p class="font-semibold text-slate-700 flex items-center gap-1"><Receipt class="h-3.5 w-3.5" /> Abonos registrados:</p>
                    <div v-for="p in o.payments" :key="p.id" class="flex justify-between text-slate-600">
                        <span>{{ p.paid_at }} • {{ p.method }} {{ p.reference ? `(${p.reference})` : '' }}</span>
                        <strong class="text-emerald-700">{{ money(p.amount) }}</strong>
                    </div>
                </div>

                <!-- Acciones -->
                <div class="flex flex-wrap justify-between items-center gap-2 pt-1">
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-semibold text-violet-700 hover:bg-violet-100"
                        @click="openOrderRoute(o)"
                    >
                        <Navigation class="h-3.5 w-3.5" /> Ver Ubicación y Ruta
                    </button>

                    <div class="flex flex-wrap justify-end gap-2">
                    <button
                        v-if="o.balance_due > 0 && o.status !== 'cancelled'"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                        @click="openPaymentModal(o)"
                    >
                        <CreditCard class="h-3.5 w-3.5" /> Registrar Abono / Pago
                    </button>

                    <button
                        v-if="['ready_for_route', 'in_delivery'].includes(o.status)"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-violet-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-violet-700"
                        @click="openDeliverModal(o)"
                    >
                        <CheckCircle2 class="h-3.5 w-3.5" /> Confirmar Entrega
                    </button>

                    <button
                        v-if="!['delivered', 'cancelled'].includes(o.status)"
                        type="button"
                        class="inline-flex items-center gap-1 rounded-xl border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50"
                        @click="cancelOrder(o.id)"
                    >
                        <XCircle class="h-3.5 w-3.5" /> Cancelar
                    </button>
                    </div>
                </div>
            </article>

            <p v-if="!props.orders.length" class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center text-xs text-slate-500">
                Aún no hay pedidos de zona registrados.
            </p>
        </section>

        <!-- Modal Registrar Abono -->
        <div v-if="paymentModalOrder" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900">Registrar Pago — {{ paymentModalOrder.folio }}</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="paymentModalOrder = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitPayment">
                    <p class="text-xs text-slate-600">Saldo pendiente: <strong class="text-rose-600">{{ money(paymentModalOrder.balance_due) }}</strong></p>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Monto a abonar ($) *</label>
                        <input v-model.number="paymentForm.amount" type="number" step="0.01" min="0.01" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Método de pago</label>
                        <select v-model="paymentForm.method" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                            <option value="cash">Efectivo</option>
                            <option value="transfer">Transferencia</option>
                            <option value="card">Tarjeta</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Referencia / Folio transferencia</label>
                        <input v-model="paymentForm.reference" type="text" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="paymentModalOrder = null">Cancelar</button>
                        <button type="submit" :disabled="paymentForm.processing" class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white">Guardar Pago</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Confirmar Entrega con Firma Digital -->
        <div v-if="deliverModalOrder" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900">Confirmar Entrega — {{ deliverModalOrder.folio }}</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="deliverModalOrder = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitDelivery">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Nombre de quien recibe *</label>
                        <input v-model="deliverForm.received_by_name" type="text" required placeholder="Ej. Sra. Rosa (Dueña)" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>

                    <div class="space-y-1">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-semibold text-slate-700 flex items-center gap-1"><PenTool class="h-3.5 w-3.5" /> Firma de recibido (opcional)</span>
                            <button type="button" class="text-violet-600 hover:underline" @click="clearSignature">Limpiar</button>
                        </div>
                        <canvas
                            ref="sigCanvas"
                            width="360"
                            height="120"
                            class="w-full rounded-xl border border-slate-300 bg-slate-50 touch-none"
                            @mousedown="startSig"
                            @mousemove="drawSig"
                            @mouseup="endSig"
                            @mouseleave="endSig"
                            @touchstart.prevent="startSig"
                            @touchmove.prevent="drawSig"
                            @touchend="endSig"
                        />
                    </div>

                    <div v-if="deliverModalOrder.balance_due > 0" class="rounded-xl bg-emerald-50 border border-emerald-200 p-3 space-y-2 text-xs">
                        <p class="font-semibold text-emerald-900">Saldo pendiente: {{ money(deliverModalOrder.balance_due) }}</p>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-[11px] text-emerald-800">Cobro al entregar ($)</label>
                                <input v-model.number="deliverForm.payment_amount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-emerald-300 bg-white px-2.5 py-1.5 font-bold" />
                            </div>
                            <div>
                                <label class="block text-[11px] text-emerald-800">Método</label>
                                <select v-model="deliverForm.payment_method" class="w-full rounded-lg border border-emerald-300 bg-white px-2 py-1.5">
                                    <option value="cash">Efectivo</option>
                                    <option value="transfer">Transferencia</option>
                                    <option value="card">Tarjeta</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="deliverModalOrder = null">Cancelar</button>
                        <button type="submit" :disabled="deliverForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white">
                            Confirmar Entregado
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
    </AppLayout>
</template>
