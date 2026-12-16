<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    CheckCircle2,
    CreditCard,
    DollarSign,
    Phone,
    Printer,
    Receipt,
    Search,
    Truck,
    Users,
    Wallet,
    X,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import ThermalTicketModal from '../../Components/ThermalTicketModal.vue';
import { echo } from '../../echo';

const props = defineProps({
    orders: Array,
    debtorCustomers: Array,
    recentPayments: Array,
    summary: Object,
    filters: Object,
});

const search = ref(props.filters.search || '');
const paymentStatus = ref(props.filters.payment_status || 'receivable');
const customerId = ref(props.filters.customer_id || '');
const receiptModalData = ref(null);
let filterTimer = null;

const applyFilters = () => {
    router.get('/collections', {
        search: search.value || undefined,
        payment_status: paymentStatus.value || 'receivable',
        customer_id: customerId.value || undefined,
    }, { preserveState: true, replace: true });
};

watch([search], () => {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(applyFilters, 300);
});

watch([paymentStatus, customerId], () => {
    applyFilters();
});

const toggleDebtorFilter = (id) => {
    customerId.value = Number(customerId.value) === Number(id) ? '' : id;
};

const selectedCustomerAccount = computed(() => {
    if (!customerId.value) return null;
    const customer = props.debtorCustomers.find((c) => Number(c.id) === Number(customerId.value));
    const orders = props.orders || [];
    const totalPurchased = orders.reduce((s, o) => s + Number(o.total_amount || 0), 0);
    const totalPaid = orders.reduce((s, o) => s + Number(o.paid_amount || 0), 0);
    return {
        customer,
        ordersCount: orders.length,
        deliveredCount: orders.filter((o) => o.status === 'delivered').length,
        totalPurchased,
        totalPaid,
        balance: customer ? customer.current_balance : orders.reduce((s, o) => s + Number(o.balance_due || 0), 0),
    };
});

// Modal Registrar Abono / Liquidar con soporte Efectivo (cambio), Tarjeta y Transferencia
const paymentModalOrder = ref(null);
const cashTendered = ref(0);
const bankOrCardType = ref('');
const paymentForm = useForm({
    amount: 0,
    method: 'cash',
    reference: '',
    notes: '',
});

const openPaymentModal = (order) => {
    paymentModalOrder.value = order;
    paymentForm.amount = order.balance_due;
    paymentForm.method = order.payment_terms === 'transfer' ? 'transfer' : 'cash';
    paymentForm.reference = '';
    paymentForm.notes = '';
    cashTendered.value = order.balance_due;
    bankOrCardType.value = '';
};

const cashChange = computed(() =>
    paymentForm.method === 'cash'
        ? Math.max(0, Number(cashTendered.value || 0) - Number(paymentForm.amount || 0))
        : 0
);

const deliveryLabels = {
    confirmed: 'Pendiente de surtir',
    picking: 'En surtido en almacén',
    ready_for_route: 'Listo para salir a ruta',
    in_delivery: 'En camino / En ruta',
    delivered: 'Ya Entregado',
    cancelled: 'Cancelado',
};

const openPaymentReceipt = (order, payment) => {
    receiptModalData.value = {
        payment_id: payment.id,
        folio: order.folio,
        customer_name: order.customer_name,
        delivery_label: order.status === 'delivered'
            ? `Entregado (${order.delivered_at || ''}) a ${order.received_by_name || 'Cliente'}`
            : (deliveryLabels[order.status] || order.status),
        method: payment.method,
        reference: payment.reference,
        notes: payment.notes,
        paid_at: payment.paid_at,
        amount: payment.amount,
        total_amount: order.total_amount,
        paid_amount: order.paid_amount,
        balance_due: order.balance_due,
    };
};

const submitPayment = () => {
    const order = paymentModalOrder.value;
    if (!order) return;

    const amountPaid = Number(paymentForm.amount || 0);
    const methodUsed = paymentForm.method;
    const extraDetail = bankOrCardType.value ? `${bankOrCardType.value}` : '';
    const refFinal = [extraDetail, paymentForm.reference].filter(Boolean).join(' • ');

    paymentForm.reference = refFinal;
    paymentForm.post(`/orders/${order.id}/payments`, {
        preserveScroll: true,
        onSuccess: () => {
            const newPaid = Number(order.paid_amount || 0) + amountPaid;
            const newBalance = Math.max(0, Number(order.total_amount || 0) - newPaid);
            receiptModalData.value = {
                payment_id: 'REC-' + Date.now().toString().slice(-5),
                folio: order.folio,
                customer_name: order.customer_name,
                delivery_label: order.status === 'delivered'
                    ? `Entregado (${order.delivered_at || ''})`
                    : (deliveryLabels[order.status] || order.status),
                method: methodUsed,
                reference: refFinal,
                notes: paymentForm.notes || 'Abono registrado',
                paid_at: new Date().toLocaleString('es-MX'),
                amount: amountPaid,
                total_amount: order.total_amount,
                paid_amount: newPaid,
                balance_due: newBalance,
            };
            paymentModalOrder.value = null;
        },
    });
};

let echoChannel = null;
onMounted(() => {
    try {
        echoChannel = echo.channel('warehouse.fulfillment');
        echoChannel.listen('.zone.order.updated', () => {
            router.reload({ only: ['orders', 'debtorCustomers', 'recentPayments', 'summary'] });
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

const payStatusMap = {
    pending: { label: 'Pendiente', cls: 'bg-rose-50 text-rose-700' },
    partial: { label: 'Abono Parcial', cls: 'bg-amber-50 text-amber-800' },
    paid: { label: 'Pagado', cls: 'bg-emerald-50 text-emerald-700' },
};

const deliveryStatusBadge = {
    confirmed: { label: 'Por Surtir', cls: 'bg-slate-100 text-slate-700' },
    picking: { label: 'Surtiendo', cls: 'bg-amber-100 text-amber-800' },
    ready_for_route: { label: 'Listo Ruta', cls: 'bg-sky-100 text-sky-800' },
    in_delivery: { label: 'En Ruta', cls: 'bg-indigo-100 text-indigo-800' },
    delivered: { label: 'Entregado', cls: 'bg-emerald-100 text-emerald-800' },
};

const methodLabels = {
    cash: 'Efectivo',
    transfer: 'Transferencia',
    card: 'Tarjeta',
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));
</script>

<template>
    <Head title="Cobranza y Saldos de Clientes" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Cobranza, Estado de Cuenta y Recibos</h1>
                <p class="text-xs text-slate-500">Historial de adeudo por cliente, verificación de entrega, cobro en efectivo/tarjeta/transferencia e impresión de recibos</p>
            </div>
        </template>

        <!-- KPIs de Cobranza -->
        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500 flex items-center gap-1.5">
                    <Wallet class="h-3.5 w-3.5 text-rose-600" /> Saldo Total por Cobrar
                </p>
                <p class="mt-1 text-xl font-bold text-rose-600">{{ money(props.summary.total_receivable) }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500 flex items-center gap-1.5">
                    <DollarSign class="h-3.5 w-3.5 text-emerald-600" /> Cobrado Hoy
                </p>
                <p class="mt-1 text-xl font-bold text-emerald-700">{{ money(props.summary.collected_today) }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500 flex items-center gap-1.5">
                    <Receipt class="h-3.5 w-3.5 text-amber-600" /> Pedidos por Cobrar
                </p>
                <p class="mt-1 text-xl font-bold text-slate-900">{{ props.summary.pending_orders_count }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500 flex items-center gap-1.5">
                    <Users class="h-3.5 w-3.5 text-violet-600" /> Clientes con Saldo
                </p>
                <p class="mt-1 text-xl font-bold text-slate-900">{{ props.summary.debtor_customers_count }}</p>
            </div>
        </section>

        <!-- Barra de filtros automáticos -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 flex flex-wrap items-center gap-2.5">
            <div class="relative flex-1 min-w-[220px]">
                <Search class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                <input
                    v-model="search"
                    type="text"
                    placeholder="Filtrar automático por cliente o folio..."
                    class="w-full rounded-xl border border-slate-300 pl-9 pr-8 py-2 text-xs sm:text-sm"
                />
                <button v-if="search" type="button" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600" @click="search = ''">
                    <X class="h-3.5 w-3.5" />
                </button>
            </div>

            <select v-model="paymentStatus" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                <option value="receivable">Por cobrar (Pendiente + Parcial)</option>
                <option value="pending">Solo Pago Pendiente</option>
                <option value="partial">Solo Abono Parcial</option>
                <option value="paid">Liquidados / Pagados</option>
                <option value="all">Todos los pedidos</option>
            </select>

            <button
                v-if="customerId"
                type="button"
                class="inline-flex items-center gap-1 rounded-xl bg-violet-50 border border-violet-200 px-3 py-2 text-xs font-semibold text-violet-700"
                @click="customerId = ''"
            >
                <X class="h-3.5 w-3.5" /> Ver todos los clientes
            </button>
        </section>

        <!-- Resumen de Estado de Cuenta cuando se selecciona un cliente -->
        <section v-if="selectedCustomerAccount?.customer" class="rounded-2xl border border-violet-200 bg-violet-50/60 p-4 grid gap-3 sm:grid-cols-4 text-xs">
            <div>
                <p class="font-bold text-slate-900 text-sm">{{ selectedCustomerAccount.customer.name }}</p>
                <p class="text-slate-600">{{ selectedCustomerAccount.customer.zone_name }} • {{ selectedCustomerAccount.customer.contact_name }}</p>
            </div>
            <div>
                <p class="text-slate-500">Pedidos en filtro / Ya entregados</p>
                <p class="font-bold text-slate-900">{{ selectedCustomerAccount.ordersCount }} pedidos ({{ selectedCustomerAccount.deliveredCount }} entregados)</p>
            </div>
            <div>
                <p class="text-slate-500">Límite de Crédito</p>
                <p class="font-bold text-slate-900">{{ money(selectedCustomerAccount.customer.credit_limit) }}</p>
            </div>
            <div class="sm:text-right">
                <p class="text-slate-500">Adeudo Total Actual</p>
                <p class="text-base font-bold text-rose-600">{{ money(selectedCustomerAccount.balance) }}</p>
            </div>
        </section>

        <div class="grid gap-5 lg:grid-cols-12 items-start">
            <!-- Columna izquierda: Cartera de clientes con adeudo + Últimos pagos -->
            <div class="lg:col-span-4 space-y-5">
                <section class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Users class="h-4 w-4 text-rose-600" />
                        Clientes con Saldo Pendiente ({{ props.debtorCustomers.length }})
                    </h2>
                    <p class="text-[11px] text-slate-500">Clic para ver su historial, si ya se entregó y cobrar.</p>

                    <div v-if="props.debtorCustomers.length" class="space-y-2 max-h-72 overflow-y-auto pr-1">
                        <button
                            v-for="c in props.debtorCustomers"
                            :key="c.id"
                            type="button"
                            class="w-full text-left rounded-xl border p-3 text-xs transition space-y-1"
                            :class="Number(customerId) === Number(c.id) ? 'border-violet-500 bg-violet-50' : 'border-slate-200 hover:bg-slate-50'"
                            @click="toggleDebtorFilter(c.id)"
                        >
                            <div class="flex justify-between items-start gap-2">
                                <span class="font-bold text-slate-900">{{ c.name }}</span>
                                <span class="font-bold text-rose-600 shrink-0">{{ money(c.current_balance) }}</span>
                            </div>
                            <p class="text-[11px] text-slate-500 flex items-center justify-between gap-2">
                                <span>{{ c.zone_name }} • {{ c.contact_name || 'Sin resp.' }}</span>
                                <span v-if="c.phone" class="inline-flex items-center gap-0.5"><Phone class="h-3 w-3" /> {{ c.phone }}</span>
                            </p>
                        </button>
                    </div>
                    <p v-else class="rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-center text-xs font-medium text-emerald-800">
                        <CheckCircle2 class="h-5 w-5 mx-auto mb-1 text-emerald-600" />
                        No hay clientes con saldo pendiente.
                    </p>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Receipt class="h-4 w-4 text-emerald-600" />
                        Últimos Abonos Recibidos
                    </h2>
                    <div v-if="props.recentPayments.length" class="space-y-2 max-h-64 overflow-y-auto pr-1 text-xs">
                        <div v-for="p in props.recentPayments" :key="p.id" class="rounded-xl bg-slate-50 border border-slate-200/70 px-3 py-2 flex justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-bold text-slate-900 truncate">{{ p.customer_name }}</p>
                                <p class="text-[11px] text-slate-500 truncate">
                                    {{ p.folio }} • {{ methodLabels[p.method] || p.method }} {{ p.reference ? `(${p.reference})` : '' }}
                                </p>
                                <p class="text-[10px] text-slate-400">{{ p.paid_at }}</p>
                            </div>
                            <strong class="text-emerald-700 shrink-0">{{ money(p.amount) }}</strong>
                        </div>
                    </div>
                    <p v-else class="text-xs text-slate-500">Aún no se han registrado cobros.</p>
                </section>
            </div>

            <!-- Columna derecha: Lista de pedidos por cobrar / liquidados -->
            <section class="lg:col-span-8 space-y-3">
                <article v-for="o in props.orders" :key="o.id" class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2 text-sm">
                                <span class="font-mono font-bold text-slate-900">{{ o.folio }}</span>
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="payStatusMap[o.payment_status]?.cls">
                                    {{ payStatusMap[o.payment_status]?.label || o.payment_status }}
                                </span>
                                <!-- Indicador claro de si el pedido ya fue entregado -->
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                    :class="deliveryStatusBadge[o.status]?.cls || 'bg-slate-100 text-slate-700'"
                                >
                                    <Truck class="h-3 w-3" />
                                    {{ o.status === 'delivered' ? `Entregado (${o.delivered_at})` : (deliveryStatusBadge[o.status]?.label || o.status) }}
                                </span>
                            </div>
                            <p class="font-bold text-slate-900">
                                {{ o.customer_name }} <span class="text-xs font-normal text-slate-500">({{ o.zone_name }})</span>
                            </p>
                            <p class="text-xs text-slate-500">
                                Pedido: {{ o.ordered_at }}
                                <span v-if="o.received_by_name"> • Recibió: <strong>{{ o.received_by_name }}</strong></span>
                                <span v-if="o.customer_phone"> • Tel: {{ o.customer_phone }}</span>
                            </p>
                        </div>

                        <div class="text-right text-xs space-y-0.5">
                            <p class="text-base font-bold text-slate-900">Total: {{ money(o.total_amount) }}</p>
                            <p class="text-emerald-700 font-semibold">Pagado: {{ money(o.paid_amount) }}</p>
                            <p class="text-sm font-bold" :class="o.balance_due > 0 ? 'text-rose-600' : 'text-slate-500'">
                                Saldo: {{ money(o.balance_due) }}
                            </p>
                        </div>
                    </div>

                    <!-- Historial de abonos de este pedido + botón imprimir recibo -->
                    <div v-if="o.payments.length" class="rounded-xl bg-slate-50 p-3 text-xs space-y-1.5 border border-slate-200/70">
                        <p class="font-semibold text-slate-700">Abonos aplicados:</p>
                        <div v-for="p in o.payments" :key="p.id" class="flex flex-wrap items-center justify-between gap-2 text-slate-600">
                            <span>{{ p.paid_at }} • {{ methodLabels[p.method] || p.method }} {{ p.reference ? `(${p.reference})` : '' }} {{ p.notes ? `— ${p.notes}` : '' }}</span>
                            <div class="flex items-center gap-2">
                                <strong class="text-emerald-700">{{ money(p.amount) }}</strong>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-semibold text-slate-700 hover:bg-slate-100"
                                    @click="openPaymentReceipt(o, p)"
                                >
                                    <Printer class="h-3 w-3" /> Recibo
                                </button>
                            </div>
                        </div>
                    </div>

                    <div v-if="o.balance_due > 0" class="flex justify-end pt-1">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                            @click="openPaymentModal(o)"
                        >
                            <CreditCard class="h-3.5 w-3.5" /> Registrar Abono / Liquidar
                        </button>
                    </div>
                </article>

                <p v-if="!props.orders.length" class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center text-xs text-slate-500">
                    No hay cuentas que coincidan con este filtro.
                </p>
            </section>
        </div>

        <!-- Modal Registrar Abono con Efectivo/Tarjeta/Transferencia + Impresión automática de recibo -->
        <div v-if="paymentModalOrder" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-bold text-slate-900">Registrar Cobro — {{ paymentModalOrder.folio }}</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-600" @click="paymentModalOrder = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3" @submit.prevent="submitPayment">
                    <div class="rounded-xl bg-slate-50 px-3 py-2 text-xs space-y-0.5">
                        <div class="flex justify-between">
                            <span class="font-semibold text-slate-700">{{ paymentModalOrder.customer_name }}</span>
                            <span>Saldo: <strong class="text-rose-600">{{ money(paymentModalOrder.balance_due) }}</strong></span>
                        </div>
                        <p class="text-[11px] text-slate-500">
                            Estatus entrega: <strong>{{ deliveryLabels[paymentModalOrder.status] || paymentModalOrder.status }}</strong>
                        </p>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Monto a abonar ($) *</label>
                            <input v-model.number="paymentForm.amount" type="number" step="0.01" min="0.01" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Método de pago</label>
                            <select v-model="paymentForm.method" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                                <option value="cash">Efectivo</option>
                                <option value="transfer">Transferencia</option>
                                <option value="card">Tarjeta (Terminal)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Efectivo: cálculo de cambio -->
                    <div v-if="paymentForm.method === 'cash'" class="rounded-xl bg-emerald-50 border border-emerald-200 p-3 grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <label class="block text-[11px] font-semibold text-emerald-900 mb-1">Efectivo recibido ($)</label>
                            <input v-model.number="cashTendered" type="number" step="0.01" min="0" class="w-full rounded-lg border border-emerald-300 bg-white px-2.5 py-1.5 font-bold" />
                        </div>
                        <div class="flex flex-col justify-center text-right">
                            <span class="text-[11px] text-emerald-800">Cambio a entregar</span>
                            <strong class="text-base text-emerald-900">{{ money(cashChange) }}</strong>
                        </div>
                    </div>

                    <!-- Transferencia o Tarjeta -->
                    <div v-else class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">
                                {{ paymentForm.method === 'card' ? 'Tipo (Débito / Crédito)' : 'Banco emisor' }}
                            </label>
                            <input
                                v-model="bankOrCardType"
                                type="text"
                                :placeholder="paymentForm.method === 'card' ? 'Débito / Crédito' : 'BBVA, Santander...'"
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">
                                {{ paymentForm.method === 'card' ? 'Autorización / Últ. 4' : 'Clave / Folio rastreo' }}
                            </label>
                            <input
                                v-model="paymentForm.reference"
                                type="text"
                                :placeholder="paymentForm.method === 'card' ? 'Aut. 123456' : 'SPEI / Folio'"
                                class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Notas</label>
                        <input v-model="paymentForm.notes" type="text" placeholder="Ej. Cobrado en ruta / sucursal" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 text-xs" @click="paymentModalOrder = null">Cancelar</button>
                        <button type="submit" :disabled="paymentForm.processing" class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700">
                            <Printer class="h-3.5 w-3.5" /> Guardar y Ver Recibo
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <ThermalTicketModal
            :open="Boolean(receiptModalData)"
            type="payment"
            :data="receiptModalData"
            @close="receiptModalData = null"
        />
    </AppLayout>
</template>
