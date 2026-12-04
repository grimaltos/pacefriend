<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatLapTime } from '../../Utils/formatters';

const props = defineProps({
    initialState: Object,
});

const live = ref(props.initialState || { session: null });
let timer = null;

async function refreshState() {
    try {
        const resp = await fetch('/live/state', { headers: { Accept: 'application/json' } });
        if (resp.ok) {
            live.value = await resp.json();
        }
    } catch {
        // Ignore transient network hiccups during polling
    }
}

onMounted(() => {
    timer = setInterval(refreshState, 4000);
});

onUnmounted(() => {
    if (timer) clearInterval(timer);
});

function tempBadgeColor(t) {
    if (!t) return 'text-zinc-400 border-zinc-800 bg-zinc-950';
    if (t >= 98) return 'text-rose-300 border-rose-500/40 bg-rose-500/10';
    if (t >= 74) return 'text-emerald-300 border-emerald-500/35 bg-emerald-500/10';
    return 'text-sky-300 border-sky-500/35 bg-sky-500/10';
}
</script>

<template>
    <Head title="Muro en Vivo · PaceFriend" />
    <AppLayout>
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
            <div>
                <div class="flex items-center gap-2 text-xs uppercase tracking-widest font-semibold mb-1">
                    <span :class="live.session?.is_live ? 'text-emerald-400' : 'text-zinc-400'">
                        {{ live.session?.is_live ? '● Telemetría en Vivo (refresco 4s)' : 'Última Tanda Registrada' }}
                    </span>
                </div>
                <h1 class="text-2xl sm:text-3xl font-bold text-white">
                    {{ live.session ? `${live.session.track_name} · ${live.session.car_name}` : 'Muro de Boxes en Espera' }}
                </h1>
            </div>
            <Link v-if="live.session" :href="`/sessions/${live.session.id}`" class="px-4 py-2 rounded-xl bg-zinc-900 border border-zinc-800 hover:border-zinc-700 text-xs font-semibold text-zinc-200">
                Ver Análisis Completo →
            </Link>
        </div>

        <div v-if="!live.session" class="rounded-2xl bg-zinc-900 border border-zinc-800 p-12 text-center text-sm text-zinc-400">
            Inicia iRacing con <code class="text-emerald-300">pacefriend-client.exe</code> abierto para ver tus tiempos, reparto de frenada, degradación y temperaturas I/M/O en tiempo real en este monitor.
        </div>

        <template v-else>
            <!-- Giant Cockpit Timing & Conditions Strip -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                    <div class="text-xs text-zinc-400">Mejor Vuelta Limpia</div>
                    <div class="text-3xl font-mono font-bold text-emerald-400 mt-1">{{ formatLapTime(live.session.best_lap_time_ms) }}</div>
                    <div class="text-[11px] text-zinc-500 mt-1">{{ live.session.clean_laps_count }}/{{ live.session.laps_count }} limpias</div>
                </div>
                <div class="rounded-2xl bg-zinc-900 border border-violet-500/30 p-5">
                    <div class="text-xs text-violet-300">Vuelta Óptima</div>
                    <div class="text-3xl font-mono font-bold text-violet-300 mt-1">{{ formatLapTime(live.session.optimal_lap_time_ms) }}</div>
                    <div class="text-[11px] text-zinc-500 mt-1" v-if="live.session.reference_lap_ms">Ref: {{ formatLapTime(live.session.reference_lap_ms) }}</div>
                </div>
                <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                    <div class="text-xs text-zinc-400">Asfalto / Superficie</div>
                    <div class="text-3xl font-mono font-bold text-amber-300 mt-1">{{ live.session.avg_track_temp_c }} °C</div>
                    <div class="text-[11px] text-zinc-400 mt-1">Aire {{ live.session.avg_air_temp_c }} °C · {{ live.session.is_wet ? 'Mojado' : 'Seco' }}</div>
                </div>
                <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                    <div class="text-xs text-zinc-400">Estado del Ingeniero</div>
                    <div class="text-lg font-bold text-white mt-1.5">
                        {{ live.session.setup_mode ? '🔧 Modo Setup Activo' : (live.session.focus_turn_name ? `Foco: ${live.session.focus_turn_name}` : 'Vigilancia Activa') }}
                    </div>
                    <div v-if="live.session.degradation" class="text-[11px] text-zinc-400 mt-1">
                        Degradación: +{{ (live.session.degradation.drop_per_lap_ms / 1000).toFixed(2) }} s/vta
                    </div>
                </div>
            </div>

            <div class="grid lg:grid-cols-2 gap-6 mb-6">
                <!-- Live CarSetup & Steering Controls -->
                <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6">
                    <h2 class="text-sm font-semibold uppercase tracking-wider text-zinc-300 mb-4">Setup &amp; Controles de Volante</h2>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm">
                        <div class="rounded-xl bg-zinc-950 border border-zinc-800 p-3">
                            <div class="text-[11px] text-zinc-500">Brake Bias</div>
                            <div class="font-mono font-bold text-white text-lg">{{ live.session.setup?.brake_bias_pct ? `${live.session.setup.brake_bias_pct}%` : '—' }}</div>
                        </div>
                        <div class="rounded-xl bg-zinc-950 border border-zinc-800 p-3">
                            <div class="text-[11px] text-zinc-500">ABS / TC</div>
                            <div class="font-mono font-bold text-white text-lg">
                                {{ live.session.setup?.abs_level ?? '—' }} / {{ live.session.setup?.tc_level ?? '—' }}
                            </div>
                        </div>
                        <div class="rounded-xl bg-zinc-950 border border-zinc-800 p-3">
                            <div class="text-[11px] text-zinc-500">Ala / Punta</div>
                            <div class="font-mono font-bold text-white text-sm mt-1">
                                {{ live.session.setup?.wing_setting || '—' }}
                                <span v-if="live.session.setup?.max_speed_kmh" class="text-emerald-400"> · {{ live.session.setup.max_speed_kmh }} km/h</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 12-band I/M/O Tyre Pyrometer Heatmap -->
                <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6">
                    <h2 class="text-sm font-semibold uppercase tracking-wider text-zinc-300 mb-4">Pirómetro I / M / O (Última Parada)</h2>
                    <div v-if="Object.keys(live.session.tyre_imo || {}).length" class="grid grid-cols-2 gap-3 text-xs font-mono">
                        <div v-for="w in ['lf', 'rf', 'lr', 'rr']" :key="w" class="rounded-xl bg-zinc-950 border border-zinc-800 p-3">
                            <div class="text-[10px] uppercase text-zinc-500 mb-1.5 font-sans font-semibold">{{ w.toUpperCase() }}</div>
                            <div v-if="live.session.tyre_imo[w]" class="grid grid-cols-3 gap-1.5 text-center">
                                <span :class="tempBadgeColor(live.session.tyre_imo[w].inner)" class="py-1 rounded border">{{ live.session.tyre_imo[w].inner }}°</span>
                                <span :class="tempBadgeColor(live.session.tyre_imo[w].middle)" class="py-1 rounded border">{{ live.session.tyre_imo[w].middle }}°</span>
                                <span :class="tempBadgeColor(live.session.tyre_imo[w].outer)" class="py-1 rounded border">{{ live.session.tyre_imo[w].outer }}°</span>
                            </div>
                            <div v-else class="text-zinc-600">—</div>
                        </div>
                    </div>
                    <p v-else class="text-xs text-zinc-500">
                        Para en boxes o sal al garaje en iRacing para desbloquear las 12 temperaturas I/M/O de tus ruedas.
                    </p>
                </div>
            </div>

            <!-- Recent Laps Strip -->
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 overflow-hidden">
                <div class="px-6 py-3.5 border-b border-zinc-800 text-sm font-semibold text-white">Últimas Vueltas de la Tanda</div>
                <div class="divide-y divide-zinc-800/80">
                    <div v-for="lap in live.session.recent_laps" :key="lap.id" class="px-6 py-3 flex items-center justify-between text-xs">
                        <div class="flex items-center gap-3">
                            <span class="font-mono text-zinc-400">Vta {{ lap.lap_number }}</span>
                            <span :class="lap.is_clean ? 'text-emerald-400' : 'text-rose-400'" class="font-semibold">
                                {{ lap.is_clean ? 'Limpia' : 'Incidente' }}
                            </span>
                        </div>
                        <div class="flex items-center gap-5 font-mono">
                            <span v-if="lap.fuel_level_l" class="text-zinc-400">{{ lap.fuel_level_l }} L</span>
                            <span class="text-sm font-bold text-white">{{ formatLapTime(lap.lap_time_ms) }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </AppLayout>
</template>
