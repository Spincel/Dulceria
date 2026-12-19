<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    BarChart3,
    Building2,
    CreditCard,
    DollarSign,
    Monitor,
    PackagePlus,
    RefreshCw,
    ShieldAlert,
    ShoppingCart,
    Smartphone,
    Store,
    Tablet,
    TrendingUp,
    Truck,
    Users,
    WifiOff,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { echo } from '../../echo';

const props = defineProps({
    canViewAll: { type: Boolean, default: false },
    canManageUsers: { type: Boolean, default: false },
    canManageLocations: { type: Boolean, default: false },
    isStatsRole: { type: Boolean, default: false },
    globalTotals: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    abcProducts: { type: Array, default: () => [] },
    supplierSuggestions: { type: Array, default: () => [] },
});

const tab = ref(props.isStatsRole ? 'stats' : 'branches'); // 'branches' | 'stats' | 'suppliers'
let timer = null;
let debounceTimer = null;

const refreshLive = () => {
    if (navigator.onLine) {
        router.reload({ preserveScroll: true });
    }
};

const scheduleRefresh = () => {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(refreshLive, 450);
};

const deviceIcon = (type) => {
    if (type === 'mobile') return Smartphone;
    if (type === 'tablet') return Tablet;
    return Monitor;
};

const connBadge = (status) => {
    if (status === 'online') return { label: 'En línea', cls: 'bg-emerald-100 text-emerald-800', dot: 'bg-emerald-500' };
    if (status === 'syncing') return { label: 'Sincronizando', cls: 'bg-amber-100 text-amber-800', dot: 'bg-amber-500' };
    return { label: 'Sin conexión', cls: 'bg-rose-100 text-rose-800', dot: 'bg-rose-500' };
};

const abcClassStyle = (c) => {
    if (c === 'A') return 'bg-emerald-100 text-emerald-800';
    if (c === 'B') return 'bg-amber-100 text-amber-800';
    return 'bg-slate-100 text-slate-600';
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

onMounted(() => {
    try {
        echo.channel('pos.monitor').listen('.terminal.updated', scheduleRefresh);
    } catch {
    }
    timer = setInterval(refreshLive, 10000);
});
onUnmounted(() => {
    try {
        echo.leaveChannel('pos.monitor');
    } catch {
    }
    if (timer) clearInterval(timer);
    if (debounceTimer) clearTimeout(debounceTimer);
});
</script>

<template>
    <Head title="Panel Supervisor" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-base sm:text-lg font-bold text-slate-900">
                    {{ props.canViewAll ? 'Panel Supervisor — Matriz y Sucursales' : 'Panel Supervisor — Mi Sucursal' }}
                </h1>
                <p class="text-xs text-slate-500">
                    {{ props.canViewAll
                        ? 'Ventas en vivo, cajas/cajeras por sucursal, rotación ABC y pedidos a proveedores'
                        : 'Supervisión de tus cajeras/cajeros, ventas del turno, transferencias y resurtido a Matriz' }}
                </p>
            </div>
        </template>

        <!-- Acciones rápidas según rol -->
        <section class="flex flex-wrap items-center justify-between gap-2.5">
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="tab === 'branches' ? 'bg-violet-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="tab = 'branches'"
                >
                    <Store class="h-3.5 w-3.5" />
                    {{ props.canViewAll ? `Sucursales y Cajas (${props.branches.length})` : 'Mi Sucursal y Cajas' }}
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="tab === 'stats' ? 'bg-violet-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="tab = 'stats'"
                >
                    <BarChart3 class="h-3.5 w-3.5" />
                    Rotación ABC (30d)
                </button>
                <button
                    v-if="props.canViewAll"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="tab === 'suppliers' ? 'bg-violet-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700'"
                    @click="tab = 'suppliers'"
                >
                    <ShoppingCart class="h-3.5 w-3.5" />
                    Sugerido a Proveedores ({{ props.globalTotals.supplier_suggestions_count }})
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Link
                    v-if="props.canManageLocations"
                    href="/locations"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-700"
                >
                    <Building2 class="h-3.5 w-3.5" /> Sucursales
                </Link>
                <Link
                    v-if="props.canManageUsers"
                    href="/users"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-700"
                >
                    <Users class="h-3.5 w-3.5" /> Usuarios / Cajeros
                </Link>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 px-3 py-2 text-xs font-semibold text-white"
                    @click="refreshLive"
                >
                    <RefreshCw class="h-3.5 w-3.5" /> Actualizar
                </button>
            </div>
        </section>

        <!-- KPIs Globales -->
        <section class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
            <div class="rounded-2xl border border-slate-200 bg-white p-3.5">
                <p class="text-[10px] font-semibold uppercase text-slate-500 flex items-center gap-1"><DollarSign class="h-3 w-3 text-emerald-600" /> Ventas Hoy</p>
                <p class="text-lg font-bold text-slate-900 mt-1">{{ money(props.globalTotals.today_total) }}</p>
                <p class="text-[10px] text-slate-500">{{ props.globalTotals.today_tickets }} tickets</p>
            </div>
            <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-3.5">
                <p class="text-[10px] font-semibold uppercase text-emerald-800">Efectivo Hoy</p>
                <p class="text-lg font-bold text-emerald-900 mt-1">{{ money(props.globalTotals.today_cash) }}</p>
                <p class="text-[10px] text-emerald-700">En cajones</p>
            </div>
            <div class="rounded-2xl border border-sky-200 bg-sky-50 p-3.5">
                <p class="text-[10px] font-semibold uppercase text-sky-800 flex items-center gap-1"><CreditCard class="h-3 w-3" /> Tarjeta / Transf.</p>
                <p class="text-sm font-bold text-sky-900 mt-1">{{ money(props.globalTotals.today_card) }}</p>
                <p class="text-[11px] font-semibold text-sky-800">{{ money(props.globalTotals.today_transfer) }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-3.5">
                <p class="text-[10px] font-semibold uppercase text-slate-500">Cajas (🟢 / 🟡 / 🔴)</p>
                <p class="text-lg font-bold mt-1">
                    <span class="text-emerald-600">{{ props.globalTotals.terminals_online }}</span>
                    <span class="text-slate-300 mx-1">/</span>
                    <span class="text-amber-600">{{ props.globalTotals.terminals_syncing }}</span>
                    <span class="text-slate-300 mx-1">/</span>
                    <span class="text-rose-600">{{ props.globalTotals.terminals_offline }}</span>
                </p>
                <p class="text-[10px] text-violet-700 font-semibold">{{ props.globalTotals.terminals_contingency }} en contingencia</p>
            </div>
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-3.5">
                <p class="text-[10px] font-semibold uppercase text-amber-800">Por Verificar / Stock</p>
                <p class="text-lg font-bold text-amber-900 mt-1">{{ props.globalTotals.pending_transfers }} <span class="text-xs font-normal">transf.</span></p>
                <p class="text-[10px] text-amber-800">{{ props.globalTotals.low_stock_total }} stock bajo/agot.</p>
            </div>
            <div class="rounded-2xl border border-violet-200 bg-violet-50 p-3.5">
                <p class="text-[10px] font-semibold uppercase text-violet-800">Resurtidos / Zona</p>
                <p class="text-lg font-bold text-violet-900 mt-1">{{ props.globalTotals.restock_requested }} <span class="text-xs font-normal">pedidos</span></p>
                <p v-if="props.canViewAll" class="text-[10px] text-violet-800">{{ props.globalTotals.zone_sellers_count }} vendedores zona</p>
            </div>
        </section>

        <!-- TAB 1: TARJETAS DE SUCURSALES Y SUS CAJEROS -->
        <section v-if="tab === 'branches'" class="grid gap-4 lg:grid-cols-2">
            <article
                v-for="b in props.branches"
                :key="b.id"
                class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm flex flex-col"
            >
                <div class="flex flex-wrap items-center justify-between gap-2 bg-slate-900 px-4 py-3 text-white">
                    <div>
                        <p class="text-sm font-bold flex items-center gap-2">
                            <Building2 v-if="b.is_central_warehouse" class="h-4 w-4 text-violet-400" />
                            <Store v-else class="h-4 w-4 text-emerald-400" />
                            {{ b.name }}
                        </p>
                        <p class="text-[10px] text-slate-400">{{ b.code }} • {{ b.is_central_warehouse ? 'Almacén Central Matriz' : 'Punto de Venta' }}</p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm font-bold text-emerald-400">{{ money(b.today_total) }}</p>
                        <p class="text-[10px] text-slate-400">{{ b.today_tickets }} tickets hoy</p>
                    </div>
                </div>

                <div class="p-4 space-y-3 flex-1">
                    <!-- Mini desglose ventas y alertas de la sucursal -->
                    <div class="grid grid-cols-3 gap-2 text-center text-[11px]">
                        <div class="rounded-xl bg-slate-50 p-2">
                            <p class="text-slate-500">Efectivo</p>
                            <p class="font-bold text-slate-900">{{ money(b.today_cash) }}</p>
                        </div>
                        <div class="rounded-xl bg-slate-50 p-2">
                            <p class="text-slate-500">Tarjeta</p>
                            <p class="font-bold text-slate-900">{{ money(b.today_card) }}</p>
                        </div>
                        <div class="rounded-xl bg-slate-50 p-2">
                            <p class="text-slate-500">Transf.</p>
                            <p class="font-bold text-slate-900">{{ money(b.today_transfer) }}</p>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-1.5 text-[10px] font-bold">
                        <span v-if="b.low_stock_count > 0" class="inline-flex items-center gap-1 rounded-full bg-rose-100 text-rose-800 px-2.5 py-0.5">
                            <AlertTriangle class="h-3 w-3" /> {{ b.low_stock_count }} stock bajo
                        </span>
                        <span v-if="b.pending_transfers > 0" class="inline-flex items-center gap-1 rounded-full bg-amber-100 text-amber-800 px-2.5 py-0.5">
                            {{ b.pending_transfers }} transf. por verificar
                        </span>
                        <span v-if="b.discrepancies > 0" class="inline-flex items-center gap-1 rounded-full bg-rose-100 text-rose-800 px-2.5 py-0.5">
                            <ShieldAlert class="h-3 w-3" /> {{ b.discrepancies }} conciliaciones
                        </span>
                        <span v-if="b.restock_requested > 0" class="inline-flex items-center gap-1 rounded-full bg-violet-100 text-violet-800 px-2.5 py-0.5">
                            <PackagePlus class="h-3 w-3" /> {{ b.restock_requested }} resurtido(s) pedido(s)
                        </span>
                        <span v-if="b.in_transit_count > 0" class="inline-flex items-center gap-1 rounded-full bg-sky-100 text-sky-800 px-2.5 py-0.5">
                            <Truck class="h-3 w-3" /> {{ b.in_transit_count }} en camino
                        </span>
                    </div>

                    <!-- Cajeras / Terminales en vivo -->
                    <div v-if="b.terminals.length" class="space-y-1.5">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Cajas y Cajeros(as)</p>
                        <div
                            v-for="t in b.terminals"
                            :key="t.id"
                            class="rounded-xl border px-3 py-2 flex items-center justify-between gap-2 text-xs"
                            :class="t.is_contingency ? 'border-violet-300 bg-violet-50' : 'border-slate-200 bg-slate-50/50'"
                        >
                            <div class="flex items-center gap-2 min-w-0">
                                <component :is="deviceIcon(t.device_type)" class="h-4 w-4 text-slate-500 shrink-0" />
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-900 truncate">
                                        {{ t.name }}
                                        <span v-if="t.is_contingency" class="text-[10px] text-violet-700 font-bold">• Contingencia</span>
                                    </p>
                                    <p class="text-[10px] text-slate-500 truncate">
                                        {{ t.current_user_name || 'Sin turno abierto' }}
                                        <span v-if="t.session_open"> • {{ t.sales_count }} tkts • {{ money(t.expected_cash) }}</span>
                                        <span v-else-if="t.last_seen_human"> • {{ t.last_seen_human }}</span>
                                    </p>
                                </div>
                            </div>
                            <span
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold shrink-0"
                                :class="connBadge(t.connection_status).cls"
                            >
                                <span class="h-1.5 w-1.5 rounded-full" :class="connBadge(t.connection_status).dot" />
                                {{ connBadge(t.connection_status).label }}
                            </span>
                        </div>
                    </div>

                    <!-- Personal asignado -->
                    <div v-if="b.staff.length" class="pt-1 border-t border-slate-100">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1">Personal asignado ({{ b.staff.length }})</p>
                        <div class="flex flex-wrap gap-1.5">
                            <span
                                v-for="s in b.staff"
                                :key="s.id"
                                class="inline-flex items-center gap-1 rounded-lg bg-slate-100 px-2 py-1 text-[10px] font-medium text-slate-700"
                            >
                                {{ s.name }}
                                <span class="text-slate-400">({{ s.role === 'gerente_sucursal' ? 'Gerente' : 'Cajero' }})</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Enlaces rápidos -->
                <div class="border-t border-slate-100 bg-slate-50 px-4 py-2.5 flex flex-wrap gap-2 text-[11px] font-semibold">
                    <Link v-if="b.allows_pos" :href="`/pos/terminals?location_id=${b.id}`" class="text-violet-700 hover:underline">Monitor Cajas</Link>
                    <Link :href="`/restock?location_id=${b.id}`" class="text-emerald-700 hover:underline">Resurtido</Link>
                    <Link :href="`/inventory?location_id=${b.id}`" class="text-slate-600 hover:underline">Inventario</Link>
                </div>
            </article>
        </section>

        <!-- TAB 2: ROTACIÓN ABC Y UTILIDADES (30 DÍAS) -->
        <section v-if="tab === 'stats'" class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <TrendingUp class="h-4 w-4 text-violet-600" />
                    Clasificación ABC y Utilidad Estimada (últimos 30 días)
                </h2>
                <Link href="/coverage-map" class="text-xs font-semibold text-violet-600 hover:underline">Ver Mapa Comercial</Link>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase text-[10px]">
                        <tr>
                            <th class="px-4 py-2.5">ABC</th>
                            <th class="px-4 py-2.5">Producto</th>
                            <th class="px-4 py-2.5 text-right">Unidades 30d</th>
                            <th class="px-4 py-2.5 text-right">Venta 30d</th>
                            <th class="px-4 py-2.5 text-right">Utilidad Est.</th>
                            <th class="px-4 py-2.5 text-right">Stock / Días</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="p in props.abcProducts" :key="p.product_id" class="hover:bg-slate-50/70">
                            <td class="px-4 py-2.5">
                                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-bold" :class="abcClassStyle(p.abc_class)">
                                    {{ p.abc_class }}
                                </span>
                            </td>
                            <td class="px-4 py-2.5">
                                <p class="font-semibold text-slate-900">{{ p.name }}</p>
                                <p class="text-[10px] text-slate-500">{{ p.sku }} • {{ p.category_name }}</p>
                            </td>
                            <td class="px-4 py-2.5 text-right font-semibold">{{ p.units_sold_30d }}</td>
                            <td class="px-4 py-2.5 text-right font-bold text-slate-900">{{ money(p.revenue_30d) }}</td>
                            <td class="px-4 py-2.5 text-right font-bold" :class="p.profit_30d >= 0 ? 'text-emerald-700' : 'text-rose-600'">
                                {{ money(p.profit_30d) }}
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <span class="font-semibold">{{ p.stock_total }}</span>
                                <span class="text-[10px] text-slate-500 block">{{ p.days_left !== null ? `~${p.days_left}d` : '-' }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- TAB 3: SUGERENCIA CONSOLIDADA DE COMPRA A PROVEEDORES (MATRIZ) -->
        <section v-if="tab === 'suppliers' && props.canViewAll" class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="px-4 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <ShoppingCart class="h-4 w-4 text-emerald-600" />
                        Sugerido de Compra a Proveedores (Consolidado Matriz + Sucursales)
                    </h2>
                    <p class="text-[11px] text-slate-500">Productos con cobertura menor a 10 días o debajo de mínimo global (objetivo 21 días)</p>
                </div>
                <Link href="/purchases" class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 px-3.5 py-2 text-xs font-bold text-white">
                    <PackagePlus class="h-3.5 w-3.5" /> Ir a Recepción / Compras
                </Link>
            </div>
            <div v-if="props.supplierSuggestions.length" class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase text-[10px]">
                        <tr>
                            <th class="px-4 py-2.5">Producto</th>
                            <th class="px-4 py-2.5 text-center">ABC</th>
                            <th class="px-4 py-2.5 text-right">Stock Total</th>
                            <th class="px-4 py-2.5 text-right">Venta 30d</th>
                            <th class="px-4 py-2.5 text-right">Cobertura</th>
                            <th class="px-4 py-2.5 text-right">Sugerido Pedir</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="s in props.supplierSuggestions" :key="s.product_id" class="hover:bg-slate-50/70">
                            <td class="px-4 py-2.5">
                                <p class="font-semibold text-slate-900">{{ s.name }}</p>
                                <p class="text-[10px] text-slate-500">{{ s.sku }}</p>
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-bold" :class="abcClassStyle(s.abc_class)">
                                    {{ s.abc_class }}
                                </span>
                            </td>
                            <td class="px-4 py-2.5 text-right font-bold" :class="s.stock_total <= 0 ? 'text-rose-600' : 'text-slate-900'">{{ s.stock_total }}</td>
                            <td class="px-4 py-2.5 text-right">{{ s.units_sold_30d }}</td>
                            <td class="px-4 py-2.5 text-right font-semibold" :class="s.days_left !== null && s.days_left <= 5 ? 'text-rose-600' : 'text-amber-700'">
                                {{ s.days_left !== null ? `~${s.days_left} días` : 'Bajo mínimo' }}
                            </td>
                            <td class="px-4 py-2.5 text-right font-bold text-emerald-700">
                                {{ s.suggest_buy_qty }} × {{ s.suggest_buy_unit }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="p-6 text-center text-xs text-slate-500">No hay productos por debajo del objetivo de cobertura.</p>
        </section>
    </AppLayout>
</template>
