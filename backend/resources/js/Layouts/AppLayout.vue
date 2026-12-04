<script setup>
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';

const page = usePage();
const user = computed(() => page.props.auth?.user);
const flash = computed(() => page.props.flash || {});
const currentUrl = computed(() => page.url || '');
const mobileOpen = ref(false);

const clientOnline = computed(() => {
    if (!user.value?.last_client_seen_at) return false;
    if (user.value?.client_state === 'offline') return false;
    const diffMin = (Date.now() - new Date(user.value.last_client_seen_at).getTime()) / 60000;
    return diffMin <= 2.5;
});

const inSession = computed(() => clientOnline.value && user.value?.client_state === 'in_session');

const clientBadgeText = computed(() => {
    if (!clientOnline.value) return 'Cliente desconectado';
    if (inSession.value) {
        return user.value?.client_track ? `En pista · ${user.value.client_track}` : 'Cliente en Pista';
    }
    return 'Cliente activo (esperando iRacing)';
});

const navItems = [
    { href: '/dashboard', label: 'Panel', match: '/dashboard' },
    { href: '/live', label: 'Muro en Vivo', match: '/live', liveDot: true },
    { href: '/sessions', label: 'Sesiones & PRO', match: '/sessions' },
    { href: '/references', label: 'Referencias', match: '/references' },
    { href: '/tracks', label: 'Circuitos', match: '/tracks' },
    { href: '/settings', label: 'Ajustes & App', match: '/settings' },
    { href: '/help', label: 'Guía', match: '/help' },
];

function isActive(prefix) {
    return currentUrl.value.startsWith(prefix);
}

function logout() {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-screen bg-zinc-950 text-zinc-100 flex flex-col">
        <header class="border-b border-zinc-800/80 bg-zinc-900/75 backdrop-blur sticky top-0 z-30">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
                <div class="flex items-center gap-6">
                    <Link :href="user ? '/dashboard' : '/help'" class="flex items-center gap-2.5 shrink-0">
                        <span class="w-2.5 h-7 rounded-sm bg-emerald-500 inline-block shadow-sm shadow-emerald-500/40"></span>
                        <span class="font-bold tracking-tight text-lg text-white">PACE<span class="text-emerald-400">FRIEND</span></span>
                    </Link>

                    <nav v-if="user" class="hidden lg:flex items-center gap-1 text-sm font-medium">
                        <Link
                            v-for="item in navItems"
                            :key="item.href"
                            :href="item.href"
                            class="px-3 py-1.5 rounded-lg transition inline-flex items-center gap-1.5"
                            :class="isActive(item.match)
                                ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30 font-semibold'
                                : 'text-zinc-300 hover:text-white hover:bg-zinc-800/70 border border-transparent'"
                        >
                            <span
                                v-if="item.liveDot"
                                class="w-1.5 h-1.5 rounded-full"
                                :class="inSession ? 'bg-emerald-400 animate-pulse' : 'bg-zinc-600'"
                            ></span>
                            <span>{{ item.label }}</span>
                        </Link>
                    </nav>
                </div>

                <div class="flex items-center gap-3 text-sm">
                    <template v-if="user">
                        <div class="hidden sm:flex items-center gap-2 px-3 py-1 rounded-full border border-zinc-800 bg-zinc-900 text-xs">
                            <span :class="clientOnline ? (inSession ? 'bg-emerald-400 animate-pulse' : 'bg-amber-400') : 'bg-zinc-600'" class="w-2 h-2 rounded-full"></span>
                            <span class="text-zinc-300 max-w-[200px] truncate">{{ clientBadgeText }}</span>
                        </div>

                        <div class="text-right hidden xl:block">
                            <div class="text-xs text-zinc-400">Radio: <span class="text-emerald-400 font-semibold">{{ user.effective_callsign }}</span></div>
                            <div class="text-[11px] text-zinc-500">{{ user.email }}</div>
                        </div>

                        <button @click="logout" class="hidden sm:inline-block px-3 py-1.5 rounded-lg border border-zinc-800 text-zinc-400 hover:text-white hover:border-zinc-700 text-xs cursor-pointer">
                            Salir
                        </button>

                        <button
                            type="button"
                            @click="mobileOpen = !mobileOpen"
                            class="lg:hidden p-2 rounded-lg border border-zinc-800 text-zinc-300 hover:text-white hover:bg-zinc-800 cursor-pointer"
                            aria-label="Abrir menú"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path v-if="!mobileOpen" stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                                <path v-else stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </template>
                    <template v-else>
                        <Link href="/login" class="px-3.5 py-1.5 rounded-lg border border-zinc-800 text-zinc-300 hover:text-white hover:border-zinc-700 text-xs font-medium">
                            Iniciar Sesión
                        </Link>
                        <Link href="/register" class="px-4 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-zinc-950 text-xs font-bold transition">
                            Crear Cuenta Gratis
                        </Link>
                    </template>
                </div>
            </div>

            <!-- Mobile / Tablet Cockpit Drawer -->
            <div v-if="mobileOpen" class="lg:hidden border-t border-zinc-800 bg-zinc-900 px-4 py-3 space-y-1.5">
                <Link
                    v-for="item in navItems"
                    :key="item.href"
                    :href="item.href"
                    @click="mobileOpen = false"
                    class="block px-3 py-2 rounded-lg text-sm font-medium transition"
                    :class="isActive(item.match)
                        ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30'
                        : 'text-zinc-300 hover:bg-zinc-800'"
                >
                    {{ item.label }}
                </Link>
                <div class="pt-2 border-t border-zinc-800 flex items-center justify-between text-xs text-zinc-400">
                    <span>{{ clientBadgeText }}</span>
                    <button @click="logout" class="text-rose-400 hover:underline cursor-pointer">Salir</button>
                </div>
            </div>
        </header>

        <main class="max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex-1">
            <div v-if="flash.success" class="mb-6 rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200">
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="mb-6 rounded-xl border border-rose-500/40 bg-rose-500/10 px-4 py-3 text-sm text-rose-200">
                {{ flash.error }}
            </div>

            <slot />
        </main>
    </div>
</template>
