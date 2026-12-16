<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Html5Qrcode, Html5QrcodeSupportedFormats } from 'html5-qrcode';
import { Camera, ScanBarcode, X } from 'lucide-vue-next';

const props = defineProps({
    open: Boolean,
    title: {
        type: String,
        default: 'Escanear Código de Barras',
    },
});

const emit = defineEmits(['close', 'detected']);

const scannerId = 'dulceria-barcode-reader';
const errorMessage = ref('');
const manualCode = ref('');
const isStarting = ref(false);
let html5QrCode = null;

const stopScanner = async () => {
    if (html5QrCode) {
        try {
            if (html5QrCode.isScanning) {
                await html5QrCode.stop();
            }
            html5QrCode.clear();
        } catch {
            // Ignorar errores al cerrar cámara ya detenida
        }
        html5QrCode = null;
    }
};

const startScanner = async () => {
    errorMessage.value = '';
    isStarting.value = true;
    await nextTick();

    try {
        html5QrCode = new Html5Qrcode(scannerId, {
            formatsToSupport: [
                Html5QrcodeSupportedFormats.EAN_13,
                Html5QrcodeSupportedFormats.EAN_8,
                Html5QrcodeSupportedFormats.UPC_A,
                Html5QrcodeSupportedFormats.UPC_E,
                Html5QrcodeSupportedFormats.CODE_128,
                Html5QrcodeSupportedFormats.CODE_39,
                Html5QrcodeSupportedFormats.QR_CODE,
            ],
            verbose: false,
        });

        await html5QrCode.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 260, height: 150 } },
            async (decodedText) => {
                await stopScanner();
                emit('detected', decodedText.trim());
                emit('close');
            },
            () => {}
        );
    } catch {
        errorMessage.value =
            'No se pudo iniciar la cámara (verifica permisos o usa HTTPS/localhost). También puedes escanear con pistola USB abajo.';
    } finally {
        isStarting.value = false;
    }
};

watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            manualCode.value = '';
            await startScanner();
        } else {
            await stopScanner();
        }
    }
);

onBeforeUnmount(async () => {
    await stopScanner();
});

const submitManual = async () => {
    const code = manualCode.value.trim();
    if (!code) return;
    await stopScanner();
    emit('detected', code);
    emit('close');
};

const close = async () => {
    await stopScanner();
    emit('close');
};
</script>

<template>
    <div v-if="props.open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 p-4">
        <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-bold text-slate-900 flex items-center gap-2">
                    <Camera class="h-4 w-4 text-violet-600" />
                    {{ props.title }}
                </h3>
                <button type="button" class="text-slate-400 hover:text-slate-700" @click="close">
                    <X class="h-5 w-5" />
                </button>
            </div>

            <div class="overflow-hidden rounded-xl bg-slate-950 min-h-[220px] flex items-center justify-center relative">
                <div :id="scannerId" class="w-full" />
                <p v-if="isStarting" class="text-xs text-slate-300 absolute">Iniciando cámara...</p>
            </div>

            <p v-if="errorMessage" class="rounded-xl bg-amber-50 border border-amber-200 p-3 text-xs text-amber-800">
                {{ errorMessage }}
            </p>

            <form class="space-y-2 border-t border-slate-100 pt-3" @submit.prevent="submitManual">
                <label class="block text-xs font-semibold text-slate-600">
                    O escanea con pistola USB / escribe el código manualmente:
                </label>
                <div class="flex gap-2">
                    <div class="relative flex-1">
                        <ScanBarcode class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="manualCode"
                            type="text"
                            autofocus
                            placeholder="Ej. 7501011100011"
                            class="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2 text-sm"
                        />
                    </div>
                    <button type="submit" class="rounded-xl bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700">
                        Usar
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
