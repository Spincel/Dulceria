<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArcElement,
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Filler,
    Legend,
    LinearScale,
    LineElement,
    PointElement,
    Title,
    Tooltip,
} from 'chart.js';
import { Bar, Doughnut } from 'vue-chartjs';
import {
    Activity,
    AlertTriangle,
    ArrowDownRight,
    ArrowLeftRight,
    ArrowUpRight,
    BellRing,
    Boxes,
    Clock,
    PackageCheck,
    RefreshCw,
    Store,
    Tag,
    TrendingUp,
    Truck,
} from 'lucide-vue-next';
import AppLayout from '../Layouts/AppLayout.vue';

ChartJS.register(
    Title,
    Tooltip,
    Legend,
    BarElement,
    CategoryScale,
    LinearScale,
    ArcElement,
    PointElement,
    LineElement,
    Filler
);

const props = defineProps({
    appName: String,
    refreshedAt: String,
    stats: Object,
    locationMetrics: Array,
    categoryMetrics: Array,
    movementsChart: Array,
    alerts: Array,
    expiringBatches: Array,
    recentMovements: Array,
});

const locationChartMode = ref('value'); // 'value' | 'units'
const autoRefresh = ref(true);
const refreshing = ref(false);
let refreshTimer = null;

const refreshNow = () => {
    refreshing.value = true;
    router.reload({
        only: ['refreshedAt', 'stats', 'locationMetrics', 'categoryMetrics', 'movementsChart', 'alerts', 'expiringBatches', 'recentMovements', 'alertsSummary'],
        onFinish: () => {
            refreshing.value = false;
        },
    });
};

onMounted(() => {
    refreshTimer = setInterval(() => {
        if (autoRefresh.value && navigator.onLine && document.visibilityState === 'visible') {
            refreshNow();
        }
    }, 30000);
});

onUnmounted(() => {
    if (refreshTimer) clearInterval(refreshTimer);
});

const money = (value) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value || 0));

const locationChartData = computed(() => {
    const labels = props.locationMetrics.map((l) => l.name);
    const data = props.locationMetrics.map((l) =>
        locationChartMode.value === 'value' ? l.total_value : l.total_units
    );
    const colors = props.locationMetrics.map((l) =>
        l.is_central_warehouse ? '#7c3aed' : l.total_units > 0 ? '#0ea5e9' : '#e2e8f0'
    );

    return {
        labels,
        datasets: [
            {
                label: locationChartMode.value === 'value' ? 'Valor (MXN)' : 'Unidades Base',
                data,
                backgroundColor: colors,
                borderRadius: 10,
                maxBarThickness: 48,
            },
        ],
    };
});

const locationChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: { display: false },
        tooltip: {
            callbacks: {
                label: (ctx) =>
                    locationChartMode.value === 'value' ? money(ctx.raw) : `${ctx.raw} unidades base`,
            },
        },
    },
    scales: {
        y: {
            beginAtZero: true,
            grid: { color: '#f1f5f9' },
            ticks: {
                font: { size: 11 },
                callback: (val) => (locationChartMode.value === 'value' ? `$${Number(val).toLocaleString()}` : val),
            },
        },
        x: {
            grid: { display: false },
            ticks: { font: { size: 11 } },
        },
    },
}));

const categoryPalette = ['#7c3aed', '#ec4899', '#0ea5e9', '#10b981', '#f59e0b', '#6366f1'];

const categoryChartData = computed(() => ({
    labels: props.categoryMetrics.map((c) => c.name),
    datasets: [
        {
            data: props.categoryMetrics.map((c) => c.total_value),
            backgroundColor: props.categoryMetrics.map((_, idx) => categoryPalette[idx % categoryPalette.length]),
            borderWidth: 2,
            borderColor: '#ffffff',
        },
    ],
}));

const categoryChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    cutout: '64%',
    plugins: {
        legend: {
            position: 'bottom',
            labels: { boxWidth: 10, padding: 12, font: { size: 11 } },
        },
        tooltip: {
            callbacks: {
                label: (ctx) => `${ctx.label}: ${money(ctx.raw)}`,
            },
        },
    },
};

const movementsChartData = computed(() => ({
    labels: props.movementsChart.map((d) => d.label),
    datasets: [
        {
            label: 'Entradas (unid. base)',
            data: props.movementsChart.map((d) => d.entries_units),
            backgroundColor: '#10b981',
            borderRadius: 6,
            maxBarThickness: 24,
        },
        {
            label: 'Salidas (unid. base)',
            data: props.movementsChart.map((d) => d.exits_units),
            backgroundColor: '#f43f5e',
            borderRadius: 6,
            maxBarThickness: 24,
        },
    ],
}));

const movementsChartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            position: 'top',
            align: 'end',
            labels: { boxWidth: 10, font: { size: 11 } },
        },
    },
    scales: {
        y: { beginAtZero: true, grid: { color: '#f1f5f9' }, ticks: { font: { size: 11 } } },
        x: { grid: { display: false }, ticks: { font: { size: 11 } } },
    },
};

const movementLabels = {
    purchase_receipt: { label: 'Entrada Tráiler', cls: 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' },
    transfer_out: { label: 'Salida Traspaso', cls: 'bg-amber-50 text-amber-800 ring-1 ring-amber-200' },
    transfer_in: { label: 'Entrada Traspaso', cls: 'bg-sky-50 text-sky-700 ring-1 ring-sky-200' },
    adjustment_in: { label: 'Ajuste +', cls: 'bg-violet-50 text-violet-700 ring-1 ring-violet-200' },
    adjustment_out: { label: 'Ajuste -', cls: 'bg-rose-50 text-rose-700 ring-1 ring-rose-200' },
};

const severityStyles = {
    critical: { badge: 'bg-rose-100 text-rose-700', border: 'border-rose-200 bg-rose-50/50', bar: 'bg-rose-500' },
    warning: { badge: 'bg-amber-100 text-amber-800', border: 'border-amber-200 bg-amber-50/50', bar: 'bg-amber-500' },
    info: { badge: 'bg-sky-100 text-sky-700', border: 'border-sky-200 bg-sky-50/50', bar: 'bg-sky-500' },
};
</script>

<template>
    <Head title="Panel Principal" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Centro de Control — Matriz y Sucursales</h1>
                <p class="text-xs text-slate-500">Monitoreo en vivo de inventario, alertas y movimientos</p>
            </div>
        </template>

        <!-- Banner ejecutivo dinámico -->
        <section class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-slate-900 via-violet-900 to-indigo-900 p-5 sm:p-6 text-white shadow-md">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                <div class="space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/20 px-2.5 py-0.5 font-semibold text-emerald-300 ring-1 ring-emerald-400/30">
                            <span class="h-2 w-2 rounded-full bg-emerald-400 animate-pulse" />
                            En vivo
                        </span>
                        <span class="text-slate-300">Actualizado: {{ props.refreshedAt }}</span>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-full bg-white/10 px-2.5 py-0.5 text-[11px] hover:bg-white/20 transition"
                            @click="refreshNow"
                        >
                            <RefreshCw class="h-3 w-3" :class="refreshing ? 'animate-spin' : ''" />
                            Actualizar
                        </button>
                    </div>
                    <h2 class="text-xl sm:text-2xl font-bold tracking-tight">
                        Valor Total en Red: {{ money(props.stats.totalNetworkValue) }}
                    </h2>
                    <p class="text-xs sm:text-sm text-violet-200">
                        {{ props.stats.totalProducts }} productos activos distribuidos en {{ props.stats.locationsCount }} ubicaciones
                    </p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Link
                        href="/purchases"
                        class="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-xs font-bold text-slate-900 shadow hover:bg-violet-50 transition"
                    >
                        <PackageCheck class="h-4 w-4 text-violet-600" />
                        Recibir Tráiler
                    </Link>
                    <Link
                        href="/transfers"
                        class="inline-flex items-center gap-2 rounded-xl bg-white/15 px-4 py-2.5 text-xs font-semibold text-white ring-1 ring-white/20 hover:bg-white/25 transition"
                    >
                        <ArrowLeftRight class="h-4 w-4" />
                        Nuevo Traspaso
                    </Link>
                    <Link
                        href="/products/create"
                        class="inline-flex items-center gap-2 rounded-xl bg-white/15 px-4 py-2.5 text-xs font-semibold text-white ring-1 ring-white/20 hover:bg-white/25 transition"
                    >
                        <Tag class="h-4 w-4" />
                        Nuevo Producto
                    </Link>
                </div>
            </div>
        </section>

        <!-- KPIs con acentos de color -->
        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs hover:border-violet-300 transition">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Almacén General</span>
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-violet-50 text-violet-600">
                        <TrendingUp class="h-4 w-4" />
                    </span>
                </div>
                <p class="mt-2 text-2xl font-bold text-slate-900">{{ money(props.stats.warehouseValue) }}</p>
                <p class="mt-1 text-xs text-slate-500">Respaldo central para surtido</p>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs hover:border-sky-300 transition">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Valor en Sucursales</span>
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-sky-50 text-sky-600">
                        <Store class="h-4 w-4" />
                    </span>
                </div>
                <p class="mt-2 text-2xl font-bold text-slate-900">{{ money(props.stats.branchesValue) }}</p>
                <p class="mt-1 text-xs text-slate-500">Inventario listo para venta pública</p>
            </div>

            <a href="#centro-alertas" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs hover:border-rose-300 transition block">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Alertas Activas</span>
                    <span
                        class="flex h-9 w-9 items-center justify-center rounded-xl"
                        :class="props.stats.alertsCount > 0 ? 'bg-rose-50 text-rose-600' : 'bg-emerald-50 text-emerald-600'"
                    >
                        <BellRing class="h-4 w-4" />
                    </span>
                </div>
                <p class="mt-2 text-2xl font-bold" :class="props.stats.alertsCount > 0 ? 'text-rose-600' : 'text-slate-900'">
                    {{ props.stats.alertsCount }}
                </p>
                <p class="mt-1 text-xs text-slate-500">Stock bajo, sucursales vacías y caducidades</p>
            </a>

            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs hover:border-amber-300 transition">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Traspasos / Entradas</span>
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-amber-600">
                        <Truck class="h-4 w-4" />
                    </span>
                </div>
                <p class="mt-2 text-2xl font-bold text-slate-900">{{ props.stats.inTransitTransfers }} en tránsito</p>
                <p class="mt-1 text-xs text-slate-500">Tráilers recibidos (7 días): {{ props.stats.recentReceiptsCount }}</p>
            </div>
        </section>

        <!-- Gráficas principales -->
        <section class="grid gap-6 lg:grid-cols-12">
            <!-- Gráfica de Inventario por Ubicación -->
            <div class="lg:col-span-7 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                            <Boxes class="h-4 w-4 text-violet-600" />
                            Inventario por Ubicación
                        </h2>
                        <p class="text-xs text-slate-500">Comparativa entre Almacén General, Matriz y Sucursales</p>
                    </div>
                    <div class="inline-flex rounded-xl bg-slate-100 p-1 text-xs font-semibold">
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1 transition"
                            :class="locationChartMode === 'value' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500'"
                            @click="locationChartMode = 'value'"
                        >
                            Valor ($)
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1 transition"
                            :class="locationChartMode === 'units' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500'"
                            @click="locationChartMode = 'units'"
                        >
                            Unidades
                        </button>
                    </div>
                </div>

                <div class="h-64">
                    <Bar :data="locationChartData" :options="locationChartOptions" />
                </div>
            </div>

            <!-- Gráfica Dona por Categoría -->
            <div class="lg:col-span-5 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <div>
                    <h2 class="text-sm font-bold text-slate-900">Distribución por Categoría</h2>
                    <p class="text-xs text-slate-500">Valor del inventario actual por línea de dulce</p>
                </div>

                <div class="h-64">
                    <Doughnut v-if="props.categoryMetrics.length" :data="categoryChartData" :options="categoryChartOptions" />
                    <div v-else class="flex h-full items-center justify-center text-xs text-slate-400">
                        Sin inventario registrado aún.
                    </div>
                </div>
            </div>
        </section>

        <!-- Alertas Accionables + Flujo 7 días y Kardex -->
        <section class="grid gap-6 lg:grid-cols-12">
            <!-- Centro de Alertas limpio y legible -->
            <div id="centro-alertas" class="lg:col-span-5 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <AlertTriangle class="h-4 w-4 text-amber-600" />
                        Alertas y Notificaciones ({{ props.alerts.length }})
                    </h2>
                    <Link href="/inventory" class="text-xs font-semibold text-violet-600 hover:underline">
                        Ver inventario
                    </Link>
                </div>

                <div v-if="props.alerts.length" class="space-y-3 max-h-[460px] overflow-y-auto pr-1">
                    <div
                        v-for="alert in props.alerts"
                        :key="alert.id"
                        class="rounded-xl border p-3.5 space-y-2"
                        :class="severityStyles[alert.severity]?.border || 'border-slate-200 bg-slate-50'"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-xs font-bold text-slate-900">{{ alert.title }}</p>
                                <p class="text-[11px] text-slate-600">{{ alert.subtitle }}</p>
                            </div>
                            <span
                                class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                :class="severityStyles[alert.severity]?.badge || 'bg-slate-100 text-slate-700'"
                            >
                                {{ alert.badge }}
                            </span>
                        </div>

                        <div v-if="alert.type === 'low_stock'" class="space-y-1.5">
                            <div class="h-1.5 w-full rounded-full bg-white overflow-hidden">
                                <div
                                    class="h-full rounded-full transition-all"
                                    :class="severityStyles[alert.severity]?.bar"
                                    :style="{ width: `${alert.progress}%` }"
                                />
                            </div>
                            <div class="flex items-center justify-between text-[11px]">
                                <span class="font-semibold text-slate-700">{{ alert.breakdown }}</span>
                                <span class="text-slate-500">Mín: {{ alert.min }}</span>
                            </div>
                        </div>

                        <div class="flex justify-end">
                            <Link
                                :href="alert.href"
                                class="inline-flex items-center gap-1 rounded-lg bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-800 ring-1 ring-slate-200 hover:bg-slate-100"
                            >
                                {{ alert.action_label }} →
                            </Link>
                        </div>
                    </div>
                </div>
                <div v-else class="rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-xs text-emerald-800">
                    Sin alertas activas: niveles de stock y caducidades en rango óptimo.
                </div>

                <!-- Caducidades próximas si hay -->
                <div v-if="props.expiringBatches.length" class="border-t border-slate-100 pt-3 space-y-2">
                    <p class="text-xs font-bold text-slate-700 flex items-center gap-1.5">
                        <Clock class="h-3.5 w-3.5 text-amber-600" />
                        Próximas caducidades (60 días)
                    </p>
                    <div v-for="b in props.expiringBatches" :key="b.id" class="flex justify-between text-xs text-slate-600">
                        <span>{{ b.product_name }} ({{ b.batch_code }})</span>
                        <span class="font-semibold text-amber-700">{{ b.expires_at }}</span>
                    </div>
                </div>
            </div>

            <!-- Columna derecha: Flujo 7 días + Timeline Kardex -->
            <div class="lg:col-span-7 space-y-6">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                                <Activity class="h-4 w-4 text-emerald-600" />
                                Flujo de Movimientos (Últimos 7 días)
                            </h2>
                            <p class="text-xs text-slate-500">Entradas vs Salidas en unidades base</p>
                        </div>
                    </div>
                    <div class="h-44">
                        <Bar :data="movementsChartData" :options="movementsChartOptions" />
                    </div>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-bold text-slate-900">Actividad Reciente en Kardex</h2>
                        <Link href="/inventory" class="text-xs font-semibold text-violet-600 hover:underline">Ver Kardex completo</Link>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-xs">
                            <thead>
                                <tr class="border-b border-slate-200 text-left text-slate-500">
                                    <th class="pb-2 font-semibold">Fecha</th>
                                    <th class="pb-2 font-semibold">Movimiento</th>
                                    <th class="pb-2 font-semibold">Ubicación</th>
                                    <th class="pb-2 font-semibold">Producto</th>
                                    <th class="pb-2 font-semibold text-right">Cantidad</th>
                                    <th class="pb-2 font-semibold text-right">Saldo</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="m in props.recentMovements" :key="m.id" class="hover:bg-slate-50">
                                    <td class="py-2.5 text-slate-500 whitespace-nowrap">{{ m.created_at }}</td>
                                    <td class="py-2.5">
                                        <span
                                            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-medium"
                                            :class="movementLabels[m.movement_type]?.cls || 'bg-slate-100 text-slate-700'"
                                        >
                                            <ArrowUpRight v-if="m.base_qty_delta >= 0" class="h-3 w-3" />
                                            <ArrowDownRight v-else class="h-3 w-3" />
                                            {{ movementLabels[m.movement_type]?.label || m.movement_type }}
                                        </span>
                                    </td>
                                    <td class="py-2.5 text-slate-700">{{ m.location_name }}</td>
                                    <td class="py-2.5 font-semibold text-slate-900">{{ m.product_name }}</td>
                                    <td class="py-2.5 text-right font-semibold" :class="m.base_qty_delta >= 0 ? 'text-emerald-700' : 'text-rose-700'">
                                        {{ m.base_qty_delta >= 0 ? '+' : '-' }}{{ m.presentation_qty }} × {{ m.presentation_name }}
                                    </td>
                                    <td class="py-2.5 text-right font-bold text-slate-900">{{ m.balance_after }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    </AppLayout>
</template>
