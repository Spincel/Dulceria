<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { FolderTree, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    categories: Array,
});

const createForm = useForm({
    name: '',
});

const editingId = ref(null);
const editForm = useForm({
    name: '',
    is_active: true,
});

const submitCreate = () => {
    createForm.post('/categories', {
        onSuccess: () => createForm.reset(),
    });
};

const startEdit = (cat) => {
    editingId.value = cat.id;
    editForm.name = cat.name;
    editForm.is_active = cat.is_active;
};

const submitEdit = (id) => {
    editForm.put(`/categories/${id}`, {
        onSuccess: () => {
            editingId.value = null;
        },
    });
};

const deleteCategory = (id) => {
    router.delete(`/categories/${id}`, { preserveScroll: true });
};
</script>

<template>
    <Head title="Categorías del Catálogo" />

    <AppLayout>
        <template #header>
            <div>
                <h1 class="text-lg font-bold text-slate-900">Categorías de Productos</h1>
                <p class="text-xs text-slate-500">Organiza tus dulces, botanas, chocolates y piñatas</p>
            </div>
        </template>

        <div class="grid gap-6 lg:grid-cols-3">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-4 h-fit">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Plus class="h-4 w-4 text-violet-600" />
                    Nueva Categoría
                </h2>
                <form class="space-y-3" @submit.prevent="submitCreate">
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nombre</label>
                        <input
                            v-model="createForm.name"
                            type="text"
                            required
                            placeholder="Ej. Chocolates Importados"
                            class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm"
                        />
                    </div>
                    <button
                        type="submit"
                        :disabled="createForm.processing"
                        class="w-full rounded-xl bg-violet-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-violet-700"
                    >
                        Guardar Categoría
                    </button>
                </form>
            </section>

            <section class="lg:col-span-2 rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
                <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <FolderTree class="h-4 w-4 text-slate-600" />
                    Listado de Categorías ({{ props.categories.length }})
                </h2>

                <div class="divide-y divide-slate-100">
                    <div
                        v-for="cat in props.categories"
                        :key="cat.id"
                        class="py-3 flex flex-wrap items-center justify-between gap-3"
                    >
                        <div v-if="editingId === cat.id" class="flex flex-1 flex-wrap items-center gap-2">
                            <input
                                v-model="editForm.name"
                                type="text"
                                class="flex-1 min-w-[180px] rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
                            />
                            <label class="inline-flex items-center gap-1.5 text-xs text-slate-700">
                                <input v-model="editForm.is_active" type="checkbox" class="rounded border-slate-300" />
                                Activa
                            </label>
                            <button
                                type="button"
                                class="rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white"
                                @click="submitEdit(cat.id)"
                            >
                                Guardar
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                @click="editingId = null"
                            >
                                Cancelar
                            </button>
                        </div>

                        <template v-else>
                            <div>
                                <p class="text-sm font-semibold text-slate-900">
                                    {{ cat.name }}
                                    <span
                                        v-if="!cat.is_active"
                                        class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-500"
                                    >
                                        Inactiva
                                    </span>
                                </p>
                                <p class="text-xs text-slate-500">{{ cat.products_count }} productos asociados</p>
                            </div>

                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                    @click="startEdit(cat)"
                                >
                                    <Pencil class="h-3.5 w-3.5" /> Editar
                                </button>
                                <button
                                    v-if="cat.products_count === 0"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2.5 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50"
                                    @click="deleteCategory(cat.id)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" /> Eliminar
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
