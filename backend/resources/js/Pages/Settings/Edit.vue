<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';

const props = defineProps({
    profile: Object,
    voiceCatalog: Object,
    tokens: Array,
    apiBaseUrl: String,
    clientExeAvailable: Boolean,
});

const page = usePage();
const newPlainToken = computed(() => page.props.flash?.plain_api_token);

const profileForm = useForm({
    name: props.profile.name || '',
    driver_callsign: props.profile.driver_callsign || '',
    callsign_phonetic: props.profile.callsign_phonetic || '',
});

const radioDefaults = props.profile.radio || {};
const radioForm = useForm({
    voice_id: radioDefaults.voice_id || 'es-ES-AlvaroNeural',
    radio_beep: radioDefaults.radio_beep ?? true,
    pit_wall_fx: radioDefaults.pit_wall_fx ?? true,
    finish_callout_mode: radioDefaults.finish_callout_mode || 'full',
    sector_callout_mode: radioDefaults.sector_callout_mode || 'improvements',
    corner_naming_mode: radioDefaults.corner_naming_mode || 'both',
    min_clean_laps: radioDefaults.min_clean_laps || 3,
    fuel_alerts: radioDefaults.fuel_alerts ?? true,
    tyre_temp_alerts: radioDefaults.tyre_temp_alerts ?? true,
    pit_automation_mode: radioDefaults.pit_automation_mode || 'confirm',
    crewchief_coexistence: radioDefaults.crewchief_coexistence ?? true,
    spotter_enabled: radioDefaults.spotter_enabled ?? false,
    spotter_voice_id: radioDefaults.spotter_voice_id || 'es-ES-ElviraNeural',
    groq_api_key: '',
    clear_groq_key: false,
    groq_daily_limit: radioDefaults.groq_daily_limit ?? 0,
});

const g61Form = useForm({
    clear_token: false,
    autopilot_enabled: props.profile.autopilot_enabled ?? true,
    reference_scope: props.profile.reference_scope || 'team_then_public',
    autopilot_mode: props.profile.autopilot_mode || 'progressive',
    autopilot_delta_ms: props.profile.autopilot_delta_ms || 1000,
});

const tokenForm = useForm({
    token_name: 'PC Simulador Windows',
});

const previewLoading = ref(false);
const previewError = ref('');
const groqTestLoading = ref(false);
const groqTestResult = ref(null);
const activeTab = ref('radio');
let activeAudio = null;

async function testGroqConnection() {
    groqTestLoading.value = true;
    groqTestResult.value = null;
    try {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const xsrfCookie = document.cookie.split('; ').find((r) => r.startsWith('XSRF-TOKEN='))?.split('=')[1];
        const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
        if (csrf) headers['X-CSRF-TOKEN'] = csrf;
        else if (xsrfCookie) headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie);

        const resp = await fetch('/settings/radio/test-groq', { method: 'POST', headers });
        const data = await resp.json();
        groqTestResult.value = { ok: Boolean(data.ok), message: data.message };
    } catch (e) {
        groqTestResult.value = { ok: false, message: 'Error de red: ' + e.message };
    } finally {
        groqTestLoading.value = false;
    }
}

function saveProfile() {
    profileForm.put('/settings/profile');
}

function saveRadio() {
    radioForm.put('/settings/radio', {
        onSuccess: () => {
            radioForm.groq_api_key = '';
            radioForm.clear_groq_key = false;
        },
    });
}

async function testRadioPreview() {
    previewLoading.value = true;
    previewError.value = '';
    try {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const xsrfCookie = document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.split('=')[1];

        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
        };
        if (csrf) {
            headers['X-CSRF-TOKEN'] = csrf;
        } else if (xsrfCookie) {
            headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfCookie);
        }

        const resp = await fetch('/settings/radio/preview', {
            method: 'POST',
            headers,
            body: JSON.stringify({
                voice_id: radioForm.voice_id,
                radio_beep: Boolean(radioForm.radio_beep),
                pit_wall_fx: Boolean(radioForm.pit_wall_fx),
            }),
        });

        if (!resp.ok) {
            throw new Error(`HTTP ${resp.status}`);
        }
        const data = await resp.json();
        if (activeAudio) {
            activeAudio.pause();
        }
        activeAudio = new Audio(data.url);
        activeAudio.volume = 0.85;
        await activeAudio.play();
    } catch (e) {
        previewError.value = 'No se pudo reproducir la prueba de radio (' + e.message + ').';
    } finally {
        previewLoading.value = false;
    }
}

const syncingHistory = ref(false);

function syncGarage61History() {
    syncingHistory.value = true;
    router.post('/settings/garage61/sync-history', {}, {
        preserveScroll: true,
        onFinish: () => {
            syncingHistory.value = false;
        },
    });
}

function saveGarage61() {
    g61Form.put('/settings/garage61', {
        onSuccess: () => {
            g61Form.clear_token = false;
        },
    });
}

function generateToken() {
    tokenForm.post('/settings/tokens');
}

function downloadConfigJson(token) {
    const payload = JSON.stringify({
        api_url: props.apiBaseUrl,
        api_token: token,
        volume: 85,
        mute: false,
    }, null, 2);
    const blob = new Blob([payload], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'pacefriend.json';
    a.click();
    URL.revokeObjectURL(url);
}

function revoke(id) {
    router.delete(`/settings/tokens/${id}`);
}
</script>

<template>
    <Head title="Configuración de Piloto & Cliente" />
    <AppLayout>
        <div class="mb-6 flex flex-col sm:flex-row sm:items-end justify-between gap-4">
            <div>
                <p class="text-xs uppercase tracking-widest text-emerald-400 font-semibold mb-1">Personalización de Radio, Garage 61 &amp; Puente Go</p>
                <h1 class="text-2xl sm:text-3xl font-bold text-white">Ajustes de Piloto y Conexión Local</h1>
            </div>

            <div class="inline-flex rounded-xl bg-zinc-900 border border-zinc-800 p-1 text-xs font-semibold">
                <button
                    type="button"
                    @click="activeTab = 'radio'"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer"
                    :class="activeTab === 'radio' ? 'bg-emerald-500 text-zinc-950' : 'text-zinc-300 hover:text-white'"
                >
                    Radio, Carrera &amp; Voz
                </button>
                <button
                    type="button"
                    @click="activeTab = 'garage61'"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer"
                    :class="activeTab === 'garage61' ? 'bg-emerald-500 text-zinc-950' : 'text-zinc-300 hover:text-white'"
                >
                    Garage 61 &amp; ADN
                </button>
                <button
                    type="button"
                    @click="activeTab = 'client'"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer"
                    :class="activeTab === 'client' ? 'bg-emerald-500 text-zinc-950' : 'text-zinc-300 hover:text-white'"
                >
                    App Windows &amp; Tokens
                </button>
            </div>
        </div>

        <!-- TAB 1: Radio, Race Engineer, Groq & Driver Callsign -->
        <div v-show="activeTab === 'radio'">
        <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6 mb-8">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-5 pb-4 border-b border-zinc-800">
                <div>
                    <h2 class="text-lg font-semibold text-white">Radio del Ingeniero, Modo Carrera &amp; Conversación por Voz (PTT)</h2>
                    <p class="text-xs text-zinc-400">
                        Elige voz neural, autonomía sobre tu <em>Black Box</em> y avisos en pista. <strong class="text-emerald-300">El volumen y el botón Push-To-Talk del volante se configuran directamente haciendo clic derecho en <code class="text-emerald-200">pacefriend-client.exe</code>.</strong>
                    </p>
                </div>
                <button
                    type="button"
                    :disabled="previewLoading"
                    @click="testRadioPreview"
                    class="px-4 py-2.5 rounded-xl bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-emerald-300 font-semibold text-xs transition cursor-pointer shrink-0"
                >
                    {{ previewLoading ? 'Sintetizando radio...' : '🔊 Escuchar prueba de radio' }}
                </button>
            </div>

            <p v-if="previewError" class="mb-4 text-xs text-rose-400">{{ previewError }}</p>

            <form @submit.prevent="saveRadio" class="space-y-6">
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Voz del Ingeniero (Edge Neural)</label>
                        <select v-model="radioForm.voice_id" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option v-for="(label, id) in voiceCatalog" :key="id" :value="id">
                                {{ label }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">¿Cómo referirse a las curvas?</label>
                        <select v-model="radioForm.corner_naming_mode" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option value="both">Número + Nombre (“Curva 5, Les Combes”)</option>
                            <option value="number">Solo por Número (“Curva 5 a derechas”)</option>
                            <option value="name">Solo por Nombre (“Les Combes”)</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Acción del Ingeniero en Box (Carrera)</label>
                        <select v-model="radioForm.pit_automation_mode" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option value="confirm">Recomendar y esperar confirmación (Recomendado)</option>
                            <option value="auto">Automático (ajusta ruedas/litros/lluvia y avisa)</option>
                            <option value="manual_voice">Solo cuando yo se lo ordene por voz</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Aviso en parciales (S1, S2...)</label>
                        <select v-model="radioForm.sector_callout_mode" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option value="improvements">Solo mejoras y récords (Recomendado)</option>
                            <option value="full">Cantar cada parcial</option>
                            <option value="off">Silencio entre parciales</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Aviso al cruzar por meta</label>
                        <select v-model="radioForm.finish_callout_mode" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option value="full">Completo (tiempos + refuerzo)</option>
                            <option value="improvements">Solo mejoras y refuerzo</option>
                            <option value="off">Desactivado</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Pasadas limpias antes de aconsejar</label>
                        <select v-model.number="radioForm.min_clean_laps" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option :value="2">2 pasadas limpias (Rápido)</option>
                            <option :value="3">3 pasadas limpias (Recomendado)</option>
                            <option :value="4">4 pasadas limpias</option>
                            <option :value="5">5 pasadas limpias</option>
                        </select>
                    </div>
                </div>

                <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 pt-1">
                    <label class="flex items-start gap-2.5 rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5 cursor-pointer">
                        <input v-model="radioForm.radio_beep" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                        <div class="text-xs">
                            <div class="font-semibold text-zinc-200">Bip de apertura/cierre (PTT)</div>
                            <div class="text-zinc-500 mt-0.5">Doble tono corto antes de hablar y clic al soltar radio.</div>
                        </div>
                    </label>

                    <label class="flex items-start gap-2.5 rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5 cursor-pointer">
                        <input v-model="radioForm.pit_wall_fx" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                        <div class="text-xs">
                            <div class="font-semibold text-zinc-200">Efecto radio muro de boxes</div>
                            <div class="text-zinc-500 mt-0.5">Ecualización de casco y compresión para cortar sobre el motor.</div>
                        </div>
                    </label>

                    <label class="flex items-start gap-2.5 rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5 cursor-pointer">
                        <input v-model="radioForm.fuel_alerts" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                        <div class="text-xs">
                            <div class="font-semibold text-zinc-200">Combustible vs Target y Reserva</div>
                            <div class="text-zinc-500 mt-0.5">Compara peso/gasto frente a la referencia y avisa a 3 y 1 vueltas.</div>
                        </div>
                    </label>

                    <label class="flex items-start gap-2.5 rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5 cursor-pointer">
                        <input v-model="radioForm.tyre_temp_alerts" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                        <div class="text-xs">
                            <div class="font-semibold text-zinc-200">Avisos de Neumáticos</div>
                            <div class="text-zinc-500 mt-0.5">Precaución de goma fría en out-lap y lectura real al parar en boxes.</div>
                        </div>
                    </label>
                </div>

                <div class="grid md:grid-cols-2 gap-4 pt-2 border-t border-zinc-800/80">
                    <div class="rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5 space-y-3">
                        <label class="flex items-start gap-2.5 cursor-pointer">
                            <input v-model="radioForm.crewchief_coexistence" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                            <div class="text-xs">
                                <div class="font-semibold text-zinc-200">Modo Convivencia con CrewChief (Carrera)</div>
                                <div class="text-zinc-500 mt-0.5">Evita repetir tiempos rutinarios si mantienes CrewChief abierto como spotter.</div>
                            </div>
                        </label>

                        <div class="pt-2.5 border-t border-zinc-800/80 space-y-2">
                            <label class="flex items-start gap-2.5 cursor-pointer">
                                <input v-model="radioForm.spotter_enabled" type="checkbox" class="mt-0.5 rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                                <div class="text-xs">
                                    <div class="font-semibold text-emerald-300">Spotter Nativo, Banderas y Limitador (PaceFriend)</div>
                                    <div class="text-zinc-500 mt-0.5">Canta en tiempo real paralelo (izq/der/3 en línea), banderas (verde, amarilla, azul, negra, blanca) y aviso de limitador de boxes para prescindir de CrewChief.</div>
                                </div>
                            </label>
                            <div v-if="radioForm.spotter_enabled" class="pl-6">
                                <label class="block text-[11px] font-medium text-zinc-400 mb-1">Voz del Spotter</label>
                                <select v-model="radioForm.spotter_voice_id" class="w-full rounded-lg bg-zinc-900 border border-zinc-800 px-2.5 py-1.5 text-xs text-white focus:outline-none focus:border-emerald-500">
                                    <option v-for="(label, id) in voiceCatalog" :key="id" :value="id">{{ label }}</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl bg-zinc-950/70 border border-zinc-800 p-3.5">
                        <div class="flex items-center justify-between mb-1">
                            <label class="text-xs font-semibold text-zinc-200">IA Voz Natural PTT — Groq API Gratuita (Whisper + Llama 3.3)</label>
                            <span :class="radioDefaults.groq_configured ? 'text-emerald-400' : 'text-zinc-500'" class="text-[11px] font-medium">
                                {{ radioDefaults.groq_configured ? 'Activa (< 0.4s)' : 'Modo Local Activo' }}
                            </span>
                        </div>
                        <input
                            v-model="radioForm.groq_api_key"
                            type="password"
                            autocomplete="off"
                            :placeholder="radioDefaults.has_user_groq_key ? '•••••••••••• (Clave guardada · escribe para reemplazar)' : 'Opcional: gsk_... (console.groq.com gratis)'"
                            class="w-full rounded-lg bg-zinc-900 border border-zinc-800 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-emerald-500"
                        />
                        <div class="flex items-center justify-between mt-1.5 gap-2">
                            <span class="text-[11px] text-zinc-500">Permite hablarle libremente desde el botón PTT del volante con 0 € de coste.</span>
                            <div class="flex items-center gap-3 shrink-0">
                                <button
                                    v-if="radioDefaults.groq_configured"
                                    type="button"
                                    :disabled="groqTestLoading"
                                    @click="testGroqConnection"
                                    class="text-[11px] text-emerald-400 hover:underline cursor-pointer"
                                >
                                    {{ groqTestLoading ? 'Probando...' : '⚡ Probar Groq' }}
                                </button>
                                <button
                                    v-if="radioDefaults.has_user_groq_key"
                                    type="button"
                                    @click="radioForm.clear_groq_key = true; saveRadio()"
                                    class="text-[11px] text-rose-400 hover:underline cursor-pointer"
                                >
                                    Borrar clave
                                </button>
                            </div>
                        </div>
                        <p v-if="groqTestResult" :class="groqTestResult.ok ? 'text-emerald-400' : 'text-rose-400'" class="text-[11px] mt-1 font-medium">
                            {{ groqTestResult.message }}
                        </p>

                        <div v-if="radioDefaults.groq_configured" class="mt-3 pt-3 border-t border-zinc-800/80 grid grid-cols-1 sm:grid-cols-2 gap-3 text-[11px]">
                            <div class="rounded-lg bg-zinc-900/80 border border-zinc-800 px-3 py-2">
                                <div class="text-zinc-400 font-medium mb-0.5">Consumo hoy ({{ radioDefaults.groq_usage?.date }})</div>
                                <div class="text-zinc-100 font-mono">
                                    {{ radioDefaults.groq_usage?.requests_today ?? 0 }} pet. ·
                                    {{ (radioDefaults.groq_usage?.total_tokens_today ?? 0).toLocaleString('es-ES') }} tok ·
                                    {{ radioDefaults.groq_usage?.stt_seconds_today ?? 0 }}s audio
                                </div>
                                <div v-if="radioDefaults.groq_usage?.ratelimit?.remaining_requests !== undefined" class="text-[10px] text-zinc-500 mt-0.5">
                                    Cuota Groq restante: {{ radioDefaults.groq_usage.ratelimit.remaining_requests }}/{{ radioDefaults.groq_usage.ratelimit.limit_requests ?? '?' }} req
                                    <span v-if="radioDefaults.groq_usage.ratelimit.remaining_tokens !== undefined">
                                        · {{ Number(radioDefaults.groq_usage.ratelimit.remaining_tokens).toLocaleString('es-ES') }} tok
                                    </span>
                                </div>
                            </div>
                            <div class="rounded-lg bg-zinc-900/80 border border-zinc-800 px-3 py-2 flex items-center justify-between gap-2">
                                <div>
                                    <div class="text-zinc-400 font-medium">Límite diario propio</div>
                                    <div class="text-[10px] text-zinc-500">0 = sin límite · al llegar usa modo local</div>
                                </div>
                                <input
                                    v-model.number="radioForm.groq_daily_limit"
                                    type="number"
                                    min="0"
                                    max="5000"
                                    class="w-20 rounded-md bg-zinc-950 border border-zinc-700 px-2 py-1 text-xs text-white text-right font-mono focus:outline-none focus:border-emerald-500"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <button type="submit" :disabled="radioForm.processing" class="px-5 py-2.5 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-semibold text-sm transition cursor-pointer">
                        Guardar Configuración de Radio
                    </button>
                </div>
            </form>
        </div>

        <div class="max-w-2xl mb-8">
            <!-- Driver Callsign & Voice Personalization -->
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6">
                <h2 class="text-lg font-semibold text-white mb-1">Identidad en Radio (Callsign)</h2>
                <p class="text-xs text-zinc-400 mb-5">Tu ingeniero se dirigirá a ti por este nombre tanto en el saludo inicial como en las frenadas y el Informe PRO.</p>

                <form @submit.prevent="saveProfile" class="space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Nombre completo</label>
                        <input v-model="profileForm.name" type="text" required class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500" />
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">¿Cómo te llama el Coach? (Callsign)</label>
                        <input v-model="profileForm.driver_callsign" type="text" placeholder="Ej. Vicent" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500" />
                        <p class="text-[11px] text-zinc-500 mt-1">Ejemplo: <em>“{{ profileForm.driver_callsign || profile.effective_callsign }}, en La Source retrasa diez metros la frenada.”</em></p>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">Guía fonética para voz IA (opcional)</label>
                        <input v-model="profileForm.callsign_phonetic" type="text" placeholder="Solo si usas un apodo extranjero o siglas" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-emerald-500" />
                    </div>

                    <button type="submit" :disabled="profileForm.processing" class="px-5 py-2.5 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-semibold text-sm transition cursor-pointer">
                        Guardar Identidad
                    </button>
                </form>
            </div>
        </div>
        </div>

        <!-- TAB 2: Garage 61 OAuth2 + Progressive Autopilot + Driver DNA -->
        <div v-show="activeTab === 'garage61'" class="max-w-3xl mb-8">
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6">
                <div class="flex items-center justify-between mb-1">
                    <h2 class="text-lg font-semibold text-white">Garage 61 &amp; Autopilot Progresivo</h2>
                    <span :class="profile.garage61_connected ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' : 'bg-zinc-800 text-zinc-400 border-zinc-700'" class="text-[11px] px-2.5 py-0.5 rounded-full border font-medium">
                        {{ profile.garage61_connected ? 'Cuenta Vinculada' : 'Sin Vincular' }}
                    </span>
                </div>
                <p class="text-xs text-zinc-400 mb-4">
                    Vincula tu cuenta de Garage 61 en un clic para sincronizar tus vueltas, tus análisis y las referencias de tu equipo.
                </p>

                <div class="mb-4">
                    <a
                        v-if="profile.garage61_oauth_available"
                        href="/settings/garage61/redirect"
                        class="w-full inline-flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl font-bold text-sm transition"
                        :class="profile.garage61_connected ? 'bg-zinc-800 hover:bg-zinc-700 text-zinc-200 border border-zinc-700' : 'bg-emerald-500 hover:bg-emerald-400 text-zinc-950'"
                    >
                        <span>{{ profile.garage61_connected ? 'Reconectar cuenta de Garage 61' : 'Conectar mi cuenta de Garage 61' }}</span>
                    </a>
                    <div v-else class="rounded-xl border border-zinc-800 bg-zinc-950/60 px-3.5 py-2.5 text-[11px] text-zinc-400">
                        Configura <code class="text-zinc-200">GARAGE61_CLIENT_ID</code> y <code class="text-zinc-200">GARAGE61_CLIENT_SECRET</code> en el servidor para habilitar OAuth2.
                    </div>
                </div>

                <div v-if="profile.garage61_status" class="mb-4 rounded-xl border border-zinc-800 bg-zinc-950/70 p-3 text-xs space-y-1">
                    <div v-if="profile.garage61_status.error" class="text-rose-400">{{ profile.garage61_status.error }}</div>
                    <template v-else>
                        <div class="text-zinc-300">Piloto G61: <strong class="text-white">{{ profile.garage61_status.driver }}</strong> · Plan: <span class="uppercase text-emerald-400">{{ profile.garage61_status.plan }}</span></div>
                        <div class="text-zinc-400">Equipos: <span class="text-zinc-200">{{ profile.garage61_status.teams?.join(', ') || 'Ninguno' }}</span></div>
                    </template>
                </div>

                <!-- Personal Driver DNA & Garage 61 History Sync -->
                <div class="mb-4 rounded-xl border border-emerald-500/20 bg-emerald-500/5 p-3.5 text-xs space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-emerald-300">ADN del Piloto (Ingeniero Adaptativo)</span>
                        <span v-if="profile.driver_dna?.g61_synced_at" class="text-[11px] text-zinc-400">Sync G61: {{ profile.driver_dna.g61_synced_at }}</span>
                    </div>
                    <p class="text-zinc-300 leading-relaxed">
                        Memoria activa: <strong>{{ profile.driver_dna?.laps_analyzed || 0 }}</strong> vueltas limpias aprendidas ·
                        <strong>{{ profile.driver_dna?.combos_learned || 0 }}</strong> consumos reales ·
                        <strong>{{ profile.driver_dna?.setups_saved || 0 }}</strong> setups óptimos (Brake Bias / TC / ABS).
                    </p>
                    <button
                        v-if="profile.garage61_connected"
                        type="button"
                        :disabled="syncingHistory"
                        @click="syncGarage61History"
                        class="w-full py-2 px-3 rounded-lg bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-emerald-300 font-semibold text-xs transition cursor-pointer"
                    >
                        {{ syncingHistory ? 'Analizando historial en Garage 61...' : '↻ Sincronizar todo mi historial de piloto desde Garage 61' }}
                    </button>
                </div>

                <form @submit.prevent="saveGarage61" class="space-y-4">
                    <label class="flex items-center gap-2.5 text-sm text-zinc-200 cursor-pointer">
                        <input v-model="g61Form.autopilot_enabled" type="checkbox" class="rounded border-zinc-700 bg-zinc-950 text-emerald-500" />
                        <span>Activar <strong>Autopilot en Pista</strong> (descarga referencia térmica automáticamente)</span>
                    </label>

                    <div>
                        <label class="block text-xs font-medium text-zinc-300 mb-1">¿De qué pilotos quieres tomar referencias? (Ámbito)</label>
                        <select v-model="g61Form.reference_scope" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2 text-sm text-white focus:outline-none focus:border-emerald-500">
                            <option value="team_then_public">Mi Equipo primero; Comunidad Pública si falta a esa temp. (Cascada · Recomendado)</option>
                            <option value="team_only">Solo miembros de mi Equipo G61 y mis vueltas</option>
                            <option value="public_all">Toda la Comunidad Pública + Equipo</option>
                        </select>
                    </div>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-zinc-400 mb-1">Estrategia de Ritmo Objetivo</label>
                            <select v-model="g61Form.autopilot_mode" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2 text-sm text-white focus:outline-none focus:border-emerald-500">
                                <option value="progressive">Escalón Progresivo (Recomendado)</option>
                                <option value="fastest">Vuelta más rápida disponible (Top)</option>
                            </select>
                        </div>
                        <div v-if="g61Form.autopilot_mode === 'progressive'">
                            <label class="block text-xs font-medium text-zinc-400 mb-1">Salto objetivo (ms más rápido)</label>
                            <input v-model="g61Form.autopilot_delta_ms" type="number" step="100" min="400" max="3000" class="w-full rounded-xl bg-zinc-950 border border-zinc-800 px-3 py-2 text-sm text-white focus:outline-none focus:border-emerald-500" />
                        </div>
                    </div>

                    <div class="flex items-center justify-between pt-1">
                        <button type="submit" :disabled="g61Form.processing" class="px-5 py-2.5 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-semibold text-sm transition cursor-pointer">
                            Guardar Ajustes Autopilot
                        </button>
                        <button v-if="profile.garage61_connected" type="button" @click="g61Form.clear_token = true; saveGarage61()" class="text-xs text-rose-400 hover:underline cursor-pointer">
                            Desvincular cuenta G61
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- TAB 3: Windows Client Download & Sanctum Token Management -->
        <div v-show="activeTab === 'client'" class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6 pb-6 border-b border-zinc-800">
                <div>
                    <h2 class="text-lg font-semibold text-white mb-1">App para Windows (<code class="text-emerald-400">pacefriend-client.exe</code>)</h2>
                    <p class="text-xs text-zinc-400">
                        Descarga el paquete ZIP listo para usar: ya incluye el ejecutable de bandeja de Windows y tu archivo <code class="text-zinc-200">pacefriend.json</code> preconfigurado con tu cuenta.
                    </p>
                </div>

                <div v-if="clientExeAvailable" class="flex flex-wrap items-center gap-3 shrink-0">
                    <a
                        href="/settings/client-bundle"
                        class="px-5 py-2.5 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-bold text-sm transition shadow-lg shadow-emerald-500/10"
                    >
                        ⬇ Descargar PaceFriend Windows (.zip configurado)
                    </a>
                    <a
                        href="/settings/client-exe"
                        class="px-3.5 py-2.5 rounded-xl bg-zinc-800 hover:bg-zinc-700 text-zinc-200 text-xs font-medium transition"
                    >
                        Solo .exe
                    </a>
                </div>
            </div>

            <h3 class="text-sm font-semibold text-zinc-200 mb-3">Tokens de Dispositivos Vinculados</h3>

            <form @submit.prevent="generateToken" class="flex max-w-lg gap-2 mb-5">
                <input v-model="tokenForm.token_name" type="text" required class="flex-1 rounded-xl bg-zinc-950 border border-zinc-800 px-3.5 py-2 text-sm text-white focus:outline-none focus:border-emerald-500" />
                <button type="submit" :disabled="tokenForm.processing" class="px-4 py-2 rounded-xl bg-zinc-800 hover:bg-zinc-700 text-white font-semibold text-xs cursor-pointer">
                    Generar Token Manual
                </button>
            </form>

            <div v-if="newPlainToken" class="mb-6 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4">
                <div class="text-xs font-bold text-amber-300 mb-1">Copia tu token o descarga el archivo para la Tray App (solo se muestra una vez):</div>
                <code class="block text-xs bg-zinc-950 p-2.5 rounded-lg text-emerald-300 break-all select-all mb-3">{{ newPlainToken }}</code>
                <div class="flex flex-wrap items-center gap-3 mb-3">
                    <button type="button" @click="downloadConfigJson(newPlainToken)" class="px-4 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-bold text-xs cursor-pointer">
                        Descargar pacefriend.json (poner junto al .exe)
                    </button>
                    <span class="text-[11px] text-zinc-300">Con ese archivo al lado, basta hacer doble clic en <code>pacefriend-client.exe</code>.</span>
                </div>
                <div class="text-[11px] text-zinc-400 mb-1">O por consola:</div>
                <code class="block text-[11px] bg-zinc-950 p-2.5 rounded-lg text-zinc-200 break-all select-all">pacefriend-client.exe -api-url "{{ apiBaseUrl }}" -api-token "{{ newPlainToken }}"</code>
            </div>

            <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <div v-for="t in tokens" :key="t.id" class="flex items-center justify-between rounded-xl bg-zinc-950 border border-zinc-800 px-4 py-3 text-xs">
                    <div>
                        <div class="font-semibold text-zinc-200">{{ t.name }}</div>
                        <div class="text-zinc-500">{{ t.last_used_at ? `Último envío: ${t.last_used_at}` : 'Sin usar todavía' }}</div>
                    </div>
                    <button @click="revoke(t.id)" class="text-rose-400 hover:text-rose-300 cursor-pointer">Revocar</button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
