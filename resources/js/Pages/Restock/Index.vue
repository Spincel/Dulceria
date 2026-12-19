<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeftRight,
    CheckCircle2,
    Grid3X3,
    PackagePlus,
    Save,
    Send,
    Truck,
    WifiOff,
} from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';
import { queueOfflineTransferRequest } from '../../offline/db';

const props = defineProps({
    centralLocation: { type: Object, default: null },
    locations: { type: Array, default: () => [] },
    selectedLocationId: { type: Number, default: null },
    canViewAll: { type: Boolean, default: false },
    recommendations: { type: Array, default: () => [] },
    transfers: { type: Array, default: () => [] },
    matrix: { type: Object, default: () => ({ locations: [], rows: [] }) },
});

const page = usePage();
const tab = ref('recommendations'); // 'recommendations' | 'transfers' | 'matrix'
const locationId = ref(props.selectedLocationId || '');
const search = ref('');
const offlineNotice = ref('');

const minMaxDraft = reactive({});
const orderDraft = reactive({});
const dispatchQtyDraft = reactive({});

const initDrafts = () => {
    for (const r of props.recommendations) {
        minMaxDraft[r.product_id] = {
            min_stock: r.min_stock,
            max_stock: r.max_stock,
        };
        orderDraft[r.product_id] = {
            selected: r.needs_restock && r.suggested_qty > 0,
            presentation_id: r.suggested_presentation_id || r.presentations?.[0]?.id,
            quantity: r.suggested_qty > 0 ? r.suggested_qty : 1,
        };
    }
    for (const t of props.transfers) {
        for (const item of t.items) {
            dispatchQtyDraft[item.id] = item.quantity_requested || item.quantity;
        }
    }
};

onMounted(initDrafts);

const changeLocation = () => {
    router.get('/restock', { location_id: locationId.value || undefined }, { preserveState: false });
};

const filteredRecs = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.recommendations;
    return props.recommendations.filter(
        (r) => r.name.toLowerCase().includes(q) || r.sku.toLowerCase().includes(q)
    );
});

const selectedItems = computed(() =>
    props.recommendations
        .filter((r) => orderDraft[r.product_id]?.selected && Number(orderDraft[r.product_id]?.quantity) > 0)
        .map((r) => ({
            product_id: r.product_id,
            presentation_id: orderDraft[r.product_id].presentation_id,
            quantity: Number(orderDraft[r.product_id].quantity),
        }))
);

const saveMinMax = (productId) => {
    const d = minMaxDraft[productId];
    if (!d) return;
    router.post(
        '/restock/min-max',
        {
            location_id: props.selectedLocationId,
            product_id: productId,
            min_stock: Number(d.min_stock || 0),
            max_stock: Number(d.max_stock || 0),
        },
        { preserveScroll: true }
    );
};

const makeUuid = () =>
    typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
              const r = (Math.random() * 16) | 0;
              return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
          });

const submitRequest = async () => {
    if (!selectedItems.value.length) return;

    if (!navigator.onLine) {
        await queueOfflineTransferRequest({
            client_uuid: makeUuid(),
            from_location_id: props.centralLocation?.id || null,
            to_location_id: props.selectedLocationId,
            notes: 'Pedido de resurtido levantado sin conexión',
            items: selectedItems.value,
        });
        offlineNotice.value = `Pedido guardado en cola offline (${selectedItems.value.length} productos). Se enviará a Matriz al recuperar internet.`;
        return;
    }

    router.post(
        '/restock/request',
        {
            to_location_id: props.selectedLocationId,
            notes: 'Pedido de resurtido sugerido a Matriz',
            items: selectedItems.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                offlineNotice.value = '';
                tab.value = 'transfers';
            },
        }
    );
};

const dispatchTransfer = (transfer) => {
    router.post(
        `/restock/transfers/${transfer.id}/dispatch`,
        {
            dispatched_items: transfer.items.map((item) => ({
                item_id: item.id,
                quantity: Number(dispatchQtyDraft[item.id] ?? item.quantity_requested),
            })),
        },
        { preserveScroll: true }
    );
};

const receiveTransfer = (transfer) => {
    router.post(`/transfers/${transfer.id}/receive`, {}, { preserveScroll: true });
};

const urgencyBadge = (u) => {
    if (u === 'critical') return { label: 'Agotado', cls: 'bg-rose-100 text-rose-800' };
    if (u === 'warning') return { label: 'Por agotarse', cls: 'bg-amber-100 text-amber-800' };
    return { label: 'OK', cls: 'bg-emerald-100 text-emerald-800' };
};
</script>

<template>
    <Head title="Resurtido Sucursal ↔ Matriz" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-base sm:text-lg font-bold text-slate-900">Resurtido Sucursal ↔ Matriz</h1>
                <p class="text-xs text-slate-500">Alertas de agotamiento, mínimos/máximos, recomendaciones por rotación y surtido parcial</p>
            </div>
        </template>

        <div v-if="offlineNotice" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900 flex items-center gap-2">
            <WifiOff class="h-4 w-4 shrink-0" />
            <span>{{ offlineNotice }}</span>
        </div>

        <!-- Barra superior -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <select v-model="locationId" class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold" @change="changeLocation">
                    <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                </select>

                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="tab === 'recommendations' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="tab = 'recommendations'"
                >
                    <PackagePlus class="h-3.5 w-3.5" /> Recomendaciones
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="tab === 'transfers' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="tab = 'transfers'"
                >
                    <Truck class="h-3.5 w-3.5" /> Pedidos Activos ({{ props.transfers.length }})
                </button>
                <button
                    v-if="props.canViewAll"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold"
                    :class="tab === 'matrix' ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-700'"
                    @click="tab = 'matrix'"
                >
                    <Grid3X3 class="h-3.5 w-3.5" /> Matriz Multi-Sucursal
                </button>
            </div>

            <button
                v-if="tab === 'recommendations'"
                type="button"
                :disabled="!selectedItems.length"
                class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 px-4 py-2 text-xs font-bold text-white"
                @click="submitRequest"
            >
                <Send class="h-3.5 w-3.5" />
                Pedir a Matriz ({{ selectedItems.length }})
            </button>
        </section>

        <!-- TAB 1: RECOMENDACIONES Y MIN/MAX -->
        <section v-if="tab === 'recommendations'" class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="p-3 border-b border-slate-100">
                <input
                    v-model="search"
                    type="text"
                    placeholder="Filtrar producto o SKU..."
                    class="w-full sm:w-80 rounded-xl border border-slate-300 px-3 py-2 text-xs"
                />
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase text-[10px]">
                        <tr>
                            <th class="px-3 py-2.5">Pedir</th>
                            <th class="px-3 py-2.5">Producto</th>
                            <th class="px-3 py-2.5">Estatus</th>
                            <th class="px-3 py-2.5">Stock / Matriz</th>
                            <th class="px-3 py-2.5">Rotación 30d</th>
                            <th class="px-3 py-2.5">Mín / Máx</th>
                            <th class="px-3 py-2.5">Cantidad a pedir</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="r in filteredRecs" :key="r.product_id" class="hover:bg-slate-50/70">
                            <td class="px-3 py-2.5">
                                <input
                                    v-if="orderDraft[r.product_id]"
                                    v-model="orderDraft[r.product_id].selected"
                                    type="checkbox"
                                    class="rounded border-slate-300 text-violet-600"
                                />
                            </td>
                            <td class="px-3 py-2.5">
                                <p class="font-semibold text-slate-900">{{ r.name }}</p>
                                <p class="text-[10px] text-slate-500">{{ r.sku }} • {{ r.base_unit_name }}</p>
                            </td>
                            <td class="px-3 py-2.5">
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="urgencyBadge(r.urgency).cls">
                                    {{ urgencyBadge(r.urgency).label }}
                                </span>
                            </td>
                            <td class="px-3 py-2.5">
                                <p>Suc.: <strong :class="r.quantity_on_hand <= 0 ? 'text-rose-600' : 'text-slate-900'">{{ r.quantity_on_hand }}</strong></p>
                                <p class="text-[10px] text-slate-500">Matriz: {{ r.central_available }}</p>
                            </td>
                            <td class="px-3 py-2.5">
                                <p>{{ r.sold_30d }} u. ({{ r.avg_daily }}/día)</p>
                                <p class="text-[10px]" :class="r.days_left !== null && r.days_left <= 5 ? 'text-rose-600 font-bold' : 'text-slate-500'">
                                    {{ r.days_left !== null ? `~${r.days_left} días restantes` : 'Sin ventas recientes' }}
                                </p>
                            </td>
                            <td class="px-3 py-2.5">
                                <div v-if="minMaxDraft[r.product_id]" class="flex items-center gap-1">
                                    <input v-model.number="minMaxDraft[r.product_id].min_stock" type="number" min="0" class="w-14 rounded-lg border border-slate-300 px-1.5 py-1 text-[11px]" title="Mínimo" />
                                    <input v-model.number="minMaxDraft[r.product_id].max_stock" type="number" min="0" class="w-14 rounded-lg border border-slate-300 px-1.5 py-1 text-[11px]" title="Máximo" />
                                    <button type="button" class="rounded-lg bg-slate-100 hover:bg-slate-200 p-1.5 text-slate-700" title="Guardar mín/máx" @click="saveMinMax(r.product_id)">
                                        <Save class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </td>
                            <td class="px-3 py-2.5">
                                <div v-if="orderDraft[r.product_id]" class="flex items-center gap-1.5">
                                    <input v-model.number="orderDraft[r.product_id].quantity" type="number" min="1" class="w-16 rounded-lg border border-slate-300 px-2 py-1 text-xs font-bold" />
                                    <select v-model="orderDraft[r.product_id].presentation_id" class="rounded-lg border border-slate-300 bg-white px-1.5 py-1 text-[11px] max-w-[140px]">
                                        <option v-for="pr in r.presentations" :key="pr.id" :value="pr.id">{{ pr.name }}</option>
                                    </select>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- TAB 2: PEDIDOS ACTIVOS (SURTIDO PARCIAL / RECEPCIÓN) -->
        <section v-if="tab === 'transfers'" class="space-y-3">
            <div v-for="t in props.transfers" :key="t.id" class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                    <div>
                        <p class="text-sm font-bold text-slate-900">
                            {{ t.folio }}
                            <span
                                class="ml-2 rounded-full px-2 py-0.5 text-[10px] font-bold"
                                :class="t.status === 'in_transit' ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800'"
                            >
                                {{ t.status === 'in_transit' ? 'En Tránsito' : 'Solicitado' }}
                            </span>
                            <span v-if="t.is_partial" class="ml-1 rounded-full bg-violet-100 text-violet-800 px-2 py-0.5 text-[10px] font-bold">
                                Parcial
                            </span>
                        </p>
                        <p class="text-xs text-slate-500">
                            {{ t.from_location_name }} → <strong>{{ t.to_location_name }}</strong> • {{ t.created_at }} • {{ t.requested_by_name }}
                        </p>
                    </div>

                    <div class="flex items-center gap-2">
                        <button
                            v-if="t.status === 'requested' && props.canViewAll"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl bg-violet-600 hover:bg-violet-700 px-3.5 py-2 text-xs font-semibold text-white"
                            @click="dispatchTransfer(t)"
                        >
                            <Truck class="h-3.5 w-3.5" /> Surtir / Despachar
                        </button>
                        <button
                            v-if="t.status === 'in_transit'"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl bg-emerald-600 hover:bg-emerald-700 px-3.5 py-2 text-xs font-semibold text-white"
                            @click="receiveTransfer(t)"
                        >
                            <CheckCircle2 class="h-3.5 w-3.5" /> Confirmar Recepción
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5 text-xs">
                    <div v-for="item in t.items" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2">
                        <div>
                            <p class="font-semibold text-slate-900">{{ item.product_name }}</p>
                            <p class="text-[11px] text-slate-500">{{ item.presentation_name }} • Pedido: {{ item.quantity_requested }}</p>
                        </div>
                        <div v-if="t.status === 'requested' && props.canViewAll" class="flex items-center gap-2">
                            <span class="text-[11px] text-slate-500">Surtir:</span>
                            <input v-model.number="dispatchQtyDraft[item.id]" type="number" min="0" class="w-16 rounded-lg border border-slate-300 bg-white px-2 py-1 text-center font-bold" />
                        </div>
                        <div v-else class="font-bold text-slate-800">
                            {{ item.quantity_dispatched !== null ? `${item.quantity_dispatched} / ${item.quantity_requested}` : item.quantity }}
                        </div>
                    </div>
                </div>
            </div>

            <p v-if="!props.transfers.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-xs text-slate-500">
                No hay pedidos de resurtido activos en este momento.
            </p>
        </section>

        <!-- TAB 3: MATRIZ MULTI-SUCURSAL (ADMIN / MATRIZ) -->
        <section v-if="tab === 'matrix' && props.canViewAll" class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase text-[10px]">
                        <tr>
                            <th class="px-4 py-3">Producto</th>
                            <th v-for="loc in props.matrix.locations" :key="loc.id" class="px-4 py-3 text-center">
                                {{ loc.name }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="row in props.matrix.rows" :key="row.product_id" class="hover:bg-slate-50/70">
                            <td class="px-4 py-2.5">
                                <p class="font-semibold text-slate-900">{{ row.name }}</p>
                                <p class="text-[10px] text-slate-500">{{ row.sku }}</p>
                            </td>
                            <td
                                v-for="loc in props.matrix.locations"
                                :key="loc.id"
                                class="px-4 py-2.5 text-center"
                            >
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 font-bold"
                                    :class="row.cells[loc.id]?.qty <= 0
                                        ? 'bg-rose-100 text-rose-800'
                                        : row.cells[loc.id]?.low
                                            ? 'bg-amber-100 text-amber-800'
                                            : 'bg-emerald-50 text-emerald-700'"
                                >
                                    <AlertTriangle v-if="row.cells[loc.id]?.low || row.cells[loc.id]?.qty <= 0" class="h-3 w-3" />
                                    {{ row.cells[loc.id]?.qty ?? 0 }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
