<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeftRight,
    Bell,
    Boxes,
    Building2,
    CheckCircle2,
    ChevronDown,
    ClipboardCheck,
    ClipboardList,
    CloudOff,
    FileSpreadsheet,
    Flame,
    FolderTree,
    LayoutDashboard,
    Menu,
    PackageCheck,
    Percent,
    PlusCircle,
    Receipt,
    ScanBarcode,
    Smartphone,
    Tag,
    Truck,
    Users,
    Wallet,
    Wifi,
    WifiOff,
    X,
} from 'lucide-vue-next';
import { getPendingSyncCount } from '../offline/db';

const page = usePage();
const mobileMenuOpen = ref(false);
const notificationsOpen = ref(false);
const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const pendingSyncCount = ref(0);

const alertsSummary = computed(() => page.props.alertsSummary || { count: 0, items: [] });

const isCatalogSection = computed(() => {
    const url = page.url;
    return (
        url.startsWith('/products') ||
        url.startsWith('/categories') ||
        url.startsWith('/catalog') ||
        url.startsWith('/pricing-rules')
    );
});

const isZoneSection = computed(() => {
    const url = page.url;
    return (
        url.startsWith('/zona') ||
        url.startsWith('/warehouse/fulfillment') ||
        url.startsWith('/orders') ||
        url.startsWith('/collections') ||
        url.startsWith('/customers') ||
        url.startsWith('/coverage-map')
    );
});

const catalogOpen = ref(true);
const zoneOpen = ref(true);

const flashSuccess = computed(() => page.props.flash?.success);
const errors = computed(() => Object.values(page.props.errors || {}));

const catalogSubItems = [
    { label: 'Productos y Costos', href: '/products', icon: Tag, match: (url) => url === '/products' || url.startsWith('/products?') || url.includes('/edit') },
    { label: 'Nuevo Producto', href: '/products/create', icon: PlusCircle, match: (url) => url.startsWith('/products/create') },
    { label: 'Categorías', href: '/categories', icon: FolderTree, match: (url) => url.startsWith('/categories') },
    { label: 'Reglas de Márgenes', href: '/pricing-rules', icon: Percent, match: (url) => url.startsWith('/pricing-rules') },
    { label: 'Importar BD / Catálogo', href: '/catalog/import', icon: FileSpreadsheet, match: (url) => url.startsWith('/catalog/import') },
];

const zoneSubItems = [
    { label: 'App Vendedor (Offline)', href: '/zona', icon: Smartphone, match: (url) => url.startsWith('/zona') },
    { label: 'Surtido en Almacén', href: '/warehouse/fulfillment', icon: ClipboardCheck, match: (url) => url.startsWith('/warehouse/fulfillment') },
    { label: 'Pedidos y Entregas', href: '/orders', icon: Receipt, match: (url) => url.startsWith('/orders') },
    { label: 'Cobranza y Saldos', href: '/collections', icon: Wallet, match: (url) => url.startsWith('/collections') },
    { label: 'Clientes y Zonas', href: '/customers', icon: Users, match: (url) => url.startsWith('/customers') },
    { label: 'Mapa y Calor Ventas', href: '/coverage-map', icon: Flame, match: (url) => url.startsWith('/coverage-map') },
];

const otherNavItems = [
    { label: 'Recepción Tráilers', href: '/purchases', icon: PackageCheck, match: (url) => url.startsWith('/purchases') },
    { label: 'Traspasos', href: '/transfers', icon: ArrowLeftRight, match: (url) => url.startsWith('/transfers') },
    { label: 'Existencias y Kardex', href: '/inventory', icon: ClipboardList, match: (url) => url.startsWith('/inventory') },
    { label: 'Sucursales y Proveedores', href: '/locations', icon: Building2, match: (url) => url.startsWith('/locations') },
];

const refreshPendingSync = async () => {
    pendingSyncCount.value = await getPendingSyncCount();
};

const updateOnlineStatus = () => {
    isOnline.value = navigator.onLine;
};

onMounted(async () => {
    window.addEventListener('online', updateOnlineStatus);
    window.addEventListener('offline', updateOnlineStatus);
    window.addEventListener('dulceria-offline-updated', refreshPendingSync);
    await refreshPendingSync();
});

onUnmounted(() => {
    window.removeEventListener('online', updateOnlineStatus);
    window.removeEventListener('offline', updateOnlineStatus);
    window.removeEventListener('dulceria-offline-updated', refreshPendingSync);
});
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900 flex">
        <!-- Sidebar Desktop -->
        <aside class="hidden lg:flex lg:w-64 lg:flex-col lg:fixed lg:inset-y-0 bg-slate-900 text-slate-100">
            <div class="flex items-center gap-3 px-5 py-5 border-b border-slate-800">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-violet-600 text-white font-bold shadow">
                    <Boxes class="h-5 w-5" />
                </div>
                <div>
                    <p class="text-sm font-bold tracking-tight text-white">Dulcería ERP</p>
                    <p class="text-[11px] text-slate-400">Matriz • Sucursales • Zona</p>
                </div>
            </div>

            <nav class="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
                <Link
                    href="/"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition"
                    :class="$page.url === '/' ? 'bg-violet-600 text-white shadow-sm' : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                >
                    <LayoutDashboard class="h-4 w-4 shrink-0" />
                    <span>Panel Principal</span>
                </Link>

                <Link
                    href="/pos"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition"
                    :class="$page.url.startsWith('/pos') ? 'bg-violet-600 text-white shadow-sm' : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                >
                    <ScanBarcode class="h-4 w-4 shrink-0" />
                    <span>Punto de Venta (POS)</span>
                </Link>

                <!-- Submenú Catálogo y Costos -->
                <div class="space-y-1">
                    <button
                        type="button"
                        class="w-full flex items-center justify-between rounded-xl px-3.5 py-2.5 text-sm font-medium transition"
                        :class="isCatalogSection ? 'bg-slate-800 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                        @click="catalogOpen = !catalogOpen"
                    >
                        <span class="flex items-center gap-3">
                            <Tag class="h-4 w-4 shrink-0" />
                            <span>Catálogo y Costos</span>
                        </span>
                        <ChevronDown class="h-4 w-4 transition-transform" :class="catalogOpen ? 'rotate-180' : ''" />
                    </button>

                    <div v-if="catalogOpen" class="pl-4 space-y-1">
                        <Link
                            v-for="sub in catalogSubItems"
                            :key="sub.href"
                            :href="sub.href"
                            class="flex items-center gap-2.5 rounded-xl px-3 py-2 text-xs font-medium transition"
                            :class="sub.match($page.url)
                                ? 'bg-violet-600 text-white shadow-sm'
                                : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                        >
                            <component :is="sub.icon" class="h-3.5 w-3.5 shrink-0" />
                            <span>{{ sub.label }}</span>
                        </Link>
                    </div>
                </div>

                <!-- Submenú Ventas de Zona y Surtido -->
                <div class="space-y-1">
                    <button
                        type="button"
                        class="w-full flex items-center justify-between rounded-xl px-3.5 py-2.5 text-sm font-medium transition"
                        :class="isZoneSection ? 'bg-slate-800 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                        @click="zoneOpen = !zoneOpen"
                    >
                        <span class="flex items-center gap-3">
                            <Smartphone class="h-4 w-4 shrink-0" />
                            <span>Zona y Surtido</span>
                        </span>
                        <ChevronDown class="h-4 w-4 transition-transform" :class="zoneOpen ? 'rotate-180' : ''" />
                    </button>

                    <div v-if="zoneOpen" class="pl-4 space-y-1">
                        <Link
                            v-for="sub in zoneSubItems"
                            :key="sub.href"
                            :href="sub.href"
                            class="flex items-center gap-2.5 rounded-xl px-3 py-2 text-xs font-medium transition"
                            :class="sub.match($page.url)
                                ? 'bg-violet-600 text-white shadow-sm'
                                : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                        >
                            <component :is="sub.icon" class="h-3.5 w-3.5 shrink-0" />
                            <span>{{ sub.label }}</span>
                        </Link>
                    </div>
                </div>

                <Link
                    v-for="item in otherNavItems"
                    :key="item.href"
                    :href="item.href"
                    class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition"
                    :class="item.match($page.url)
                        ? 'bg-violet-600 text-white shadow-sm'
                        : 'text-slate-300 hover:bg-slate-800 hover:text-white'"
                >
                    <component :is="item.icon" class="h-4 w-4 shrink-0" />
                    <span>{{ item.label }}</span>
                </Link>
            </nav>

            <div class="border-t border-slate-800 p-4 text-xs text-slate-400 space-y-1">
                <p class="font-medium text-slate-300">Etapa 2: Zona y Surtido</p>
                <p>Offline-First + Tiempo Real</p>
            </div>
        </aside>

        <!-- Mobile Drawer -->
        <div v-if="mobileMenuOpen" class="fixed inset-0 z-50 lg:hidden flex">
            <div class="fixed inset-0 bg-slate-900/60" @click="mobileMenuOpen = false" />
            <aside class="relative w-72 max-w-full bg-slate-900 text-slate-100 flex flex-col z-10">
                <div class="flex items-center justify-between px-5 py-4 border-b border-slate-800">
                    <span class="font-bold text-white">Dulcería ERP</span>
                    <button type="button" class="p-1 text-slate-400 hover:text-white" @click="mobileMenuOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <nav class="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
                    <Link
                        href="/"
                        class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium"
                        :class="$page.url === '/' ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800'"
                        @click="mobileMenuOpen = false"
                    >
                        <LayoutDashboard class="h-4 w-4" />
                        <span>Panel Principal</span>
                    </Link>

                    <Link
                        href="/pos"
                        class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium"
                        :class="$page.url.startsWith('/pos') ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800'"
                        @click="mobileMenuOpen = false"
                    >
                        <ScanBarcode class="h-4 w-4" />
                        <span>Punto de Venta (POS)</span>
                    </Link>

                    <div class="pt-1 pb-1">
                        <p class="px-3.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Catálogo y Costos
                        </p>
                        <div class="space-y-1 pl-2">
                            <Link
                                v-for="sub in catalogSubItems"
                                :key="sub.href"
                                :href="sub.href"
                                class="flex items-center gap-2.5 rounded-xl px-3.5 py-2 text-xs font-medium"
                                :class="sub.match($page.url) ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800'"
                                @click="mobileMenuOpen = false"
                            >
                                <component :is="sub.icon" class="h-3.5 w-3.5" />
                                <span>{{ sub.label }}</span>
                            </Link>
                        </div>
                    </div>

                    <div class="pt-1 pb-1">
                        <p class="px-3.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            Zona y Surtido
                        </p>
                        <div class="space-y-1 pl-2">
                            <Link
                                v-for="sub in zoneSubItems"
                                :key="sub.href"
                                :href="sub.href"
                                class="flex items-center gap-2.5 rounded-xl px-3.5 py-2 text-xs font-medium"
                                :class="sub.match($page.url) ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800'"
                                @click="mobileMenuOpen = false"
                            >
                                <component :is="sub.icon" class="h-3.5 w-3.5" />
                                <span>{{ sub.label }}</span>
                            </Link>
                        </div>
                    </div>

                    <Link
                        v-for="item in otherNavItems"
                        :key="item.href"
                        :href="item.href"
                        class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium"
                        :class="item.match($page.url) ? 'bg-violet-600 text-white' : 'text-slate-300 hover:bg-slate-800'"
                        @click="mobileMenuOpen = false"
                    >
                        <component :is="item.icon" class="h-4 w-4" />
                        <span>{{ item.label }}</span>
                    </Link>
                </nav>
            </aside>
        </div>

        <!-- Main Column -->
        <div class="flex-1 lg:pl-64 flex flex-col min-w-0">
            <header class="sticky top-0 z-30 border-b border-slate-200 bg-white/95 backdrop-blur">
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 sm:px-6 py-3">
                    <div class="flex items-center gap-3">
                        <button
                            type="button"
                            class="lg:hidden rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100"
                            @click="mobileMenuOpen = true"
                        >
                            <Menu class="h-5 w-5" />
                        </button>
                        <slot name="header">
                            <h1 class="text-base sm:text-lg font-bold text-slate-900">Panel de Control</h1>
                        </slot>
                    </div>

                    <div class="flex items-center gap-2 relative">
                        <!-- Campana de Notificaciones en Vivo -->
                        <div class="relative">
                            <button
                                type="button"
                                class="relative inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 hover:text-violet-700 transition"
                                title="Notificaciones y alertas"
                                @click="notificationsOpen = !notificationsOpen"
                            >
                                <Bell class="h-4 w-4" />
                                <span
                                    v-if="alertsSummary.count > 0"
                                    class="absolute -right-1 -top-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-bold text-white shadow"
                                >
                                    {{ alertsSummary.count }}
                                </span>
                            </button>

                            <div
                                v-if="notificationsOpen"
                                class="fixed inset-0 z-40"
                                @click="notificationsOpen = false"
                            />

                            <div
                                v-if="notificationsOpen"
                                class="absolute right-0 mt-2 w-80 sm:w-96 rounded-2xl border border-slate-200 bg-white shadow-xl z-50 overflow-hidden"
                            >
                                <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3 bg-slate-50">
                                    <span class="text-xs font-bold text-slate-900">
                                        Notificaciones en Vivo ({{ alertsSummary.count }})
                                    </span>
                                    <Link
                                        href="/"
                                        class="text-[11px] font-semibold text-violet-600 hover:underline"
                                        @click="notificationsOpen = false"
                                    >
                                        Ver tablero
                                    </Link>
                                </div>

                                <div v-if="alertsSummary.items.length" class="max-h-80 overflow-y-auto divide-y divide-slate-100">
                                    <Link
                                        v-for="alert in alertsSummary.items"
                                        :key="alert.id"
                                        :href="alert.href"
                                        class="flex items-start gap-3 px-4 py-3 hover:bg-slate-50 transition"
                                        @click="notificationsOpen = false"
                                    >
                                        <span
                                            class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg"
                                            :class="alert.severity === 'critical'
                                                ? 'bg-rose-100 text-rose-600'
                                                : alert.severity === 'info'
                                                    ? 'bg-sky-100 text-sky-600'
                                                    : 'bg-amber-100 text-amber-700'"
                                        >
                                            <Truck v-if="alert.type === 'transfer'" class="h-3.5 w-3.5" />
                                            <AlertTriangle v-else class="h-3.5 w-3.5" />
                                        </span>
                                        <div class="flex-1 min-w-0">
                                            <div class="flex items-center justify-between gap-2">
                                                <p class="text-xs font-semibold text-slate-900 truncate">{{ alert.title }}</p>
                                                <span class="text-[10px] font-bold shrink-0 text-slate-500">{{ alert.badge }}</span>
                                            </div>
                                            <p class="text-[11px] text-slate-500 truncate">{{ alert.subtitle }}</p>
                                        </div>
                                    </Link>
                                </div>
                                <div v-else class="p-4 text-center text-xs text-slate-500">
                                    Todo en orden. Sin alertas activas.
                                </div>
                            </div>
                        </div>

                        <span
                            class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium"
                            :class="isOnline ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' : 'bg-amber-50 text-amber-800 ring-1 ring-amber-200'"
                        >
                            <Wifi v-if="isOnline" class="h-3.5 w-3.5" />
                            <WifiOff v-else class="h-3.5 w-3.5" />
                            <span class="hidden sm:inline">{{ isOnline ? 'En línea' : 'Sin conexión' }}</span>
                        </span>

                        <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700">
                            <CloudOff class="h-3.5 w-3.5 text-slate-500" />
                            Offline: {{ pendingSyncCount }}
                        </span>
                    </div>
                </div>
            </header>

            <main class="flex-1 p-4 sm:p-6 space-y-5 max-w-7xl w-full mx-auto">
                <div
                    v-if="flashSuccess"
                    class="flex items-center gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"
                >
                    <CheckCircle2 class="h-4 w-4 shrink-0 text-emerald-600" />
                    <span>{{ flashSuccess }}</span>
                </div>

                <div
                    v-if="errors.length"
                    class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 space-y-1"
                >
                    <p v-for="(err, idx) in errors" :key="idx">{{ err }}</p>
                </div>

                <slot />
            </main>
        </div>
    </div>
</template>
