<script setup>
import { ref } from 'vue';
import { Printer, X } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    type: { type: String, default: 'order' }, // 'order' | 'payment' | 'pos_sale'
    data: { type: Object, default: null },
});

const emit = defineEmits(['close']);
const paperWidth = ref('80mm'); // '58mm' | '80mm' | 'letter'

const money = (v) =>
    new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

const methodLabels = {
    cash: 'Efectivo',
    transfer: 'Transferencia Bancaria',
    card: 'Tarjeta (Terminal)',
    mixed: 'Pago Mixto',
};

const printTicket = () => {
    window.print();
};
</script>

<template>
    <div v-if="props.open && props.data" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 p-4 print:bg-white print:p-0">
        <div class="w-full max-w-lg rounded-2xl bg-white shadow-2xl overflow-hidden flex flex-col max-h-[92vh] print:shadow-none print:max-h-none print:rounded-none">
            <!-- Barra superior (no se imprime) -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3 bg-slate-50 print:hidden">
                <div class="flex items-center gap-2">
                    <Printer class="h-4 w-4 text-violet-600" />
                    <span class="text-xs font-bold text-slate-900">
                        {{ props.type === 'payment' ? 'Recibo de Cobro' : props.type === 'pos_sale' ? 'Ticket de Venta' : 'Comanda / Hoja de Pedido' }}
                    </span>
                </div>

                <div class="flex items-center gap-2">
                    <select v-model="paperWidth" class="rounded-lg border border-slate-300 px-2 py-1 text-xs bg-white">
                        <option value="58mm">Térmica 58mm</option>
                        <option value="80mm">Térmica 80mm</option>
                        <option value="letter">Hoja Carta / Tablet</option>
                    </select>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1 rounded-xl bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700"
                        @click="printTicket"
                    >
                        <Printer class="h-3.5 w-3.5" /> Imprimir
                    </button>
                    <button type="button" class="p-1 text-slate-400 hover:text-slate-700" @click="emit('close')">
                        <X class="h-5 w-5" />
                    </button>
                </div>
            </div>

            <!-- Área imprimible -->
            <div class="p-5 overflow-y-auto bg-slate-100 flex justify-center print:bg-white print:p-0 print:overflow-visible">
                <div
                    id="dulceria-printable-ticket"
                    class="bg-white p-4 shadow-sm border border-slate-200 text-slate-900 font-mono text-[11px] leading-relaxed print:border-0 print:shadow-none print:p-1"
                    :style="{
                        width: paperWidth === '58mm' ? '220px' : paperWidth === '80mm' ? '305px' : '100%',
                    }"
                >
                    <div class="text-center border-b border-dashed border-slate-400 pb-2 mb-2">
                        <p class="font-bold text-sm uppercase">DULCERÍA ERP</p>
                        <p class="text-[10px] text-slate-600">
                            {{ props.type === 'payment' ? 'COMPROBANTE DE ABONO / PAGO' : props.type === 'pos_sale' ? 'TICKET DE VENTA' : 'ORDEN DE SURTIDO Y RUTA' }}
                        </p>
                    </div>

                    <!-- MODO 1: COMANDA / HOJA DE PEDIDO -->
                    <template v-if="props.type === 'order'">
                        <div class="space-y-0.5 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <p><strong>FOLIO:</strong> {{ props.data.folio }}</p>
                            <p><strong>FECHA:</strong> {{ props.data.ordered_at || '-' }}</p>
                            <p><strong>CLIENTE:</strong> {{ props.data.customer_name }}</p>
                            <p v-if="props.data.zone_name"><strong>ZONA:</strong> {{ props.data.zone_name }}{{ props.data.is_cross_zone ? ' (OTRA ZONA)' : '' }}</p>
                            <p v-if="props.data.customer_address"><strong>DIR:</strong> {{ props.data.customer_address }}</p>
                            <p v-if="props.data.driver_name"><strong>CHOFER:</strong> {{ props.data.driver_name }}</p>
                            <p v-if="props.data.vehicle_snapshot"><strong>UNIDAD:</strong> {{ props.data.vehicle_snapshot }}</p>
                        </div>

                        <p class="font-bold mb-1">PRODUCTOS SOLICITADOS:</p>
                        <div class="space-y-1.5 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <div v-for="item in props.data.items" :key="item.id" class="border-b border-dotted border-slate-200 pb-1">
                                <p class="font-bold">[ ] {{ item.product_name }}</p>
                                <div class="flex justify-between">
                                    <span>{{ item.quantity_picked || item.quantity_ordered }} / {{ item.quantity_ordered }} x {{ item.presentation_name }}</span>
                                    <span>{{ money(item.subtotal) }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="space-y-0.5 text-right border-b border-dashed border-slate-400 pb-2 mb-3">
                            <p class="text-xs font-bold">TOTAL: {{ money(props.data.total_amount) }}</p>
                            <p>PAGADO: {{ money(props.data.paid_amount) }}</p>
                            <p class="font-bold">SALDO: {{ money(props.data.balance_due) }}</p>
                        </div>

                        <p v-if="props.data.notes" class="mb-3 text-[10px]"><strong>NOTA:</strong> {{ props.data.notes }}</p>
                        <div class="pt-4 text-center text-[10px] text-slate-600">
                            <p>_____________________________</p>
                            <p>Nombre y Firma de Recibido</p>
                        </div>
                    </template>

                    <!-- MODO 2: RECIBO DE COBRO / ABONO -->
                    <template v-else-if="props.type === 'payment'">
                        <div class="space-y-0.5 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <p><strong>RECIBO #:</strong> {{ props.data.payment_id || 'N/A' }}</p>
                            <p><strong>FECHA COBRO:</strong> {{ props.data.paid_at }}</p>
                            <p><strong>PEDIDO:</strong> {{ props.data.folio }}</p>
                            <p><strong>CLIENTE:</strong> {{ props.data.customer_name }}</p>
                            <p><strong>ENTREGA:</strong> {{ props.data.delivery_label }}</p>
                        </div>

                        <div class="space-y-1 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <p><strong>MÉTODO:</strong> {{ methodLabels[props.data.method] || props.data.method }}</p>
                            <p v-if="props.data.reference"><strong>REF/AUT:</strong> {{ props.data.reference }}</p>
                            <p v-if="props.data.notes"><strong>DETALLE:</strong> {{ props.data.notes }}</p>
                        </div>

                        <div class="space-y-0.5 text-right border-b border-dashed border-slate-400 pb-2 mb-3">
                            <p>TOTAL PEDIDO: {{ money(props.data.total_amount) }}</p>
                            <p class="text-xs font-bold">ABONO RECIBIDO: {{ money(props.data.amount) }}</p>
                            <p>TOTAL PAGADO: {{ money(props.data.paid_amount) }}</p>
                            <p class="text-xs font-bold">SALDO RESTANTE: {{ money(props.data.balance_due) }}</p>
                        </div>

                        <p class="text-center text-[10px] text-slate-600">¡Gracias por su pago!</p>
                    </template>

                    <!-- MODO 3: TICKET DE VENTA POS -->
                    <template v-else-if="props.type === 'pos_sale'">
                        <div class="space-y-0.5 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <p><strong>TICKET:</strong> {{ props.data.folio }}</p>
                            <p><strong>SUCURSAL:</strong> {{ props.data.location_name }}</p>
                            <p><strong>FECHA:</strong> {{ props.data.sold_at }}</p>
                            <p><strong>CLIENTE:</strong> {{ props.data.customer_name || 'Público en General' }}</p>
                        </div>

                        <div class="space-y-1 border-b border-dashed border-slate-400 pb-2 mb-2">
                            <div v-for="item in props.data.items" :key="item.id">
                                <p class="font-bold">{{ item.product_name }}</p>
                                <div class="flex justify-between">
                                    <span>{{ item.quantity }} x {{ item.presentation_name }} ({{ money(item.unit_price) }})</span>
                                    <span>{{ money(item.subtotal) }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="space-y-0.5 text-right border-b border-dashed border-slate-400 pb-2 mb-2">
                            <p class="text-xs font-bold">TOTAL: {{ money(props.data.total_amount) }}</p>
                            <p>MÉTODO: {{ methodLabels[props.data.payment_method] || props.data.payment_method }}</p>
                            <p v-if="props.data.reference">REF: {{ props.data.reference }}</p>
                            <p>RECIBIDO: {{ money(props.data.tendered_amount) }}</p>
                            <p class="font-bold">CAMBIO: {{ money(props.data.change_amount) }}</p>
                        </div>

                        <p class="text-center text-[10px] text-slate-600">¡Gracias por su compra en Dulcería ERP!</p>
                    </template>
                </div>
            </div>
        </div>
    </div>
</template>

<style>
@media print {
    body * {
        visibility: hidden;
    }
    #dulceria-printable-ticket,
    #dulceria-printable-ticket * {
        visibility: visible;
    }
    #dulceria-printable-ticket {
        position: fixed;
        left: 0;
        top: 0;
        margin: 0;
        padding: 4px;
    }
}
</style>
