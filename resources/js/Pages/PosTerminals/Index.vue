<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    Monitor,
    Plus,
    RefreshCw,
    ShieldAlert,
    Smartphone,
    Tablet,
    Wifi,
    WifiOff,
    X,
    XCircle,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { echo } from '../../echo';

const props = defineProps({
    locations: { type: Array, default: () => [] },
    selectedLocationId: { type: Number, default: null },
    terminals: { type: Array, default: () => [] },
    pendingTransfers: { type: Array, default: () => [] },
    discrepancies: { type: Array, default: () => [] },
    summary: { type: Object, default: () => ({ online: 0, syncing: 0, offline: 0, contingency: 0 }) },
});

const locationFilter = ref(props.selectedLocationId || '');
const createOpen = ref(false);
const lastLiveUpdate = ref(null);
let pollTimer = null;
let debounceTimer = null;

const refreshOnlyData = () => {
    if (!navigator.onLine) return;
    router.reload({
        only: ['terminals', 'pendingTransfers', 'discrepancies', 'summary'],
        preserveScroll: true,
        onSuccess: () => {
            lastLiveUpdate.value = new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        },
    });
};

const scheduleRefresh = () => {
    if (debounceTimer) clearTimeout(debounceTimer);
    debounceTimer = setTimeout(refreshOnlyData, 350);
};

const createForm = useForm({
    location_id: props.selectedLocationId || props.locations[0]?.id || '',
    code: '',
    name: '',
    device_type: 'pc',
    is_backup: false,
});

const reload = () => {
    router.get('/pos/terminals', { location_id: locationFilter.value || undefined }, { preserveState: true, preserveScroll: true });
};

const submitCreate = () => {
    createForm.post('/pos/terminals', {
        onSuccess: () => {
            createOpen.value = false;
            createForm.reset('code', 'name');
        },
    });
};

const verifyTransfer = (saleId, status) => {
    router.post(`/pos/sales/${saleId}/verify-transfer`, { status }, { preserveScroll: true });
};

const deviceIcon = (type) => {
    if (type === 'mobile') return Smartphone;
    if (type === 'tablet') return Tablet;
    return Monitor;
};

const statusBadge = (status) => {
    if (status === 'online') return { label: 'En línea', cls: 'bg-emerald-100 text-emerald-800', dot: 'bg-emerald-500' };
    if (status === 'syncing') return { label: 'Sincronizando', cls: 'bg-amber-100 text-amber-800', dot: 'bg-amber-500' };
    return { label: 'Sin conexión', cls: 'bg-rose-100 text-rose-800', dot: 'bg-rose-500' };
};

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

onMounted(() => {
    try {
        echo.channel('pos.monitor').listen('.terminal.updated', scheduleRefresh);
    } catch {
        // Fallback polling cubrirá el caso si WebSocket no conecta
    }
    pollTimer = setInterval(refreshOnlyData, 10000);
});

onUnmounted(() => {
    try {
        echo.leaveChannel('pos.monitor');
    } catch {
    }
    if (pollTimer) clearInterval(pollTimer);
    if (debounceTimer) clearTimeout(debounceTimer);
});
</script>

<template>
    <Head title="Monitor de Cajas y Terminales" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-base sm:text-lg font-bold text-slate-900">Monitor de Cajas y Cajeros</h1>
                <p class="text-xs text-slate-500">Conectividad en vivo, turnos móviles de respaldo, transferencias por verificar y conciliación</p>
            </div>
        </template>

        <!-- Tarjetas de resumen -->
        <section class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4">
                <p class="text-[11px] font-semibold text-emerald-800">En línea</p>
                <p class="text-2xl font-bold text-emerald-900">{{ props.summary.online }}</p>
            </div>
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
                <p class="text-[11px] font-semibold text-amber-800">Sincronizando / Pend.</p>
                <p class="text-2xl font-bold text-amber-900">{{ props.summary.syncing }}</p>
            </div>
            <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4">
                <p class="text-[11px] font-semibold text-rose-800">Sin conexión</p>
                <p class="text-2xl font-bold text-rose-900">{{ props.summary.offline }}</p>
            </div>
            <div class="rounded-2xl border border-violet-200 bg-violet-50 p-4">
                <p class="text-[11px] font-semibold text-violet-800">Contingencia Móvil</p>
                <p class="text-2xl font-bold text-violet-900">{{ props.summary.contingency }}</p>
            </div>
        </section>

        <!-- Controles -->
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <select v-model="locationFilter" class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold" @change="reload">
                    <option value="">Todas las sucursales</option>
                    <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                </select>
                <button type="button" class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="reload">
                    <RefreshCw class="h-3.5 w-3.5" /> Actualizar
                </button>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 border border-emerald-200 px-3 py-1 text-[11px] font-bold text-emerald-800">
                    <span class="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
                    En vivo{{ lastLiveUpdate ? ` • ${lastLiveUpdate}` : '' }}
                </span>
            </div>

            <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-xl bg-violet-600 hover:bg-violet-700 px-4 py-2 text-xs font-semibold text-white"
                @click="createOpen = true"
            >
                <Plus class="h-4 w-4" /> Nueva Terminal / Caja
            </button>
        </div>

        <!-- Grid de Terminales -->
        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <article
                v-for="t in props.terminals"
                :key="t.id"
                class="rounded-2xl border bg-white p-4 space-y-3 shadow-sm"
                :class="t.current_session_status === 'contingency' ? 'border-violet-400 ring-1 ring-violet-200' : 'border-slate-200'"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-700">
                            <component :is="deviceIcon(t.device_type)" class="h-4 w-4" />
                        </div>
                        <div class="min-w-0">
                            <p class="text-xs font-bold text-slate-900 truncate">{{ t.name }}</p>
                            <p class="text-[11px] text-slate-500 truncate">{{ t.location_name }} • {{ t.code }}</p>
                        </div>
                    </div>

                    <span
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[10px] font-bold shrink-0"
                        :class="statusBadge(t.connection_status).cls"
                    >
                        <span class="h-1.5 w-1.5 rounded-full" :class="statusBadge(t.connection_status).dot" />
                        {{ statusBadge(t.connection_status).label }}
                    </span>
                </div>

                <div class="rounded-xl bg-slate-50 p-3 text-[11px] space-y-1">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Cajero actual:</span>
                        <strong class="text-slate-900">{{ t.current_user_name || 'Sin turno' }}</strong>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Última señal:</span>
                        <span class="text-slate-700">{{ t.last_seen_human || 'Nunca' }}</span>
                    </div>
                    <div v-if="t.pending_sync_count > 0" class="flex justify-between text-amber-700 font-semibold">
                        <span>Pendientes de sync:</span>
                        <span>{{ t.pending_sync_count }}</span>
                    </div>
                    <div v-if="t.open_session" class="pt-1 mt-1 border-t border-slate-200 space-y-0.5">
                        <div class="flex justify-between">
                            <span class="text-slate-500">Tickets / Efectivo esp.:</span>
                            <strong>{{ t.open_session.sales_count }} • {{ money(t.open_session.expected_cash_amount) }}</strong>
                        </div>
                        <div v-if="t.open_session.is_contingency" class="text-[10px] font-bold text-violet-700 flex items-center gap-1">
                            <ShieldAlert class="h-3 w-3" />
                            {{ t.open_session.session_mode === 'mobile_backup' ? 'Turno móvil de respaldo vinculado' : 'Contingencia activa en otro equipo' }}
                        </div>
                    </div>
                </div>

                <p v-if="t.connection_status === 'offline' && t.open_session" class="text-[10px] text-rose-700 font-medium flex items-center gap-1">
                    <WifiOff class="h-3 w-3 shrink-0" />
                    Puede tener ventas locales aún no reflejadas en el stock.
                </p>
            </article>
        </section>

        <!-- Bandeja: Transferencias por Verificar -->
        <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
            <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <AlertTriangle class="h-4 w-4 text-amber-600" />
                Transferencias Bancarias por Verificar ({{ props.pendingTransfers.length }})
            </h2>
            <div v-if="props.pendingTransfers.length" class="space-y-2">
                <div
                    v-for="s in props.pendingTransfers"
                    :key="s.id"
                    class="rounded-xl border border-amber-200 bg-amber-50/50 p-3 flex flex-wrap items-center justify-between gap-3 text-xs"
                >
                    <div>
                        <p class="font-bold text-slate-900">
                            {{ s.folio }} • {{ s.location_name }}
                            <span class="font-normal text-slate-500">({{ s.terminal_name || 'Caja' }} • {{ s.sold_at }})</span>
                        </p>
                        <p class="text-slate-600">
                            {{ s.customer_name }} • Banco: <strong>{{ s.bank_name || '-' }}</strong> • Ref: <strong class="font-mono">{{ s.transfer_reference || '-' }}</strong>
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <strong class="text-sm text-amber-900 mr-1">{{ money(s.transfer_amount) }}</strong>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl bg-emerald-600 hover:bg-emerald-700 px-3 py-1.5 text-[11px] font-semibold text-white"
                            @click="verifyTransfer(s.id, 'verified')"
                        >
                            <CheckCircle2 class="h-3.5 w-3.5" /> Verificar
                        </button>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl bg-rose-600 hover:bg-rose-700 px-3 py-1.5 text-[11px] font-semibold text-white"
                            @click="verifyTransfer(s.id, 'rejected')"
                        >
                            <XCircle class="h-3.5 w-3.5" /> Rechazar
                        </button>
                    </div>
                </div>
            </div>
            <p v-else class="text-xs text-slate-500">Todas las transferencias están verificadas.</p>
        </section>

        <!-- Alertas de Discrepancia por Sync Offline -->
        <section v-if="props.discrepancies.length" class="rounded-2xl border border-rose-200 bg-rose-50 p-5 space-y-2">
            <h2 class="text-sm font-bold text-rose-900 flex items-center gap-2">
                <ShieldAlert class="h-4 w-4" />
                Conciliaciones Pendientes por Ventas Offline en Negativo ({{ props.discrepancies.length }})
            </h2>
            <div v-for="d in props.discrepancies" :key="d.id" class="flex justify-between text-xs text-rose-800 border-b border-rose-200/70 py-1.5">
                <span><strong>{{ d.folio }}</strong> — {{ d.location_name }} ({{ d.terminal_name || 'Caja' }}) • {{ d.sold_at }}</span>
                <strong>{{ money(d.total_amount) }}</strong>
            </div>
        </section>

        <!-- Modal Alta Terminal -->
        <div v-if="createOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3 bg-slate-50">
                    <h3 class="text-sm font-bold text-slate-900">Nueva Terminal / Caja</h3>
                    <button type="button" class="text-slate-400 hover:text-slate-700" @click="createOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <form class="p-5 space-y-3 text-xs" @submit.prevent="submitCreate">
                    <div>
                        <label class="font-semibold text-slate-700">Sucursal</label>
                        <select v-model="createForm.location_id" required class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 bg-white">
                            <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="font-semibold text-slate-700">Código único</label>
                            <input v-model="createForm.code" type="text" required placeholder="CTR-C3" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2" />
                        </div>
                        <div>
                            <label class="font-semibold text-slate-700">Tipo dispositivo</label>
                            <select v-model="createForm.device_type" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 bg-white">
                                <option value="pc">PC Windows</option>
                                <option value="tablet">Tablet</option>
                                <option value="mobile">Celular (Plan B)</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold text-slate-700">Nombre visible</label>
                        <input v-model="createForm.name" type="text" required placeholder="Caja 3 (Centro)" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2" />
                    </div>
                    <label class="flex items-center gap-2 font-semibold text-slate-700">
                        <input v-model="createForm.is_backup" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                        Es equipo de respaldo (contingencia móvil / luz)
                    </label>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2" @click="createOpen = false">Cancelar</button>
                        <button type="submit" :disabled="createForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 font-semibold text-white">Guardar</button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
