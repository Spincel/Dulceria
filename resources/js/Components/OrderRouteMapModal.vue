<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import {
    AlertTriangle,
    Crosshair,
    ExternalLink,
    MapPin,
    Navigation,
    Phone,
    Truck,
    User,
    X,
} from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    order: { type: Object, default: null },
    orders: { type: Array, default: () => [] },
    warehouse: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const mapEl = ref(null);
const routeInfo = ref('');
const currentGps = ref(null);
const gpsBusy = ref(false);

let map = null;
let layerGroup = null;

const originCoords = computed(() => {
    if (currentGps.value) {
        return {
            lat: currentGps.value.lat,
            lng: currentGps.value.lng,
            label: 'Tu ubicación actual (GPS)',
        };
    }
    const lat = props.order?.warehouse_latitude || props.warehouse?.latitude || 20.66682;
    const lng = props.order?.warehouse_longitude || props.warehouse?.longitude || -103.3502;
    return {
        lat: Number(lat),
        lng: Number(lng),
        label: props.order?.warehouse_name || props.warehouse?.name || 'Almacén General (Matriz)',
    };
});

const targetOrders = computed(() => {
    if (props.order) return [props.order];
    return (props.orders || []).filter((o) => o.customer_latitude && o.customer_longitude);
});

const createPinIcon = (bgColor, text) =>
    L.divIcon({
        className: 'dulceria-route-pin',
        html: `<div style="display:flex;flex-direction:column;align-items:center;transform:translate(-50%,-100%);">
            <span style="background:#0f172a;color:#fff;font-size:10px;font-weight:700;padding:2px 6px;border-radius:6px;white-space:nowrap;margin-bottom:3px;box-shadow:0 2px 6px rgba(0,0,0,.25);">${text}</span>
            <div style="width:22px;height:22px;border-radius:9999px;background:${bgColor};border:3px solid #fff;box-shadow:0 3px 8px rgba(0,0,0,.35);"></div>
        </div>`,
        iconSize: [22, 22],
        iconAnchor: [0, 0],
    });

const haversineKm = (lat1, lon1, lat2, lon2) => {
    const R = 6371;
    const dLat = ((lat2 - lat1) * Math.PI) / 180;
    const dLon = ((lon2 - lon1) * Math.PI) / 180;
    const a =
        Math.sin(dLat / 2) * Math.sin(dLat / 2) +
        Math.cos((lat1 * Math.PI) / 180) *
            Math.cos((lat2 * Math.PI) / 180) *
            Math.sin(dLon / 2) *
            Math.sin(dLon / 2);
    return R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
};

const drawMap = async () => {
    if (!props.open || !mapEl.value) return;

    if (!map) {
        map = L.map(mapEl.value, {
            center: [originCoords.value.lat, originCoords.value.lng],
            zoom: 13,
        });
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; OpenStreetMap',
            maxZoom: 19,
        }).addTo(map);
        layerGroup = L.layerGroup().addTo(map);
    }

    layerGroup.clearLayers();
    routeInfo.value = '';
    const bounds = [];

    // Marcador origen (Almacén o GPS actual)
    const oMarker = L.marker([originCoords.value.lat, originCoords.value.lng], {
        icon: createPinIcon(currentGps.value ? '#0284c7' : '#7c3aed', originCoords.value.label),
    }).addTo(layerGroup);
    oMarker.bindPopup(`<strong>${originCoords.value.label}</strong>`);
    bounds.push([originCoords.value.lat, originCoords.value.lng]);

    // Marcadores de clientes/pedidos
    const stopsWithCoords = targetOrders.value.filter(
        (o) => o.customer_latitude && o.customer_longitude
    );

    stopsWithCoords.forEach((ord, idx) => {
        const lat = Number(ord.customer_latitude);
        const lng = Number(ord.customer_longitude);
        const color = ord.is_cross_zone ? '#d97706' : '#059669';
        const label = props.order ? ord.customer_name : `${idx + 1}. ${ord.customer_name}`;
        const m = L.marker([lat, lng], {
            icon: createPinIcon(color, label),
        }).addTo(layerGroup);
        m.bindPopup(
            `<div style="font-size:12px;">
                <strong>${ord.customer_name}</strong><br/>
                <span>${ord.folio} • ${ord.zone_name || 'Sin zona'}</span><br/>
                <span>${ord.customer_address || 'Sin dirección'}</span>
            </div>`
        );
        bounds.push([lat, lng]);
    });

    // Trazar ruta para pedido único
    if (props.order && props.order.customer_latitude && props.order.customer_longitude) {
        const dLat = Number(props.order.customer_latitude);
        const dLng = Number(props.order.customer_longitude);
        const straightKm = haversineKm(originCoords.value.lat, originCoords.value.lng, dLat, dLng);

        let routed = false;
        if (navigator.onLine) {
            try {
                const url = `https://router.project-osrm.org/route/v1/driving/${originCoords.value.lng},${originCoords.value.lat};${dLng},${dLat}?overview=full&geometries=geojson`;
                const res = await fetch(url);
                if (res.ok) {
                    const data = await res.json();
                    const route = data.routes?.[0];
                    if (route?.geometry?.coordinates?.length) {
                        const latLngs = route.geometry.coordinates.map(([lng, lat]) => [lat, lng]);
                        L.polyline(latLngs, { color: '#7c3aed', weight: 5, opacity: 0.85 }).addTo(layerGroup);
                        const km = (route.distance / 1000).toFixed(1);
                        const min = Math.max(1, Math.round(route.duration / 60));
                        routeInfo.value = `Ruta sugerida por calles: ${km} km • aprox. ${min} min desde ${originCoords.value.label}.`;
                        routed = true;
                    }
                }
            } catch {
                // Fallback línea directa si OSRM no responde
            }
        }

        if (!routed) {
            L.polyline(
                [
                    [originCoords.value.lat, originCoords.value.lng],
                    [dLat, dLng],
                ],
                { color: '#7c3aed', weight: 3.5, dashArray: '8, 8' }
            ).addTo(layerGroup);
            routeInfo.value = `Distancia aproximada en línea recta: ${straightKm.toFixed(1)} km.`;
        }
    } else if (stopsWithCoords.length > 0) {
        // Multi-parada para almacén / chofer
        const coords = [
            [originCoords.value.lat, originCoords.value.lng],
            ...stopsWithCoords.map((o) => [Number(o.customer_latitude), Number(o.customer_longitude)]),
        ];
        L.polyline(coords, { color: '#0284c7', weight: 3, dashArray: '6, 8' }).addTo(layerGroup);
        routeInfo.value = `Mostrando ${stopsWithCoords.length} parada(s) geolocalizada(s) desde ${originCoords.value.label}.`;
    } else {
        routeInfo.value = 'Este cliente aún no tiene pin guardado en mapa. Edítalo en Clientes y Zonas para fijar su ubicación.';
    }

    if (bounds.length > 1) {
        map.fitBounds(bounds, { padding: [45, 45], maxZoom: 15 });
    } else if (bounds.length === 1) {
        map.setView(bounds[0], 14);
    }

    setTimeout(() => map?.invalidateSize(), 150);
};

const useLivePosition = () => {
    if (!navigator.geolocation) return;
    gpsBusy.value = true;
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            currentGps.value = {
                lat: pos.coords.latitude,
                lng: pos.coords.longitude,
            };
            gpsBusy.value = false;
            drawMap();
        },
        () => {
            gpsBusy.value = false;
        },
        { enableHighAccuracy: true, timeout: 8000 }
    );
};

const googleMapsUrl = computed(() => {
    const o = props.order;
    if (!o) return '#';
    if (o.customer_latitude && o.customer_longitude) {
        return `https://www.google.com/maps/dir/?api=1&destination=${o.customer_latitude},${o.customer_longitude}`;
    }
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(o.customer_address || o.customer_name || '')}`;
});

const wazeUrl = computed(() => {
    const o = props.order;
    if (!o || !o.customer_latitude || !o.customer_longitude) return null;
    return `https://waze.com/ul?ll=${o.customer_latitude},${o.customer_longitude}&navigate=yes`;
});

watch(
    () => [props.open, props.order?.id, props.orders?.length],
    async ([isOpen]) => {
        if (isOpen) {
            await nextTick();
            await drawMap();
        } else if (map) {
            map.remove();
            map = null;
            layerGroup = null;
            currentGps.value = null;
        }
    }
);

onUnmounted(() => {
    if (map) {
        map.remove();
        map = null;
    }
});
</script>

<template>
    <div v-if="props.open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/65 p-3 sm:p-4">
        <div class="w-full max-w-3xl rounded-2xl bg-white shadow-2xl overflow-hidden flex flex-col max-h-[92vh]">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-3.5 bg-slate-50">
                <div>
                    <h3 class="text-sm sm:text-base font-bold text-slate-900 flex items-center gap-2">
                        <Navigation class="h-4 w-4 text-violet-600" />
                        {{ props.order ? `Ubicación y Ruta — ${props.order.folio}` : 'Mapa General de Rutas y Paradas' }}
                    </h3>
                    <p class="text-[11px] text-slate-500">
                        Visualiza por dónde está el cliente y la ruta desde Almacén o tu posición GPS
                    </p>
                </div>
                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-200 hover:text-slate-700" @click="emit('close')">
                    <X class="h-5 w-5" />
                </button>
            </div>

            <div class="p-4 sm:p-5 space-y-3 overflow-y-auto">
                <!-- Tarjeta info si es un pedido específico -->
                <div v-if="props.order" class="rounded-xl border border-slate-200 bg-slate-50 p-3.5 space-y-2 text-xs">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <p class="text-sm font-bold text-slate-900">{{ props.order.customer_name }}</p>
                            <p class="text-slate-600 flex flex-wrap items-center gap-2 mt-0.5">
                                <span v-if="props.order.customer_contact" class="inline-flex items-center gap-1">
                                    <User class="h-3.5 w-3.5 text-slate-400" /> {{ props.order.customer_contact }}
                                </span>
                                <a
                                    v-if="props.order.customer_phone"
                                    :href="`tel:${props.order.customer_phone}`"
                                    class="inline-flex items-center gap-1 text-violet-700 font-semibold hover:underline"
                                >
                                    <Phone class="h-3.5 w-3.5" /> {{ props.order.customer_phone }}
                                </a>
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="rounded-full bg-slate-200 px-2.5 py-0.5 text-[11px] font-semibold text-slate-800">
                                {{ props.order.zone_name || 'Sin zona' }}
                            </span>
                            <span
                                v-if="props.order.is_cross_zone"
                                class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-800"
                            >
                                <AlertTriangle class="h-3 w-3" />
                                Otra Zona {{ props.order.cross_zone_reason ? `(${props.order.cross_zone_reason})` : '' }}
                            </span>
                        </div>
                    </div>

                    <p class="text-slate-700 flex items-start gap-1.5">
                        <MapPin class="h-3.5 w-3.5 text-violet-600 shrink-0 mt-0.5" />
                        <span>{{ props.order.customer_address || 'Sin dirección capturada' }}</span>
                    </p>

                    <div v-if="props.order.vehicle_snapshot || props.order.driver_name || props.order.notes" class="flex flex-wrap gap-3 text-[11px] text-slate-600 pt-1 border-t border-slate-200">
                        <span v-if="props.order.vehicle_snapshot" class="inline-flex items-center gap-1">
                            <Truck class="h-3.5 w-3.5 text-violet-600" /> {{ props.order.vehicle_snapshot }} ({{ props.order.driver_name || 'Sin chofer' }})
                        </span>
                        <span v-if="props.order.notes" class="text-amber-800 font-medium">
                            Nota ruta: {{ props.order.notes }}
                        </span>
                    </div>
                </div>

                <!-- Controles del mapa -->
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs font-medium text-slate-700">{{ routeInfo || 'Cargando mapa...' }}</p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            :disabled="gpsBusy"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-sky-200 bg-sky-50 px-3 py-1.5 text-xs font-semibold text-sky-800 hover:bg-sky-100"
                            @click="useLivePosition"
                        >
                            <Crosshair class="h-3.5 w-3.5" />
                            {{ gpsBusy ? 'Ubicando...' : 'Salir desde mi GPS actual' }}
                        </button>

                        <a
                            v-if="props.order"
                            :href="googleMapsUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
                        >
                            <ExternalLink class="h-3.5 w-3.5" /> Google Maps
                        </a>

                        <a
                            v-if="wazeUrl"
                            :href="wazeUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700"
                        >
                            <Navigation class="h-3.5 w-3.5" /> Waze
                        </a>
                    </div>
                </div>

                <div ref="mapEl" class="w-full h-80 sm:h-96 rounded-xl border border-slate-300 bg-slate-100 z-0" />
            </div>
        </div>
    </div>
</template>
