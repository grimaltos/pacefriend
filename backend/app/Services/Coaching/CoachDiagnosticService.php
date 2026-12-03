<?php

namespace App\Services\Coaching;

use App\Models\Lap;
use App\Models\ReferenceLap;
use App\Models\Track;
use App\Models\User;
use App\Services\Telemetry\TelemetryNormalizerService;
use App\Services\Voice\VoiceSynthesisManager;

class CoachDiagnosticService
{
    public function __construct(
        private readonly TelemetryNormalizerService $normalizer,
        private readonly VoiceSynthesisManager $voiceManager,
        private readonly CommunityKnowledgeService $communityKnowledge,
        private readonly DriverEngineerProfileService $driverProfile,
    ) {}

    /**
     * Evaluate recent clean partial/corner passes against either:
     * - External weather-comparable ReferenceLap ('external_target'), OR
     * - Session Self-Optimal Corner Baseline + Intrinsic Vehicle Physics ('session_self')
     *   when no external reference exists or track conditions differ too much.
     *
     * Applies human pit-wall pacing:
     * - 1 single pre-corner trigger (no exit double-chatter),
     * - Speed-timed trigger placement clamped after the previous corner's exit,
     * - Max 2 varied cues per corner followed by 3-lap assimilation silence or rotation to #2/#3 bottleneck,
     * - User-configurable corner naming ('number', 'name', 'both') + turn direction hint.
     *
     * @param  array<string, mixed>|null  $coachMemory
     * @return array{clean_laps_count: int, plan: array<string, mixed>|null, in_assimilation?: bool, praise_text?: string|null}
     */
    public function buildCoachingPlan(
        User $user,
        Track $track,
        string $carName,
        ?ReferenceLap $referenceLap,
        ?int $drivingSessionId = null,
        ?array &$coachMemory = null,
        int $currentLapNumber = 0
    ): array {
        $radio = $user->radioSettings();
        $windowSize = (int) config('pacefriend.clean_laps_window', 5);
        $minPasses = (int) $radio['min_clean_laps'];
        $cornerNamingMode = (string) ($radio['corner_naming_mode'] ?? 'both');

        $query = Lap::query()
            ->where('user_id', $user->id)
            ->where('track_id', $track->id)
            ->where('car_name', $carName)
            ->whereNotNull('corner_metrics');

        // When running in Self-Reference mode (no comparable external target), scope strictly to
        // the active driving session so we never mix corner baselines from incomparable temperatures.
        if ($referenceLap === null && $drivingSessionId !== null) {
            $query->where('driving_session_id', $drivingSessionId);
        }

        $recentLaps = $query
            ->orderByDesc('id')
            ->limit($windowSize * 4)
            ->get()
            ->all();

        $referenceMode = $referenceLap !== null ? 'external_target' : 'session_self';
        $lowAffinityIssues = $this->driverProfile->lowAffinityIssues($user);

        [$rankedCandidates, $maxCleanPasses] = $this->detectRankedBottlenecks(
            $recentLaps,
            $track,
            $carName,
            $referenceLap,
            $windowSize,
            $minPasses,
            $lowAffinityIssues
        );

        if ($maxCleanPasses < $minPasses) {
            return [
                'clean_laps_count' => $maxCleanPasses,
                'plan' => null,
            ];
        }

        $memory = is_array($coachMemory) ? $coachMemory : [];
        [$bottleneck, $variantIdx, $inAssimilation, $praiseText] = $this->selectCandidateWithRotation(
            $rankedCandidates,
            $memory,
            $currentLapNumber,
            $cornerNamingMode
        );
        if ($coachMemory !== null) {
            $coachMemory = $memory;
        }

        if ($bottleneck === null) {
            return [
                'clean_laps_count' => $maxCleanPasses,
                'plan' => null,
                'in_assimilation' => $inAssimilation,
                'praise_text' => $praiseText,
            ];
        }

        $callsign = $user->spokenCallsign();
        $preBrakeText = $this->buildVariedPreCornerCallout(
            $callsign,
            $bottleneck,
            $cornerNamingMode,
            $variantIdx
        );

        $preAudio = $this->voiceManager->ensureAudioClip($preBrakeText, $radio);
        $preTriggerPct = $this->computeSafePreBrakePct($track, $bottleneck);

        $planSignature = substr(hash('sha256', implode(':', [
            $user->id,
            $track->slug,
            $referenceLap?->id ?? "self_{$drivingSessionId}",
            $bottleneck['turn'],
            $bottleneck['primary_issue'],
            $variantIdx,
        ])), 0, 12);

        return [
            'clean_laps_count' => $maxCleanPasses,
            'in_assimilation' => false,
            'praise_text' => $praiseText,
            'plan' => [
                'plan_id' => "plan_{$track->slug}_t{$bottleneck['turn']}_{$planSignature}",
                'generated_at' => now()->toIso8601String(),
                'reference_mode' => $referenceMode,
                'reference_lap_id' => $referenceLap?->id,
                'reference_track_temp_c' => $referenceLap?->track_temp_c,
                'focus_turn' => $bottleneck['turn'],
                'focus_turn_name' => $bottleneck['name'],
                'primary_issue' => $bottleneck['primary_issue'],
                'avg_time_loss_ms' => $bottleneck['avg_time_loss_ms'],
                'max_fires' => 2,
                'telemetry_breakdown' => $bottleneck['telemetry_breakdown'],
                'triggers' => [
                    [
                        'id' => "t{$bottleneck['turn']}_pre_brake",
                        'turn' => $bottleneck['turn'],
                        'phase' => 'pre_brake',
                        'trigger_pct' => $preTriggerPct,
                        'text' => $preBrakeText,
                        'audio_url' => $preAudio['url'],
                        'audio_sha256' => $preAudio['sha256'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<int, Lap>  $recentLaps
     * @param  array<string, true>  $lowAffinityIssues
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function detectRankedBottlenecks(
        array $recentLaps,
        Track $track,
        string $carName,
        ?ReferenceLap $referenceLap,
        int $windowSize,
        int $minChronicCount,
        array $lowAffinityIssues = []
    ): array {
        // Collect raw clean passes per turn & discover peak session lateral G for Friction Circle check
        $rawCleanByTurn = [];
        $sessionPeakLatG = 0.0;
        $lastTrackTemp = 25.0;
        $lastIsWet = false;

        foreach ($recentLaps as $lap) {
            $lastTrackTemp = $lap->track_temp_c ?: $lastTrackTemp;
            $lastIsWet = (bool) $lap->is_wet;
            foreach (($lap->corner_metrics ?? []) as $cm) {
                $turn = (int) ($cm['turn'] ?? 0);
                if ($turn <= 0) {
                    continue;
                }
                $isCleanPass = array_key_exists('is_clean', $cm) ? (bool) $cm['is_clean'] : (bool) $lap->is_clean;
                if ($isCleanPass) {
                    $rawCleanByTurn[$turn][] = $cm;
                    if (isset($cm['peak_lat_g']) && (float) $cm['peak_lat_g'] > $sessionPeakLatG) {
                        $sessionPeakLatG = (float) $cm['peak_lat_g'];
                    }
                }
            }
        }

        $learnedGrip = $this->communityKnowledge->resolveCarGripCeiling($carName, $lastIsWet, $lastTrackTemp);
        $ceilingLatG = max($sessionPeakLatG, (float) ($learnedGrip['lat_g'] ?? 0.0));

        $refCorners = $referenceLap !== null
            ? ($referenceLap->corner_baselines ?? [])
            : $this->buildSessionSelfBestCorners($rawCleanByTurn);

        $passesByTurn = [];
        foreach ($rawCleanByTurn as $turn => $turnPasses) {
            $passesByTurn[$turn] = $refCorners !== []
                ? $this->normalizer->compareAgainstReference($turnPasses, $refCorners, $track->length_km)
                : $turnPasses;
        }

        $maxCleanPasses = 0;
        $minLossThreshold = $referenceLap !== null
            ? (int) config('pacefriend.min_corner_loss_ms', 80)
            : 60; // Slightly tighter sensitivity when comparing against own session best
        $candidates = [];

        foreach ($passesByTurn as $turn => $rawPasses) {
            $filtered = $this->filterCornerSegmentOutliers($rawPasses, $windowSize);
            $count = count($filtered);
            if ($count > $maxCleanPasses) {
                $maxCleanPasses = $count;
            }

            if ($count < $minChronicCount) {
                continue;
            }

            // In Self-Reference mode, evaluate the most recent passes excluding the single PB pass itself
            // when count > minChronicCount, or fall back to intrinsic physics if all passes are identical.
            $evalSlice = ($referenceLap === null && $count > 2)
                ? array_slice($filtered, 0, $count - 1)
                : $filtered;

            $losses = [];
            $earlyBrakes = [];
            $lateThrottles = [];
            $apexSpeedDeltas = [];
            $exitSpeedDeltas = [];
            $apexBrakeExcesses = [];
            $entryInsides = [];
            $preApexInsides = [];
            $apexInsides = [];
            $exitInsides = [];
            $understeerDegs = [];
            $absRatios = [];
            $absExcesses = [];
            $coastingMsList = [];
            $coastingExcesses = [];
            $steerRates = [];
            $steerJerks = [];
            $gearDeltas = [];
            $peakLatGs = [];
            $missedCurbs = 0;
            $targetGear = null;
            $turnDir = -1;

            foreach ($evalSlice as $cm) {
                if (isset($cm['time_loss_ms'])) {
                    $losses[] = (int) $cm['time_loss_ms'];
                }
                $earlyBrakes[] = (float) ($cm['early_brake_m'] ?? 0.0);
                $lateThrottles[] = (float) ($cm['late_throttle_m'] ?? 0.0);
                $apexSpeedDeltas[] = (float) ($cm['apex_speed_delta_kmh'] ?? 0.0);
                $exitSpeedDeltas[] = (float) ($cm['exit_speed_delta_kmh'] ?? 0.0);
                $apexBrakeExcesses[] = (float) ($cm['apex_brake_excess'] ?? 0.0);
                $absRatios[] = (float) ($cm['abs_active_ratio'] ?? 0.0);
                $absExcesses[] = (float) ($cm['abs_excess'] ?? 0.0);
                $coastingMsList[] = (int) ($cm['coasting_ms'] ?? 0);
                $coastingExcesses[] = (int) ($cm['coasting_excess_ms'] ?? 0);
                $steerRates[] = (float) ($cm['max_steer_rate_degs'] ?? 0.0);
                $steerJerks[] = (float) ($cm['steer_jerk_excess_degs'] ?? 0.0);
                $gearDeltas[] = (int) ($cm['gear_delta'] ?? 0);
                if (isset($cm['peak_lat_g']) && (float) $cm['peak_lat_g'] > 0.2) {
                    $peakLatGs[] = (float) $cm['peak_lat_g'];
                }

                if (! empty($cm['missed_curb'])) {
                    $missedCurbs++;
                }
                if (isset($cm['target_gear']) && (int) $cm['target_gear'] > 0) {
                    $targetGear = (int) $cm['target_gear'];
                }
                if (isset($cm['turn_dir'])) {
                    $turnDir = (int) $cm['turn_dir'];
                }
                if (isset($cm['entry_inside_m'], $cm['apex_inside_m'], $cm['exit_inside_m'])) {
                    $entryInsides[] = (float) $cm['entry_inside_m'];
                    $preApexInsides[] = (float) ($cm['pre_apex_inside_m'] ?? 0.0);
                    $apexInsides[] = (float) $cm['apex_inside_m'];
                    $exitInsides[] = (float) $cm['exit_inside_m'];
                }
                if (isset($cm['understeer_deg'])) {
                    $understeerDegs[] = (float) $cm['understeer_deg'];
                } elseif (isset($cm['apex_steer_deg'], $cm['apex_yaw_degs']) && (float) $cm['apex_steer_deg'] >= 72.0 && (float) $cm['apex_yaw_degs'] <= 20.0) {
                    $understeerDegs[] = (float) $cm['apex_steer_deg'] - 48.0;
                }
            }

            $nEval = max(1, count($evalSlice));
            $avgAbsRatio = array_sum($absRatios) / $nEval;
            $avgCoastingMs = (int) round(array_sum($coastingMsList) / $nEval);
            $avgSteerRate = array_sum($steerRates) / $nEval;
            $avgUndersteerDeg = $understeerDegs !== [] ? (array_sum($understeerDegs) / count($understeerDegs)) : 0.0;
            $avgPeakLatG = $peakLatGs !== [] ? (array_sum($peakLatGs) / count($peakLatGs)) : 0.0;

            $requiredLossPasses = $referenceLap !== null ? $minChronicCount : max(1, $minChronicCount - 1);
            $lossPasses = array_filter($losses, static fn (int $ms) => $ms >= ($minLossThreshold / 2));
            $avgLoss = $losses !== [] ? (int) round(array_sum($losses) / count($losses)) : 0;

            // Intrinsic Vehicle Physics & Friction Circle (Grip Circle) check:
            // Runs when no external reference exists OR when matched reference is driver's own auto-PB!
            $canUseIntrinsicPhysics = $referenceLap === null || $referenceLap->source === 'personal_auto';
            $intrinsicIssue = null;
            $intrinsicEstimatedLossMs = 0;
            if ($canUseIntrinsicPhysics && ($avgLoss < $minLossThreshold || count($lossPasses) < $requiredLossPasses)) {
                if ($avgAbsRatio >= 0.48) {
                    $intrinsicIssue = 'abs_abuse';
                    $intrinsicEstimatedLossMs = 140;
                } elseif ($avgUndersteerDeg >= 22.0) {
                    $intrinsicIssue = 'understeer_scrub';
                    $intrinsicEstimatedLossMs = 130;
                } elseif ($avgSteerRate >= 390.0) {
                    $intrinsicIssue = 'abrupt_turn_in';
                    $intrinsicEstimatedLossMs = 110;
                } elseif ($avgCoastingMs >= 430) {
                    $intrinsicIssue = 'abrupt_brake_release';
                    $intrinsicEstimatedLossMs = 115;
                } elseif ($ceilingLatG >= 1.25 && $avgPeakLatG >= 0.45 && $avgPeakLatG <= ($ceilingLatG * 0.72) && $avgUndersteerDeg < 10.0 && $avgAbsRatio < 0.25) {
                    $intrinsicIssue = 'under_driving_grip';
                    $intrinsicEstimatedLossMs = (int) round(($ceilingLatG - $avgPeakLatG) * 180);
                }
            }

            $passesComparativeCheck = count($lossPasses) >= $requiredLossPasses && $avgLoss >= $minLossThreshold;
            if (! $passesComparativeCheck && $intrinsicIssue === null) {
                continue;
            }

            $effectiveLossMs = $passesComparativeCheck ? $avgLoss : $intrinsicEstimatedLossMs;

            $sample0 = $filtered[0];
            $latestPassLossMs = isset($sample0['time_loss_ms']) ? (int) $sample0['time_loss_ms'] : $effectiveLossMs;
            $avgEarlyBrakeM = array_sum($earlyBrakes) / $nEval;
            $avgLateThrottleM = array_sum($lateThrottles) / $nEval;
            $avgApexSpeedDelta = array_sum($apexSpeedDeltas) / $nEval;
            $avgExitSpeedDelta = array_sum($exitSpeedDeltas) / $nEval;
            $avgApexBrakeExcess = array_sum($apexBrakeExcesses) / $nEval;
            $avgAbsExcess = array_sum($absExcesses) / $nEval;
            $avgCoastingExcess = (int) round(array_sum($coastingExcesses) / $nEval);
            $avgSteerJerk = array_sum($steerJerks) / $nEval;
            $avgGearDelta = (int) round(array_sum($gearDeltas) / $nEval);
            $missedCurbRatio = $missedCurbs / $nEval;

            $hasGeo = count($entryInsides) >= max(1, intdiv($nEval, 2));
            $avgEntryInside = $hasGeo ? (array_sum($entryInsides) / count($entryInsides)) : 0.0;
            $avgPreApexInside = $hasGeo ? (array_sum($preApexInsides) / count($preApexInsides)) : 0.0;
            $avgApexInside = $hasGeo ? (array_sum($apexInsides) / count($apexInsides)) : 0.0;
            $avgExitInside = $hasGeo ? (array_sum($exitInsides) / count($exitInsides)) : 0.0;

            $primaryIssue = $intrinsicIssue ?? $this->classifyCausalRootIssue(
                $avgEarlyBrakeM,
                $avgApexBrakeExcess,
                $avgApexSpeedDelta,
                $avgExitSpeedDelta,
                $avgLateThrottleM,
                $hasGeo,
                $avgEntryInside,
                $avgPreApexInside,
                $avgApexInside,
                $avgExitInside,
                $avgUndersteerDeg,
                $avgAbsRatio,
                $avgAbsExcess,
                $avgCoastingMs,
                $avgCoastingExcess,
                $avgSteerRate,
                $avgSteerJerk,
                $avgGearDelta,
                $missedCurbRatio
            );

            if (isset($lowAffinityIssues[$primaryIssue])) {
                $primaryIssue = $this->reframeLowAffinityIssue($primaryIssue);
            }

            $candidates[] = [
                'turn' => (int) $turn,
                'name' => (string) ($sample0['name'] ?? "Curva {$turn}"),
                'brake_pct' => (float) ($sample0['brake_pct'] ?? 0.0),
                'exit_pct' => (float) ($sample0['exit_pct'] ?? 0.0),
                'approach_speed_ms' => (float) ($sample0['approach_speed_ms'] ?? 56.0),
                'turn_dir' => $turnDir,
                'target_gear' => $targetGear,
                'gear_delta' => $avgGearDelta,
                'is_self_ref' => $referenceLap === null,
                'avg_time_loss_ms' => $effectiveLossMs,
                'latest_loss_ms' => $latestPassLossMs,
                'avg_early_brake_m' => round($avgEarlyBrakeM, 1),
                'avg_late_throttle_m' => round($avgLateThrottleM, 1),
                'avg_apex_speed_delta_kmh' => round($avgApexSpeedDelta, 1),
                'avg_exit_speed_delta_kmh' => round($avgExitSpeedDelta, 1),
                'avg_apex_brake_excess' => round($avgApexBrakeExcess, 3),
                'primary_issue' => $primaryIssue,
                'telemetry_breakdown' => [
                    'has_trajectory' => $hasGeo,
                    'turn_dir' => $turnDir,
                    'target_gear' => $targetGear,
                    'gear_delta' => $avgGearDelta,
                    'abs_active_pct' => (int) round($avgAbsRatio * 100),
                    'coasting_ms' => $avgCoastingMs,
                    'early_brake_m' => round($avgEarlyBrakeM, 1),
                    'entry_inside_m' => round($avgEntryInside, 2),
                    'pre_apex_inside_m' => round($avgPreApexInside, 2),
                    'apex_inside_m' => round($avgApexInside, 2),
                    'exit_inside_m' => round($avgExitInside, 2),
                    'understeer_deg' => round($avgUndersteerDeg, 1),
                    'late_throttle_m' => round($avgLateThrottleM, 1),
                    'apex_speed_delta_kmh' => round($avgApexSpeedDelta, 1),
                ],
            ];
        }

        usort($candidates, static fn (array $a, array $b) => $b['avg_time_loss_ms'] <=> $a['avg_time_loss_ms']);

        return [$candidates, $maxCleanPasses];
    }

    /**
     * Apply human race-engineer rotation & anti-repetition rules:
     * - Speak about a corner at most 2 consecutive laps (with distinct wording on each lap).
     * - If the driver improves that corner by >= 95 ms (or cures it), praise once and rotate immediately!
     * - After 2 consecutive cues on the same corner, put it on a 3-lap assimilation rest and rotate
     *   to the driver's #2 or #3 corner (or stay silent for 3 laps if no other corner loses time).
     *
     * @param  array<int, array<string, mixed>>  $rankedCandidates
     * @param  array<string, mixed>  $memory
     * @return array{0: array<string, mixed>|null, 1: int, 2: bool, 3: string|null}
     */
    private function selectCandidateWithRotation(
        array $rankedCandidates,
        array &$memory,
        int $currentLapNumber,
        string $cornerNamingMode
    ): array {
        $prevFocusTurn = (int) ($memory['focus_turn'] ?? 0);
        $prevFocusName = (string) ($memory['focus_name'] ?? '');
        $prevFocusDir = (int) ($memory['focus_dir'] ?? -1);
        $exposures = (int) ($memory['exposures'] ?? 0);
        $lastLossMs = (int) ($memory['last_loss_ms'] ?? 0);
        $lastEvalLap = (int) ($memory['last_eval_lap'] ?? 0);
        $cooldowns = is_array($memory['cooldowns'] ?? null) ? $memory['cooldowns'] : [];
        $variants = is_array($memory['variants'] ?? null) ? $memory['variants'] : [];
        $praiseText = null;

        $byTurn = [];
        foreach ($rankedCandidates as $c) {
            $byTurn[(int) $c['turn']] = $c;
        }

        $isNewLap = $currentLapNumber > 0 && $currentLapNumber > $lastEvalLap;

        if ($isNewLap && $prevFocusTurn > 0) {
            $currForPrev = $byTurn[$prevFocusTurn] ?? null;
            $improvedMeaningfully = $currForPrev === null
                || ($lastLossMs > 0 && ((int) $currForPrev['latest_loss_ms']) <= ($lastLossMs - 95));

            if ($improvedMeaningfully) {
                $cooldowns[(string) $prevFocusTurn] = $currentLapNumber + 3;
                $label = $this->formatCornerLabel($prevFocusTurn, $prevFocusName, $prevFocusDir, $cornerNamingMode, false);
                $praiseText = "Buena mejora en {$label}, ganaste ritmo ahí.";
                $prevFocusTurn = 0;
                $exposures = 0;
            } elseif ($exposures >= 2) {
                // Already delivered 2 cues on this corner -> rest 3 laps for driver assimilation!
                $cooldowns[(string) $prevFocusTurn] = $currentLapNumber + 3;
                $prevFocusTurn = 0;
                $exposures = 0;
            }
        }

        if ($rankedCandidates === []) {
            if ($currentLapNumber > 0) {
                $memory['last_eval_lap'] = $currentLapNumber;
            }
            $memory['cooldowns'] = $cooldowns;

            return [null, 0, false, $praiseText];
        }

        // Pick highest-priority candidate not currently in assimilation cooldown
        $chosen = null;
        foreach ($rankedCandidates as $cand) {
            $tKey = (string) $cand['turn'];
            $untilLap = (int) ($cooldowns[$tKey] ?? 0);
            if ($currentLapNumber <= 0 || $currentLapNumber > $untilLap) {
                $chosen = $cand;
                break;
            }
        }

        if ($chosen === null) {
            // All chronic corners are currently in their 3-lap assimilation silence window!
            $memory['focus_turn'] = 0;
            $memory['exposures'] = 0;
            $memory['last_eval_lap'] = $currentLapNumber;
            $memory['cooldowns'] = $cooldowns;

            return [null, 0, true, $praiseText];
        }

        $chosenTurn = (int) $chosen['turn'];
        $tKey = (string) $chosenTurn;

        if ($chosenTurn === $prevFocusTurn) {
            if ($isNewLap) {
                $exposures++;
                $variants[$tKey] = (((int) ($variants[$tKey] ?? 0)) + 1) % 4;
            }
            $variantIdx = (int) ($variants[$tKey] ?? 0);
        } else {
            $exposures = 1;
            $variantIdx = array_key_exists($tKey, $variants)
                ? ((((int) $variants[$tKey]) + 1) % 4)
                : 0;
            $variants[$tKey] = $variantIdx;
        }

        $memory = [
            'focus_turn' => $chosenTurn,
            'focus_name' => $chosen['name'],
            'focus_dir' => $chosen['turn_dir'],
            'exposures' => $exposures,
            'last_loss_ms' => (int) $chosen['latest_loss_ms'],
            'last_eval_lap' => $currentLapNumber > 0 ? $currentLapNumber : $lastEvalLap,
            'cooldowns' => $cooldowns,
            'variants' => $variants,
        ];

        return [$chosen, $variantIdx, false, $praiseText];
    }

    /**
     * Place the pre-corner voice trigger ~3.7 seconds ahead of braking based on real approach speed,
     * while clamping strictly AFTER the preceding corner's exit so we never speak mid-previous-corner!
     *
     * @param  array<string, mixed>  $bottleneck
     */
    private function computeSafePreBrakePct(Track $track, array $bottleneck): float
    {
        $brakePct = (float) ($bottleneck['brake_pct'] ?? 0.0);
        $trackMeters = max(1200.0, $track->length_km * 1000.0);
        $approachSpeedMs = max(32.0, min(78.0, (float) ($bottleneck['approach_speed_ms'] ?? 56.0)));

        // ~3.7 seconds gives ~1.0s to finish speaking + ~2.7s visual setup before the brake marker
        $leadMeters = max(145.0, min(285.0, $approachSpeedMs * 3.7));
        $leadPct = $leadMeters / $trackMeters;

        // Guard: never fire before the exit of the immediately preceding corner on track!
        $corners = is_array($track->corners) ? $track->corners : [];
        if (count($corners) >= 2) {
            $smallestPrevGap = 1.0;
            foreach ($corners as $c) {
                if ((int) ($c['turn'] ?? 0) === (int) $bottleneck['turn']) {
                    continue;
                }
                $prevExit = (float) ($c['exit_pct'] ?? 0.0);
                $gap = $this->normalizer->arcDistance($prevExit, $brakePct);
                if ($gap > 0.005 && $gap < $smallestPrevGap) {
                    $smallestPrevGap = $gap;
                }
            }

            if ($smallestPrevGap < 0.35) {
                $maxSafeLead = max(0.015, $smallestPrevGap - 0.008);
                if ($leadPct > $maxSafeLead) {
                    $leadPct = $maxSafeLead;
                }
            }
        }

        return $this->normalizer->wrapPct($brakePct - $leadPct);
    }

    /**
     * Synthesize a virtual Reference Corner Baseline by selecting the driver's own fastest
     * clean pass for each individual corner within the current session.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $rawCleanByTurn
     * @return array<int, array<string, mixed>>
     */
    private function buildSessionSelfBestCorners(array $rawCleanByTurn): array
    {
        $selfBaselines = [];
        foreach ($rawCleanByTurn as $turn => $passes) {
            $bestPass = null;
            foreach ($passes as $p) {
                $segMs = (int) ($p['segment_time_ms'] ?? 0);
                if ($segMs <= 50) {
                    continue;
                }
                if ($bestPass === null || $segMs < (int) $bestPass['segment_time_ms']) {
                    $bestPass = $p;
                }
            }
            if ($bestPass !== null) {
                $selfBaselines[$turn] = $bestPass;
            }
        }

        return array_values($selfBaselines);
    }

    /**
     * Chronological causal decision tree incorporating Braking, ABS, Entry Line, Turn-in Smoothness,
     * Coasting/Trail-Brake, Gear Selection, Kerb Usage, Steering Scrub, and Traction.
     */
    public function classifyCausalRootIssue(
        float $earlyBrakeM,
        float $apexBrakeExcess,
        float $apexSpeedDeltaKmh,
        float $exitSpeedDeltaKmh,
        float $lateThrottleM,
        bool $hasGeo,
        float $entryInsideM,
        float $preApexInsideM,
        float $apexInsideM,
        float $exitInsideM,
        float $understeerDeg,
        float $absRatio = 0.0,
        float $absExcess = 0.0,
        int $coastingMs = 0,
        int $coastingExcessMs = 0,
        float $steerRateDegs = 0.0,
        float $steerJerkExcess = 0.0,
        int $gearDelta = 0,
        float $missedCurbRatio = 0.0
    ): string {
        // 1. Late braking overshoots apex and compromises exit
        if ($earlyBrakeM <= -7.0 && (($hasGeo && $apexInsideM <= -0.85) || $lateThrottleM >= 4.0 || $exitSpeedDeltaKmh <= -3.5)) {
            return 'overdriving_entry';
        }

        // 2. Heavy ABS saturation lengthening braking & cooking front tyres
        if ($absRatio >= 0.45 && $absExcess >= 0.22) {
            return 'abs_abuse';
        }

        // 3. Narrow entry (failing to open up to outside kerb before turning in)
        if ($hasGeo && $entryInsideM >= 1.15) {
            return 'narrow_entry';
        }

        // 4. Violent steering snap on turn-in breaking front lateral grip
        if ($steerRateDegs >= 370.0 && $steerJerkExcess >= 110.0 && ($understeerDeg >= 12.0 || $apexSpeedDeltaKmh <= -3.0)) {
            return 'abrupt_turn_in';
        }

        // 5. Early apex dive choking exit angle
        if ($hasGeo && $preApexInsideM >= 0.85 && ($lateThrottleM >= 4.5 || $exitSpeedDeltaKmh <= -2.5 || $understeerDeg >= 14.0)) {
            return 'early_apex';
        }

        // 6. Conservative early braking
        if ($earlyBrakeM >= 8.0) {
            return 'early_braking';
        }

        // 7. Abrupt brake release / dead coasting before apex instead of trail-braking
        if ($coastingMs >= 380 && $coastingExcessMs >= 180 && $apexSpeedDeltaKmh <= -2.5) {
            return 'abrupt_brake_release';
        }

        // 8. Wrong minimum gear in apex (1 gear too low causing over-slowing/wheelspin, or 1 gear too high bogging exit)
        if ($gearDelta <= -1 && ($exitSpeedDeltaKmh <= -2.5 || $lateThrottleM >= 4.0)) {
            return 'wrong_gear_low';
        }
        if ($gearDelta >= 1 && ($apexSpeedDeltaKmh <= -3.0 || $exitSpeedDeltaKmh <= -3.0)) {
            return 'wrong_gear_high';
        }

        // 9. Impatient throttle pickup while steering lock is still high -> pushes nose wide
        if ($understeerDeg >= 18.0 && $lateThrottleM <= 3.0 && (! $hasGeo || $apexInsideM > -0.95) && ($exitSpeedDeltaKmh <= -2.0 || ($hasGeo && $exitInsideM <= -0.7))) {
            return 'throttle_understeer';
        }

        // 10. Excessive steering wheel angle scrubbing front tyres mid-corner
        if ($understeerDeg >= 18.0) {
            return 'understeer_scrub';
        }

        // 11. Avoiding usable inside apex kerb that reference rides
        if ($missedCurbRatio >= 0.65 && (! $hasGeo || $apexInsideM <= -0.50)) {
            return 'missed_curb';
        }

        // 12. Missing the inside apex
        if ($hasGeo && $apexInsideM <= -1.05) {
            return 'missed_apex';
        }

        // 13. Holding too much brake pressure at apex
        if ($apexBrakeExcess >= 0.08 || $apexSpeedDeltaKmh <= -5.5) {
            return 'overslow_apex';
        }

        // 14. Pinching the exit
        if ($hasGeo && $exitInsideM >= 1.30) {
            return 'pinched_exit';
        }

        // 15. Clean line & apex, genuine hesitation on throttle
        if ($lateThrottleM >= 9.0) {
            return 'late_throttle';
        }

        return 'minimum_speed';
    }

    /**
     * When a driver's personal history shows that a specific aggressive cue (e.g. "brake later" or
     * "attack the inside kerb") repeatedly makes them overshoot or trigger incidents, reframe the
     * coaching angle to a smoother, safer technique that achieves the same corner gain.
     */
    private function reframeLowAffinityIssue(string $issue): string
    {
        return match ($issue) {
            'early_braking' => 'overslow_apex',
            'missed_curb' => 'missed_apex',
            'late_throttle' => 'pinched_exit',
            'under_driving_grip' => 'minimum_speed',
            default => 'minimum_speed',
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $passes
     * @return array<int, array<string, mixed>>
     */
    private function filterCornerSegmentOutliers(array $passes, int $windowSize): array
    {
        if (count($passes) <= 2) {
            return array_slice($passes, 0, $windowSize);
        }

        $segTimes = array_map(static fn (array $p) => (int) ($p['segment_time_ms'] ?? 0), $passes);
        sort($segTimes);
        $median = max(100, $segTimes[intdiv(count($segTimes), 2)]);
        $maxAllowed = (int) round($median * 1.22);

        $valid = array_values(array_filter(
            $passes,
            static fn (array $p) => (int) ($p['segment_time_ms'] ?? 0) <= $maxAllowed
        ));

        return array_slice($valid, 0, $windowSize);
    }

    /**
     * Format the corner reference according to user preference ('number', 'name', or 'both'),
     * including a left/right direction hint when helpful so the driver never doubts which turn is meant.
     */
    private function formatCornerLabel(
        int $turnNum,
        string $rawName,
        int $turnDir,
        string $mode,
        bool $includeDirection = true
    ): string {
        $cleanName = trim($rawName);
        $isGenericNumber = $cleanName === '' || (bool) preg_match('/^curva\s+\d+$/i', $cleanName);
        $dirPhrase = $includeDirection ? ($turnDir > 0 ? ' a izquierdas' : ' a derechas') : '';

        return match ($mode) {
            'number' => "Curva {$turnNum}{$dirPhrase}",
            'name' => $isGenericNumber ? "Curva {$turnNum}{$dirPhrase}" : $cleanName,
            default => ($isGenericNumber || stripos($cleanName, "curva {$turnNum}") !== false)
                ? "{$cleanName}{$dirPhrase}"
                : "Curva {$turnNum}, {$cleanName}",
        };
    }

    /**
     * Varied, data-rich F1/GT3 race-engineer callouts (4 distinct phrasings per root cause)
     * so consecutive reminders never sound like a repetitive recorded parrot.
     *
     * @param  array<string, mixed>  $b
     */
    private function buildVariedPreCornerCallout(
        string $callsign,
        array $b,
        string $cornerNamingMode,
        int $variantIdx
    ): string {
        $turnNum = (int) ($b['turn'] ?? 1);
        $turnDir = (int) ($b['turn_dir'] ?? -1);
        $cornerLabel = $this->formatCornerLabel($turnNum, (string) ($b['name'] ?? ''), $turnDir, $cornerNamingMode, $variantIdx % 2 === 0);

        $metersBrake = max(5, min(25, (int) (round(abs((float) ($b['avg_early_brake_m'] ?? 10.0)) / 5) * 5)));
        $apexLossKmh = max(3, (int) round(abs((float) ($b['avg_apex_speed_delta_kmh'] ?? 5.0))));
        $exitLossKmh = max(3, (int) round(abs((float) ($b['avg_exit_speed_delta_kmh'] ?? 5.0))));
        $absPct = max(45, (int) ($b['telemetry_breakdown']['abs_active_pct'] ?? 60));
        $outsideSide = $turnDir > 0 ? 'derecha' : 'izquierda';
        $insideSide = $turnDir > 0 ? 'izquierdo' : 'derecho';
        $targetGearWord = $this->gearWord((int) ($b['target_gear'] ?? 0));
        $gearSuffix = ((int) ($b['gear_delta'] ?? 0) !== 0 && $targetGearWord !== '') ? ", en {$targetGearWord}" : '';

        $options = match ($b['primary_issue']) {
            'abs_abuse' => [
                "{$callsign}, {$cornerLabel}: menos pico de freno, salta mucho ABS{$gearSuffix}.",
                "{$callsign}, en {$cornerLabel} llevas el ABS al {$absPct} por ciento; alivia presión inicial.",
                "{$callsign}, {$cornerLabel}: frena un punto más suave para no saturar el ABS.",
                "{$callsign}, cuida el pedal en {$cornerLabel}, roza el umbral sin clavar ABS.",
            ],
            'narrow_entry' => [
                "{$callsign}, {$cornerLabel}: ábrete bien a la {$outsideSide} al entrar{$gearSuffix}.",
                "{$callsign}, en {$cornerLabel} te cierras pronto; busca todo el piano exterior antes de girar.",
                "{$callsign}, prepara {$cornerLabel} pegado a la {$outsideSide} para ganar ángulo.",
                "{$callsign}, {$cornerLabel}: usa cada centímetro exterior en la frenada.",
            ],
            'abrupt_turn_in' => [
                "{$callsign}, {$cornerLabel}: mete volante más progresivo al girar{$gearSuffix}.",
                "{$callsign}, manos más suaves entrando a {$cornerLabel}, no tires el morro de golpe.",
                "{$callsign}, en {$cornerLabel} carga el apoyo delantero con más calma al iniciar el giro.",
                "{$callsign}, {$cornerLabel}: entrada más fina de dirección para asentar el tren delantero.",
            ],
            'early_apex' => [
                "{$callsign}, {$cornerLabel}: aguanta por fuera y retrasa el giro{$gearSuffix}.",
                "{$callsign}, te tiras muy pronto al interior en {$cornerLabel}; atrasa el vértice.",
                "{$callsign}, paciencia entrando a {$cornerLabel}, espera un instante más para cerrar.",
                "{$callsign}, {$cornerLabel}: sacrifica un metro la entrada para salir recto.",
            ],
            'abrupt_brake_release' => [
                "{$callsign}, {$cornerLabel}: no sueltes freno de golpe al entrar{$gearSuffix}.",
                "{$callsign}, en {$cornerLabel} mantén una caricia de freno hasta el vértice.",
                "{$callsign}, acompaña el giro con trail braking suave en {$cornerLabel}.",
                "{$callsign}, {$cornerLabel}: suelta el pedal de freno más despacio para que el morro muerda.",
            ],
            'wrong_gear_low' => [
                "{$callsign}, {$cornerLabel}: no bajes tanto, hazla en {$targetGearWord}.",
                "{$callsign}, prueba {$cornerLabel} en {$targetGearWord} para que el coche corra más.",
                "{$callsign}, aguanta {$targetGearWord} en {$cornerLabel} y ganarás tracción al salir.",
                "{$callsign}, {$cornerLabel}: una marcha más alta, pasa en {$targetGearWord}.",
            ],
            'wrong_gear_high' => [
                "{$callsign}, {$cornerLabel}: baja hasta {$targetGearWord} para rotar.",
                "{$callsign}, en {$cornerLabel} apóyate en {$targetGearWord} para girar mejor en el vértice.",
                "{$callsign}, mete {$targetGearWord} en {$cornerLabel}, necesitas más freno motor.",
                "{$callsign}, {$cornerLabel}: una marcha menos, baja a {$targetGearWord}.",
            ],
            'missed_curb' => [
                "{$callsign}, {$cornerLabel}: muerde sin miedo el piano {$insideSide}.",
                "{$callsign}, en {$cornerLabel} puedes subirte al piano {$insideSide} para acortar metros.",
                "{$callsign}, aprovecha el piano interior en {$cornerLabel}, el coche lo traga bien.",
                "{$callsign}, {$cornerLabel}: apóyate en el vértice sobre el piano {$insideSide}.",
            ],
            'missed_apex' => [
                "{$callsign}, {$cornerLabel}: cierra más la línea al piano interior{$gearSuffix}.",
                "{$callsign}, te quedas abierto en {$cornerLabel}; busca tocar el vértice interior.",
                "{$callsign}, en {$cornerLabel} descarga un pelín de velocidad para ceñirte al interior.",
                "{$callsign}, {$cornerLabel}: apunta bien al interior en mitad de curva.",
            ],
            'pinched_exit' => [
                "{$callsign}, {$cornerLabel}: deja correr el coche hacia fuera al salir{$gearSuffix}.",
                "{$callsign}, no ahogues la salida de {$cornerLabel}; abre manos hacia la {$outsideSide} y ganas {$exitLossKmh} por hora.",
                "{$callsign}, en {$cornerLabel} aprovecha todo el piano exterior traccionando.",
                "{$callsign}, {$cornerLabel}: libera volante antes para salir con más inercia.",
            ],
            'throttle_understeer' => [
                "{$callsign}, {$cornerLabel}: espera a que el coche rote antes de dar gas.",
                "{$callsign}, en {$cornerLabel} abres gas demasiado pronto y empujas el morro fuera.",
                "{$callsign}, medio segundo de paciencia con el acelerador en el vértice de {$cornerLabel}.",
                "{$callsign}, {$cornerLabel}: deja girar el coche y luego pisa a fondo de una vez.",
            ],
            'understeer_scrub' => [
                "{$callsign}, {$cornerLabel}: menos volante en apoyo, arrastras morro.",
                "{$callsign}, en {$cornerLabel} estás girando de más el volante; abre un poco manos para que agarre.",
                "{$callsign}, no satures las delanteras con tanto ángulo en {$cornerLabel}.",
                "{$callsign}, {$cornerLabel}: suaviza dirección en mitad de curva, te dejas {$apexLossKmh} por hora.",
            ],
            'under_driving_grip' => [
                "{$callsign}, {$cornerLabel}: tienes margen de goma, entra más rápido.",
                "{$callsign}, el coche aguanta más apoyo lateral en {$cornerLabel}, confía en el tren delantero.",
                "{$callsign}, en {$cornerLabel} vas por debajo del límite del neumático; deja correr más el coche.",
                "{$callsign}, {$cornerLabel}: tienes margen de goma de sobra, suelta freno antes.",
            ],
            'early_braking' => [
                "{$callsign}, {$cornerLabel}: retrasa {$metersBrake} metros la frenada{$gearSuffix}.",
                "{$callsign}, frenas pronto en {$cornerLabel}; alarga la referencia unos {$metersBrake} metros.",
                "{$callsign}, en {$cornerLabel} puedes tirarte {$metersBrake} metros más tarde a los frenos.",
                "{$callsign}, {$cornerLabel}: aguanta el gas un instante más antes de frenar{$gearSuffix}.",
            ],
            'overslow_apex' => [
                "{$callsign}, {$cornerLabel}: libera freno antes al girar{$gearSuffix}.",
                "{$callsign}, matas demasiado la velocidad en {$cornerLabel}, te dejas {$apexLossKmh} por hora en el vértice.",
                "{$callsign}, deja correr más el coche en el centro de {$cornerLabel}.",
                "{$callsign}, {$cornerLabel}: menos freno al meter morro para ganar paso por curva.",
            ],
            'late_throttle' => [
                "{$callsign}, {$cornerLabel}: buena línea, abre gas antes al salir.",
                "{$callsign}, en {$cornerLabel} dudas al acelerar y pierdes {$exitLossKmh} por hora en la recta.",
                "{$callsign}, confía en la tracción saliendo de {$cornerLabel}, pisa decidido.",
                "{$callsign}, {$cornerLabel}: en cuanto pases el vértice, ve directo al gas.",
            ],
            'overdriving_entry' => [
                "{$callsign}, {$cornerLabel}: frena {$metersBrake} metros antes para clavarla{$gearSuffix}.",
                "{$callsign}, entras colado en {$cornerLabel}; adelanta {$metersBrake} metros la frenada y saldrás disparado.",
                "{$callsign}, en {$cornerLabel} menos es más: para el coche un poco antes y prioriza salida.",
                "{$callsign}, {$cornerLabel}: sacrifica entrada frenando {$metersBrake} metros antes.",
            ],
            default => [
                "{$callsign}, {$cornerLabel}: suaviza manos para ganar paso{$gearSuffix}.",
                "{$callsign}, en {$cornerLabel} enlaza más fluido freno y giro, tienes {$apexLossKmh} por hora ahí.",
                "{$callsign}, busca una línea más redonda en {$cornerLabel} aprovechando todo el ancho.",
                "{$callsign}, {$cornerLabel}: deja correr el coche sin forzar dirección.",
            ],
        };

        return $options[$variantIdx % count($options)];
    }

    private function gearWord(int $gear): string
    {
        return match ($gear) {
            1 => 'primera',
            2 => 'segunda',
            3 => 'tercera',
            4 => 'cuarta',
            5 => 'quinta',
            6 => 'sexta',
            default => '',
        };
    }
}
