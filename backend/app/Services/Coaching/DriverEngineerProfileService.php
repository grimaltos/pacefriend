<?php

namespace App\Services\Coaching;

use App\Models\CarPhysicsProfile;
use App\Models\DriverProfile;
use App\Models\DrivingSession;
use App\Models\Lap;
use App\Models\Track;
use App\Models\User;
use App\Services\Garage61\Garage61ClientService;
use App\Services\Garage61\Garage61ImporterService;
use App\Services\Garage61\Garage61OAuthService;

class DriverEngineerProfileService
{
    public function __construct(
        private readonly Garage61ClientService $g61Client,
        private readonly Garage61OAuthService $g61OAuth,
        private readonly Garage61ImporterService $g61Importer,
    ) {}

    public function getOrCreateProfile(User $user): DriverProfile
    {
        return DriverProfile::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'laps_analyzed' => 0,
                'habit_counts' => [],
                'issue_effectiveness' => [],
                'car_fuel_history' => [],
                'best_setups' => [],
            ]
        );
    }

    /**
     * Continuously update the driver's personal long-term engineering profile:
     * - Which coaching instruction types actually yield gains vs backfire for THIS driver,
     * - Exact personal fuel burn per (car + track),
     * - Best recorded in-car setup parameters (BrakeBias, ABS, TC, Wing) per thermal band,
     * - Signature driving habits across tracks.
     *
     * @param  array<string, mixed>|null  $previousPlan
     * @param  array<string, mixed>  $setupSnapshot
     */
    public function learnFromLap(
        User $user,
        DrivingSession $session,
        Track $track,
        Lap $lap,
        ?array $previousPlan,
        array $setupSnapshot = []
    ): void {
        $profile = $this->getOrCreateProfile($user);

        $habits = is_array($profile->habit_counts) ? $profile->habit_counts : [];
        $effectiveness = is_array($profile->issue_effectiveness) ? $profile->issue_effectiveness : [];
        $fuelHistory = is_array($profile->car_fuel_history) ? $profile->car_fuel_history : [];
        $bestSetups = is_array($profile->best_setups) ? $profile->best_setups : [];
        $lapsAnalyzed = (int) $profile->laps_analyzed;

        // 1. Measure personal responsiveness to the active coaching instruction
        if ($previousPlan !== null && ! empty($previousPlan['focus_turn']) && ! empty($previousPlan['primary_issue'])) {
            $issue = (string) $previousPlan['primary_issue'];
            $focusTurn = (int) $previousPlan['focus_turn'];
            $prevLoss = (int) ($previousPlan['avg_time_loss_ms'] ?? 0);

            $habits[$issue] = ((int) ($habits[$issue] ?? 0)) + 1;

            foreach (($lap->corner_metrics ?? []) as $cm) {
                if ((int) ($cm['turn'] ?? 0) !== $focusTurn) {
                    continue;
                }
                $hadInc = array_key_exists('is_clean', $cm) ? (! (bool) $cm['is_clean']) : (! $lap->is_clean);
                $newLoss = isset($cm['time_loss_ms']) ? (int) $cm['time_loss_ms'] : $prevLoss;
                $deltaMs = $newLoss - $prevLoss; // Negative means driver got FASTER!

                $prevStat = is_array($effectiveness[$issue] ?? null) ? $effectiveness[$issue] : [
                    'attempts' => 0,
                    'avg_delta_ms' => 0,
                    'incidents' => 0,
                ];
                $n = ((int) $prevStat['attempts']) + 1;
                $avgDelta = (int) round((((int) $prevStat['avg_delta_ms'] * ($n - 1)) + $deltaMs) / $n);

                $effectiveness[$issue] = [
                    'attempts' => $n,
                    'avg_delta_ms' => $avgDelta,
                    'incidents' => ((int) $prevStat['incidents']) + ($hadInc ? 1 : 0),
                ];
                break;
            }
        }

        if ($lap->is_clean && $lap->is_complete) {
            $lapsAnalyzed++;

            // 2. Learn exact personal fuel consumption for this Car + Track
            if ($lap->fuel_used_l !== null && $lap->fuel_used_l > 0.2 && $lap->fuel_used_l < 30.0) {
                $comboKey = $this->comboKey($lap->car_name, $track->slug);
                $prevFuel = isset($fuelHistory[$comboKey]) ? (float) $fuelHistory[$comboKey] : (float) $lap->fuel_used_l;
                $fuelHistory[$comboKey] = round(($prevFuel * 0.75) + ((float) $lap->fuel_used_l * 0.25), 3);
            }

            // 3. Archive best known in-car setup (BrakeBias, ABS, TC, Wing) per thermal band
            $bb = (float) ($setupSnapshot['brake_bias_pct'] ?? 0.0);
            if ($bb > 30.0 && $bb < 80.0) {
                $band = CarPhysicsProfile::tempBandFor($lap->track_temp_c);
                $setupKey = $this->comboKey($lap->car_name, $track->slug)."@{$band}";
                $existingSetup = is_array($bestSetups[$setupKey] ?? null) ? $bestSetups[$setupKey] : null;

                if ($existingSetup === null || $lap->lap_time_ms <= (int) ($existingSetup['lap_time_ms'] ?? PHP_INT_MAX)) {
                    $bestSetups[$setupKey] = [
                        'brake_bias_pct' => round($bb, 2),
                        'abs_level' => (float) ($setupSnapshot['abs_level'] ?? 0),
                        'tc_level' => (float) ($setupSnapshot['tc_level'] ?? 0),
                        'wing_setting' => (string) ($setupSnapshot['wing_setting'] ?? ''),
                        'lap_time_ms' => $lap->lap_time_ms,
                        'track_temp_c' => round($lap->track_temp_c, 1),
                    ];
                }
            }
        }

        if ($setupSnapshot !== [] && ! empty($setupSnapshot['brake_bias_pct'])) {
            $session->update(['setup_snapshot' => $setupSnapshot]);
        }

        $profile->update([
            'laps_analyzed' => $lapsAnalyzed,
            'habit_counts' => $habits,
            'issue_effectiveness' => $effectiveness,
            'car_fuel_history' => $fuelHistory,
            'best_setups' => $bestSetups,
        ]);
    }

    /**
     * Return issue types that historically backfired for this specific driver (caused slower passes or incidents)
     * so CoachDiagnosticService adapts its pedagogical framing to what actually works for them!
     *
     * @return array<string, true>
     */
    public function lowAffinityIssues(User $user): array
    {
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();
        if ($profile === null || empty($profile->issue_effectiveness)) {
            return [];
        }

        $avoid = [];
        foreach ($profile->issue_effectiveness as $issue => $stat) {
            $attempts = (int) ($stat['attempts'] ?? 0);
            $avgDelta = (int) ($stat['avg_delta_ms'] ?? 0);
            $incRate = $attempts > 0 ? (((int) ($stat['incidents'] ?? 0)) / $attempts) : 0.0;

            // If after >= 3 attempts the driver consistently loses time (> +45ms) or spins (>= 50% incidents)
            if ($attempts >= 3 && ($avgDelta > 45 || $incRate >= 0.50)) {
                $avoid[(string) $issue] = true;
            }
        }

        return $avoid;
    }

    /**
     * Resolve the driver's learned personal fuel burn per lap on this Car + Track, if known.
     */
    public function resolvePersonalFuelPerLap(User $user, Track $track, string $carName): ?float
    {
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();
        if ($profile === null || empty($profile->car_fuel_history)) {
            return null;
        }

        $key = $this->comboKey($carName, $track->slug);

        return isset($profile->car_fuel_history[$key]) ? (float) $profile->car_fuel_history[$key] : null;
    }

    /**
     * Build a concise 1-sentence personal memory note for the Out-lap / Grid Briefing when prior history exists.
     *
     * @param  array<string, mixed>  $currentSetup
     */
    public function buildPersonalBriefingMemory(
        User $user,
        Track $track,
        string $carName,
        float $trackTempC,
        array $currentSetup = []
    ): ?string {
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();
        if ($profile === null || $profile->laps_analyzed < 2) {
            return null;
        }

        $notes = [];
        $band = CarPhysicsProfile::tempBandFor($trackTempC);
        $setupKey = $this->comboKey($carName, $track->slug)."@{$band}";
        $bestSetup = is_array($profile->best_setups[$setupKey] ?? null) ? $profile->best_setups[$setupKey] : null;
        $currBB = (float) ($currentSetup['brake_bias_pct'] ?? 0.0);

        if ($bestSetup !== null && $currBB > 30.0 && abs($currBB - (float) $bestSetup['brake_bias_pct']) >= 0.9) {
            $bestBB = number_format((float) $bestSetup['brake_bias_pct'], 1, ',', '');
            $currBBStr = number_format($currBB, 1, ',', '');
            $notes[] = "Recuerda que tu mejor ritmo aquí fue con el reparto de frenada en {$bestBB} por ciento y ahora llevas {$currBBStr}.";
        } elseif (! empty($profile->habit_counts)) {
            $habits = $profile->habit_counts;
            arsort($habits);
            $topIssue = (string) array_key_first($habits);
            if (((int) current($habits)) >= 3) {
                $tip = match ($topIssue) {
                    'abs_abuse' => 'cuidar el pico inicial de freno para no clavar ABS',
                    'overslow_apex' => 'dejar correr el coche en el vértice sin matar velocidad',
                    'early_braking' => 'confiar en tus referencias de frenada',
                    'narrow_entry' => 'abrirte bien en las entradas antes de girar',
                    'late_throttle' => 'decidir el gas nada más rotar en el vértice',
                    default => null,
                };
                if ($tip !== null) {
                    $notes[] = "Clave personal para hoy: {$tip}.";
                }
            }
        }

        return $notes !== [] ? implode(' ', $notes) : null;
    }

    /**
     * Cross live corner telemetry with the driver's equipped iRacing CarSetup (BrakeBias, ABS, TC)
     * to recommend an actionable steering-wheel in-car adjustment mid-stint!
     *
     * @param  array<string, mixed>  $setup
     * @param  array<string, mixed>  $radioFlags
     */
    public function evaluateLiveSetupAdjustment(
        User $user,
        Lap $lap,
        array $setup,
        array &$radioFlags,
        int $stintLaps = 0
    ): ?string {
        if (! $lap->is_clean || empty($lap->corner_metrics)) {
            return null;
        }

        $callsign = $user->spokenCallsign();
        $bb = (float) ($setup['brake_bias_pct'] ?? 0.0);
        $tc = (float) ($setup['tc_level'] ?? 0.0);

        $heavyAbsCorners = 0;
        $lateTractionCorners = 0;

        foreach ($lap->corner_metrics as $cm) {
            if (((float) ($cm['abs_active_ratio'] ?? 0.0)) >= 0.44) {
                $heavyAbsCorners++;
            }
            if (((float) ($cm['late_throttle_m'] ?? 0.0)) >= 11.0 || ((float) ($cm['exit_speed_delta_kmh'] ?? 0.0)) <= -5.5) {
                $lateTractionCorners++;
            }
        }

        if ($bb >= 54.0 && $heavyAbsCorners >= 2 && empty($radioFlags['setup_bb_suggested'])) {
            $radioFlags['setup_bb_suggested'] = true;
            $bbTxt = number_format($bb, 1, ',', '');

            return "Ajuste de volante {$callsign}: llevas el reparto de frenada adelantado en {$bbTxt} y te salta mucho el ABS delante; baja dos clics atrás.";
        }

        if ($stintLaps >= 7 && $tc >= 1.0 && $tc <= 5.0 && $lateTractionCorners >= 2 && empty($radioFlags['setup_tc_suggested'])) {
            $radioFlags['setup_tc_suggested'] = true;

            return "Con el desgaste ya pierdes tracción saliendo de curva; sube un punto el control de tracción desde el volante.";
        }

        return null;
    }

    /**
     * Pull & learn from the driver's own Garage 61 history (`GET /laps?drivers=me`),
     * importing top personal benchmarks and building fuel/setup memory automatically.
     *
     * @return array{imported_refs: int, total_laps_scanned: int}
     */
    public function syncFromGarage61History(User $user): array
    {
        $token = $this->g61OAuth->resolveValidAccessToken($user);

        // Garage 61 /api/v1/laps requires `tracks` (comma-separated track IDs).
        // Gather G61 track IDs from: (1) tracks already driven/cached, (2) user's G61 analyses, (3) curated tracks.
        $trackIds = [];
        $candidateTracks = Track::query()
            ->whereNotNull('garage61_track_id')
            ->orWhereHas('drivingSessions', static fn ($q) => $q->where('user_id', $user->id))
            ->orWhereHas('referenceLaps', static fn ($q) => $q->where('user_id', $user->id))
            ->limit(24)
            ->get();

        foreach ($candidateTracks as $tr) {
            if ($tr->garage61_track_id !== null) {
                $trackIds[(int) $tr->garage61_track_id] = (int) $tr->garage61_track_id;
            } else {
                $ids = $this->g61Client->resolveTrackAndCarIds($token, $tr, '');
                if ($ids['track_id'] !== null) {
                    $trackIds[(int) $ids['track_id']] = (int) $ids['track_id'];
                }
            }
        }

        if (count($trackIds) < 12) {
            foreach ($this->g61Client->listAnalyses($token) as $an) {
                $tid = is_array($an['track'] ?? null) ? ($an['track']['id'] ?? null) : ($an['track_id'] ?? null);
                if (is_numeric($tid) && (int) $tid > 0) {
                    $trackIds[(int) $tid] = (int) $tid;
                }
            }
        }

        if (count($trackIds) < 10) {
            foreach (Track::query()->limit(18)->get() as $tr) {
                if (count($trackIds) >= 20) {
                    break;
                }
                if ($tr->garage61_track_id !== null) {
                    $trackIds[(int) $tr->garage61_track_id] = (int) $tr->garage61_track_id;
                    continue;
                }
                $ids = $this->g61Client->resolveTrackAndCarIds($token, $tr, '');
                if ($ids['track_id'] !== null) {
                    $trackIds[(int) $ids['track_id']] = (int) $ids['track_id'];
                }
            }
        }

        $rawLaps = [];
        $lastErr = null;
        foreach (array_chunk(array_values($trackIds), 10) as $chunk) {
            try {
                $batch = $this->g61Client->searchLaps($token, [
                    'drivers' => 'me',
                    'tracks' => implode(',', $chunk),
                ]);
                foreach ($batch as $item) {
                    $rawLaps[] = $item;
                }
            } catch (\RuntimeException $e) {
                $lastErr = $e;
            }
        }

        if ($rawLaps === [] && $lastErr !== null && $trackIds !== []) {
            throw $lastErr;
        }

        $profile = $this->getOrCreateProfile($user);
        $fuelHistory = is_array($profile->car_fuel_history) ? $profile->car_fuel_history : [];

        $seenCombos = [];
        $importedCount = 0;

        foreach ($rawLaps as $item) {
            if (empty($item['id']) || (isset($item['canViewTelemetry']) && ! $item['canViewTelemetry'])) {
                continue;
            }
            $trackName = is_array($item['track'] ?? null) ? (string) ($item['track']['name'] ?? '') : '';
            $carName = is_array($item['car'] ?? null) ? (string) ($item['car']['name'] ?? '') : '';
            $tempBand = CarPhysicsProfile::tempBandFor((float) ($item['trackTemp'] ?? 25.0));
            $comboKey = strtolower(trim($carName)).'|'.strtolower(trim($trackName)).'|'.$tempBand;

            if (isset($seenCombos[$comboKey])) {
                continue;
            }
            $seenCombos[$comboKey] = true;

            try {
                $ref = $this->g61Importer->importSingleLap($user, (string) $item['id'], 'garage61_history');
                $ref->loadMissing('track');
                $importedCount++;
                if ($ref->fuel_used_l !== null && $ref->fuel_used_l > 0.2 && $ref->track !== null) {
                    $fKey = $this->comboKey($ref->car_name, $ref->track->slug);
                    $fuelHistory[$fKey] = round((float) $ref->fuel_used_l, 3);
                }
            } catch (\Throwable) {
                continue;
            }

            if ($importedCount >= 10) {
                break;
            }
        }

        $profile->update([
            'laps_analyzed' => max((int) $profile->laps_analyzed, count($rawLaps)),
            'car_fuel_history' => $fuelHistory,
            'g61_synced_at' => now(),
        ]);

        return [
            'imported_refs' => $importedCount,
            'total_laps_scanned' => count($rawLaps),
        ];
    }

    /**
     * Export compact personal profile facts for NaturalVoiceEngineerService (Groq Llama 3.3 & deterministic Q&A).
     *
     * @return array<string, mixed>
     */
    public function buildVoiceProfileContext(User $user, ?Track $track, ?string $carName, float $trackTempC): array
    {
        $profile = DriverProfile::query()->where('user_id', $user->id)->first();
        if ($profile === null) {
            return [];
        }

        $bestSetup = null;
        $personalFuel = null;
        if ($track !== null && filled($carName)) {
            $band = CarPhysicsProfile::tempBandFor($trackTempC);
            $sKey = $this->comboKey((string) $carName, $track->slug)."@{$band}";
            $bestSetup = $profile->best_setups[$sKey] ?? null;
            $fKey = $this->comboKey((string) $carName, $track->slug);
            $personalFuel = $profile->car_fuel_history[$fKey] ?? null;
        }

        return [
            'laps_analyzed' => $profile->laps_analyzed,
            'personal_fuel_per_lap_l' => $personalFuel,
            'best_recorded_setup' => $bestSetup,
            'top_habits' => $profile->habit_counts ?? [],
        ];
    }

    /**
     * Compute real stint tyre degradation (ms/lap drop and total drop vs early-stint baseline)
     * using pure statistical regression over clean stint laps (0 GPU, <1ms).
     *
     * @return array{stint_clean_laps: int, baseline_ms: int, recent_ms: int, total_drop_ms: int, drop_per_lap_ms: int}|null
     */
    public function computeStintTyreDegradation(DrivingSession $session): ?array
    {
        $cleanLaps = Lap::query()
            ->where('driving_session_id', $session->id)
            ->where('is_complete', true)
            ->where('is_clean', true)
            ->where('lap_number', '>=', 1)
            ->orderBy('lap_number')
            ->get(['lap_number', 'lap_time_ms']);

        if ($cleanLaps->count() < 5) {
            return null;
        }

        // Baseline: best/median of early stint laps (indices 0..2), Recent: average of last 2 laps
        $early = $cleanLaps->slice(0, 3)->pluck('lap_time_ms')->all();
        sort($early);
        $baselineMs = (int) round(array_sum(array_slice($early, 0, 2)) / min(2, count($early)));

        $recent = $cleanLaps->slice(-2)->pluck('lap_time_ms')->all();
        $recentMs = (int) round(array_sum($recent) / count($recent));

        $spanLaps = max(1, $cleanLaps->last()->lap_number - $cleanLaps->first()->lap_number);
        $totalDropMs = max(0, $recentMs - $baselineMs);
        $dropPerLapMs = (int) round($totalDropMs / $spanLaps);

        return [
            'stint_clean_laps' => $cleanLaps->count(),
            'baseline_ms' => $baselineMs,
            'recent_ms' => $recentMs,
            'total_drop_ms' => $totalDropMs,
            'drop_per_lap_ms' => $dropPerLapMs,
        ];
    }

    private function comboKey(string $carName, string $trackSlug): string
    {
        return strtolower(trim($carName)).'@'.strtolower(trim($trackSlug));
    }
}
