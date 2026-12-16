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

export function notifyOfflineChanged() {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('dulceria-offline-updated'));
    }
}

export async function getPendingSyncCount() {
    const [orders, payments] = await Promise.all([
        offlineDb.pendingOrders.where('sync_status').anyOf(['pending', 'error']).count(),
        offlineDb.pendingPayments.where('sync_status').anyOf(['pending', 'error']).count(),
    ]);

    return orders + payments;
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
