<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../Layouts/AppLayout.vue';
import { formatLapTime } from '../Utils/formatters';

defineProps({
    stats: Object,
    driverDna: Object,
    recentSessions: Array,
});

const user = computed(() => usePage().props.auth?.user);

const habitLabels = {
    early_braking: 'Frenada conservadora',
    overdriving_entry: 'Pasada de frenada',
    abs_abuse: 'Saturación de ABS',
    narrow_entry: 'Entrada cerrada',
    early_apex: 'Vértice temprano',
    missed_apex: 'Vértice perdido',
    understeer_scrub: 'Subviraje en apoyo',
    late_throttle: 'Retraso en el gas',
    overslow_apex: 'Freno excesivo en vértice',
    pinched_exit: 'Salida cerrada',
};
</script>

<template>
    <Head title="Panel de Piloto" />
    <AppLayout>
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-8">
            <div>
                <p class="text-xs uppercase tracking-widest text-emerald-400 font-semibold mb-1">Ingeniero de Pista &amp; Carrera</p>
                <h1 class="text-2xl sm:text-3xl font-bold text-white">Hola, {{ user?.effective_callsign }}</h1>
                <p class="text-sm text-zinc-400 mt-1">Telemetría en directo, estrategia de carrera y memoria adaptativa de piloto.</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <Link href="/live" class="px-4 py-2 rounded-xl bg-zinc-900 border border-emerald-500/40 hover:bg-emerald-500/10 text-sm font-semibold text-emerald-300 transition">
                    ● Abrir Muro en Vivo
                </Link>
                <Link href="/references" class="px-4 py-2 rounded-xl bg-zinc-900 border border-zinc-800 hover:border-zinc-700 text-sm font-medium text-zinc-200 transition">
                    + Referencias
                </Link>
                <Link href="/settings" class="px-4 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 text-sm font-semibold transition">
                    Ajustes &amp; App
                </Link>
            </div>
        </div>

        <!-- Top KPI Cards -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <div class="text-xs text-zinc-400">Sesiones Registradas</div>
                <div class="text-3xl font-bold text-white mt-1">{{ stats.total_sessions }}</div>
            </div>
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <div class="text-xs text-zinc-400">Vueltas Limpias Analizadas</div>
                <div class="text-3xl font-bold text-emerald-400 mt-1">{{ stats.clean_laps }}</div>
            </div>
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <div class="text-xs text-zinc-400">Referencias (Propias / Pool)</div>
                <div class="text-3xl font-bold text-white mt-1">{{ stats.my_references }} <span class="text-base font-normal text-zinc-500">/ {{ stats.global_references }}</span></div>
            </div>
            <div class="rounded-2xl bg-zinc-900 border border-emerald-500/25 p-5">
                <div class="text-xs text-emerald-300 font-medium">ADN del Piloto</div>
                <div class="text-3xl font-bold text-white mt-1">{{ driverDna?.laps_analyzed || 0 }} <span class="text-sm font-normal text-zinc-400">vueltas</span></div>
                <div class="text-[11px] text-zinc-400 mt-0.5">{{ driverDna?.combos_learned || 0 }} consumos · {{ driverDna?.setups_saved || 0 }} setups</div>
            </div>
        </div>

        <!-- Adaptive Driver DNA & Garage 61 Quick Strip -->
        <div class="rounded-2xl bg-zinc-900/80 border border-zinc-800 p-5 mb-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="space-y-1.5">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-semibold uppercase tracking-wider text-emerald-400">Memoria del Ingeniero</span>
                    <span v-if="driverDna?.g61_connected" class="text-[11px] px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                        Garage 61 Conectado
                    </span>
                </div>
                <div v-if="Object.keys(driverDna?.top_habits || {}).length" class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="text-zinc-400">Focos recurrentes detectados:</span>
                    <span
                        v-for="(count, issue) in driverDna.top_habits"
                        :key="issue"
                        class="px-2.5 py-0.5 rounded-full bg-zinc-950 border border-zinc-800 text-zinc-200"
                    >
                        {{ habitLabels[issue] || issue }} <span class="text-emerald-400 font-mono">×{{ count }}</span>
                    </span>
                </div>
                <p v-else class="text-xs text-zinc-400">
                    Tu ingeniero irá aprendiendo tus consumos reales, setups óptimos por temperatura y hábitos de frenada en cuanto ruedes.
                </p>
            </div>
            <Link href="/settings" class="text-xs font-semibold text-emerald-400 hover:underline shrink-0">
                Sincronizar historial G61 →
            </Link>
        </div>

        <!-- Recent Sessions -->
        <div class="rounded-2xl bg-zinc-900 border border-zinc-800 overflow-hidden">
            <div class="px-6 py-4 border-b border-zinc-800 flex items-center justify-between">
                <h2 class="font-semibold text-white">Últimas Sesiones en Pista</h2>
                <Link href="/sessions" class="text-xs text-emerald-400 hover:underline">Ver todas →</Link>
            </div>

            <div v-if="!recentSessions.length" class="p-10 text-center text-sm text-zinc-400">
                Aún no hay sesiones registradas. Descarga <code class="text-zinc-200">pacefriend-client.exe</code> en <Link href="/settings" class="text-emerald-400 underline">Ajustes &amp; App</Link> y entra a pista en iRacing.
            </div>

            <div v-else class="divide-y divide-zinc-800/80">
                <Link v-for="s in recentSessions" :key="s.id" :href="`/sessions/${s.id}`" class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-zinc-800/40 transition block">
                    <div>
                        <div class="font-semibold text-white">{{ s.track?.name }} <span class="text-zinc-500 font-normal">· {{ s.car_name }}</span></div>
                        <div class="text-xs text-zinc-400 mt-0.5">
                            {{ s.clean_laps_count }}/{{ s.laps_count }} vueltas limpias · Asfalto {{ s.avg_track_temp_c }} °C
                            <span v-if="s.active_reference_lap" class="text-zinc-500"> · Ref: {{ s.active_reference_lap.track_temp_c }} °C</span>
                        </div>
                    </div>
                    <div class="flex items-center gap-4">
                        <div class="text-right">
                            <div class="text-xs text-zinc-500">Mejor limpia</div>
                            <div class="font-mono text-sm font-semibold text-emerald-400">{{ formatLapTime(s.best_lap_time_ms) }}</div>
                            <div v-if="s.optimal_lap_time_ms" class="font-mono text-[11px] text-violet-300">
                                Óptima: {{ formatLapTime(s.optimal_lap_time_ms) }}
                            </div>
                        </div>
                        <span v-if="s.report" class="px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-xs font-medium">
                            Informe PRO Listo
                        </span>
                        <span v-else class="px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 text-xs">
                            Ver sesión →
                        </span>
                    </div>
                </Link>
            </div>
        </div>
    </AppLayout>
</template>
