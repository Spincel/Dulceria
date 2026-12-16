<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { Building2, Truck, Users } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    locations: Array,
    suppliers: Array,
    vehicles: Array,
});

const locationForm = useForm({
    code: '',
    name: '',
    type: 'sucursal',
    address: '',
    phone: '',
});

const supplierForm = useForm({
    name: '',
    contact_name: '',
    phone: '',
    email: '',
    rfc: '',
});

const vehicleForm = useForm({
    name: '',
    plate: '',
    brand: '',
    model: '',
    driver_default: '',
});

const submitLocation = () => {
    locationForm.post('/locations', {
        onSuccess: () => locationForm.reset(),
    });
};

const submitSupplier = () => {
    supplierForm.post('/suppliers', {
        onSuccess: () => supplierForm.reset(),
    });
};

const submitVehicle = () => {
    vehicleForm.post('/vehicles', {
        onSuccess: () => vehicleForm.reset(),
    });
};
</script>

<template>
    <Head title="Sucursales, Flotilla y Proveedores" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Sucursales, Flotilla y Proveedores</h1>
                <p class="text-xs text-slate-500">Administra Matriz, Almacén General, Sucursales, Vehículos de reparto y Proveedores</p>
            </div>
        </template>

        <div class="grid gap-6 lg:grid-cols-2">
            <!-- Ubicaciones -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Building2 class="h-4 w-4 text-violet-600" />
                    Ubicaciones Activas
                </h2>
                <div class="divide-y divide-slate-100">
                    <div v-for="loc in props.locations" :key="loc.id" class="py-3 flex items-center justify-between gap-3 text-sm">
                        <div>
                            <p class="font-semibold text-slate-900">
                                <span class="font-mono text-xs bg-slate-100 px-2 py-0.5 rounded mr-1.5">{{ loc.code }}</span>
                                {{ loc.name }}
                            </p>
                            <p class="text-xs text-slate-500">{{ loc.address || 'Sin dirección' }}</p>
                        </div>
                        <span
                            class="rounded-full px-2.5 py-0.5 text-xs font-medium"
                            :class="loc.is_central_warehouse ? 'bg-violet-50 text-violet-700' : 'bg-sky-50 text-sky-700'"
                        >
                            {{ loc.is_central_warehouse ? 'Almacén Central' : 'Punto de Venta' }}
                        </span>
                    </div>
                </div>

                <form class="border-t border-slate-100 pt-4 space-y-3" @submit.prevent="submitLocation">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-slate-500">Agregar Sucursal / Bodega</h3>
                    <div class="grid gap-2 sm:grid-cols-3">
                        <input v-model="locationForm.code" type="text" required placeholder="Código (SUC-SUR)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="locationForm.name" type="text" required placeholder="Nombre (Sucursal Sur)" class="sm:col-span-2 rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <select v-model="locationForm.type" class="rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                            <option value="sucursal">Sucursal</option>
                            <option value="matriz_tienda">Matriz Público</option>
                            <option value="almacen_general">Almacén General</option>
                        </select>
                        <input v-model="locationForm.address" type="text" placeholder="Dirección" class="sm:col-span-2 rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <button type="submit" :disabled="locationForm.processing" class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-800">
                        Guardar Ubicación
                    </button>
                </form>
            </section>

            <!-- Proveedores -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Users class="h-4 w-4 text-emerald-600" />
                    Proveedores
                </h2>
                <div class="divide-y divide-slate-100">
                    <div v-for="sup in props.suppliers" :key="sup.id" class="py-3 flex items-center justify-between text-sm">
                        <div>
                            <p class="font-semibold text-slate-900">{{ sup.name }}</p>
                            <p class="text-xs text-slate-500">{{ sup.contact_name || 'Sin contacto' }} • {{ sup.phone || 'Sin teléfono' }}</p>
                        </div>
                    </div>
                </div>

                <form class="border-t border-slate-100 pt-4 space-y-3" @submit.prevent="submitSupplier">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-slate-500">Agregar Proveedor</h3>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <input v-model="supplierForm.name" type="text" required placeholder="Razón social / Marca" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="supplierForm.contact_name" type="text" placeholder="Contacto" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="supplierForm.phone" type="text" placeholder="Teléfono" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="supplierForm.rfc" type="text" placeholder="RFC" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <button type="submit" :disabled="supplierForm.processing" class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-800">
                        Guardar Proveedor
                    </button>
                </form>
            </section>

            <!-- Flotilla de Vehículos (compartida con Traspasos y Entregas de Zona) -->
            <section class="lg:col-span-2 rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Truck class="h-4 w-4 text-amber-600" />
                    Flotilla de Vehículos (Placas, Modelo y Chofer)
                </h2>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="v in props.vehicles" :key="v.id" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs space-y-1">
                        <div class="flex items-center justify-between">
                            <strong class="text-slate-900 text-sm">{{ v.name }}</strong>
                            <span class="rounded bg-white px-2 py-0.5 font-mono font-bold text-violet-700 ring-1 ring-slate-200">{{ v.plate }}</span>
                        </div>
                        <p class="text-slate-600">{{ v.brand }} {{ v.model }}</p>
                        <p class="text-slate-500">Chofer habitual: <strong>{{ v.driver_default || 'No asignado' }}</strong></p>
                    </div>
                </div>

                <form class="border-t border-slate-100 pt-4 space-y-3" @submit.prevent="submitVehicle">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-slate-500">Registrar Nuevo Vehículo</h3>
                    <div class="grid gap-2 sm:grid-cols-5">
                        <input v-model="vehicleForm.name" type="text" required placeholder="Nombre (Camioneta #3)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="vehicleForm.plate" type="text" required placeholder="Placas (JAL-1234)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs font-mono" />
                        <input v-model="vehicleForm.brand" type="text" placeholder="Marca (Nissan)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="vehicleForm.model" type="text" placeholder="Modelo (NP300 2024)" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        <input v-model="vehicleForm.driver_default" type="text" placeholder="Chofer habitual" class="rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                    </div>
                    <button type="submit" :disabled="vehicleForm.processing" class="rounded-xl bg-violet-600 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-700">
                        Guardar Vehículo
                    </button>
                </form>
            </section>
        </div>
    </AppLayout>
</template>
