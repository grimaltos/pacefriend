<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'name',
    'driver_callsign',
    'callsign_phonetic',
    'email',
    'password',
    'preferences',
    'garage61_token',
    'garage61_auth_type',
    'garage61_refresh_token',
    'garage61_token_expires_at',
    'autopilot_enabled',
    'reference_scope',
    'autopilot_mode',
    'autopilot_delta_ms',
    'last_client_seen_at',
])]
#[Hidden(['password', 'remember_token', 'garage61_token', 'garage61_refresh_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_client_seen_at' => 'datetime',
            'garage61_token_expires_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
            'garage61_token' => 'encrypted',
            'garage61_refresh_token' => 'encrypted',
            'autopilot_enabled' => 'boolean',
            'autopilot_delta_ms' => 'integer',
        ];
    }

    /**
     * Display callsign used in written PRO reports and UI.
     */
    public function effectiveCallsign(): string
    {
        $callsign = trim((string) $this->driver_callsign);
        if ($callsign !== '') {
            return $callsign;
        }

        $first = trim(Str::before((string) $this->name, ' '));
        return $first !== '' ? $first : 'Piloto';
    }

    /**
     * Phonetic-aware callsign sent to neural TTS engines so nicknames pronounce naturally.
     */
    public function spokenCallsign(): string
    {
        $phonetic = trim((string) $this->callsign_phonetic);
        return $phonetic !== '' ? $phonetic : $this->effectiveCallsign();
    }

    /**
     * Normalized radio engineer voice, FX, and on-track callout preferences.
     *
     * @return array{
     *   voice_id: string,
     *   volume: int,
     *   radio_beep: bool,
     *   pit_wall_fx: bool,
     *   finish_callout_mode: string,
     *   min_clean_laps: int,
     *   fuel_alerts: bool,
     *   tyre_temp_alerts: bool
     * }
     */
    public function radioSettings(): array
    {
        $prefs = $this->preferences ?? [];
        $allowedVoices = array_keys(config('pacefriend.voice.edge.voices', [
            'es-ES-AlvaroNeural' => 'Álvaro',
            'es-ES-XimenaNeural' => 'Ximena',
            'es-ES-ElviraNeural' => 'Elvira',
        ]));

        $voice = (string) ($prefs['radio_voice_id'] ?? config('pacefriend.voice.edge.default_voice', 'es-ES-AlvaroNeural'));
        if (! in_array($voice, $allowedVoices, true)) {
            $voice = 'es-ES-AlvaroNeural';
        }

        $finishMode = (string) ($prefs['finish_callout_mode'] ?? 'full');
        if (! in_array($finishMode, ['full', 'improvements', 'off'], true)) {
            $finishMode = 'full';
        }

        $sectorMode = (string) ($prefs['sector_callout_mode'] ?? 'improvements');
        if (! in_array($sectorMode, ['full', 'improvements', 'off'], true)) {
            $sectorMode = 'improvements';
        }

        $pitMode = (string) ($prefs['pit_automation_mode'] ?? 'confirm');
        if (! in_array($pitMode, ['confirm', 'auto', 'manual_voice'], true)) {
            $pitMode = 'confirm';
        }

        $cornerNaming = (string) ($prefs['corner_naming_mode'] ?? 'both');
        if (! in_array($cornerNaming, ['number', 'name', 'both'], true)) {
            $cornerNaming = 'both';
        }

        $spotterVoice = (string) ($prefs['spotter_voice_id'] ?? 'es-ES-ElviraNeural');
        if (! in_array($spotterVoice, $allowedVoices, true)) {
            $spotterVoice = 'es-ES-ElviraNeural';
        }

        return [
            'voice_id' => $voice,
            'radio_beep' => (bool) ($prefs['radio_beep'] ?? true),
            'pit_wall_fx' => (bool) ($prefs['pit_wall_fx'] ?? true),
            'finish_callout_mode' => $finishMode,
            'sector_callout_mode' => $sectorMode,
            'corner_naming_mode' => $cornerNaming,
            'min_clean_laps' => max(2, min(5, (int) ($prefs['min_clean_laps'] ?? config('pacefriend.min_chronic_occurrences', 3)))),
            'fuel_alerts' => (bool) ($prefs['fuel_alerts'] ?? true),
            'tyre_temp_alerts' => (bool) ($prefs['tyre_temp_alerts'] ?? true),
            'pit_automation_mode' => $pitMode,
            'crewchief_coexistence' => (bool) ($prefs['crewchief_coexistence'] ?? true),
            'spotter_enabled' => (bool) ($prefs['spotter_enabled'] ?? false),
            'spotter_voice_id' => $spotterVoice,
            'engineer_muted' => (bool) ($prefs['engineer_muted'] ?? false),
            'corner_coaching_enabled' => (bool) ($prefs['corner_coaching_enabled'] ?? true),
            'groq_configured' => $this->resolveGroqApiKey() !== null,
            'has_user_groq_key' => ! empty($prefs['groq_api_key_enc']),
            'groq_daily_limit' => max(0, min(5000, (int) ($prefs['groq_daily_limit'] ?? 0))),
            'groq_usage' => $this->normalizedGroqUsage($prefs['groq_usage'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizedGroqUsage(mixed $raw): array
    {
        $today = now()->timezone((string) config('app.timezone', 'Europe/Madrid'))->format('Y-m-d');
        $u = is_array($raw) ? $raw : [];
        $sameDay = ($u['date'] ?? '') === $today;

        return [
            'date' => $today,
            'requests_today' => $sameDay ? (int) ($u['requests_today'] ?? 0) : 0,
            'stt_seconds_today' => $sameDay ? (int) ($u['stt_seconds_today'] ?? 0) : 0,
            'prompt_tokens_today' => $sameDay ? (int) ($u['prompt_tokens_today'] ?? 0) : 0,
            'completion_tokens_today' => $sameDay ? (int) ($u['completion_tokens_today'] ?? 0) : 0,
            'total_tokens_today' => $sameDay ? (int) ($u['total_tokens_today'] ?? 0) : 0,
            'total_requests' => (int) ($u['total_requests'] ?? 0),
            'total_tokens' => (int) ($u['total_tokens'] ?? 0),
            'ratelimit' => is_array($u['ratelimit'] ?? null) ? $u['ratelimit'] : null,
        ];
    }

    /**
     * Resolve the active Groq API key (user-configured encrypted key or global server .env key).
     */
    public function resolveGroqApiKey(): ?string
    {
        $prefs = $this->preferences ?? [];
        if (! empty($prefs['groq_api_key_enc'])) {
            try {
                $dec = trim(Crypt::decryptString((string) $prefs['groq_api_key_enc']));
                if ($dec !== '') {
                    return $dec;
                }
            } catch (\Throwable) {
                // Fall back to server key if APP_KEY rotated
            }
        }

        $envKey = trim((string) config('pacefriend.groq.api_key', ''));

        return $envKey !== '' ? $envKey : null;
    }

    public function referenceLaps(): HasMany
    {
        return $this->hasMany(ReferenceLap::class);
    }

    public function drivingSessions(): HasMany
    {
        return $this->hasMany(DrivingSession::class);
    }

    public function laps(): HasMany
    {
        return $this->hasMany(Lap::class);
    }

    public function sessionReports(): HasMany
    {
        return $this->hasMany(SessionReport::class);
    }
}
