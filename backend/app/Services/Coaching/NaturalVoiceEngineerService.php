<?php

namespace App\Services\Coaching;

use App\Models\DrivingSession;
use App\Models\Lap;
use App\Models\Track;
use App\Models\User;
use App\Services\Voice\VoiceSynthesisManager;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class NaturalVoiceEngineerService
{
    private const ALLOWED_PIT_ACTIONS = [
        'clear_all',
        'clear_tires',
        'all_tires',
        'front_tires',
        'rear_tires',
        'left_tires',
        'right_tires',
        'lf',
        'rf',
        'lr',
        'rr',
        'fuel',
        'clear_fuel',
        'compound',
        'fast_repair',
        'clear_fr',
        'tearoff',
        'clear_ws',
    ];

    public function __construct(
        private readonly VoiceSynthesisManager $voiceManager,
        private readonly RaceStrategyService $raceStrategy,
        private readonly DriverEngineerProfileService $driverProfile,
        private readonly SetupEngineerService $setupEngineer,
        private readonly RadioEngineerService $radioEngineer,
    ) {}

    /**
     * Transcribe Push-To-Talk driver audio (or accept text transcript), resolve natural Spanish
     * race questions & pit-box commands, update pending confirmations, and synthesize radio reply.
     *
     * @param  array<string, mixed>  $raceCtx
     * @return array{
     *   transcript: string,
     *   reply_text: string,
     *   radio_callouts: array<int, array{id: string, text: string, audio_url: string, audio_sha256: string}>,
     *   pit_commands: array<int, array{action: string, value: int}>
     * }
     */
    public function handleVoiceQuery(
        User $user,
        ?DrivingSession $session,
        ?Track $track,
        ?string $audioWavBase64,
        ?string $directTranscript,
        array $raceCtx
    ): array {
        $radio = $user->radioSettings();
        $callsign = $user->spokenCallsign();
        $groqKey = $user->resolveGroqApiKey();
        $groqAllowed = $groqKey !== null && $this->isWithinDailyQuota($radio);

        $transcript = trim((string) $directTranscript);
        if ($transcript === '' && filled($audioWavBase64)) {
            $wavBytes = base64_decode((string) $audioWavBase64, true);
            if ($wavBytes !== false && strlen($wavBytes) > 44 && $groqKey !== null) {
                $transcript = $this->transcribeWithGroqWhisper($user, $wavBytes, $groqKey);
            }
        }

        if ($transcript === '') {
            $msg = $groqKey === null
                ? "{$callsign}, configura tu clave gratuita de Groq en ajustes para transcribir el micrófono en vivo."
                : "No te he copiado bien {$callsign}, repite por favor.";

            return $this->formatOutput('', $msg, [], $radio);
        }

        // Compute live strategic telemetry numbers so both Llama 3.3 and deterministic engine use exact math
        $facts = $this->buildLiveStrategicFacts($user, $session, $track, $raceCtx);
        $activePlan = is_array($session?->active_coaching_plan) ? $session->active_coaching_plan : [];
        $pendingPit = is_array($activePlan['_pending_pit'] ?? null) ? $activePlan['_pending_pit'] : null;

        // 1. Instant deterministic confirmation / cancellation of pending engineer pit proposal
        if ($pendingPit !== null) {
            $decision = $this->classifyConfirmationIntent($transcript);
            if ($decision === 'confirm') {
                unset($activePlan['_pending_pit']);
                $session?->update(['active_coaching_plan' => $activePlan !== [] ? $activePlan : null]);
                $cmds = $this->sanitizePitCommands($pendingPit['commands'] ?? []);
                $summary = (string) ($pendingPit['summary'] ?? 'estrategia');
                $reply = "Confirmado {$callsign}: {$summary} listo en tu box.";

                return $this->formatOutput($transcript, $reply, $cmds, $radio);
            }
            if ($decision === 'reject') {
                unset($activePlan['_pending_pit']);
                $session?->update(['active_coaching_plan' => $activePlan !== [] ? $activePlan : null]);
                $reply = "Recibido {$callsign}, mantenemos el box sin cambios.";

                return $this->formatOutput($transcript, $reply, [], $radio);
            }
        }

        // 1B. On-demand Spotter voice toggle ("Activa spotter" / "Desactiva spotter")
        $lowTranscript = Str::lower(Str::ascii($transcript));
        if (preg_match('/(desactiva|quita|apaga|silencia).*(spotter|espoter)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['spotter_enabled'] = false;
            $user->forceFill(['preferences' => $prefs])->save();
            $out = $this->formatOutput($transcript, "Spotter desactivado {$callsign}.", [], $radio);
            $out['spotter_enabled'] = false;

            return $out;
        }
        if (preg_match('/(activa|enciende|pon|habilita).*(spotter|espoter)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['spotter_enabled'] = true;
            $user->forceFill(['preferences' => $prefs])->save();
            $out = $this->formatOutput($transcript, "Spotter activado {$callsign}.", [], $radio);
            $out['spotter_enabled'] = true;
            $out['spotter_clips'] = $this->radioEngineer->buildSpotterPack($user);

            return $out;
        }

        // 1B-bis. Live Engineer Mute / Corner Coaching / Preferences by Voice
        if (preg_match('/(silencia|calla|callate|desactiva|apaga).*(ingeniero|radio)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['engineer_muted'] = true;
            $user->forceFill(['preferences' => $prefs])->save();
            $out = $this->formatOutput($transcript, "Ingeniero en silencio {$callsign}. El spotter sigue operativo si lo tienes activo.", [], $radio);
            $out['clear_coaching_plan'] = true;

            return $out;
        }
        if (preg_match('/(activa|enciende|vuelve|conecta).*(ingeniero|radio)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['engineer_muted'] = false;
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, "Ingeniero de vuelta en radio {$callsign}.", [], $radio);
        }
        if (preg_match('/(no.*consejos|sin consejos|quita.*consejos|quita.*curvas|solo estrategia)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['corner_coaching_enabled'] = false;
            $user->forceFill(['preferences' => $prefs])->save();
            $out = $this->formatOutput($transcript, "Recibido {$callsign}, desactivo consejos de curvas; me centro solo en estrategia, gasolina y rivales.", [], $radio);
            $out['clear_coaching_plan'] = true;

            return $out;
        }
        if (preg_match('/(activa|vuelve|dame).*(consejos|curvas)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['corner_coaching_enabled'] = true;
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, "Consejos de conducción activados {$callsign}.", [], $radio);
        }
        if (preg_match('/(curvas por numero|solo por numero)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['corner_naming_mode'] = 'number';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'Te cantaré las curvas solo por número.', [], $radio);
        }
        if (preg_match('/(nombre y numero|numero y nombre)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['corner_naming_mode'] = 'both';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'Te cantaré las curvas con número y nombre.', [], $radio);
        }
        if (preg_match('/(curvas por nombre|solo por nombre)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['corner_naming_mode'] = 'name';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'Te cantaré las curvas por su nombre.', [], $radio);
        }
        if (preg_match('/(solo.*mejoras|solo.*records)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['finish_callout_mode'] = 'improvements';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'En meta solo te cantaré mejoras y récords.', [], $radio);
        }
        if (preg_match('/(no.*cantes.*tiempos|quita.*tiempos|sin tiempos en meta)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['finish_callout_mode'] = 'off';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'Silencio los tiempos por vuelta en meta.', [], $radio);
        }
        if (preg_match('/(todos.*tiempos|canta.*tiempos)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['finish_callout_mode'] = 'full';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, 'Te cantaré todos los tiempos por vuelta en meta.', [], $radio);
        }
        if (preg_match('/(box en automatico|box automatico|toca.*box.*automatico)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['pit_automation_mode'] = 'auto';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, "Box en modo automático {$callsign}, prepararé los cambios directamente.", [], $radio);
        }
        if (preg_match('/(preguntame.*box|confirma.*box|pide confirmacion)/', $lowTranscript)) {
            $prefs = $user->preferences ?? [];
            $prefs['pit_automation_mode'] = 'confirm';
            $user->forceFill(['preferences' => $prefs])->save();

            return $this->formatOutput($transcript, "Perfecto {$callsign}, te pediré confirmación antes de tocar el box.", [], $radio);
        }

        // 1C. On-demand Practice Setup Mode toggle & garage click consultation
        $sessionType = (string) ($raceCtx['session_type'] ?? 'practice');
        if (preg_match('/(desactiva|quita|salir|sal|apaga).*(modo setup|setup)/', $lowTranscript)) {
            if ($session !== null) {
                unset($activePlan['_setup_mode']);
                $session->update(['active_coaching_plan' => $activePlan !== [] ? $activePlan : null]);
            }

            return $this->formatOutput($transcript, "Modo setup desactivado {$callsign}, volvemos a foco en conducción.", [], $radio);
        }
        if (preg_match('/(activa|inicia|entra|pon|vamos a hacer).*(modo setup)|(^\s*modo setup\s*$)/', $lowTranscript)) {
            if ($sessionType === 'race') {
                return $this->formatOutput($transcript, "En carrera el garaje está cerrado {$callsign}; solo podemos ajustar reparto de frenada, ABS o TC desde el volante.", [], $radio);
            }
            if ($session !== null) {
                $activePlan['_setup_mode'] = true;
                $session->update(['active_coaching_plan' => $activePlan]);
            }

            return $this->formatOutput($transcript, "Modo setup activado {$callsign}. Da dos o tres vueltas limpias y entra a boxes o pregúntame qué tocar.", [], $radio);
        }
        if (preg_match('/(que toco|analiza.*setup|subvir|sobrevir|va de morro|va de atras|que cambio.*(coche|setup))/', $lowTranscript)) {
            $currSetup = is_array($raceCtx['setup'] ?? null) ? $raceCtx['setup'] : ($session?->setup_snapshot ?? []);
            if ($sessionType === 'race') {
                $bb = (float) ($currSetup['brake_bias_pct'] ?? 0.0);
                $tc = (float) ($currSetup['tc_level'] ?? 0.0);
                $abs = (float) ($currSetup['abs_level'] ?? 0.0);
                if (str_contains($lowTranscript, 'atras') || str_contains($lowTranscript, 'tracc') || str_contains($lowTranscript, 'sobrevir')) {
                    $msg = $tc > 0
                        ? "En carrera solo volante {$callsign}: sube un punto el control de tracción o adelanta un clic el reparto de frenada."
                        : "En carrera solo volante {$callsign}: adelanta un clic el reparto de frenada para estabilizar la trasera.";
                } else {
                    $msg = $abs > 0
                        ? "En carrera solo volante {$callsign}: baja un clic el reparto de frenada hacia atrás para ayudar a girar en entrada."
                        : "En carrera solo volante {$callsign}: ajusta el reparto de frenada un clic atrás para ganar rotación.";
                }

                return $this->formatOutput($transcript, $msg, [], $radio);
            }
            if ($session !== null) {
                $analysis = $this->setupEngineer->analyzeSessionSetup($session, null, $currSetup, $transcript);

                return $this->formatOutput($transcript, $this->setupEngineer->formatSpokenPracticeRecommendations($callsign, $analysis), [], $radio);
            }
        }

        // 2. Hybrid Option A: Try Groq Llama 3.3 70B with exact telemetry facts + short-term radio memory
        $deterministic = $this->resolveDeterministicIntent($callsign, $transcript, $facts, $raceCtx);
        $history = $this->getVoiceHistory($user);

        if ($groqAllowed) {
            $llmResult = $this->askGroqRaceEngineer($user, $callsign, $transcript, $facts, $pendingPit, $history, $groqKey);
            if ($llmResult !== null) {
                // Merge pit commands: if LLM returned valid pit commands use them, else preserve deterministic explicit pit commands
                $cmds = $llmResult['pit_commands'] !== []
                    ? $llmResult['pit_commands']
                    : $deterministic['pit_commands'];

                if ($cmds !== [] && $session !== null && isset($activePlan['_pending_pit'])) {
                    unset($activePlan['_pending_pit']);
                    $session->update(['active_coaching_plan' => $activePlan !== [] ? $activePlan : null]);
                }

                $this->appendVoiceHistory($user, $transcript, $llmResult['reply_text']);

                return $this->formatOutput($transcript, $llmResult['reply_text'], $cmds, $radio);
            }
        }

        if ($deterministic['pit_commands'] !== [] && $session !== null && isset($activePlan['_pending_pit'])) {
            unset($activePlan['_pending_pit']);
            $session->update(['active_coaching_plan' => $activePlan !== [] ? $activePlan : null]);
        }

        $this->appendVoiceHistory($user, $transcript, $deterministic['reply_text']);

        return $this->formatOutput($transcript, $deterministic['reply_text'], $deterministic['pit_commands'], $radio);
    }

    private function transcribeWithGroqWhisper(User $user, string $wavBytes, string $apiKey): string
    {
        $baseUrl = rtrim((string) config('pacefriend.groq.base_url', 'https://api.groq.com/openai/v1'), '/');
        $model = (string) config('pacefriend.groq.stt_model', 'whisper-large-v3-turbo');

        try {
            $resp = Http::timeout(4)
                ->withToken($apiKey)
                ->attach('file', $wavBytes, 'radio_ptt.wav', ['Content-Type' => 'audio/wav'])
                ->post("{$baseUrl}/audio/transcriptions", [
                    'model' => $model,
                    'language' => 'es',
                    'prompt' => 'Radio de iRacing en español: gasolina, litros, ruedas, neumáticos, slicks, lluvia, agua, parada, box, ritmo, delante, detrás, incidentes, confirma.',
                ]);

            if ($resp->successful()) {
                $sttSec = max(1, (int) round((strlen($wavBytes) - 44) / 32000));
                $this->recordGroqUsage($user, $resp, $sttSec, []);

                return trim((string) $resp->json('text', ''));
            }
        } catch (\Throwable) {
            // Fall through cleanly
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>|null  $pendingPit
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{reply_text: string, pit_commands: array<int, array{action: string, value: int}>}|null
     */
    private function askGroqRaceEngineer(
        User $user,
        string $callsign,
        string $transcript,
        array $facts,
        ?array $pendingPit,
        array $history,
        string $apiKey
    ): ?array {
        $baseUrl = rtrim((string) config('pacefriend.groq.base_url', 'https://api.groq.com/openai/v1'), '/');
        $model = (string) config('pacefriend.groq.chat_model', 'llama-3.3-70b-versatile');

        $systemPrompt = <<<PROMPT
Eres el Ingeniero Jefe de Muro en iRacing de {$callsign}, cercano, agudo y natural como un ingeniero de F1. Responde SIEMPRE en JSON estricto con este esquema exacto:
{"reply_text": "respuesta hablada en español de España, directa y natural, máximo 35 palabras", "pit_commands": [{"action": "...", "value": 0}]}

Acciones válidas en pit_commands (solo incluye acciones si el piloto pide configurar/cambiar algo del box o confirma una propuesta):
- "clear_tires" (value: 0) -> no cambiar ruedas / desmarcar gomas
- "all_tires" (value: 0) -> cambiar las 4 ruedas
- "front_tires" | "rear_tires" | "left_tires" | "right_tires" (value: 0)
- "compound" (value: 0 para seco/slicks, value: 1 para lluvia/agua)
- "fuel" (value: litros enteros a añadir; usa refuel_to_finish_l de los datos si pide gasolina para llegar)
- "clear_fuel" (value: 0) -> no echar gasolina
- "fast_repair" (value: 0) | "clear_fr" (value: 0)
- "tearoff" (value: 0) | "clear_all" (value: 0)

Reglas:
1. Si pregunta por telemetría, rivales, gasolina, meteo o setup, usa cifras exactas de telemetry_facts (y si pide ajustes de setup, indica el parámetro exacto y el valor objetivo).
2. Si pregunta cualquier cosa general o fuera de carrera (por ejemplo la hora actual usando current_local_time, el día usando current_date, charla breve o dudas generales), respóndele con total naturalidad y buen humor por radio, con "pit_commands": [].
PROMPT;

        $userPayload = json_encode([
            'driver_message' => $transcript,
            'telemetry_facts' => $facts,
            'pending_pit_proposal' => $pendingPit,
        ], JSON_UNESCAPED_UNICODE);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];
        foreach ($history as $turn) {
            $messages[] = $turn;
        }
        $messages[] = ['role' => 'user', 'content' => (string) $userPayload];

        try {
            $resp = Http::timeout(4)
                ->withToken($apiKey)
                ->post("{$baseUrl}/chat/completions", [
                    'model' => $model,
                    'temperature' => 0.25,
                    'max_tokens' => 260,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => $messages,
                ]);

            if (! $resp->successful()) {
                return null;
            }

            $usage = $resp->json('usage', []);
            $this->recordGroqUsage($user, $resp, 0, is_array($usage) ? $usage : []);

            $rawContent = (string) $resp->json('choices.0.message.content', '');
            $decoded = json_decode($rawContent, true);
            if (! is_array($decoded) || empty(trim((string) ($decoded['reply_text'] ?? '')))) {
                return null;
            }

            return [
                'reply_text' => trim((string) $decoded['reply_text']),
                'pit_commands' => $this->sanitizePitCommands($decoded['pit_commands'] ?? []),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Local deterministic Spanish Race Engineer NLU + Telemetry Q&A engine (0 ms latency, 0 € cost).
     *
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $raceCtx
     * @return array{reply_text: string, pit_commands: array<int, array{action: string, value: int}>}
     */
    private function resolveDeterministicIntent(string $callsign, string $transcript, array $facts, array $raceCtx): array
    {
        $low = Str::lower(Str::ascii($transcript));
        $cmds = [];
        $confirmParts = [];

        // --- A. Parse explicit Pit-Box Modification Commands ---
        if (preg_match('/(limpia todo|borra todo|desmarca todo)/', $low)) {
            $cmds[] = ['action' => 'clear_all', 'value' => 0];
            $confirmParts[] = 'todo el box desmarcado';
        } else {
            // Compound & Tyres
            $wantsWet = (bool) preg_match('/(pon|prepara|marca|monta|cambia).*(agua|lluvia|mojado|wet)|(ruedas|gomas|neumaticos) de (agua|lluvia|mojado)/', $low);
            $wantsDry = (bool) preg_match('/(pon|prepara|marca|monta|cambia).*(seco|slick)|(ruedas|gomas|neumaticos) de seco|pon slicks/', $low);
            $noTyres = (bool) preg_match('/(no|sin|quita|desmarca).*(cambies|cambiar|ruedas|gomas|neumaticos)/', $low);

            if ($noTyres) {
                $cmds[] = ['action' => 'clear_tires', 'value' => 0];
                $confirmParts[] = 'ruedas desmarcadas';
            } elseif ($wantsWet) {
                $cmds[] = ['action' => 'compound', 'value' => 1];
                $cmds[] = ['action' => 'all_tires', 'value' => 0];
                $confirmParts[] = 'neumáticos de lluvia marcados';
            } elseif ($wantsDry) {
                $cmds[] = ['action' => 'compound', 'value' => 0];
                $cmds[] = ['action' => 'all_tires', 'value' => 0];
                $confirmParts[] = 'slicks de seco marcados';
            } elseif (preg_match('/solo.*delanteras|cambia.*delanteras/', $low)) {
                $cmds[] = ['action' => 'front_tires', 'value' => 0];
                $confirmParts[] = 'solo ruedas delanteras';
            } elseif (preg_match('/solo.*traseras|cambia.*traseras/', $low)) {
                $cmds[] = ['action' => 'rear_tires', 'value' => 0];
                $confirmParts[] = 'solo ruedas traseras';
            } elseif (preg_match('/solo.*izquierdas|lado izquierdo/', $low)) {
                $cmds[] = ['action' => 'left_tires', 'value' => 0];
                $confirmParts[] = 'solo ruedas izquierdas';
            } elseif (preg_match('/solo.*derechas|lado derecho/', $low)) {
                $cmds[] = ['action' => 'right_tires', 'value' => 0];
                $confirmParts[] = 'solo ruedas derechas';
            } elseif (preg_match('/(cambia|marca|pon).*(cuatro|4|todas).*(ruedas|gomas)|cambia ruedas/', $low)) {
                $cmds[] = ['action' => 'all_tires', 'value' => 0];
                $confirmParts[] = 'las cuatro ruedas marcadas';
            }

            // Fuel commands
            if (preg_match('/(no|sin|quita|desmarca).*(gasolina|combustible|repostar|litros)/', $low)) {
                $cmds[] = ['action' => 'clear_fuel', 'value' => 0];
                $confirmParts[] = 'sin repostaje';
            } elseif (preg_match('/(\d{1,3})\s*(litros|l\b)/', $low, $m)) {
                $liters = max(1, min(150, (int) $m[1]));
                $cmds[] = ['action' => 'fuel', 'value' => $liters];
                $confirmParts[] = "{$liters} litros";
            } elseif (preg_match('/(gasolina|combustible|caldo|echa|ponme|meteme).*(llegar|acabar|final|meta|justa)/', $low)) {
                $refuelL = (int) ($facts['refuel_to_finish_l'] ?? 0);
                if ($refuelL > 0) {
                    $cmds[] = ['action' => 'fuel', 'value' => $refuelL];
                    $confirmParts[] = "{$refuelL} litros para llegar a meta";
                } else {
                    $cmds[] = ['action' => 'clear_fuel', 'value' => 0];
                    $confirmParts[] = 'no necesitas añadir gasolina para llegar';
                }
            }

            // Fast repair & windshield
            if (preg_match('/(quita|sin|desmarca).*(reparacion|fast repair)/', $low)) {
                $cmds[] = ['action' => 'clear_fr', 'value' => 0];
                $confirmParts[] = 'sin reparación rápida';
            } elseif (preg_match('/(reparacion rapida|fast repair)/', $low)) {
                $cmds[] = ['action' => 'fast_repair', 'value' => 0];
                $confirmParts[] = 'reparación rápida activada';
            }

            if (preg_match('/(limpia.*cristal|limpia.*luna|parabrisas|tear\s*off)/', $low)) {
                $cmds[] = ['action' => 'tearoff', 'value' => 0];
                $confirmParts[] = 'limpieza de cristal marcada';
            }
        }

        if ($cmds !== []) {
            return [
                'reply_text' => "Hecho {$callsign}: ".implode(', ', $confirmParts).' en el box.',
                'pit_commands' => $cmds,
            ];
        }

        // --- B. Answer Natural Telemetry & Strategy Questions ---
        // 1. Weather / Rain / Crossover
        if (preg_match('/(lluvia|llover|agua|tiempo|clima|meteo|mojado|seco|crossover|slicks)/', $low)) {
            $precipPct = (int) round(((float) ($raceCtx['precipitation'] ?? 0.0)) * 100);
            $wetLv = (int) ($raceCtx['track_wetness_level'] ?? 0);
            $wetAvg = (int) ($raceCtx['wet_cars_avg_lap_ms'] ?? 0);
            $dryAvg = (int) ($raceCtx['dry_cars_avg_lap_ms'] ?? 0);
            $tTrack = (int) round((float) ($facts['track_temp_c'] ?? 25));

            if ($precipPct === 0 && $wetLv === 0) {
                return [
                    'reply_text' => "Pista totalmente seca a {$tTrack} grados, cero lluvia en radar.",
                    'pit_commands' => [],
                ];
            }
            if ($wetAvg > 0 && $dryAvg > 0) {
                if ($wetAvg < $dryAvg - 500) {
                    $diff = number_format(($dryAvg - $wetAvg) / 1000.0, 1, ',', '');

                    return [
                        'reply_text' => "Lluvia al {$precipPct} por ciento. Los neumáticos de agua ya van {$diff} segundos más rápido.",
                        'pit_commands' => [],
                    ];
                }
                $diff = number_format(($wetAvg - $dryAvg) / 1000.0, 1, ',', '');

                return [
                    'reply_text' => "Chispea al {$precipPct} por ciento, humedad nivel {$wetLv}, pero los slicks siguen siendo {$diff} segundos más rápidos.",
                    'pit_commands' => [],
                ];
            }

            return [
                'reply_text' => "Precipitación al {$precipPct} por ciento y nivel de agua en pista {$wetLv} sobre 6.",
                'pit_commands' => [],
            ];
        }

        // 2. Fuel / Laps remaining / Saving
        if (preg_match('/(gasolina|combustible|litros|llego|ahorr|parar|parada|vueltas quedan|cuanto queda)/', $low)) {
            $fuelL = number_format((float) ($facts['fuel_level_l'] ?? 0.0), 1, ',', '');
            $fuelLaps = number_format((float) ($facts['fuel_laps_capacity'] ?? 0.0), 1, ',', '');
            $lapsRem = $facts['laps_remain'];
            $refuelL = (int) ($facts['refuel_to_finish_l'] ?? 0);

            if ($lapsRem !== null) {
                if ($refuelL <= 0) {
                    return [
                        'reply_text' => "Llevas {$fuelL} litros, da para {$fuelLaps} vueltas y quedan {$lapsRem}. Llegas sin parar.",
                        'pit_commands' => [],
                    ];
                }
                $shortfall = (float) ($facts['fuel_shortfall_l'] ?? 9.9);
                if ($shortfall <= 1.8 && $lapsRem >= 4) {
                    $save = number_format($shortfall / $lapsRem, 2, ',', '');

                    return [
                        'reply_text' => "Quedan {$lapsRem} vueltas y tienes para {$fuelLaps}. Ahorrando {$save} litros por vuelta llegas sin parar; si entras, son {$refuelL} litros.",
                        'pit_commands' => [],
                    ];
                }

                return [
                    'reply_text' => "Tienes {$fuelL} litros para {$fuelLaps} vueltas de {$lapsRem} restantes. Necesitas repostar {$refuelL} litros.",
                    'pit_commands' => [],
                ];
            }

            return [
                'reply_text' => "Llevas {$fuelL} litros a bordo, margen para unas {$fuelLaps} vueltas.",
                'pit_commands' => [],
            ];
        }

        // 3. Rival ahead / behind / position / pace
        if (preg_match('/(delante|detras|rival|posicion|ritmo|puesto|donde voy|como vamos)/', $low)) {
            $pos = (int) ($raceCtx['class_position'] ?? 0);
            $gapA = (float) ($raceCtx['gap_ahead_s'] ?? 0.0);
            $gapB = (float) ($raceCtx['gap_behind_s'] ?? 0.0);
            $aheadMs = (int) ($raceCtx['ahead_last_lap_ms'] ?? 0);
            $myLastMs = (int) ($facts['last_lap_ms'] ?? 0);

            $parts = [];
            if ($pos > 0) {
                $parts[] = "Vas P{$pos}.";
            }
            if ($gapA > 0) {
                $ga = number_format($gapA, 1, ',', '');
                if ($aheadMs > 0 && $myLastMs > 0) {
                    $delta = round(($aheadMs - $myLastMs) / 1000.0, 1);
                    $trend = $delta >= 0.1
                        ? 'le recortas '.number_format($delta, 1, ',', '').' por vuelta'
                        : ($delta <= -0.1 ? 'se escapa '.number_format(abs($delta), 1, ',', '').' por vuelta' : 'mismo ritmo');
                    $parts[] = "Delante a {$ga} segundos, {$trend}.";
                } else {
                    $parts[] = "Coche de delante a {$ga} segundos.";
                }
            }
            if ($gapB > 0) {
                $gb = number_format($gapB, 1, ',', '');
                $parts[] = "Detrás a {$gb}.";
            }

            return [
                'reply_text' => $parts !== [] ? implode(' ', $parts) : "Ruedas limpio {$callsign}, mantén este ritmo.",
                'pit_commands' => [],
            ];
        }

        // 4. Incidents (x)
        if (preg_match('/(incidente|puntos|x\b|sancion|limite)/', $low)) {
            $inc = (int) ($raceCtx['incident_count'] ?? 0);
            $lim = (int) ($raceCtx['incident_limit'] ?? 0);
            $txt = $lim > 0
                ? "Llevas {$inc} incidentes sobre un límite de {$lim}."
                : "Llevas {$inc} incidentes acumulados.";

            return ['reply_text' => $txt, 'pit_commands' => []];
        }

        // 5. Setup / Brake Bias / TC / ABS / Personal Profile questions
        if (preg_match('/(setup|reglaje|reparto|frenada|bias|abs|control de traccion|tc\b)/', $low)) {
            $currSetup = is_array($raceCtx['setup'] ?? null) ? $raceCtx['setup'] : [];
            $bb = (float) ($currSetup['brake_bias_pct'] ?? 0.0);
            $abs = (float) ($currSetup['abs_level'] ?? 0.0);
            $tc = (float) ($currSetup['tc_level'] ?? 0.0);
            $bestSetup = is_array($facts['driver_profile']['best_recorded_setup'] ?? null) ? $facts['driver_profile']['best_recorded_setup'] : null;

            $parts = [];
            if ($bb > 30.0) {
                $bbTxt = number_format($bb, 1, ',', '');
                $parts[] = "Llevas el reparto de frenada en {$bbTxt} por ciento";
                if ($tc > 0) {
                    $parts[] = 'control de tracción al '.(int) round($tc);
                }
                if ($abs > 0) {
                    $parts[] = 'ABS al '.(int) round($abs);
                }
                $line = implode(', ', $parts).'.';
                if ($bestSetup !== null && isset($bestSetup['brake_bias_pct'])) {
                    $bestBB = number_format((float) $bestSetup['brake_bias_pct'], 1, ',', '');
                    $line .= " Tu mejor vuelta aquí fue con {$bestBB}.";
                }

                return ['reply_text' => $line, 'pit_commands' => []];
            }

            if ($bestSetup !== null && isset($bestSetup['brake_bias_pct'])) {
                $bestBB = number_format((float) $bestSetup['brake_bias_pct'], 1, ',', '');

                return [
                    'reply_text' => "Tu mejor registro aquí lo marcaste con reparto de frenada en {$bestBB} por ciento.",
                    'pit_commands' => [],
                ];
            }
        }

        // 5B. Tyre wear / Stint pace degradation questions
        if (preg_match('/(desgaste|degradacion|como van.*(gomas|ruedas|neumaticos)|cuanto caigo)/', $low)) {
            $deg = is_array($facts['stint_degradation'] ?? null) ? $facts['stint_degradation'] : null;
            if ($deg !== null && ($deg['total_drop_ms'] ?? 0) >= 250) {
                $totalS = number_format($deg['total_drop_ms'] / 1000.0, 1, ',', '');
                $perLapTenths = max(1, (int) round($deg['drop_per_lap_ms'] / 100.0));

                return [
                    'reply_text' => "Llevas {$deg['stint_clean_laps']} vueltas limpias; pierdes {$totalS} segundos respecto al inicio del stint, unas {$perLapTenths} décimas por vuelta.",
                    'pit_commands' => [],
                ];
            }

            return [
                'reply_text' => "Las gomas aguantan bien {$callsign}, tu ritmo sigue estable sin caída apreciable.",
                'pit_commands' => [],
            ];
        }

        // 6. Current Pit Box status
        if (preg_match('/(box|marcado|preparado|ruedas llevo)/', $low)) {
            $svFlags = (int) ($raceCtx['pit_sv_flags'] ?? 0);
            $svFuel = (int) round((float) ($raceCtx['pit_sv_fuel_l'] ?? 0.0));
            $tyresChecked = ($svFlags & 0x0F) !== 0;
            $fuelChecked = ($svFlags & 0x10) !== 0;
            $tStr = $tyresChecked ? 'cambio de ruedas marcado' : 'ruedas desmarcadas';
            $fStr = $fuelChecked ? "{$svFuel} litros marcados" : 'sin gasolina marcada';

            return [
                'reply_text' => "En tu box tienes {$tStr} y {$fStr}.",
                'pit_commands' => [],
            ];
        }

        // 6B. Local Time / Date questions (0 ms deterministic fallback)
        if (preg_match('/\b(que hora|dime la hora|hora es|que dia|fecha)\b/', $low)) {
            $nowLocal = now()->timezone((string) config('app.timezone', 'Europe/Madrid'));
            if (str_contains($low, 'dia') || str_contains($low, 'fecha')) {
                return [
                    'reply_text' => "Hoy estamos a {$nowLocal->format('d/m/Y')}, {$nowLocal->format('H:i')}, {$callsign}.",
                    'pit_commands' => [],
                ];
            }

            return [
                'reply_text' => "Son las {$nowLocal->format('H:i')}, {$callsign}.",
                'pit_commands' => [],
            ];
        }

        return [
            'reply_text' => "Te copio {$callsign}. Dime si quieres ajustar gasolina, ruedas, compuesto o consultar huecos y meteo.",
            'pit_commands' => [],
        ];
    }

    private function classifyConfirmationIntent(string $transcript): ?string
    {
        $low = trim(Str::lower(Str::ascii($transcript)));
        if (preg_match('/^(si|vale|ok|okay|confirmo|confirma|confirmado|adelante|hazlo|preparalo|perfecto|eso es|de acuerdo|venga)\b/', $low)) {
            return 'confirm';
        }
        if (preg_match('/^(no\b|negativo|cancela|cancelalo|dejalo|aguanto|nada)/', $low)) {
            return 'reject';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raceCtx
     * @return array<string, mixed>
     */
    private function buildLiveStrategicFacts(User $user, ?DrivingSession $session, ?Track $track, array $raceCtx): array
    {
        $lastLap = $session !== null
            ? Lap::query()->where('driving_session_id', $session->id)->where('is_complete', true)->latest('id')->first()
            : null;

        $avgFuel = $session !== null
            ? Lap::query()
                ->where('driving_session_id', $session->id)
                ->where('is_complete', true)
                ->where('is_clean', true)
                ->whereNotNull('fuel_used_l')
                ->where('fuel_used_l', '>', 0.15)
                ->avg('fuel_used_l')
            : null;

        $carName = (string) ($raceCtx['car_name'] ?? $session?->car_name ?? $lastLap?->car_name ?? '');
        $personalFuel = ($track !== null && $carName !== '')
            ? $this->driverProfile->resolvePersonalFuelPerLap($user, $track, $carName)
            : null;

        $effFuelPerLap = $avgFuel !== null
            ? round((float) $avgFuel, 3)
            : (($lastLap?->fuel_used_l !== null && $lastLap->fuel_used_l > 0.15)
                ? (float) $lastLap->fuel_used_l
                : ($personalFuel ?? max(1.6, round(($track?->length_km ?? 5.0) * 0.50, 2))));

        $estLapMs = $session?->best_lap_time_ms ?? $lastLap?->lap_time_ms ?? (int) round((($track?->length_km ?? 5.0) * 1000.0 / 48.0) * 1000.0);
        $lapsRemain = $this->raceStrategy->estimateRemainingLaps($raceCtx, $estLapMs);
        $fuelLevelL = (float) ($raceCtx['fuel_level_l'] ?? $lastLap?->fuel_level_l ?? 0.0);
        $fuelCapacityLaps = $effFuelPerLap > 0.1 ? round($fuelLevelL / $effFuelPerLap, 2) : 0.0;
        $refuelL = $this->raceStrategy->computeRefuelLiters($lapsRemain, $effFuelPerLap, $fuelLevelL);
        $shortfallL = $lapsRemain !== null ? round(max(0.0, ($lapsRemain * $effFuelPerLap) - $fuelLevelL), 2) : 0.0;
        $trackTempC = (float) ($raceCtx['track_temp_c'] ?? $session?->avg_track_temp_c ?? 25.0);

        $setupArr = is_array($raceCtx['setup'] ?? null) ? $raceCtx['setup'] : ($session?->setup_snapshot ?? []);
        $stintDeg = $session !== null ? $this->driverProfile->computeStintTyreDegradation($session) : null;

        $nowLocal = now()->timezone((string) config('app.timezone', 'Europe/Madrid'));

        return [
            'current_local_time' => $nowLocal->format('H:i'),
            'current_date' => $nowLocal->format('d/m/Y'),
            'session_type' => $raceCtx['session_type'] ?? 'practice',
            'car_name' => $carName,
            'car_handbook' => CarEngineeringHandbook::forCar($carName, $setupArr),
            'class_position' => $raceCtx['class_position'] ?? null,
            'gap_ahead_s' => $raceCtx['gap_ahead_s'] ?? null,
            'ahead_last_lap_ms' => $raceCtx['ahead_last_lap_ms'] ?? null,
            'ahead_rival' => $raceCtx['ahead_rival'] ?? null,
            'gap_behind_s' => $raceCtx['gap_behind_s'] ?? null,
            'behind_last_lap_ms' => $raceCtx['behind_last_lap_ms'] ?? null,
            'behind_rival' => $raceCtx['behind_rival'] ?? null,
            'last_lap_ms' => $lastLap?->lap_time_ms,
            'best_lap_ms' => $session?->best_lap_time_ms,
            'fuel_level_l' => round($fuelLevelL, 2),
            'fuel_per_lap_l' => $effFuelPerLap,
            'fuel_laps_capacity' => $fuelCapacityLaps,
            'laps_remain' => $lapsRemain,
            'fuel_shortfall_l' => $shortfallL,
            'refuel_to_finish_l' => $refuelL,
            'incident_count' => $raceCtx['incident_count'] ?? 0,
            'incident_limit' => $raceCtx['incident_limit'] ?? 0,
            'precipitation_pct' => (int) round(((float) ($raceCtx['precipitation'] ?? 0.0)) * 100),
            'track_wetness_level' => $raceCtx['track_wetness_level'] ?? 0,
            'weather_declared_wet' => ! empty($raceCtx['weather_declared_wet']),
            'player_compound' => ((int) ($raceCtx['player_compound'] ?? 0)) >= 1 ? 'wet' : 'dry',
            'dry_cars_avg_lap_ms' => $raceCtx['dry_cars_avg_lap_ms'] ?? null,
            'wet_cars_avg_lap_ms' => $raceCtx['wet_cars_avg_lap_ms'] ?? null,
            'track_temp_c' => $trackTempC,
            'live_setup' => $raceCtx['setup'] ?? null,
            'stint_degradation' => $stintDeg,
            'driver_profile' => $this->driverProfile->buildVoiceProfileContext($user, $track, $carName, $trackTempC),
        ];
    }

    /**
     * @param  array<string, mixed>  $radio
     */
    private function isWithinDailyQuota(array $radio): bool
    {
        $limit = (int) ($radio['groq_daily_limit'] ?? 0);
        if ($limit <= 0) {
            return true;
        }
        $used = (int) ($radio['groq_usage']['requests_today'] ?? 0);

        return $used < $limit;
    }

    /**
     * @return array<int, array{role: string, content: string}>
     */
    private function getVoiceHistory(User $user): array
    {
        $raw = Cache::get("pacefriend:voice_history:{$user->id}");

        return is_array($raw) ? array_values($raw) : [];
    }

    private function appendVoiceHistory(User $user, string $driverMsg, string $engineerReply): void
    {
        $driverMsg = trim($driverMsg);
        $engineerReply = trim($engineerReply);
        if ($driverMsg === '' || $engineerReply === '') {
            return;
        }

        $history = $this->getVoiceHistory($user);
        $history[] = ['role' => 'user', 'content' => $driverMsg];
        $history[] = ['role' => 'assistant', 'content' => $engineerReply];

        if (count($history) > 8) {
            $history = array_slice($history, -8);
        }

        Cache::put("pacefriend:voice_history:{$user->id}", $history, now()->addHours(2));
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function recordGroqUsage(User $user, Response $resp, int $sttSeconds, array $usage): void
    {
        $today = now()->timezone((string) config('app.timezone', 'Europe/Madrid'))->format('Y-m-d');
        $prefs = $user->preferences ?? [];
        $cur = is_array($prefs['groq_usage'] ?? null) ? $prefs['groq_usage'] : [];
        $sameDay = ($cur['date'] ?? '') === $today;

        $promptTok = (int) ($usage['prompt_tokens'] ?? 0);
        $compTok = (int) ($usage['completion_tokens'] ?? 0);
        $totalTok = (int) ($usage['total_tokens'] ?? ($promptTok + $compTok));

        $rateLimit = is_array($cur['ratelimit'] ?? null) ? $cur['ratelimit'] : [];
        $remReq = $resp->header('x-ratelimit-remaining-requests');
        $limReq = $resp->header('x-ratelimit-limit-requests');
        $remTok = $resp->header('x-ratelimit-remaining-tokens');
        $limTok = $resp->header('x-ratelimit-limit-tokens');
        $resetReq = $resp->header('x-ratelimit-reset-requests');

        if ($remReq !== '') {
            $rateLimit['remaining_requests'] = (int) $remReq;
        }
        if ($limReq !== '') {
            $rateLimit['limit_requests'] = (int) $limReq;
        }
        if ($remTok !== '') {
            $rateLimit['remaining_tokens'] = (int) $remTok;
        }
        if ($limTok !== '') {
            $rateLimit['limit_tokens'] = (int) $limTok;
        }
        if ($resetReq !== '') {
            $rateLimit['reset_requests'] = $resetReq;
        }
        $rateLimit['updated_at'] = now()->toIso8601String();

        $prefs['groq_usage'] = [
            'date' => $today,
            'requests_today' => ($sameDay ? (int) ($cur['requests_today'] ?? 0) : 0) + 1,
            'stt_seconds_today' => ($sameDay ? (int) ($cur['stt_seconds_today'] ?? 0) : 0) + max(0, $sttSeconds),
            'prompt_tokens_today' => ($sameDay ? (int) ($cur['prompt_tokens_today'] ?? 0) : 0) + $promptTok,
            'completion_tokens_today' => ($sameDay ? (int) ($cur['completion_tokens_today'] ?? 0) : 0) + $compTok,
            'total_tokens_today' => ($sameDay ? (int) ($cur['total_tokens_today'] ?? 0) : 0) + $totalTok,
            'total_requests' => ((int) ($cur['total_requests'] ?? 0)) + 1,
            'total_tokens' => ((int) ($cur['total_tokens'] ?? 0)) + $totalTok,
            'ratelimit' => $rateLimit,
        ];

        $user->forceFill(['preferences' => $prefs])->save();
    }

    /**
     * @param  mixed  $rawCommands
     * @return array<int, array{action: string, value: int}>
     */
    private function sanitizePitCommands(mixed $rawCommands): array
    {
        if (! is_array($rawCommands)) {
            return [];
        }

        $clean = [];
        foreach ($rawCommands as $cmd) {
            if (! is_array($cmd)) {
                continue;
            }
            $action = strtolower(trim((string) ($cmd['action'] ?? '')));
            if (! in_array($action, self::ALLOWED_PIT_ACTIONS, true)) {
                continue;
            }
            $clean[] = [
                'action' => $action,
                'value' => max(0, min(250, (int) ($cmd['value'] ?? 0))),
            ];
        }

        return $clean;
    }

    /**
     * @param  array<int, array{action: string, value: int}>  $pitCommands
     * @param  array<string, mixed>  $radio
     * @return array{
     *   transcript: string,
     *   reply_text: string,
     *   radio_callouts: array<int, array{id: string, text: string, audio_url: string, audio_sha256: string}>,
     *   pit_commands: array<int, array{action: string, value: int}>
     * }
     */
    private function formatOutput(string $transcript, string $replyText, array $pitCommands, array $radio): array
    {
        $clip = $this->voiceManager->ensureAudioClip($replyText, $radio);

        return [
            'transcript' => $transcript,
            'reply_text' => $replyText,
            'radio_callouts' => [[
                'id' => 'voice_reply_'.substr($clip['sha256'], 0, 8),
                'text' => $replyText,
                'audio_url' => $clip['url'],
                'audio_sha256' => $clip['sha256'],
            ]],
            'pit_commands' => $pitCommands,
        ];
    }
}
