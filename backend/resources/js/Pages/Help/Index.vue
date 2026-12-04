<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../Layouts/AppLayout.vue';

const user = computed(() => usePage().props.auth?.user);

const voiceCommands = [
    {
        category: 'Box & Black Box',
        phrases: ['«Quita las ruedas» / «No cambies gomas»', '«Pon gasolina para llegar» / «Echa 25 litros»', '«Pon neumáticos de agua» / «Pon slicks»', '«Sí, confirma» / «Cancela»'],
        effect: 'Modifica automáticamente el Black Box de iRacing en marcha o confirma la propuesta del ingeniero.',
    },
    {
        category: 'Estrategia & Rivales',
        phrases: ['«¿Llego al final sin parar?»', '«¿Cómo voy con el de delante / detrás?»', '«¿Cómo está la pista / va a llover?»', '«¿Cuántos incidentes llevo?»'],
        effect: 'Responde con cálculos exactos en vivo (consumo real, delta por vuelta, crossover seco/lluvia).',
    },
    {
        category: 'Modo Setup & Gomas',
        phrases: ['«Modo setup» / «Desactiva modo setup»', '«El coche se va de morro, ¿qué toco?»', '«¿Qué reparto de frenada llevo?»', '«¿Cómo van mis gomas?»'],
        effect: 'Activa el ingeniero de garaje en Práctica (I/M/O, ARB, Brake Bias, bottoming, ala) o consulta degradación.',
    },
    {
        category: 'Control del Ingeniero & Spotter',
        phrases: [
            '«Activa el spotter» / «Desactiva el spotter»',
            '«Silencia al ingeniero» / «Activa al ingeniero»',
            '«No me des consejos de conducción» / «Activa consejos»',
            '«Curvas por número» / «por nombre» / «Solo mejoras»',
        ],
        effect: 'Activa o silencia al instante el Spotter, el Ingeniero o los avisos de curvas y ajusta tu radio en directo.',
    },
];
</script>

<template>
    <Head title="Guía y Cómo Funciona · PaceFriend" />
    <AppLayout>
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-8">
            <div>
                <p class="text-xs uppercase tracking-widest text-emerald-400 font-semibold mb-1">Manual Rápido del Piloto</p>
                <h1 class="text-2xl sm:text-3xl font-bold text-white">Cómo funciona PaceFriend</h1>
                <p class="text-sm text-zinc-400 mt-1">Tu Ingeniero de Pista y Carrera en español para iRacing, sin configurar telemetrías ni hojas de cálculo.</p>
            </div>
            <Link :href="user ? '/settings' : '/register'" class="px-4 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-zinc-950 text-sm font-semibold transition shrink-0">
                {{ user ? 'Ir a Ajustes & App →' : 'Crear Cuenta Gratis →' }}
            </Link>
        </div>

        <!-- 3-Step Quickstart -->
        <div class="grid md:grid-cols-3 gap-4 mb-8">
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-emerald-500/15 text-emerald-300 font-mono font-bold text-xs mb-3">01</span>
                <h2 class="font-semibold text-white mb-1">Conecta tu cuenta</h2>
                <p class="text-xs text-zinc-400 leading-relaxed">
                    En <strong>Ajustes → Garage 61 &amp; ADN</strong> vincula tu cuenta por OAuth2 en 1 clic y pulsa <em>Sincronizar historial</em>. Opcionalmente añade tu clave gratuita de Groq para hablar libremente por PTT.
                </p>
            </div>
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-emerald-500/15 text-emerald-300 font-mono font-bold text-xs mb-3">02</span>
                <h2 class="font-semibold text-white mb-1">Lanza la App de Windows</h2>
                <p class="text-xs text-zinc-400 leading-relaxed">
                    Descarga el <code>.zip</code> en <strong>App Windows &amp; Tokens</strong>, descomprímelo y abre <code>pacefriend-client.exe</code>. Haz clic derecho en el icono junto al reloj para ajustar <strong>Volumen</strong> y tu botón <strong>PTT del volante</strong>.
                </p>
            </div>
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-5">
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-emerald-500/15 text-emerald-300 font-mono font-bold text-xs mb-3">03</span>
                <h2 class="font-semibold text-white mb-1">Sal a pista en iRacing</h2>
                <p class="text-xs text-zinc-400 leading-relaxed">
                    Al entrar al circuito, PaceFriend busca tu mejor referencia comparable (local o en tu historial de Garage 61) y adapta la radio según estés en <strong>Práctica</strong>, <strong>Qualy</strong> o <strong>Carrera</strong>.
                </p>
            </div>
        </div>

        <!-- Core Strengths & Modes -->
        <div class="grid lg:grid-cols-2 gap-6 mb-8">
            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6 space-y-3">
                <div class="text-xs font-semibold uppercase tracking-wider text-emerald-400">Modo Entrenamiento (Práctica)</div>
                <h3 class="text-lg font-bold text-white">Coaching causal sin saturarte</h3>
                <ul class="text-xs text-zinc-300 space-y-2 leading-relaxed list-disc pl-4">
                    <li><strong>1 solo aviso pre-curva</strong> cronometrado según tu velocidad de aproximación (nunca a mitad de curva).</li>
                    <li><strong>Anti-repetición humana</strong>: máximo 2 indicaciones variadas por curva; si mejoras o tras 2 avisos, descansa 3 vueltas o rota a tu 2º cuello de botella.</li>
                    <li><strong>Física y trazada real</strong>: detecta frenada temprana, exceso de ABS, subviraje, marcha incorrecta, pianos perdidos y arrastre de freno en recta.</li>
                    <li><strong>Compatible con temperatura</strong>: nunca compara una vuelta de 42 °C con una de 19 °C; si no hay target comparable, trabaja sobre tus propios parciales óptimos.</li>
                </ul>
            </div>

            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6 space-y-3">
                <div class="text-xs font-semibold uppercase tracking-wider text-sky-400">Modo Carrera &amp; Spotter Nativo</div>
                <h3 class="text-lg font-bold text-white">Ingeniero de Muro + Spotter local</h3>
                <ul class="text-xs text-zinc-300 space-y-2 leading-relaxed list-disc pl-4">
                    <li><strong>Briefing de parrilla</strong>: SOF real de tu categoría, tu ranking por iRating frente a tu salida, análisis de rivales vecinos, viento, gasolina e incidentes.</li>
                    <li><strong>Foco 100 % en carrera</strong>: las curvas se silencian mientras tengas tráfico; solo da 1 toque puntual si llevas &ge; 3 vueltas en aire limpio (&gt; 5 s).</li>
                    <li><strong>Spotter opcional (&lt; 40 ms)</strong>: paralelo en directo (<em>izq / der / 3 en línea / libre</em>), banderas (verde, amarilla, azul, blanca, negra, cuadros) y aviso de limitador de boxes con voz propia configurable.</li>
                    <li><strong>Rivales 2.0 y radar inteligente</strong>: filtra los simples <code>1x</code> rápidos para avisar solo ante peligros reales (&lt; 58 km/h o parados), licencia/SR, si paró sin cambiar gomas y si llegas a cazarlo antes de meta.</li>
                </ul>
            </div>

            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6 space-y-3">
                <div class="text-xs font-semibold uppercase tracking-wider text-violet-400">Modo Setup Bajo Demanda</div>
                <h3 class="text-lg font-bold text-white">Garaje en Práctica · Volante en Carrera</h3>
                <ul class="text-xs text-zinc-300 space-y-2 leading-relaxed list-disc pl-4">
                    <li>En <strong>Práctica</strong> no molesta por radio; cuando quieras trabajar reglajes di <strong>«Modo setup»</strong> por el botón PTT o consulta la ficha web de la sesión.</li>
                    <li>Cruza tu <code>CarSetup</code> real con las <strong>12 bandas I/M/O</strong> de temperatura, alturas (<em>bottoming</em>), ala, <code>ARB</code>, <code>Brake Bias</code>, <code>ABS</code> y <code>TC</code> (adaptado a GT3 y Porsche Cup 992.2).</li>
                    <li>En <strong>Carrera</strong> el garaje queda bloqueado y solo te avisa de controles rápidos de volante si detecta algo claro (reparto, <code>ABS</code> o <code>TC</code>).</li>
                </ul>
            </div>

            <div class="rounded-2xl bg-zinc-900 border border-zinc-800 p-6 space-y-3">
                <div class="text-xs font-semibold uppercase tracking-wider text-amber-400">ADN del Piloto &amp; Muro en Vivo</div>
                <h3 class="text-lg font-bold text-white">Un ingeniero que aprende de ti</h3>
                <ul class="text-xs text-zinc-300 space-y-2 leading-relaxed list-disc pl-4">
                    <li>Aprende tu <strong>consumo real por coche y circuito</strong> y guarda tu mejor setup por banda térmica.</li>
                    <li>Mide si un consejo concreto te hace ganar tiempo o te provoca errores, adaptando su forma de pedirte las cosas.</li>
                    <li>Calcula tu <strong>degradación de goma por vuelta</strong> en stints largos y la muestra junto a tus tiempos en el <Link href="/live" class="text-emerald-400 underline">Muro en Vivo</Link> para 2º monitor o tablet.</li>
                </ul>
            </div>
        </div>

        <!-- PTT Voice Commands Cheat Sheet -->
        <div class="rounded-2xl bg-zinc-900 border border-zinc-800 overflow-hidden">
            <div class="px-6 py-4 border-b border-zinc-800 flex items-center justify-between">
                <h2 class="font-semibold text-white">Comandos de Voz (Botón PTT del Volante)</h2>
                <span class="text-xs text-zinc-400">Funciona en local a 0 ms y se amplía con Groq</span>
            </div>
            <div class="divide-y divide-zinc-800/80">
                <div v-for="row in voiceCommands" :key="row.category" class="p-5 grid md:grid-cols-3 gap-4 items-start">
                    <div class="text-xs font-bold uppercase tracking-wider text-emerald-400">{{ row.category }}</div>
                    <div class="space-y-1">
                        <div v-for="p in row.phrases" :key="p" class="text-xs font-mono text-zinc-200">{{ p }}</div>
                    </div>
                    <div class="text-xs text-zinc-400 leading-relaxed">{{ row.effect }}</div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
