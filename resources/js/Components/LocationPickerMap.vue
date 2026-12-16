<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Crosshair, Loader2, MapPin } from 'lucide-vue-next';

const props = defineProps({
    latitude: { type: Number, default: null },
    longitude: { type: Number, default: null },
    address: { type: String, default: '' },
    warehouse: { type: Object, default: null },
    height: { type: String, default: '240px' },
});

const emit = defineEmits(['update:latitude', 'update:longitude', 'update:address']);

const mapEl = ref(null);
const statusText = ref('');
const searching = ref(false);
const suggestions = ref([]);
const showSuggestions = ref(false);
const suppressNextSearch = ref(false);

let map = null;
let customerMarker = null;
let warehouseMarker = null;
let searchTimer = null;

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
        map.setView([nLat, nLng], Math.max(map.getZoom(), 16));
    }
};

const initMap = () => {
    if (!mapEl.value || map) return;

    map = L.map(mapEl.value, {
        center: [defaultLat(), defaultLng()],
        zoom: props.latitude && props.longitude ? 16 : 13,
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
        showSuggestions.value = false;
        statusText.value = `Ubicación fijada (${lat}, ${lng}). Arrastra el pin para afinar la puerta.`;
    });
};

const fetchAddressSuggestions = async (query) => {
    const clean = (query || '').trim();
    if (clean.length < 4 || !navigator.onLine) {
        suggestions.value = [];
        showSuggestions.value = false;
        return;
    }

    searching.value = true;
    try {
        const url = `https://nominatim.openstreetmap.org/search?format=json&addressdetails=1&countrycodes=mx&limit=6&q=${encodeURIComponent(clean)}`;
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        const rows = await res.json();
        suggestions.value = Array.isArray(rows) ? rows : [];
        showSuggestions.value = suggestions.value.length > 0;
    } catch {
        suggestions.value = [];
    } finally {
        searching.value = false;
    }
};

const selectSuggestion = (item) => {
    const lat = Number(Number(item.lat).toFixed(7));
    const lng = Number(Number(item.lon).toFixed(7));
    suppressNextSearch.value = true;
    emit('update:address', item.display_name);
    emit('update:latitude', lat);
    emit('update:longitude', lng);
    placeCustomerMarker(lat, lng, true);
    suggestions.value = [];
    showSuggestions.value = false;
    statusText.value = 'Lugar seleccionado en el mapa. Arrastra el pin morado si deseas afinar la puerta.';
};

const useMyGps = () => {
    if (!navigator.geolocation) {
        statusText.value = 'Este navegador no soporta GPS.';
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
            statusText.value = 'Sin permiso de GPS. Da clic directo en el mapa para fijar el punto.';
        },
        { enableHighAccuracy: true, timeout: 8000 }
    );
};

watch(
    () => props.address,
    (newVal) => {
        if (suppressNextSearch.value) {
            suppressNextSearch.value = false;
            return;
        }
        clearTimeout(searchTimer);
        if (!newVal || newVal.trim().length < 4) {
            suggestions.value = [];
            showSuggestions.value = false;
            return;
        }
        searchTimer = setTimeout(() => {
            fetchAddressSuggestions(newVal);
        }, 380);
    }
);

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
    clearTimeout(searchTimer);
    if (map) {
        map.remove();
        map = null;
        customerMarker = null;
        warehouseMarker = null;
    }
});
</script>

<template>
    <div class="space-y-2 relative">
        <!-- Sugerencias automáticas tipo Google Maps mientras se escribe la dirección -->
        <div v-if="searching" class="flex items-center gap-1.5 text-[11px] text-violet-700 font-medium">
            <Loader2 class="h-3 w-3 animate-spin" />
            Buscando lugares que coincidan...
        </div>

        <div
            v-if="showSuggestions && suggestions.length"
            class="rounded-xl border border-violet-200 bg-white shadow-lg divide-y divide-slate-100 max-h-48 overflow-y-auto z-20"
        >
            <button
                v-for="item in suggestions"
                :key="item.place_id"
                type="button"
                class="w-full text-left px-3 py-2 text-xs hover:bg-violet-50 flex items-start gap-2 transition"
                @click="selectSuggestion(item)"
            >
                <MapPin class="h-3.5 w-3.5 text-violet-600 shrink-0 mt-0.5" />
                <span class="text-slate-700 leading-snug">{{ item.display_name }}</span>
            </button>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-[11px] font-semibold text-slate-600 flex items-center gap-1">
                <MapPin class="h-3.5 w-3.5 text-violet-600" />
                Escribe la dirección arriba o haz clic / arrastra el pin en el mapa
            </span>
            <button
                type="button"
                class="inline-flex items-center gap-1 rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-semibold text-sky-700 hover:bg-sky-100"
                @click="useMyGps"
            >
                <Crosshair class="h-3 w-3" />
                Mi GPS
            </button>
        </div>

        <div
            ref="mapEl"
            :style="{ height: props.height }"
            class="w-full rounded-xl border border-slate-300 overflow-hidden bg-slate-100 z-0"
        />

        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
            <span>{{ statusText || 'El mapa sugiere lugares automáticamente al escribir la calle.' }}</span>
            <span v-if="props.latitude && props.longitude" class="font-mono text-slate-700 font-semibold">
                {{ Number(props.latitude).toFixed(5) }}, {{ Number(props.longitude).toFixed(5) }}
            </span>
        </div>
    </div>
</template>
