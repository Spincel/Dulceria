import { onMounted, onUnmounted } from 'vue';

/**
 * Detecta automáticamente escaneos de lectores de código de barras USB/Bluetooth
 * (ráfaga rápida de caracteres <= 55ms terminada en Enter) sin requerir clic previo.
 */
export function useBarcodeScanner(onScan, { minLength = 4, maxIntervalMs = 55 } = {}) {
    let buffer = '';
    let lastKeyTime = 0;

    const handleKeyDown = (event) => {
        const target = event.target;
        const tag = target?.tagName?.toLowerCase();
        const isEditable =
            tag === 'input' ||
            tag === 'textarea' ||
            tag === 'select' ||
            target?.isContentEditable;

        // Si el usuario está escribiendo dentro de un input específico, dejamos que ese input reciba las teclas
        if (isEditable) {
            return;
        }

        const now = Date.now();
        if (now - lastKeyTime > maxIntervalMs) {
            buffer = '';
        }
        lastKeyTime = now;

        if (event.key === 'Enter') {
            if (buffer.length >= minLength) {
                event.preventDefault();
                const code = buffer.trim();
                buffer = '';
                onScan(code);
            } else {
                buffer = '';
            }
            return;
        }

        if (event.key.length === 1 && !event.ctrlKey && !event.altKey && !event.metaKey) {
            buffer += event.key;
        }
    };

    onMounted(() => {
        window.addEventListener('keydown', handleKeyDown);
    });

    onUnmounted(() => {
        window.removeEventListener('keydown', handleKeyDown);
    });
}
