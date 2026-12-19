<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { Boxes, KeyRound, Lock, Mail, ShieldCheck, WifiOff } from 'lucide-vue-next';

const props = defineProps({
    demoAccounts: { type: Array, default: () => [] },
});

const form = useForm({
    email: '',
    password: '',
    remember: true,
});

const fillDemo = (acc) => {
    form.email = acc.email;
    form.password = acc.password;
};

const submit = () => {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Iniciar Sesión" />

    <div class="min-h-screen bg-slate-950 flex items-center justify-center p-4">
        <div class="w-full max-w-md space-y-5">
            <div class="text-center space-y-2">
                <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-violet-600 text-white shadow-lg shadow-violet-900/40">
                    <Boxes class="h-7 w-7" />
                </div>
                <h1 class="text-2xl font-bold text-white tracking-tight">Dulcería ERP</h1>
                <p class="text-xs text-slate-400">
                    Matriz • Sucursales • Punto de Venta • Vendedores de Zona
                </p>
            </div>

            <form
                class="rounded-2xl bg-white p-6 shadow-2xl space-y-4"
                @submit.prevent="submit"
            >
                <div class="flex items-center gap-2 text-slate-900 border-b border-slate-100 pb-3">
                    <ShieldCheck class="h-5 w-5 text-violet-600" />
                    <h2 class="text-sm font-bold">Acceso al Sistema</h2>
                </div>

                <div class="space-y-1.5">
                    <label class="text-xs font-semibold text-slate-700">Correo electrónico</label>
                    <div class="relative">
                        <Mail class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="form.email"
                            type="email"
                            required
                            autofocus
                            autocomplete="username"
                            placeholder="usuario@dulceria.local"
                            class="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2.5 text-sm focus:border-violet-600 focus:ring-2 focus:ring-violet-100 outline-none"
                        />
                    </div>
                    <p v-if="form.errors.email" class="text-xs text-rose-600 font-medium">{{ form.errors.email }}</p>
                </div>

                <div class="space-y-1.5">
                    <label class="text-xs font-semibold text-slate-700">Contraseña</label>
                    <div class="relative">
                        <Lock class="h-4 w-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                        <input
                            v-model="form.password"
                            type="password"
                            required
                            autocomplete="current-password"
                            placeholder="••••••••"
                            class="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2.5 text-sm focus:border-violet-600 focus:ring-2 focus:ring-violet-100 outline-none"
                        />
                    </div>
                </div>

                <label class="flex items-center gap-2 text-xs text-slate-600 cursor-pointer">
                    <input v-model="form.remember" type="checkbox" class="rounded border-slate-300 text-violet-600" />
                    Mantener sesión iniciada en este equipo
                </label>

                <button
                    type="submit"
                    :disabled="form.processing"
                    class="w-full rounded-xl bg-violet-600 hover:bg-violet-700 disabled:opacity-60 text-white font-semibold py-2.5 text-sm transition shadow-sm"
                >
                    {{ form.processing ? 'Verificando...' : 'Entrar' }}
                </button>

                <div class="rounded-xl bg-slate-50 border border-slate-200 px-3 py-2.5 flex items-start gap-2 text-[11px] text-slate-600">
                    <WifiOff class="h-4 w-4 text-amber-600 shrink-0 mt-0.5" />
                    <span>
                        Una vez iniciada sesión con internet, tu equipo guarda tu perfil y <strong>PIN offline</strong> para abrir caja o consultar aunque al día siguiente no haya red.
                    </span>
                </div>
            </form>

            <div v-if="props.demoAccounts.length" class="rounded-2xl bg-slate-900/80 border border-slate-800 p-4 space-y-2.5">
                <p class="text-[11px] font-semibold text-slate-300 flex items-center gap-1.5">
                    <KeyRound class="h-3.5 w-3.5 text-violet-400" />
                    Cuentas de prueba (entorno local)
                </p>
                <div class="grid grid-cols-2 gap-2">
                    <button
                        v-for="acc in props.demoAccounts"
                        :key="acc.email"
                        type="button"
                        class="text-left rounded-xl bg-slate-800 hover:bg-slate-700 border border-slate-700 px-3 py-2 transition"
                        @click="fillDemo(acc)"
                    >
                        <p class="text-[11px] font-semibold text-white truncate">{{ acc.label }}</p>
                        <p class="text-[10px] text-slate-400 truncate">{{ acc.email }}</p>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
