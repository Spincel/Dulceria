/**
 * Adaptador desacoplado de impresión térmica y control de cajón de dinero (RJ11 / ESC-POS).
 *
 * Hoy: utiliza `window.print()` (navegador / PWA).
 * Futuro Windows: al instalar un agente local (ej. QZ Tray / puente ESC/POS / Tauri),
 * basta configurar `localAgentUrl` para imprimir silenciosamente y disparar el pulso
 * del cajón ÚNICAMENTE cuando `shouldOpenDrawer === true` (efectivo o mixto con efectivo).
 */

export function shouldOpenDrawerForSale(sale) {
    if (!sale) return false;
    if (typeof sale.should_open_drawer === 'boolean') return sale.should_open_drawer;
    return Number(sale.cash_amount || 0) > 0;
}

export async function dispatchTicketAndDrawer(sale, { localAgentUrl = null, onBrowserFallback = null } = {}) {
    const openDrawer = shouldOpenDrawerForSale(sale);

    if (localAgentUrl) {
        try {
            const res = await fetch(localAgentUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'print_ticket',
                    open_drawer: openDrawer,
                    sale,
                }),
            });
            if (res.ok) {
                return { mode: 'local_agent', openedDrawer: openDrawer };
            }
        } catch {
            // Si el puente local no responde, caer al modo navegador sin bloquear la venta
        }
    }

    if (typeof onBrowserFallback === 'function') {
        onBrowserFallback(sale, { openDrawer });
    }

    return { mode: 'browser', openedDrawer: false, requestedDrawer: openDrawer };
}

export function buildWhatsappTicketText(sale) {
    if (!sale) return '';
    const money = (v) =>
        new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(v || 0));

    const lines = [
        `*DULCERÍA ERP — Ticket ${sale.folio}*`,
        `Fecha: ${sale.sold_at || '-'}`,
        `Sucursal: ${sale.location_name || '-'}`,
        `Cliente: ${sale.customer_name || 'Público en General'}`,
        '----------------------',
    ];

    for (const item of sale.items || []) {
        lines.push(`${item.quantity}x ${item.product_name} (${item.presentation_name}) — ${money(item.subtotal)}`);
    }

    lines.push('----------------------');
    lines.push(`*TOTAL: ${money(sale.total_amount)}*`);
    if (Number(sale.cash_amount) > 0) lines.push(`Efectivo: ${money(sale.cash_amount)}`);
    if (Number(sale.card_amount) > 0) lines.push(`Tarjeta: ${money(sale.card_amount)}`);
    if (Number(sale.transfer_amount) > 0) {
        const status = sale.payment_verification_status === 'pending_verification' ? ' (Por verificar)' : ' (Verificada)';
        lines.push(`Transferencia: ${money(sale.transfer_amount)}${status}`);
    }
    if (Number(sale.change_amount) > 0) lines.push(`Cambio: ${money(sale.change_amount)}`);
    lines.push('¡Gracias por su compra!');

    return lines.join('\n');
}
