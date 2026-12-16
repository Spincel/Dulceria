<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import {
    AlertTriangle,
    Flame,
    Layers,
    MapPin,
    Package,
    Store,
    TrendingUp,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    warehouse: Object,
    customers: Array,
    zones: Array,
    products: Array,
    topProducts: Array,
    summary: Object,
    filters: Object,
});

const mode = ref('sales_heat'); // 'sales_heat' | 'coverage' | 'product_demand'
const zoneId = ref(props.filters.zone_id || '');
const productId = ref(props.filters.product_id || '');
const days = ref(Number(props.filters.days || 0));

const mapEl = ref(null);
let map = null;
let layerGroup = null;

const applyFilters = () => {
    router.get('/coverage-map', {
        zone_id: zoneId.value || undefined,
        product_id: productId.value || undefined,
        days: days.value || undefined,
    }, { preserveState: true, replace: true });
};

watch([zoneId, productId, days], () => {
    if (productId.value && mode.value === 'coverage') {
        mode.value = 'product_demand';
    }
    applyFilters();
});

const zonePalette = ['#7c3aed', '#0284c7', '#059669', '#d97706', '#e11d48', '#4f46e5'];
const colorForZone = (zId) => {
    const idx = props.zones.findIndex((z) => Number(z.id) === Number(zId));
    return zonePalette[Math.max(0, idx) % zonePalette.length];
};

const geolocatedCustomers = computed(() =>
    (props.customers || []).filter((c) => c.latitude && c.longitude)
);

const missingCoordsCustomers = computed(() =>
    (props.customers || []).filter((c) => !c.latitude || !c.longitude)
);

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

const renderMapLayers = () => {
    if (!map || !layerGroup) return;
    layerGroup.clearLayers();

    const bounds = [];

    if (props.warehouse?.latitude && props.warehouse?.longitude) {
        const wLatLng = [props.warehouse.latitude, props.warehouse.longitude];
        const wIcon = L.divIcon({
            className: 'dulceria-hub-pin',
            html: `<div style="transform:translate(-50%,-100%);display:flex;flex-direction:column;align-items:center;">
                <span style="background:#0f172a;color:#fff;font-size:10px;font-weight:700;padding:2px 6px;border-radius:6px;white-space:nowrap;margin-bottom:2px;">Almacén Matriz</span>
                <div style="width:22px;height:22px;border-radius:9999px;background:#0f172a;border:3px solid #fff;box-shadow:0 3px 8px rgba(0,0,0,.35);"></div>
            </div>`,
            iconSize: [22, 22],
            iconAnchor: [0, 0],
        });
        L.marker(wLatLng, { icon: wIcon }).addTo(layerGroup);
        bounds.push(wLatLng);
    }

    const maxSales = Math.max(1, ...geolocatedCustomers.value.map((c) => Number(c.total_sales || 0)));
    const maxUnits = Math.max(1, ...geolocatedCustomers.value.map((c) => Number(c.units_sold || 0)));

    geolocatedCustomers.value.forEach((c) => {
        const latLng = [Number(c.latitude), Number(c.longitude)];
        bounds.push(latLng);

        const salesRatio = Number(c.total_sales || 0) / maxSales;
        const unitsRatio = Number(c.units_sold || 0) / maxUnits;
        const intensity = mode.value === 'product_demand'
            ? unitsRatio
            : mode.value === 'sales_heat'
                ? salesRatio
                : 0.45;

        if (mode.value === 'coverage') {
            const zColor = colorForZone(c.zone_id);
            L.circle(latLng, {
                radius: 750,
                color: zColor,
                weight: 1,
                opacity: 0.35,
                fillColor: zColor,
                fillOpacity: 0.14,
            }).addTo(layerGroup);
        } else if (intensity > 0) {
            // Capas concéntricas de calor (amarillo -> naranja -> rojo intenso según demanda)
            const heatColor = intensity > 0.65 ? '#dc2626' : intensity > 0.3 ? '#f97316' : '#facc15';
            const baseRadius = 350 + intensity * 950;

            L.circle(latLng, {
                radius: baseRadius * 1.45,
                stroke: false,
                fillColor: '#facc15',
                fillOpacity: 0.16,
            }).addTo(layerGroup);

            L.circle(latLng, {
                radius: baseRadius,
                stroke: false,
                fillColor: heatColor,
                fillOpacity: 0.25 + intensity * 0.25,
            }).addTo(layerGroup);

            L.circle(latLng, {
                radius: baseRadius * 0.45,
                stroke: false,
                fillColor: '#b91c1c',
                fillOpacity: 0.35 + intensity * 0.25,
            }).addTo(layerGroup);
        }

        const pinColor = mode.value === 'coverage'
            ? colorForZone(c.zone_id)
            : (c.total_sales > 0 || c.units_sold > 0 ? '#dc2626' : '#64748b');

        const dot = L.circleMarker(latLng, {
            radius: c.total_sales > 0 ? 8 : 6,
            color: '#ffffff',
            weight: 2,
            fillColor: pinColor,
            fillOpacity: 0.95,
        }).addTo(layerGroup);

        const topHtml = (c.top_products || []).length
            ? c.top_products.map((p) => `<li>${p.name}: <b>${p.units}</b> u. (${money(p.sales)})</li>`).join('')
            : '<li style="color:#64748b;">Sin ventas en este periodo</li>';

        dot.bindPopup(`
            <div style="font-size:12px;min-width:210px;">
                <p style="font-weight:700;margin:0 0 2px;">${c.name}</p>
                <p style="color:#475569;margin:0 0 6px;">${c.zone_name} • ${c.business_type || 'Cliente'}</p>
                <p style="margin:0 0 4px;"><b>Ventas:</b> ${money(c.total_sales)} (${c.orders_count} pedidos)</p>
                <p style="margin:0 0 4px;"><b>Unidades vendidas:</b> ${c.units_sold}</p>
                <p style="font-weight:600;margin:6px 0 2px;">Productos top aquí:</p>
                <ul style="margin:0;padding-left:16px;">${topHtml}</ul>
            </div>
        `);
    });

    if (bounds.length > 1) {
        map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
    } else if (bounds.length === 1) {
        map.setView(bounds[0], 13);
    }
};

const focusCustomer = (c) => {
    if (!map || !c.latitude || !c.longitude) return;
    map.flyTo([Number(c.latitude), Number(c.longitude)], 15, { duration: 0.6 });
};

const focusZone = (z) => {
    zoneId.value = Number(zoneId.value) === Number(z.id) ? '' : z.id;
};

watch(
    () => [props.customers, props.filters, mode.value],
    () => renderMapLayers(),
    { deep: true }
);

onMounted(() => {
    if (!mapEl.value) return;
    const cLat = props.warehouse?.latitude || 20.66682;
    const cLng = props.warehouse?.longitude || -103.3502;
    map = L.map(mapEl.value, { center: [cLat, cLng], zoom: 12 });
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap',
        maxZoom: 19,
    }).addTo(map);
    layerGroup = L.layerGroup().addTo(map);
    renderMapLayers();
});

onUnmounted(() => {
    if (map) {
        map.remove();
        map = null;
    }
});
</script>

<template>
    <Head title="Mapa de Cobertura y Calor de Ventas" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900 flex items-center gap-2">
                    <Flame class="h-5 w-5 text-orange-500" />
                    Mapa Comercial: Cobertura y Calor de Ventas
                </h1>
                <p class="text-xs text-slate-500">
                    Visualiza todas las tiendas, zonas de mayor demanda, cobertura geográfica y qué dulces se venden más en cada lugar
                </p>
            </div>
        </template>

        <!-- Barra de modos y filtros automáticos (cero botones extra) -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="mode === 'sales_heat' ? 'bg-orange-600 text-white shadow-sm' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                    @click="mode = 'sales_heat'"
                >
                    <Flame class="h-3.5 w-3.5" /> Calor de Ventas ($)
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="mode === 'coverage' ? 'bg-violet-600 text-white shadow-sm' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                    @click="mode = 'coverage'"
                >
                    <Layers class="h-3.5 w-3.5" /> Cobertura de Clientes
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                    :class="mode === 'product_demand' ? 'bg-rose-600 text-white shadow-sm' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                    @click="mode = 'product_demand'"
                >
                    <Package class="h-3.5 w-3.5" /> Demanda por Producto
                </button>
            </div>

            <div class="flex flex-wrap gap-2">
                <select v-model="zoneId" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                    <option value="">Todas las zonas</option>
                    <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                </select>

                <select v-model="productId" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                    <option value="">Todos los productos</option>
                    <option v-for="p in props.products" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>

                <select v-model.number="days" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                    <option :value="0">Todo el historial</option>
                    <option :value="7">Últimos 7 días</option>
                    <option :value="30">Últimos 30 días</option>
                    <option :value="90">Últimos 90 días</option>
                </select>
            </div>
        </section>

        <!-- KPIs -->
        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500">Tiendas en Mapa</p>
                <p class="mt-1 text-xl font-bold text-slate-900">
                    {{ props.summary.geolocated_customers }} <span class="text-xs font-normal text-slate-500">/ {{ props.summary.total_customers }}</span>
                </p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500">Ventas en Vista Actual</p>
                <p class="mt-1 text-xl font-bold text-orange-600">{{ money(props.summary.total_sales) }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500">Pedidos / Unidades Base</p>
                <p class="mt-1 text-xl font-bold text-violet-700">{{ props.summary.total_orders }} <span class="text-xs font-normal text-slate-500">({{ props.summary.total_units }} u.)</span></p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase text-slate-500">Zona Líder</p>
                <p class="mt-1 text-base font-bold text-slate-900 truncate">{{ props.zones[0]?.name || 'Sin datos' }}</p>
                <p class="text-xs text-emerald-700 font-semibold">{{ money(props.zones[0]?.total_sales || 0) }}</p>
            </div>
        </section>

        <div class="grid gap-5 lg:grid-cols-12 items-start">
            <!-- Mapa principal -->
            <section class="lg:col-span-8 rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                    <span class="font-medium">
                        Haz clic en cualquier tienda del mapa para ver sus ventas y qué dulces compra más.
                    </span>
                    <div class="flex items-center gap-3 text-[11px]">
                        <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-yellow-400" /> Baja venta</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-orange-500" /> Media</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-red-600" /> Alta concentración</span>
                    </div>
                </div>

                <div ref="mapEl" class="w-full h-[460px] rounded-xl border border-slate-300 bg-slate-100 z-0" />

                <div v-if="missingCoordsCustomers.length" class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900 flex flex-wrap items-center justify-between gap-2">
                    <span class="flex items-center gap-1.5">
                        <AlertTriangle class="h-4 w-4 text-amber-600 shrink-0" />
                        Hay {{ missingCoordsCustomers.length }} cliente(s) sin pin fijado en el mapa todavía.
                    </span>
                    <Link href="/customers" class="font-bold text-violet-700 hover:underline">Ir a fijar ubicación</Link>
                </div>
            </section>

            <!-- Analítica lateral por Zona y Productos -->
            <section class="lg:col-span-4 space-y-4">
                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <TrendingUp class="h-4 w-4 text-orange-500" />
                        Desempeño por Zona (clic para filtrar)
                    </h2>
                    <div class="space-y-2 max-h-60 overflow-y-auto pr-1">
                        <button
                            v-for="z in props.zones"
                            :key="z.id"
                            type="button"
                            class="w-full text-left rounded-xl border p-3 text-xs transition space-y-1"
                            :class="Number(zoneId) === Number(z.id) ? 'border-violet-500 bg-violet-50' : 'border-slate-200 hover:bg-slate-50'"
                            @click="focusZone(z)"
                        >
                            <div class="flex justify-between font-bold text-slate-900">
                                <span>{{ z.name }}</span>
                                <span class="text-violet-700">{{ money(z.total_sales) }}</span>
                            </div>
                            <p class="text-[11px] text-slate-500">
                                {{ z.geolocated_count }}/{{ z.customers_count }} tiendas en mapa • {{ z.orders_count }} pedidos
                            </p>
                            <p v-if="z.top_products?.length" class="text-[11px] text-slate-700">
                                Top: <strong>{{ z.top_products[0].name }}</strong> ({{ z.top_products[0].units }} u.)
                            </p>
                        </button>
                    </div>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Package class="h-4 w-4 text-rose-600" />
                        Productos Más Vendidos aquí
                    </h2>
                    <div v-if="props.topProducts.length" class="space-y-1.5">
                        <button
                            v-for="tp in props.topProducts"
                            :key="tp.product_id"
                            type="button"
                            class="w-full text-left rounded-xl border px-3 py-2 text-xs flex items-center justify-between gap-2 transition"
                            :class="Number(productId) === Number(tp.product_id) ? 'border-rose-500 bg-rose-50' : 'border-slate-200 hover:bg-slate-50'"
                            @click="productId = Number(productId) === Number(tp.product_id) ? '' : tp.product_id"
                        >
                            <div class="min-w-0">
                                <p class="font-bold text-slate-900 truncate">{{ tp.name }}</p>
                                <p class="text-[11px] text-slate-500">{{ tp.units }} {{ tp.base_unit_name }}</p>
                            </div>
                            <strong class="text-rose-700 shrink-0">{{ money(tp.sales) }}</strong>
                        </button>
                    </div>
                    <p v-else class="text-xs text-slate-500">Aún no hay ventas registradas en este filtro.</p>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4 space-y-2">
                    <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                        <Store class="h-4 w-4 text-violet-600" />
                        Enfocar Tienda ({{ geolocatedCustomers.length }})
                    </h2>
                    <div class="space-y-1 max-h-44 overflow-y-auto pr-1 text-xs">
                        <button
                            v-for="c in geolocatedCustomers"
                            :key="c.id"
                            type="button"
                            class="w-full text-left rounded-lg px-2.5 py-1.5 hover:bg-violet-50 flex items-center justify-between gap-2"
                            @click="focusCustomer(c)"
                        >
                            <span class="truncate font-medium text-slate-800 flex items-center gap-1">
                                <MapPin class="h-3 w-3 text-violet-600 shrink-0" />
                                {{ c.name }}
                            </span>
                            <span class="font-bold text-slate-900 shrink-0">{{ money(c.total_sales) }}</span>
                        </button>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
