<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Crosshair, MapPin, Search } from 'lucide-vue-next';

const props = defineProps({
    latitude: { type: Number, default: null },
    longitude: { type: Number, default: null },
    address: { type: String, default: '' },
    warehouse: { type: Object, default: null },
    height: { type: String, default: '250px' },
});

const emit = defineEmits(['update:latitude', 'update:longitude', 'address-found']);

const mapEl = ref(null);
const statusText = ref('');
const searching = ref(false);

let map = null;
let customerMarker = null;
let warehouseMarker = null;

const defaultLat = () => Number(props.latitude || props.warehouse?.latitude || 20.66682);
const defaultLng = () => Number(props.longitude || props.warehouse?.longitude || -103.3502);

const createPinIcon = (bgColor, label = '') =>
    L.divIcon({
        className: 'dulceria-map-pin',
        html: `<div style="display:flex;flex-direction:column;align-items:center;transform:translate(-50%,-100%);">
            ${label ? `<span style="background:#0f172a;color:#fff;font-size:10px;font-weight:700;padding:2px 6px;border-radius:6px;white-space:nowrap;margin-bottom:3px;box-shadow:0 2px 6px rgba(0,0,0,.25);">${label}</span>` : ''}
            <div style="width:26px;height:26px;border-radius:9999px;background:${bgColor};border:3px solid #fff;box-shadow:0 3px 8px rgba(0,0,0,.35);"></div>
        </div>`,
        iconSize: [26, 26],
        iconAnchor: [0, 0],
    });

const placeCustomerMarker = (lat, lng, center = true) => {
    if (!map) return;
    const nLat = Number(Number(lat).toFixed(7));
    const nLng = Number(Number(lng).toFixed(7));

    if (!customerMarker) {
        customerMarker = L.marker([nLat, nLng], {
            draggable: true,
            icon: createPinIcon('#7c3aed', 'Cliente'),
        }).addTo(map);

        customerMarker.on('dragend', () => {
            const pos = customerMarker.getLatLng();
            const dLat = Number(pos.lat.toFixed(7));
            const dLng = Number(pos.lng.toFixed(7));
            emit('update:latitude', dLat);
            emit('update:longitude', dLng);
            statusText.value = `Pin ajustado manualmente: ${dLat}, ${dLng}`;
        });
    } else {
        customerMarker.setLatLng([nLat, nLng]);
    }

    if (center) {
        map.setView([nLat, nLng], Math.max(map.getZoom(), 15));
    }
};

const initMap = () => {
    if (!mapEl.value || map) return;

    map = L.map(mapEl.value, {
        center: [defaultLat(), defaultLng()],
        zoom: props.latitude && props.longitude ? 15 : 13,
    });

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap',
        maxZoom: 19,
    }).addTo(map);

    if (props.warehouse?.latitude && props.warehouse?.longitude) {
        warehouseMarker = L.marker([props.warehouse.latitude, props.warehouse.longitude], {
            icon: createPinIcon('#0ea5e9', 'Matriz / Almacén'),
        }).addTo(map);
    }

    if (props.latitude && props.longitude) {
        placeCustomerMarker(props.latitude, props.longitude, true);
    }

    map.on('click', (e) => {
        const lat = Number(e.latlng.lat.toFixed(7));
        const lng = Number(e.latlng.lng.toFixed(7));
        placeCustomerMarker(lat, lng, false);
        emit('update:latitude', lat);
        emit('update:longitude', lng);
        statusText.value = `Ubicación fijada en mapa (${lat}, ${lng}). Puedes arrastrar el pin para mayor precisión.`;
    });
};

const geocodeAddress = async () => {
    const query = (props.address || '').trim();
    if (!query) {
        statusText.value = 'Escribe primero la dirección para buscarla en el mapa.';
        return;
    }
    if (!navigator.onLine) {
        statusText.value = 'Sin internet para buscar calle en el mapa; puedes usar GPS o fijar el pin manualmente.';
        return;
    }

    searching.value = true;
    statusText.value = 'Buscando dirección en el mapa...';
    try {
        const url = `https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(query)}`;
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        const rows = await res.json();
        if (Array.isArray(rows) && rows.length > 0) {
            const lat = Number(Number(rows[0].lat).toFixed(7));
            const lng = Number(Number(rows[0].lon).toFixed(7));
            placeCustomerMarker(lat, lng, true);
            emit('update:latitude', lat);
            emit('update:longitude', lng);
            if (rows[0].display_name) {
                emit('address-found', rows[0].display_name);
            }
            statusText.value = 'Dirección encontrada. Arrastra el pin morado si deseas afinar la puerta exacta.';
        } else {
            statusText.value = 'No se encontró coincidencia exacta; haz clic en el mapa para fijar el punto.';
        }
    } catch {
        statusText.value = 'No se pudo consultar el servicio de mapas; fija el pin con clic en el mapa.';
    } finally {
        searching.value = false;
    }
};

const useMyGps = () => {
    if (!navigator.geolocation) {
        statusText.value = 'Este navegador no soporta geolocalización GPS.';
        return;
    }

    statusText.value = 'Obteniendo ubicación GPS actual...';
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const lat = Number(pos.coords.latitude.toFixed(7));
            const lng = Number(pos.coords.longitude.toFixed(7));
            placeCustomerMarker(lat, lng, true);
            emit('update:latitude', lat);
            emit('update:longitude', lng);
            statusText.value = `Ubicación GPS fijada (${lat}, ${lng}).`;
        },
        () => {
            statusText.value = 'No se obtuvo permiso de GPS. Da clic directo en el mapa para fijar la tienda.';
        },
        { enableHighAccuracy: true, timeout: 8000 }
    );
};

watch(
    () => [props.latitude, props.longitude],
    ([lat, lng]) => {
        if (map && lat && lng) {
            placeCustomerMarker(lat, lng, true);
        }
    }
);

onMounted(() => {
    initMap();
});

onUnmounted(() => {
    if (map) {
        map.remove();
        map = null;
        customerMarker = null;
        warehouseMarker = null;
    }
});
</script>

<template>
    <div class="space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-[11px] font-semibold text-slate-600 flex items-center gap-1">
                <MapPin class="h-3.5 w-3.5 text-violet-600" />
                Haz clic o arrastra el pin para fijar la ubicación exacta
            </span>
            <div class="flex flex-wrap gap-1.5">
                <button
                    type="button"
                    :disabled="searching"
                    class="inline-flex items-center gap-1 rounded-lg border border-violet-200 bg-violet-50 px-2.5 py-1 text-[11px] font-semibold text-violet-700 hover:bg-violet-100 disabled:opacity-60"
                    @click="geocodeAddress"
                >
                    <Search class="h-3 w-3" />
                    {{ searching ? 'Buscando...' : 'Ubicar Dirección' }}
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-semibold text-sky-700 hover:bg-sky-100"
                    @click="useMyGps"
                >
                    <Crosshair class="h-3 w-3" />
                    Mi GPS
                </button>
            </div>
        </div>

        <div
            ref="mapEl"
            :style="{ height: props.height }"
            class="w-full rounded-xl border border-slate-300 overflow-hidden bg-slate-100 z-0"
        />

        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
            <span>{{ statusText || 'Tip: puedes mover el pin morado arrastrándolo sobre la calle exacta.' }}</span>
            <span v-if="props.latitude && props.longitude" class="font-mono text-slate-700 font-semibold">
                {{ Number(props.latitude).toFixed(5) }}, {{ Number(props.longitude).toFixed(5) }}
            </span>
        </div>
    </div>
</template>
