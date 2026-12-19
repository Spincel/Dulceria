import Dexie from 'dexie';

/**
 * Base de datos local IndexedDB para operación Offline-First (Vendedores de Zona).
 * Permite consultar catálogo/clientes y registrar pedidos o abonos sin señal de internet.
 */
export const offlineDb = new Dexie('DulceriaOfflineDB');

offlineDb.version(2).stores({
    products: 'id, sku, name, category_id, updated_at',
    customers: 'id, name, zone_id, phone, updated_at',
    zones: 'id, code, name',
    pendingOrders: '++local_id, client_uuid, customer_id, sync_status, created_at',
    pendingPayments: '++local_id, client_uuid, order_uuid, zone_order_id, sync_status, created_at',
    syncMeta: 'key',
});

offlineDb.version(3).stores({
    products: 'id, sku, name, category_id, updated_at',
    customers: 'id, name, zone_id, phone, updated_at',
    zones: 'id, code, name',
    pendingOrders: '++local_id, client_uuid, customer_id, sync_status, created_at',
    pendingPayments: '++local_id, client_uuid, order_uuid, zone_order_id, sync_status, created_at',
    syncMeta: 'key',
    // Etapa 4C: Offline-First Sucursal / POS / Gerente
    branchProducts: 'id, sku, name, category_id, updated_at',
    branchMeta: 'key',
    pendingPosSessions: '++local_id, client_uuid, location_id, sync_status, created_at',
    pendingPosSales: '++local_id, client_uuid, session_uuid, pos_session_id, sync_status, created_at',
    pendingPosClosures: '++local_id, session_uuid, pos_session_id, sync_status, created_at',
    pendingTransferRequests: '++local_id, client_uuid, to_location_id, sync_status, created_at',
});

export function notifyOfflineChanged() {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('dulceria-offline-updated'));
    }
}

export async function getPendingSyncCount() {
    const [orders, payments, sessions, sales, closures, transfers] = await Promise.all([
        offlineDb.pendingOrders.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingPayments.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingPosSessions.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingPosSales.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingPosClosures.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingTransferRequests.where('sync_status').anyOf(['pending', 'error']).count(),
    ]);

    return orders + payments + sessions + sales + closures + transfers;
}

const toPlain = (data) => JSON.parse(JSON.stringify(data));

export async function saveBootstrapSnapshot(payload) {
    const clean = toPlain(payload);
    await offlineDb.transaction('rw', offlineDb.products, offlineDb.customers, offlineDb.zones, offlineDb.syncMeta, async () => {
        if (Array.isArray(clean.products)) {
            await offlineDb.products.clear();
            await offlineDb.products.bulkPut(clean.products);
        }
        if (Array.isArray(clean.customers)) {
            await offlineDb.customers.clear();
            await offlineDb.customers.bulkPut(clean.customers);
        }
        if (Array.isArray(clean.zones)) {
            await offlineDb.zones.clear();
            await offlineDb.zones.bulkPut(clean.zones);
        }
        await offlineDb.syncMeta.put({
            key: 'last_bootstrap',
            value: clean.synced_at || new Date().toISOString(),
            warehouse_id: clean.warehouse_id || null,
            warehouse_name: clean.warehouse_name || 'Almacén General',
        });
    });
}

export async function loadOfflineSnapshot() {
    const [products, customers, zones, meta, pendingOrders, pendingPayments] = await Promise.all([
        offlineDb.products.toArray(),
        offlineDb.customers.toArray(),
        offlineDb.zones.toArray(),
        offlineDb.syncMeta.get('last_bootstrap'),
        offlineDb.pendingOrders.orderBy('local_id').reverse().toArray(),
        offlineDb.pendingPayments.orderBy('local_id').reverse().toArray(),
    ]);

    return {
        products,
        customers,
        zones,
        lastSyncedAt: meta?.value || null,
        warehouseId: meta?.warehouse_id || null,
        pendingOrders,
        pendingPayments,
    };
}

export async function queueOfflineOrder(orderPayload) {
    const record = {
        ...toPlain(orderPayload),
        sync_status: 'pending',
        error_message: null,
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingOrders.add(record);
    notifyOfflineChanged();
    return record;
}

export async function queueOfflinePayment(paymentPayload) {
    const record = {
        ...toPlain(paymentPayload),
        sync_status: 'pending',
        error_message: null,
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingPayments.add(record);
    notifyOfflineChanged();
    return record;
}

export async function syncAllPending() {
    const pendingOrders = await offlineDb.pendingOrders.where('sync_status').anyOf(['pending', 'error']).toArray();
    const pendingPayments = await offlineDb.pendingPayments.where('sync_status').anyOf(['pending', 'error']).toArray();

    if (!pendingOrders.length && !pendingPayments.length) {
        return { syncedCount: 0, warnings: [], orders: [] };
    }

    const res = await fetch('/api/zona/sync', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
        },
        body: JSON.stringify({
            orders: pendingOrders.map((o) => ({
                client_uuid: o.client_uuid,
                customer_id: o.customer_id,
                warehouse_location_id: o.warehouse_location_id,
                seller_assigned_zone_id: o.seller_assigned_zone_id || null,
                is_cross_zone: Boolean(o.is_cross_zone),
                cross_zone_reason: o.cross_zone_reason || null,
                payment_terms: o.payment_terms,
                initial_payment: o.initial_payment || 0,
                payment_method: o.payment_method || 'cash',
                payment_uuid: o.payment_uuid || null,
                ordered_at: o.ordered_at,
                notes: o.notes,
                items: o.items,
            })),
            payments: pendingPayments.map((p) => ({
                client_uuid: p.client_uuid,
                zone_order_id: p.zone_order_id || null,
                order_uuid: p.order_uuid || null,
                amount: p.amount,
                method: p.method,
                reference: p.reference,
                paid_at: p.paid_at,
            })),
        }),
    });

    const data = await res.json();
    if (!res.ok) {
        throw new Error(data.message || 'No se pudo sincronizar la cola offline.');
    }

    const syncedOrderSet = new Set(data.synced_order_uuids || []);
    const syncedPaymentSet = new Set(data.synced_payment_uuids || []);

    await offlineDb.transaction('rw', offlineDb.pendingOrders, offlineDb.pendingPayments, async () => {
        for (const o of pendingOrders) {
            if (syncedOrderSet.has(o.client_uuid)) {
                await offlineDb.pendingOrders.delete(o.local_id);
            }
        }
        for (const p of pendingPayments) {
            if (syncedPaymentSet.has(p.client_uuid)) {
                await offlineDb.pendingPayments.delete(p.local_id);
            }
        }
    });

    notifyOfflineChanged();

    return {
        syncedCount: syncedOrderSet.size + syncedPaymentSet.size,
        warnings: data.warnings || [],
        orders: data.orders || [],
    };
}

// ---------- Etapa 4C: Sucursal / POS / Gerente Offline-First ----------

export async function saveBranchBootstrap(payload) {
    const clean = toPlain(payload);
    await offlineDb.transaction('rw', offlineDb.branchProducts, offlineDb.branchMeta, async () => {
        if (Array.isArray(clean.products)) {
            await offlineDb.branchProducts.clear();
            await offlineDb.branchProducts.bulkPut(clean.products);
        }
        await offlineDb.branchMeta.put({
            key: 'snapshot',
            synced_at: clean.synced_at || new Date().toISOString(),
            location: clean.location || null,
            terminals: clean.terminals || [],
            customers: clean.customers || [],
            incoming_transfers: clean.incoming_transfers || [],
            user: clean.user || null,
            user_open_sessions: clean.user_open_sessions || [],
        });
    });
    notifyOfflineChanged();
}

export async function loadBranchSnapshot() {
    const [products, meta, pendingSessions, pendingSales, pendingClosures, pendingTransfers] = await Promise.all([
        offlineDb.branchProducts.toArray(),
        offlineDb.branchMeta.get('snapshot'),
        offlineDb.pendingPosSessions.orderBy('local_id').toArray(),
        offlineDb.pendingPosSales.orderBy('local_id').reverse().toArray(),
        offlineDb.pendingPosClosures.orderBy('local_id').toArray(),
        offlineDb.pendingTransferRequests.orderBy('local_id').reverse().toArray(),
    ]);

    return {
        products,
        syncedAt: meta?.synced_at || null,
        location: meta?.location || null,
        terminals: meta?.terminals || [],
        customers: meta?.customers || [],
        incomingTransfers: meta?.incoming_transfers || [],
        user: meta?.user || null,
        userOpenSessions: meta?.user_open_sessions || [],
        pendingSessions,
        pendingSales,
        pendingClosures,
        pendingTransfers,
    };
}

export async function getLastBranchSyncTime() {
    const meta = await offlineDb.branchMeta.get('snapshot');
    return meta?.synced_at || null;
}

export async function verifyOfflinePinLocally(pin) {
    const meta = await offlineDb.branchMeta.get('snapshot');
    const user = meta?.user;
    if (!user?.offline_pin_salt || !user?.offline_pin_verifier || typeof crypto === 'undefined' || !crypto.subtle) {
        return false;
    }
    const enc = new TextEncoder();
    const buf = await crypto.subtle.digest('SHA-256', enc.encode(`${user.offline_pin_salt}:${String(pin).trim()}`));
    const hex = Array.from(new Uint8Array(buf))
        .map((b) => b.toString(16).padStart(2, '0'))
        .join('');
    return hex === user.offline_pin_verifier;
}

export async function queueOfflinePosSession(payload) {
    const record = {
        ...toPlain(payload),
        sync_status: 'pending',
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingPosSessions.add(record);
    notifyOfflineChanged();
    return record;
}

export async function queueOfflinePosSale(payload) {
    const record = {
        ...toPlain(payload),
        sync_status: 'pending',
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingPosSales.add(record);
    notifyOfflineChanged();
    return record;
}

export async function queueOfflinePosClosure(payload) {
    const record = {
        ...toPlain(payload),
        sync_status: 'pending',
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingPosClosures.add(record);
    notifyOfflineChanged();
    return record;
}

export async function queueOfflineTransferRequest(payload) {
    const record = {
        ...toPlain(payload),
        sync_status: 'pending',
        created_at: new Date().toISOString(),
    };
    await offlineDb.pendingTransferRequests.add(record);
    notifyOfflineChanged();
    return record;
}

export async function syncBranchPending(posTerminalId = null) {
    const [sessions, sales, closures, transfers] = await Promise.all([
        offlineDb.pendingPosSessions.where('sync_status').anyOf(['pending', 'error']).toArray(),
        offlineDb.pendingPosSales.where('sync_status').anyOf(['pending', 'error']).toArray(),
        offlineDb.pendingPosClosures.where('sync_status').anyOf(['pending', 'error']).toArray(),
        offlineDb.pendingTransferRequests.where('sync_status').anyOf(['pending', 'error']).toArray(),
    ]);

    if (!sessions.length && !sales.length && !closures.length && !transfers.length) {
        return { syncedCount: 0, discrepancies: [], warnings: [] };
    }

    const res = await fetch('/api/branch/sync', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
        },
        body: JSON.stringify({
            pos_terminal_id: posTerminalId,
            sessions,
            sales,
            closures,
            transfer_requests: transfers,
        }),
    });

    const data = await res.json();
    if (!res.ok) {
        throw new Error(data.message || 'No se pudo sincronizar la cola de sucursal.');
    }

    const sSet = new Set(data.synced_session_uuids || []);
    const saleSet = new Set(data.synced_sale_uuids || []);
    const cSet = new Set(data.synced_closure_refs || []);
    const tSet = new Set(data.synced_transfer_uuids || []);

    await offlineDb.transaction(
        'rw',
        offlineDb.pendingPosSessions,
        offlineDb.pendingPosSales,
        offlineDb.pendingPosClosures,
        offlineDb.pendingTransferRequests,
        async () => {
            for (const s of sessions) {
                if (sSet.has(s.client_uuid)) await offlineDb.pendingPosSessions.delete(s.local_id);
            }
            for (const sale of sales) {
                if (saleSet.has(sale.client_uuid)) await offlineDb.pendingPosSales.delete(sale.local_id);
            }
            for (const c of closures) {
                const ref = c.session_uuid || String(c.pos_session_id || '');
                if (cSet.has(ref)) await offlineDb.pendingPosClosures.delete(c.local_id);
            }
            for (const t of transfers) {
                if (tSet.has(t.client_uuid)) await offlineDb.pendingTransferRequests.delete(t.local_id);
            }
        }
    );

    notifyOfflineChanged();

    return {
        syncedCount: sSet.size + saleSet.size + cSet.size + tSet.size,
        discrepancies: data.discrepancies || [],
        warnings: data.warnings || [],
    };
}
