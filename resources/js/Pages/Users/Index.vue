<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { Building2, KeyRound, MapPin, Pencil, Plus, Shield, UserCheck, UserX, X } from 'lucide-vue-next';

const props = defineProps({
    users: { type: Array, default: () => [] },
    roles: { type: Array, default: () => [] },
    locations: { type: Array, default: () => [] },
    zones: { type: Array, default: () => [] },
});

const modalOpen = ref(false);
const editingUser = ref(null);

const form = useForm({
    name: '',
    email: '',
    password: '',
    role: 'cajero',
    location_id: '',
    assigned_zone_id: '',
    offline_pin: '',
    is_active: true,
});

const openCreate = () => {
    editingUser.value = null;
    form.reset();
    form.role = 'cajero';
    form.is_active = true;
    modalOpen.value = true;
};

const openEdit = (u) => {
    editingUser.value = u;
    form.clearErrors();
    form.name = u.name;
    form.email = u.email;
    form.password = '';
    form.role = u.role;
    form.location_id = u.location_id || '';
    form.assigned_zone_id = u.assigned_zone_id || '';
    form.offline_pin = '';
    form.is_active = Boolean(u.is_active);
    modalOpen.value = true;
};

const submit = () => {
    if (editingUser.value) {
        form.put(`/users/${editingUser.value.id}`, {
            onSuccess: () => {
                modalOpen.value = false;
            },
        });
    } else {
        form.post('/users', {
            onSuccess: () => {
                modalOpen.value = false;
            },
        });
    }
};

const roleBadgeClass = (role) => {
    if (role === 'admin') return 'bg-slate-900 text-white';
    if (role === 'gerente_general') return 'bg-violet-100 text-violet-800';
    if (role === 'estadisticas_pedidos' || role === 'compras') return 'bg-amber-100 text-amber-800';
    if (role === 'gerente_sucursal') return 'bg-indigo-100 text-indigo-800';
    if (role === 'cajero') return 'bg-emerald-100 text-emerald-800';
    if (role === 'vendedor_zona') return 'bg-sky-100 text-sky-800';
    return 'bg-slate-100 text-slate-700';
};
</script>

<template>
    <Head title="Usuarios y Roles" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-base sm:text-lg font-bold text-slate-900">Usuarios, Roles y Sucursales</h1>
                <p class="text-xs text-slate-500">Asigna rol, sucursal, zona y PIN de desbloqueo offline</p>
            </div>
        </template>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="text-xs text-slate-600">
                Total registrados: <strong class="text-slate-900">{{ props.users.length }}</strong>
            </div>
            <button
                type="button"
                class="inline-flex items-center gap-2 rounded-xl bg-violet-600 hover:bg-violet-700 px-4 py-2 text-xs font-semibold text-white shadow-sm transition"
                @click="openCreate"
            >
                <Plus class="h-4 w-4" />
                Nuevo Usuario
            </button>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-sm">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 uppercase tracking-wider text-[10px]">
                        <tr>
                            <th class="px-4 py-3">Usuario</th>
                            <th class="px-4 py-3">Rol</th>
                            <th class="px-4 py-3">Sucursal / Almacén</th>
                            <th class="px-4 py-3">Zona</th>
                            <th class="px-4 py-3">PIN Offline</th>
                            <th class="px-4 py-3">Estatus</th>
                            <th class="px-4 py-3">Último acceso</th>
                            <th class="px-4 py-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="u in props.users" :key="u.id" class="hover:bg-slate-50/70">
                            <td class="px-4 py-3">
                                <p class="font-semibold text-slate-900">{{ u.name }}</p>
                                <p class="text-[11px] text-slate-500">{{ u.email }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold"
                                    :class="roleBadgeClass(u.role)"
                                >
                                    <Shield class="h-3 w-3" />
                                    {{ u.role_label }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-slate-700">
                                <span v-if="u.location_name" class="inline-flex items-center gap-1">
                                    <Building2 class="h-3.5 w-3.5 text-slate-400" />
                                    {{ u.location_name }}
                                </span>
                                <span v-else class="text-slate-400">Todas / Sin asignar</span>
                            </td>
                            <td class="px-4 py-3 text-slate-700">
                                <span v-if="u.assigned_zone_name" class="inline-flex items-center gap-1">
                                    <MapPin class="h-3.5 w-3.5 text-slate-400" />
                                    {{ u.assigned_zone_name }}
                                </span>
                                <span v-else class="text-slate-400">—</span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="u.has_offline_pin ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'"
                                >
                                    <KeyRound class="h-3 w-3" />
                                    {{ u.has_offline_pin ? 'Configurado' : 'Sin PIN' }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="u.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                                >
                                    <UserCheck v-if="u.is_active" class="h-3 w-3" />
                                    <UserX v-else class="h-3 w-3" />
                                    {{ u.is_active ? 'Activo' : 'Inactivo' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-slate-500">{{ u.last_login_at || 'Nunca' }}</td>
                            <td class="px-4 py-3 text-right">
                                <button
                                    v-if="u.can_edit !== false"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50"
                                    @click="openEdit(u)"
                                >
                                    <Pencil class="h-3 w-3" /> Editar
                                </button>
                                <span v-else class="text-[10px] text-slate-400">Protegido</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal Crear / Editar -->
        <div v-if="modalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="w-full max-w-lg rounded-2xl bg-white shadow-2xl overflow-hidden">
                <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5 bg-slate-50">
                    <h2 class="text-sm font-bold text-slate-900">
                        {{ editingUser ? `Editar usuario: ${editingUser.name}` : 'Nuevo Usuario' }}
                    </h2>
                    <button type="button" class="text-slate-400 hover:text-slate-700" @click="modalOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="p-5 space-y-3.5 text-xs" @submit.prevent="submit">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">Nombre completo</label>
                            <input v-model="form.name" type="text" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">Correo</label>
                            <input v-model="form.email" type="email" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">
                                Contraseña {{ editingUser ? '(opcional)' : '*' }}
                            </label>
                            <input v-model="form.password" type="password" :required="!editingUser" placeholder="Mínimo 6 caracteres" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">PIN offline (4–6 dígitos)</label>
                            <input v-model="form.offline_pin" type="text" inputmode="numeric" maxlength="6" placeholder="Ej. 1234" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">Rol</label>
                            <select v-model="form.role" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                                <option v-for="r in props.roles" :key="r.name" :value="r.name">{{ r.label }}</option>
                            </select>
                        </div>
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">Sucursal / Almacén asignado</label>
                            <select v-model="form.location_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                                <option value="">Sin asignar / Global</option>
                                <option v-for="loc in props.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-end">
                        <div class="space-y-1">
                            <label class="font-semibold text-slate-700">Zona comercial (vendedores)</label>
                            <select v-model="form.assigned_zone_id" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs bg-white">
                                <option value="">Ninguna</option>
                                <option v-for="z in props.zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                            </select>
                        </div>
                        <label class="flex items-center gap-2 py-2 font-semibold text-slate-700 cursor-pointer">
                            <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                            Usuario activo
                        </label>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                        <button type="button" class="rounded-xl border border-slate-300 px-4 py-2 font-semibold text-slate-700" @click="modalOpen = false">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="form.processing" class="rounded-xl bg-violet-600 hover:bg-violet-700 px-4 py-2 font-semibold text-white">
                            {{ editingUser ? 'Guardar cambios' : 'Crear usuario' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
